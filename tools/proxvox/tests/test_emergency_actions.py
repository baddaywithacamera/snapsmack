"""Verify owner-pinned recovery actions without running privileged commands.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from hashlib import sha256
import json
from pathlib import Path
import sys
import time
from unittest.mock import Mock

import pytest
from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

from proxvox.emergency_audit import EmergencyAudit

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "server"))
import proxvox_emergency_actions as actions
import proxvox_emergency_guard as guard


@pytest.fixture
def installed(tmp_path, monkeypatch):
    folder = tmp_path / "recovery"
    folder.mkdir()
    action = folder / "service-status"
    action.write_bytes(b"fixture owner action")
    registry = tmp_path / "registry.json"
    registry.write_text(json.dumps({"service-status": {
        "sha256": sha256(action.read_bytes()).hexdigest(), "target": "106", "timeout_seconds": 15,
    }}), encoding="utf-8")
    monkeypatch.setattr(actions, "ACTION_DIR", folder)
    monkeypatch.setattr(actions, "ACTION_REGISTRY", registry)
    monkeypatch.setattr(actions, "_check_owner_path", Mock())
    return action


@pytest.fixture
def authorization(installed, tmp_path, monkeypatch):
    flag = tmp_path / "enabled"
    flag.touch()
    monkeypatch.setattr(guard, "ENABLE_FLAG", flag)
    action = actions.read_action("service-status")
    key = Ed25519PrivateKey.generate()
    session = "1" * 64
    request_id = "2" * 64
    audit = EmergencyAudit(tmp_path / "windows.jsonl", key)
    receipt = audit.record_intent(request_id=request_id, session_sha256=sha256(session.encode()).hexdigest(),
                                  operation_sha256=action.operation_sha256, target="106",
                                  redacted_operation="Read service state")

    def verify(payload, signature):
        try:
            key.public_key().verify(signature, payload)
            return True
        except InvalidSignature:
            return False

    return dict(request_id=request_id, session=session, receipt=receipt, verify_signature=verify,
                check_session=Mock(return_value=time.time() + 20), consume_nonce=Mock(),
                audit=Mock(return_value=True))


def test_runner_uses_exact_file_and_rechecks_authority(installed, authorization, monkeypatch):
    action = actions.read_action("service-status")
    events = []
    authorization["check_session"].side_effect = lambda _: events.append("session") or time.time() + 20
    authorization["consume_nonce"].side_effect = lambda *_: events.append("nonce")
    authorization["audit"].side_effect = lambda event, _: events.append(event) or True

    def execute(argv, **kwargs):
        assert events == ["session", "nonce", "emergency-action-intent", "session", "session"]
        assert argv == [str(installed)]
        assert kwargs["timeout"] == 15
        assert "shell" not in kwargs
        return Mock(returncode=0)

    monkeypatch.setattr(actions.subprocess, "run", execute)
    assert actions.run_authorized_action(action, **authorization) == 0
    assert events[-1] == "emergency-action-result"


def test_unknown_or_changed_action_is_refused(installed, authorization, monkeypatch):
    for name in ("../service-status", "missing"):
        with pytest.raises(actions.EmergencyRefused):
            actions.read_action(name)
    action = actions.read_action("service-status")
    installed.write_bytes(b"different contents")
    process = Mock()
    monkeypatch.setattr(actions.subprocess, "run", process)
    with pytest.raises(actions.EmergencyRefused, match="owner-pinned"):
        actions.run_authorized_action(action, **authorization)
    process.assert_not_called()


@pytest.mark.parametrize("blocked_by", ["expired", "revoked", "receipt", "nonce", "disabled", "audit"])
def test_no_execution_when_an_authorization_step_fails(authorization, monkeypatch, blocked_by):
    action = actions.read_action("service-status")
    if blocked_by == "expired":
        authorization["check_session"].return_value = time.time() - 1
    elif blocked_by == "revoked":
        authorization["check_session"].side_effect = [time.time() + 20, time.time() - 1]
    elif blocked_by == "receipt":
        authorization["receipt"]["event"]["target"] = "101"
    elif blocked_by == "nonce":
        authorization["consume_nonce"].side_effect = actions.EmergencyRefused("Already used")
    elif blocked_by == "disabled":
        authorization["audit"].side_effect = lambda *_: guard.disable_emergency_access() or True
    else:
        authorization["audit"].return_value = False

    process = Mock()
    monkeypatch.setattr(actions.subprocess, "run", process)
    with pytest.raises(actions.EmergencyRefused):
        actions.run_authorized_action(action, **authorization)
    process.assert_not_called()

# ===== SNAPSMACK EOF =====
