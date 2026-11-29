"""Check authenticated Proxmox terminal framing without a live credential.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import hashlib
import re
from unittest.mock import Mock

import pytest

from proxvox import container_console


def test_console_waits_for_handshake_and_a_real_completion(monkeypatch):
    websocket = pytest.importorskip("websocket")
    tls = Mock()
    cert = b"pinned fixture certificate"
    tls.getpeercert.return_value = cert
    context = Mock()
    context.wrap_socket.return_value = tls
    monkeypatch.setattr(container_console, "_pinning_context", lambda: context)
    monkeypatch.setattr(container_console.socket, "create_connection", Mock())
    ws = Mock()
    connect = Mock(return_value=ws)
    monkeypatch.setattr(websocket, "create_connection", connect)
    ws.recv.return_value = b"OKshell ready\r\n"
    console = container_console.connect_console(
        base_url="https://localhost:8006", node="pve", vmid=104, port=5900,
        vncticket="terminal-ticket", pve_ticket="api-ticket", username="proxvox@pve",
        certificate_sha256=hashlib.sha256(cert).hexdigest(),
    )
    ws.send.assert_called_once_with("proxvox@pve:terminal-ticket\n")
    assert connect.call_args.kwargs["subprotocols"] == ["binary"]

    def reply_to_command():
        _, count, command = ws.send.call_args.args[0].split(":", 2)
        assert int(count) == len(command.encode("utf-8"))
        marker = re.search("__PROXVOX_DONE_[a-f0-9]+__", command)[0]
        for chunk in (command.encode("utf-8"), b"\r\nworked\r\n",
                      marker[:15].encode(), marker[15:].encode() + b":0\r\n"):
            yield chunk

    ws.recv.side_effect = iter(reply_to_command())
    transcript = console.run("printf 'é'")
    assert "shell ready" in transcript and "\r\nworked\r\n" in transcript
    assert ws.recv.call_count == 5


def test_console_refuses_a_closed_transport_before_completion():
    ws = Mock()
    ws.recv.return_value = b""
    with pytest.raises(RuntimeError, match="closed before"):
        container_console.PVEConsole(ws).run("id -u")


# ===== SNAPSMACK EOF =====
