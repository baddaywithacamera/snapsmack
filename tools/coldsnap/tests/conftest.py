"""Keep each COLD SNAP pytest run's scratch in its own build directory.

The system temporary directory is unavailable in some test environments.
Allocate a fresh path for each run and register it for pytest teardown so it
is cleaned on a pass, failure, or collection error. Callers that supply
--basetemp remain responsible for that directory.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
import sys
import tempfile

import pytest

@pytest.fixture(autouse=True)
def _sandbox_snapsmack_home(tmp_path, monkeypatch):
    sandbox = tmp_path / "snapsmack_home"
    sandbox.mkdir(parents=True, exist_ok=True)
    monkeypatch.setenv("SNAPSMACK_HOME", str(sandbox))


def pytest_configure(config):
    here = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    if sys.platform == "win32":
        # The tests construct widgets directly and bypass the app's graphics setup.
        if here not in sys.path:
            sys.path.insert(0, here)
        from coldsnap_qt.app import configure_windows_graphics

        configure_windows_graphics()
    if not config.option.basetemp:
        build = os.path.join(here, "build", "_pytest_tmp")
        os.makedirs(build, exist_ok=True)
        run_dir = tempfile.TemporaryDirectory(prefix="pytest-", dir=build)
        config.add_cleanup(run_dir.cleanup)
        scratch = os.path.join(run_dir.name, "session")
        config.option.basetemp = scratch
    # Otherwise a test run changes the zoom, trays and drafts list of the COLD SNAP you use.
    shared = os.path.join(os.path.dirname(here), "_shared")
    if shared not in sys.path:
        sys.path.append(shared)
    try:
        import PySide6  # noqa: F401
    except ImportError:
        return
    import snap_private_settings

    folder = tempfile.TemporaryDirectory(prefix="snap-test-settings-", ignore_cleanup_errors=True)
    config.add_cleanup(folder.cleanup)
    snap_private_settings.use_folder(folder.name)

# ===== SNAPSMACK EOF =====
