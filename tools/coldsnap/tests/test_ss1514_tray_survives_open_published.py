"""SS-1514: photos in the tray of an opened published post must survive the
next "Open published…".

The ticket's own state: the published post "Start your engines..." opened
with 0 blocks, and the owner's photos were in the tray. A post opened from the
site carries remote_post_id. _autosave_now() refused to save a remote-linked
draft whose body was empty and which was not yet on disk, so it could never
save photos that were only in the tray. It still reported success, so
_open_published() went ahead and the next post replaced the editor. The photos
were never written anywhere. "Attach" from the same state failed with "The
saved draft could not be reopened." because nothing had been saved.

The test drives the real TakeMode, with only the network client stubbed.
SNAPSMACK_HOME and QSettings point into tmp_path before COLD SNAP is
imported, so nothing touches the real profile folder or the registry.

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


def _photo(path):
    from PIL import Image
    Image.new("RGB", (600, 400), (40, 110, 180)).save(str(path), "JPEG")
    return str(path)


def _open(app, mode, picks, post_id, choice):
    picks.append(post_id)
    mode._open_published(choose_fn=lambda _title: choice)
    assert _wait_until(app, lambda: not mode._published_list_active
                       and not mode._published_load_active)


def test_tray_photos_on_an_opened_empty_post_survive_open_published(take_mode):
    app, mode, picks, tmp = take_mode
    _open(app, mode, picks, 4, "separate")
    assert mode._remote_post_id == 4
    assert mode.title_edit.text() == "Start your engines..."

    paths = [_photo(tmp / f"{n:02d}.jpg") for n in range(1, 4)]
    mode._add_photo_paths(paths, insert=False)
    assert len(mode._bucket) == 3

    _open(app, mode, picks, 9, "separate")
    assert mode.title_edit.text() == "Another published post"

    # The tray alone was the owner's work. It must still be on disk.
    session = mode.rail.ensure_session()
    kept = [d for d in session.list_drafts() if d.remote_post_id == 4]
    assert len(kept) == 1, "tray photos of the first post were never saved"
    assert len(kept[0].images) == 3
    assert "draft is still safe" in mode.save_state.text()


def test_attach_works_for_a_tray_only_opened_post(take_mode):
    app, mode, picks, tmp = take_mode
    _open(app, mode, picks, 4, "separate")
    mode._add_photo_paths([_photo(tmp / "01.jpg")], insert=False)

    _open(app, mode, picks, 4, "attach")
    assert mode.errors == []
    assert len(mode._bucket) == 1
    assert mode._remote_post_id == 4
    assert mode.save_state.text() == "Draft attached — changes will update the published post"
    stored = mode.rail.ensure_session().load_draft(mode._editing_id)
    assert stored is not None and len(stored.images) == 1


def test_an_untouched_empty_published_post_still_saves_nothing(take_mode):
    app, mode, picks, _tmp = take_mode
    session = mode.rail.ensure_session()
    before = len(session.list_drafts())
    _open(app, mode, picks, 4, "separate")
    assert mode._autosave_now() is True
    assert len(session.list_drafts()) == before


# ===== SNAPSMACK EOF =====
