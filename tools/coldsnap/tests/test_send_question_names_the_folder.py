"""A question that posts to a site names the folder when the site is in one.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import pytest

pytest.importorskip("PySide6")
from PySide6.QtWidgets import QApplication, QMessageBox

from coldsnap_qt import widgets


@pytest.mark.parametrize("url,named,button", [
    ("https://example.com/", "example.com", "SEND TO EXAMPLE.COM"),
    ("https://example.com/Alice/", "example.com/Alice", "SEND TO EXAMPLE.COM/Alice"),
    ("https://example.com/alice", "example.com/alice", "SEND TO EXAMPLE.COM/alice"),
    ("", "your site", "SEND TO YOUR SITE"),
])
def test_the_question_and_its_button_name_the_site(monkeypatch, url, named, button):
    app = QApplication.instance() or QApplication([])
    seen = []
    monkeypatch.setattr(QMessageBox, "exec", lambda box: seen.append(
        (box.text(), [b.text() for b in box.buttons()])))
    assert widgets.confirm_post(None, url, 2) is False
    text, buttons = seen[0]
    assert text == f"Send 2 posts to {named}?"
    assert button in buttons
    assert app is not None
# ===== SNAPSMACK EOF =====
