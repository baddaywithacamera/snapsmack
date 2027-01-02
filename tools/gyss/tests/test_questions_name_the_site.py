"""Changes go to the site the question named, even if another is chosen after.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import json
import os
import sys
import time

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", ".."))
for folder in (os.path.join(ROOT, "tools", "_shared"), os.path.join(ROOT, "tools", "gyss")):
    if folder not in sys.path:
        sys.path.insert(0, folder)
pytest.importorskip("PySide6")
import gyss_qt
from PySide6.QtCore import Qt
from PySide6.QtWidgets import QApplication, QListWidgetItem

FIRST = "https://example.com/Alice"
SECOND = "https://example.com/alice-two"


class Client:
    """Records what a site was asked to do. Makes no requests."""

    def __init__(self, name):
        self.name = name
        self.calls = []

    def __getattr__(self, method):
        def call(*_args, **_kwargs):
            self.calls.append(method)
            if method == "library":
                return {"images": [{"id": 1, "title": self.name}], "current_ids": [1], "synced_at": "now"}
            if method == "enrich":
                return {"applied": [], "metadata": {}}
            return {"applied": 1, "metadata": {}, "images": [], "posts": [], "photos": []}
        return call


@pytest.fixture
def window(monkeypatch):
    app = QApplication.instance() or QApplication([])
    asked, queued = [], []
    answer = {"value": gyss_qt.QMessageBox.Yes}
    monkeypatch.setattr(gyss_qt.QMessageBox, "question",
                        lambda _p, _t, text, *_r: asked.append(text) or answer["value"])
    for box in ("information", "warning", "critical"):
        monkeypatch.setattr(gyss_qt.QMessageBox, box, lambda *_a: None)
    win = gyss_qt.Window()
    monkeypatch.setattr(win, "run", lambda job, after: queued.append((job, after)))
    first, second = Client("first"), Client("second")

    def choose(url, client):
        win.profile, win.api = {"name": "", "site_url": url, "api_key": "k"}, client

    choose(FIRST, first)
    win.test_asked, win.test_queued, win.test_answer = asked, queued, answer
    win.test_first, win.test_second = first, second
    win.test_switch = lambda: choose(SECOND, second)
    yield win
    win.close()
    assert app is not None


def organize(win):
    win.organizer_photos = {1: {"id": 1, "organization_dirty": True}}
    win.publish_organization()


def fill_grid(win):
    win.gram.clear()
    for number in (1, 2):
        item = QListWidgetItem(str(number))
        item.setData(Qt.UserRole, {"id": number})
        win.gram.addItem(item)
    win.gram.selectAll()
    win.gram_loaded = time.time()


def grid(win):
    fill_grid(win)
    win.push_grid()


def carousel(win):
    fill_grid(win)
    win.carousel()


def main_publish(win):
    win.ordered = lambda: [{"id": 1, "dirty": True, "sort_order": 1}]
    win.push()


def enrich(win):
    win.audit.clear()
    item = QListWidgetItem("1")
    item.setFlags(item.flags() | Qt.ItemIsUserCheckable)
    item.setCheckState(Qt.Checked)
    item.setData(Qt.UserRole, {"id": 1})
    win.audit.addItem(item)
    for box in win.fields.values():
        box.setChecked(True)
    win.prompt.setPlainText("Describe it")
    win.enrich()


NAMED = [organize, grid, carousel, main_publish]
WRITES = [(organize, "batch"), (grid, "gram_order"), (carousel, "gram_carousel"),
          (main_publish, "batch"), (enrich, "enrich")]


@pytest.mark.parametrize("action", NAMED)
def test_the_question_names_the_site_and_no_changes_nothing(window, action):
    window.test_answer["value"] = gyss_qt.QMessageBox.No
    action(window)
    assert len(window.test_asked) == 1 and f"\n{FIRST}?" in window.test_asked[0]
    assert window.test_queued == []


@pytest.mark.parametrize("action,method", WRITES)
def test_a_confirmed_change_stays_on_its_site_after_a_switch(window, monkeypatch, action, method):
    refreshed = []
    for name in ("sync_library", "load_grid", "scan"):
        monkeypatch.setattr(window, name, lambda *_a, **_k: refreshed.append(1))
    action(window)
    job, after = window.test_queued.pop()
    window.test_switch()
    result = job()
    after(result)
    assert method in window.test_first.calls
    assert window.test_second.calls == []
    assert refreshed == []


@pytest.mark.parametrize("action,method", WRITES)
def test_without_a_switch_the_page_still_refreshes(window, monkeypatch, action, method):
    refreshed = []
    for name in ("sync_library", "load_grid", "scan"):
        monkeypatch.setattr(window, name, lambda *_a, **_k: refreshed.append(1))
    action(window)
    job, after = window.test_queued.pop()
    after(job())
    assert method in window.test_first.calls
    assert bool(refreshed) == (action is not grid)


def test_a_sync_is_saved_with_the_site_it_came_from(window):
    window.sync_library()
    job, after = window.test_queued.pop()
    window.test_switch()
    after(job())
    assert window.test_second.calls == []
    first_index, first_meta = window.paths(FIRST)
    second_index, _ = window.paths(SECOND)
    with open(first_index, encoding="utf-8") as handle:
        assert json.load(handle)["images"]["1"]["title"] == "first"
    with open(first_meta, encoding="utf-8") as handle:
        assert json.load(handle)["site_url"] == FIRST
    assert not os.path.exists(second_index)


def test_ai_details_are_saved_with_the_site_they_came_from(window, monkeypatch):
    monkeypatch.setattr(window, "scan", lambda: None)
    enrich(window)
    job, _after = window.test_queued.pop()
    window.test_switch()
    job()
    assert os.path.exists(window.paths(FIRST)[0])
    assert not os.path.exists(window.paths(SECOND)[0])


@pytest.mark.parametrize("read", ["pull_live", "scan", "load_grid", "test"])
def test_a_late_answer_is_not_shown_under_another_site(window, monkeypatch, read):
    shown = []
    monkeypatch.setattr(window, "begin_sort", lambda *_a, **_k: shown.append(1))
    monkeypatch.setattr(window, "render_gram", lambda *_a: shown.append(1))
    monkeypatch.setattr(window, "connected", lambda *_a: shown.append(1))
    monkeypatch.setattr(window, "audit_count", lambda: shown.append(1))
    getattr(window, read)()
    job, after = window.test_queued.pop()
    if read != "test":
        window.test_switch()
        after(job())
    else:
        result = job()
        window.test_switch()
        after(result)
    assert shown == []
    assert window.test_second.calls == []
# ===== SNAPSMACK EOF =====
