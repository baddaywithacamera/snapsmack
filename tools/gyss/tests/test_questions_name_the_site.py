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
    win.audit_site = FIRST
    for box in win.fields.values():
        box.setChecked(True)
    win.prompt.setPlainText("Describe it")
    win.enrich()


def enrich_selected(win):
    photo = {"id": 1}
    win.photo_list.clear()
    item = QListWidgetItem("1")
    item.setData(Qt.UserRole, photo)
    win.photo_list.addItem(item)
    win.original = {1: dict(photo)}
    item.setSelected(True)
    win.enrich_sort_photo()


NAMED = [organize, grid, carousel, main_publish, enrich, enrich_selected]
WRITES = [(organize, "batch"), (grid, "gram_order"), (carousel, "gram_carousel"),
          (main_publish, "batch"), (enrich, "enrich"), (enrich_selected, "enrich")]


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


@pytest.fixture
def two_sites(window, monkeypatch):
    """The real site list and the real switch, with both sites' clients faked."""
    clients = {FIRST: window.test_first, SECOND: window.test_second}
    monkeypatch.setattr(gyss_qt, "API", lambda profile: clients[profile["site_url"]])
    window.site.blockSignals(True)
    window.site.clear()
    window.site.addItem("Choose a site", None)
    for url in (FIRST, SECOND):
        window.site.addItem(url, {"name": "", "site_url": url, "api_key": "k"})
    window.site.setCurrentIndex(1)
    window.site.blockSignals(False)
    window.site_changed(1)
    window.test_queued.clear()
    return window


def scan_first(win):
    win.test_first.audit = lambda: {"prompt": "First's instructions",
                                    "images": [{"id": 77, "missing": list(win.fields)}]}
    for box in win.fields.values():
        box.setChecked(True)
    win.scan()
    job, after = win.test_queued.pop()
    after(job())
    win.check_audit(True)
    assert win.audit.count() == 1


@pytest.mark.parametrize("index", [0, 2])
def test_checked_photos_do_not_follow_a_switch(two_sites, index):
    scan_first(two_sites)
    two_sites.site.setCurrentIndex(index)
    two_sites.test_queued.clear()
    assert two_sites.audit.count() == 0
    assert two_sites.prompt.toPlainText() == ""
    assert two_sites.audit_summary.text().startswith("0 ")
    two_sites.enrich()
    assert two_sites.test_asked == [] and two_sites.test_queued == []
    assert two_sites.test_second.calls == []


def test_a_list_from_another_site_is_refused_even_if_it_is_still_there(two_sites):
    scan_first(two_sites)
    two_sites.profile, two_sites.api = {"site_url": SECOND, "api_key": "k"}, two_sites.test_second
    two_sites.enrich()
    assert two_sites.test_asked == [] and two_sites.test_queued == []


def test_scanned_photos_can_be_enriched_on_their_own_site(two_sites):
    scan_first(two_sites)
    two_sites.enrich()
    assert f"\n{FIRST}?" in two_sites.test_asked[0]
    job, _after = two_sites.test_queued.pop()
    job()
    assert "enrich" in two_sites.test_first.calls


@pytest.mark.parametrize("index", [0, 2])
def test_category_and_album_edits_do_not_follow_a_switch(two_sites, index):
    two_sites.organizer_photos = {77: {"id": 77, "organization_dirty": True}}
    two_sites.site.setCurrentIndex(index)
    two_sites.test_queued.clear()
    two_sites.publish_organization()
    assert two_sites.test_asked == [] and two_sites.test_queued == []


@pytest.mark.parametrize("page", range(6))
def test_choosing_no_site_works_on_every_page(two_sites, page):
    two_sites.pages.setCurrentIndex(page)
    two_sites.site.setCurrentIndex(0)
    assert two_sites.profile is None


def test_saved_photos_loaded_late_are_not_shown_under_another_site(two_sites):
    index, _meta = two_sites.paths(FIRST)
    os.makedirs(os.path.dirname(index), exist_ok=True)
    with open(index, "w", encoding="utf-8") as handle:
        json.dump({"images": {"77": {"id": 77, "title": "first"}}}, handle)
    two_sites.browse_local()
    job, after = two_sites.test_queued.pop()
    result = job()
    assert [row["id"] for row in result["rows"]] == [77]
    two_sites.site.setCurrentIndex(2)
    after(result)
    assert two_sites.photos == [] and two_sites.photo_list.count() == 0
# ===== SNAPSMACK EOF =====
