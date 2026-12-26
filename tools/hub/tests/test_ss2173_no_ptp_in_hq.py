"""PROTECT YOUR PACKAGE never appears in SNAP HQ (SS-2173).

Sean, 26 Dec 2026: the release packager is "NEVER supposed to appear" in
SNAP HQ. It arrived as a tile on 6 Dec (070ec9dfb, SS-1523) and was renamed
on 13 Dec (5ab225015). PTP itself is untouched; only HQ stops listing it.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

import os
import sys

HUB = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
for p in (HUB, os.path.join(HUB, "..", "_shared")):
    if p not in sys.path:
        sys.path.insert(0, p)
os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")


def _is_ptp(text):
    text = str(text).lower()
    return "protect" in text and "package" in text or "protect-the-package" in text or "ptp.exe" in text


def test_no_roster_lists_the_release_packager():
    import main as core
    rows = core.ROSTER + core.MIGRATION_ROSTER
    for name, description, paths in rows:
        assert not _is_ptp(name), name
        assert not any(_is_ptp(path) for path in paths), paths
    assert not any(_is_ptp(slot) or _is_ptp(path) for slot, path in core._tool_launch_paths().items())


def test_no_icon_mapping_for_it():
    import main as core
    assert not any(_is_ptp(name) for name in core.TOOL_ICON_FILES)
    assert not any(_is_ptp(name) for name in getattr(core, "TOOL_IMAGE_FILES", {}))


def test_the_hq_window_shows_no_such_tile(monkeypatch):
    from PySide6.QtCore import QSettings
    from PySide6.QtWidgets import QApplication, QLabel
    import qt_main
    app = QApplication.instance() or QApplication([])
    monkeypatch.setattr(qt_main, "QSettings", lambda *a, **k: QSettings("SnapSmack", "SNAP HQ SS-2173 Test"))
    monkeypatch.setattr(qt_main.snap_device_auth, "decision",
                        lambda *a, **k: {"status": "restricted", "authorized": False})
    window = qt_main.Window()
    try:
        for _ in range(5):
            app.processEvents()
        words = [label.text() for label in window.findChildren(QLabel)]
        assert "SNAP SLAPPER" in words          # the tiles did render
        assert not any(_is_ptp(text) for text in words), [t for t in words if _is_ptp(t)]
    finally:
        window.close()
        QSettings("SnapSmack", "SNAP HQ SS-2173 Test").clear()

# ===== SNAPSMACK EOF =====
