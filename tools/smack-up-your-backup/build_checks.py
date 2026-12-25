"""Release checks build.bat runs before it builds or installs SUYB (SS-1419).

    python build_checks.py version
        Print BUILD_VERSION from _version.py. Refuse (exit 1) unless
        CHANGELOG.md already has a "## <version>" entry for it. The version is
        never changed here: the release commit sets it, this only reads it.
        dev's build.bat refused a missing entry too; this keeps that refusal.

    python build_checks.py not-older <install folder> <version>
        Compare <version> with the version.txt of the build installed in
        <install folder>. Always exits 0. When <version> is the same as or
        older than the installed one, or version.txt is unreadable, it prints
        a WARNING and the build continues (PM ruling, 2026-12-25: no new
        refusals without Sean's yes). SNAP HQ's build record refuses a second
        executable under a version it already holds, so after such a
        same-version reinstall the record step warns that it was not updated.

    python build_checks.py source-state <git root> <path> [<path> ...]
        Print "<full HEAD SHA> clean" or "<full HEAD SHA> dirty" on one line.
        "dirty" means a tracked file under the given paths has uncommitted
        changes: the build is made from the working tree, not from that
        commit. The changed files are listed on stderr as a WARNING and the
        build continues (same PM ruling). Exit 1 only if git itself fails.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

from __future__ import annotations

from pathlib import Path
from runpy import run_path
import re
import subprocess
import sys

HERE = Path(__file__).resolve().parent
_DESKTOP = run_path(str(HERE.parent / "_build" / "desktop_version.py"))


def resolve_version(tool_dir: Path = HERE) -> str:
    version = _DESKTOP["read_python_version"](tool_dir / "_version.py", "BUILD_VERSION")
    changelog = (tool_dir / "CHANGELOG.md").read_text(encoding="utf-8")
    if not re.search(r"^##\s+" + re.escape(version) + r"(?![0-9A-Za-z.])", changelog, re.M):
        raise ValueError(
            f'BUILD_VERSION {version} has no matching "## {version}" entry in CHANGELOG.md.'
        )
    return version


def compare_installed(install_dir: Path, version: str) -> tuple[str, str]:
    """Return ("ok" | "warn", message). Never refuses."""
    sidecar = Path(install_dir) / "version.txt"
    if not sidecar.is_file():
        return "ok", f"No installed version.txt in {install_dir}; nothing to compare."
    installed = sidecar.read_text(encoding="utf-8").strip()
    new_parts = _DESKTOP["version_parts"](version)
    try:
        old_parts = _DESKTOP["version_parts"](installed)
    except ValueError:
        return "warn", (
            f"WARNING: the installed version.txt is unreadable ({installed!r}). "
            f"Installing {version} anyway."
        )
    if new_parts == old_parts:
        return "warn", (
            f"WARNING: installed SUYB is already {installed}. Reinstalling the same version. "
            "If SNAP HQ's build record already holds this version, it refuses a second "
            "executable under it, and the record will still describe the previous build."
        )
    if new_parts < old_parts:
        return "warn", (
            f"WARNING: installed SUYB is {installed}, which is newer than {version}. "
            f"Installing the older version {version} anyway."
        )
    return "ok", f"Installed SUYB is {installed}; {version} is newer."


def source_state(git_root: Path, paths: list[str]) -> tuple[str, str]:
    """Return (HEAD SHA, uncommitted changes as `git status --porcelain` text, "" if none)."""
    def git(*args: str) -> str:
        return subprocess.run(
            ["git", "-C", str(git_root), *args],
            check=True, capture_output=True, text=True,
        ).stdout.strip()

    dirty = git("status", "--porcelain", "--untracked-files=no", "--", *paths)
    commit = git("rev-parse", "HEAD")
    if not re.fullmatch(r"[0-9a-f]{40}", commit):
        raise ValueError(f"git rev-parse HEAD returned {commit!r}.")
    return commit, dirty


def main(argv: list[str]) -> int:
    try:
        if argv[:1] == ["version"] and len(argv) == 1:
            print(resolve_version())
        elif argv[:1] == ["not-older"] and len(argv) == 3:
            print(compare_installed(Path(argv[1]), argv[2])[1])
        elif argv[:1] == ["source-state"] and len(argv) >= 3:
            commit, dirty = source_state(Path(argv[1]), argv[2:])
            if dirty:
                print(
                    "WARNING: the SUYB build sources have uncommitted changes. The build is "
                    f"made from the working tree, not from commit {commit}:\n{dirty}",
                    file=sys.stderr,
                )
            print(f"{commit} {'dirty' if dirty else 'clean'}")
        else:
            print(__doc__, file=sys.stderr)
            return 2
    except (OSError, ValueError, subprocess.CalledProcessError) as exc:
        print(f"SUYB build check failed: {exc}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))

# ===== SNAPSMACK EOF =====
