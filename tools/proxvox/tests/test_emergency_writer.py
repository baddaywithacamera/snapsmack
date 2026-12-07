"""Exercise the pinned recovery writer without invoking a privileged action.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from hashlib import sha256
import json
from pathlib import Path
import shutil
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
import proxvox_writer as writer


@pytest.fixture
def integration(tmp_path, monkeypatch):
    directory = tmp_path / "actions"
    directory.mkdir()
    binary = directory / "service-status"
    binary.write_bytes(b"owner-pinned fixture")
    manifest = tmp_path / "registry.json"
    manifest.write_text(json.dumps({"service-status": {
        "sha256": sha256(binary.read_bytes()).hexdigest(), "target": "106", "timeout_seconds": 15,
    }}))
    enabled = tmp_path / "enabled"
    enabled.touch()
    monkeypatch.setattr(actions, "ACTION_DIR", directory)
    monkeypatch.setattr(actions, "ACTION_REGISTRY", manifest)
    monkeypatch.setattr(actions, "_check_owner_path", Mock())
    monkeypatch.setattr(guard, "ENABLE_FLAG", enabled)
    monkeypatch.setattr(writer, "WRITE_NONCES", str(tmp_path / "nonces"))
    monkeypatch.setattr(writer, "_assert_private_nonce_directory", Mock())
    session = "1" * 64
    account = "proxvox@pve"

    def check_session(user, supplied):
        if user != account or supplied != session:
            raise writer.Refused("The fixture session is inactive.")
        return time.time() + 60

    key = Ed25519PrivateKey.generate()

    def verify_signature(payload, signature):
        try:
            key.public_key().verify(signature, payload)
            return True
        except InvalidSignature:
            return False

    monkeypatch.setattr(actions, "verify_audit_signature", verify_signature)
    monkeypatch.setattr(writer, "_check_write_session", check_session)
    monkeypatch.setattr(writer, "_audit", Mock(return_value=True))
    process = Mock(return_value=Mock(returncode=0))
    monkeypatch.setattr(actions.subprocess, "run", process)
    journal = EmergencyAudit(tmp_path / "windows.jsonl", key)
    return binary, journal, process


def test_writer_requires_exact_signed_intent_and_consumes_nonce(integration, monkeypatch):
    binary, journal, process = integration
    session = "1" * 64
    prepare = {"session": session, "action": "service-status"}
    monkeypatch.setattr(writer, "_read_session_request", lambda: prepare)
    issued = writer.dispatch("prepare-recovery-action proxvox@pve")
    process.assert_not_called()
    receipt = journal.record_intent(
        request_id=issued["request_id"], session_sha256=sha256(session.encode()).hexdigest(),
        operation_sha256=issued["operation_sha256"], target=issued["target"],
        redacted_operation="Read service state",
    )
    run = dict(prepare, request_id=issued["request_id"], receipt=receipt)
    monkeypatch.setattr(writer, "_read_session_request", lambda: dict(run, command="hostname"))
    with pytest.raises(writer.Refused, match="Invalid recovery action request fields"):
        writer.dispatch("run-recovery-action proxvox@pve")
    monkeypatch.setattr(writer, "_read_session_request", lambda: dict(run, session="4" * 64))
    with pytest.raises(writer.Refused, match="session is inactive"):
        writer.dispatch("run-recovery-action proxvox@pve")
    process.assert_not_called()

    monkeypatch.setattr(writer, "_read_session_request", lambda: run)
    assert writer.dispatch("run-recovery-action proxvox@pve")["exit_status"] == 0
    process.assert_called_once()
    assert process.call_args.args[0] == [str(binary)]
    with pytest.raises(writer.Refused, match="already used"):
        writer.dispatch("run-recovery-action proxvox@pve")
    process.assert_called_once()


def test_owner_public_key_pin_with_openssl(tmp_path, monkeypatch):
    openssl = shutil.which("openssl")
    if not openssl:
        pytest.skip("OpenSSL is unavailable for the Ed25519 pin check.")
    key = Ed25519PrivateKey.generate()
    pin = tmp_path / "collector.pub"
    pin.write_bytes(key.public_key().public_bytes_raw())
    monkeypatch.setattr(actions, "_OPENSSL", openssl)
    monkeypatch.setattr(actions, "_check_owner_path", Mock())
    monkeypatch.setattr(actions, "AUDIT_PUBLIC_KEY", pin)
    payload = b"fixture Windows receipt"
    assert actions.verify_audit_signature(payload, key.sign(payload))
    assert not actions.verify_audit_signature(payload + b" edited", key.sign(payload))
    other = Ed25519PrivateKey.generate()
    pin.write_bytes(other.public_key().public_bytes_raw())
    assert not actions.verify_audit_signature(payload, key.sign(payload))

# ===== SNAPSMACK EOF =====
