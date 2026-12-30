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
        refusals without Sean's yes).
        When version.txt is missing or unreadable, the version in SNAP HQ's
        existing build record for SUYB is used instead (PM ruling,
        2026-12-25): %APPDATA%\\snapsmack-hub\\tool-builds\\suyb\\installed.json,
        the file record-installed-build.py writes, read with pending_builds'
        own reader. No readable record either: nothing to compare.

    python build_checks.py replace-flag <install folder> <version>
        Print "--replace-same-version" when <version> is the same as or older
        than the installed version (the two cases not-older has just warned
        about), otherwise print nothing. The installed version is the one
        not-older used: version.txt, or SNAP HQ's build record when
        version.txt cannot be read. build.bat passes the flag to
        record-installed-build.py so SNAP HQ's build record describes the
        executable actually installed (PM ruling, 2026-12-25). No readable
        version from either: no flag. Every other recorder caller is
        unchanged and keeps the refusal.

    python build_checks.py source-state <git root> <path> [<path> ...]
        Print "<full HEAD SHA> clean" or "<full HEAD SHA> dirty" on one line.
        "dirty" means a tracked file under the given paths has uncommitted
        changes: the build is made from the working tree, not from that
        commit. The changed files are listed on stderr as a WARNING and the
        build continues (same PM ruling). Exit 1 only if git itself fails.
        Run before the build; bundled-state below adds the untracked files.

    python build_checks.py bundled-state <git root> <Analysis-00.toc>
        Run after PyInstaller. Print "clean" or "dirty". The file set is every
        existing file inside <git root> that PyInstaller's own Analysis TOC
        names: entry scripts, pure modules, data files and binaries. "dirty"
        means one of them is untracked, IGNORED by git, or differs from HEAD
        (staged or not), so a build that bundled an uncommitted file is never
        recorded as a clean commit. The files are listed on stderr as a
        WARNING. Exit 1 if the TOC is missing or unreadable, names no file
        inside <git root>, or git fails.
        The only files not counted are under DEPENDENCY_ROOTS below, the
        build environment, named one by one (PM ruling, 2026-12-25). They are
        printed on stderr every time any bundled file is under one.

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

# The build environment: the only bundled files inside the repo that are not
# counted by bundled-state. Named one by one, never a pattern over source
# folders (PM ruling, 2026-12-25). Repo-relative, lower case, trailing slash.
DEPENDENCY_ROOTS = (
    # The build Python. build.bat's default BUILD_PYTHON is <repo>\.python-build,
    # so in the main checkout PyInstaller collects its stdlib, DLLs and
    # site-packages (PySide6 and the rest) from inside the repo: 3,505 such
    # paths in the 2026-12-25 scratch build's Analysis-00.toc. Ignored by
    # .gitignore; installed by pip, not written by us.
    ".python-build/",
    # PyInstaller's own work folder for this spec. It writes base_library.zip
    # (the build Python's stdlib, compiled) here and names it in the TOC.
    # build.bat deletes build\ before every build, so nothing here is source.
    "tools/smack-up-your-backup/build/smackupyourbackup/",
)


def resolve_version(tool_dir: Path = HERE) -> str:
    version = _DESKTOP["read_python_version"](tool_dir / "_version.py", "BUILD_VERSION")
    changelog = (tool_dir / "CHANGELOG.md").read_text(encoding="utf-8")
    if not re.search(r"^##\s+" + re.escape(version) + r"(?![0-9A-Za-z.])", changelog, re.M):
        raise ValueError(
            f'BUILD_VERSION {version} has no matching "## {version}" entry in CHANGELOG.md.'
        )
    return version


def hq_receipt_version(install_dir: Path) -> str | None:
    """The version in SNAP HQ's existing SUYB build record, or None if there is none.

    Same folder SNAP HQ and record-installed-build.py use
    (tools/hub/main.py _exe_ledger_path + _pending_builds), read with
    pending_builds' own reader, so a record the recorder would refuse to read
    is not used here either. Only build.bat's warning and opt-in read it.
    """
    import os

    state = Path(os.environ.get("APPDATA") or os.path.expanduser("~")) / "snapsmack-hub" / "tool-builds"
    pending = run_path(str(HERE.parent / "hub" / "pending_builds.py"))
    builds = pending["PendingBuilds"](state, {"suyb": Path(install_dir) / "suyb.exe"})
    try:
        receipt = builds._receipt("suyb", "installed")
    except (OSError, ValueError):
        return None
    return receipt["version"] if receipt else None


def _installed_relation(install_dir: Path, version: str) -> tuple[str, str, str]:
    """Return (relation, installed text, where it came from).

    relation is "none", "unreadable", "same", "older" or "newer". When
    version.txt is missing or unreadable, SNAP HQ's build record decides
    instead (PM ruling, 2026-12-25); "none"/"unreadable" only when that is
    missing or unreadable too.
    """
    def parts(text: str):
        try:
            return _DESKTOP["version_parts"](text)
        except ValueError:
            return None

    sidecar = Path(install_dir) / "version.txt"
    relation, installed = "none", ""
    if sidecar.is_file():
        relation = "unreadable"
        try:
            installed = sidecar.read_text(encoding="utf-8").strip()
        except (OSError, UnicodeDecodeError):
            # SS-1419 (Codex 20947, PM 20948): a version.txt that cannot be
            # read or decoded is unreadable, the same as malformed text, so
            # SNAP HQ's build record decides below.
            installed = ""
    found, source = installed, "version.txt"
    if parts(found) is None:
        found, source = hq_receipt_version(install_dir) or "", "SNAP HQ's build record"
    old_parts = parts(found)
    if old_parts is None:
        return relation, installed, "version.txt"
    new_parts = _DESKTOP["version_parts"](version)
    if new_parts == old_parts:
        return "same", found, source
    return ("older" if new_parts < old_parts else "newer"), found, source


def compare_installed(install_dir: Path, version: str) -> tuple[str, str]:
    """Return ("ok" | "warn", message). Never refuses."""
    relation, installed, source = _installed_relation(install_dir, version)
    if relation == "none":
        return "ok", (
            f"No installed version.txt in {install_dir} and no SNAP HQ build record for SUYB; "
            "nothing to compare."
        )
    if relation == "unreadable":
        return "warn", (
            f"WARNING: the installed version.txt is unreadable ({installed!r}) and SNAP HQ has no "
            f"readable build record for SUYB. Installing {version} anyway."
        )
    via = "" if source == "version.txt" else (
        f" (from {source}: version.txt in {install_dir} is missing or unreadable)")
    if relation == "same":
        return "warn", (
            f"WARNING: installed SUYB is already {installed}{via}. Reinstalling the same version. "
            "SNAP HQ's build record for this version is replaced with the new executable."
        )
    if relation == "older":
        return "warn", (
            f"WARNING: installed SUYB is {installed}{via}, which is newer than {version}. "
            f"Installing the older version {version} anyway."
        )
    return "ok", f"Installed SUYB is {installed}{via}; {version} is newer."


def replace_flag(install_dir: Path, version: str) -> str:
    """The record opt-in for exactly the same-version and older-version reinstalls."""
    relation, _installed, _source = _installed_relation(install_dir, version)
    return "--replace-same-version" if relation in ("same", "older") else ""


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


def bundled_files(git_root: Path, toc: Path) -> list[str]:
    """Repo-relative paths of every existing file inside git_root the Analysis TOC names.

    The TOC is PyInstaller's record of what this build collected (it is a
    Python literal; ast.literal_eval reads it without running anything). Every
    string in it that is an absolute path to a file inside git_root counts, so
    no list of the spec's globs is kept here.
    """
    from ast import literal_eval
    import os

    root = os.path.normcase(os.path.realpath(git_root))
    found: dict[str, str] = {}

    def walk(node: object) -> None:
        if isinstance(node, (list, tuple)):
            for item in node:
                walk(item)
        elif isinstance(node, dict):
            for item in node.values():
                walk(item)
        elif isinstance(node, str) and os.path.isabs(node) and os.path.isfile(node):
            real = os.path.realpath(node)
            key = os.path.normcase(real)
            if os.path.commonpath([root, key]) == root and key != root:
                found[key] = Path(os.path.relpath(real, os.path.realpath(git_root))).as_posix()

    walk(literal_eval(Path(toc).read_text(encoding="utf-8")))
    if not found:
        raise ValueError(f"{toc} names no file inside {git_root}.")
    return sorted(found.values())


def split_exempt(files: list[str]) -> tuple[list[str], list[str]]:
    """(counted, exempt): exempt files are under one of DEPENDENCY_ROOTS."""
    counted, exempt = [], []
    for f in files:
        (exempt if f.casefold().startswith(DEPENDENCY_ROOTS) else counted).append(f)
    return counted, exempt


def bundled_state(git_root: Path, toc: Path) -> str:
    """Porcelain-style lines for counted bundled files that are untracked, ignored or differ from HEAD.

    Ignored files are reported as "!! <path>", like `git status --ignored`.
    """
    files, _exempt = split_exempt(bundled_files(git_root, toc))
    if not files:
        return ""
    wanted = {f.casefold(): f for f in files}
    folders = sorted({str(Path(f).parent.as_posix()) for f in files})

    def git(*args: str) -> str:
        return subprocess.run(
            ["git", "-C", str(git_root), "-c", "core.quotepath=off", *args, "--", *folders],
            check=True, capture_output=True, text=True, encoding="utf-8",
        ).stdout

    out = git("status", "--porcelain=v1", "-z", "--untracked-files=all")
    # Every ignored, untracked file under those folders, one by one (status
    # would collapse an ignored folder into one entry).
    ignored = git("ls-files", "-z", "--others", "--ignored", "--exclude-standard")
    lines = [f"!! {path}" for path in ignored.split("\0") if path.casefold() in wanted]
    records = out.split("\0")
    i = 0
    while i < len(records):
        record = records[i]
        i += 1
        if len(record) < 4:
            continue
        code, path = record[:2], record[3:]
        if code[0] in "RC":
            i += 1  # -z puts the rename source in the next field
        if path.casefold() in wanted:
            lines.append(f"{code} {path}")
    return "\n".join(lines)


def main(argv: list[str]) -> int:
    try:
        if argv[:1] == ["version"] and len(argv) == 1:
            print(resolve_version())
        elif argv[:1] == ["not-older"] and len(argv) == 3:
            print(compare_installed(Path(argv[1]), argv[2])[1])
        elif argv[:1] == ["replace-flag"] and len(argv) == 3:
            print(replace_flag(Path(argv[1]), argv[2]))
        elif argv[:1] == ["bundled-state"] and len(argv) == 3:
            dirty = bundled_state(Path(argv[1]), Path(argv[2]))
            _counted, exempt = split_exempt(bundled_files(Path(argv[1]), Path(argv[2])))
            if dirty:
                print(
                    "WARNING: the SUYB build bundled files that are not committed (untracked, "
                    f"ignored by git, or changed). The build record will be marked dirty:\n{dirty}",
                    file=sys.stderr,
                )
            if dirty or exempt:
                print(
                    f"Not counted: {len(exempt)} bundled file(s) under the build environment "
                    f"roots {', '.join(DEPENDENCY_ROOTS)} (build_checks.py DEPENDENCY_ROOTS).",
                    file=sys.stderr,
                )
            print("dirty" if dirty else "clean")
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
