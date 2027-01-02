# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""SS-1977: when New Post refuses a photograph, the post says why, not "422 Client Error"."""

import os
import sys

import requests
from PIL import Image

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
if TOOL not in sys.path:
    sys.path.insert(0, TOOL)

import sumna_offline as O
import sumna_post


def send(tmp_path, monkeypatch, status, text):
    photo = tmp_path / 'a.jpg'
    Image.new('RGB', (60, 40), 'red').save(photo)
    reply = requests.Response()
    reply.status_code, reply._content, reply.url = status, text.encode('utf-8'), 'https://site.example/smack-post-solo.php'
    conn = sumna_post.SumnaConnection('https://site.example', 'k' * 64)
    monkeypatch.setattr(conn.session, 'post', lambda *a, **k: reply)
    monkeypatch.setattr(conn.session, 'get', lambda *a, **k: (_ for _ in ()).throw(requests.ConnectionError()))
    draft = O.Draft(draft_id='d', mode=O.MODE_SOLO, kind=O.KIND_SOLO, title='A')
    draft.images = [O.DraftImage(local_path=str(photo), original_path=str(photo))]
    return sumna_post.SoloPoster(conn).sync_solo(draft)


def test_the_sites_reason_is_shown(tmp_path, monkeypatch):
    why = 'Image is 5184\u00d73456 (17.9 MP). SNAPSMACK accepts display images up to 16 MP.'
    result = send(tmp_path, monkeypatch, 422, why)
    assert result.ok is False
    assert why in result.message
    assert '422' not in result.message and 'network' not in result.message


def test_another_failure_is_reported_as_before(tmp_path, monkeypatch):
    result = send(tmp_path, monkeypatch, 500, 'broken')
    assert result.ok is False and result.message.startswith('network error: 500')
# ===== SNAPSMACK EOF =====
