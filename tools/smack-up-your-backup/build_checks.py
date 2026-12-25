"""Release checks build.bat runs before it builds or installs SUYB (SS-1419).

    python build_checks.py version
        Print BUILD_VERSION from _version.py. Refuse (exit 1) unless
        CHANGELOG.md already has a "## <version>" entry for it. The version is
        never changed here: the release commit sets it, this only reads it.

    python build_checks.py not-older <install folder> <version>
        Refuse (exit 1) unless <version> is newer than the version.txt of the
        build installed in <install folder>. A desktop update never reverts or
        repeats a version; SNAP HQ's build record refuses the same version with
        a different executable, and that refusal would come after the install.

    python build_checks.py source-clean <git root> <path> [<path> ...]
        Refuse (exit 1) if any tracked file under the given paths has
        uncommitted changes, so the commit recorded for the install is the
        source that was built. Prints the full commit SHA when clean.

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


def require_newer(install_dir: Path, version: str) -> str:
    sidecar = Path(install_dir) / "version.txt"
    if not sidecar.is_file():
        return f"No installed version.txt in {install_dir}; nothing to compare."
    installed = sidecar.read_text(encoding="utf-8").strip()
    new_parts = _DESKTOP["version_parts"](version)
    try:
        old_parts = _DESKTOP["version_parts"](installed)
    except ValueError as exc:
        raise ValueError(f"The installed version.txt is unreadable ({installed!r}).") from exc
    if new_parts <= old_parts:
        raise ValueError(
            f"Installed SUYB is {installed}; refusing to install {version}. "
            "A desktop update must move the version forward."
        )
    return f"Installed SUYB is {installed}; {version} is newer."


def clean_commit(git_root: Path, paths: list[str]) -> str:
    def git(*args: str) -> str:
        return subprocess.run(
            ["git", "-C", str(git_root), *args],
            check=True, capture_output=True, text=True,
        ).stdout.strip()

    dirty = git("status", "--porcelain", "--untracked-files=no", "--", *paths)
    if dirty:
        raise ValueError("Uncommitted changes in the SUYB build sources:\n" + dirty)
    commit = git("rev-parse", "HEAD")
    if not re.fullmatch(r"[0-9a-f]{40}", commit):
        raise ValueError(f"git rev-parse HEAD returned {commit!r}.")
    return commit


def main(argv: list[str]) -> int:
    try:
        if argv[:1] == ["version"] and len(argv) == 1:
            print(resolve_version())
        elif argv[:1] == ["not-older"] and len(argv) == 3:
            print(require_newer(Path(argv[1]), argv[2]))
        elif argv[:1] == ["source-clean"] and len(argv) >= 3:
            print(clean_commit(Path(argv[1]), argv[2:]))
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
