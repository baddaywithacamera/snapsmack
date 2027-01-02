# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""Nothing in the right-hand panel runs off its edge (SS-1665)."""

import os
import sys

import pytest

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
if TOOL not in sys.path:
    sys.path.insert(0, TOOL)

from PySide6.QtCore import QEvent, QPoint
from PySide6.QtGui import QFontDatabase
from PySide6.QtWidgets import QApplication, QScrollArea, QWidget

import sumna_offline as O
from coldsnap_qt import mode_solo, theme
from coldsnap_qt.drafts_panel import default_draft_row
from coldsnap_qt.mode_solo import SoloMode
from coldsnap_qt.mode_stack import StackMode
from coldsnap_qt.widgets import Accordion, breakable

LONG = '20261130_a_long_photo_file_name_from_the_camera_0001_edited.jpg'


@pytest.fixture
def app():
    app = QApplication.instance() or QApplication([])
    for name in ('segoeui', 'segoeuib', 'seguisb'):
        QFontDatabase.addApplicationFont('C:/Windows/Fonts/%s.ttf' % name)
    before = app.styleSheet()
    app.setStyleSheet(theme.stylesheet())
    yield app
    app.setStyleSheet(before)


def cut_off(app, mode):
    """Everything visible in the panel whose right edge is past the panel's."""
    for section in mode.findChildren(Accordion):
        section.set_expanded(True)
    mode.resize(1900, 900)
    mode.show()
    app.sendPostedEvents(None, QEvent.DeferredDelete)
    for _ in range(6):
        app.processEvents()
    view = mode.findChild(QWidget, 'Rail').findChild(QScrollArea)
    edge = view.viewport().width()
    return [(type(w).__name__, w.objectName(), w.mapTo(view.viewport(), QPoint(0, 0)).x() + w.width(), w.minimumSizeHint().width(), edge)
            for w in view.widget().findChildren(QWidget)
            if w.isVisible() and w.mapTo(view.viewport(), QPoint(0, 0)).x() + w.width() > edge]


def test_one_photo_with_a_long_name_a_long_album_and_a_failed_post(app, monkeypatch, tmp_path):
    monkeypatch.setattr(mode_solo, 'load_pixmap', lambda *a: None)
    monkeypatch.setattr('coldsnap_qt.pickers.pick_image', lambda *a, **k: str(tmp_path / LONG))
    mode = SoloMode(lambda: {})
    try:
        for picker in (mode.cat_edit, mode.album_edit):
            picker.addItem('A rather long album name that an owner might really use')
        mode._choose_image()
        draft = O.Draft(draft_id='d', mode=O.MODE_SOLO, kind=O.KIND_SOLO, title=LONG)
        draft.error = 'https://example.test/' + 'x' * 90
        mode.options_sec.add(default_draft_row(None, draft, lambda: None, edit_cb=lambda d: None))
        assert cut_off(app, mode) == []
        assert mode.photo_sec.header.text() == 'PHOTO \u2014 ' + LONG
        assert mode.path_lbl.text().replace('\u200b', '') == LONG
    finally:
        mode.close()


@pytest.mark.parametrize('kind', ['single', 'carousel', 'trigram'])
def test_every_photo_in_a_stack_can_be_reached(app, kind):
    mode = StackMode(lambda: {})
    try:
        mode._kind_btns[kind].setChecked(True)
        photos = [O.DraftImage(local_path='p%d.jpg' % i) for i in range(1 if kind == 'single' else 5)]
        mode._work_images = photos
        mode._trig_slots = [photos[:3], photos[3:4], photos[4:]]
        mode._render_strip()
        assert cut_off(app, mode) == []
    finally:
        mode.close()


def test_a_name_keeps_its_letters_when_it_is_allowed_to_wrap():
    for text in (LONG, 'plain words', 'x' * 70, ''):
        assert breakable(text).replace('\u200b', '') == text
    assert breakable('plain words') == 'plain words'
# ===== SNAPSMACK EOF =====
