# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""A photo's words go to its own site, and an edit never costs the old draft (SS-1974)."""

import os
import sys
import time
from types import SimpleNamespace

import pytest
from PIL import Image

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
for p in (BASE, os.path.join(os.path.dirname(BASE), "_shared")):
    if p not in sys.path:
        sys.path.insert(0, p)

from PySide6.QtWidgets import QApplication, QMessageBox

import sumna_offline as O


@pytest.fixture
def app(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    monkeypatch.setattr(O, "default_sessions_root", lambda: str(tmp_path / "sessions"))
    said = []
    for kind in ("warning", "critical", "information"):
        monkeypatch.setattr(QMessageBox, kind, lambda *a, **k: said.append(a[2] if len(a) > 2 else ""))
    return SimpleNamespace(qt=QApplication.instance() or QApplication([]), said=said)


# ── COLD STORAGE: SAVE TO SITE ─────────────────────────────────────────────

def storage(app, monkeypatch, connected, owner):
    from coldsnap_qt import cold_storage
    posts = []

    class Session:
        def post(self, url, data=None, timeout=None):
            posts.append((url, data))
            return SimpleNamespace(status_code=200, headers={"Content-Type": "application/json"},
                                   json=lambda: {"ok": True})

    monkeypatch.setattr(cold_storage, "SumnaConnection",
                        lambda url, key: SimpleNamespace(base_url=url.rstrip("/"), session=Session()))
    monkeypatch.setattr(cold_storage.snap_library, "upsert_asset", lambda *a, **k: None)
    page = cold_storage.StorageMode(lambda: {"url": connected, "api_key": "fixture"})
    page._sel = {"site": owner, "asset_id": "img:7", "source_ref": "img:7", "orig_name": "a.jpg"}
    page.title_edit.setText("New title")
    page._save()
    end = time.time() + 5
    while page.save_btn.isEnabled() is False and time.time() < end:
        app.qt.processEvents()
        time.sleep(.01)
    return page, posts


def test_a_photo_is_never_saved_to_another_site(app, monkeypatch):
    page, posts = storage(app, monkeypatch, "https://two.test", "one.test")
    assert posts == []
    assert "Nothing was saved" in app.said[-1] and "one.test" in app.said[-1] and "two.test" in app.said[-1]
    assert page.title_edit.text() == "New title"      # what was typed is still there


@pytest.mark.parametrize("connected", ["https://one.test", "https://ONE.test/", "http://one.test"])
def test_a_photo_is_saved_to_its_own_site(app, monkeypatch, connected):
    _, posts = storage(app, monkeypatch, connected, "one.test")
    assert [p[1]["id"] for p in posts] == ["7"] and posts[0][1]["title"] == "New title"


def test_ai_words_are_not_put_on_another_photo(app, monkeypatch, tmp_path):
    from coldsnap_qt import cold_storage, enrich_worker
    workers = []

    class Worker:
        def __init__(self, *_):
            signal = lambda: SimpleNamespace(connect=lambda fn: setattr(self, "fn", getattr(self, "fn", None) or fn))
            self.image_done, self.failed = signal(), signal()
            workers.append(self)

        def start(self, *_):
            pass

    monkeypatch.setattr(enrich_worker, "EnrichWorker", Worker)
    monkeypatch.setattr(cold_storage.snap_library, "asset_file", lambda *a: "x.jpg")
    page = cold_storage.StorageMode(lambda: {"url": "https://one.test", "api_key": "fixture"})
    page._sel = {"site": "one.test", "asset_id": "img:7", "source_ref": "img:7"}
    page._ai_fill()
    page._sel = {"site": "one.test", "asset_id": "img:8", "source_ref": "img:8"}
    page.desc_edit.setPlainText("about photo eight")
    workers[0].fn(0, {"title": "Seven", "caption": "about photo seven", "alt": "seven"})
    assert page.desc_edit.toPlainText() == "about photo eight"


# ── STACKS AND TRIGRAMS: editing a draft ───────────────────────────────────

def stack_with_draft(app, tmp_path, n=2):
    from coldsnap_qt.mode_stack import StackMode
    page = StackMode(lambda: {})
    session = page.rail.ensure_session()
    images = []
    for i in range(n):
        p = tmp_path / f"{i}.jpg"
        Image.new("RGB", (600, 400), (40 * i, 80, 90)).save(p)
        images.append(O.DraftImage(local_path=str(p), filename=p.name, is_cover=i == 0))
    old = O.Draft(draft_id="old", kind=O.KIND_GRAM_CAROUSEL, mode=page.SUITE_MODE, caption="kept words", images=images)
    session.add_draft(old)
    page._editing_id = "old"
    page._work_images = list(session.list_drafts()[0].images)
    page.caption_edit.setPlainText("edited words")
    return page, session


def captions(session):
    return sorted((d.draft_id == "old", d.caption) for d in session.list_drafts())


def test_no_photos_left_keeps_the_old_draft(app, tmp_path):
    page, session = stack_with_draft(app, tmp_path)
    page._work_images = []
    page._commit(True)
    assert captions(session) == [(True, "kept words")]


def test_a_draft_that_fails_its_check_keeps_the_old_one(app, tmp_path, monkeypatch):
    page, session = stack_with_draft(app, tmp_path)
    monkeypatch.setattr(O.Draft, "validate", lambda self: ["something is missing"])
    page._commit(True)
    assert captions(session) == [(True, "kept words")] and "something is missing" in app.said[-1]


def test_a_full_disk_keeps_the_old_draft(app, tmp_path, monkeypatch):
    page, session = stack_with_draft(app, tmp_path)
    monkeypatch.setattr(type(session), "save_draft", lambda *a, **k: (_ for _ in ()).throw(OSError("disk full")))
    page._commit(False)
    monkeypatch.undo()
    assert [d.caption for d in session.list_drafts()] == ["kept words"]


def test_a_good_edit_replaces_the_old_draft_once(app, tmp_path):
    page, session = stack_with_draft(app, tmp_path)
    page._commit(False)
    assert captions(session) == [(False, "edited words")]
    assert all(os.path.isfile(i.local_path) for i in session.list_drafts()[0].images)
# ===== SNAPSMACK EOF =====
