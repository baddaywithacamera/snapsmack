"""SS-1492: Backspace after a photo, driven by real key presses.

test_ss1492_ss1493_biggie.py calls canvas.keyPressEvent() and canvas.undo()
directly and calls TakeMode._changed() by hand after each step. This one sends
the keys the way the owner does, through Qt's event dispatch to the focused
BIGGIE canvas (QTest.keyClick: Backspace, Backspace, Ctrl+Z), and leaves the
tray to follow the document's own change signal. It also checks the photo comes
back at the same place: the same asset between the same two paragraphs, with
both paragraphs' words unchanged.

Closure in the ticket: the first Backspace at a block boundary next to an image
selects the image; only a second Backspace removes it; Ctrl+Z restores a removed
image to the same position and the tray state follows.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""

import os
import sys

import pytest
from PIL import Image
from PySide6.QtCore import Qt
from PySide6.QtGui import QTextCursor
from PySide6.QtTest import QTest
from PySide6.QtWidgets import QApplication

_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if _ROOT not in sys.path:
    sys.path.insert(0, _ROOT)

from coldsnap_qt import theme
from coldsnap_qt.mode_take import TakeMode
from parity_capture import isolated_settings

ABOVE = "Opening paragraph above the photograph."
BELOW = "Closing paragraph after the photograph."


def _settle(app):
    for _ in range(5):
        app.processEvents()
        QTest.qWait(20)


def _shape(canvas):
    return [(b["type"], b.get("text") or b.get("asset_uuid") or "") for b in canvas.to_blocks()]


@pytest.mark.parametrize("key", [Qt.Key_Backspace, Qt.Key_Delete])
def test_real_keys_select_then_remove_then_ctrl_z_restores_in_place(tmp_path, monkeypatch, key):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    app = QApplication.instance() or QApplication([])
    app.setStyleSheet(theme.stylesheet())
    photo = tmp_path / "hero.jpg"
    Image.new("RGB", (600, 400), (40, 110, 180)).save(str(photo), "JPEG")

    with isolated_settings(tmp_path):
        mode = TakeMode(lambda: {"url": "https://example.com"})
        mode.resize(1400, 900)
        mode.show()
        _settle(app)
        mode._clear()
        try:
            mode._add_photo_paths([str(photo)], insert=False)
            uid = mode._bucket[0].asset_uuid
            canvas = mode.body.canvas
            canvas.from_blocks([
                {"type": "para", "text": ABOVE},
                {"type": "image", "img_id": f"asset:{uid}", "asset_uuid": uid, "width_ratio": 1.0},
                {"type": "para", "text": BELOW},
            ])
            mode._changed()
            _settle(app)
            placed = [("para", ABOVE), ("image", uid), ("para", BELOW)]
            assert _shape(canvas) == placed
            assert 0 in mode._used_photo_indices()
            assert "0 left" in mode.photos_sec.header.text()

            # Caret at the start of the paragraph AFTER the photo (Backspace), or
            # at the end of the paragraph BEFORE it (Delete, the mirror case).
            doc = canvas.document()
            image_block = doc.begin().next()
            cur = QTextCursor(image_block.next() if key == Qt.Key_Backspace else doc.begin())
            cur.movePosition(QTextCursor.StartOfBlock if key == Qt.Key_Backspace
                             else QTextCursor.EndOfBlock)
            canvas.setTextCursor(cur)
            canvas.setFocus()
            _settle(app)

            # First key press: the photo is selected, nothing is removed or joined.
            QTest.keyClick(canvas, key)
            _settle(app)
            assert _shape(canvas) == placed
            assert canvas._selected_block_pos == image_block.position()
            assert 0 in mode._used_photo_indices()
            assert "0 left" in mode.photos_sec.header.text()

            # Second key press: the photo is removed and goes back to the tray.
            QTest.keyClick(canvas, key)
            _settle(app)
            assert _shape(canvas) == [("para", ABOVE), ("para", BELOW)]
            assert 0 not in mode._used_photo_indices()
            assert "1 left" in mode.photos_sec.header.text()

            # Ctrl+Z: the same photo is back between the same two paragraphs,
            # and it leaves the tray again.
            QTest.keyClick(canvas, Qt.Key_Z, Qt.ControlModifier)
            _settle(app)
            assert _shape(canvas) == placed
            assert 0 in mode._used_photo_indices()
            assert "0 left" in mode.photos_sec.header.text()
        finally:
            mode.close()
            mode.deleteLater()
            app.processEvents()


# ===== SNAPSMACK EOF =====
