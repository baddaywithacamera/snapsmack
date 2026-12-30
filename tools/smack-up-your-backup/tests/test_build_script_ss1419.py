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
Codex review + PM ruling, 2026-12-25: (1) a same-version or older reinstall
passes --replace-same-version so the record is always written for it; (2) an
untracked file PyInstaller actually bundled (read from its Analysis TOC)
makes the build dirty. Both are executed below.
Codex review + PM ruling, 2026-12-25, round 2: (1) a bundled file git IGNORES
is dirty too; only build_checks.DEPENDENCY_ROOTS (the build environment, named
one by one) are not counted; (2) when the installed version.txt cannot be
read, SNAP HQ's existing build record decides the warning and the opt-in.
Both are executed below. Every test runs with a scratch APPDATA, so the real
SNAP HQ build record is never read.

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


@pytest.fixture(autouse=True)
def _scratch_appdata(tmp_path, monkeypatch):
    """build_checks reads SNAP HQ's build record from %APPDATA%: never the real one."""
    appdata = tmp_path / "scratch-appdata"
    appdata.mkdir()
    monkeypatch.setenv("APPDATA", str(appdata))
    return appdata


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
        "ok", f"No installed version.txt in {tmp_path / 'suyb'} and no SNAP HQ build record "
              "for SUYB; nothing to compare.")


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

def _index(pattern, after=-1):
    hits = [i for i, line in enumerate(COMMANDS) if i > after and re.search(pattern, line, re.I)]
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
        _index(r'if not defined BUILD_COMMIT \($', after=_index(r'verify_staged_build\.py "%INSTALL_DIR%"')),
        _index(r'''trust-installed-exe\.py "%INSTALL_DIR%\\suyb\.exe" --version "%BUILD_VER%" --commit "%BUILD_COMMIT%"'''),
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
    "git could not report the commit, so SNAP HQ cannot trust",  # SS-1891: no pin without a commit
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


def test_git_failing_to_report_a_commit_warns_then_the_trust_step_stops_it():
    """SS-1891 made the pin and the record one step that needs a commit, so a
    build with no commit cannot be trusted. The early check still only warns;
    the trust step is where it stops, after the install, as dev already did."""
    i = _index(r"if not defined BUILD_COMMIT \(")
    block = COMMANDS[i:_index(r'\) else if /i "%SOURCE_STATE%"=="dirty" \(')]
    assert not any("goto fail" in c for c in block)
    assert any("WARNING: git could not report the commit" in c for c in block)
    j = _index(r"if not defined BUILD_COMMIT \($", after=i + 1)
    assert j < _index(r"trust-installed-exe\.py")
    assert "goto fail" in COMMANDS[j + 1:j + 4]
    assert not any("record-installed-build" in c for c in COMMANDS)


def test_a_refused_build_record_warns_after_the_install():
    """Exit 3 from trust-installed-exe.py: pinned, but the record was refused."""
    i = _index(r"trust-installed-exe\.py")
    assert COMMANDS[i + 1] == 'set "TRUST_RC=%ERRORLEVEL%"'
    j = _index(r'if "%TRUST_RC%"=="3" \($')
    block = COMMANDS[j:COMMANDS.index("echo.", j)]
    assert not any("goto fail" in c for c in block)
    assert any("WARNING: SNAP HQ's build record was NOT updated" in c for c in block)
    assert any("WARNING: SNAP HQ's build record marks this build dirty: commit %BUILD_COMMIT%" in c
               for c in block)
    # Any exit other than 0 or 3 empties the digest, so the ERROR follows.
    _index(r'if not "%TRUST_RC%"=="0" if not "%TRUST_RC%"=="3" set "EXE_SHA="')
    assert not any("record says commit" in c for c in COMMANDS)


def test_uncommitted_sources_pass_dirty_to_the_build_record():
    assert COMMANDS.count('set "DIRTY_FLAG="') == 1
    assert _index(r'^set "DIRTY_FLAG="$') < _index(r"build_checks\.py source-state")
    sets = [i for i, c in enumerate(COMMANDS) if c == 'set "DIRTY_FLAG=--dirty"']
    dirty_block = _index(r'\) else if /i "%SOURCE_STATE%"=="dirty" \(')
    bundled = _index(r"build_checks\.py bundled-state")
    assert sets == [dirty_block + 2, bundled + 7]
    assert COMMANDS.index(") else (", dirty_block) > sets[0]
    record = COMMANDS[_index(r"trust-installed-exe\.py")]
    assert record.endswith('%DIRTY_FLAG% %REPLACE_FLAG% > "%TRUST_OUT%"')


def test_build_sh_has_no_separate_build_path():
    assert "--onefile" not in SH and "pyinstaller" not in SH.lower()
    assert "build.bat" in SH


# ── Codex finding 1: the record is written for a same-version/older reinstall ──

@pytest.mark.parametrize("installed,flag", [
    ("0.7.62", "--replace-same-version"),   # same version: warned
    ("0.7.63", "--replace-same-version"),   # older version: warned
    ("0.8.1", "--replace-same-version"),
    ("0.7.61", ""),                          # newer: no warning, no flag
    ("not a version", ""),                   # unreadable: warned, but no flag
    (None, ""),                              # first install
])
def test_replace_flag_only_for_the_same_or_an_older_version(tmp_path, installed, flag):
    if installed is not None:
        (tmp_path / "version.txt").write_text(installed + "\n", encoding="utf-8")
    assert build_checks.replace_flag(tmp_path, "0.7.62") == flag
    done = _run_checks("replace-flag", str(tmp_path), "0.7.62")
    assert (done.returncode, done.stdout.strip()) == (0, flag)
    if flag:
        assert build_checks.compare_installed(tmp_path, "0.7.62")[0] == "warn"


def _hq(env):
    """SNAP HQ's own reader, in a child process with the scratch env."""
    code = ("import json, sys; sys.path.insert(0, sys.argv[1]); import main as hub; "
            "print(json.dumps(hub._pending_builds().installed('suyb')))")
    done = subprocess.run([sys.executable, "-c", code, str(TOOL.parent / "hub")],
                          capture_output=True, text=True, env=env)
    assert done.returncode == 0, done.stderr
    return json.loads(done.stdout.strip().splitlines()[-1])


def test_codex_case_same_version_new_exe_is_recorded_only_with_the_opt_in(tmp_path):
    """Prior clean receipt, same version, different SHA: refused without the flag, written with it."""
    pytest.importorskip("PIL")
    pytest.importorskip("tkinter")
    home, appdata = tmp_path / "home", tmp_path / "appdata"
    (home / "suyb").mkdir(parents=True)
    appdata.mkdir()
    exe = home / "suyb" / "suyb.exe"
    exe.write_bytes(b"first build\n")
    env = {**os.environ, "SNAPSMACK_HOME": str(home), "APPDATA": str(appdata),
           "LOCALAPPDATA": str(tmp_path / "local")}
    first, second = "0123456789abcdef0123456789abcdef01234567", "f" * 40
    receipt = appdata / "snapsmack-hub" / "tool-builds" / "suyb" / "installed.json"

    def record(commit, *extra):
        return subprocess.run(
            [sys.executable, str(TOOL.parent / "hub" / "record-installed-build.py"), "suyb",
             "--version", "0.7.62", "--commit", commit, *extra],
            capture_output=True, text=True, env=env)

    assert record(first).returncode == 0
    clean = receipt.read_bytes()
    assert _hq(env)["commit"] == first
    exe.write_bytes(b"second build, same version\n")
    refused = record(second, "--dirty")
    assert refused.returncode == 1 and "bump the version first" in refused.stderr
    assert receipt.read_bytes() == clean and _hq(env) is None
    done = record(second, "--dirty", "--replace-same-version")
    assert done.returncode == 0, done.stderr
    got = _hq(env)
    import hashlib
    assert (got["version"], got["commit"], got["dirty"], got["sha256"]) == (
        "0.7.62", second, True, hashlib.sha256(b"second build, same version\n").hexdigest())


def test_script_passes_the_replace_flag_from_build_checks():
    assert COMMANDS.count('set "REPLACE_FLAG="') == 1
    i = _index(r"build_checks\.py replace-flag \"%INSTALL_DIR%\" \"%BUILD_VER%\"'\) do set \"REPLACE_FLAG=%%R\"")
    assert _index(r"build_checks\.py not-older") < i < _index(r"trust-installed-exe\.py")
    assert sum("REPLACE_FLAG=" in c for c in COMMANDS) == 2


# ── Codex finding 2: untracked files the build bundles count as uncommitted ──

def _bundle_repo(tmp_path):
    """A scratch checkout laid out like the repo, plus an Analysis TOC naming what was bundled."""
    repo = tmp_path / "repo"
    (repo / "tools" / "_shared").mkdir(parents=True)
    (repo / "tools" / "smack-up-your-backup").mkdir()
    (repo / "tools" / "_shared" / "snap_home.py").write_text("x = 1\n", encoding="utf-8")
    (repo / "tools" / "smack-up-your-backup" / "suyb_launcher.py").write_text("y = 1\n", encoding="utf-8")
    git = _git_repo(repo)  # commits everything written above
    assert git("status", "--porcelain") == ""
    return repo, git


def _toc(tmp_path, repo, *outside):
    """Shaped like PyInstaller 6's Analysis-00.toc: inputs, pathex, ..., (name, path, kind) entries."""
    shared = repo / "tools" / "_shared"
    entries = [(Path(f).stem, str(f), "PYMODULE") for f in sorted(shared.glob("*.py"))]
    toc = tmp_path / "Analysis-00.toc"
    toc.write_text(repr((
        [str(repo / "tools" / "smack-up-your-backup" / "suyb_launcher.py")],
        [str(repo / "tools" / "smack-up-your-backup"), str(shared)],
        [Path(f).stem for f in shared.glob("*.py")],
        entries + [(Path(o).name, str(o), "DATA") for o in outside],
        "3.12.10",
    )), encoding="utf-8")
    return toc


def test_codex_case_untracked_shared_module_is_dirty(tmp_path):
    repo, _git = _bundle_repo(tmp_path)
    assert build_checks.bundled_state(repo, _toc(tmp_path, repo)) == ""
    (repo / "tools" / "_shared" / "harmless_extra.py").write_text("z = 1\n", encoding="utf-8")
    # The pre-build check alone misses it: that was the finding.
    assert build_checks.source_state(repo, ["tools/_shared"])[1] == ""
    assert build_checks.bundled_state(repo, _toc(tmp_path, repo)) == "?? tools/_shared/harmless_extra.py"
    done = _run_checks("bundled-state", str(repo), str(_toc(tmp_path, repo)))
    assert (done.returncode, done.stdout.strip()) == (0, "dirty")
    assert "tools/_shared/harmless_extra.py" in done.stderr


def test_an_untracked_file_the_build_does_not_bundle_stays_clean(tmp_path):
    repo, _git = _bundle_repo(tmp_path)
    (repo / "notes.txt").write_text("not bundled\n", encoding="utf-8")
    (repo / "tools" / "_shared" / "readme.txt").write_text("next to a bundled file\n", encoding="utf-8")
    done = _run_checks("bundled-state", str(repo), str(_toc(tmp_path, repo)))
    assert (done.returncode, done.stdout.strip(), done.stderr) == (0, "clean", "")


def test_a_changed_or_staged_bundled_file_is_dirty_and_files_outside_the_repo_are_ignored(tmp_path):
    repo, git = _bundle_repo(tmp_path)
    outside = tmp_path / "site-packages-file.dll"
    outside.write_bytes(b"runtime")
    toc = _toc(tmp_path, repo, outside)
    assert build_checks.bundled_files(repo, toc) == [
        "tools/_shared/snap_home.py", "tools/smack-up-your-backup/suyb_launcher.py"]
    launcher = repo / "tools" / "smack-up-your-backup" / "suyb_launcher.py"
    launcher.write_text("y = 2\n", encoding="utf-8")
    assert build_checks.bundled_state(repo, toc) == " M tools/smack-up-your-backup/suyb_launcher.py"
    git("add", "-A")
    assert build_checks.bundled_state(repo, toc) == "M  tools/smack-up-your-backup/suyb_launcher.py"


# ── Codex finding 1, round 2: ignored bundled SOURCE is dirty ──

def test_codex_case_ignored_shared_module_is_dirty(tmp_path):
    """Ignored via .git/info/exclude, bundled by the spec's tools/_shared glob: dirty."""
    repo, git = _bundle_repo(tmp_path)
    (repo / ".git" / "info").mkdir(exist_ok=True)
    (repo / ".git" / "info" / "exclude").write_text("harmless_extra.py\n", encoding="utf-8")
    (repo / "tools" / "_shared" / "harmless_extra.py").write_text("z = 1\n", encoding="utf-8")
    assert git("status", "--porcelain") == ""   # git status alone does not see it
    toc = _toc(tmp_path, repo)
    assert "tools/_shared/harmless_extra.py" in build_checks.bundled_files(repo, toc)
    assert build_checks.source_state(repo, ["tools/_shared"])[1] == ""
    assert build_checks.bundled_state(repo, toc) == "!! tools/_shared/harmless_extra.py"
    done = _run_checks("bundled-state", str(repo), str(toc))
    assert (done.returncode, done.stdout.strip()) == (0, "dirty")
    assert "!! tools/_shared/harmless_extra.py" in done.stderr
    assert "ignored by git" in done.stderr


def test_an_ignored_bundled_file_under_an_ignored_folder_is_dirty(tmp_path):
    """git status collapses an ignored folder to one entry; each bundled file is still found."""
    repo, git = _bundle_repo(tmp_path)
    (repo / ".gitignore").write_text("tools/_shared/extra/\n", encoding="utf-8")
    git("add", ".gitignore")
    git("commit", "-q", "-m", "ignore")
    (repo / "tools" / "_shared" / "extra").mkdir()
    module = repo / "tools" / "_shared" / "extra" / "helper.py"
    module.write_text("w = 1\n", encoding="utf-8")
    assert build_checks.bundled_state(repo, _toc(tmp_path, repo, module)) == (
        "!! tools/_shared/extra/helper.py")


def test_only_the_named_build_environment_is_not_counted(tmp_path):
    repo, git = _bundle_repo(tmp_path)
    (repo / ".gitignore").write_text(".python-build/\nruntime/\n", encoding="utf-8")
    git("add", ".gitignore")
    git("commit", "-q", "-m", "ignore")
    dll = repo / ".python-build" / "DLLs" / "python312.dll"
    dll.parent.mkdir(parents=True)
    dll.write_bytes(b"dll")
    # A tracked, clean bundled file plus the build runtime: clean, and the root is printed.
    toc = _toc(tmp_path, repo, dll)
    assert ".python-build/DLLs/python312.dll" in build_checks.bundled_files(repo, toc)
    assert build_checks.bundled_state(repo, toc) == ""
    done = _run_checks("bundled-state", str(repo), str(toc))
    assert (done.returncode, done.stdout.strip()) == (0, "clean")
    assert "Not counted: 1 bundled file(s) under the build environment roots .python-build/" in done.stderr
    # Any other ignored folder is NOT the build environment: dirty.
    other = repo / "runtime" / "python312.dll"
    other.parent.mkdir()
    other.write_bytes(b"dll")
    assert build_checks.bundled_state(repo, _toc(tmp_path, repo, dll, other)) == "!! runtime/python312.dll"


def test_the_build_environment_roots_are_named_one_by_one():
    assert build_checks.DEPENDENCY_ROOTS == (
        ".python-build/", "tools/smack-up-your-backup/build/smackupyourbackup/")
    assert all(r == r.lower() and r.endswith("/") and "*" not in r for r in build_checks.DEPENDENCY_ROOTS)
    for source in ("tools/_shared/x.py", "tools/smack-up-your-backup/config.py",
                   "tools/take-your-shit-with-you/x.py", "tools/hub/icons/suyb.ico",
                   "tools/smack-up-your-backup/build.bat", ".python-buildx/a.py"):
        assert build_checks.split_exempt([source]) == ([source], [])
    assert "rmdir /s /q build" in COMMANDS   # the PyInstaller work folder is wiped before each build


# ── Codex finding 2, round 2: no version.txt, SNAP HQ's record decides ──

def _receipt(appdata, version, sha="a" * 64, commit="b" * 40):
    path = appdata / "snapsmack-hub" / "tool-builds" / "suyb" / "installed.json"
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps({"tool": "suyb", "version": version, "commit": commit,
                                "sha256": sha, "runtime_sha256": None}), encoding="utf-8")
    return path


@pytest.mark.parametrize("sidecar,recorded,flag,words", [
    (None, "0.7.62", "--replace-same-version", "already 0.7.62 (from SNAP HQ's build record"),
    (None, "0.7.63", "--replace-same-version", "newer than 0.7.62"),
    ("not a version", "0.7.62", "--replace-same-version", "already 0.7.62 (from SNAP HQ's build record"),
    (None, "0.7.61", "", "Installed SUYB is 0.7.61 (from SNAP HQ's build record"),
    (None, None, "", "nothing to compare"),
    ("not a version", None, "", "unreadable"),
    ("0.7.61", "0.7.62", "", "Installed SUYB is 0.7.61;"),   # a readable version.txt wins
])
def test_no_version_txt_falls_back_to_snap_hqs_record(tmp_path, _scratch_appdata,
                                                     sidecar, recorded, flag, words):
    install = tmp_path / "suyb"
    install.mkdir()
    if sidecar is not None:
        (install / "version.txt").write_text(sidecar + "\n", encoding="utf-8")
    if recorded is not None:
        _receipt(_scratch_appdata, recorded)
    assert build_checks.replace_flag(install, "0.7.62") == flag
    state, message = build_checks.compare_installed(install, "0.7.62")
    assert words in message
    assert state == ("warn" if flag or words == "unreadable" else "ok")
    done = _run_checks("replace-flag", str(install), "0.7.62")
    assert (done.returncode, done.stdout.strip()) == (0, flag)


def test_an_unreadable_snap_hq_record_gives_no_flag(tmp_path, _scratch_appdata):
    install = tmp_path / "suyb"
    install.mkdir()
    path = _receipt(_scratch_appdata, "0.7.62")
    path.write_text("{not json", encoding="utf-8")
    assert build_checks.replace_flag(install, "0.7.62") == ""
    _receipt(_scratch_appdata, "0.7.62", sha="not a sha")
    assert build_checks.replace_flag(install, "0.7.62") == ""


def test_codex_case_missing_version_txt_same_version_is_recorded(tmp_path, _scratch_appdata, monkeypatch):
    """Valid same-version receipt, no version.txt: the flag is given and the new record written."""
    pytest.importorskip("PIL")
    pytest.importorskip("tkinter")
    import hashlib
    home = tmp_path / "home"
    install = home / "suyb"
    install.mkdir(parents=True)
    exe = install / "suyb.exe"
    exe.write_bytes(b"first build\n")
    env = {**os.environ, "SNAPSMACK_HOME": str(home), "APPDATA": str(_scratch_appdata),
           "LOCALAPPDATA": str(tmp_path / "local")}
    first, second = "0123456789abcdef0123456789abcdef01234567", "f" * 40

    def record(commit, *extra):
        return subprocess.run(
            [sys.executable, str(TOOL.parent / "hub" / "record-installed-build.py"), "suyb",
             "--version", "0.7.62", "--commit", commit, *extra],
            capture_output=True, text=True, env=env)

    assert record(first).returncode == 0
    assert _hq(env)["commit"] == first
    assert not (install / "version.txt").exists()
    # Missing both (no version.txt, no record): the first-install path gives no flag.
    empty = tmp_path / "empty-appdata"
    empty.mkdir()
    monkeypatch.setenv("APPDATA", str(empty))
    assert build_checks.replace_flag(install, "0.7.62") == ""
    monkeypatch.setenv("APPDATA", str(_scratch_appdata))
    # The rebuild: same version, new executable, version.txt still missing.
    exe.write_bytes(b"second build, same version\n")
    flag = build_checks.replace_flag(install, "0.7.62")
    assert flag == "--replace-same-version"
    assert build_checks.compare_installed(install, "0.7.62")[0] == "warn"
    # Control: an ordinary caller without the flag is still refused.
    refused = record(second)
    assert refused.returncode == 1 and "bump the version first" in refused.stderr
    done = record(second, flag)
    assert done.returncode == 0, done.stderr
    got = _hq(env)
    assert (got["version"], got["commit"], got["sha256"]) == (
        "0.7.62", second, hashlib.sha256(b"second build, same version\n").hexdigest())


@pytest.mark.parametrize("recorded, flag", [("0.7.62", "--replace-same-version"),
                                            ("0.7.63", "--replace-same-version"),
                                            ("0.7.61", ""), (None, "")])
def test_codex_case_undecodable_version_txt_falls_back_like_a_missing_one(
        tmp_path, _scratch_appdata, recorded, flag):
    """Codex 20947: version.txt exists but is not UTF-8. It must not crash the
    check; SNAP HQ's record decides, exactly as for a missing version.txt."""
    install = tmp_path / "suyb"
    install.mkdir()
    (install / "version.txt").write_bytes(b"\xff\xfe0.7.62\x80\n")
    if recorded is not None:
        _receipt(_scratch_appdata, recorded)
    assert build_checks.replace_flag(install, "0.7.62") == flag
    state, message = build_checks.compare_installed(install, "0.7.62")
    # Only a newer build over an older record is "ok"; same/older and "no
    # readable record at all" warn.
    assert state == ("ok" if recorded == "0.7.61" else "warn")
    if flag:
        assert "version.txt in" in message and "missing or unreadable" in message
    done = _run_checks("replace-flag", str(install), "0.7.62")
    assert (done.returncode, done.stdout.strip()) == (0, flag)
    # Beside it, the missing-sidecar case gives the same answer.
    (install / "version.txt").unlink()
    assert build_checks.replace_flag(install, "0.7.62") == flag


def test_a_version_txt_read_error_falls_back_like_a_missing_one(tmp_path, _scratch_appdata, monkeypatch):
    """A filesystem read error after is_file() is routed to the same fallback."""
    install = tmp_path / "suyb"
    install.mkdir()
    (install / "version.txt").write_text("0.7.62\n", encoding="utf-8")
    _receipt(_scratch_appdata, "0.7.62")
    real = Path.read_text

    def failing(self, *a, **k):
        if self.name == "version.txt":
            raise PermissionError("denied")
        return real(self, *a, **k)

    monkeypatch.setattr(Path, "read_text", failing)
    assert build_checks.replace_flag(install, "0.7.62") == "--replace-same-version"


@pytest.mark.parametrize("content", [None, "not a literal (", "([], [])"])
def test_an_unreadable_or_empty_toc_fails_the_check_and_the_script_treats_it_as_dirty(tmp_path, content):
    repo, _git = _bundle_repo(tmp_path)
    toc = tmp_path / "Analysis-00.toc"
    if content is not None:
        toc.write_text(content, encoding="utf-8")
    done = _run_checks("bundled-state", str(repo), str(toc))
    assert (done.returncode, done.stdout) == (1, "")
    i = _index(r"build_checks\.py bundled-state")
    block = COMMANDS[i:COMMANDS.index(":bundled_done")]
    assert block[1] == 'if /i "%BUNDLED_STATE%"=="clean" goto bundled_done'
    assert not any("goto fail" in c for c in block)
    assert any("could not check whether every bundled file is committed" in c for c in block)


def test_bundled_state_runs_after_the_staged_verify_and_before_the_install():
    i = _index(r'build_checks\.py bundled-state "\.\.\\\.\." "%ANALYSIS_TOC%"')
    assert _index(r'verify_staged_build\.py "%STAGE_DIR%"') < i
    assert i < _index(r'copy /b /y "%STAGE_DIR%\\suyb\.exe"')
    _index(r'set "ANALYSIS_TOC=build\\smackupyourbackup\\Analysis-00\.toc"')

# ===== SNAPSMACK EOF =====
