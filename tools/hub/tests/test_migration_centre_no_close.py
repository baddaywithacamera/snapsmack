"""Migration Centre has no CLOSE button; Esc and the title-bar X close it (Sean, 2026-12-19).

With the button row gone the dialog opens at the height the tiles need, so the
tile panel is not stretched and no gap opens above the first row of tiles.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

import os
import sys

HUB = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
for p in (HUB, os.path.join(HUB, "..", "_shared")):
    if p not in sys.path:
        sys.path.insert(0, p)
os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")


_OLD_STYLE = None


def setup_module(module):
    # HQ applies its stylesheet to the whole app before any dialog is built;
    # sizes measured without it are wrong. Restored for the other test files.
    global _OLD_STYLE
    from PySide6.QtWidgets import QApplication
    import qt_main
    app = QApplication.instance() or QApplication([])
    _OLD_STYLE = app.styleSheet()
    app.setStyleSheet(qt_main.STYLE)


def teardown_module(module):
    from PySide6.QtWidgets import QApplication
    QApplication.instance().setStyleSheet(_OLD_STYLE or "")


def _dialog():
    from PySide6.QtWidgets import QApplication
    import qt_main
    app = QApplication.instance()
    d = qt_main.MigrationDialog()
    d.show()
    for _ in range(8):
        app.processEvents()
    return app, d


def test_no_close_button():
    from PySide6.QtWidgets import QPushButton
    app, d = _dialog()
    labels = [b.text().strip().upper() for b in d.findChildren(QPushButton)]
    assert "CLOSE" not in labels
    d.close()


def test_tiles_are_not_stretched_into_a_gap():
    app, d = _dialog()
    assert d.section.height() == d.section.sizeHint().height()
    d.close()


def test_escape_closes_it():
    from PySide6.QtCore import Qt
    from PySide6.QtTest import QTest
    app, d = _dialog()
    QTest.keyClick(d, Qt.Key_Escape)
    app.processEvents()
    assert not d.isVisible()


def test_title_bar_x_closes_it():
    app, d = _dialog()
    assert d.close() is True
    app.processEvents()
    assert not d.isVisible()

# ===== SNAPSMACK EOF =====
