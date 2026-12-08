"""Exercise operation routing and the same-user Windows channel.

# SNAPSMACK_EOF_HEADER
"""
import base64
import hashlib
import json
import subprocess
import sys
from unittest.mock import Mock
import uuid

import pytest

from proxvox.broker import Refused
from proxvox.session_access import _windows_endpoint, call, run_request, start_local_listener


def test_requests_use_the_existing_session_and_stop_after_revocation():
    client, reader, writer, read_sql = Mock(), Mock(), Mock(), Mock()
    client.is_authorized.return_value = True
    client.seconds_remaining.return_value = 86397
    session = (client, reader, writer)
    assert run_request(session, {"operation": "status"}, read_sql) == {"seconds_remaining": 86397}
    run_request(session, {"operation": "read_sql", "database": "site", "sql": "SELECT 1"}, read_sql)
    read_sql.assert_called_once_with("site", "SELECT 1", ())
    plan = {"target": "102", "key": "nav_menu_json"}
    run_request(session, {"operation": "preview_db_update", "plan": plan}, read_sql)
    run_request(session, {"operation": "run_db_update", "plan": plan, "expected": "reviewed"}, read_sql)
    client.preview_db_update.assert_called_once_with(plan)
    client.run_db_update.assert_called_once_with(plan, "reviewed")
    data = b"fixture"
    request = {"operation": "write_file", "target": "host", "path": "/var/tmp/demo",
               "base64": base64.b64encode(data).decode(), "expected": "-"}
    run_request(session, request, read_sql)
    client.mint_file_grant.assert_called_once_with(target="host", path="/var/tmp/demo",
                                                  sha256=hashlib.sha256(data).hexdigest())
    writer.put_file.assert_called_once_with("host", "/var/tmp/demo", data, client.mint_file_grant.return_value, "-")
    console = client.open_host_console.return_value
    run_request(session, {"operation": "shell", "node": "proxmox", "target": "host", "command": "id"}, read_sql)
    client.run_container_command.assert_called_once_with(console, "id")
    console.close.assert_called_once()
    client.is_authorized.return_value = False
    with pytest.raises(Refused, match="active PROX VOX"):
        run_request(session, request, read_sql)
    assert writer.put_file.call_count == 1


@pytest.mark.skipif(sys.platform != "win32", reason="Windows named pipe")
def test_same_user_pipe_moves_requests_without_credentials(monkeypatch):
    import win32security

    endpoint = "test-" + uuid.uuid4().hex
    monkeypatch.setattr(win32security, "ConvertSidToStringSid", lambda _: endpoint)
    handler = Mock(return_value={"seconds_remaining": 86400})
    start_local_listener(handler)
    request = {"operation": "status"}
    expected = {"ok": True, "data": {"seconds_remaining": 86400}}
    assert call(request) == expected
    result = subprocess.run([sys.executable, "-c", (
        "import json, win32security; "
        f"win32security.ConvertSidToStringSid = lambda _: {endpoint!r}; "
        "from proxvox.session_access import call; "
        f"print(json.dumps(call({request!r})))"
    )], check=True, capture_output=True, text=True, timeout=10)
    assert json.loads(result.stdout) == expected
    assert [item.args for item in handler.call_args_list] == [(request,), (request,)]


def test_owner_changes_go_through_the_host_writers_preview_and_run():
    client, reader, writer = Mock(), Mock(), Mock()
    client.is_authorized.return_value = True
    client.preview_maintenance.return_value = {"before": "2049:77:0:33:644:81a4", "expected": "e" * 64}
    session = (client, reader, writer)
    preview = run_request(session, {"operation": "preview_maintenance", "target": "101",
                                    "action": "chown", "subject": "/var/www/site/core/x.php",
                                    "value": "33:33"}, Mock())
    assert preview["expected"] == "e" * 64
    client.preview_maintenance.assert_called_once_with("101", "chown", "/var/www/site/core/x.php", "33:33")
    run_request(session, {"operation": "run_maintenance", "target": "101", "action": "chown",
                          "subject": "/var/www/site/core/x.php", "value": "33:33",
                          "expected": preview["expected"]}, Mock())
    client.run_maintenance.assert_called_once_with("101", "chown", "/var/www/site/core/x.php",
                                                   "e" * 64, "33:33")
    client.is_authorized.return_value = False
    with pytest.raises(Refused, match="active PROX VOX"):
        run_request(session, {"operation": "run_maintenance", "target": "101", "action": "chown",
                              "subject": "/x", "value": "0:0", "expected": "e" * 64}, Mock())
    assert client.run_maintenance.call_count == 1


def test_a_metadata_only_read_returns_the_metadata():
    client, reader, writer = Mock(), Mock(), Mock()
    client.is_authorized.return_value = True
    reader.read_file.return_value = {"path": "/etc/shadow", "sha256": "ab" * 32,
                                     "content_policy": "metadata-sha256-only"}
    reply = run_request((client, reader, writer),
                        {"operation": "read_file", "target": "host", "path": "/etc/shadow"}, Mock())
    assert reply == {"metadata": reader.read_file.return_value}


@pytest.mark.skipif(sys.platform != "win32", reason="Windows named pipe")
def test_no_window_is_named_as_no_window(monkeypatch):
    import win32security

    monkeypatch.setattr(win32security, "ConvertSidToStringSid", lambda _: "absent-" + uuid.uuid4().hex)
    with pytest.raises(Refused, match="No PROX VOX window is open"):
        call({"operation": "status"}, wait_ms=200)


@pytest.mark.skipif(sys.platform != "win32", reason="Windows named pipe")
def test_the_channel_survives_a_client_that_leaves_without_asking(monkeypatch):
    import time

    import win32file
    import win32security

    endpoint = "test-" + uuid.uuid4().hex
    monkeypatch.setattr(win32security, "ConvertSidToStringSid", lambda _: endpoint)
    handler = Mock(return_value={"seconds_remaining": 5})
    listener = start_local_listener(handler)
    name, _ = _windows_endpoint()
    for _ in range(3):
        handle = win32file.CreateFile(name, win32file.GENERIC_READ | win32file.GENERIC_WRITE,
                                      0, None, win32file.OPEN_EXISTING, 0, None)
        handle.Close()                      # connect, send nothing, leave
        time.sleep(0.1)
    assert call({"operation": "status"}) == {"ok": True, "data": {"seconds_remaining": 5}}
    assert listener.status()["alive"] is True


@pytest.mark.skipif(sys.platform != "win32", reason="Windows named pipe")
def test_a_no_data_error_does_not_end_the_channel(monkeypatch):
    """ERROR_NO_DATA (232) from ConnectNamedPipe used to end the listener thread."""
    import pywintypes
    import win32pipe
    import win32security

    endpoint = "test-" + uuid.uuid4().hex
    monkeypatch.setattr(win32security, "ConvertSidToStringSid", lambda _: endpoint)
    real_connect = win32pipe.ConnectNamedPipe
    raised = {"n": 0}

    def connect(pipe, overlapped):
        if raised["n"] < 2:
            raised["n"] += 1
            raise pywintypes.error(232, "ConnectNamedPipe", "The pipe is being closed.")
        return real_connect(pipe, overlapped)

    monkeypatch.setattr(win32pipe, "ConnectNamedPipe", connect)
    start_local_listener(Mock(return_value={"seconds_remaining": 7}))
    assert call({"operation": "status"}, wait_ms=5000) == {"ok": True, "data": {"seconds_remaining": 7}}
    assert raised["n"] == 2


# ===== SNAPSMACK EOF =====
