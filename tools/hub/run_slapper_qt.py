"""Launch the SNAP SLAPPER Qt editor (Phase 1).

Run from anywhere:  python tools/hub/run_slapper_qt.py  [optional image path]

This adds tools/hub to the import path so the Qt shell can reuse the existing
``editor_engine`` unchanged, then starts the app.
"""

import os
import sys

HUB_DIR = os.path.dirname(os.path.abspath(__file__))
SHARED_DIR = os.path.join(os.path.dirname(HUB_DIR), "_shared")
for _path in (HUB_DIR, SHARED_DIR):
    if os.path.isdir(_path) and _path not in sys.path:
        sys.path.insert(0, _path)

if "--highbit-decode-worker" in sys.argv:
    from highbit_decode_worker import main as _worker_main
    _index = sys.argv.index("--highbit-decode-worker")
    try:
        _worker_status = _worker_main([sys.argv[0]] + sys.argv[_index + 1:])
    except Exception:
        # Windowed PyInstaller executables otherwise display a blocking crash
        # dialog for deliberately rejected hostile input. The parent reports a
        # bounded error from the non-zero status; the worker must simply die.
        _worker_status = 2
    raise SystemExit(_worker_status)

if "--blog-copy-worker" in sys.argv:
    from blog_copy_worker import main as _blog_copy_worker_main
    _index = sys.argv.index("--blog-copy-worker")
    try:
        _worker_status = _blog_copy_worker_main(
            [sys.argv[0]] + sys.argv[_index + 1:])
    except Exception:
        _worker_status = 2
    raise SystemExit(_worker_status)

if "--gpu-extra-check" in sys.argv:
    from gpu_extra import check_main as _gpu_check_main
    raise SystemExit(_gpu_check_main(
        sys.argv[sys.argv.index("--gpu-extra-check") + 1]))

# Headless automation must run before the desktop event loop or log capture.
import os as _cli_os, sys as _cli_sys
if "--cli" in _cli_sys.argv:
    _cli_sys.path.insert(0, _cli_os.path.abspath(_cli_os.path.join(_cli_os.path.dirname(__file__), "..", "_shared")))
    import app_cli as _desktop_cli
    raise SystemExit(_desktop_cli.main(_cli_sys.argv[_cli_sys.argv.index("--cli") + 1:]))

from slapper_qt.app import main  # noqa: E402 — path must be set first

if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
