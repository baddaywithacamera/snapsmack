"""A batch, a list or a late answer belongs to the site it was for.

The Tk window dropped the last site's connection as soon as another was chosen.
The Qt rebuild lost that, so these tests run the real window and engine; only
the network, Gemini and the posting call are fake.

# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""

import os
import sys
import threading
import time
from types import SimpleNamespace

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

import pytest
from PIL import Image
from PySide6.QtWidgets import QApplication, QMessageBox

import sybu_core
import sybu_qt

APP = QApplication.instance() or QApplication([])
KEEP = []
ONE, TWO = "https://example.test/one", "https://example.test/two"


class Client:
    """One site. `gate` holds its answer back; `broken` makes it fail."""
    gates, broken, calls = {}, set(), []

    def __init__(self, url, api_key=""):
        self.base_url = url.rstrip("/")
        self.session = SimpleNamespace(headers={"Authorization": "Bearer " + api_key},
                                       post=self._post)

    def verify(self):
        gate = self.gates.get(self.base_url)
        assert gate is None or gate.wait(10)
        if self.base_url in self.broken:
            raise RuntimeError("no answer")

    def fetch_site_data(self):
        name = self.base_url.rsplit("/", 1)[1]
        return SimpleNamespace(site_mode="photoblog", _cat_display={"c": "cat " + name},
                               _album_display={}, image=None)

    def _post(self, url, data, timeout):
        self.calls.append((url, data["snap_id"]))
        return SimpleNamespace(raise_for_status=lambda: None, json=lambda: {"ok": True})

    def keepalive(self):
        pass

    def audit_summary(self):
        return {}

    def audit_list(self):
        return [{"snap_id": 7, "img_title": "same", "download_url": ""}]


@pytest.fixture(autouse=True)
def network(tmp_path, monkeypatch):
    home = tmp_path / "home"
    home.mkdir()
    monkeypatch.setenv("SNAPSMACK_HOME", str(home))
    Client.gates, Client.broken, Client.calls = {}, set(), []
    # Saved enrichment goes beside the program unless told otherwise.
    monkeypatch.setattr(sybu_core.recovery_module, "_recovery_dir", lambda: str(home))
    monkeypatch.setattr(sybu_core, "SnapSmackClient", Client)
    monkeypatch.setattr(sybu_core.cfg_module, "load", lambda: {})
    monkeypatch.setattr(sybu_core.cfg_module, "save", lambda data: None)
    monkeypatch.setattr(sybu_core.cfg_module, "load_prompts", lambda: {})
    monkeypatch.setattr(sybu_core.Engine, "keeps_location", lambda self: False)
    monkeypatch.setattr(sybu_core.profile_manager, "list_profiles", lambda: [])


def folder(tmp_path, name, *files):
    made = tmp_path / name
    made.mkdir()
    for file in files:
        Image.new("RGB", (8, 8)).save(made / file)
    return str(made)


def finished(engine, key):
    for _ in range(500):
        if not engine.ops[key].running:
            return engine.op_poll(key)
        time.sleep(.01)
    raise AssertionError(key + " did not finish")


def settle(until):
    for _ in range(500):
        APP.processEvents()
        if until():
            return
        time.sleep(.01)
    raise AssertionError("the window did not settle")


@pytest.fixture
def window(monkeypatch):
    profile = {name: {"url": url, "api_key": "k", "gemini_api_key": "", "google_credentials": "",
                      "drive_folder_id": "", "image_folder": "", "drive_enabled": False}
               for name, url in (("one", ONE), ("two", TWO))}
    monkeypatch.setattr(sybu_core.Engine, "profiles_list", lambda self: [])
    monkeypatch.setattr(sybu_core.Engine, "profile_apply_to_post", lambda self, name: dict(profile[name]))
    monkeypatch.setattr(sybu_core.Engine, "profile_keep_location", lambda self, name, keep=None: False)
    monkeypatch.setattr(sybu_core.Engine, "restore_drive", lambda self, creds: {"state": "never"})
    shown = sybu_qt.Window()
    KEEP.append(shown)
    shown.errors = []
    monkeypatch.setattr(shown, "_error", shown.errors.append)
    yield shown
    shown.timer.stop()


def test_choosing_a_site_stops_posting_to_the_last_one(window, tmp_path, monkeypatch):
    window._profile("one")
    settle(lambda: window.engine.client is not None)
    window.engine.scan_folder(folder(tmp_path, "photos", "a.jpg"), "", "", "auto")
    window._fill_queue()
    asked = []
    monkeypatch.setattr(QMessageBox, "question", staticmethod(
        lambda *a, **k: asked.append(a[2]) or QMessageBox.No))

    Client.gates[TWO] = threading.Event()
    window._profile("two")
    window._post(False)                     # two has not answered yet
    assert asked == [] and "Connect first" in window.errors[-1]

    Client.broken.add(TWO)
    Client.gates[TWO].set()
    settle(lambda: "no answer" in window.errors[-1])
    window._post(False)                     # and now it has failed
    assert asked == [] and "Connect first" in window.errors[-1]

    Client.broken.clear()
    window._connect()
    settle(lambda: window.engine.client is not None)
    window._post(False)                     # the ordinary case
    assert len(asked) == 1 and "example.test/two" in asked[0]


def test_a_slow_answer_does_not_bring_the_last_site_back(window):
    Client.gates[ONE] = threading.Event()
    window._profile("one")
    window._profile("two")
    settle(lambda: window.engine.client is not None)
    before = threading.active_count()
    Client.gates[ONE].set()
    settle(lambda: threading.active_count() < before)
    APP.processEvents()
    assert window.engine.client.base_url == TWO
    assert window.cat.itemText(0) == "cat two"
    assert window.errors == []


def test_typing_another_address_stops_posting_to_the_connected_site(window):
    window._profile("one")
    settle(lambda: window.engine.client is not None)
    window.url.textEdited.emit(TWO)
    assert window.engine.client is None
    assert window.status.objectName() == "LinkOff"


@pytest.fixture
def engine(tmp_path):
    made = sybu_core.Engine()
    made.connect(ONE, "k", False)
    made.scan_folder(folder(tmp_path, "first", "a.jpg", "b.jpg"), "", "", "auto")
    return made


class Gemini:
    """Enriches one photograph, then waits for the test before the next."""

    def __init__(self, error=None):
        self.error, self.first, self.more = error, threading.Event(), threading.Event()

    def is_available(self):
        return True

    def enrich_batch(self, *, entries, on_progress, image_folder, **_kwargs):
        self.folder = image_folder
        for n, entry in enumerate(entries, 1):
            if n == 2:
                self.first.set()
                assert self.more.wait(10)
            if not self.error:
                entry.title = "about " + entry.file
            on_progress(n, len(entries), entry, self.error)


def enrich(engine, monkeypatch, gemini):
    monkeypatch.setattr(sybu_core, "_gemini", lambda: gemini)
    engine.enrich_start("key", "", redo=True)
    assert gemini.first.wait(10)


def test_late_enrichment_follows_its_photograph(engine, tmp_path, monkeypatch):
    gemini = Gemini()
    enrich(engine, monkeypatch, gemini)
    engine.reorder(1, 0)
    gemini.more.set()
    events = [e for e in finished(engine, "enrich")["events"] if e["type"] == "progress"]
    assert [(e["index"], e["row"]["file"], e["row"]["title"]) for e in events] == [
        (1, "a.jpg", "about a.jpg"), (0, "b.jpg", "about b.jpg")]


def test_late_enrichment_does_not_mark_the_next_folder(engine, tmp_path, monkeypatch):
    gemini = Gemini(error="refused")
    enrich(engine, monkeypatch, gemini)
    engine.scan_folder(folder(tmp_path, "second", "a.jpg", "b.jpg"), "", "", "auto")
    gemini.more.set()
    out = finished(engine, "enrich")
    assert all(e["index"] is None for e in out["events"] if e["type"] == "progress")
    queue = engine.serialize_queue()
    assert [(r["status"], r["warning"]) for r in queue["rows"]] == [("pending", False)] * 2


def test_enriching_again_lifts_the_block(engine, monkeypatch):
    for error, blocked in (("refused", 2), (None, 0)):
        gemini = Gemini(error)
        gemini.more.set()
        enrich(engine, monkeypatch, gemini)
        finished(engine, "enrich")
        assert len(engine.post_preflight(False, False)["blocked_enrichment"]) == blocked


def test_a_running_batch_keeps_its_site(engine, tmp_path, monkeypatch):
    started, more, used = threading.Event(), threading.Event(), []

    def run_batch(*, client, site_data, entries, on_progress, **_kwargs):
        started.set()
        assert more.wait(10)
        used.append((client.base_url, site_data._cat_display["c"]))
        results = [SimpleNamespace(entry=e, success=True, exif_ok=True, message="", size_ok=True,
                                   sent_size=(8, 8), stored_size=(8, 8)) for e in entries]
        for n, result in enumerate(results, 1):
            on_progress(n, len(results), result)
        return results

    monkeypatch.setattr(sybu_core.poster_module, "run_batch", run_batch)
    engine.post_start(False, "", "", "auto", "", "", "", drive_enabled=False)
    assert started.wait(10)
    engine.connect(TWO, "k", False)
    engine.scan_folder(folder(tmp_path, "second", "a.jpg", "b.jpg"), "", "", "auto")
    more.set()
    out = finished(engine, "post")
    assert used == [(ONE, "cat one")]
    assert out["result"]["dest"] == "example.test/one" and out["result"]["processed"] == 2
    assert [r["status"] for r in engine.serialize_queue()["rows"]] == ["pending"] * 2


def test_one_sites_post_list_cannot_change_another_site(engine):
    engine.audit_refresh()
    finished(engine, "audit")
    listed = engine.backfill_list("")
    engine.backfill_save(7, "https://example.test/file", listed["site"])
    assert Client.calls == [(ONE + "/smack-backfill.php", 7)]

    engine.audit_refresh()
    finished(engine, "audit")
    engine.match_rows[1] = {"record": {"snap_id": "7"}, "result": {}}
    engine.connect(TWO, "k", False)
    assert engine.audit_data is None and engine.match_rows == {}
    with pytest.raises(RuntimeError, match="site changed"):
        engine.backfill_save(7, "https://example.test/file", listed["site"])
    assert len(Client.calls) == 1


def test_a_late_post_list_is_not_kept_for_another_site(engine, monkeypatch):
    started, more = threading.Event(), threading.Event()

    def slow(self):
        started.set()
        assert more.wait(10)
        return [{"snap_id": 7, "img_title": "one", "download_url": ""}]

    monkeypatch.setattr(Client, "audit_list", slow)
    engine.audit_refresh()
    assert started.wait(10)
    engine.connect(TWO, "k", False)
    more.set()
    finished(engine, "audit")
    assert engine.audit_data is None

# ===== SNAPSMACK EOF =====
