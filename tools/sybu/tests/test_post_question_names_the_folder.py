"""A question that posts to a site names the folder when the site is in one.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import sys
from pathlib import Path
from types import SimpleNamespace

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import sybu_core


@pytest.mark.parametrize("url,named", [
    ("https://example.com", "example.com"),
    ("https://example.com/", "example.com"),
    ("https://example.com/Alice/", "example.com/Alice"),
    ("https://example.com/alice", "example.com/alice"),
    ("example.com/Alice/api.php?route=x", "example.com/Alice"),
    ("", "your site"),
])
def test_the_preflight_names_the_site(url, named):
    engine = SimpleNamespace(
        client=SimpleNamespace(base_url=url), config={"url": url},
        site_data=SimpleNamespace(site_mode="photoblog"),
        entries=[SimpleNamespace(file="a.jpg")], rowstate=[{"selected": True}],
        enrichment_warnings={}, _warn_key=lambda entry: entry.file)
    assert sybu_core.Engine.post_preflight(engine, False, False)["dest"] == named
# ===== SNAPSMACK EOF =====
