"""Run an app's existing Windows PyInstaller recipe on Linux, unedited.

    python run_spec.py SPEC --distpath DIR --workpath DIR

One recipe per app is the point: what gets bundled is decided in one place. This
driver supplies the four differences Linux needs and nothing else.
  * Windows version resources do not exist here, so their classes are inert.
  * Every app gets rt_snapsmack_home.py as its first startup step, and the system
    keyring backend (the Linux counterpart of Windows protected storage).
  * A one-file recipe is collected as a folder; build-appimage.sh makes the
    single file, and can then leave out libraries the machine must supply.
  * SNAP HQ's recipe names the Windows interpreter's tcl folder. PyInstaller's own
    hook finds Tcl/Tk here, so those two entries are dropped.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
import sys
import types

from PyInstaller import __main__ as pyinstaller
from PyInstaller.building import build_main

HOOK = os.path.join(os.path.dirname(os.path.abspath(__file__)), "rt_snapsmack_home.py")
KEYRING = ["keyring", "keyring.backends.SecretService", "secretstorage"]


class _Inert:
    def __init__(self, *args, **kwargs):
        self.kids = []


def _inert_versioninfo():
    module = types.ModuleType("PyInstaller.utils.win32.versioninfo")
    for name in ("VSVersionInfo", "FixedFileInfo", "StringFileInfo", "StringTable",
                 "StringStruct", "VarFileInfo", "VarStruct"):
        setattr(module, name, _Inert)
    sys.modules[module.__name__] = module


_Analysis, _EXE, _COLLECT = build_main.Analysis, build_main.EXE, build_main.COLLECT


def analysis(*args, **kwargs):
    kwargs["runtime_hooks"] = [HOOK] + list(kwargs.get("runtime_hooks") or [])
    kwargs["hiddenimports"] = list(kwargs.get("hiddenimports") or []) + KEYRING
    windows_tcl = os.path.join(sys.base_prefix, "tcl") + os.sep
    kwargs["datas"] = [entry for entry in (kwargs.get("datas") or [])
                       if not str(entry[0]).startswith(windows_tcl)]
    return _Analysis(*args, **kwargs)


def exe(*args, **kwargs):
    for windows_only in ("version", "icon"):
        kwargs.pop(windows_only, None)
    if kwargs.get("exclude_binaries"):
        return _EXE(*args, **kwargs)
    payload, program = [], []
    for part in args:
        entries = part if isinstance(part, (list, tuple)) else []
        kinds = {entry[2] for entry in entries}
        (payload if kinds & {"BINARY", "EXTENSION", "DATA"} else program).append(part)
    built = _EXE(*program, exclude_binaries=True, **kwargs)
    folder = _COLLECT(built, *payload, strip=False, upx=False, name=kwargs["name"])
    built.name = os.path.join(folder.name, os.path.basename(built.name))
    return built


if __name__ == "__main__":
    _inert_versioninfo()
    build_main.Analysis, build_main.EXE = analysis, exe
    pyinstaller.run(["--noconfirm", "--clean", "--log-level", "WARN"] + sys.argv[1:])

# ===== SNAPSMACK EOF =====
