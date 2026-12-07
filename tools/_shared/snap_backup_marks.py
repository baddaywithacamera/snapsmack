"""Backup deletion marks shared by SMACK UP YOUR BACKUP and DRIVE BY (SS-1758).

Sean's ruling (room 11723, restated 7 Dec 2026, room 14521): SUYB must never
destroy a backup. Its Manage page may only MARK a backup for deletion. The
delete itself runs in DRIVE BY, at the machine, with a fresh TOTP code, and
only on backups the owner marked.

This module is the hand-off between the two, and it can only record intent:
it has no delete, trash or provider call of any kind. SUYB adds and removes
marks; DRIVE BY reads them, refuses anything unmarked, and clears a mark once
that backup has been moved to Trash/hidden.

The marks live beside DRIVE BY's deletion audit log:
    <SnapSmack home>/shared_library/driveby/delete_marks.json
One JSON document, written atomically. A mark is keyed by provider and the
provider's own file ID, so two files with the same name are never confused.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
"""

from __future__ import annotations

import json
import os
import tempfile
from datetime import datetime, timezone
from typing import Dict, List, Optional

FORMAT = 1
# SUYB and DRIVE BY spell Backblaze differently; a mark must match either way.
PROVIDER_ALIASES = {"backblaze_b2": "b2", "backblaze": "b2", "gdrive": "google_drive",
                    "drive": "google_drive"}


def default_marks_path() -> str:
    try:
        import snap_home
        base = os.path.join(snap_home.shared_library(), "driveby")
    except Exception:  # noqa: BLE001
        base = os.path.join(os.path.expanduser("~"), ".snapsmack", "driveby")
    return os.path.join(base, "delete_marks.json")


def normalise_provider(provider: str) -> str:
    value = str(provider or "").strip().lower()
    return PROVIDER_ALIASES.get(value, value)


def mark_key(provider: str, remote_id: str) -> str:
    return f"{normalise_provider(provider)}:{str(remote_id or '').strip()}"


def _read(path: str) -> Dict[str, dict]:
    try:
        with open(path, "r", encoding="utf-8") as handle:
            value = json.load(handle)
    except (OSError, ValueError, TypeError):
        return {}
    marks = value.get("marks") if isinstance(value, dict) else None
    return {k: v for k, v in marks.items() if isinstance(v, dict)} if isinstance(marks, dict) else {}


def _write(path: str, marks: Dict[str, dict]) -> None:
    directory = os.path.dirname(path)
    os.makedirs(directory, exist_ok=True)
    fd, temporary = tempfile.mkstemp(prefix=".delete-marks-", suffix=".tmp", dir=directory, text=True)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            json.dump({"format": FORMAT, "marks": marks}, handle, indent=2, sort_keys=True)
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary, path)
    except Exception:
        try:
            os.remove(temporary)
        except OSError:
            pass
        raise


def list_marks(path: Optional[str] = None) -> List[dict]:
    """Every current mark, oldest first."""
    marks = _read(path or default_marks_path())
    return sorted(marks.values(), key=lambda m: (m.get("marked_utc", ""), m.get("filename", "")))


def is_marked(provider: str, remote_id: str, path: Optional[str] = None) -> bool:
    if not str(remote_id or "").strip():
        return False
    return mark_key(provider, remote_id) in _read(path or default_marks_path())


def add_mark(provider: str, remote_id: str, filename: str, size_bytes: int = 0,
             site: str = "", path: Optional[str] = None) -> dict:
    """Record that the owner wants this backup deleted. Deletes nothing."""
    remote_id = str(remote_id or "").strip()
    if not remote_id:
        raise ValueError("A backup can only be marked by its cloud file ID.")
    target = path or default_marks_path()
    marks = _read(target)
    record = {
        "provider": normalise_provider(provider),
        "remote_id": remote_id,
        "filename": str(filename or ""),
        "size_bytes": max(0, int(size_bytes or 0)),
        "site": str(site or ""),
        "marked_utc": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "marked_in": "SMACK UP YOUR BACKUP",
    }
    marks[mark_key(provider, remote_id)] = record
    _write(target, marks)
    return record


def remove_mark(provider: str, remote_id: str, path: Optional[str] = None) -> bool:
    """Withdraw a mark (the owner changed their mind, or DRIVE BY finished)."""
    target = path or default_marks_path()
    marks = _read(target)
    if marks.pop(mark_key(provider, remote_id), None) is None:
        return False
    _write(target, marks)
    return True

# ===== SNAPSMACK EOF =====
