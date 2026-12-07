"""Verify a Windows audit receipt before the writer admits an emergency request.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from datetime import datetime, timezone
from hashlib import sha256
import json
import math
from pathlib import Path


ENABLE_FLAG = Path("/etc/proxvox/emergency-enabled")
MAX_RECEIPT_AGE_SECONDS = 60


class EmergencyRefused(RuntimeError):
    """The emergency authorization or receipt could not be established."""


def disable_emergency_access():
    """Remove the owner-enabled flag, refusing new requests without touching TOTP."""
    ENABLE_FLAG.unlink(missing_ok=True)


def require_emergency_enabled():
    if not ENABLE_FLAG.is_file() or ENABLE_FLAG.is_symlink():
        raise EmergencyRefused("The owner has not enabled emergency access.")


def authorization_remaining(expires_at, now):
    if (type(expires_at) not in (int, float)
            or (type(expires_at) is float and not math.isfinite(expires_at))
            or now >= expires_at):
        raise EmergencyRefused("The host write authorization has expired.")
    return expires_at - now


def verify_intent(receipt, *, request_id, session, operation_sha256, target,
                  expires_at, verify_signature, now=None):
    """Bind an already attested writer session and exact request to its journal."""
    require_emergency_enabled()
    now = now or datetime.now(timezone.utc)
    authorization_remaining(expires_at, now.timestamp())
    try:
        event = receipt["event"]
        signature = bytes.fromhex(receipt["signature"])
        recorded_at = datetime.fromisoformat(event["recorded_at"])
        age = (now - recorded_at).total_seconds()
        expected = {
            "kind": "intent",
            "version": 1,
            "request_id": request_id,
            "session_sha256": sha256(session.encode("utf-8")).hexdigest(),
            "operation_sha256": operation_sha256,
            "target": target,
        }
        if not -5 <= age <= MAX_RECEIPT_AGE_SECONDS or any(event[k] != v for k, v in expected.items()):
            raise EmergencyRefused("The audit receipt expired or belongs to a different request.")
        payload = json.dumps(event, sort_keys=True, separators=(",", ":"), ensure_ascii=True).encode("ascii")
    except (AttributeError, KeyError, TypeError, ValueError):
        raise EmergencyRefused("The request lacks a valid off-host audit receipt.") from None
    if len(signature) != 64 or not verify_signature(payload, signature):
        raise EmergencyRefused("The off-host audit signature could not be verified.")
    # The writer must still consume its one-use nonce, recheck its session
    # and recheck ENABLE_FLAG immediately before invoking the approved action.


if __name__ == "__main__":
    import sys

    if sys.argv[1:] != ["disable"]:
        sys.exit("Expected: proxvox_emergency_guard.py disable")
    disable_emergency_access()
    print("PROX VOX emergency access disabled for new requests.")

# ===== SNAPSMACK EOF =====
