"""SS-2051. A batch loaded from a text manifest posted its titles and tags but left every
caption and every alt text blank: the manifest reader skipped CAPTION and ALT lines,
though the queue keeps both and the poster sends both.

Nothing here reads source text. A real manifest is loaded through Engine.load_manifest,
the same call the window makes, and posted through Engine.post_start to a local web
server; the caption and alt text that ARRIVE are read from the request.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import http.server
import json
import os
import re
import sys
import threading
import time

import pytest
from PIL import Image

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if HERE not in sys.path:
    sys.path.insert(0, HERE)

import manifest_parser  # noqa: E402
import poster           # noqa: E402
import sybu_core        # noqa: E402


MANIFEST = """---
FILE: one.jpg
TITLE: Harbour at dawn
TAGS: #harbour #dawn
CAPTION: Boats wait out the tide: the first ferry leaves at six.
ALT: Three small fishing boats on still water under a pale sky.
---
FILE: two.jpg
TITLE: No words here
TAGS: #quiet
---
"""


@pytest.fixture
def site():
    """A site that keeps the form fields of every post it is sent."""
    posts = []
    kept = []          # the photographs the site holds, so it can say what it stored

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
            mark = re.search(rb'boundary=([^;\r\n]+)', self.headers['Content-Type'].encode())[1]
            fields = {}
            for part in body.split(b'--' + mark):
                found = re.search(rb'name="([^"]+)"', part)
                if found and found[1] == b'img_file':
                    kept.append(part.split(b'\r\n\r\n', 1)[1].rsplit(b'\r\n', 1)[0])
                elif found and b'filename=' not in part:
                    fields[found[1].decode()] = part.split(b'\r\n\r\n', 1)[1].rsplit(b'\r\n', 1)[0].decode()
            posts.append(fields)
            self.send_response(200)
            self.end_headers()
            self.wfile.write(f'success:{len(posts)}:{len(posts)}'.encode())

        def log_message(self, *_):
            pass

    server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Receiver)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    yield f'http://127.0.0.1:{server.server_port}', posts
    server.shutdown()


def test_the_manifest_reader_keeps_caption_and_alt(tmp_path):
    path = tmp_path / 'batch.txt'
    path.write_text(MANIFEST, encoding='utf-8')
    entries = manifest_parser.parse(str(path)).entries
    assert [(e.file, e.caption, e.alt) for e in entries] == [
        ('one.jpg', 'Boats wait out the tide: the first ferry leaves at six.',
         'Three small fishing boats on still water under a pale sky.'),
        ('two.jpg', '', ''),
    ]


def test_a_manifest_batch_posts_its_caption_and_alt_text(monkeypatch, tmp_path, site):
    url, posts = site
    monkeypatch.setenv('SNAPSMACK_HOME', str(tmp_path / 'home'))
    folder = tmp_path / 'photos'
    folder.mkdir()
    for name in ('one.jpg', 'two.jpg'):
        Image.new('RGB', (800, 600), 'grey').save(folder / name)
    manifest = tmp_path / 'batch.txt'
    manifest.write_text(MANIFEST, encoding='utf-8')

    monkeypatch.setattr(sybu_core.profile_manager, 'list_profiles', lambda: [])
    monkeypatch.setattr(sybu_core.profile_manager, 'load_profile', lambda name: None)
    engine = sybu_core.Engine()
    monkeypatch.setattr(engine, 'ensure_recovery', lambda *_: None)
    engine.load_manifest(str(manifest), str(folder))
    engine.client = poster.SnapSmackClient(url, 'test-key')
    engine.site_data = poster.SiteData(image={})
    for row in engine.rowstate:
        row['selected'] = True
    monkeypatch.setattr(engine, 'post_preflight', lambda *_: {
        'blocked_enrichment': [], 'mode_state': 'ok', 'drive_required': False,
        'drive_missing': False, 'dest': url, 'tab_label': '', 'site_label': ''})
    engine.post_start(False, '', '', 'auto', '', '', '')
    deadline = time.time() + 60
    while time.time() < deadline and any(r['status'] == 'posting' for r in engine.rowstate):
        time.sleep(0.05)
    assert [r['status'] for r in engine.rowstate] == ['ok', 'ok'], engine.rowstate

    assert len(posts) == 2
    assert posts[0]['alt'] == 'Three small fishing boats on still water under a pale sky.'
    assert 'Boats wait out the tide: the first ferry leaves at six.' in posts[0]['desc']
    assert posts[1]['alt'] == ''
    assert 'Boats wait' not in posts[1].get('desc', '')

# ===== SNAPSMACK EOF =====
