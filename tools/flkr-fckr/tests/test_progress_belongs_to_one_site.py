"""Saved progress belongs to one site, and an unfinished import is not complete.

The real Session and import loop run; only the site and photo preparation are fake.

# SNAPSMACK_EOF_HEADER
"""
import os
import sys
import threading
import types
from pathlib import Path

import pytest

APP = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(APP), str(APP.parent / '_shared')]

import flkrfckr_core as core  # noqa: E402
import image_prep  # noqa: E402
import poster  # noqa: E402
from checkpoint import ImportCheckpoint  # noqa: E402
from flickr_parser import AlbumInfo, ParsedPhoto, ParseResult  # noqa: E402

SETTINGS = {'site_url': 'https://host.test/one', 'api_key': 'k', 'export_folder': 'folder',
            'throttle_label': '0', 'throttle_delay': 0, 'offpeak_only': False,
            'peak_start': 7, 'peak_end': 21, 'private_status': 'published',
            'unalbumed_action': 'default_album', 'default_album': 'Mine'}


class Site:
    """One site: what it was sent, and how many photos it takes before refusing."""

    def __init__(self, url, takes=99):
        self.base_url, self.takes = url, takes
        self.photos, self.collections, self.covers = [], {}, {}

    def knows_repeat_comments(self):
        return True

    def create_or_get_album(self, name, *_a):
        return {'Trip': 5}.get(name, 9)

    def upload_image(self, *_a):
        if len(self.photos) >= self.takes:
            answer = types.SimpleNamespace(status_code=403, text='',
                                           json=lambda: {'message': 'window expired'})
            raise poster.requests.HTTPError('403', response=answer)
        return {'path': 'p'}

    def create_image_record(self, *, flickr_id, status, **_k):
        self.photos.append((flickr_id, status))
        return poster.ImportResult(flickr_id, True, 'ok', image_id=int(flickr_id))

    def build_collection(self, title, ids, **_k):
        self.collections[title] = ids

    def set_album_cover(self, album, photo):
        self.covers[album] = photo


@pytest.fixture()
def session(tmp_path, monkeypatch):
    saved = dict(SETTINGS)
    monkeypatch.setattr(core.cfg_mod, 'load', lambda: dict(saved))
    monkeypatch.setattr(core.cfg_mod, 'save', lambda data: saved.update(data))
    monkeypatch.setattr(ImportCheckpoint, 'path_for',
                        classmethod(lambda cls: str(tmp_path / 'progress.json')))
    monkeypatch.setattr(image_prep, 'prepare', lambda **_k: types.SimpleNamespace(
        main_path='m', thumb_square_path='', thumb_aspect_path='', thumb_medium_path='',
        width=1, height=1, orientation='', img_exif=''))
    it = core.Session()
    photos = [ParsedPhoto(flickr_id=str(n), title='t', album_ids=['a'], image_path=f'{n}.jpg',
                          privacy='private', count_views=10 - n, count_faves=n)
              for n in (1, 2, 3)]
    album = AlbumInfo(flickr_id='a', title='Trip', cover_flickr_id='1')
    it.parse_result = ParseResult(photos=photos, albums=[album])
    it.saved = saved
    return it


def run(session, site):
    done = threading.Event()
    emit = session._emit
    session._emit = lambda event: (emit(event), event['type'] == 'done' and done.set())
    session.client = site
    answer = session.start_import('all', '')
    assert answer['ok'], answer
    assert done.wait(10)
    session._emit = emit


def test_start_keeps_the_settings_the_owner_chose(session):
    site = Site('https://host.test/one')
    run(session, site)
    assert session.saved == SETTINGS
    assert {status for _id, status in site.photos} == {'published'}


def test_another_site_on_the_same_domain_gets_every_photo(session):
    run(session, Site('https://host.test/one', takes=2))
    two = Site('https://host.test/two')
    run(session, two)
    assert [fid for fid, _s in two.photos] == ['1', '2', '3']


def test_asking_another_site_does_not_redirect_an_import_just_started(session, monkeypatch):
    """The worker is held until the connection has moved on, then let go."""
    one, two = Site('https://host.test/one'), Site('https://host.test/two')
    held = []

    class Held:
        def __init__(self, target, **_k):
            held.append(target)

        def start(self):
            pass

    monkeypatch.setattr(core.threading, 'Thread', Held)
    session.client = one
    assert session.start_import('all', '')['ok']
    session.client = two
    held[0]()
    assert [fid for fid, _s in one.photos] == ['1', '2', '3']
    assert two.photos == []


def test_http_and_https_are_two_sites():
    cp = ImportCheckpoint("unused")
    cp.data = {"export_folder": "f", "site_url": "https://example.test/one"}
    assert not cp.belongs_to("f", "http://example.test/one")
    assert not cp.belongs_to("other", "https://example.test/one")
    assert cp.belongs_to("f", "HTTPS://Example.test:443/one/")


def test_each_destination_keeps_its_own_unfinished_progress(session):
    run(session, Site('https://host.test/one', takes=2))
    run(session, Site('https://host.test/two', takes=1))
    session.checkpoint = None                       # the program was closed in between
    one = Site('https://host.test/one')
    run(session, one)
    assert [fid for fid, _s in one.photos] == ['3']
    session.checkpoint = None
    assert session.check_resume()['imported'] == 1  # the other one is still offered
    two = Site('https://host.test/two')
    run(session, two)
    assert [fid for fid, _s in two.photos] == ['2', '3']
    assert session.check_resume() is None


def test_an_expired_authorization_keeps_the_progress(session):
    site = Site('https://host.test/one', takes=2)
    run(session, site)
    assert os.path.isfile(ImportCheckpoint.path_for())
    site.takes = 99
    run(session, site)
    assert [fid for fid, _s in site.photos] == ['1', '2', '3']
    assert not os.path.isfile(ImportCheckpoint.path_for())


def test_carrying_on_keeps_earlier_photos_in_the_collections_and_covers(session):
    run(session, Site('https://host.test/one', takes=2))
    site = Site('https://host.test/one')
    run(session, site)
    assert [fid for fid, _s in site.photos] == ['3']
    assert site.collections == {'Most Viewed': [1, 2, 3], 'Most Liked': [3, 2, 1]}
    assert site.covers == {5: '1'}


def refusal(code):
    return poster.requests.HTTPError(str(code), response=types.SimpleNamespace(status_code=code))


@pytest.mark.parametrize('trouble', [refusal(403), refusal(500), poster.requests.ConnectionError('gone'), None])
def test_comments_that_did_not_arrive_are_sent_when_carrying_on(session, trouble):
    session.parse_result.photos[0].comments = [
        {'text': text, 'date': date} for text, date in
        (('first', '2009-01-01'), ('second', '2009-01-02'), ('undated', ''))]
    site = Site('https://host.test/one')
    arrived, working = [], []

    def import_comment(*, image_id, comment_text, **_k):
        if comment_text == 'second' and not working:
            if trouble:
                raise trouble
            return False
        arrived.append((image_id, comment_text))
        return True
    site.import_comment = import_comment
    run(session, site)
    assert arrived == [(1, 'first'), (1, 'undated')]
    assert ImportCheckpoint.load().progress()['comments_due'] == 1
    working.append(True)
    run(session, site)
    assert arrived.count((1, 'second')) == 1
    assert arrived.count((1, 'first')) == 1         # an older site would keep a second copy
    assert arrived.count((1, 'undated')) == 1       # the site cannot tell a second copy of this one
    assert len(site.photos) == 3
    assert not os.path.isfile(ImportCheckpoint.path_for())


def test_a_site_too_old_or_unknown_is_never_sent_a_comment_again(session):
    session.parse_result.photos[0].comments = [{'text': 'x', 'date': '2009-01-01'}]
    site = Site('https://host.test/one')
    asked = []

    def import_comment(**_k):
        asked.append(1)
        raise refusal(500)
    site.import_comment, site.knows_repeat_comments = import_comment, lambda: False
    run(session, site)
    assert asked == [1]
    assert not os.path.isfile(ImportCheckpoint.path_for())


BASE_CSS = '<link rel="stylesheet" href="https://host.test/one/assets/css/public-base.css?v=%s">'


@pytest.mark.parametrize('page,known', [
    (BASE_CSS % '0.7.542', True), (BASE_CSS % '0.7.1055D', True), (BASE_CSS % '0.7.541D', False),
    (BASE_CSS % '0.7.1055D' + BASE_CSS % '0.7.400', False),
    ('<link rel="stylesheet" href="https://host.test/one/skins/x/style.css?v=0.9.0">', False),
    ('<h1>Down for maintenance</h1>', False), (None, False)])
def test_the_site_says_which_version_it_runs(monkeypatch, page, known):
    def get(url, **kwargs):
        assert url == 'https://host.test/one/' and 'Authorization' not in kwargs['headers']
        if page is None:
            raise poster.requests.ConnectionError('gone')
        return types.SimpleNamespace(text=page)
    monkeypatch.setattr(poster.requests, 'get', get)
    assert poster.FlkrDckrClient('https://host.test/one/', 'k').knows_repeat_comments() is known


@pytest.mark.parametrize('name', ['core/meta.php', 'index.php'])
def test_the_site_still_prints_its_version_there(name):
    """Older skins get the link from core/meta.php, newer ones from index.php."""
    page = (APP.parents[1] / name).read_text(encoding='utf-8')
    link = page.index("assets/css/public-base.css", page.find("$_base_style_url = ") + 1)
    assert '?v=' in page[link:link + 120] and 'SNAPSMACK_VERSION_SHORT' in page[link:link + 120]


def test_comments_never_sent_go_when_carrying_on_even_without_a_date(session):
    """The program closed between two comments: the later ones were never sent."""
    session.parse_result.photos[0].comments = [{'text': text, 'date': ''} for text in ('one', 'two', 'three')]
    site = Site('https://host.test/one')
    asked = []

    def import_comment(*, comment_text, **_k):
        asked.append(comment_text)
        if asked == ['one', 'two']:
            raise SystemExit                        # the site may have kept this one
        return True
    site.import_comment = import_comment
    run(session, site)
    assert asked == ['one', 'two']                  # the import thread ended here
    run(session, site)
    assert asked == ['one', 'two', 'three']
    assert not os.path.isfile(ImportCheckpoint.path_for())


def test_a_comment_the_site_will_never_take_does_not_hold_the_import_open(session):
    session.parse_result.photos[0].comments = [{'text': 'x', 'date': '2009-01-01'}]
    site = Site('https://host.test/one')

    def import_comment(**_k):
        raise refusal(409)
    site.import_comment = import_comment
    run(session, site)
    assert not os.path.isfile(ImportCheckpoint.path_for())


def test_the_linux_window_calls_nothing_that_does_not_exist():
    """A missing function stopped the window before any button worked."""
    page = (APP.parent / 'linux' / 'flkr-fckr' / 'web' / 'app.js').read_text(encoding='utf-8')
    import re
    boot = page[page.index('async function boot()'):page.index('function fillSelectors')]
    called = set(re.findall(r'^\s*(?:if \(.*?\) )?(\w+)\(', boot, re.M)) - {'log'}
    assert called >= {'applySettings', 'wireEvents', 'startPolling'}
    assert [n for n in called if not re.search(rf'function {n}\b', page)] == []

# ===== SNAPSMACK EOF =====
