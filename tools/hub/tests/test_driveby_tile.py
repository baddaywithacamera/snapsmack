"""The DRIVE BY tile in SNAP HQ opens DRIVE BY, and says so when it is missing."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

import os
import sys

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

from PySide6.QtWidgets import QApplication

HUB_DIR = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
SHARED_DIR = os.path.abspath(os.path.join(HUB_DIR, "..", "_shared"))
for p in (HUB_DIR, SHARED_DIR):
    if p not in sys.path:
        sys.path.insert(0, p)

import main as core  # noqa: E402
import qt_main  # noqa: E402


@pytest.fixture(autouse=True)
def _sandbox_home(tmp_path, monkeypatch):
    sandbox = tmp_path / "snapsmack_home"
    sandbox.mkdir(parents=True, exist_ok=True)
    monkeypatch.setenv("SNAPSMACK_HOME", str(sandbox))


@pytest.mark.parametrize("installed", [True, False])
def test_driveby_tile_opens_driveby(tmp_path, monkeypatch, installed):
    app = QApplication.instance() or QApplication([])
    called = []
    monkeypatch.setattr(core, "_launch", lambda path, **kw: (called.append(path), (True, ""))[1])

    name, description, paths = next(r for r in core.ROSTER if r[0] == "DRIVE BY")
    assert [os.path.relpath(p, core._R) for p in paths] == [os.path.join("driveby", "driveby.exe")]
    exe = tmp_path / "driveby.exe"   # never the owner's own copy
    if installed:
        exe.write_bytes(b"MZ")
    card = qt_main.ToolCard(name, description, [str(exe)])
    assert card.icon_path and os.path.isfile(card.icon_path)
    assert card.launch.text() == ("OPEN" if installed else "MISSING")
    assert card.launch.isEnabled() is installed

    card.launch.click()
    app.processEvents()
    assert called == ([str(exe)] if installed else [])

# ===== SNAPSMACK EOF =====
