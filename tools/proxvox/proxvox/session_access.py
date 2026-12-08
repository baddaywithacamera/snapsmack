"""Use the authorization window from the same Windows account.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""
import base64
import hashlib
import json
import threading

from .broker import Refused

MAX_MESSAGE = 12 * 1024 * 1024
IDENTIFY_ONLY = 0x00100000 | 0x00010000  # SECURITY_SQOS_PRESENT | SECURITY_IDENTIFICATION


def run_request(session, request, read_sql):
    if session is None or not session[0].is_authorized():
        raise Refused("An active PROX VOX window is required.")
    if not isinstance(request, dict):
        raise Refused("Expected a JSON request object.")
    client, reader, writer = session
    operation = request.get("operation")
    if operation == "status":
        return {"seconds_remaining": client.seconds_remaining()}
    if operation == "read_sql":
        return read_sql(request["database"], request["sql"], request.get("params", ()))
    if operation == "preview_db_update":
        return client.preview_db_update(request["plan"])
    if operation == "run_db_update":
        return client.run_db_update(request["plan"], request["expected"])
    if operation == "read_file":
        target = request["target"]
        data = reader.read_file(request["path"], vmid=None if target == "host" else target)
        return {"base64": base64.b64encode(data).decode("ascii")}
    if operation == "write_file":
        target, path = request["target"], request["path"]
        data = base64.b64decode(request["base64"], validate=True)
        sha = hashlib.sha256(data).hexdigest()
        grant = client.mint_file_grant(target=target, path=path, sha256=sha)
        return writer.put_file(target, path, data, grant, request["expected"])
    if operation == "shell":
        node = request["node"]
        target = request["target"]
        console = (client.open_host_console(node) if target == "host"
                   else client.open_container_console(node, target))
        try:
            return {"output": client.run_container_command(console, request["command"])}
        finally:
            console.close()
    raise Refused("Unknown PROX VOX operation.")


def _windows_endpoint():
    import ntsecuritycon
    import pywintypes
    import win32api
    import win32security

    token = win32security.OpenProcessToken(win32api.GetCurrentProcess(), win32security.TOKEN_QUERY)
    try:
        user, _ = win32security.GetTokenInformation(token, win32security.TokenUser)
    finally:
        token.Close()
    acl = win32security.ACL()
    acl.AddAccessAllowedAce(win32security.ACL_REVISION, ntsecuritycon.GENERIC_ALL, user)
    security = pywintypes.SECURITY_ATTRIBUTES()
    security.SECURITY_DESCRIPTOR.SetSecurityDescriptorDacl(1, acl, 0)
    return r"\\.\pipe\SnapSmackProxVox-Access-" + win32security.ConvertSidToStringSid(user), security


def _encode(value):
    data = json.dumps(value, ensure_ascii=False, default=str).encode("utf-8")
    if len(data) > MAX_MESSAGE:
        raise Refused("PROX VOX reply exceeds the local channel size limit.")
    return data


def start_local_listener(handler):
    """Start the owner-only listener without exporting live credentials."""
    import pywintypes
    import win32file
    import win32pipe

    name, security = _windows_endpoint()
    pipe = win32pipe.CreateNamedPipe(
        name, win32pipe.PIPE_ACCESS_DUPLEX | 0x00080000,  # FILE_FLAG_FIRST_PIPE_INSTANCE
        win32pipe.PIPE_TYPE_MESSAGE | win32pipe.PIPE_READMODE_MESSAGE | 0x8,  # reject remote clients
        1, 65536, 65536, 1000, security,
    )

    def serve():
        try:
            while True:
                try:
                    win32pipe.ConnectNamedPipe(pipe, None)
                except pywintypes.error as error:
                    if error.winerror != 535:  # already connected
                        raise
                try:
                    status, data = win32file.ReadFile(pipe, MAX_MESSAGE)
                    if status:
                        raise Refused("PROX VOX request exceeds the local channel size limit.")
                    request = json.loads(data)
                    reply = _encode({"ok": True, "data": handler(request)})
                except Refused as error:
                    reply = _encode({"ok": False, "error": str(error)})
                except pywintypes.error:
                    reply = None
                except Exception as error:
                    reply = _encode({"ok": False, "error": type(error).__name__})
                try:
                    if reply is not None:
                        win32file.WriteFile(pipe, reply)
                        win32file.FlushFileBuffers(pipe)
                except pywintypes.error:
                    pass
                finally:
                    try:
                        win32pipe.DisconnectNamedPipe(pipe)
                    except pywintypes.error:
                        pass
        finally:
            pipe.Close()

    threading.Thread(target=serve, daemon=True).start()


def call(request):
    import win32file
    import win32pipe

    name, _ = _windows_endpoint()
    win32pipe.WaitNamedPipe(name, 2000)
    handle = win32file.CreateFile(name, win32file.GENERIC_READ | win32file.GENERIC_WRITE,
                                  0, None, win32file.OPEN_EXISTING, IDENTIFY_ONLY, None)
    try:
        win32pipe.SetNamedPipeHandleState(handle, win32pipe.PIPE_READMODE_MESSAGE, None, None)
        win32file.WriteFile(handle, _encode(request))
        status, data = win32file.ReadFile(handle, MAX_MESSAGE)
        if status:
            raise Refused("Incomplete PROX VOX reply.")
        return json.loads(data)
    finally:
        handle.Close()


if __name__ == "__main__":
    import sys

    try:
        reply = call(json.load(sys.stdin))
    except Exception as error:
        reply = {"ok": False, "error": "Could not reach the local PROX VOX window: " + type(error).__name__}
    print(json.dumps(reply))
    sys.exit(0 if reply["ok"] else 1)


# ===== SNAPSMACK EOF =====
