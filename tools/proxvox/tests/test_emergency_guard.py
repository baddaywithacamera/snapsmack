"""Exercise the emergency request binding against a real signed receipt.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from datetime import datetime, timedelta
from hashlib import sha256
from pathlib import Path
import sys

import pytest
from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

from proxvox.emergency_audit import EmergencyAudit

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "server"))
import proxvox_emergency_guard as guard


@pytest.fixture
def authorization(tmp_path, monkeypatch):
    flag = tmp_path / "enabled"
    flag.touch()
    monkeypatch.setattr(guard, "ENABLE_FLAG", flag)
    key = Ed25519PrivateKey.generate()
    session = "1" * 64
    audit = EmergencyAudit(tmp_path / "journal.jsonl", key)
    receipt = audit.record_intent(
        request_id="2" * 64, session_sha256=sha256(session.encode()).hexdigest(),
        operation_sha256="3" * 64, target="106", redacted_operation="Read service state",
    )
    now = datetime.fromisoformat(receipt["event"]["recorded_at"])

    def verify(payload, signature):
        try:
            key.public_key().verify(signature, payload)
            return True
        except InvalidSignature:
            return False

    return receipt, dict(request_id="2" * 64, session=session, operation_sha256="3" * 64,
                         target="106", expires_at=now.timestamp() + 120, verify_signature=verify,
                         now=now)


def test_owner_can_disable_the_same_bound_request(authorization):
    receipt, arguments = authorization
    guard.verify_intent(receipt, **arguments)
    guard.disable_emergency_access()
    with pytest.raises(guard.EmergencyRefused, match="has not enabled"):
        guard.verify_intent(receipt, **arguments)


@pytest.mark.parametrize("field, replacement", [
    ("session", "4" * 64), ("request_id", "4" * 64),
    ("operation_sha256", "4" * 64), ("target", "101"),
])
def test_receipt_cannot_be_reused_for_another_request(authorization, field, replacement):
    receipt, arguments = authorization
    arguments[field] = replacement
    with pytest.raises(guard.EmergencyRefused, match="different request"):
        guard.verify_intent(receipt, **arguments)


def test_both_the_session_and_receipt_must_be_fresh(authorization):
    receipt, arguments = authorization
    with pytest.raises(guard.EmergencyRefused, match="authorization has expired"):
        guard.verify_intent(receipt, **dict(arguments, expires_at=arguments["now"].timestamp()))
    with pytest.raises(guard.EmergencyRefused, match="receipt expired"):
        guard.verify_intent(receipt, **dict(arguments, now=arguments["now"] + timedelta(seconds=61)))


@pytest.mark.parametrize("bad_expiry", [None, "not an expiry", True, float("inf"), float("nan")])
def test_invalid_session_expiry_is_a_clear_refusal(authorization, bad_expiry):
    receipt, arguments = authorization
    with pytest.raises(guard.EmergencyRefused, match="authorization has expired"):
        guard.verify_intent(receipt, **dict(arguments, expires_at=bad_expiry))


def test_a_receipt_with_edited_audit_content_fails_verification(authorization):
    receipt, arguments = authorization
    receipt["event"]["operation"] = "Edited after the Windows journal signed"
    with pytest.raises(guard.EmergencyRefused, match="signature could not be verified"):
        guard.verify_intent(receipt, **arguments)

# ===== SNAPSMACK EOF =====
