"""Every question that changes the live site says which site.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import os
import sys
import time

import pytest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
pytest.importorskip("PySide6")
import gyss_qt
from PySide6.QtCore import Qt
from PySide6.QtWidgets import QApplication, QListWidget, QListWidgetItem

SITE = "https://example.com/Alice"


class Window:
    """The parts of the real window these three questions use."""

    def __init__(self):
        self.profile = {"site_url": SITE}
        self.gram_loaded = time.time()
        self.organizer_photos = {1: {"id": 1, "organization_dirty": True}}
        self.gram = QListWidget()
        self.gram.setSelectionMode(QListWidget.ExtendedSelection)
        for number in (1, 2):
            item = QListWidgetItem(str(number))
            item.setData(Qt.UserRole, {"id": number})
            self.gram.addItem(item)
        self.gram.selectAll()
        self.started = 0

    def require_api(self):
        return True

    def run(self, *_args):
        self.started += 1


@pytest.mark.parametrize("action", ["publish_organization", "push_grid", "carousel"])
def test_the_question_names_the_site_and_no_changes_nothing(monkeypatch, action):
    app = QApplication.instance() or QApplication([])
    asked = []
    monkeypatch.setattr(gyss_qt.QMessageBox, "question",
                        lambda _parent, _title, text, *_rest: asked.append(text) or gyss_qt.QMessageBox.No)
    window = Window()
    owner = next(value for value in vars(gyss_qt).values() if isinstance(value, type) and action in vars(value))
    getattr(owner, action)(window)
    assert len(asked) == 1 and f"\n{SITE}?" in asked[0]
    assert window.started == 0
    assert app is not None
# ===== SNAPSMACK EOF =====
