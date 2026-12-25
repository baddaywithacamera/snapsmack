"""SS-1514: a title-only change to an opened published post must be saved.

PM ruling, room 20716: after the tray fix (bcd0a095f) one gap stayed open.
A published post with no body and no photos, opened from the site, carries
remote_post_id. _autosave_now() skips a remote-linked draft whose body is
empty, whose tray is empty and which is not on disk, so that an untouched
empty post is not saved as a duplicate. That rule also swallowed an edited
title: the change reported "Safe on this computer" and nothing was written,
so the next "Open published..." replaced the editor and the title was lost.

The test drives the real TakeMode, with only the network client stubbed,
the same way test_ss1514_tray_survives_open_published.py does. SNAPSMACK_HOME
and QSettings point into tmp_path before COLD SNAP is imported.

# SNAPSMACK_EOF_HEADER
"""


import os
import sys
import time

import pytest

_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
_SHARED = os.path.join(os.path.dirname(_ROOT), "_shared")
for _path in (_ROOT, _SHARED):
    if _path not in sys.path:
        sys.path.insert(0, _path)


class _FakePoster:
    base_url = "https://example.com"

    def __init__(self, full_posts):
        self._full_posts = full_posts

    def list_posts(self):
        return [{"id": pid, "title": post["title"], "status": "published",
                 "created_at": "2026-01-04 12:00:00"}
                for pid, post in self._full_posts.items()]

    def get_post(self, post_id):
        return dict(self._full_posts[int(post_id)])


def _wait_until(app, predicate, timeout_s=5.0):
    deadline = time.monotonic() + timeout_s
    while time.monotonic() < deadline:
        app.processEvents()
        if predicate():
            return True
        time.sleep(0.01)
    app.processEvents()
    return bool(predicate())


@pytest.fixture
def take_mode(monkeypatch, tmp_path):
    home = tmp_path / "home"
    home.mkdir()
    monkeypatch.setenv("SNAPSMACK_HOME", str(home))
    from PySide6.QtCore import QSettings
    QSettings.setDefaultFormat(QSettings.IniFormat)
    QSettings.setPath(QSettings.IniFormat, QSettings.UserScope, str(tmp_path / "qsettings"))
    from PySide6.QtWidgets import QApplication, QDialog
    from coldsnap_qt import theme
    from coldsnap_qt import mode_take
    from coldsnap_qt.mode_take import TakeMode

    app = QApplication.instance() or QApplication([])
    app.setStyleSheet(theme.stylesheet())
    poster = _FakePoster({
        4: {"id": 4, "title": "Start your engines...", "slug": "start-your-engines",
            "content": "", "status": "published", "bucket": []},
        5: {"id": 5, "title": "", "slug": "untitled",
            "content": "", "status": "published", "bucket": []},
        9: {"id": 9, "title": "Another published post", "slug": "another",
            "content": "<p>Live text of post nine.</p>", "status": "published", "bucket": []},
    })
    mode = TakeMode(lambda: {"url": "https://example.com"})
    mode.resize(1400, 900)
    mode.show()
    app.processEvents()
    mode._clear()
    monkeypatch.setattr(mode, "_poster_and_url", lambda: (poster, "https://example.com"))
    picks = []

    def picker(posts):
        dialog = TakeMode._build_open_published_dialog(mode, posts)
        wanted = picks.pop(0)
        for row in range(dialog._choices.count()):
            item = dialog._choices.item(row)
            if int(item.data(0x0100) or 0) == wanted:   # Qt.UserRole
                dialog._choices.setCurrentRow(row)
        dialog.exec = lambda: QDialog.Accepted
        return dialog

    monkeypatch.setattr(mode, "_build_open_published_dialog", picker)
    # A modal error box would wait forever offscreen; record it instead.
    errors = mode.errors = []
    monkeypatch.setattr(mode_take.QMessageBox, "critical",
                        staticmethod(lambda _parent, title, text, *a, **k: errors.append((title, text))))
    try:
        yield app, mode, picks, tmp_path
    finally:
        mode.close()
        QSettings.setDefaultFormat(QSettings.NativeFormat)


def _open(app, mode, picks, post_id, choice):
    picks.append(post_id)
    mode._open_published(choose_fn=lambda _title: choice)
    assert _wait_until(app, lambda: not mode._published_list_active
                       and not mode._published_load_active)


def _autosave(app, mode):
    """Let the real debounced autosave timer fire, as typing does."""
    assert mode._autosave.isActive(), "a title edit did not start autosave"
    assert _wait_until(app, lambda: not mode._autosave.isActive())


def test_a_title_only_change_on_an_opened_empty_post_is_saved(take_mode):
    app, mode, picks, _tmp = take_mode
    _open(app, mode, picks, 4, "separate")
    assert mode._remote_post_id == 4
    assert mode._bucket == []
    assert not mode.body.toPlainText().strip()

    mode.title_edit.setText("Start your engines, retitled")
    _autosave(app, mode)
    assert mode.save_state.text() == "Safe on this computer"

    session = mode.rail.ensure_session()
    kept = [d for d in session.list_drafts() if d.remote_post_id == 4]
    assert len(kept) == 1, "the edited title was never written to a draft"
    assert kept[0].title == "Start your engines, retitled"

    # And it survives the next Open published.
    _open(app, mode, picks, 9, "separate")
    assert mode.title_edit.text() == "Another published post"
    kept = [d for d in session.list_drafts() if d.remote_post_id == 4]
    assert len(kept) == 1 and kept[0].title == "Start your engines, retitled"


def test_an_untouched_empty_published_post_still_saves_nothing(take_mode):
    app, mode, picks, _tmp = take_mode
    session = mode.rail.ensure_session()
    before = len(session.list_drafts())
    _open(app, mode, picks, 4, "separate")
    assert mode._autosave_now() is True
    assert len(session.list_drafts()) == before


def test_retyping_the_same_title_still_saves_nothing(take_mode):
    app, mode, picks, _tmp = take_mode
    session = mode.rail.ensure_session()
    before = len(session.list_drafts())
    _open(app, mode, picks, 4, "separate")
    mode.title_edit.setText("Start your engines...  ")
    _autosave(app, mode)
    assert len(session.list_drafts()) == before



@pytest.mark.parametrize("field, value", [
    ("colophon", "Fujifilm X100V, handheld"),
    ("tags", "#night #street"),
])
def test_a_colophon_or_tags_only_change_on_an_opened_empty_post_is_saved(take_mode, field, value):
    """The same skip rule covered the colophon and tags: an edit to only one
    of them is the owner's work too and must be written to a draft."""
    app, mode, picks, _tmp = take_mode
    _open(app, mode, picks, 4, "separate")
    if field == "colophon":
        mode.colophon_edit.setPlainText(value)
    else:
        mode.tags_edit.setText(value)
    _autosave(app, mode)
    assert mode.save_state.text() == "Safe on this computer"
    session = mode.rail.ensure_session()
    kept = [d for d in session.list_drafts() if d.remote_post_id == 4]
    assert len(kept) == 1, f"the edited {field} was never written to a draft"
    got = kept[0].colophon if field == "colophon" else kept[0].tags
    assert value in str(got)
    _open(app, mode, picks, 9, "separate")
    kept = [d for d in session.list_drafts() if d.remote_post_id == 4]
    assert len(kept) == 1



def test_clearing_the_only_title_of_an_opened_empty_post_is_saved(take_mode):
    """Codex review: clearing the title is an edit too; the empty title is kept."""
    app, mode, picks, _tmp = take_mode
    _open(app, mode, picks, 4, "separate")
    mode.title_edit.setText("")
    _autosave(app, mode)
    assert mode.save_state.text() == "Safe on this computer"
    session = mode.rail.ensure_session()
    kept = [d for d in session.list_drafts() if d.remote_post_id == 4]
    assert len(kept) == 1, "clearing the title was never written to a draft"
    assert str(kept[0].title or "") == ""
    _open(app, mode, picks, 9, "separate")
    assert len([d for d in session.list_drafts() if d.remote_post_id == 4]) == 1


def test_tags_added_to_an_untitled_empty_post_are_saved(take_mode):
    """Codex review: an untitled empty published post whose only change is tags."""
    app, mode, picks, _tmp = take_mode
    _open(app, mode, picks, 5, "separate")
    assert mode._remote_post_id == 5
    assert not mode.title_edit.text().strip()
    mode.tags_edit.setText("#untitled #night")
    _autosave(app, mode)
    assert mode.save_state.text() == "Safe on this computer"
    session = mode.rail.ensure_session()
    kept = [d for d in session.list_drafts() if d.remote_post_id == 5]
    assert len(kept) == 1, "tags on an untitled post were never written to a draft"
    assert "#untitled" in str(kept[0].tags)
    _open(app, mode, picks, 9, "separate")
    assert len([d for d in session.list_drafts() if d.remote_post_id == 5]) == 1


def test_an_untouched_untitled_empty_post_still_saves_nothing(take_mode):
    app, mode, picks, _tmp = take_mode
    session = mode.rail.ensure_session()
    before = len(session.list_drafts())
    _open(app, mode, picks, 5, "separate")
    assert mode._autosave_now() is True
    assert len(session.list_drafts()) == before


# ===== SNAPSMACK EOF =====
