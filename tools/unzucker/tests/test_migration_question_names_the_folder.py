"""A question that posts to a site names the folder when the site is in one.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import sys
from pathlib import Path
from types import SimpleNamespace

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import unzucker_core


@pytest.mark.parametrize("url,named", [
    ("https://example.com", "example.com"),
    ("https://example.com/", "example.com"),
    ("https://example.com/Alice/", "example.com/Alice"),
    ("https://example.com/alice", "example.com/alice"),
    ("example.com/Alice/api.php?route=x", "example.com/Alice"),
    ("", "your site"),
])
def test_the_migration_preview_names_the_site(url, named):
    engine = SimpleNamespace(
        posts=[SimpleNamespace(excluded=False)], tg_groups=[], config={},
        client=SimpleNamespace(base_url=url), site_data=object(), posting=False)
    assert unzucker_core.Session.migration_preview(engine)["dest"] == named
# ===== SNAPSMACK EOF =====
