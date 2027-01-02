"""Keep each Hub pytest run's scratch in a separate build directory.

Some test environments cannot use the system temporary directory. Pytest
teardown removes its own directory even when a test or collection fails.
Callers that supply --basetemp remain responsible for that directory.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import logging
import os
from pathlib import Path
import tempfile
import sys

import pytest

# The same sandbox smack-up-your-backup's conftest gives its tests. snap_home
# refuses the real C:\snapsmack profile inside a test run, so a hub test that
# reaches it without setting SNAPSMACK_HOME itself fails instead of writing
# there. Before SS-2135 no hub test ran under pytest at all, so nothing showed
# that the raw-preview, high-bit and library-scan tests relied on it being set.
# The folder is made beside each test's tmp_path, not inside it: the library
# scan test checks that nothing in its tmp_path changes.
@pytest.fixture(autouse=True)
def _sandbox_snapsmack_home(tmp_path_factory, monkeypatch):
    sandbox = tmp_path_factory.mktemp("snapsmack_home")
    monkeypatch.setenv("SNAPSMACK_HOME", str(sandbox))
    # A new library window opens the Pictures folder. Without this, every test
    # that made one listed and decoded the photographs of whoever ran it.
    try:
        from PySide6.QtCore import QStandardPaths
    except ImportError:
        return
    pictures = sandbox / "Pictures"
    pictures.mkdir()
    real = QStandardPaths.writableLocation
    monkeypatch.setattr(
        QStandardPaths, "writableLocation",
        lambda kind: str(pictures) if kind == QStandardPaths.PicturesLocation else real(kind))


def _clean_scratch(scratch):
    root = Path(scratch.name).resolve()
    # Windows keeps a log file locked until its handler closes. Leave unrelated
    # pytest and application handlers alone, including caller-owned logs.
    for logger in [logging.root, *logging.root.manager.loggerDict.values()]:
        if not isinstance(logger, logging.Logger):
            continue
        for handler in logger.handlers[:]:
            if isinstance(handler, logging.FileHandler) and Path(handler.baseFilename).resolve().is_relative_to(root):
                logger.removeHandler(handler)
                handler.close()
    scratch.cleanup()


def pytest_configure(config):
    if not config.option.basetemp:
        here = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
        build = os.path.join(here, "build", "_pytest_tmp")
        os.makedirs(build, exist_ok=True)
        run_dir = tempfile.TemporaryDirectory(prefix="pytest-", dir=build)
        config.add_cleanup(lambda: _clean_scratch(run_dir))
        scratch = os.path.join(run_dir.name, "session")
        config.option.basetemp = scratch

    sys.path.append(str(Path(__file__).resolve().parents[2] / "_shared"))
    from snap_private_settings import use_pytest_folder

    use_pytest_folder(config)

# ===== SNAPSMACK EOF =====
