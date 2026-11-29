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
from proxvox.session_access import call, run_request, start_local_listener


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


# ===== SNAPSMACK EOF =====
