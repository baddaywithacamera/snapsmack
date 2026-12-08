"""Check authenticated Proxmox terminal framing without a live credential.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import hashlib
import re
from unittest.mock import Mock, call

import pytest

from proxvox import container_console
from proxvox.broker import Refused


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
    assert ws.send_binary.call_args_list == [
        call(b"proxvox@pve:terminal-ticket\n"), call(b"1:120:40:"),
    ]
    assert connect.call_args.kwargs["subprotocols"] == ["binary"]

    def reply_to_command():
        yield b"proxvox@pve:"
        assert ws.send_binary.call_count == 2
        yield b"~\x1b[32m$\x1b[0m "
        kind, count, payload = ws.send_binary.call_args.args[0].split(b":", 2)
        assert kind == b"0" and int(count) == len(payload)
        command = payload.decode("utf-8")
        marker = re.search("__PROXVOX_DONE_[a-f0-9]+__", command)[0]
        for chunk in (command.encode("utf-8"), b"\r\nworked\r\n",
                      marker[:15].encode(), marker[15:].encode() + b":0\r\n"):
            yield chunk

    ws.recv.side_effect = iter(reply_to_command())
    transcript = console.run("printf 'é'")
    assert "shell ready" in transcript and "\r\nworked\r\n" in transcript
    assert ws.recv.call_count == 7


@pytest.mark.parametrize("chunks, reason", [
    ([b"Debian GNU/Linux\r\nfedi-sites log", b"in: "], "separate system login"),
    ([b"Password: "], "separate system login"),
    ([b"other@pve:~$ "], "unexpected account"),
    ([b"www-data@ct101:/var/www# "], "unexpected account"),
    ([b"proxvox@pve:~$ \r\n", b"pve login: "], "separate system login"),
])
def test_console_does_not_send_commands_to_login_or_another_shell(chunks, reason):
    ws = Mock()
    ws.recv.side_effect = chunks
    with pytest.raises(Refused, match=reason):
        container_console.PVEConsole(ws, username="proxvox@pve").run("pwd")
    ws.send_binary.assert_not_called()


def test_console_explains_a_missing_prompt_without_sending_the_command():
    websocket = pytest.importorskip("websocket")
    ws = Mock()
    ws.recv.side_effect = [b"Terminal banner\r\n", websocket.WebSocketTimeoutException()]
    with pytest.raises(Refused, match="did not show the authorized shell prompt"):
        container_console.PVEConsole(ws, username="proxvox@pve").run("pwd")
    ws.send_binary.assert_not_called()


def _completing(ws, *, quiet_timeouts=0, exit_code=0):
    """Feed a run(): optional silent timeouts, then the command's completion."""
    websocket = pytest.importorskip("websocket")

    def replies():
        for _ in range(quiet_timeouts):
            yield websocket.WebSocketTimeoutException()
        kind, count, payload = ws.send_binary.call_args_list[0].args[0].split(b":", 2)
        marker = re.search("__PROXVOX_DONE_[a-f0-9]+__", payload.decode("utf-8"))[0]
        yield b"\r\nok\r\n" + marker.encode() + b":%d\r\n" % exit_code

    def recv():
        item = next(gen)
        if isinstance(item, Exception):
            raise item
        return item

    gen = replies()
    ws.recv.side_effect = recv


def test_a_root_container_shell_is_allowed_after_its_prompt():
    """Sean's 28 Nov ruling: a general shell in any container. Containers open as root."""
    ws = Mock()
    console = container_console.PVEConsole(ws, username="proxvox@pve", prefix=b"root@fedi-sites:~# ")
    _completing(ws)
    assert "ok" in console.run("id -u")
    kind, count, payload = ws.send_binary.call_args_list[0].args[0].split(b":", 2)
    assert kind == b"0" and b"id -u" in payload


def test_a_quiet_command_gets_keepalives_instead_of_failing():
    """A command silent past the socket timeout used to fail at 15 seconds."""
    ws = Mock()
    console = container_console.PVEConsole(ws, username="proxvox@pve", prefix=b"proxvox@pve:~$ ")
    _completing(ws, quiet_timeouts=3)
    assert "ok" in console.run("sleep 70")
    assert [c.args[0] for c in ws.send_binary.call_args_list[1:]] == [b"2", b"2", b"2"]


def test_a_command_past_its_own_limit_is_abandoned(monkeypatch):
    ws = Mock()
    console = container_console.PVEConsole(ws, username="proxvox@pve", prefix=b"proxvox@pve:~$ ")
    _completing(ws, quiet_timeouts=100)
    clock = iter(range(0, 10_000, 30))
    monkeypatch.setattr(container_console.time, "monotonic", lambda: next(clock))
    with pytest.raises(RuntimeError, match="did not finish within 90 seconds"):
        console.run("sleep 999", timeout=90)


def test_console_refuses_a_closed_transport_before_completion():
    ws = Mock()
    ws.recv.return_value = b""
    with pytest.raises(RuntimeError, match="closed before"):
        container_console.PVEConsole(ws, username="proxvox@pve", prefix=b"proxvox@pve:~$ ").run("id -u")


# ===== SNAPSMACK EOF =====
