"""Durable, signed receipts on the Windows operator machine.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from datetime import datetime, timezone
from hashlib import sha256
import json
import os
import re
from threading import Lock

from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey


def _canonical(value):
    return json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=True).encode("ascii")


class EmergencyAudit:
    """Journal for a single Windows collector. The server never gets this key."""

    def __init__(self, path, signing_key: Ed25519PrivateKey):
        self._path = path
        self._key = signing_key
        self._lock = Lock()
        self._tail = "0" * 64
        self._available = True
        if path.exists():
            verifier = signing_key.public_key()
            with path.open("rb") as journal:
                for line in journal:
                    item = json.loads(line)
                    event = item["event"]
                    if not line.endswith(b"\n") or event["previous_sha256"] != self._tail:
                        raise ValueError("The emergency audit chain is incomplete.")
                    try:
                        verifier.verify(bytes.fromhex(item["signature"]), _canonical(event))
                    except InvalidSignature:
                        raise ValueError("The emergency audit signature is invalid.") from None
                    self._tail = sha256(_canonical(item)).hexdigest()

    def record_intent(self, *, request_id, session_sha256, operation_sha256, target, redacted_operation):
        """Return a receipt only after the Windows disk durably records the intent."""
        for value in (request_id, session_sha256, operation_sha256):
            if not isinstance(value, str) or not re.fullmatch(r"[0-9a-f]{64}", value):
                raise ValueError("Emergency audit identifiers must be 64 lowercase hexadecimal characters.")
        if target != "host" and not (isinstance(target, str) and re.fullmatch(r"[0-9]{1,10}", target)):
            raise ValueError("Invalid emergency operation target.")
        if not isinstance(redacted_operation, str) or not 0 < len(redacted_operation) <= 4096:
            raise ValueError("Invalid emergency operation summary.")
        return self._append(dict(kind="intent", request_id=request_id, session_sha256=session_sha256,
                                 operation_sha256=operation_sha256, target=target,
                                 operation=redacted_operation))

    def record_result(self, *, request_id, intent_sha256, outcome):
        for value in (request_id, intent_sha256):
            if not isinstance(value, str) or not re.fullmatch(r"[0-9a-f]{64}", value):
                raise ValueError("Emergency audit identifiers must be 64 lowercase hexadecimal characters.")
        if outcome not in {"success", "failed", "refused", "unconfirmed"}:
            raise ValueError("Invalid emergency operation outcome.")
        return self._append(dict(kind="result", request_id=request_id, intent_sha256=intent_sha256,
                                 outcome=outcome))

    def _append(self, fields):
        with self._lock:
            if not self._available:
                raise OSError("The emergency audit is unavailable after a failed append.")
            event = dict(fields, previous_sha256=self._tail, version=1,
                         recorded_at=datetime.now(timezone.utc).isoformat())
            receipt = {"event": event, "signature": self._key.sign(_canonical(event)).hex()}
            line = _canonical(receipt)
            # One Windows collector owns this file. Append and sync before sending
            # any receipt to the server. A partial append fails closed on restart.
            self._available = False
            with self._path.open("ab", buffering=0) as journal:
                if journal.write(line + b"\n") != len(line) + 1:
                    raise OSError("The emergency audit record was not fully written.")
                os.fsync(journal.fileno())
            self._tail = sha256(line).hexdigest()
            self._available = True
            return receipt

# ===== SNAPSMACK EOF =====
