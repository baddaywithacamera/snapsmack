"""Regression tests for SS-1261: GYSS Sort empty state points to Library -> Browse local copy."""

import os
import sys

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

from PySide6.QtWidgets import QApplication, QLabel, QPushButton

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", ".."))
TOOL = os.path.join(ROOT, "tools", "gyss")
SHARED = os.path.join(ROOT, "tools", "_shared")
for d in (SHARED, TOOL):
    if d not in sys.path:
        sys.path.insert(0, d)

import gyss_qt  # noqa: E402


def test_sort_empty_state_explains_library_and_navigates_there():
    app = QApplication.instance() or QApplication([])
    win = gyss_qt.Window()
    try:
        win.show()
        win.show_page(1)
        app.processEvents()

        assert win.sort_empty.isVisible()
        assert not win.sort_workspace.isVisible()

        labels = " ".join(lbl.text() for lbl in win.sort_empty.findChildren(QLabel))
        assert "Library" in labels
        assert "BROWSE LOCAL COPY" in labels

        nav_btn = next(
            btn for btn in win.sort_empty.findChildren(QPushButton)
            if "LIBRARY" in btn.text().upper()
        )
        nav_btn.click()
        app.processEvents()
        assert win.pages.currentIndex() == 0

        # Once photos are loaded into Sort, the workspace replaces the empty card.
        win.photos = [{"id": 1, "title": "First", "orientation": 0}]
        win.begin_sort()
        app.processEvents()
        assert win.pages.currentIndex() == 1
        assert not win.sort_empty.isVisible()
        assert win.sort_workspace.isVisible()
    finally:
        win.close()

# ===== SNAPSMACK EOF =====
