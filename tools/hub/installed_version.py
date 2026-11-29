"""Read a desktop build's version without starting it.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import ast
import ctypes
import os
from pathlib import Path
import re
from ctypes import wintypes


def _version(value):
    if not isinstance(value, str):
        return None
    value = value.strip()
    if len(value) > 64:
        return None
    match = re.fullmatch(r"([0-9]+(?:\.[0-9]+){1,3})(?:[-+][0-9A-Za-z.-]+)?", value)
    if match and any(int(part) for part in match[1].split(".")):
        return value
    return None


def _executable_version(path):
    if os.name != "nt":
        return None
    api = ctypes.WinDLL("version", use_last_error=True)
    size_of = api.GetFileVersionInfoSizeW
    size_of.argtypes = [wintypes.LPCWSTR, ctypes.POINTER(wintypes.DWORD)]
    size_of.restype = wintypes.DWORD
    size = size_of(str(path), None)
    if not size:
        return None
    info = ctypes.create_string_buffer(size)
    read = api.GetFileVersionInfoW
    read.argtypes = [wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD, wintypes.LPVOID]
    read.restype = wintypes.BOOL
    if not read(str(path), 0, size, info):
        return None
    query = api.VerQueryValueW
    query.argtypes = [wintypes.LPCVOID, wintypes.LPCWSTR, ctypes.POINTER(wintypes.LPVOID),
                      ctypes.POINTER(wintypes.UINT)]
    query.restype = wintypes.BOOL
    pointer, length = wintypes.LPVOID(), wintypes.UINT()
    if query(info, r"\VarFileInfo\Translation", ctypes.byref(pointer), ctypes.byref(length)):
        words = (wintypes.WORD * (length.value // 2)).from_address(pointer.value)
        tables = [f"{lang:04x}{code:04x}" for lang, code in zip(words[::2], words[1::2])]
        for key in ("ProductVersion", "FileVersion"):
            for table in tables:
                if query(info, fr"\StringFileInfo\{table}\{key}", ctypes.byref(pointer),
                         ctypes.byref(length)) and length.value:
                    value = _version(ctypes.wstring_at(pointer, length.value).rstrip("\0"))
                    if value:
                        return value
    if query(info, "\\", ctypes.byref(pointer), ctypes.byref(length)) and length.value >= 24:
        fixed = (wintypes.DWORD * 6).from_address(pointer.value)
        if fixed[0] == 0xFEEF04BD:
            for high, low in ((fixed[4], fixed[5]), (fixed[2], fixed[3])):
                parts = [high >> 16, high & 0xffff, low >> 16, low & 0xffff]
                if not parts[-1]:
                    parts.pop()
                value = _version(".".join(map(str, parts)))
                if value:
                    return value
    return None


def _version_file(path):
    try:
        with path.open(encoding="utf-8-sig") as source:
            data = source.read(65537)
        if len(data) > 65536:
            return None
        if path.suffix == ".txt":
            return _version(data)
        for node in ast.parse(data).body:
            if isinstance(node, ast.Assign) and isinstance(node.value, ast.Constant):
                for target in node.targets:
                    if isinstance(target, ast.Name) and target.id in {"BUILD_VERSION", "__version__"}:
                        value = _version(node.value.value)
                        if value:
                            return value
    except (OSError, UnicodeError, SyntaxError):
        return None
    return None


def installed_version(executable):
    path = Path(executable)
    if not path.is_file():
        return None
    version = _executable_version(path)
    if version:
        return version
    for file in (path.parent / "version.txt", path.parent / "_version.py",
                 path.parent / "_internal" / "_version.py"):
        version = _version_file(file)
        if version:
            return version
    return None


# ===== SNAPSMACK EOF =====
