"""SNAP HQ shows every tile without scrolling in any window tall enough for it.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

The launcher grows with the window. The growth was divided by a fixed 704 pixels
while the tiles had come to need more, so on a maximised 1920x1080 screen it grew
44 pixels too tall and scrolled.
"""

import os
import pathlib
import sys

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
HUB = pathlib.Path(__file__).resolve().parents[1]
for folder in (HUB, HUB.parent / "_shared"):
    if str(folder) not in sys.path:
        sys.path.insert(0, str(folder))


def test_nothing_scrolls_once_the_window_is_tall_enough(monkeypatch, tmp_path):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path))
    from PySide6.QtCore import QSettings
    from PySide6.QtWidgets import QApplication
    import qt_main

    QSettings.setDefaultFormat(QSettings.IniFormat)
    monkeypatch.setattr(qt_main, "QSettings", lambda *_: QSettings(
        str(tmp_path / "hq.ini"), QSettings.IniFormat))
    monkeypatch.setattr(qt_main.Window, "_check_in_device", lambda self: None)
    app = QApplication.instance() or QApplication([])
    app.setStyle("Fusion")
    app.setStyleSheet(qt_main.STYLE)
    window = qt_main.Window()
    window.show()
    try:
        full = window._design_height
        heights = list(range(full, full + 420, 7))
        scrolled = []
        grew = 1.0
        for width in (1366, 1920, 2560):
            for height in heights + heights[::-1]:  # growing, then shrinking
                window.resize(width, height)
                for _ in range(4):
                    app.processEvents()
                grew = max(grew, window._scale)
                over = window.scroll.verticalScrollBar().maximum()
                if over:
                    scrolled.append((width, height, over))
        assert not scrolled, scrolled[:5]
        assert grew > 1.3, "the launcher must still grow on a large screen"
    finally:
        window.close()
        app.setStyleSheet("")

# ===== SNAPSMACK EOF =====
