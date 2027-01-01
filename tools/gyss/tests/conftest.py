"""Sandbox SNAPSMACK_HOME to a temp directory for every GYSS test."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

import pytest


@pytest.fixture(autouse=True)
def _sandbox_snapsmack_home(tmp_path, monkeypatch):
    sandbox = tmp_path / "snapsmack_home"
    sandbox.mkdir(parents=True, exist_ok=True)
    monkeypatch.setenv("SNAPSMACK_HOME", str(sandbox))

import os
from pathlib import Path
import sys

# ── Keep pytest's scratch inside this tool's build area (SS-1116) ──────────
# Same hooks as tools/hub/tests/conftest.py: the default basetemp under
# %LOCALAPPDATA%\Temp is refused in the agents' sandbox, which makes every
# tmp_path test error at setup. A clean session deletes its own scratch.
import shutil as _shutil

_OURS = []


def pytest_configure(config):
    if not config.option.basetemp:
        here = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
        scratch = os.path.join(here, "build", "_pytest_tmp")
        os.makedirs(scratch, exist_ok=True)
        config.option.basetemp = scratch
        _OURS.append(scratch)

    sys.path.append(str(Path(__file__).resolve().parents[2] / "_shared"))
    from snap_private_settings import use_pytest_folder

    use_pytest_folder(config)


def pytest_sessionfinish(session, exitstatus):
    if int(exitstatus) != 0:
        return
    for scratch in _OURS:
        _shutil.rmtree(scratch, ignore_errors=True)

# ===== SNAPSMACK EOF =====
