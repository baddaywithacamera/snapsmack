"""Work that finishes late, or was chosen earlier, belongs to the site it was for.

Real windows, real saved sites in a private folder; only the network is fake.
Each test changes the selected site before the late work lands.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
"""

import os
from pathlib import Path
import sys
import threading

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
TOOL = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(TOOL), str(TOOL.parent / "_shared")]

import pytest
from PySide6.QtCore import QSettings
from PySide6.QtWidgets import QApplication, QMessageBox

import config as config_module
import credential_store
import profile_manager
import secret_vault
import suyb_core
import suyb_qt
import suyb_qt_manage as manage
import suyb_qt_settings as settings_mod
import sync_manager

APP = QApplication.instance() or QApplication([])
KEEP = []


class Later:
    """Stands in for run_in_thread and keeps the work until the test wants it."""

    def __init__(self):
        self.jobs = []

    def __call__(self, relay, work, on_done=None, on_error=None):
        self.jobs.append((work, on_done, on_error))

    def answer(self, index, value):
        self.jobs[index][1](value)


@pytest.fixture
def sites(tmp_path, monkeypatch):
    folder = tmp_path / "profiles"
    folder.mkdir()
    (tmp_path / "jobs").mkdir()
    monkeypatch.setattr(config_module, "CONFIG_FILE", str(tmp_path / "config.ini"))
    monkeypatch.setattr(profile_manager, "PROFILES_DIR", str(folder))
    monkeypatch.setattr(profile_manager, "_MIGRATION_JOURNAL", str(tmp_path / "journal.json"))
    monkeypatch.setattr(profile_manager, "sync_shared_profiles", lambda: 0)
    monkeypatch.setattr(sync_manager, "SYNC_JOBS_DIR", str(tmp_path / "jobs"))
    monkeypatch.setattr(credential_store, "STORE_FILE", str(tmp_path / "credentials.json"))
    monkeypatch.setattr(secret_vault, "_meta_path", lambda: str(tmp_path / "vault.meta"))
    monkeypatch.setattr(secret_vault, "keychain_available", lambda: False)
    monkeypatch.setattr(secret_vault, "_key", None)
    for name in ("one", "two"):
        profile = profile_manager.new_profile_template()
        profile.update(name=name, site_url=f"https://example.test/{name}", api_key=f"key-{name}",
                       backup_dir=str(tmp_path), snap_admin_user="admin", snap_admin_pass="test",
                       ftp_host=f"{name}.example.test", cloud_provider="none",
                       cloud_folder_id=f"folder-{name}", backup_method="ftp")
        profile_manager.save_profile(profile)
    return tmp_path


@pytest.fixture
def window(sites, monkeypatch):
    for name in ("information", "warning", "critical"):
        monkeypatch.setattr(QMessageBox, name, staticmethod(lambda *a, **k: QMessageBox.Ok))
    monkeypatch.setattr(suyb_qt, "QSettings", lambda *args: QSettings(
        str(sites / "window.ini"), QSettings.IniFormat))
    monkeypatch.setattr(suyb_qt.InAppScheduler, "start", lambda *args: None)
    monkeypatch.setattr(suyb_qt.SuybWindow, "refresh_cloud_status", lambda self: None)
    monkeypatch.setattr(suyb_qt.SuybWindow, "_preflight", lambda self, names: names)
    shown = suyb_qt.SuybWindow()
    KEEP.append(shown)
    shown.profile_combo.setCurrentText("one")
    assert shown.current_profile["name"] == "one"
    yield shown
    shown.engine = None
    shown.hide()


def _new_address(window):
    """Save another address under the same name, as the Connection page does."""
    window.url_edit.setText("https://example.test/One")     # the folder's case matters
    window._save_profile()
    assert window.current_profile["name"] == "one"
    assert profile_manager.load_profile("one")["site_url"] == "https://example.test/One"


def _other_site(window):
    window.profile_combo.setCurrentText("two")


def test_a_new_address_under_the_same_name_is_another_site(window, sites, monkeypatch):
    window.key_edit.setText("key-one")
    for edit in (window.restore_path, window.kit_path, window.media_path):
        edit.setText(str(sites))
    window._save_profile()                 # nothing changed: the choices stay
    assert window.restore_path.text() == str(sites)
    later = Later()
    monkeypatch.setattr(settings_mod, "run_in_thread", later)
    page = window.settings_page
    page.refresh()
    later.jobs.clear()
    page._pull_cloud_config()
    _new_address(window)
    later.answer(0, {"cloud_config": {"provider": "google_drive", "folder_id": "folder-of-old"}})
    assert page._edits["cloud_folder_id"].text() == "folder-one"
    assert [edit.text() for edit in
            (window.restore_path, window.kit_path, window.media_path)] == ["", "", ""]


@pytest.mark.parametrize("other, same", [
    ("http://example.test/one", False),
    ("https://example.test/one/", True),
    ("HTTPS://Example.test:443/one", True),
])
def test_http_and_https_are_two_sites(other, same):
    saved = {"name": "one", "site_url": "https://example.test/one"}
    edited = {"name": "one", "site_url": other}
    assert (profile_manager.which_site(saved) == profile_manager.which_site(edited)) is same


def test_pulled_cloud_settings_are_not_put_in_another_site(window, monkeypatch):
    later = Later()
    monkeypatch.setattr(settings_mod, "run_in_thread", later)
    page = window.settings_page
    page.refresh()
    later.jobs.clear()
    page._pull_cloud_config()
    window.profile_combo.setCurrentText("two")
    later.answer(0, {"cloud_config": {"provider": "google_drive", "folder_id": "folder-of-one"}})
    assert page._edits["cloud_folder_id"].text() == "folder-two"
    page._save_profile()
    assert profile_manager.load_profile("two")["cloud_folder_id"] == "folder-two"
    assert profile_manager.load_profile("two")["cloud_provider"] == "none"

    page._pull_cloud_config()      # the ordinary case still works
    later.jobs[-1][1]({"cloud_config": {"provider": "google_drive", "folder_id": "new-two"}})
    assert page._edits["cloud_folder_id"].text() == "new-two"


def test_a_login_test_is_not_shown_for_another_site(window, monkeypatch):
    later = Later()
    monkeypatch.setattr(settings_mod, "run_in_thread", later)
    page = window.settings_page
    page.refresh()
    later.jobs.clear()
    page._test_login()
    window.profile_combo.setCurrentText("two")
    assert page.conn_status.text() == ""
    later.answer(0, "✓ API key valid")
    assert page.conn_status.text() == ""


def test_a_tested_cloud_folder_is_not_kept_for_other_credentials(window, monkeypatch):
    later = Later()
    monkeypatch.setattr(settings_mod, "run_in_thread", later)
    page = window.settings_page
    page.refresh()
    page.gc_creds_edit.setText("first.json")
    later.jobs.clear()
    page._test_cloud()
    page.gc_creds_edit.setText("second.json")
    later.answer(0, ("Connected", "folder-of-first"))
    assert page.gc_folder_edit.text() != "folder-of-first"


def test_a_connection_test_is_not_shown_for_another_site(window, monkeypatch):
    started, release = threading.Event(), threading.Event()

    class Session:
        def __init__(self, *args, **kwargs):
            self.session = self

        def get(self, *args, **kwargs):
            started.set()
            assert release.wait(10)
            return type("Reply", (), {"status_code": 200, "close": lambda self: None,
                                      "headers": {"Content-Type": "application/sql"}})()

    monkeypatch.setattr(suyb_qt.backup_engine, "SnapSmackSession", Session)
    before = threading.active_count()
    window._test_connection()
    assert started.wait(10)
    window.profile_combo.setCurrentText("two")
    release.set()
    while threading.active_count() > before:
        APP.processEvents()
    APP.processEvents()
    assert "Ready to verify" in window.connection.text()


def test_a_backup_chosen_for_one_site_is_not_restored_to_another(window, sites, monkeypatch):
    package = sites / "one_backup.zip"
    package.write_bytes(b"x")
    window.restore_path.setText(str(package))
    window.kit_path.setText(str(package))
    window.media_path.setText(str(sites))
    window.reload_profiles("one")          # saving the same site keeps the choice
    assert window.restore_path.text() == str(package)
    window.profile_combo.setCurrentText("two")
    assert [edit.text() for edit in
            (window.restore_path, window.kit_path, window.media_path)] == ["", "", ""]


CHANGED = {"host": "one.example.test", "port": 21, "why": "changed", "old_fp": "a", "new_fp": "b"}


@pytest.fixture
def accepted(window, monkeypatch):
    """Accept a changed certificate and run the retry at once."""
    monkeypatch.setattr(window, "_offer_certificate_change",
                        lambda result, retry: (retry(), True)[1]
                        if result.get("certificate_change") or result.get("profiles") else False)


def test_a_backup_retry_is_for_the_sites_that_failed(window, accepted, monkeypatch):
    runs = []
    monkeypatch.setattr(window, "_run_backup_batch", lambda names, options: runs.append(
        (names, options["force_full"])))
    window.mode_full.setChecked(True)
    window._run_backup()
    window.profile_combo.setCurrentText("two")
    window._backup_done({"profiles": [{"name": "one", "certificate_change": CHANGED}]})
    for thread in threading.enumerate():
        if thread is not threading.current_thread() and thread.daemon:
            thread.join(.5)
    assert runs == [(["one"], True), (["one"], True)]


def test_a_restore_retry_is_for_the_site_that_failed(window, accepted, sites, monkeypatch):
    package = sites / "one_backup.zip"
    package.write_bytes(b"x")
    restored, asked, finished = [], [], threading.Semaphore(0)

    class Engine:
        def __init__(self, profile, **_kwargs):
            self.profile = profile

        def restore_from_zip(self, path):
            restored.append((self.profile["name"], path))
            finished.release()
            return {"certificate_change": CHANGED} if len(restored) == 1 else {"media_restored": True}

    monkeypatch.setattr(suyb_qt.restore_engine, "RestoreEngine", Engine)
    monkeypatch.setattr(QMessageBox, "question", staticmethod(
        lambda _parent, _title, text, *a: asked.append(text) or QMessageBox.Yes))
    window.src_local.setChecked(True)
    window.restore_path.setText(str(package))
    window._run_restore()
    window.profile_combo.setCurrentText("two")
    assert finished.acquire(timeout=10)
    for _ in range(200):
        APP.processEvents()
        if finished.acquire(timeout=.02):
            break
    APP.processEvents()
    assert restored == [("one", str(package))] * 2
    assert len(asked) == 2 and all("Restore one from" in text for text in asked)


def test_a_backup_list_is_read_again_when_the_site_changed(window, monkeypatch):
    later = Later()
    monkeypatch.setattr(manage, "run_in_thread", later)
    monkeypatch.setattr(manage, "make_client", lambda source, profile, cloud: profile["name"])
    monkeypatch.setattr(manage, "list_backups", lambda client: [
        {"id": client, "name": f"{client}_backup_2026-08-01_1200.zip", "size_bytes": 1,
         "date": "2026-08-01"}])
    page = next(p for p in window._page_widgets if isinstance(p, manage.ManagePage))
    page.refresh()
    window.profile_combo.setCurrentText("two")
    for index in range(2):
        if index < len(later.jobs):
            later.answer(index, later.jobs[index][0]())
    assert [backup["id"] for backup in page.visible_backups()] == ["two"]


@pytest.mark.parametrize("switched", [_other_site, _new_address, None])
def test_a_downloaded_package_is_not_handed_to_another_site(window, sites, monkeypatch, switched):
    later = Later()
    monkeypatch.setattr(manage, "run_in_thread", later)
    monkeypatch.setattr(manage, "make_client", lambda source, profile, cloud: object())
    page = next(p for p in window._page_widgets if isinstance(p, manage.ManagePage))
    # Only Backblaze packages are downloaded first, and its list is not per site.
    monkeypatch.setattr(page, "selected_source", lambda: {"kind": "b2", "label": "Backblaze"})
    page._listed_from = page._shown_source()
    package = sites / "one.zip"
    package.write_bytes(b"package")
    page._start_download([({"id": "1", "name": "one.zip"}, str(package))], restore_after=True)
    if switched:
        switched(window)
    later.answer(0, ([str(package)], []))
    assert package.read_bytes() == b"package"
    assert window.restore_path.text() == ("" if switched else str(package))
    if switched:
        assert "picked for one — example.test/one" in page.status_lbl.text()
        assert str(package) in page.status_lbl.text()
    else:
        assert window.src_local.isChecked()


def test_a_finished_backup_keeps_edits_made_while_it_ran(sites, monkeypatch):
    class Engine:
        def __init__(self, profile, **_kwargs):
            self.profile = profile

        def run(self):
            edited = profile_manager.load_profile(self.profile["name"])
            edited["api_key"] = "new-key"
            profile_manager.save_profile(edited)
            return {"success": True}

        def cancel(self):
            pass

    monkeypatch.setattr(suyb_core, "BackupEngine", Engine)
    for start in (lambda: suyb_core.start_backup("one"), suyb_core.start_backup_all):
        job = start()
        for _ in range(500):
            if suyb_core.job_status(job)["done"]:
                break
            threading.Event().wait(.02)
        assert suyb_core.job_status(job)["error"] is None
        saved = profile_manager.load_profile("one")
        assert saved["api_key"] == "new-key", "the finished backup undid an edit"
        assert saved["last_backup_date"]
        saved["api_key"] = "key-one"
        profile_manager.save_profile(saved)

# ===== SNAPSMACK EOF =====
