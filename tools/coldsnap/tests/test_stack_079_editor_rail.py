"""COLD STACK keyboard and rail regressions for SS-1664/1665."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

import pytest
from PySide6.QtCore import QMimeData, Qt
from PySide6.QtTest import QTest
from PySide6.QtWidgets import QApplication, QPushButton, QScrollArea, QWidget

from coldsnap_qt.body_editor import BodyEditor
from coldsnap_qt.mode_stack import StackMode
from sumna_offline import DraftImage


@pytest.fixture
def app():
    return QApplication.instance() or QApplication([])


def test_stack_caption_has_distinct_paragraph_and_line_breaks(app):
    stack = StackMode(lambda: {})
    editor = stack.caption_edit.editor
    QTest.keyClicks(editor, "First")
    QTest.keyClick(editor, Qt.Key_Return)
    QTest.keyClick(editor, Qt.Key_Return)
    QTest.keyClicks(editor, "Second")
    QTest.keyClick(editor, Qt.Key_Return, Qt.ShiftModifier)
    QTest.keyClicks(editor, "Third")
    assert stack.caption_edit.toPlainText() == "First\n\nSecond\nThird"

    pasted = QMimeData()
    pasted.setText("One\r\n\r\n \r\nTwo\nThree")
    editor.selectAll()
    editor.insertFromMimeData(pasted)
    assert stack.caption_edit.toPlainText() == "One\n\nTwo\nThree"

    default = BodyEditor(rich=False)
    QTest.keyClicks(default.editor, "First")
    QTest.keyClick(default.editor, Qt.Key_Return)
    QTest.keyClicks(default.editor, "Second")
    assert default.toPlainText() == "First\nSecond"


@pytest.mark.parametrize("width,height", [(1366, 768), (1600, 900), (1920, 1080)])
@pytest.mark.parametrize("mode", ["carousel", "trigram"])
def test_stack_photo_controls_fit_the_fixed_rail(app, mode, width, height):
    stack = StackMode(lambda: {})
    stack.resize(width, height)
    stack._kind_btns[mode].setChecked(True)
    make = lambda: [DraftImage(is_cover=i == 0) for i in range(10)]
    if mode == "carousel":
        stack._work_images = make()
    else:
        stack._trig_slots = [make() for _ in range(3)]
    stack._render_strip()
    stack.photos_sec.set_expanded(True)
    stack.show()
    app.processEvents()
    body = stack.photos_sec.body
    controls = [button for button in body.findChildren(QPushButton) if button.text() in ("◀", "▶", "✕")]
    assert len(controls) == (30 if mode == "carousel" else 90)
    rail = stack.findChild(QWidget, "Rail")
    viewport = rail.findChild(QScrollArea).viewport()
    assert rail.width() == 310
    if mode == "trigram":
        controls += [stack.band_host.itemAt(i).widget() for i in range(stack.band_host.count())]
    for control in controls:
        position = control.mapTo(viewport, control.rect().topLeft()).x()
        assert 0 <= position and position + control.width() <= viewport.width()
    stack.close()


# ===== SNAPSMACK EOF =====
