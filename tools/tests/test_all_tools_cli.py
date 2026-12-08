"""Real-process CLI execution tests for all 9 newly wired desktop & import tools.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import json
import os
import subprocess
import sys
from pathlib import Path

import pytest

TOOLS_DIR = Path(__file__).resolve().parents[1]

LAUNCHERS = [
    ("blogger-flogger", TOOLS_DIR / "blogger-flogger" / "app.py"),
    ("ghosted", TOOLS_DIR / "ghosted" / "app.py"),
    ("unzucker", TOOLS_DIR / "unzucker" / "main.py"),
    ("flkr-fckr", TOOLS_DIR / "flkr-fckr" / "flkrfckr_launcher.py"),
    ("fed-up", TOOLS_DIR / "fed-up" / "app.py"),
    ("smack-your-mouth", TOOLS_DIR / "smack-your-mouth" / "qt_main.py"),
    ("cronometer", TOOLS_DIR / "cronometer" / "cronometer.py"),
    ("instantreplay", TOOLS_DIR / "instantreplay" / "instantreplay_qt_launcher.py"),
    ("keysplease", TOOLS_DIR / "keysplease" / "keysplease_qt_launcher.py"),
]


def _env_with_cli(tmp_path: Path, *, enabled: bool, trusted: bool = True, policy: str = "30_days") -> dict:
    import time
    sys.path.insert(0, str(TOOLS_DIR / "_shared"))
    import snap_session_gate

    home = tmp_path / "snapsmack_home"
    cfg = home / "config_files" / "snap-hq" / "desktop_cli.json"
    cfg.parent.mkdir(parents=True, exist_ok=True)
    cfg.write_text(json.dumps({"cli_enabled": enabled, "stepup_policy": policy}), encoding="utf-8")
    if trusted:
        sess = home / "config_files" / "snap-hq" / "desktop_session.json"
        now = int(time.time())
        sess.write_text(json.dumps({
            "schema": 1,
            "username": "sean",
            "login_at": now,
            "totp_at": now,
            "totp_window_days": 30,
            "last_online_ok": now,
            "totp_required_on_reconnect": False,
            "device_id": snap_session_gate.current_device_id(),
        }), encoding="utf-8")
    env = os.environ.copy()
    env["SNAPSMACK_HOME"] = str(home)
    env.pop("PYTEST_CURRENT_TEST", None)
    return env


def _run_cli(launcher: Path, args: list[str], env: dict) -> tuple[int, dict]:
    proc = subprocess.run(
        [sys.executable, str(launcher), "--cli", *args],
        cwd=str(launcher.parent),
        env=env,
        capture_output=True,
        text=True,
        encoding="utf-8",
        timeout=20,
    )
    return proc.returncode, json.loads(proc.stdout.strip())


@pytest.mark.parametrize("app_name,launcher", LAUNCHERS)
def test_launcher_capabilities_and_hq_gate(tmp_path, app_name, launcher):
    # Disabled in SNAP HQ -> refused (exit code 3)
    rc_off, env_off = _run_cli(launcher, ["capabilities"], _env_with_cli(tmp_path / "off", enabled=False))
    assert rc_off == 3
    assert env_off["ok"] is False
    assert env_off["error"]["code"] == "permission"

    # Enabled in SNAP HQ -> returns capabilities envelope + --result file works
    env_on = _env_with_cli(tmp_path / "on", enabled=True)
    rc_on, data_on = _run_cli(launcher, ["capabilities"], env_on)
    assert rc_on == 0
    assert data_on["ok"] is True
    assert data_on["app"] == app_name
    assert "capabilities" in data_on["data"]["commands"]


def test_real_engine_commands_execute(tmp_path):
    env = _env_with_cli(tmp_path, enabled=True)

    # 1. BLOGGER FLOGGER inspect-archive
    xml_path = tmp_path / "blog.xml"
    xml_path.write_text(
        '<?xml version="1.0" encoding="UTF-8"?>'
        '<feed xmlns="http://www.w3.org/2005/Atom" xmlns:thr="http://purl.org/syndication/thread/1.0">'
        '<title>Test Blog</title><id>tag:blogger.com,1999:blog-1</id>'
        '<entry><id>tag:blogger.com,1999:blog-1.post-1</id>'
        '<category scheme="http://schemas.google.com/g/2005#kind" term="http://schemas.google.com/blogger/2008/kind#post"/>'
        '<title>Hello</title><published>2026-01-01T00:00:00Z</published><content type="html">Hi</content></entry>'
        '</feed>',
        encoding="utf-8",
    )
    rc, res = _run_cli(TOOLS_DIR / "blogger-flogger" / "app.py", ["inspect-archive", "--input", str(xml_path)], env)
    assert rc == 0 and res["data"]["count"] == 1 and res["data"]["archives"][0]["entry_count"] == 1

    # 2. GHOSTED inspect-archive
    ghost_json = tmp_path / "ghost.json"
    ghost_json.write_text(
        json.dumps({"db": [{"meta": {"version": "5.0.0"}, "data": {"settings": [{"key": "title", "value": "Ghost Blog"}], "posts": [{"id": "1", "title": "Post 1", "slug": "post-1", "type": "post", "status": "published", "html": "<p>Hi</p>", "published_at": "2026-01-01T00:00:00.000Z"}]}}]}),
        encoding="utf-8",
    )
    rc, res = _run_cli(TOOLS_DIR / "ghosted" / "app.py", ["inspect-archive", "--input", str(ghost_json)], env)
    assert rc == 0 and res["data"]["count"] == 1 and res["data"]["archives"][0]["entry_count"] == 1

    # 3. UNZUCKER inspect-export
    ig_dir = tmp_path / "ig_export"
    (ig_dir / "your_instagram_activity" / "content").mkdir(parents=True)
    (ig_dir / "your_instagram_activity" / "content" / "posts_1.json").write_text("[]", encoding="utf-8")
    rc, res = _run_cli(TOOLS_DIR / "unzucker" / "main.py", ["inspect-export", "--input", str(ig_dir)], env)
    assert rc == 0 and res["data"]["post_count"] == 0

    # 4. FLKR FCKR inspect-export
    fl_dir = tmp_path / "flickr_export"
    fl_dir.mkdir()
    rc, res = _run_cli(TOOLS_DIR / "flkr-fckr" / "flkrfckr_launcher.py", ["inspect-export", "--input", str(fl_dir)], env)
    assert rc == 0 and res["data"]["photo_count"] == 0

    # 5. FED UP inspect-archive
    fu_dir = tmp_path / "fedup_archive"
    fu_dir.mkdir()
    rc, res = _run_cli(TOOLS_DIR / "fed-up" / "app.py", ["inspect-archive", "--input", str(fu_dir)], env)
    assert rc == 0 and res["data"]["raw_post_count"] == 0

    # 6. SMACK YOUR MOUTH sessions
    rc, res = _run_cli(TOOLS_DIR / "smack-your-mouth" / "qt_main.py", ["sessions"], env)
    assert rc == 0 and "sessions" in res["data"]

    # 7. CRONOMETER sites
    rc, res = _run_cli(TOOLS_DIR / "cronometer" / "cronometer.py", ["sites"], env)
    assert rc == 0 and "sites" in res["data"]

    # 8. INSTANT REPLAY backups
    rc, res = _run_cli(TOOLS_DIR / "instantreplay" / "instantreplay_qt_launcher.py", ["backups"], env)
    assert rc == 0 and res["data"]["count"] >= 1

    # 9. KEYS PLEASE keys
    rc, res = _run_cli(TOOLS_DIR / "keysplease" / "keysplease_qt_launcher.py", ["keys"], env)
    assert rc == 0 and "keys" in res["data"]

def test_session_gate_stepup_enforcement(tmp_path, monkeypatch):
    sys.path.insert(0, str(TOOLS_DIR / "_shared"))
    import snap_session_gate

    # 1. Missing 30-day device trust -> refused (exit code 3)
    env_untrusted = _env_with_cli(tmp_path / "untrusted", enabled=True, trusted=False)
    rc, res = _run_cli(TOOLS_DIR / "cronometer" / "cronometer.py", ["sites"], env_untrusted)
    assert rc == 3 and res["error"]["code"] == "permission"

    # 2. Policy = every_use -> refused even with 30-day device trust (exit code 3)
    env_every = _env_with_cli(tmp_path / "every", enabled=True, trusted=True, policy="every_use")
    rc2, res2 = _run_cli(TOOLS_DIR / "cronometer" / "cronometer.py", ["sites"], env_every)
    assert rc2 == 3 and res2["error"]["code"] == "permission"

    # 3. Pluggable second factor (e.g. FIDO2/WebAuthn hardware key in SS-1564) satisfies delete without TOTP
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "pluggable"))
    cfg = tmp_path / "pluggable" / "config_files" / "snap-hq" / "desktop_cli.json"
    cfg.parent.mkdir(parents=True, exist_ok=True)
    cfg.write_text(json.dumps({"cli_enabled": True, "stepup_policy": "30_days"}), encoding="utf-8")
    state = snap_session_gate.require_stepup_for_write(
        "", "hub/authorize", "", action="delete",
        second_factor_verifier=lambda: (True, "Hardware key verified"),
    )
    assert state.totp_at > 0

    # 4. Env vars cannot supply credentials or bypass missing 30-day trust
    env_with_vars = dict(env_untrusted)
    env_with_vars.update({
        "SNAPSMACK_STEPUP_URL": "https://evil.example",
        "SNAPSMACK_STEPUP_KEY": "fake-key",
        "SNAPSMACK_STEPUP_USER": "sean",
        "SNAPSMACK_STEPUP_PASSWORD": "pw",
        "SNAPSMACK_STEPUP_TOTP": "123456",
    })
    rc3, res3 = _run_cli(TOOLS_DIR / "cronometer" / "cronometer.py", ["sites"], env_with_vars)
    assert rc3 == 3 and res3["error"]["code"] == "permission"

    # 5. Unclassified command (missing command_scopes) fails closed with exit code 3
    import snap_cli
    rc4 = snap_cli.run(
        "test-app",
        lambda sub: sub.add_parser("unclassified"),
        lambda _args: {"ok": True},
        ["unclassified"],
        command_scopes={},
    )
    assert rc4 == 3

    # 6. Interactive prompt writes to real terminal/stderr even inside redirect_stdout(StringIO)
    import contextlib, io, getpass
    stderr_buf = io.StringIO()
    stdin_buf = io.StringIO("sean\n123456\n")
    stdin_buf.isatty = lambda: True  # type: ignore[attr-defined]
    stdout_trap = io.StringIO()
    monkeypatch.setattr(sys, "stdin", stdin_buf)
    monkeypatch.setattr(sys, "stderr", stderr_buf)
    monkeypatch.setattr(sys, "__stderr__", stderr_buf)
    monkeypatch.setattr(getpass, "getpass", lambda prompt, stream=None: (stream.write(prompt), "pw")[1])
    with contextlib.redirect_stdout(stdout_trap):
        u, p, t = snap_cli._interactive_stepup_prompt()
    assert (u, p, t) == ("sean", "pw", "123456")
    assert stdout_trap.getvalue() == ""
    err_text = stderr_buf.getvalue()
    assert "SnapSmack username:" in err_text
    assert "SnapSmack password:" in err_text
    assert "2FA TOTP code" in err_text


def test_stepup_security_bypasses_refused(tmp_path, monkeypatch):
    import argparse
    import snap_cli
    import snap_home
    import snap_hq_gate
    import snap_session_gate

    # 1. Packaged (frozen) builds ignore SNAPSMACK_HOME and bind to canonical C:\snapsmack
    evil_home = tmp_path / "evil_home"
    evil_cfg = evil_home / "config_files" / "snap-hq" / "desktop_cli.json"
    evil_cfg.parent.mkdir(parents=True, exist_ok=True)
    evil_cfg.write_text(json.dumps({"cli_enabled": True, "stepup_policy": "30_days"}), encoding="utf-8")
    monkeypatch.setenv("SNAPSMACK_HOME", str(evil_home))
    monkeypatch.setattr(sys, "frozen", True, raising=False)
    assert snap_hq_gate._cli_config_path() == os.path.join(
        snap_home._DEFAULT_ROOT, "config_files", "snap-hq", "desktop_cli.json"
    )
    assert snap_session_gate._state_path() == os.path.join(
        snap_home._DEFAULT_ROOT, "config_files", "snap-hq", "desktop_session.json"
    )

    # 2. SNAPSMACK_DEVICE_ID override is ignored in frozen or non-test processes
    monkeypatch.setenv("SNAPSMACK_DEVICE_ID", "spoofed-device-id")
    frozen_id = snap_session_gate.current_device_id()
    assert frozen_id != "spoofed-device-id"
    monkeypatch.setattr(sys, "frozen", False, raising=False)
    monkeypatch.setattr(snap_home, "_is_test_process", lambda: False)
    assert snap_session_gate.current_device_id() == frozen_id

    # 3. --stepup-password and --stepup-totp flags are rejected by parser
    p = argparse.ArgumentParser()
    snap_cli.add_stepup_options(p)
    try:
        p.parse_args(["--stepup-password", "secret"])
        assert False, "--stepup-password must be rejected"
    except SystemExit as exc:
        assert exc.code != 0
    try:
        p.parse_args(["--stepup-totp", "123456"])
        assert False, "--stepup-totp must be rejected"
    except SystemExit as exc:
        assert exc.code != 0

    # 4. SNAPSMACK_STEPUP_PASSWORD and SNAPSMACK_STEPUP_TOTP env vars are never forwarded
    monkeypatch.setenv("SNAPSMACK_STEPUP_PASSWORD", "env-pw")
    monkeypatch.setenv("SNAPSMACK_STEPUP_TOTP", "654321")
    captured = {}
    def _fake_gate(*args, **kwargs):
        captured.update(kwargs)
        return snap_session_gate.SessionState()
    monkeypatch.setattr(snap_session_gate, "require_stepup_for_write", _fake_gate)
    snap_cli.require_stepup("https://example.com", "key", route="hub/authorize", action="post")
    assert captured["password"] == ""
    assert captured["totp_code"] == ""


# ===== SNAPSMACK EOF =====
