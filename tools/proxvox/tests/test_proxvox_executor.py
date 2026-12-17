"""PROX VOX executor: any command, host or container, under the TOTP session. (SS-1615)

Sean, 14 Dec 2026 04:24Z (PM room 17465): "either build what i asked for or
toast the fucking thing ... just fucking build it." 04:30Z (17472): "make prox
vox actually useful." Standing rulings carried in 17465: any command, any
file, any database, for the whole window; no allowlist; no per-action prompt;
the only exclusions are tfa.cfg, authkey.key, token.cfg and PROX VOX's own
session/grant state; secrets blanked in the log; the log goes off-host and is
never dropped.

So these tests check that it does NOT do less than that: arbitrary commands
run, on the host and in a container, with no timeout, and the only refusal is
the four excluded names. They also check the record: written before and after,
secrets blanked, pushed to the share, kept locally when the share is down.

What they cannot prove is the real host. They drive the wrapper and the client
with the subprocess and SSH faked out; nothing here ran against Proxmox.

Run:  python -m pytest tools/proxvox/tests/test_proxvox_executor.py -q

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import base64
import importlib.util
import io
import json
import os
import subprocess
import sys
import time

import pytest

_HERE = os.path.dirname(os.path.abspath(__file__))
_TOOL = os.path.dirname(_HERE)
sys.path.insert(0, _TOOL)
_WRITER = os.path.join(_TOOL, "server", "proxvox_writer.py")

from proxvox import command_audit  # noqa: E402
from proxvox.audit import AuditBuffer  # noqa: E402
from proxvox.broker import Refused as ClientRefused  # noqa: E402
from proxvox.file_write_client import ScopedFileWriter  # noqa: E402
from proxvox.session_access import run_request  # noqa: E402


def _load_writer():
    spec = importlib.util.spec_from_file_location("proxvox_writer_executor_test", _WRITER)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


@pytest.fixture()
def w(tmp_path, monkeypatch):
    module = _load_writer()
    for name, leaf in (("BACKUP_DIR", "backups"), ("SPENT_GRANTS", "spent-grants"),
                       ("WRITE_NONCES", "nonce-store/write-nonces"),
                       ("WRITE_SESSIONS", "session-store/write-sessions"),
                       ("AUDIT_LOG", "audit/writer.jsonl"),
                       ("MAINTENANCE_LOCKS", "run/maintenance"),
                       ("FLEET_STATE", "fleet-receipts")):
        setattr(module, name, str(tmp_path / leaf).replace(os.sep, "/"))
    module._check_write_session = lambda user, session: time.time() + 3600
    calls = []

    def fake_run(argv, **kwargs):
        calls.append((argv, kwargs))
        return subprocess.CompletedProcess(argv, 3, b"out-bytes", b"err-bytes")

    monkeypatch.setattr(module.subprocess, "run", fake_run)
    module._test_calls = calls
    return module


def _request(monkeypatch, body):
    class _In:
        buffer = io.BytesIO(json.dumps(body).encode("utf-8"))
    monkeypatch.setattr("sys.stdin", _In())


def _audit_lines(w):
    with open(w.AUDIT_LOG, encoding="utf-8") as fh:
        return [json.loads(line) for line in fh if line.strip()]


# ── it runs what it is given, as root, host and container, no timeout ────────

def test_host_command_runs_through_sh_with_no_timeout(w, monkeypatch):
    _request(monkeypatch, {"session": "s", "target": "host",
                           "command": "tar -czf /root/site.tgz /var/www/site && systemctl restart nginx"})
    data = w.dispatch("run-command root@pam")
    argv, kwargs = w._test_calls[-1]
    assert argv == ["/bin/sh", "-c", "tar -czf /root/site.tgz /var/www/site && systemctl restart nginx"]
    assert "timeout" not in kwargs, "PM 17465 rule 5: no timeout-as-limit on run-command"
    assert data["exit_code"] == 3, "a non-zero exit is reported, not refused"
    assert base64.b64decode(data["stdout_base64"]) == b"out-bytes"
    assert base64.b64decode(data["stderr_base64"]) == b"err-bytes"


def test_container_command_runs_through_pct_exec(w, monkeypatch):
    _request(monkeypatch, {"session": "s", "target": "106",
                           "command": "mysqldump --all-databases > /root/all.sql"})
    w.dispatch("run-command root@pam")
    argv, _ = w._test_calls[-1]
    assert argv == ["/usr/sbin/pct", "exec", "106", "--", "/bin/sh", "-c",
                    "mysqldump --all-databases > /root/all.sql"]


def test_stdin_reaches_the_command(w, monkeypatch):
    payload = b"CREATE DATABASE x;"
    _request(monkeypatch, {"session": "s", "target": "102", "command": "mysql",
                           "stdin_base64": base64.b64encode(payload).decode()})
    w.dispatch("run-command root@pam")
    assert w._test_calls[-1][1]["input"] == payload


@pytest.mark.parametrize("command", [
    "pct rollback 106 before-upgrade",
    "pvesh create /nodes/pve/qemu/100/snapshot --snapname x",
    "cat /etc/passwd",
    "rm -rf /var/www/old-site",
    "a2dissite old && a2ensite new && systemctl reload apache2",
])
def test_ordinary_commands_are_not_refused(w, monkeypatch, command):
    _request(monkeypatch, {"session": "s", "target": "host", "command": command})
    w.dispatch("run-command root@pam")
    assert w._test_calls[-1][0][-1] == command


# ── the ONLY refusal: the four names Sean excluded on 28 Nov ─────────────────

@pytest.mark.parametrize("command", [
    "cat /etc/pve/priv/tfa.cfg",
    "cp /etc/pve/priv/authkey.key /tmp/x",
    "cat /etc/pve/priv/token.cfg",
    "ls /run/proxvox/write-sessions",
    "rm -rf /var/lib/proxvox",
])
def test_the_excluded_names_are_refused_and_nothing_runs(w, monkeypatch, command):
    _request(monkeypatch, {"session": "s", "target": "host", "command": command})
    with pytest.raises(w.Refused):
        w.dispatch("run-command root@pam")
    assert w._test_calls == []


def test_the_exclusion_list_is_exactly_seans(w):
    assert w.EXECUTOR_EXCLUDED == ("tfa.cfg", "authkey.key", "token.cfg",
                                   "/run/proxvox", "/var/lib/proxvox")


def test_no_session_no_command(w, monkeypatch):
    def refuse(user, session):
        raise w.Refused("no active host write session; authorize again")
    w._check_write_session = refuse
    _request(monkeypatch, {"session": "gone", "target": "host", "command": "id"})
    with pytest.raises(w.Refused):
        w.dispatch("run-command root@pam")
    assert w._test_calls == []


def test_only_owner_accounts(w, monkeypatch):
    _request(monkeypatch, {"session": "s", "target": "host", "command": "id"})
    with pytest.raises(w.Refused):
        w.dispatch("run-command mallory@pve")


def test_a_bad_container_id_is_refused(w, monkeypatch):
    _request(monkeypatch, {"session": "s", "target": "106; rm -rf /", "command": "id"})
    with pytest.raises(w.Refused):
        w.dispatch("run-command root@pam")
    assert w._test_calls == []


# ── the host record: before and after, durable, secrets blanked ──────────────

def test_host_audit_blanks_secrets_and_never_logs_output(w, monkeypatch):
    _request(monkeypatch, {"session": "s", "target": "102",
                           "command": "mysqldump -uroot -pS3cretPW db > /root/db.sql"})
    w.dispatch("run-command root@pam")
    text = open(w.AUDIT_LOG, encoding="utf-8").read()
    assert "S3cretPW" not in text
    assert "out-bytes" not in text and "err-bytes" not in text
    events = [r["event"] for r in _audit_lines(w)]
    assert events.index("command") < events.index("command_result")
    result = [r for r in _audit_lines(w) if r["event"] == "command_result"][0]["detail"]
    assert result["exit_code"] == 3 and "-p(blanked)" in result["command"]


CORPUS = [
    "mysqldump -uroot -pS3cret db > x.sql",
    "mysql --password=hunter2 -e 'select 1'",
    "MYSQL_PWD=abc mysql -e 'x'",
    "mysql -e \"CREATE USER a IDENTIFIED BY 'pw1'\"",
    "curl -H 'Authorization: Bearer tok123' https://x",
    "git clone https://user:pass@host/repo",
    "mkdir -pv /srv/a && cp -pr a b",
    "mariadb -u root -pXy db; mkdir -p z",
    "tar -czpf /root/a.tgz /var/www/site",
    "pvesh create /access/ticket --password=sekrit",
]


@pytest.mark.parametrize("command", CORPUS)
def test_host_and_desktop_blank_secrets_identically(w, command):
    assert w._blank_secrets(command) == command_audit.blank_secrets(command)


@pytest.mark.parametrize("secret,command", [
    ("S3cret", CORPUS[0]), ("hunter2", CORPUS[1]), ("abc", CORPUS[2]), ("pw1", CORPUS[3]),
    ("tok123", CORPUS[4]), ("pass", CORPUS[5]), ("Xy", CORPUS[7]), ("sekrit", CORPUS[9]),
])
def test_secrets_are_gone(secret, command):
    assert secret not in command_audit.blank_secrets(command)


def test_ordinary_flags_survive_blanking():
    assert command_audit.blank_secrets("mkdir -pv /srv/a && cp -pr a b") == "mkdir -pv /srv/a && cp -pr a b"


# ── the desktop side: no timeout, record before and after, off-box copy ──────

def test_client_sends_run_command_with_no_timeout(tmp_path):
    seen = {}

    def runner(host, account, identity, command, stdin_bytes, timeout):
        seen.update(command=command, body=json.loads(stdin_bytes), timeout=timeout)
        return 0, json.dumps({"ok": True, "data": {"exit_code": 0}}).encode(), b""

    writer = ScopedFileWriter("pve", AuditBuffer(str(tmp_path / "a.jsonl")), "id", runner=runner)
    writer.run_command("root@pam", "sess", "106", "echo hi", b"in")
    assert seen["command"] == "run-command root@pam"
    assert seen["timeout"] is None
    assert seen["body"] == {"session": "sess", "target": "106", "command": "echo hi",
                            "stdin_base64": base64.b64encode(b"in").decode()}


class _HostWriter:
    def __init__(self, fail=False):
        self.fail = fail
        self.calls = []

    def run_command(self, user, session, target, command, stdin_bytes=None):
        self.calls.append((user, session, target, command, stdin_bytes))
        if self.fail:
            raise ClientRefused("the host refused")
        return {"exit_code": 0, "seconds": 0.1, "stdout_bytes": 2, "stderr_bytes": 0,
                "stdout_base64": base64.b64encode(b"ok").decode(), "stderr_base64": ""}


def _client(tmp_path, host_writer):
    from proxvox.write_client import WriteClient
    client = WriteClient.__new__(WriteClient)
    import threading
    client._session_lock = threading.Lock()
    client._host_writer = host_writer
    client._username = "root@pam"
    client._session = "sess"
    client.audit = AuditBuffer(str(tmp_path / "buffer.jsonl"))
    client.install_dir = str(tmp_path)
    client.is_authorized = lambda: True
    return client


def test_record_reaches_the_share_before_and_after(tmp_path, monkeypatch):
    share = tmp_path / "radio-share"
    share.mkdir()
    monkeypatch.setenv("PROXVOX_AUDIT_SHARE", str(share))
    host = _HostWriter()
    client = _client(tmp_path, host)
    result = client.run_command("106", "mysqldump -uroot -pS3cret db", None)
    assert result["exit_code"] == 0
    assert result["offbox_before"]["offbox"] == "OK" and result["offbox_after"]["offbox"] == "OK"
    lines = [json.loads(l) for l in (share / "proxvox-audit.jsonl").read_text(encoding="utf-8").splitlines()]
    actions = [r["action"] for r in lines]
    assert actions == ["command_attempt", "command_result"]
    assert "S3cret" not in (share / "proxvox-audit.jsonl").read_text(encoding="utf-8")
    assert client.audit.unflushed() == 0


def test_share_down_never_drops_and_never_blocks(tmp_path, monkeypatch):
    monkeypatch.setenv("PROXVOX_AUDIT_SHARE", str(tmp_path / "no-such-share" / "x"))
    host = _HostWriter()
    client = _client(tmp_path, host)
    result = client.run_command("host", "systemctl restart nginx", None)
    assert host.calls, "logging is a record, never a gate: the command still ran"
    assert result["offbox_after"]["offbox"] == "PENDING"
    assert client.audit.unflushed() == 2, "both records kept locally for a later flush"


def test_off_box_appends_and_never_rewrites(tmp_path, monkeypatch):
    share = tmp_path / "share"
    share.mkdir()
    (share / "proxvox-audit.jsonl").write_text('{"earlier":"record"}\n', encoding="utf-8")
    monkeypatch.setenv("PROXVOX_AUDIT_SHARE", str(share))
    client = _client(tmp_path, _HostWriter())
    client.run_command("host", "id", None)
    text = (share / "proxvox-audit.jsonl").read_text(encoding="utf-8")
    assert text.startswith('{"earlier":"record"}\n')


def test_no_share_configured_is_said_plainly(tmp_path, monkeypatch):
    monkeypatch.delenv("PROXVOX_AUDIT_SHARE", raising=False)
    client = _client(tmp_path, _HostWriter())
    result = client.run_command("host", "id", None)
    assert result["offbox_after"]["offbox"] == "NOT CONFIGURED"


def test_a_refused_command_is_still_recorded(tmp_path, monkeypatch):
    monkeypatch.delenv("PROXVOX_AUDIT_SHARE", raising=False)
    client = _client(tmp_path, _HostWriter(fail=True))
    with pytest.raises(ClientRefused):
        client.run_command("host", "cat /etc/pve/priv/tfa.cfg", None)
    actions = [r["action"] for r in client.audit.records()]
    assert actions == ["command_attempt", "command_failed"]


def test_agents_reach_it_through_the_session_pipe(tmp_path, monkeypatch):
    monkeypatch.delenv("PROXVOX_AUDIT_SHARE", raising=False)
    host = _HostWriter()
    client = _client(tmp_path, host)
    out = run_request((client, None, None),
                      {"operation": "run_command", "target": "106", "command": "echo hi",
                       "stdin_base64": base64.b64encode(b"x").decode()},
                      read_sql=None)
    assert out["exit_code"] == 0
    assert host.calls[-1] == ("root@pam", "sess", "106", "echo hi", b"x")

# ===== SNAPSMACK EOF =====
