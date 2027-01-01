"""INSTANT REPLAY: real restores onto a throwaway test blog on this computer.

Runs replay_core/local_test_blog.php, which backs up and restores through the
CMS's own Backup & Recovery code (SnapSmackExport / SnapSmackRecovery) on a
private local MariaDB, and reports every count before and after. Nothing on the
internet is touched and no site credentials are used. See that file's header.
"""

from __future__ import annotations

import json
import os
import shutil
import subprocess
import tempfile
from pathlib import Path

DRIVER = Path(__file__).resolve().with_name("local_test_blog.php")


def snapsmack_root() -> Path:
    """The SnapSmack source this tool sits in (tools/instantreplay/replay_core -> root)."""
    return Path(__file__).resolve().parents[3]


def _php() -> str:
    found = os.environ.get("INSTANTREPLAY_PHP") or shutil.which("php")
    if not found:
        raise RuntimeError("PHP was not found. Set INSTANTREPLAY_PHP to php.exe.")
    return found


def run(mode: str, kit: str | None = None, photos: str | None = None,
        root: Path | None = None, timeout: int = 900) -> dict:
    """Run one real restore. mode is 'selftest' or 'kit'. Returns the driver's JSON report."""
    if not os.environ.get("SNAPSMACK_MARIADB_BIN"):
        raise RuntimeError("Set SNAPSMACK_MARIADB_BIN to a MariaDB bin folder for the test blog.")
    with tempfile.TemporaryDirectory(prefix="instantreplay-report-") as tmp:
        out = Path(tmp) / "report.json"
        cmd = [_php(), str(DRIVER), f"--root={root or snapsmack_root()}", f"--mode={mode}", f"--out={out}"]
        if kit:
            cmd.append(f"--kit={kit}")
        if photos:
            cmd.append(f"--photos={photos}")
        proc = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
        if not out.is_file():
            raise RuntimeError("The test blog did not report: " + (proc.stderr or proc.stdout)[-600:])
        return json.loads(out.read_text(encoding="utf-8"))


def summary_lines(report: dict) -> list[str]:
    """Plain lines for a person: verdict, then every check that failed, then the notes."""
    checks = report.get("checks") or []
    lines = [f"{report.get('verdict', 'FAIL')}: {sum(c['passed'] for c in checks)} of {len(checks)} checks passed"
             + (" (REAL restore on a throwaway test blog on this computer)")]
    if report.get("error"):
        lines.append("ERROR: " + str(report["error"]))
    for c in checks:
        if not c["passed"]:
            lines.append(f"FAIL  {c['name']}: expected {c['expected']}, found {c['actual']}")
    lines.extend("NOT CHECKED  " + n for n in report.get("not_checked") or [])
    lines.extend("NOTE  " + n for n in report.get("notes") or [])
    if report.get("scope"):
        lines.append("WHAT THIS PROVES  " + str(report["scope"]))
    return lines


# ===== SNAPSMACK EOF =====
