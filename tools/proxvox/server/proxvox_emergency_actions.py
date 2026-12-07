"""Run an owner-pinned recovery action after the writer authorizes it.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from dataclasses import dataclass
from hashlib import sha256
import json
from pathlib import Path
import re
import stat
import subprocess
from tempfile import TemporaryDirectory
import time

from proxvox_emergency_guard import (
    EmergencyRefused, authorization_remaining, require_emergency_enabled, verify_intent,
)


ACTION_DIR = Path("/usr/local/libexec/proxvox-recovery")
ACTION_REGISTRY = Path("/etc/proxvox/recovery-actions.json")
AUDIT_PUBLIC_KEY = Path("/etc/proxvox/emergency-audit.ed25519.pub")
_OPENSSL = "/usr/bin/openssl"
_ED25519_SPKI = bytes.fromhex("302a300506032b6570032100")


@dataclass(frozen=True)
class RecoveryAction:
    name: str
    target: str
    filename: Path
    sha256: str
    timeout: int

    @property
    def operation_sha256(self):
        data = [self.name, self.target, str(self.filename), self.sha256, self.timeout]
        return sha256(json.dumps(data, separators=(",", ":")).encode("ascii")).hexdigest()


def _check_owner_path(path, kind):
    info = path.lstat()
    if (info.st_uid != 0 or info.st_mode & (stat.S_IWGRP | stat.S_IWOTH)
            or not kind(info.st_mode)):
        raise EmergencyRefused("The recovery action or its registry is not owner-controlled.")


def verify_audit_signature(payload, signature):
    """Use the explicit host-owner key pin. The requester supplies no key."""
    try:
        for directory in AUDIT_PUBLIC_KEY.parents:
            _check_owner_path(directory, stat.S_ISDIR)
        _check_owner_path(AUDIT_PUBLIC_KEY, stat.S_ISREG)
        with AUDIT_PUBLIC_KEY.open("rb") as pin:
            public_key = pin.read(33)
        if len(public_key) != 32 or len(signature) != 64:
            return False
        with TemporaryDirectory(prefix="proxvox-audit-") as directory:
            root = Path(directory)
            key = root / "key.der"
            data = root / "payload"
            sig = root / "signature"
            key.write_bytes(_ED25519_SPKI + public_key)
            data.write_bytes(payload)
            sig.write_bytes(signature)
            result = subprocess.run(
                [_OPENSSL, "pkeyutl", "-verify", "-pubin", "-keyform", "DER",
                 "-inkey", str(key), "-rawin", "-in", str(data), "-sigfile", str(sig)],
                stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                timeout=4, check=False,
            )
    except (OSError, subprocess.TimeoutExpired):
        return False
    return result.returncode == 0


def read_action(name):
    """Resolve an action ID. The recovery client supplies neither a path nor arguments."""
    if not isinstance(name, str) or not re.fullmatch(r"[a-z][a-z0-9-]{0,63}", name):
        raise EmergencyRefused("Invalid recovery action name.")
    path = ACTION_DIR / name
    try:
        for directory in set(path.parents) | set(ACTION_REGISTRY.parents):
            _check_owner_path(directory, stat.S_ISDIR)
        _check_owner_path(ACTION_REGISTRY, stat.S_ISREG)
        _check_owner_path(path, stat.S_ISREG)
        with ACTION_REGISTRY.open(encoding="utf-8") as registry:
            entry = json.load(registry)[name]
        digest = entry["sha256"]
        target = entry["target"]
        timeout = entry["timeout_seconds"]
        if (not isinstance(digest, str) or not re.fullmatch(r"[0-9a-f]{64}", digest)
                or not isinstance(target, str) or not re.fullmatch(r"host|[1-9][0-9]{0,9}", target)
                or type(timeout) is not int or not 1 <= timeout <= 120):
            raise EmergencyRefused("Invalid owner recovery action definition.")
        with path.open("rb") as action_file:
            actual = sha256()
            for block in iter(lambda: action_file.read(65536), b""):
                actual.update(block)
        if actual.hexdigest() != digest:
            raise EmergencyRefused("The recovery action differs from the owner-pinned file.")
    except (OSError, ValueError, TypeError, KeyError):
        raise EmergencyRefused("No usable owner-pinned recovery action exists.") from None
    return RecoveryAction(name, target, path, digest, timeout)


def run_authorized_action(action, *, request_id, session, receipt, verify_signature,
                          check_session, consume_nonce, audit):
    """Run the pinned file after the live session, signed intent and nonce pass."""
    if read_action(action.name) != action:
        raise EmergencyRefused("The owner changed the recovery action while it awaited authorization.")
    operation = action.operation_sha256
    detail = dict(request_id=request_id, action=action.name, target=action.target, operation_sha256=operation)

    def recheck():
        verify_intent(receipt, request_id=request_id, session=session, operation_sha256=operation,
                      target=action.target, expires_at=check_session(session),
                      verify_signature=verify_signature)

    recheck()
    consume_nonce(session, request_id, action.target, operation)
    if not audit("emergency-action-intent", detail):
        raise EmergencyRefused("The local audit could not record the recovery action.")
    recheck()
    if read_action(action.name) != action:
        raise EmergencyRefused("The owner changed the recovery action while it awaited authorization.")
    available = authorization_remaining(check_session(session), time.time())
    require_emergency_enabled()
    try:
        result = subprocess.run(
            [str(action.filename)], cwd="/", env={"PATH": "/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL": "C"},
            stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            timeout=min(action.timeout, available), check=False,
        )
    except (OSError, subprocess.TimeoutExpired):
        audit("emergency-action-result", dict(detail, outcome="unconfirmed"))
        raise EmergencyRefused("The recovery action could not complete. Check the host before retrying.") from None
    if not audit("emergency-action-result", dict(detail, exit_status=result.returncode)):
        raise EmergencyRefused("The recovery action ran, but its outcome could not be audited. Check the host before retrying.")
    return result.returncode

# ===== SNAPSMACK EOF =====
