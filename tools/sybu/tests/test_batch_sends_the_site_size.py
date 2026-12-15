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


@pytest.fixture
def site():
    """A site that keeps the size of every photograph it is sent."""
    sizes = []
    kept = []

    class Receiver(http.server.BaseHTTPRequestHandler):
        def do_GET(self):
            self.send_response(200)
            self.end_headers()
            self.wfile.write(kept[0])

        def do_POST(self):
            body = self.rfile.read(int(self.headers['Content-Length']))
            mark = re.search(rb'boundary=([^;\r\n]+)', self.headers['Content-Type'].encode())[1]
            for part in body.split(b'--' + mark):
                if b'name="img_file"' in part:
                    picture = part.split(b'\r\n\r\n', 1)[1].rsplit(b'\r\n', 1)[0]
                    sizes.append(Image.open(io.BytesIO(picture)).size)
                    kept.append(picture)
            self.send_response(200)
            self.end_headers()
            self.wfile.write(b'success')

        def log_message(self, *_):
            pass

    server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Receiver)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    yield f'http://127.0.0.1:{server.server_port}', sizes
    server.shutdown()


def post_batch(monkeypatch, tmp_path, url, photos, profiles, expect='ok', icc_profile=None):
    """Press Post: the engine's own call, with only its saved profiles supplied."""
    monkeypatch.setattr(sybu_core.profile_manager, 'list_profiles', lambda: list(profiles))
    monkeypatch.setattr(sybu_core.profile_manager, 'load_profile', lambda name: profiles.get(name))
    for name, size in photos.items():
        Image.new('RGB', size, 'grey').save(tmp_path / name, icc_profile=icc_profile)
    engine = sybu_core.Engine()
    engine.client = poster.SnapSmackClient(url, 'test-key')
    engine.site_data = poster.SiteData()
    engine.entries = [poster.ManifestEntry(file=name, title=f'Photo {i}', tags='', colors='')
                      for i, name in enumerate(photos)]
    engine.rowstate = [{'selected': True, 'status': '', 'message': ''} for _ in photos]
    engine.image_folder = str(tmp_path)
    monkeypatch.setattr(engine, 'ensure_recovery', lambda *_: None)
    monkeypatch.setattr(engine, 'post_preflight', lambda *_: {
        'blocked_enrichment': [], 'mode_state': 'ok', 'drive_required': False,
        'drive_missing': False, 'dest': url, 'tab_label': '', 'site_label': ''})
    engine.post_start(False, '', '', 'auto', '', '', '')
    deadline = time.time() + 60
    while time.time() < deadline and any(r['status'] == 'posting' for r in engine.rowstate):
        time.sleep(0.05)
    assert [r['status'] for r in engine.rowstate] == [expect] * len(photos), engine.rowstate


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


def test_a_site_with_nothing_saved_is_not_shrunk(monkeypatch, tmp_path, site):
    url, sizes = site
    post_batch(monkeypatch, tmp_path, url, {'a.jpg': (3840, 2560), 'b.jpg': (2560, 3840)}, {})
    assert sizes == [(3840, 2560), (2560, 3840)]


def test_resize_off_sends_the_photograph_whole(monkeypatch, tmp_path, site):
    url, sizes = site
    post_batch(monkeypatch, tmp_path, url, {'a.jpg': (3840, 2560)},
               {'mine': profile(url, 1900, image_resize_enabled=False)})
    assert sizes == [(3840, 2560)]


def test_a_caller_that_forgets_the_size_is_stopped():
    with pytest.raises(TypeError):
        poster.run_batch(client=None, entries=[], image_folder='', site_data=None,
                         default_category='', default_album='')

# ===== SNAPSMACK EOF =====
