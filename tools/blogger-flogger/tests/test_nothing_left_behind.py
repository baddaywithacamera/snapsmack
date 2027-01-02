"""BLOGGER FLOGGER: one bad item, stopping, and the window during a run."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

import json
import os
import sys
from argparse import Namespace
from pathlib import Path

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
ROOT = Path(__file__).resolve().parents[1]
for folder in (ROOT, ROOT.parent / "_shared"):
    if str(folder) not in sys.path:
        sys.path.append(str(folder))

from blogger_flogger import import_engine, job_store, media_resolver  # noqa: E402
from blogger_flogger.source_model import MediaRef, SourceBlog, SourceEntry  # noqa: E402
from tests.test_import_engine import FakeClient  # noqa: E402

URL = "https://example.invalid/a.jpg?x=1&y=2"


class Client(FakeClient):
    uploads = 0

    def upload_media(self, path, site, source_id, **_more):
        self.uploads += 1
        number = 900 + self.uploads
        self.maps[(site, "media", source_id)] = {"destination_type": "media", "destination_id": number}
        return {"image_id": number}


def entry(source_id, kind="post", body="Body", media=(), parent=""):
    return SourceEntry(source_id, kind, source_id, body, "2020-01-02T03:04:05Z", "", "published", "",
                       media=tuple(MediaRef(u) for u in media), parent_id=parent, source_sha256="a" * 64)


@pytest.fixture
def make(tmp_path, monkeypatch):
    monkeypatch.setattr(media_resolver, "download", lambda _u, folder: (Path(folder, "a.jpg"), "sum", "image/jpeg"))
    stores = []

    def build(*entries):
        client = Client()
        store = job_store.JobStore(tmp_path / "job.sqlite")
        stores.append(store)
        return import_engine.ImportEngine(SourceBlog("b", "Blog", "", tuple(entries)), client, store), client, store

    yield build
    for store in stores:
        store.close()


def test_a_post_time_is_sent_with_its_time_zone(make):
    from dataclasses import replace
    times = ["2020-01-02T03:04:05Z", "2020-01-01T20:04:05.000-07:00", "soon", ""]
    run, client, _store = make(*(replace(entry(f"p{n}"), published=when) for n, when in enumerate(times)))
    run.run()
    assert [body["created_at"] for _kind, body in client.created] == [times[0], times[1], "", ""]


def test_one_missing_picture_does_not_hold_back_the_other_posts(make, monkeypatch):
    monkeypatch.setattr(media_resolver, "download", lambda *_a: (_ for _ in ()).throw(media_resolver.MediaRefused("gone")))
    run, client, store = make(entry("p1", media=[URL]), entry("p2"), entry("c1", "comment", parent="p2"))
    result = run.run()
    assert [body["source_id"] for _kind, body in client.created] == ["p2", "c1"]
    assert store.state("p1")["state"] == "failed"
    assert len(result["not_imported"]) == 1 and "p1" in result["not_imported"][0]


def test_stopping_among_the_pictures_does_not_send_half_a_post(make):
    run, client, store = make(entry("p1", media=[URL, URL + "&z=3"]))
    upload = client.upload_media

    def upload_then_stop(*a, **k):
        run.cancel()
        return upload(*a, **k)

    client.upload_media = upload_then_stop
    run.run()
    assert client.created == [] and store.state("p1")["state"] == "pending"
    client.upload_media = upload
    run.cancelled.clear()
    run.run()
    assert len(client.created[0][1]["bucket_image_ids"]) == 2


def test_an_address_with_an_ampersand_is_replaced_not_repeated(make):
    body = f'<img src="{URL.replace("&", "&amp;")}"> words'
    run, client, _store = make(entry("p1", body=body, media=[URL]))
    run.run()
    assert client.created[0][1]["content"] == "[img:g901] words"


def test_comments_can_follow_a_post_that_came_earlier(make):
    run, client, _store = make(entry("p1"), entry("c1", "comment", parent="p1"))
    run.run({"p1"})
    run._destinations.clear()
    run.run({"c1"})
    assert client.created[1][0] == "comment"


def test_older_blogger_pictures_are_asked_for_over_https():
    assert media_resolver.original_quality_url("http://2.bp.blogspot.com/x/s320/a.jpg") == \
        "https://2.bp.blogspot.com/x/s0/a.jpg"
    assert media_resolver.original_quality_url("http://example.invalid/a.jpg") == "http://example.invalid/a.jpg"


@pytest.fixture
def window(monkeypatch, tmp_path):
    from PySide6.QtWidgets import QApplication, QMessageBox
    QApplication.instance() or QApplication([])
    from blogger_flogger import ui
    sites = [{"name": n, "site_url": f"https://{n}.invalid", "api_key": "old-" + n} for n in ("one", "two")]
    monkeypatch.setattr(ui.snap_connections, "connection_inventory", lambda _kind: (sites, []))
    for name in ("information", "critical", "warning"):
        monkeypatch.setattr(QMessageBox, name, lambda *a, **k: None)
    monkeypatch.setattr(ui, "snap_native_creds", None)
    monkeypatch.setattr(ui.snap_creds, "set_site", lambda *a: None)
    # Never the saved window size of whoever runs this.
    settings = ui.QSettings(str(tmp_path / "window.ini"), ui.QSettings.Format.IniFormat)
    monkeypatch.setattr(ui, "QSettings", lambda *_a: settings)
    win = ui.Window()
    yield win
    win.engine = None
    win.close()


def test_the_new_key_is_still_shown_after_looking_at_another_site(window):
    window.key.setText("new-one")
    window._save_key()
    window.profile.setCurrentIndex(1)
    window.profile.setCurrentIndex(0)
    assert window.key.text() == "new-one"


def test_a_feed_that_cannot_be_read_does_not_leave_the_last_one_ready(window, monkeypatch):
    from blogger_flogger import ui
    window.blog = SourceBlog("b", "Old", "", (entry("p1"),))
    window.run_btn.setEnabled(True)
    window.candidates = [object()]
    monkeypatch.setattr(ui, "read_candidate", lambda _c: b"not xml")
    window._feed_changed(0)
    assert window.blog is None and not window.run_btn.isEnabled()


def test_no_second_import_starts_and_the_report_is_about_the_one_that_ran(window, monkeypatch, tmp_path):
    first = SourceBlog("b", "First", "", (entry("p1"),))
    window.blog, window._run_site, window.engine = first, "https://one.invalid", object()

    class Ready:
        def preflight(self):
            return {"compatible": True, "import_authorized": True}

    monkeypatch.setattr(window, "_client", Ready)
    window._test()
    assert not window.run_btn.isEnabled()
    window.blog = SourceBlog("b2", "Second", "", (entry("p1"),))
    window.profile.setCurrentIndex(1)
    window._finished(({"summary": {"failed": 1}, "not_imported": ["NOT IMPORTED: p1"]}, tmp_path, first))
    written = json.loads((tmp_path / "blogger-flogger-manifest.json").read_text(encoding="utf-8"))
    assert written["source_title"] == "First" and written["warnings"] == ["NOT IMPORTED: p1"]
    assert not window.run_btn.isEnabled()


def test_the_command_line_lists_saved_imports(monkeypatch, tmp_path):
    import importlib.util
    import snap_home
    monkeypatch.setattr(snap_home, "config_dir", lambda _tool: str(tmp_path))
    store = job_store.JobStore(tmp_path / "jobs" / "abc" / "job.sqlite")
    store.seed([entry("p1")])
    store.close()
    spec = importlib.util.spec_from_file_location("blogger_cli", ROOT / "app_cli.py")
    cli = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(cli)
    assert cli.execute(Namespace(command="jobs")) == {
        "jobs": [{"job": "abc", "items": {"pending": 1}}], "count": 1}

# ===== SNAPSMACK EOF =====
