"""A question that posts to a site names the folder when the site is in one.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
snap_confirm = pytest.importorskip("snap_confirm", reason="tkinter is not installed")


@pytest.fixture
def asked(monkeypatch):
    said = []
    monkeypatch.setattr(snap_confirm.messagebox, "askyesno",
                        lambda title, body, **_kw: said.append(body) or True)
    return said


@pytest.mark.parametrize("url,named", [
    ("https://example.com", "example.com"),
    ("https://example.com/", "example.com"),
    ("https://example.com/Alice/", "example.com/Alice"),
    ("https://example.com/alice", "example.com/alice"),
    ("example.com/Alice/api.php?route=x", "example.com/Alice"),
    ("", "your site"),
])
def test_a_post_question_names_the_site(asked, url, named):
    assert snap_confirm.confirm_post(url, 2, item="photo", action="Publish")
    assert asked == [f"Publish 2 photos to {named}?"]


def test_two_folders_on_one_domain_are_two_destinations(asked):
    urls = ["https://example.com/Alice", "https://example.com/alice", "https://example.com/Alice/"]
    assert snap_confirm.confirm_targets(urls, headline="Apply 3 decisions")
    assert asked == ["Apply 3 decisions\n\nDestination: 2 sites:\n  • example.com/Alice\n  • example.com/alice"]
# ===== SNAPSMACK EOF =====
