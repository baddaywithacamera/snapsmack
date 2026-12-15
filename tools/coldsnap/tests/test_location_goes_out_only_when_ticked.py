# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""Where a photograph was taken goes out only when its owner ticked that for the site (SS-1998)."""

import hashlib
import io
import os
import sys
from types import SimpleNamespace

import pytest
from PIL import Image

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
for folder in (TOOL, os.path.join(TOOL, '..', '_shared')):
    if folder not in sys.path:
        sys.path.insert(0, folder)

import snap_location
import snap_profiles
import sumna_post
import sumna_resize

SITE = 'https://one.test'


def photo(path, size=(80, 50)):
    e = Image.Exif(); e[271], e[272] = 'Canon', 'Canon EOS R5'
    e.get_ifd(0x8825).update({1: 'N', 2: (51.0, 2.0, 34.5), 3: 'W', 4: (113.0, 24.0, 6.7)})
    Image.effect_noise(size, 50).convert('RGB').save(path, exif=e.tobytes())
    return str(path)


def seen(data):
    with Image.open(io.BytesIO(data) if isinstance(data, bytes) else data) as p:
        e = p.getexif()
        return bool(e.get_ifd(0x8825)), e.get(272)


@pytest.fixture
def store(tmp_path, monkeypatch):
    kept = {SITE: {'name': 'one', 'site_url': SITE, 'api_key': 'secret', 'extras': {'site_mode': 'photoblog'}},
            'https://two.test': {'name': 'two', 'site_url': 'https://two.test', 'extras': {}}}
    monkeypatch.setattr(snap_profiles, 'load_by_site', lambda url: kept.get(url))
    monkeypatch.setattr(snap_profiles, 'save', lambda p: kept.__setitem__(p['site_url'], p))
    monkeypatch.setattr(sumna_resize, '_cache_root', lambda: str(tmp_path))
    return kept


@pytest.mark.parametrize('size', [(80, 50), (5000, 100)])
def test_off_until_ticked_and_only_for_that_site(tmp_path, store, size):
    source = photo(tmp_path / 'a.jpg', size); before = hashlib.sha256(open(source, 'rb').read()).digest()
    ready = lambda site: seen(sumna_post._upload_ready(source, {'max_long_edge': 3840, 'jpeg_quality': 88, 'sharpen': False}, site))
    assert ready(SITE) == (False, 'Canon EOS R5') and ready('') == (False, 'Canon EOS R5')
    assert snap_location.remember(SITE, True) is True
    assert ready(SITE) == (True, 'Canon EOS R5') and ready('https://two.test') == (False, 'Canon EOS R5')
    assert store[SITE]['extras']['site_mode'] == 'photoblog' and store[SITE]['api_key'] == 'secret'
    assert snap_location.remember(SITE, False) is False and ready(SITE)[0] is False
    assert hashlib.sha256(open(source, 'rb').read()).digest() == before


def test_an_unsaved_site_cannot_be_ticked(store):
    with pytest.raises(RuntimeError):
        snap_location.remember('https://new.test', True)


def posters(sent):
    class Session:
        headers = {}
        def post(self, url, files=None, **k):
            field = next((f for f in (files or {}) if f in ('img_file', 'image', 'file')), None)
            if field:
                sent.append(seen(files[field][1].read()))
            return SimpleNamespace(status_code=200, text='success:7', url=url, raise_for_status=lambda: None,
                                   json=lambda: {'status': 'ok', 'path': 'x.jpg', 'image_id': 7, 'id': 7})
    conn = SimpleNamespace(base_url=SITE, session=Session(), _api=lambda r: r, gallery_file=lambda i: 'x.jpg')
    return (sumna_post.SoloPoster(conn), sumna_post.GramPoster(conn),
            sumna_post.SmacktalkPoster(SITE, 'k', session=conn.session))


def draft(path):
    im = SimpleNamespace(local_path=path, filename='a.jpg', thumb_square='', thumb_aspect='', alt='', original_path='',
                         caption='', title='', uploaded_path='')
    return im, SimpleNamespace(cover=lambda: im, category='', album='', tags='', ai_colors='', title='T', caption='', alt='',
                               color_mode='', allow_download=False, download_url='', orientation='', post_date='',
                               allow_comments=True, exif={}, images=[im], __getattr__=None)


@pytest.mark.parametrize('keep', [False, True])
def test_all_three_posters_follow_the_choice(tmp_path, store, monkeypatch, keep):
    monkeypatch.setattr(sumna_post, '_produce_library', lambda *a, **k: None)
    monkeypatch.setattr(sumna_post.StoredSizes, 'compare', lambda *a, **k: None)
    snap_location.remember(SITE, keep); sent = []
    solo, gram, talk = posters(sent); im, d = draft(photo(tmp_path / 'a.jpg'))
    solo._resolve_ids = lambda x: (None, None)
    result = solo.sync_solo(sumna_post.Draft(draft_id='1', kind='solo', mode='solo', title='T', images=[_image(im.local_path)]))
    assert result.ok if hasattr(result, 'ok') else result
    gram._upload_image(im); talk._upload_one(im)
    assert sent == [(keep, 'Canon EOS R5')] * 3


def _image(path):
    from sumna_offline import DraftImage
    return DraftImage(local_path=path, filename='a.jpg')


def test_a_place_that_cannot_be_taken_out_is_not_sent(tmp_path, store, monkeypatch):
    monkeypatch.setattr(snap_location, 'without_location', lambda p: (_ for _ in ()).throw(RuntimeError('was not sent')))
    sent = []; solo, _, _ = posters(sent); solo._resolve_ids = lambda x: (None, None)
    result = solo.sync_solo(sumna_post.Draft(draft_id='1', kind='solo', mode='solo', title='T', images=[_image(photo(tmp_path / 'a.jpg'))]))
    assert sent == [] and 'was not sent' in result.message


def test_ticking_the_box_saves_it_however_it_is_ticked(store, monkeypatch):
    """A mouse, the keyboard and assistive software (which never clicks) all count."""
    from PySide6.QtGui import QAccessible
    from PySide6.QtWidgets import QApplication
    app = QApplication.instance() or QApplication([])
    from coldsnap_qt import connect_panel
    monkeypatch.setattr(connect_panel.ConnectPanel, '_begin_async_load', lambda self: None)
    panel = connect_panel.ConnectPanel()
    panel._profile_cache = {'one': {'url': SITE}, 'two': {'url': 'https://two.test'}}; panel._profiles_loaded = True
    panel.config = {'url': SITE, 'api_key': 'k'}; panel._reflect_status()
    box = panel.keep_location
    assert box.isEnabled() and not box.isChecked()
    QAccessible.queryAccessibleInterface(box).actionInterface().doAction('Toggle')
    assert box.isChecked() and snap_location.keeps_location(SITE)
    panel.config['url'] = 'https://two.test'; panel._reflect_status()
    assert not box.isChecked() and snap_location.keeps_location(SITE)
    panel.config['url'] = SITE; panel._reflect_status(); box.click()
    assert not box.isChecked() and not snap_location.keeps_location(SITE)
# ===== SNAPSMACK EOF =====
