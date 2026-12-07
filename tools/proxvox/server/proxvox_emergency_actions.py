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

from proxvox_emergency_guard import EmergencyRefused


ACTION_DIR = Path("/usr/local/libexec/proxvox-recovery")
ACTION_REGISTRY = Path("/etc/proxvox/recovery-actions.json")


@dataclass(frozen=True)
class RecoveryAction:
    name: str
    filename: Path
    sha256: str
    timeout: int

    @property
    def operation_sha256(self):
        data = [self.name, str(self.filename), self.sha256, self.timeout]
        return sha256(json.dumps(data, separators=(",", ":")).encode("ascii")).hexdigest()


def _check_owner_path(path, kind):
    info = path.lstat()
    if (info.st_uid != 0 or info.st_mode & (stat.S_IWGRP | stat.S_IWOTH)
            or not kind(info.st_mode)):
        raise EmergencyRefused("The recovery action or its registry is not owner-controlled.")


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
        timeout = entry["timeout_seconds"]
        if (not isinstance(digest, str) or not re.fullmatch(r"[0-9a-f]{64}", digest)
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
    return RecoveryAction(name, path, digest, timeout)


def run_authorized_action(action, recheck):
    """Invoke the reviewed file with no client arguments or shell interpolation."""
    if read_action(action.name) != action:
        raise EmergencyRefused("The owner changed the recovery action while it awaited authorization.")
    recheck()
    try:
        result = subprocess.run(
            [str(action.filename)], cwd="/", env={"PATH": "/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL": "C"},
            stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            timeout=action.timeout, check=False,
        )
    except (OSError, subprocess.TimeoutExpired):
        raise EmergencyRefused("The recovery action could not complete. Check the host before retrying.") from None
    return result.returncode

# ===== SNAPSMACK EOF =====
