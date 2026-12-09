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
    parser = argparse.ArgumentParser(
        description="Record an installed SNAP HQ tool in tool-builds/<slot>/installed.json."
    )
    parser.add_argument("tool", choices=sorted(hub._tool_launch_paths()))
    parser.add_argument("--version", required=True, help="Tool version, e.g. 0.1.1")
    parser.add_argument("--commit", required=True, help="Full 40-char git commit SHA")
    parser.add_argument("--sha256", default=None, help="Optional expected 64-char executable SHA-256")
    args = parser.parse_args()
    try:
        path = hub._pending_builds().record_installed(
            args.tool, args.version, args.commit, sha256=args.sha256
        )
    except (OSError, ValueError) as exc:
        parser.exit(1, f"{exc}\n")
    print(f"{args.tool} {args.version} recorded at {path}.")


if __name__ == "__main__":
    main()

# ===== SNAPSMACK EOF =====
