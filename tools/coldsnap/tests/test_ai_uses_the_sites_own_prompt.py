# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""AI Fill uses the prompt saved for exactly the site being written for."""

import os
import sys

import pytest

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
for folder in (TOOL, os.path.join(TOOL, '..', '_shared')):
    if folder not in sys.path:
        sys.path.insert(0, folder)

import config
import snap_enrich
import snap_home
import snap_prompts
from coldsnap_qt.enrich_worker import EnrichWorker


@pytest.mark.parametrize('site,expected', [
    ('https://shared.example', 'root prompt'), ('https://shared.example/', 'root prompt'),
    ('https://shared.example/alice', 'alice prompt'), ('https://shared.example/Bob/', 'bob prompt'),
    ('https://shared.example/carol', 'last used'), ('', 'last used')])
def test_the_prompt_is_this_sites(monkeypatch, tmp_path, site, expected):
    snap_prompts.save({snap_home.site_key('https://shared.example' + folder): text for folder, text in
                       (('', 'root prompt'), ('/alice', 'alice prompt'), ('/Bob', 'bob prompt'))})
    monkeypatch.setattr(config, 'load', lambda: {'gemini_api_key': 'k', 'gemini_last_prompt': 'last used', 'url': ''})
    used = []
    monkeypatch.setattr(snap_enrich, 'enrich_image', lambda path, **k: used.append(k['custom_prompt']) or {})
    photo = tmp_path / 'a.jpg'
    photo.write_bytes(b'x')
    EnrichWorker({'url': site})._run([str(photo)])
    assert used == [expected]
# ===== SNAPSMACK EOF =====
