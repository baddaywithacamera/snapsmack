"""Verify that emergency request receipts depend on durable off-host evidence.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from hashlib import sha256
import json

import pytest
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

from proxvox import emergency_audit


def _intent(audit):
    return audit.record_intent(request_id="1" * 64, session_sha256="2" * 64,
                               operation_sha256="3" * 64, target="106",
                               redacted_operation="Read service state")


def test_intent_and_result_are_signed_and_chain_across_restarts(tmp_path):
    path = tmp_path / "emergency.jsonl"
    key = Ed25519PrivateKey.generate()
    first = _intent(emergency_audit.EmergencyAudit(path, key))
    first_line = path.read_bytes().rstrip(b"\n")
    assert json.loads(first_line) == first
    key.public_key().verify(bytes.fromhex(first["signature"]),
                            emergency_audit._canonical(first["event"]))

    audit = emergency_audit.EmergencyAudit(path, key)
    digest = sha256(first_line).hexdigest()
    second = audit.record_result(request_id="1" * 64, intent_sha256=digest, outcome="success")
    assert second["event"]["previous_sha256"] == digest
    assert second["event"]["intent_sha256"] == digest
    assert path.read_bytes().splitlines()[0] == first_line


def test_sync_failure_does_not_release_a_receipt_or_allow_another_append(tmp_path, monkeypatch):
    path = tmp_path / "emergency.jsonl"
    audit = emergency_audit.EmergencyAudit(path, Ed25519PrivateKey.generate())

    def fail_sync(_):
        raise OSError("fixture sync failure")

    monkeypatch.setattr(emergency_audit.os, "fsync", fail_sync)
    with pytest.raises(OSError, match="fixture sync failure"):
        _intent(audit)
    with pytest.raises(OSError, match="unavailable"):
        _intent(audit)


def test_incomplete_record_blocks_reopening(tmp_path):
    path = tmp_path / "emergency.jsonl"
    key = Ed25519PrivateKey.generate()
    _intent(emergency_audit.EmergencyAudit(path, key))
    path.write_bytes(path.read_bytes().rstrip(b"\n"))
    with pytest.raises(ValueError, match="chain is incomplete"):
        emergency_audit.EmergencyAudit(path, key)


def test_tampered_signature_blocks_reopening(tmp_path):
    path = tmp_path / "emergency.jsonl"
    key = Ed25519PrivateKey.generate()
    receipt = _intent(emergency_audit.EmergencyAudit(path, key))
    receipt["signature"] = "00" * 64
    path.write_bytes(emergency_audit._canonical(receipt) + b"\n")
    with pytest.raises(ValueError, match="signature is invalid"):
        emergency_audit.EmergencyAudit(path, key)

# ===== SNAPSMACK EOF =====
