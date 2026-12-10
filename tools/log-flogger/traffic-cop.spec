# -*- mode: python ; coding: utf-8 -*-

import os
from pathlib import Path as _desktop_path
from runpy import run_path as _desktop_run_path

ROOT = os.path.dirname(os.path.abspath(SPEC))
SHARED = os.path.abspath(os.path.join(ROOT, "..", "_shared"))
SUYB = os.path.abspath(os.path.join(ROOT, "..", "smack-up-your-backup"))

_desktop_metadata = _desktop_run_path(str(_desktop_path(SPECPATH).parent / "_build" / "desktop_version.py"))
_desktop_version = _desktop_metadata["read_python_version"](_desktop_path(SPECPATH) / "_version.py", "BUILD_VERSION")

a = Analysis(
    ["app.py"],
    pathex=[ROOT, SHARED, SUYB],
    binaries=[],
    datas=[],
    hiddenimports=[
        "web_log_reader",
        "logflogger.web",
        "logflogger.web_sources",
        "logflogger.web_ui",
        "logflogger.cloudflare",
        "logflogger.site_lookup",
        "PySide6.QtCore",
        "PySide6.QtGui",
        "PySide6.QtWidgets",
    ],
    hookspath=[],
    hooksconfig={},
    runtime_hooks=[],
    excludes=[],
    noarchive=False,
)
pyz = PYZ(a.pure)

exe = EXE(
    pyz,
    a.scripts,
    [],
    exclude_binaries=True,
    version=_desktop_metadata["windows_resource"](_desktop_version, "TRAFFIC COP"),
    name="traffic-cop",
    debug=False,
    bootloader_ignore_signals=False,
    strip=False,
    upx=True,
    console=False,
    disable_windowed_traceback=False,
    argv_emulation=False,
    target_arch=None,
    codesign_identity=None,
    entitlements_file=None,
)

coll = COLLECT(
    exe,
    a.binaries,
    a.datas,
    strip=False,
    upx=True,
    upx_exclude=[],
    name="traffic-cop",
)

_desktop_metadata["write_sidecar"](os.path.join(DISTPATH, "traffic-cop", "traffic-cop.exe"), _desktop_version)

# ===== SNAPSMACK EOF =====
