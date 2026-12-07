"""SS-1758: DRIVE BY deletes only backups the owner marked in SMACK UP YOUR BACKUP.

Sean, room 11723, restated 7 Dec 2026 (room 14521): SUYB never destroys a
backup; it only marks one. DRIVE BY deletes, at the machine, with a fresh TOTP
code, and only marked backups. This narrows DRIVE BY: before, it pruned by its
own keep rule alone.

Every mark here goes to a scratch file; the real marks file is never touched.
"""

# SNAPSMACK_EOF_HEADER

import ast
import json
import os
import sys

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

from PySide6.QtCore import Qt
from PySide6.QtWidgets import QApplication

HERE = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
SHARED = os.path.abspath(os.path.join(HERE, "..", "_shared"))
for path in (HERE, SHARED):
    if path not in sys.path:
        sys.path.insert(0, path)

import snap_backup_marks
from driveby_core.auth_state import save_sybu_drive_authorization
from driveby_core.executor import execute_prune_plan
from driveby_core.models import BackupRecord
from driveby_core.providers import FakeDriveProvider
from driveby_core.retention import KeepRule, build_prune_plan
from driveby_qt.main_window import MainWindow


class _Store:
    def __init__(self):
        self._data = {}

    def get(self, key, default=""):
        return self._data.get(key, default)

    def set(self, key, value):
        self._data[key] = str(value)


def _linked():
    """A linked Drive grant, built the way test_driveby_prune_and_security does."""
    store = _Store()
    save_sybu_drive_authorization(store, json.dumps({
        "token": "ya29.test-access", "refresh_token": "1//test-refresh-token",
        "token_uri": "https://oauth2.googleapis.com/token",
        "client_id": "test-client.apps.googleusercontent.com", "client_secret": "test-secret"}))
    return store


class _Drive:
    provider_id = "google_drive"
    recovery_days = 30

    def __init__(self):
        self.trashed = []

    def is_authenticated(self):
        return True

    def trash_backup(self, record):
        self.trashed.append(record.remote_id)
        return {"action": "drive_trash", "remote_id": record.remote_id, "recovery_days": 30}


def _records():
    return [BackupRecord("google_drive", "blog", f"blog_full_2026-11-{d:02d}.zip", "full",
                         f"2026-11-{d:02d}", 100, False, False, f"id-{d}") for d in (20, 10, 1)]


def _plan():
    plan = build_prune_plan(_records(), KeepRule(keep_last_n=1, keep_one_per_month=False))
    assert {r.remote_id for r in plan.prune} == {"id-10", "id-1"}
    return plan


def _run(plan, drive, tmp_path, marks):
    return execute_prune_plan(plan, {"google_drive": drive}, cred_store=_linked(),
                              totp_code="246810", stepup_verifier=lambda c: (c == "246810", "ok"),
                              log_path=str(tmp_path / "audit.jsonl"), dry_run=False,
                              marks_path=marks)


def test_unmarked_backups_are_refused_even_with_a_good_code(tmp_path):
    drive, marks = _Drive(), str(tmp_path / "marks.json")
    res = _run(_plan(), drive, tmp_path, marks)
    assert res.ok is False
    assert "not marked for deletion" in res.message
    assert drive.trashed == []
    assert not os.path.exists(tmp_path / "audit.jsonl"), "refused before any audit write"


def test_one_unmarked_item_refuses_the_whole_batch(tmp_path):
    drive, marks = _Drive(), str(tmp_path / "marks.json")
    snap_backup_marks.add_mark("google_drive", "id-10", "blog_full_2026-11-10.zip", path=marks)
    res = _run(_plan(), drive, tmp_path, marks)
    assert res.ok is False
    assert drive.trashed == []
    assert any("blog_full_2026-11-01.zip" in e for e in res.errors)


def test_marked_backups_are_trashed_and_their_marks_cleared(tmp_path):
    drive, marks = _Drive(), str(tmp_path / "marks.json")
    for rec in _plan().prune:
        snap_backup_marks.add_mark(rec.provider, rec.remote_id, rec.filename, path=marks)
    res = _run(_plan(), drive, tmp_path, marks)
    assert res.ok is True
    assert sorted(drive.trashed) == ["id-1", "id-10"]
    assert snap_backup_marks.list_marks(marks) == []


def test_marks_unreadable_module_fails_closed(tmp_path, monkeypatch):
    drive, marks = _Drive(), str(tmp_path / "marks.json")
    for rec in _plan().prune:
        snap_backup_marks.add_mark(rec.provider, rec.remote_id, rec.filename, path=marks)
    monkeypatch.setitem(sys.modules, "snap_backup_marks", None)
    res = _run(_plan(), drive, tmp_path, marks)
    assert res.ok is False
    assert drive.trashed == []


def test_window_offers_only_marked_backups(tmp_path):
    app = QApplication.instance() or QApplication([])
    marks = str(tmp_path / "marks.json")
    drive = FakeDriveProvider(authenticated=True)
    win = MainWindow(providers=[drive], log_path=str(tmp_path / "audit.jsonl"),
                     cred_store=_linked(), marks_path=marks)
    win.setAttribute(Qt.WA_DontShowOnScreen, True)
    win.mode_toggle_btn.setChecked(True)
    win.keep_n_spin.setValue(1)
    win.keep_monthly_cb.setChecked(False)
    assert win.preview_prune().prune == [], "nothing marked, nothing offered"
    candidates = build_prune_plan(win._all_records, KeepRule(keep_last_n=1, keep_one_per_month=False)).prune
    assert len(candidates) >= 2
    chosen = candidates[0]
    snap_backup_marks.add_mark(chosen.provider, chosen.remote_id, chosen.filename, path=marks)
    offered = win.preview_prune().prune
    assert [r.remote_id for r in offered] == [chosen.remote_id]
    assert "marked for deletion in SMACK UP YOUR BACKUP" in win.preview_lbl.text()
    win.close()
    app.processEvents()


def test_marks_module_records_intent_only(tmp_path):
    marks = str(tmp_path / "marks.json")
    snap_backup_marks.add_mark("backblaze_b2", "f-1", "a.zip", 5, "site", path=marks)
    assert snap_backup_marks.is_marked("b2", "f-1", path=marks), "provider spellings match"
    assert not snap_backup_marks.is_marked("b2", "", path=marks)
    assert snap_backup_marks.remove_mark("b2", "f-1", path=marks) is True
    assert snap_backup_marks.list_marks(marks) == []
    # It can only record intent: no provider client, network or delete call.
    source = open(snap_backup_marks.__file__, encoding="utf-8").read()
    tree = ast.parse(source)
    imported = {a.name.split(".")[0] for n in ast.walk(tree)
                if isinstance(n, (ast.Import, ast.ImportFrom))
                for a in (n.names if isinstance(n, ast.Import) else [ast.alias(n.module or "")])}
    assert imported <= {"__future__", "json", "os", "tempfile", "datetime", "typing", "snap_home"}
    called = {n.func.attr for n in ast.walk(tree)
              if isinstance(n, ast.Call) and isinstance(n.func, ast.Attribute)}
    for forbidden in ("delete_file", "trash_backup", "hide_file", "delete_file_version", "unlink", "rmtree"):
        assert forbidden not in called

# ===== SNAPSMACK EOF =====
