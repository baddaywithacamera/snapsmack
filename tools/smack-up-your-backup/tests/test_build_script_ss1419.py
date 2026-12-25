"""SS-1419: the SUYB release script builds, verifies, installs and records the onedir build.

build_checks.py is executed for real. build.bat itself is checked at SOURCE LEVEL
only: running it builds and installs into the folder SNAP HQ launches, which a
test must never do. The source checks pin the order of the install steps and
the things the owner ruled out (a version bump, a previous-executable copy).

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

from pathlib import Path
import re
import subprocess
import sys

import pytest

TOOL = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(TOOL))
import build_checks  # noqa: E402

BAT = (TOOL / "build.bat").read_text(encoding="utf-8")
SH = (TOOL / "build.sh").read_text(encoding="utf-8")
COMMANDS = [line.strip() for line in BAT.splitlines()
            if line.strip() and not line.strip().upper().startswith("REM")]


def _tool_copy(tmp_path, version, headings):
    (tmp_path / "_version.py").write_text(f'BUILD_VERSION = "{version}"\n', encoding="utf-8")
    body = "".join(f"## {h} - 2026-12-25\n\n- entry\n\n" for h in headings)
    (tmp_path / "CHANGELOG.md").write_text("# Changelog\n\n" + body, encoding="utf-8")
    return tmp_path


def test_version_requires_a_matching_changelog_entry(tmp_path):
    assert build_checks.resolve_version(_tool_copy(tmp_path, "0.7.62", ["0.7.62", "0.7.61"])) == "0.7.62"


@pytest.mark.parametrize("headings", [["0.7.61"], ["0.7.620"], ["0.7.6"], []])
def test_version_without_its_own_entry_is_refused(tmp_path, headings):
    with pytest.raises(ValueError, match="no matching"):
        build_checks.resolve_version(_tool_copy(tmp_path, "0.7.62", headings))


def test_version_check_never_writes_the_version(tmp_path):
    tool = _tool_copy(tmp_path, "0.7.62", ["0.7.62"])
    before = (tool / "_version.py").read_bytes()
    build_checks.resolve_version(tool)
    assert (tool / "_version.py").read_bytes() == before


@pytest.mark.parametrize("installed,ok", [
    ("0.7.61", True), ("0.7.9", True), ("0.7.62", False), ("0.7.63", False), ("0.8.1", False),
])
def test_install_never_reverts_or_repeats_a_version(tmp_path, installed, ok):
    (tmp_path / "version.txt").write_text(installed + "\n", encoding="utf-8")
    if ok:
        assert "newer" in build_checks.require_newer(tmp_path, "0.7.62")
    else:
        with pytest.raises(ValueError, match="move the version forward"):
            build_checks.require_newer(tmp_path, "0.7.62")


def test_first_install_has_nothing_to_compare(tmp_path):
    assert "nothing to compare" in build_checks.require_newer(tmp_path / "suyb", "0.7.62")


def test_source_clean_refuses_uncommitted_sources_and_returns_the_commit(tmp_path):
    def git(*args):
        return subprocess.run(["git", "-C", str(tmp_path), *args], check=True,
                              capture_output=True, text=True).stdout.strip()
    git("init", "-q")
    git("config", "user.email", "test@example.invalid")
    git("config", "user.name", "test")
    (tmp_path / "src").mkdir()
    (tmp_path / "src" / "a.py").write_text("x = 1\n", encoding="utf-8")
    git("add", "-A")
    git("commit", "-q", "-m", "one")
    assert build_checks.clean_commit(tmp_path, ["src"]) == git("rev-parse", "HEAD")
    (tmp_path / "src" / "untracked.txt").write_text("build output\n", encoding="utf-8")
    assert build_checks.clean_commit(tmp_path, ["src"]) == git("rev-parse", "HEAD")
    (tmp_path / "src" / "a.py").write_text("x = 2\n", encoding="utf-8")
    with pytest.raises(ValueError, match="Uncommitted"):
        build_checks.clean_commit(tmp_path, ["src"])


# ── build.bat: source level only (see module docstring) ──────────────────────

def _index(pattern):
    hits = [i for i, line in enumerate(COMMANDS) if re.search(pattern, line, re.I)]
    assert hits, f"build.bat has no command matching {pattern!r}"
    return hits[0]


def test_script_reads_the_version_and_never_bumps_it():
    assert not re.search(r"bump_version", "\n".join(COMMANDS), re.I)
    assert not re.search(r"bump_version", SH, re.I)
    _index(r"build_checks\.py version'")


def test_script_builds_the_onedir_spec_and_verifies_the_stage():
    assert not re.search(r"--onefile|smackupyourbackup-%", "\n".join(COMMANDS), re.I)
    _index(r'set "STAGE_DIR=dist\\suyb"')
    _index(r'set "COLLECT_TOC=build\\smackupyourbackup\\COLLECT-00\.toc"')
    _index(r"-m PyInstaller --noconfirm --clean smackupyourbackup\.spec")


def test_install_happens_only_after_every_check_and_in_order():
    order = [
        _index(r"build_checks\.py version'"),
        _index(r"build_checks\.py not-older"),
        _index(r"build_checks\.py source-clean"),
        _index(r"-m PyInstaller"),
        _index(r'verify_staged_build\.py "%STAGE_DIR%"'),
        _index(r'copy /b /y "%STAGE_DIR%\\suyb\.exe" "%INSTALL_DIR%\\suyb\.exe\.new"'),
        _index(r'robocopy "%STAGE_DIR%\\_internal" "%INSTALL_DIR%\\_internal" /MIR'),
        _index(r'move /y "%INSTALL_DIR%\\suyb\.exe\.new" "%INSTALL_DIR%\\suyb\.exe"'),
        _index(r'verify_staged_build\.py "%INSTALL_DIR%"'),
        _index(r'trust-installed-exe\.py "%INSTALL_DIR%\\suyb\.exe"'),
        _index(r"record-installed-build\.py suyb --version \"%BUILD_VER%\" --commit \"%BUILD_COMMIT%\" --sha256 \"%EXE_SHA%\""),
    ]
    assert order == sorted(order)
    assert order[-1] < _index(r"Build and install complete")


def test_installs_where_snap_hq_launches():
    _index(r'set "SUYB_ROOT=C:\\snapsmack"')
    _index(r'if defined SNAPSMACK_HOME set "SUYB_ROOT=%SNAPSMACK_HOME%"')
    _index(r'set "INSTALL_DIR=%SUYB_ROOT%\\suyb"')


def test_no_previous_executable_is_kept():
    text = "\n".join(COMMANDS)
    assert not re.search(r"\.(bak|old|prev)\b|previous-exe|rollback|backup copy", text, re.I)
    # The only copy into the install folder is the staged exe that is then moved over the old one.
    copies = [c for c in COMMANDS if re.match(r"(copy|xcopy|move|ren|rename)\b", c, re.I)]
    assert len(copies) == 2


def test_every_failure_exits_nonzero():
    assert "exit /b 0" in COMMANDS
    tail = COMMANDS[COMMANDS.index(":fail"):]
    assert tail[-1] == "exit /b 1"


def test_build_sh_has_no_separate_build_path():
    assert "--onefile" not in SH and "pyinstaller" not in SH.lower()
    assert "build.bat" in SH

# ===== SNAPSMACK EOF =====
