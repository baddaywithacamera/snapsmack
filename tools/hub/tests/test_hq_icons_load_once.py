"""Resizing SNAP HQ never reads a tile's icon from disk again (SS-2257).

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

Every tile re-read and decoded its icon on each scale step, which froze the
window for about half a second a step.
"""

import os
import pathlib
import sys

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
HUB = pathlib.Path(__file__).resolve().parents[1]
for folder in (HUB, HUB.parent / "_shared"):
    if str(folder) not in sys.path:
        sys.path.insert(0, str(folder))


def test_a_scale_step_reads_no_icon_and_draws_the_same_one(monkeypatch, tmp_path):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path))
    from PySide6.QtCore import Qt
    from PySide6.QtGui import QPixmap
    from PySide6.QtWidgets import QApplication
    import qt_main

    app = QApplication.instance() or QApplication([])
    card = qt_main.ToolCard("SNAP SLAPPER", "Photo editor", [])
    try:
        assert card.icon_path, "this tile must have an icon file, or nothing is tested"
        wanted = {size: QPixmap(card.icon_path).scaled(
            size, size, Qt.KeepAspectRatio, Qt.SmoothTransformation).toImage()
            for size in (38, 48, 57)}
        reads = []

        def reading(*args):
            reads.append(args)
            return QPixmap(*args)

        monkeypatch.setattr(qt_main, "QPixmap", reading)
        for scale, size in ((1.25, 48), (1.5, 57), (1.0, 38)):
            card.apply_scale(scale)
            assert card.icon.pixmap().toImage() == wanted[size], scale
        assert reads == []
    finally:
        card.deleteLater()
        app.processEvents()

# ===== SNAPSMACK EOF =====
