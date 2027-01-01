"""Tests for the live key ledger, action verification and Qt status."""

import json
import os
from pathlib import Path
import sys
from unittest.mock import Mock

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
from PySide6.QtCore import QEventLoop, QTimer
from PySide6.QtWidgets import QApplication, QMessageBox, QPushButton
import pytest

ROOT = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(ROOT), str(ROOT.parent / "_shared")]

from keysplease_core.audit_log import LIVE_MARKER
from keysplease_core.providers import FleetKeysProvider
from keysplease_qt.main_window import MainWindow
from fixture_provider import FakeKeysProvider


@pytest.fixture(scope="module")
def app():
    return QApplication.instance() or QApplication([])


def stepup(window):
    window.pw_input.setText("fixture-password")
    window.totp_input.setText("246802")


def test_active_key_must_be_revoked_and_legacy_audit_stays_intact(app, tmp_path):
    log_file = tmp_path / "actions.jsonl"
    legacy = '{"action": "revoke", "outcome": "ok", "key_id": 101}\n'
    log_file.write_text(legacy, encoding="utf-8")
    window = MainWindow(FakeKeysProvider(), log_path=str(log_file), background=False, key_actions_available=True)
    flags = [window.table.item(row, 8).text() for row in range(window.table.rowCount())]
    assert any("EXPIRING SOON" in flag for flag in flags)
    assert any("REVOKED BUT STILL IN VAULT" in flag for flag in flags)
    assert window.table.item(3, 7).text() == "NOT READ"
    assert "Only a hub" in window.table.item(3, 8).text()
    assert not any("Create Key" in button.text() for button in window.findChildren(QPushButton))

    window.table.selectRow(0)
    assert window.preview_revoke_btn.isEnabled()
    assert not window.preview_delete_btn.isEnabled()
    assert [rec.key_id for rec in window.preview_batch("revoke")] == [101]
    window.confirm_input.setText("REVOKE 1 KEYS")
    assert window.execute_batch() == 0
    stepup(window)
    assert window.execute_batch() == 1
    assert window.pw_input.text() == window.totp_input.text() == ""

    window.table.selectRow(0)
    assert window.preview_delete_btn.isEnabled()
    window.preview_batch("delete")
    window.confirm_input.setText("DELETE 1 KEYS")
    stepup(window)
    assert window.execute_batch() == 1

    raw = log_file.read_text(encoding="utf-8")
    assert raw.startswith(legacy)
    rows = [json.loads(line) for line in raw.splitlines()]
    assert [row["action"] for row in rows] == ["revoke", LIVE_MARKER, "revoke", "delete"]
    assert all(row["source"] == "site_api" and "verified" in row["outcome"] for row in rows[2:])
    assert "fixture-password" not in raw and "246802" not in raw
    window.close()


def test_unavailable_actions_direct_users_to_site_admin(app):
    provider = FakeKeysProvider()
    provider.revoke_key = Mock()
    window = MainWindow(provider, background=False)
    window.table.selectRow(0)
    assert not window.preview_revoke_btn.isEnabled()
    assert "API Keys page" in window.preview_revoke_btn.toolTip()
    assert window.preview_batch("revoke") == []
    assert window.execute_batch() == 0
    provider.revoke_key.assert_not_called()
    window.close()


def test_live_gui_finishes_first_refresh_in_background(app):
    window = MainWindow(FakeKeysProvider())
    assert window._task is not None
    loop = QEventLoop()
    window._task.finished.connect(loop.quit)
    QTimer.singleShot(2000, loop.quit)
    loop.exec()
    assert window._task is None
    assert window.table.item(0, 7).text() == "ACTIVE"
    window.close()


def test_window_records_refusal_without_claiming_a_change(app, tmp_path):
    provider = FakeKeysProvider()
    provider.revoke_key = Mock(side_effect=RuntimeError("Site did not verify the change."))
    log_file = tmp_path / "audit.jsonl"
    window = MainWindow(provider, log_path=str(log_file), background=False, key_actions_available=True)
    window.table.selectRow(0)
    window.preview_batch("revoke")
    window.confirm_input.setText("REVOKE 1 KEYS")
    stepup(window)

    assert window.execute_batch() == 0
    assert "0 change(s) verified" in window.status_lbl.text()
    assert window.table.item(0, 7).text() == "ACTIVE"
    rows = [json.loads(line) for line in log_file.read_text(encoding="utf-8").splitlines()]
    assert rows[-1]["outcome"] == "Site did not verify the change."
    window.close()


def test_fleet_rotation_without_step_up_warns_instead_of_raising(app, monkeypatch):
    shown = []
    monkeypatch.setattr(QMessageBox, "warning", staticmethod(lambda *a, **k: shown.append(a[1])))
    window = MainWindow(FakeKeysProvider(), background=False)
    window.rotate_fleet_login_address()
    assert shown == ["Step-Up Required"]
    window.close()


def reply(payload, status=200):
    response = Mock()
    response.status_code = status
    response.json.return_value = payload
    return response


def profile(name, key):
    return {"site_url": f"https://{name}.invalid", "name": name, "extras": {"api_key_local": key}}


def key_metadata(active="1"):
    return {"id": 12, "label": "Fixture key", "key_type": "sybu", "key_prefix": "aabbccdd",
            "is_active": active}


def test_live_provider_uses_site_scoped_credentials_and_fresh_readback():
    session = Mock()
    session.request.side_effect = [
        reply({"ok": False, "error": "A full hub key is required"}, 403),
        reply({"ok": True, "keys": [key_metadata()]}),
        reply({"ok": True, "keys": [key_metadata()]}),
        reply({"ok": True, "key_id": 12, "action": "revoked"}),
        reply({"ok": True, "keys": [key_metadata("0")]}),
    ]
    provider = FleetKeysProvider(profiles=lambda: [
        profile("hub", "hub-fixture"), profile("left", "left-fixture"), profile("right", "right-fixture"),
        profile("missing", ""),
    ], session=session)
    left, right = provider.list_keys()
    assert left.is_active and right.is_active and left.key_id == right.key_id
    assert [read.site_name for read in provider.site_reads if read.error] == ["hub", "missing"]
    assert provider.revoke_key(right, "fixture-password", "246802").endswith("verified by fresh read.")
    write, verify = session.request.call_args_list[-2:]
    assert write.args == ("POST", "https://right.invalid/api.php")
    assert write.kwargs["params"] == {"route": "multisite/keys/revoke"}
    assert write.kwargs["headers"]["Authorization"] == "Bearer right-fixture"
    assert write.kwargs["headers"]["X-Snap-Site"] == "right.invalid"
    assert write.kwargs["json"] == {"key_id": 12, "reauth_password": "fixture-password", "reauth_totp": "246802"}
    assert write.kwargs["allow_redirects"] is False
    assert verify.args == ("GET", "https://right.invalid/api.php")
    assert verify.kwargs["params"] == {"route": "multisite/keys"}


def test_acknowledged_but_unconfirmed_change_is_not_success():
    session = Mock()
    session.request.side_effect = [
        reply({"ok": True, "keys": [key_metadata()]}),
        reply({"ok": True, "key_id": 12, "action": "revoked"}),
        reply({"ok": True, "keys": [key_metadata()]}),
    ]
    provider = FleetKeysProvider(profiles=lambda: [profile("left", "left-fixture")], session=session)
    record, = provider.list_keys()
    with pytest.raises(RuntimeError, match="current key list did not confirm"):
        provider.revoke_key(record, "fixture-password", "246802")
    assert session.request.call_count == 3


def test_refused_request_reason_does_not_record_credentials():
    session = Mock()
    session.request.side_effect = [
        reply({"ok": True, "keys": [key_metadata()]}),
        reply({"ok": False, "error": "Rejected left-fixture fixture-password 246802"}, 403),
    ]
    provider = FleetKeysProvider(profiles=lambda: [profile("left", "left-fixture")], session=session)
    record, = provider.list_keys()
    with pytest.raises(RuntimeError, match="HTTP 403: Rejected") as exc:
        provider.revoke_key(record, "fixture-password", "246802")
    assert "left-fixture" not in str(exc.value)
    assert "fixture-password" not in str(exc.value)
    assert "246802" not in str(exc.value)


# ===== SNAPSMACK EOF =====
