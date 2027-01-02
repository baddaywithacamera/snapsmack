"""SS-1974. Every batch was shrunk to 1900 (1425 tall for portraits) on the
owner's computer, while the site, the hub and SNAP HQ all said 3840. The window
was rebuilt and the size was never handed to the poster.

Nothing here reads source text. A real batch goes through Engine.post_start, the
same call the Post button makes, to a local web server, and the photograph that
ARRIVES is measured.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import http.server
import io
import json
import os
import re
import sys
import threading
import time

import pytest
from PIL import Image, ImageCms

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if HERE not in sys.path:
    sys.path.insert(0, HERE)

import poster      # noqa: E402
import sybu_core   # noqa: E402


SHRINKS = [None]
SOLO_THUMBS = {}


@pytest.fixture
def site():
    """A site that keeps the size of every photograph it is sent."""
    sizes = []
    kept = []          # the files the site holds, in order
    sizes_kept = {}    # 'shrink_to': a site that stores smaller than it was sent
    SOLO_THUMBS.clear()

    class Receiver(http.server.BaseHTTPRequestHandler):
        def do_GET(self):
            if self.path.startswith('/sybu-images.php'):
                rows = [{'id': n + 1, 'file': f'kept/{n}.jpg'} for n in range(len(kept))][::-1]
                body = json.dumps({'ok': True, 'images': rows}).encode()
            else:
                body = kept[int(re.search(r'(\d+)\.jpg', self.path)[1])]
            self.send_response(200)
            self.end_headers()
            self.wfile.write(body)

        def do_POST(self):
            body = self.rfile.read(int(self.headers['Content-Length']))
            if sizes_kept.get('limit_response') and b'name="solo_thumb_square"' in body:
                self.send_response(sizes_kept['limit_response'])
                self.end_headers()
                self.wfile.write(b'No photograph arrived. This server accepts files up to 4M and whole uploads up to 4M.')
                return
            mark = re.search(rb'boundary=([^;\r\n]+)', self.headers['Content-Type'].encode())[1]
            for part in body.split(b'--' + mark):
                thumb = re.search(rb'name="solo_thumb_(square|aspect|medium)"', part)
                if thumb:
                    image_bytes = part.split(b'\r\n\r\n', 1)[1].rsplit(b'\r\n', 1)[0]
                    SOLO_THUMBS.setdefault(thumb[1].decode(), []).append(image_bytes)
                if b'name="img_file"' in part:
                    picture = part.split(b'\r\n\r\n', 1)[1].rsplit(b'\r\n', 1)[0]
                    image = Image.open(io.BytesIO(picture))
                    sizes.append(image.size)
                    if sizes_kept.get('shrink_to'):
                        image.thumbnail((sizes_kept['shrink_to'],) * 2)
                        out = io.BytesIO()
                        image.convert('RGB').save(out, 'JPEG')
                        picture = out.getvalue()
                    kept.append(picture)
            self.send_response(200)
            self.end_headers()
            self.wfile.write(f'success:{len(kept)}:{len(kept)}'.encode())

        def log_message(self, *_):
            pass

    server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Receiver)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    SHRINKS[0] = sizes_kept
    yield f'http://127.0.0.1:{server.server_port}', sizes
    server.shutdown()


def post_batch(monkeypatch, tmp_path, url, photos, profiles, reports=None, expect='ok',
               icc_profile=None, alpha=False):
    """Press Post: the engine's own call, with only its saved profiles supplied."""
    monkeypatch.setattr(sybu_core.profile_manager, 'list_profiles', lambda: list(profiles))
    monkeypatch.setattr(sybu_core.profile_manager, 'load_profile', lambda name: profiles.get(name))
    for name, size in photos.items():
        mode, colour = ('RGBA', (64, 64, 64, 71)) if alpha else ('RGB', 'grey')
        Image.new(mode, size, colour).save(tmp_path / name, icc_profile=icc_profile)
    engine = sybu_core.Engine()
    engine.client = poster.SnapSmackClient(url, 'test-key')
    engine.site_data = poster.SiteData(image=reports or {})
    engine.entries = [poster.ManifestEntry(file=name, title=f'Photo {i}', tags='', colors='')
                      for i, name in enumerate(photos)]
    engine.rowstate = [{'selected': True, 'status': '', 'message': ''} for _ in photos]
    engine.image_folder = str(tmp_path)
    monkeypatch.setattr(engine, 'ensure_recovery', lambda *_: None)
    monkeypatch.setattr(engine, 'post_preflight', lambda *_: {
        'blocked_enrichment': [], 'mode_state': 'ok', 'drive_required': False,
        'drive_missing': False, 'dest': url, 'tab_label': '', 'site_label': ''})
    shown = [row['size'] for row in engine.serialize_queue()['rows']]
    engine.post_start(False, '', '', 'auto', '', '', '')
    deadline = time.time() + 60
    while time.time() < deadline and any(r['status'] == 'posting' for r in engine.rowstate):
        time.sleep(0.05)
    assert [r['status'] for r in engine.rowstate] == [expect] * len(photos), engine.rowstate
    return engine, shown


def profile(url, long_edge, **more):
    return {'url': url, 'max_width_landscape': long_edge, 'max_height_portrait': long_edge, **more}


PHOTOS = {'land.jpg': (3840, 2560), 'port.jpg': (2560, 3840), 'land.png': (3840, 2560)}


def test_a_4k_site_receives_4k_photographs(monkeypatch, tmp_path, site):
    url, sizes = site
    post_batch(monkeypatch, tmp_path, url, PHOTOS, {'mine': profile(url, 3840)})
    assert sizes == [(3840, 2560), (2560, 3840), (3840, 2560)]


def test_a_larger_photograph_comes_down_to_the_site_size_and_no_further(monkeypatch, tmp_path, site):
    url, sizes = site
    post_batch(monkeypatch, tmp_path, url, {'big.jpg': (5184, 3456)}, {'mine': profile(url, 3840)})
    assert sizes == [(3840, 2560)]


@pytest.mark.parametrize('extension, image_format, prepare', [
    ('png', 'PNG', True), ('webp', 'WEBP', True), ('png', 'PNG', False),
])
def test_solo_posts_native_thumbnails_from_the_sent_photo(
        monkeypatch, tmp_path, site, extension, image_format, prepare):
    import snap_thumbs

    if not prepare:
        def unavailable(*args, **kwargs):
            raise OSError('fixture cannot create thumbnails')
        monkeypatch.setattr(snap_thumbs, 'generate_thumbs', unavailable)

    url, sizes = site
    icc = ImageCms.ImageCmsProfile(ImageCms.createProfile('sRGB')).tobytes()
    post_batch(monkeypatch, tmp_path, url, {f'wide.{extension}': (1800, 1200)},
               {'mine': profile(url, 750)}, icc_profile=icc, alpha=True)
    assert sizes == [(750, 500)]
    if not prepare:
        assert not SOLO_THUMBS
        return
    assert set(SOLO_THUMBS) == {'square', 'aspect', 'medium'}
    for field, size in {'square': (400, 400), 'aspect': (750, 500), 'medium': (600, 400)}.items():
        [payload] = SOLO_THUMBS[field]
        with Image.open(io.BytesIO(payload)) as thumb:
            assert (thumb.format, thumb.size, thumb.info.get('icc_profile')) == (image_format, size, icc)
            assert thumb.mode == 'RGBA' and thumb.getpixel((0, 0))[3] == 71


@pytest.mark.parametrize('status', [413, 422])
def test_solo_retries_body_limit_with_only_the_original(monkeypatch, tmp_path, site, status):
    url, sizes = site
    SHRINKS[0]['limit_response'] = status
    post_batch(monkeypatch, tmp_path, url, {'wide.jpg': (1800, 1200)}, {'mine': profile(url, 750)})
    assert sizes == [(750, 500)]
    assert not SOLO_THUMBS


@pytest.mark.parametrize('exif_fails', [False, True])
def test_resized_batch_upload_keeps_embedded_colour(monkeypatch, tmp_path, site, exif_fails):
    from urllib.request import urlopen

    if exif_fails:
        def no_exif(*args):
            raise ValueError('EXIF fixture failure')
        monkeypatch.setattr(poster.exif_writer, 'build_exif_bytes', no_exif)
    url, sizes = site
    icc = ImageCms.ImageCmsProfile(ImageCms.createProfile('sRGB')).tobytes()
    post_batch(monkeypatch, tmp_path, url, {'wide.jpg': (1800, 1200)},
               {'mine': profile(url, 1200)}, expect='warning' if exif_fails else 'ok',
               icc_profile=icc)
    assert sizes == [(1200, 800)]
    with urlopen(url + '/kept/0.jpg', timeout=5) as response:
        with Image.open(io.BytesIO(response.read())) as uploaded:
            assert uploaded.info.get('icc_profile') == icc


def test_the_size_belongs_to_the_site_being_posted_to(monkeypatch, tmp_path, site):
    url, sizes = site
    post_batch(monkeypatch, tmp_path, url, {'a.jpg': (3840, 2560)},
               {'other': profile('https://another.example', 1200), 'mine': profile(url + '/', 2400)})
    assert sizes == [(2400, 1600)]


def test_two_sites_on_one_domain_keep_their_own_size(monkeypatch, tmp_path):
    saved = {'bad': profile('http://[', 700), 'blank': profile('', 800),
             'a': profile('https://shared.example/alice', 1200), 'b': profile('https://www.shared.example/bob/', 2400),
             'root': profile('https://shared.example', 3000)}
    monkeypatch.setattr(sybu_core.profile_manager, 'list_profiles', lambda: list(saved))
    monkeypatch.setattr(sybu_core.profile_manager, 'load_profile', saved.get)
    wide = lambda url: sybu_core.Engine.site_image_size(url)[0]['max_width_landscape']
    assert [wide('https://shared.example' + p) for p in ('/alice/', '/bob', '', '/carol')] == [1200, 2400, 3000, 3840]
    assert wide('') == 3840


def test_the_sharpening_saved_for_the_site_is_used(monkeypatch, tmp_path, site):
    """SS-2005. Every batch was sharpened on "auto", whatever was chosen."""
    url, _ = site
    from urllib.request import urlopen
    edge = Image.new('L', (2400, 1600), 90)
    edge.paste(170, (1200, 0, 2400, 1600))

    def sent(choice, size=1200):
        folder = tmp_path / f'{choice}-{size}'
        folder.mkdir()
        real = Image.new
        monkeypatch.setattr(Image, 'new', lambda mode, shape, colour=0: edge.convert(mode) if shape == (2400, 1600) else real(mode, shape, colour))
        before = len(kept_count)
        post_batch(monkeypatch, folder, url, {'a.png': (2400, 1600)},
                   {'mine': profile(url, size, **({'export_sharpen': choice} if choice else {}))})
        monkeypatch.setattr(Image, 'new', real)
        kept_count.append(1)
        with Image.open(io.BytesIO(urlopen(f'{url}/kept/{before}.jpg', timeout=5).read())) as picture:
            low, high = picture.convert('L').getextrema()
        return high - low

    kept_count = []
    off, low, medium, auto, nothing = (sent(c) for c in ('off', 'low', 'medium', 'auto', ''))
    assert off < low < medium and auto == nothing == low
    assert sent('medium', 2400) == 80, 'a photograph that was not made smaller is not sharpened'


def test_a_site_with_nothing_saved_is_not_shrunk(monkeypatch, tmp_path, site):
    url, sizes = site
    post_batch(monkeypatch, tmp_path, url, {'a.jpg': (3840, 2560), 'b.jpg': (2560, 3840)}, {})
    assert sizes == [(3840, 2560), (2560, 3840)]


def test_resize_off_sends_the_photograph_whole(monkeypatch, tmp_path, site):
    url, sizes = site
    post_batch(monkeypatch, tmp_path, url, {'a.jpg': (3840, 2560)},
               {'mine': profile(url, 1900, image_resize_enabled=False)})
    assert sizes == [(3840, 2560)]


def reported(wide, tall, resize=True):
    return {'resize': resize, 'max_width': wide, 'max_height': tall, 'recompress': True, 'jpeg_quality': 85}


def test_the_site_decides_and_the_saved_profile_does_not(monkeypatch, tmp_path, site):
    url, sizes = site
    engine, _ = post_batch(monkeypatch, tmp_path, url, {'a.jpg': (3840, 2560), 'b.jpg': (2560, 3840)},
                           {'mine': profile(url, 1900)}, reports=reported(3840, 3000))
    assert sizes == [(3840, 2560), (2000, 3000)]
    assert engine.posting_limits()['source'] == 'site' and 'from the site itself' in engine.posting_limits()['text']


def test_what_is_shown_is_what_is_sent_and_what_is_stored(monkeypatch, tmp_path, site):
    url, sizes = site
    engine, before = post_batch(monkeypatch, tmp_path, url,
                                {'land.jpg': (5184, 3456), 'port.jpg': (2560, 3840), 'land.png': (4000, 3000), 'small.jpg': (1200, 800)},
                                {}, reports=reported(3840, 3840))
    assert before == ['5184x3456\nposts at 3840x2560, quality 85', '2560x3840\nposts whole, quality 85',
                      '4000x3000\nposts at 3840x2880', '1200x800\nposts whole, quality 85']
    assert sizes == [(3840, 2560), (2560, 3840), (3840, 2880), (1200, 800)]
    after = [row['size'] for row in engine.serialize_queue()['rows']]
    assert after == ['5184x3456\nstored 3840x2560', '2560x3840\nstored 2560x3840',
                     '4000x3000\nstored 3840x2880', '1200x800\nstored 1200x800']


def test_a_site_that_shrinks_the_photograph_is_reported_loudly(monkeypatch, tmp_path, site):
    url, _ = site
    SHRINKS[0]['shrink_to'] = 1900
    engine, _ = post_batch(monkeypatch, tmp_path, url, {'a.jpg': (3840, 2560)}, {},
                           reports=reported(3840, 3840), expect='warning')
    row = engine.serialize_queue()['rows'][0]
    assert 'STORED IT AT 1900x1267, NOT THE 3840x2560' in row['message']
    assert row['size'] == '3840x2560\nstored 1900x1267'


def test_the_window_says_when_the_size_did_not_come_from_the_site(monkeypatch, tmp_path, site):
    url, _ = site
    engine, _ = post_batch(monkeypatch, tmp_path, url, {'a.jpg': (3840, 2560)}, {'mine': profile(url, 2400)})
    assert engine.posting_limits()['source'] == 'profile' and 'too old to say' in engine.posting_limits()['text']
    monkeypatch.setattr(sybu_core.profile_manager, 'list_profiles', lambda: [])
    assert engine.posting_limits()['source'] == 'default' and 'neither the site nor SNAP HQ' in engine.posting_limits()['text']


def test_the_size_is_on_screen_in_the_real_window(monkeypatch, tmp_path, site):
    monkeypatch.setenv('QT_QPA_PLATFORM', 'offscreen')
    from PySide6.QtWidgets import QApplication
    import sybu_qt
    app = QApplication.instance() or QApplication([])  # noqa: F841
    url, _ = site
    engine, _ = post_batch(monkeypatch, tmp_path, url, {'a.jpg': (5184, 3456)}, {}, reports=reported(3840, 3840))
    for key in ('sent_size', 'stored_size'):
        engine.rowstate[0].pop(key)
    window = sybu_qt.Window()
    window.timer.stop()
    window.engine = engine
    window._fill_queue()
    assert window.table.horizontalHeaderItem(13).text() == 'SIZE'
    assert window.table.item(0, 13).text() == '5184x3456\nposts at 3840x2560, quality 85'
    assert 'from the site itself' in window.posting_size.text()


def test_a_photograph_over_the_site_limit_is_said_before_and_not_sent(monkeypatch, tmp_path, site):
    url, sizes = site
    engine, before = post_batch(monkeypatch, tmp_path, url, {'a.jpg': (5184, 3456)}, {},
                                reports={**reported(3840, 3840, resize=False), 'max_pixels': 16000000}, expect='error')
    assert before == ["5184x3456\nTOO BIG: over the site's 16 megapixels"]
    assert sizes == []
    assert 'NOT SENT. 5184x3456 is 17.9 megapixels' in engine.serialize_queue()['rows'][0]['message']


def test_the_site_quality_is_used_and_a_bad_one_is_not(monkeypatch, tmp_path, site):
    url, _ = site
    seen = []
    real = poster.SnapSmackClient.post_image
    monkeypatch.setattr(poster.SnapSmackClient, 'post_image',
                        lambda self, *a, **k: seen.append(k.get('jpeg_quality')) or real(self, *a, **k))
    for sent, want in ((71, 71), (0, 92), (400, 92)):
        seen.clear()
        (tmp_path / str(sent)).mkdir()
        post_batch(monkeypatch, tmp_path / str(sent), url, {'a.jpg': (1200, 800)}, {},
                   reports={**reported(3840, 3840), 'jpeg_quality': sent})
        assert seen == [want], sent


def test_posted_is_not_green_when_the_stored_size_was_not_read_back(monkeypatch, tmp_path, site):
    url, _ = site
    monkeypatch.setattr(poster.SnapSmackClient, 'stored_size', lambda *a: ())
    engine, _ = post_batch(monkeypatch, tmp_path, url, {'a.jpg': (1200, 800)}, {},
                           reports=reported(3840, 3840), expect='warning')
    assert 'could not be checked' in engine.serialize_queue()['rows'][0]['message']


def test_a_caller_that_forgets_the_size_is_stopped():
    with pytest.raises(TypeError):
        poster.run_batch(client=None, entries=[], image_folder='', site_data=None,
                         default_category='', default_album='')

# ===== SNAPSMACK EOF =====
