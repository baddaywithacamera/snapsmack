"""SS-1419: the SUYB release script builds, verifies, installs and records the onedir build.

build_checks.py is executed for real. build.bat itself is checked at SOURCE LEVEL
only: running it builds and installs into the folder SNAP HQ launches, which a
test must never do. The source checks pin the order of the install steps and
the things the owner ruled out (a version bump, a previous-executable copy).

PM ruling, 2026-12-25: no new refusals without Sean's yes. A same-version or
older reinstall and uncommitted build sources WARN and continue; only the
refusals dev already had, and the ones where continuing would damage the
install, stop the script. SNAP HQ's build record accepts only a clean 40-char
commit, so a "-dirty" marker inside the commit is refused (executed below).
PM ruling, room 20908: the record must not claim something untrue, so with
uncommitted sources build.bat passes record-installed-build.py --dirty and the
receipt carries "dirty": true next to the last commit (also executed below).

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

from pathlib import Path
import json
import os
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


@pytest.mark.parametrize("installed,state,words", [
    ("0.7.61", "ok", "is newer"),
    ("0.7.9", "ok", "is newer"),
    ("0.7.62", "warn", "same version"),
    ("0.7.63", "warn", "older version"),
    ("0.8.1", "warn", "older version"),
    ("not a version", "warn", "unreadable"),
])
def test_same_or_older_version_warns_and_never_refuses(tmp_path, installed, state, words):
    (tmp_path / "version.txt").write_text(installed + "\n", encoding="utf-8")
    got_state, message = build_checks.compare_installed(tmp_path, "0.7.62")
    assert (got_state, words in message) == (state, True)
    assert message.startswith("WARNING:") == (state == "warn")


def test_first_install_has_nothing_to_compare(tmp_path):
    assert build_checks.compare_installed(tmp_path / "suyb", "0.7.62") == (
        "ok", f"No installed version.txt in {tmp_path / 'suyb'}; nothing to compare.")


def _run_checks(*args):
    return subprocess.run([sys.executable, str(TOOL / "build_checks.py"), *args],
                          capture_output=True, text=True)


def test_same_version_command_exits_zero_with_a_warning(tmp_path):
    (tmp_path / "version.txt").write_text("0.7.62\n", encoding="utf-8")
    done = _run_checks("not-older", str(tmp_path), "0.7.62")
    assert done.returncode == 0
    assert done.stdout.startswith("WARNING: installed SUYB is already 0.7.62")


def _git_repo(tmp_path):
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
    return git


def test_source_state_reports_uncommitted_sources_and_still_returns_the_commit(tmp_path):
    git = _git_repo(tmp_path)
    head = git("rev-parse", "HEAD")
    assert build_checks.source_state(tmp_path, ["src"]) == (head, "")
    (tmp_path / "src" / "untracked.txt").write_text("build output\n", encoding="utf-8")
    assert build_checks.source_state(tmp_path, ["src"]) == (head, "")
    (tmp_path / "src" / "a.py").write_text("x = 2\n", encoding="utf-8")
    commit, dirty = build_checks.source_state(tmp_path, ["src"])
    assert commit == head and "src/a.py" in dirty


def test_source_state_command_warns_and_exits_zero_when_dirty(tmp_path):
    git = _git_repo(tmp_path)
    head = git("rev-parse", "HEAD")
    done = _run_checks("source-state", str(tmp_path), "src")
    assert (done.returncode, done.stdout.strip(), done.stderr) == (0, f"{head} clean", "")
    (tmp_path / "src" / "a.py").write_text("x = 2\n", encoding="utf-8")
    done = _run_checks("source-state", str(tmp_path), "src")
    assert (done.returncode, done.stdout.strip()) == (0, f"{head} dirty")
    assert "WARNING: the SUYB build sources have uncommitted changes" in done.stderr
    assert "src/a.py" in done.stderr


def test_snap_hq_record_refuses_a_dirty_marker_and_a_second_exe_per_version(tmp_path):
    """Why build.bat records the plain commit and prints the caveat instead."""
    pytest.importorskip("PIL")
    pytest.importorskip("tkinter")
    home, appdata = tmp_path / "home", tmp_path / "appdata"
    (home / "suyb").mkdir(parents=True)
    appdata.mkdir()
    exe = home / "suyb" / "suyb.exe"
    exe.write_bytes(b"first build\n")
    env = {**os.environ, "SNAPSMACK_HOME": str(home), "APPDATA": str(appdata),
           "LOCALAPPDATA": str(tmp_path / "local")}
    commit = "0123456789abcdef0123456789abcdef01234567"

    def record(value):
        return subprocess.run(
            [sys.executable, str(TOOL.parent / "hub" / "record-installed-build.py"), "suyb",
             "--version", "0.7.62", "--commit", value],
            capture_output=True, text=True, env=env)

    for marker in (commit + "-dirty", "dirty-" + commit):
        refused = record(marker)
        assert refused.returncode == 1 and "full 40-char git commit SHA" in refused.stderr
    receipt = appdata / "snapsmack-hub" / "tool-builds" / "suyb" / "installed.json"
    assert not receipt.exists()
    assert record(commit).returncode == 0
    assert json.loads(receipt.read_text(encoding="utf-8"))["commit"] == commit
    exe.write_bytes(b"second build, same version\n")
    again = record(commit)
    assert again.returncode == 1 and "bump the version first" in again.stderr


def test_snap_hq_record_takes_dirty_and_writes_it_only_when_given(tmp_path):
    """build.bat's --dirty pass-through, executed against the real record tool."""
    pytest.importorskip("PIL")
    pytest.importorskip("tkinter")
    home, appdata = tmp_path / "home", tmp_path / "appdata"
    (home / "suyb").mkdir(parents=True)
    appdata.mkdir()
    (home / "suyb" / "suyb.exe").write_bytes(b"build\n")
    env = {**os.environ, "SNAPSMACK_HOME": str(home), "APPDATA": str(appdata),
           "LOCALAPPDATA": str(tmp_path / "local")}
    commit = "0123456789abcdef0123456789abcdef01234567"
    receipt = appdata / "snapsmack-hub" / "tool-builds" / "suyb" / "installed.json"

    def record(*extra):
        return subprocess.run(
            [sys.executable, str(TOOL.parent / "hub" / "record-installed-build.py"), "suyb",
             "--version", "0.7.62", "--commit", commit, *extra],
            capture_output=True, text=True, env=env)

    clean = record()
    assert clean.returncode == 0, clean.stderr
    assert clean.stdout.startswith("suyb 0.7.62 recorded at ")
    assert "dirty" not in json.loads(receipt.read_text(encoding="utf-8"))
    dirty = record("--dirty")
    assert dirty.returncode == 0, dirty.stderr
    assert "recorded as dirty" in dirty.stdout
    stored = json.loads(receipt.read_text(encoding="utf-8"))
    assert (stored["commit"], stored["dirty"]) == (commit, True)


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
        _index(r"build_checks\.py source-state"),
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


def _failure_reasons():
    """Every ERROR text build.bat prints, paired with whether a goto fail follows it."""
    reasons = []
    for i, line in enumerate(COMMANDS):
        if line.lower().startswith("echo error:"):
            following = COMMANDS[i + 1:i + 4]
            reasons.append((line[len("echo ERROR: "):], any(c == "goto fail" for c in following)))
    return reasons


KEPT_REFUSALS = [
    "has no PyInstaller or PySide6",          # new: a bundle without PySide6 passes the staged check
    "No changelog-matched BUILD_VERSION",     # dev refused this too
    "PyInstaller build failed",               # dev refused this too
    "Staged SUYB verification failed",        # dev refused this too
    "is in use",                              # new: replacing a running exe half-replaces the install
    "Could not stage suyb.exe",               # dev refused a failed copy (robocopy) too
    "Could not replace %INSTALL_DIR%\\_internal",
    "Could not replace %INSTALL_DIR%\\suyb.exe",
    "Could not copy version.txt",
    "The installed SUYB folder does not match",  # new: never trust or record a mismatched install
    "Failed to record the trusted executable pin",  # dev refused this too
]


def test_only_the_named_refusals_stop_the_build():
    reasons = _failure_reasons()
    assert all(stops for _, stops in reasons)
    assert len(reasons) == len(KEPT_REFUSALS)
    for (text, _), expected in zip(reasons, KEPT_REFUSALS):
        assert expected in text


def test_same_or_older_version_continues_with_a_warning():
    i = _index(r"build_checks\.py not-older")
    nxt = COMMANDS[i + 1:i + 4]
    assert not any("goto fail" in c for c in nxt)
    assert 'echo %VER_NOTE%' in nxt


def test_uncommitted_sources_continue_and_say_what_the_record_shows():
    i = _index(r'\) else if /i "%SOURCE_STATE%"=="dirty" \(')
    block = COMMANDS[i:COMMANDS.index(") else (", i)]
    assert not any("goto fail" in c for c in block)
    assert any("WARNING: building from UNCOMMITTED sources" in c for c in block)
    assert any("will mark this build dirty" in c for c in block)
    assert not any("NOT the working tree" in c for c in COMMANDS)
    assert any("plus uncommitted changes" in c for c in COMMANDS[_index(r"Build and install complete"):])


def test_git_failing_to_report_a_commit_continues_without_a_record():
    i = _index(r"if not defined BUILD_COMMIT \(")
    block = COMMANDS[i:_index(r'\) else if /i "%SOURCE_STATE%"=="dirty" \(')]
    assert not any("goto fail" in c for c in block)
    assert any("WARNING: git could not report the commit" in c for c in block)
    assert _index(r"if not defined BUILD_COMMIT goto record_skipped") < _index(r"record-installed-build\.py suyb")
    assert any("there is no commit to record" in c for c in COMMANDS[COMMANDS.index(":record_skipped"):])


def test_a_refused_build_record_warns_after_the_install():
    i = _index(r"record-installed-build\.py suyb")
    block = COMMANDS[i + 1:COMMANDS.index(":record_skipped")]
    assert block[0] == "if errorlevel 1 ("
    assert not any("goto fail" in c for c in block)
    assert any("WARNING: SNAP HQ's build record was NOT updated" in c for c in block)
    assert any("WARNING: SNAP HQ's build record marks this build dirty: commit %BUILD_COMMIT%" in c
               for c in block)
    assert not any("record says commit" in c for c in COMMANDS)


def test_uncommitted_sources_pass_dirty_to_the_build_record():
    assert COMMANDS.count('set "DIRTY_FLAG="') == 1
    assert _index(r'^set "DIRTY_FLAG="$') < _index(r"build_checks\.py source-state")
    sets = [i for i, c in enumerate(COMMANDS) if c == 'set "DIRTY_FLAG=--dirty"']
    dirty_block = _index(r'\) else if /i "%SOURCE_STATE%"=="dirty" \(')
    assert sets == [dirty_block + 2]
    assert COMMANDS.index(") else (", dirty_block) > sets[0]
    record = COMMANDS[_index(r"record-installed-build\.py suyb")]
    assert record.endswith('--sha256 "%EXE_SHA%" %DIRTY_FLAG%')


def test_build_sh_has_no_separate_build_path():
    assert "--onefile" not in SH and "pyinstaller" not in SH.lower()
    assert "build.bat" in SH

# ===== SNAPSMACK EOF =====
