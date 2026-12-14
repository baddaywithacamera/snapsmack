# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT YOUR PACKAGE (PTP) — OS Keyring Reader (SS-1523).

Reads signing keys from the OS keyring (Windows Credential Manager / DPAPI first;
Linux Secret Service interface prepared for the Linux port). Never stores
production keys in plaintext files and never generates production keys.
"""

from __future__ import annotations

import ctypes
import os
import shutil
import subprocess
from abc import ABC, abstractmethod
from ctypes import wintypes
from typing import Dict, Optional


_TARGET_PREFIX = "SnapSmack.PTP:"
_CRED_TYPE_GENERIC = 1
_CRED_PERSIST_LOCAL_MACHINE = 2


class KeyringBackend(ABC):
    """Abstract OS keyring interface for PROTECT YOUR PACKAGE."""

    @abstractmethod
    def available(self) -> bool:
        """True when this OS keyring backend is supported on the current host."""

    @abstractmethod
    def get_secret(self, key_id: str) -> Optional[str]:
        """Read a hex/utf-8 key string for key_id, or None if not present."""

    @abstractmethod
    def set_secret(self, key_id: str, secret: str) -> bool:
        """Store a secret in the OS keyring (used in tests or operator setup)."""

    @abstractmethod
    def delete_secret(self, key_id: str) -> bool:
        """Delete a secret from the OS keyring."""


if os.name == "nt":
    class _FILETIME(ctypes.Structure):
        _fields_ = [("dwLowDateTime", wintypes.DWORD), ("dwHighDateTime", wintypes.DWORD)]

    class _CREDENTIALW(ctypes.Structure):
        _fields_ = [
            ("Flags", wintypes.DWORD),
            ("Type", wintypes.DWORD),
            ("TargetName", wintypes.LPWSTR),
            ("Comment", wintypes.LPWSTR),
            ("LastWritten", _FILETIME),
            ("CredentialBlobSize", wintypes.DWORD),
            ("CredentialBlob", ctypes.POINTER(ctypes.c_ubyte)),
            ("Persist", wintypes.DWORD),
            ("AttributeCount", wintypes.DWORD),
            ("Attributes", ctypes.c_void_p),
            ("TargetAlias", wintypes.LPWSTR),
            ("UserName", wintypes.LPWSTR),
        ]


class WindowsCredentialKeyring(KeyringBackend):
    """Windows Credential Manager (advapi32 CredReadW/CredWriteW) backend."""

    def available(self) -> bool:
        return os.name == "nt"

    @staticmethod
    def _target(key_id: str) -> str:
        return f"{_TARGET_PREFIX}{key_id}"

    def get_secret(self, key_id: str) -> Optional[str]:
        if not self.available() or not key_id:
            return None
        result = ctypes.POINTER(_CREDENTIALW)()
        if not ctypes.windll.advapi32.CredReadW(
            self._target(key_id), _CRED_TYPE_GENERIC, 0, ctypes.byref(result)
        ):
            return None
        try:
            cred = result.contents
            return ctypes.string_at(cred.CredentialBlob, cred.CredentialBlobSize).decode("utf-8")
        except Exception:
            return None
        finally:
            ctypes.windll.advapi32.CredFree(result)

    def set_secret(self, key_id: str, secret: str) -> bool:
        if not self.available() or not key_id or not secret:
            return False
        raw = secret.encode("utf-8")
        blob = (ctypes.c_ubyte * len(raw)).from_buffer_copy(raw)
        cred = _CREDENTIALW(
            Type=_CRED_TYPE_GENERIC,
            TargetName=self._target(key_id),
            CredentialBlobSize=len(raw),
            CredentialBlob=blob,
            Persist=_CRED_PERSIST_LOCAL_MACHINE,
            UserName="SnapSmack PROTECT YOUR PACKAGE",
        )
        return bool(ctypes.windll.advapi32.CredWriteW(ctypes.byref(cred), 0))

    def delete_secret(self, key_id: str) -> bool:
        if not self.available() or not key_id:
            return False
        return bool(
            ctypes.windll.advapi32.CredDeleteW(self._target(key_id), _CRED_TYPE_GENERIC, 0)
        )


class LinuxSecretServiceKeyring(KeyringBackend):
    """Linux Secret Service (libsecret / secret-tool) backend for the Linux port."""

    def available(self) -> bool:
        return os.name != "nt" and shutil.which("secret-tool") is not None

    def get_secret(self, key_id: str) -> Optional[str]:
        if not self.available() or not key_id:
            return None
        proc = subprocess.run(
            ["secret-tool", "lookup", "service", "snapsmack-ptp", "key_id", key_id],
            capture_output=True, text=True, check=False,
        )
        if proc.returncode != 0:
            return None
        val = proc.stdout.strip()
        return val if val else None

    def set_secret(self, key_id: str, secret: str) -> bool:
        if not self.available() or not key_id or not secret:
            return False
        proc = subprocess.run(
            [
                "secret-tool", "store",
                "--label", f"SnapSmack PTP ({key_id})",
                "service", "snapsmack-ptp",
                "key_id", key_id,
            ],
            input=secret, capture_output=True, text=True, check=False,
        )
        return proc.returncode == 0

    def delete_secret(self, key_id: str) -> bool:
        if not self.available() or not key_id:
            return False
        proc = subprocess.run(
            ["secret-tool", "clear", "service", "snapsmack-ptp", "key_id", key_id],
            capture_output=True, text=True, check=False,
        )
        return proc.returncode == 0


class EphemeralTestKeyring(KeyringBackend):
    """In-memory-only keyring for unit tests (never persisted to disk)."""

    def __init__(self) -> None:
        self._store: Dict[str, str] = {}

    def available(self) -> bool:
        return True

    def get_secret(self, key_id: str) -> Optional[str]:
        return self._store.get(key_id)

    def set_secret(self, key_id: str, secret: str) -> bool:
        self._store[key_id] = secret
        return True

    def delete_secret(self, key_id: str) -> bool:
        return self._store.pop(key_id, None) is not None


def default_keyring() -> KeyringBackend:
    """Return the platform OS keyring backend (Windows first, Linux second)."""
    if os.name == "nt":
        return WindowsCredentialKeyring()
    return LinuxSecretServiceKeyring()
# ===== SNAPSMACK EOF =====
