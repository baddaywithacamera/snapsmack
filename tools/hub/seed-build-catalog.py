"""Add known past builds to SNAP HQ's build catalog (SS-1891).

HQ seeds the catalog itself from the build records already on disk. This adds
what those records no longer hold: the COLD SNAP review records in
tools/coldsnap/_review/*/installed-build.json, and any build given on the
command line with --tool/--version/--commit/--sha256 (from a room post or a
review record). It never invents a build: every entry needs all four values.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

from __future__ import annotations

import argparse
import glob
import json
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)


def _full_commit(root: str, commit: str) -> str:
    """Expand a short commit only when git can resolve it exactly; else leave it (refused later)."""
    if len(commit) == 40 or not commit:
        return commit
    import subprocess
    out = subprocess.run(["git", "-C", root, "rev-parse", "--verify", "--quiet", commit + "^{commit}"],
                         capture_output=True, text=True)
    return out.stdout.strip() if out.returncode == 0 else commit


def coldsnap_review_records(root: str) -> list[dict]:
    found = []
    for path in sorted(glob.glob(os.path.join(root, "tools", "coldsnap", "_review", "*", "installed-build.json"))):
        try:
            data = json.load(open(path, encoding="utf-8"))
        except (OSError, ValueError):
            continue
        sha = data.get("binary_sha256") or data.get("installed_executable_sha256") or data.get("sha256")
        found.append({"tool": "coldsnap", "version": data.get("version"),
                      "commit": _full_commit(root, str(data.get("source_commit") or "")), "sha256": sha})
    return found


def main(argv=None) -> None:
    parser = argparse.ArgumentParser(description="Add known past builds to SNAP HQ's build catalog.")
    parser.add_argument("--tool")
    parser.add_argument("--version")
    parser.add_argument("--commit")
    parser.add_argument("--sha256")
    parser.add_argument("--no-coldsnap-reviews", action="store_true")
    args = parser.parse_args(argv)
    manual = [args.tool, args.version, args.commit, args.sha256]
    if any(manual) and not all(manual):
        parser.exit(1, "--tool, --version, --commit and --sha256 go together.\n")

    import main as hub  # noqa: E402
    from pending_builds import PendingBuilds  # noqa: E402
    targets = dict(hub._tool_launch_paths())
    targets["hub"] = os.path.join(hub._R, "hub", "SNAP HQ.exe")
    builds = PendingBuilds(hub._pending_builds().state_dir, targets)

    entries = [] if args.no_coldsnap_reviews else coldsnap_review_records(os.path.dirname(os.path.dirname(HERE)))
    if all(manual):
        entries.append({"tool": args.tool, "version": args.version, "commit": args.commit, "sha256": args.sha256})
    before = len(builds.catalog())
    after = len(builds.add_to_catalog(*entries))
    print(f"catalog: {before} -> {after} known builds")


if __name__ == "__main__":
    main()

# ===== SNAPSMACK EOF =====
