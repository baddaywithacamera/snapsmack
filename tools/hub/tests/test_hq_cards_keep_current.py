"""A build installed while SNAP HQ is open shows when you return to it (SS-1682).

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
import pathlib
import sys

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
HUB = pathlib.Path(__file__).resolve().parents[1]
for folder in (HUB, HUB.parent / "_shared"):
    if str(folder) not in sys.path:
        sys.path.insert(0, str(folder))

COMMIT = "1" * 40


@pytest.fixture
def hq(tmp_path, monkeypatch):
    """The real window with two pretend tools, private records and no check-in."""
    for name in ("APPDATA", "SNAPSMACK_HOME"):
        (tmp_path / name).mkdir()
        monkeypatch.setenv(name, str(tmp_path / name))
    from PySide6.QtCore import QSettings
    from PySide6.QtWidgets import QApplication
    import main as core
    import pending_builds
    import qt_main

    app = QApplication.instance() or QApplication([])
    exes = {slot: tmp_path / "tools" / slot / f"{slot}.exe" for slot in ("sybu", "suyb")}
    for exe in exes.values():
        exe.parent.mkdir(parents=True)
    exes["sybu"].write_bytes(b"first")
    monkeypatch.setattr(core, "_tool_launch_paths", lambda: {k: str(v) for k, v in exes.items()})
    monkeypatch.setattr(core, "LAUNCH_SECTIONS", [("TOOLS", [
        ("SMACK YOUR BATCH UP", "Batch posting", [str(exes["sybu"])]),
        ("SMACK UP YOUR BACKUP", "Backups", [str(exes["suyb"])])])])
    monkeypatch.setattr(qt_main, "QSettings",
                        lambda *a: QSettings(str(tmp_path / "hq.ini"), QSettings.IniFormat))
    monkeypatch.setattr(qt_main.Window, "_check_in_device", lambda self: None)
    monkeypatch.setattr(qt_main.Window, "_setup_tray", lambda self: None)
    builds = core._pending_builds()
    builds.record_installed("sybu", "0.1.0", COMMIT)
    started, read = [], []
    monkeypatch.setattr(core, "_launch", lambda *a, **k: started.append(a) or (True, ""))
    digest = pending_builds._digest
    monkeypatch.setattr(pending_builds, "_digest", lambda path: read.append(pathlib.Path(path).name) or digest(path))
    window = qt_main.Window()
    other = qt_main.QWidget()

    def come_back():
        for shown in (other, window):
            shown.show()
            shown.activateWindow()
            app.processEvents()
        assert window.isActiveWindow()
        return [card.sub.text() for card in window.launch_sections[0].cards]

    come_back()
    read.clear()
    yield core, builds, exes, window.launch_sections[0].cards, come_back, read, started
    window.close(), other.close()
    window.deleteLater(), other.deleteLater()
    app.processEvents()


def test_a_new_build_shows_in_the_same_open_window(hq):
    core, builds, exes, (sybu, suyb), come_back, read, started = hq
    assert "0.1.0" in come_back()[0] and suyb.launch.text() == "MISSING"
    exes["sybu"].write_bytes(b"second build")
    builds.record_installed("sybu", "0.2.0", COMMIT)
    exes["suyb"].write_bytes(b"new tool")
    builds.record_installed("suyb", "0.5.0", COMMIT)
    texts = come_back()
    assert "0.2.0" in texts[0] and "0.1.0" not in texts[0] and "0.5.0" in texts[1]
    assert suyb.launch.text() == "OPEN" and suyb.launch.isEnabled()
    exes["suyb"].unlink()
    assert "not installed" in come_back()[1] and suyb.launch.text() == "MISSING"
    assert started == [], "looking must not start a tool"
    assert not os.path.exists(core._exe_ledger_path()), "looking must not touch the security pins"


def test_nothing_is_read_again_when_nothing_changed(hq):
    core, builds, exes, cards, come_back, read, started = hq
    come_back(), come_back()
    assert read == []
    exes["sybu"].write_bytes(b"not recorded yet")
    assert "unknown build" in come_back()[0]
    assert set(read) == {"sybu.exe"}
    read.clear()
    come_back()
    assert read == [], "an unknown build is not read again each time either"
    builds.add_to_catalog(dict(tool="sybu", version="0.3.0", commit=COMMIT,
                               sha256=core._sha256_file(exes["sybu"])))
    assert "0.3.0" in come_back()[0]


def test_a_waiting_build_shows_and_a_bad_record_is_tried_again(hq, tmp_path):
    core, builds, exes, cards, come_back, read, started = hq
    new = tmp_path / "reviewed.exe"
    new.write_bytes(b"reviewed")
    builds.stage("sybu", new, "0.4.0", COMMIT, core._sha256_file(new))
    assert "0.4.0 ready" in come_back()[0]
    record = builds.state_dir / "sybu" / "installed.json"
    good = record.read_bytes()
    record.write_text("{")
    assert "build record unavailable" in come_back()[0]
    record.write_bytes(good)
    assert "0.1.0" in come_back()[0]

# ===== SNAPSMACK EOF =====
