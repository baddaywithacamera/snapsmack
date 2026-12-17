"""PROX VOX executor records: secrets blanked, and an off-box copy. (SS-1615)

Sean's rulings this module carries out:
  - 28 Nov: every command is logged, with secret values blanked.
  - audit.py: "logs go off-host, append-only, to the radio-station PC" and
    "if the radio box is down, buffer locally and flush later, never drop".
  - PM 17465 rule 4: logging is a record, never a gate. A share that is down
    costs disk on this machine, never the command Sean asked for.

THE APPEND-ONLY PROPERTY BELONGS TO THE SHARE, NOT TO THIS FILE. This code only
ever opens the off-box file to append. What stops anything on the network from
rewriting it is the share's own permission on the radio PC ("append data"
only, no delete, no modify). If that share has not been created, the off-box
copy is NOT in place, and status() says so in words rather than letting a
working local log stand in for it.

The share's folder is read from the PROXVOX_AUDIT_SHARE environment variable,
or from the first line of audit-share.txt beside the PROX VOX install.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import json
import os
import re

OFFBOX_FILE_NAME = "proxvox-audit.jsonl"
SHARE_SETTING_FILE = "audit-share.txt"

# A COPY of _SECRET_PATTERNS in server/proxvox_writer.py, which installs on the
# host as one standalone file and cannot import this. tests/test_proxvox_executor
# checks the two copies blank the same corpus identically, so they cannot drift.
_SECRET_PATTERNS = (
    (re.compile(r"(?i)(--password[= ])(\S+)"), r"\1(blanked)"),
    (re.compile(r"(?i)\b((?:MYSQL_PWD|PGPASSWORD|PASSWORD|PASSWD|SECRET|TOKEN|API_KEY)=)(\S+)"), r"\1(blanked)"),
    (re.compile(r"(?i)(identified\s+by\s+)('[^']*'|\"[^\"]*\"|\S+)"), r"\1(blanked)"),
    (re.compile(r"(?i)(authorization:\s*(?:bearer|basic)\s+)(\S+)"), r"\1(blanked)"),
    (re.compile(r"(?i)(--(?:token|api-key|secret)[= ])(\S+)"), r"\1(blanked)"),
    (re.compile(r"(?i)(://[^/\s:@]+:)([^@\s/]+)(@)"), r"\1(blanked)\3"),
)
_MYSQL_CLIENT = re.compile(r"\b(mysql|mysqldump|mariadb|mariadb-dump|mysqladmin|mariadb-admin)\b[^;&|]*")
_MYSQL_SHORT_PASSWORD = re.compile(r"(\s-p)(?!\s)(\S+)")


def blank_secrets(text):
    text = str(text or "")
    for pattern, replacement in _SECRET_PATTERNS:
        text = pattern.sub(replacement, text)
    return _MYSQL_CLIENT.sub(
        lambda m: _MYSQL_SHORT_PASSWORD.sub(r"\1(blanked)", m.group(0)), text)


def configured_share(install_dir):
    """The off-box folder, or '' when none is configured."""
    value = os.environ.get("PROXVOX_AUDIT_SHARE", "").strip()
    if value:
        return value
    try:
        with open(os.path.join(str(install_dir), SHARE_SETTING_FILE), encoding="utf-8") as fh:
            return fh.readline().strip()
    except OSError:
        return ""


class OffboxSink:
    """Appends records to the share. Returns True only when all are on it."""

    def __init__(self, share_dir):
        self.share_dir = str(share_dir or "")

    @property
    def path(self):
        return os.path.join(self.share_dir, OFFBOX_FILE_NAME) if self.share_dir else ""

    def __call__(self, records):
        if not self.share_dir:
            return False
        data = "".join(json.dumps(r, sort_keys=True, separators=(",", ":")) + "\n"
                       for r in records)
        # Append only: this code never truncates, seeks or rewrites the
        # off-box file. A failure here leaves the local buffer untouched
        # (AuditBuffer.flush_to), so the records are retried, never lost.
        _append_only(self.path, data.encode("utf-8"))
        return True


def _append_only(path, data):
    """Append bytes asking for APPEND access and nothing more.

    MEASURED, NOT ASSUMED (PM 17711): on a folder whose permission is
    append-only, Python's open(path, "a") is refused, because it asks Windows
    for full write access. The first record landed (creating the file) and the
    second was refused -- the share would have taken one record and then
    queued everything locally for ever. So on Windows the file is opened with
    FILE_APPEND_DATA only, which is exactly what an append-only share grants.
    """
    if os.name != "nt":
        with open(path, "ab") as fh:
            fh.write(data)
            fh.flush()
            os.fsync(fh.fileno())
        return
    import ctypes
    from ctypes import wintypes
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel32.CreateFileW.restype = wintypes.HANDLE
    kernel32.CreateFileW.argtypes = [wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD,
                                     wintypes.LPVOID, wintypes.DWORD, wintypes.DWORD,
                                     wintypes.HANDLE]
    kernel32.WriteFile.argtypes = [wintypes.HANDLE, wintypes.LPCVOID, wintypes.DWORD,
                                   ctypes.POINTER(wintypes.DWORD), wintypes.LPVOID]
    kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
    FILE_APPEND_DATA, SYNCHRONIZE = 0x0004, 0x00100000
    FILE_SHARE_READ, OPEN_ALWAYS = 0x1, 4
    FILE_ATTRIBUTE_NORMAL, FILE_FLAG_WRITE_THROUGH = 0x80, 0x80000000
    handle = kernel32.CreateFileW(str(path), FILE_APPEND_DATA | SYNCHRONIZE, FILE_SHARE_READ,
                                  None, OPEN_ALWAYS, FILE_ATTRIBUTE_NORMAL | FILE_FLAG_WRITE_THROUGH,
                                  None)
    if handle in (None, wintypes.HANDLE(-1).value):
        raise ctypes.WinError(ctypes.get_last_error())
    try:
        written = wintypes.DWORD(0)
        # WRITE-THROUGH stands in for fsync: FlushFileBuffers needs write
        # access the share deliberately does not grant.
        if not kernel32.WriteFile(handle, data, len(data), ctypes.byref(written), None):
            raise ctypes.WinError(ctypes.get_last_error())
        if written.value != len(data):
            raise OSError("only %d of %d bytes reached the share" % (written.value, len(data)))
    finally:
        kernel32.CloseHandle(handle)


def flush_offbox(audit, install_dir):
    """Push the local buffer off the box. Never raises; returns a plain status."""
    share = configured_share(install_dir)
    if not share:
        return {"offbox": "NOT CONFIGURED", "pending": audit.unflushed()}
    sent = audit.flush_to(OffboxSink(share))
    pending = audit.unflushed()
    return {"offbox": "OK" if pending == 0 else "PENDING", "sent": sent,
            "pending": pending, "share": share}

# ===== SNAPSMACK EOF =====
