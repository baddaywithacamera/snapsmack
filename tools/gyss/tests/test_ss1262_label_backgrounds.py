"""Regression tests for SS-1262: GYSS labels match parent surfaces while badges stay styled."""

from pathlib import Path
import sys

from PySide6.QtCore import QPoint
from PySide6.QtGui import QColor
from PySide6.QtWidgets import QApplication, QLabel, QStackedWidget

GYSS_DIR = Path(__file__).resolve().parents[1]
if str(GYSS_DIR) not in sys.path:
    sys.path.insert(0, str(GYSS_DIR))

import gyss_qt  # noqa: E402


def _sample_bg(root, widget, ox=1, oy=1):
    img = root.grab().toImage()
    pt = widget.mapTo(root, QPoint(ox, oy))
    return QColor(img.pixel(pt)).name().lower()


def test_labels_and_badges_across_gyss_screens():
    app = QApplication.instance() or QApplication([])
    app.setStyleSheet(gyss_qt.STYLE)

    win = gyss_qt.Window()
    win.show()
    app.processEvents()

    # Sidebar title + eyebrow sit on #090c0a, not #0d120f.
    sidebar_labels = [w for w in win.findChildren(QLabel) if w.objectName() in ("Eyebrow", "Title") and w.parentWidget() and w.parentWidget().objectName() == "Sidebar"]
    assert sidebar_labels
    for lbl in sidebar_labels:
        assert _sample_bg(win, lbl) == "#090c0a"

    # Intentionally styled #Good badge keeps its #142611 fill inside its border.
    good_badges = [w for w in win.findChildren(QLabel) if w.objectName() == "Good"]
    assert good_badges
    assert _sample_bg(win, good_badges[0], 4, 4) == "#142611"

    # Selected photograph card title on Sort sits on #18231c Card, not #0d120f.
    # Switch through all 5 screens (Sort, Library, Grid, Images, Sites) at default size.
    stack = win.findChild(QStackedWidget)
    assert stack is not None and stack.count() >= 5
    for idx in range(stack.count()):
        stack.setCurrentIndex(idx)
        app.processEvents()
        page = stack.currentWidget()
        card_titles = [
            w for w in page.findChildren(QLabel)
            if w.objectName() == "Title" and w.parentWidget() and w.parentWidget().objectName() == "Card"
        ]
        for title in card_titles:
            if title.isVisible():
                assert _sample_bg(title.parentWidget(), title, max(1, title.width() - 2), 1) == "#18231c"

    selected_titles = [
        w for w in win.findChildren(QLabel)
        if w.text() == "Selected photograph"
    ]
    assert selected_titles
    stack.setCurrentIndex(0)
    app.processEvents()
    assert _sample_bg(selected_titles[0].parentWidget(), selected_titles[0], max(1, selected_titles[0].width() - 2), 1) == "#18231c"
    win.close()
# ===== SNAPSMACK EOF =====
