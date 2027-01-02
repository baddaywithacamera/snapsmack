"""The list follows the rule on screen, real names keep sites apart, revoke revokes."""

# SNAPSMACK_EOF_HEADER

import json
import os
import sys

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

from PySide6.QtWidgets import QApplication

HERE = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
SHARED = os.path.abspath(os.path.join(HERE, "..", "_shared"))
for path in (HERE, SHARED):
    if path not in sys.path:
        sys.path.insert(0, path)

import snap_backup_marks
from driveby_core.auth_state import (
    CRED_DRIVE_REVOKE_PENDING, SHARED_GOOGLE_CREDS_KEY, SYBU_DRIVE_TOKEN_KEY,
    get_drive_auth_state, revoke_drive_grant)
from driveby_core.models import BackupRecord, parse_suyb_filename
from driveby_core.providers import FakeDriveProvider
from driveby_core.retention import KeepRule, build_prune_plan
from driveby_qt.main_window import MainWindow


def record(name, remote_id):
    parsed = parse_suyb_filename(name)
    return BackupRecord("google_drive", parsed["blog"], name, parsed["backup_type"],
                        parsed["date_iso"], 10, remote_id=remote_id)


@pytest.mark.parametrize("name, blog, kind", [
    ("photo-walk.ca_backup_2026-11-16_03-00-00.zip", "photo-walk.ca", "backup"),
    ("photo-walk.ca_recovery_kit_2026-11-16_03-00-00.tar.gz", "photo-walk.ca", "recovery_kit"),
    ("photo-walk.ca_full_2026-11-16_03-00-00.sql", "photo-walk.ca", "full"),
    ("full-frame.ca_schema_2026-11-16_03-00-00.sql", "full-frame.ca", "schema"),
])
def test_the_names_suyb_writes_are_understood(name, blog, kind):
    assert parse_suyb_filename(name) == {"blog": blog, "backup_type": kind, "date_iso": "2026-11-16"}


def test_the_newest_backup_of_every_site_and_kind_is_kept():
    records = [
        record("photo-walk.ca_backup_2026-11-16_03-00-00.zip", "walk-zip"),
        record("photo-walk.ca_recovery_kit_2026-11-16_03-00-00.tar.gz", "walk-kit"),
        record("photo-day.ca_backup_2026-11-10_03-00-00.zip", "day-zip"),
        record("photo-day.ca_backup_2026-11-09_03-00-00.zip", "day-old"),
    ]
    plan = build_prune_plan(records, KeepRule(keep_last_n=1, keep_one_per_month=False))
    assert [r.remote_id for r in plan.prune] == ["day-old"]


class Store(dict):
    def set(self, key, value):
        self[key] = str(value)


def test_changing_the_keep_rule_changes_what_would_be_trashed(tmp_path):
    app = QApplication.instance() or QApplication([])
    marks = str(tmp_path / "marks.json")
    names = [f"a.ca_backup_2026-11-{d:02d}_03-00-00.zip" for d in (1, 2, 3, 4)]
    for name in names:
        snap_backup_marks.add_mark("google_drive", name, name, path=marks)
    store = Store({SYBU_DRIVE_TOKEN_KEY: json.dumps({"refresh_token": "r"})})
    win = MainWindow(providers=[FakeDriveProvider([record(n, n) for n in names])],
                     cred_store=store, marks_path=marks)
    win.keep_monthly_cb.setChecked(False)
    win.refresh_inventory()
    win._set_prune_mode(True)
    assert len(win._plan.prune) == 2
    win.confirm_input.setText("DELETE 2 BACKUPS")
    win.keep_n_spin.setValue(3)
    assert [r.filename for r in win._plan.prune] == [names[0]]
    assert win.confirm_input.text() == ""
    win.keep_n_spin.setValue(1)
    win.keep_monthly_cb.setChecked(True)
    assert len(win._plan.prune) == 3
    win.close()
    app.processEvents()


class Answer:
    def __init__(self, status, body=None):
        self.status_code, self.body = status, body

    def json(self):
        return self.body


def test_revoke_reaches_the_grant_saved_beside_the_credentials_file(tmp_path):
    credentials = tmp_path / "google.json"
    credentials.write_text("{}", encoding="utf-8")
    token = tmp_path / "google_token.json"
    token.write_text(json.dumps({"refresh_token": "plain"}), encoding="utf-8")
    store = Store({SHARED_GOOGLE_CREDS_KEY: str(credentials)})
    assert get_drive_auth_state(store).linked
    sent = []
    ok, _msg = revoke_drive_grant(store, post_fn=lambda _u, data, **_k: sent.append(data) or Answer(503))
    assert not ok and token.exists() and not get_drive_auth_state(store).deletes_allowed
    ok, _msg = revoke_drive_grant(store, post_fn=lambda _u, data, **_k: sent.append(data) or Answer(200))
    assert ok and sent == [{"token": "plain"}] * 2
    assert not get_drive_auth_state(store).linked and credentials.exists()


@pytest.mark.parametrize("beside, kept", [("vault", False), ("another account", True)])
def test_only_the_grant_that_was_revoked_is_removed(tmp_path, beside, kept):
    credentials = tmp_path / "google.json"
    credentials.write_text("{}", encoding="utf-8")
    token = tmp_path / "google_token.json"
    token.write_text(json.dumps({"token": "older", "refresh_token": beside}), encoding="utf-8")
    store = Store({SHARED_GOOGLE_CREDS_KEY: str(credentials),
                   SYBU_DRIVE_TOKEN_KEY: json.dumps({"token": "newer", "refresh_token": "vault"})})
    sent = []
    revoke = lambda: revoke_drive_grant(store, post_fn=lambda _u, data, **_k: sent.append(data["token"]) or Answer(200))
    ok, msg = revoke()
    assert ok and sent == ["vault"]
    assert token.exists() is kept and ("Revoke again" in msg) is kept
    assert get_drive_auth_state(store).linked is kept
    if kept:
        assert revoke()[0] and sent == ["vault", "another account"]
        assert not token.exists() and not get_drive_auth_state(store).linked


@pytest.mark.parametrize("error, gone", [("invalid_token", True), ("invalid_request", False)])
def test_a_grant_already_gone_at_google_does_not_stay_pending_for_ever(error, gone):
    store = Store({SYBU_DRIVE_TOKEN_KEY: json.dumps({"refresh_token": "r"})})
    ok, _msg = revoke_drive_grant(store, post_fn=lambda *_a, **_k: Answer(400, {"error": error}))
    assert ok is gone
    assert (store[CRED_DRIVE_REVOKE_PENDING] == "") is gone

# ===== SNAPSMACK EOF =====
