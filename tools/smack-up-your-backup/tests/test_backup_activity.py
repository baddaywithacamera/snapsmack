"""Qt regression coverage for active and resumable backup controls.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
from pathlib import Path
import sys
from types import SimpleNamespace
from unittest.mock import Mock

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
TOOL = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(TOOL), str(TOOL.parent / "_shared")]

from PySide6.QtCore import QSettings
from PySide6.QtTest import QTest
from PySide6.QtWidgets import QApplication

import suyb_qt


_APP = QApplication.instance() or QApplication([])


def test_resume_controls_and_activity_follow_backup_lifecycle(monkeypatch, tmp_path):
    profile = {"name": "Test site", "backup_dir": str(tmp_path)}
    checkpoint = SimpleNamespace(data={"files_downloaded": 2})
    threads = Mock()
    monkeypatch.setattr(suyb_qt, "QSettings", lambda *args: QSettings(
        str(tmp_path / "window.ini"), QSettings.IniFormat
    ))
    monkeypatch.setattr(suyb_qt.InAppScheduler, "start", lambda *args: None)
    monkeypatch.setattr(suyb_qt.SuybWindow, "_load_profiles", lambda self: None)
    monkeypatch.setattr(suyb_qt.SuybWindow, "_preflight", lambda self, names: names)
    monkeypatch.setattr(suyb_qt.SuybWindow, "_global_cloud", lambda self: {})
    monkeypatch.setattr(suyb_qt.profile_manager, "load_profile", lambda name: profile)
    monkeypatch.setattr(suyb_qt.batch_job_module.BatchJob, "create", Mock())
    monkeypatch.setattr(suyb_qt, "threading", SimpleNamespace(Thread=threads))

    window = suyb_qt.SuybWindow()
    window.current_profile = profile
    window._active_checkpoint_for_profile = lambda profile: checkpoint
    window.show()
    _APP.processEvents()
    window._refresh_incomplete_banner()
    assert window.resume_incomplete_btn.isVisible()
    window.progress.setValue(100)

    window.resume_incomplete_btn.click()
    assert threads.call_args.kwargs["args"][1]["resume_points"] == {"Test site": checkpoint}
    assert not window.resume_incomplete_btn.isVisible()
    assert window.backup_activity_bar.isVisible()
    assert window.backup_activity_bar.minimum() == window.backup_activity_bar.maximum() == 0
    assert window.progress.value() == 0
    window.setStyleSheet(suyb_qt.STYLE)
    _APP.processEvents()
    frame = window.backup_activity_bar.grab().toImage()
    QTest.qWait(180)
    assert window.backup_activity_bar.grab().toImage() != frame

    window.bridge.progress.emit("stage3", "Test site: Downloading photo.jpg", 0.3)
    window.bridge.stats.emit("Test site", 3, 8, 0, 50, 100, 0)
    assert "3 checked · 5 remaining · 8 total" in window.files_stats.text()
    assert window.last_backup_activity.text().endswith("Downloading photo.jpg")
    assert window.progress.value() == 30

    window.pause_btn.click()
    assert not window.backup_activity_bar.isVisible()
    assert not window.resume_incomplete_btn.isVisible()
    window.pause_btn.click()
    assert window.backup_activity_bar.isVisible()

    window._backup_done({"cancelled": True})
    assert not window.backup_activity_bar.isVisible()
    assert window.resume_incomplete_btn.isVisible()
    window.resume_incomplete_btn.click()
    checkpoint = None
    window._unattended = True
    window._backup_done({"success": True})
    assert not window.resume_incomplete_btn.isVisible()
    assert window.progress.value() == 100
    window._quitting = True
    window.close()


# ===== SNAPSMACK EOF =====
