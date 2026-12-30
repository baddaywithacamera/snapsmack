"""Record an executable installed by an operator-run suite build as trusted.

It writes BOTH records SNAP HQ reads: the launch pin (exe-pins.json) and the
build record (tool-builds/<slot>/installed.json, plus the known-build
catalog). It refuses to run without a version and a source commit (SS-1891):
a trusted exe nobody can name is how HQ came to say "build unrecorded".

usage:
  trust-installed-exe.py <installed.exe> --version 0.7.80 --commit <40-hex>
  trust-installed-exe.py <installed.exe> --version-from-exe --commit-from-git

--version-from-exe reads the exe's own Windows FileVersion; --commit-from-git
uses HEAD of the checkout it runs in and refuses if tracked files differ from
it, because then HEAD is not what was built.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

from __future__ import annotations

import hashlib
import json
import os
import sys


def trust(path: str) -> str:
    path = os.path.abspath(path)
    if not os.path.isfile(path) or not path.lower().endswith(".exe"):
        raise ValueError("The installed executable does not exist.")
    digest = hashlib.sha256()
    with open(path, "rb") as stream:
        for chunk in iter(lambda: stream.read(1 << 20), b""):
            digest.update(chunk)
    folder = os.path.join(os.environ.get("APPDATA") or os.path.expanduser("~"),
                          "snapsmack-hub")
    os.makedirs(folder, exist_ok=True)
    ledger_path = os.path.join(folder, "exe-pins.json")
    try:
        with open(ledger_path, encoding="utf-8") as stream:
            ledger = json.load(stream)
        if not isinstance(ledger, dict):
            ledger = {}
    except Exception:
        ledger = {}
    ledger[path.lower()] = digest.hexdigest()
    temp = ledger_path + ".new"
    with open(temp, "w", encoding="utf-8") as stream:
        json.dump(ledger, stream, indent=1, sort_keys=True)
        stream.flush()
        os.fsync(stream.fileno())
    os.replace(temp, ledger_path)
    return digest.hexdigest()


def _commit_from_git() -> str:
    import subprocess
    run = lambda *args: subprocess.run(["git", *args], capture_output=True, text=True)
    head = run("rev-parse", "HEAD")
    if head.returncode != 0:
        raise ValueError("--commit-from-git: this is not a git checkout.")
    if run("diff", "--quiet", "HEAD").returncode != 0:
        raise ValueError("--commit-from-git: tracked files differ from HEAD, so HEAD is not "
                         "what was built. Commit first or pass --commit.")
    return head.stdout.strip()


def main(argv=None) -> None:
    import argparse
    parser = argparse.ArgumentParser(description="Pin and record an installed SNAP HQ tool.")
    parser.add_argument("exe")
    version = parser.add_mutually_exclusive_group(required=True)
    version.add_argument("--version")
    version.add_argument("--version-from-exe", action="store_true")
    commit = parser.add_mutually_exclusive_group(required=True)
    commit.add_argument("--commit")
    commit.add_argument("--commit-from-git", action="store_true")
    # SS-1419: SUYB's build records a build from uncommitted sources as dirty,
    # and lets a same-version or older reinstall replace the record. Both go
    # straight to PendingBuilds.record_installed(); no other build passes them.
    parser.add_argument("--dirty", action="store_true",
                        help='built from the commit PLUS uncommitted changes; the record gets "dirty": true')
    parser.add_argument("--replace-same-version", action="store_true",
                        help="let a different executable replace the record of the version already recorded")
    args = parser.parse_args(argv)

    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    import main as hub  # noqa: E402  (slot table and build-record folder)

    try:
        exe = os.path.abspath(args.exe)
        slot = hub._tool_slot(exe)
        if exe.lower() == os.path.abspath(os.path.join(hub._R, "hub", "SNAP HQ.exe")).lower():
            slot = "hub"
        if not slot:
            raise ValueError(f"{exe} is not a SNAP HQ launch path, so it cannot be recorded.")
        ver = args.version or hub._read_pe_version(exe)
        if not ver:
            raise ValueError("--version-from-exe: the exe has no Windows FileVersion. Pass --version.")
        sha = args.commit or _commit_from_git()
        digest = trust(exe)
    except (OSError, ValueError) as exc:
        parser.exit(1, f"{exc}\n")
    # The pin is written. If only the build record is then refused, say so
    # with exit 3 and still print the digest first, so a caller can tell
    # "trusted, not recorded" from "not trusted" (SS-1419). Every caller that
    # treats any non-zero exit as failure behaves exactly as before.
    try:
        from pending_builds import PendingBuilds
        targets = dict(hub._tool_launch_paths())
        targets["hub"] = os.path.join(hub._R, "hub", "SNAP HQ.exe")
        builds = PendingBuilds(hub._pending_builds().state_dir, targets)
        path = builds.record_installed(slot, ver, sha, sha256=digest, dirty=args.dirty,
                                       replace_same_version=args.replace_same_version)
    except (OSError, ValueError) as exc:
        print(digest)
        sys.stdout.flush()
        parser.exit(3, f"trusted, but the build record was not written: {exc}\n")
    print(digest)
    print(f"{slot} {ver} @ {sha[:9]} recorded at {path}.")


if __name__ == "__main__":
    main()

# ===== SNAPSMACK EOF =====
