"""COLD SNAP (Qt shell) — source/pyinstaller launcher.

Same debug-log capture as the Tk shell (coldsnap.py) so a windowed exe never
loses a crash: stdout/stderr go to the shared logs dir before anything heavy
imports. The Tk shell stays untouched and runnable; the exe target switches to
this file only after Sean live-tests the Qt shell.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""

import os
import sys

_BASE = os.path.dirname(sys.executable) if getattr(sys, "frozen", False) \
    else os.path.dirname(os.path.abspath(__file__))
if _BASE not in sys.path:
    sys.path.insert(0, _BASE)

# Headless automation must run before the desktop event loop or log capture.
import os as _cli_os, sys as _cli_sys
if "--cli" in _cli_sys.argv:
    _cli_sys.path.insert(0, _cli_os.path.abspath(_cli_os.path.join(_cli_os.path.dirname(__file__), "..", "_shared")))
    import app_cli as _desktop_cli
    raise SystemExit(_desktop_cli.main(_cli_sys.argv[_cli_sys.argv.index("--cli") + 1:]))
_capture_option = next((option for option in ("--self-check", "--parity-capture")
                        if option in _cli_sys.argv), "")
if _capture_option:
    if _cli_os.name == "nt" and _cli_os.environ.get("SNAPSMACK_PARITY_RUNNER") != "1":
        raise SystemExit("Run Windows parity through parity_run_windows.py.")
    _capture_index = _cli_sys.argv.index(_capture_option)
    if _capture_index + 1 >= len(_cli_sys.argv):
        raise SystemExit(f"{_capture_option} requires an output directory")
    _capture_dir = _cli_sys.argv[_capture_index + 1]
    try:
        import parity_capture as _parity_capture
        if _capture_option == "--self-check":
            try:
                _parity_capture.check_private_self_check_home(_capture_dir)
            except (OSError, ValueError) as _check_error:
                raise SystemExit(str(_check_error)) from None
            _capture_status = _parity_capture.run_self_check(_capture_dir)
        else:
            _capture_status = _parity_capture.run(_capture_dir)
    except Exception:
        from pathlib import Path
        import traceback

        try:
            error_file = Path(_capture_dir) / "capture-error.txt"
            error_file.write_text(traceback.format_exc(), encoding="utf-8")
        except OSError:
            pass
        # An unhandled exception in a frozen windowed build opens a desktop dialog.
        raise SystemExit(1) from None
    raise SystemExit(_capture_status)

from _version import BUILD_VERSION  # noqa: E402


def _setup_log() -> str:
    log_path = os.path.join(_BASE, "coldsnap-qt-debug.log")
    try:
        _sd = os.path.join(_BASE, "..", "_shared")
        if os.path.isdir(_sd) and _sd not in sys.path:
            sys.path.insert(0, _sd)
        import snap_home
        log_path = snap_home.log_path("coldsnap", "qt-debug")
    except Exception:  # noqa: BLE001 — shared home unreachable, log next to exe
        pass
    try:
        lf = open(log_path, "a", encoding="utf-8", buffering=1)
        import datetime
        lf.write(f"\n{'=' * 60}\n  COLD SNAP (Qt) {BUILD_VERSION}  —  "
                 f"{datetime.datetime.now():%Y-%m-%d %H:%M:%S}\n{'=' * 60}\n")
        sys.stdout = lf
        sys.stderr = lf
    except Exception:  # noqa: BLE001 — no log is never a reason not to launch
        pass
    return log_path


LOG_PATH = _setup_log()

from coldsnap_qt.app import main  # noqa: E402

raise SystemExit(main())

# ===== SNAPSMACK EOF =====
