# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""SYBU 0.7.89: the Queue window does not scroll around a table that already scrolls.

Sean, 2026-12-19: "i now have a scrolling window inside a scrolling window in
sybu". Since 0.7.68 every page was given its full preferred height; on Queue
that is the table asking for every row, so at the normal window size the whole
page scrolled as well as the table. Queue keeps the pre-0.7.68 floor (minimum
height only). Post keeps the 0.7.68 floor, because its buttons need it.
"""

import os
import sys

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
for p in (TOOL, os.path.join(TOOL, "..", "_shared")):
    if p not in sys.path:
        sys.path.insert(0, p)
os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")


def _window(width, height, rows=12):
    from PySide6.QtWidgets import QApplication, QTableWidgetItem
    import sybu_qt
    app = QApplication.instance() or QApplication([])
    w = sybu_qt.Window()
    # The real app's stylesheet (bigger buttons, a toolbar that wraps to two
    # rows). Without it the page measures ~80 px short and the test lies: that
    # is how the first 0.7.89 passed here and still scrolled in the real exe.
    w.setStyleSheet(sybu_qt.STYLE)
    w.table.setRowCount(rows)
    for r in range(rows):
        w.table.setItem(r, 3, QTableWidgetItem(f"row {r}"))
        w.table.setRowHeight(r, 118)
    w.resize(width, height)
    w.show()
    for _ in range(6):
        app.processEvents()
    return app, w


def _settle(app):
    for _ in range(6):
        app.processEvents()


def test_queue_page_does_not_scroll_at_the_normal_window_size():
    app, w = _window(1420, 880)
    w._show(1)
    _settle(app)
    queue = w.pages.widget(1)
    assert queue.verticalScrollBar().maximum() == 0, "the Queue window scrolls around its table"
    # The rows still scroll, inside the table.
    assert w.table.verticalScrollBar().maximum() > 0
    w.close()


def test_post_page_keeps_its_preferred_height_so_buttons_are_not_squashed():
    app, w = _window(1420, 880)
    w._show(0)
    _settle(app)
    post = w.pages.widget(0)
    host = post.widget()
    assert host.height() >= host.sizeHint().height()
    w.close()

def test_review_columns_keep_a_minimum_and_use_wider_windows():
    app, w = _window(1040, 700)
    w._show(1)
    _settle(app)
    columns = (2, 3, 4, 5, 6)
    minimum = (135, 130, 180, 160, 120)
    assert tuple(w.table.columnWidth(column) for column in columns) == minimum
    assert w.table.horizontalScrollBar().maximum() > 0

    w.resize(2560, 1080)
    _settle(app)
    assert all(w.table.columnWidth(column) > width for column, width in zip(columns, minimum))
    assert w.table.horizontalScrollBar().maximum() == 0

    w.resize(1040, 700)
    _settle(app)
    assert tuple(w.table.columnWidth(column) for column in columns) == minimum
    w.close()


# ===== SNAPSMACK EOF =====
