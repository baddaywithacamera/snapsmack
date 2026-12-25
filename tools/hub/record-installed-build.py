"""Record an agent-installed desktop tool's version, commit, and SHA in installed.json.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

from __future__ import annotations

import argparse
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import main as hub  # noqa: E402


def main() -> None:
    targets = dict(hub._tool_launch_paths())
    targets["hub"] = os.path.join(hub._R, "hub", "SNAP HQ.exe")
    parser = argparse.ArgumentParser(
        description="Record an installed SNAP HQ tool in tool-builds/<slot>/installed.json."
    )
    parser.add_argument("tool", choices=sorted(targets))
    parser.add_argument("--version", required=True, help="Tool version, e.g. 0.1.1")
    parser.add_argument("--commit", required=True, help="Full 40-char git commit SHA")
    parser.add_argument("--sha256", default=None, help="Optional expected 64-char executable SHA-256")
    parser.add_argument(
        "--dirty", action="store_true",
        help='Built from --commit PLUS uncommitted changes; the record gets "dirty": true',
    )
    parser.add_argument(
        "--replace-same-version", action="store_true",
        help="Let a different executable replace the record of the version already recorded. "
             "Only for a reinstall of the same or an older version the caller has already warned about.",
    )
    args = parser.parse_args()
    try:
        from pending_builds import PendingBuilds
        builds = PendingBuilds(hub._pending_builds().state_dir, targets)
        path = builds.record_installed(
            args.tool, args.version, args.commit, sha256=args.sha256, dirty=args.dirty,
            replace_same_version=args.replace_same_version,
        )
    except (OSError, ValueError) as exc:
        parser.exit(1, f"{exc}\n")
    dirty = ", built with uncommitted changes (recorded as dirty)," if args.dirty else ""
    print(f"{args.tool} {args.version}{dirty} recorded at {path}.")


if __name__ == "__main__":
    main()

# ===== SNAPSMACK EOF =====
