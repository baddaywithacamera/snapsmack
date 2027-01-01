"""Append-only local JSONL action log for KEYS PLEASE (never logs secrets)."""

import json
import os
from datetime import datetime, timezone
from typing import Optional


def default_log_path() -> str:
    base = os.environ.get("LOCALAPPDATA") or os.path.expanduser("~")
    return os.path.join(base, "SnapSmack", "keysplease-actions.jsonl")


LIVE_MARKER = "site_api_audit_begins"


def mark_live_audit(log_path: Optional[str] = None) -> None:
    """Preserve legacy rows and mark where attempts against real sites start."""
    path = log_path or default_log_path()
    os.makedirs(os.path.dirname(os.path.abspath(path)), exist_ok=True)
    with open(path, "a+", encoding="utf-8") as fh:
        fh.seek(0)
        last_line = ""
        for line in fh:
            last_line = line
            try:
                parsed = json.loads(line)
            except ValueError:
                continue
            if isinstance(parsed, dict) and parsed.get("action") == LIVE_MARKER:
                return
        if last_line and not last_line.endswith("\n"):
            fh.write("\n")
        record = {
            "ts": datetime.now(timezone.utc).isoformat(),
            "action": LIVE_MARKER,
            "message": "Earlier entries came from an offline fixture; their actions were not confirmed by a site.",
        }
        fh.write(json.dumps(record) + "\n")


def append_action_record(
    *,
    action: str,
    site_url: str,
    key_id: int,
    key_type: str,
    key_prefix: str,
    outcome: str,
    log_path: Optional[str] = None,
) -> str:
    path = log_path or default_log_path()
    entry = {
        "ts": datetime.now(timezone.utc).isoformat(),
        "action": str(action),
        "site_url": str(site_url),
        "key_id": int(key_id),
        "key_type": str(key_type),
        "key_prefix": str(key_prefix),
        "outcome": str(outcome),
        "source": "site_api",
    }
    with open(path, "a", encoding="utf-8") as fh:
        fh.write(json.dumps(entry) + "\n")
    return path


# ===== SNAPSMACK EOF =====
