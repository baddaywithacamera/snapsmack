"""Preferences must be findable from every workspace, with no photo open.

Sean, 9 Dec 2026 (room 15695): "can we please have a settings option that is
easy to find." Preferences sat only on the VIEW workspace row, so from EDIT,
IMPROVE, LOOKS or OUTPUT there was no way to reach it. This drives the real
editor window offscreen.
"""
import os
import sys

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
sys.path.insert(0, os.path.dirname(os.path.dirname(__file__)))
sys.path.insert(0, os.path.join(
    os.path.dirname(os.path.dirname(os.path.dirname(__file__))), "_shared"))

import pytest
from PySide6.QtWidgets import QApplication

from slapper_qt import editor_window

APP = QApplication.instance() or QApplication([])


@pytest.fixture(autouse=True)
def isolate_test_recovery(tmp_path, monkeypatch):
    monkeypatch.setattr(editor_window.EditorWindow, "_resolve_recovery_dir",
                        lambda self: str(tmp_path / "recovery"))


def test_preferences_is_on_the_main_row_in_every_workspace_without_a_photo():
    window = editor_window.EditorWindow()
    try:
        assert window.act_prefs in window.main_toolbar.actions()
        for key, selector in window._context_selectors.items():
            selector.trigger()
            APP.processEvents()
            assert window.act_prefs in window.main_toolbar.actions(), key
            assert window.act_prefs.isVisible() and window.act_prefs.isEnabled(), key
            # Shown once, on the main row, not duplicated in the workspace row.
            assert window.act_prefs not in window.context_toolbar.actions(), key
    finally:
        window.close()
        APP.processEvents()

# ===== SNAPSMACK EOF =====
