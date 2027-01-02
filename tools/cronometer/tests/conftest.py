"""Private settings, no network, and scratch that is cleaned up after a pass.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
import shutil
import sys

import pytest

_TOOL = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
for _folder in (_TOOL, os.path.join(os.path.dirname(_TOOL), "_shared")):
    if _folder not in sys.path:
        sys.path.insert(0, _folder)
_OURS = []


@pytest.fixture(autouse=True)
def _private(tmp_path, monkeypatch):
    home = tmp_path / "snapsmack_home"
    home.mkdir()
    monkeypatch.setenv("SNAPSMACK_HOME", str(home))
    import config
    import heartbeat_client
    monkeypatch.setattr(config, "_config_path", lambda: str(tmp_path / "cronometer.ini"))

    def refuse(*_a, **_k):
        raise AssertionError("a test reached for the network")

    monkeypatch.setattr(heartbeat_client.requests, "get", refuse)


def pytest_configure(config):
    if not config.option.basetemp:
        scratch = os.path.join(_TOOL, "build", "_pytest_tmp")
        os.makedirs(scratch, exist_ok=True)
        config.option.basetemp = scratch
        _OURS.append(scratch)


def pytest_sessionfinish(session, exitstatus):
    if int(exitstatus) != 0:
        return
    for scratch in _OURS:
        shutil.rmtree(scratch, ignore_errors=True)

# ===== SNAPSMACK EOF =====
