"""Reviewed regular-file operations for the shared authorization window.

# SNAPSMACK_EOF_HEADER
"""
from dataclasses import dataclass
import hashlib
import json
from pathlib import Path, PurePosixPath
import re

from .launcher_signals import pending_action

MAX_FILE_BYTES = 8 * 1024 * 1024
SITE_ROOT = "/var/www/snapsmack.ca/"


def _digest(data):
    return hashlib.sha256(data).hexdigest()


@dataclass(frozen=True)
class PendingFile:
    label: str
    relative: str
    expected: str
    wanted: str

    @property
    def path(self):
        return SITE_ROOT + self.relative


def load_pending_files(root, approved_ids):
    """Load only plans explicitly pinned on the trusted launcher command line."""
    operations = {}
    folder = (Path(root) / "pending").resolve()
    for operation_id in approved_ids:
        action = pending_action(operation_id)
        plan_path = folder / f"{operation_id}.json"
        if plan_path.is_symlink():
            raise ValueError("A pending file manifest must be a regular file.")
        with plan_path.open("rb") as stream:
            raw = stream.read(4097)
        if len(raw) > 4096 or _digest(raw) != operation_id:
            raise ValueError("A pending file manifest does not match its approved hash.")
        item = json.loads(raw)
        if not isinstance(item, dict) or set(item) != {"label", "relative", "expected", "wanted"}:
            raise ValueError("Invalid pending file manifest.")
        label, relative, expected, wanted = (item[key] for key in ("label", "relative", "expected", "wanted"))
        if not all(isinstance(value, str) for value in (label, relative, expected, wanted)):
            raise ValueError("Pending file manifest fields must be strings.")
        rel = PurePosixPath(relative)
        if (not label.strip() or len(label) > 72 or not label.isprintable()
                or not relative or rel.is_absolute() or ".." in rel.parts
                or rel.as_posix() != relative or not re.fullmatch(r"[A-Za-z0-9_./-]+", relative)
                or not re.fullmatch(r"-|[0-9a-f]{64}", expected)
                or not re.fullmatch(r"[0-9a-f]{64}", wanted)):
            raise ValueError("Invalid label, path or hash in pending file manifest.")
        operations[action] = PendingFile(label, relative, expected, wanted)
    return operations


def _live_hash(reader, path):
    try:
        return _digest(reader.read_file(path, vmid=101))
    except Exception as error:
        if "No such file or directory" in str(error):
            return "-"
        raise


def run_pending_file(operation, checkout, reader, writer, client):
    """Apply a single manifest to CT101 using an existing owner session."""
    root = Path(checkout).resolve(strict=True)
    local = (root / operation.relative).resolve(strict=True)
    if not local.is_relative_to(root) or not local.is_file():
        raise RuntimeError("The pending file must be in the canonical local site checkout.")
    with local.open("rb") as stream:
        data = stream.read(MAX_FILE_BYTES + 1)
    if len(data) > MAX_FILE_BYTES or _digest(data) != operation.wanted:
        raise RuntimeError("The canonical file does not match the approved pending operation.")
    live = _live_hash(reader, operation.path)
    if live == operation.wanted:
        return False
    if live != operation.expected:
        raise RuntimeError("The pending target changed since review. Nothing was written.")
    grant = client.mint_file_grant(target="101", path=operation.path, sha256=operation.wanted)
    result = writer.put_file("101", operation.path, data, grant, operation.expected)
    if (result.get("verified") is not True or result.get("sha256_after") != operation.wanted
            or (operation.expected != "-" and not result.get("backup_path"))
            or _live_hash(reader, operation.path) != operation.wanted):
        raise RuntimeError("The pending operation did not verify.")
    return True


# ===== SNAPSMACK EOF =====
