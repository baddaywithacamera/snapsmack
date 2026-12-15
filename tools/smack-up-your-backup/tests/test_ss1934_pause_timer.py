"""SS-1934 regression coverage: SUYB elapsed time and ETA exclude paused time.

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
from PySide6.QtWidgets import QApplication

import suyb_qt


_APP = QApplication.instance() or QApplication([])


def _make_window(monkeypatch, tmp_path):
    profile = {"name": "Timer Site", "backup_dir": str(tmp_path)}
    monkeypatch.setattr(suyb_qt, "QSettings", lambda *args: QSettings(
        str(tmp_path / "window.ini"), QSettings.IniFormat
    ))
    monkeypatch.setattr(suyb_qt.InAppScheduler, "start", lambda *args: None)
    monkeypatch.setattr(suyb_qt.SuybWindow, "_load_profiles", lambda self: None)
    monkeypatch.setattr(suyb_qt.SuybWindow, "_preflight", lambda self, names: names)
    monkeypatch.setattr(suyb_qt.SuybWindow, "_global_cloud", lambda self: {})
    monkeypatch.setattr(suyb_qt.profile_manager, "load_profile", lambda name: profile)
    monkeypatch.setattr(suyb_qt.batch_job_module.BatchJob, "create", Mock())
    monkeypatch.setattr(suyb_qt, "threading", SimpleNamespace(Thread=Mock()))

    win = suyb_qt.SuybWindow()
    win.engine = SimpleNamespace(pause=Mock(), resume=Mock(), cancel=Mock())
    return win


def test_backup_run_clock_pause_resume_finishing_file_and_cancel():
    clock = suyb_qt.BackupRunClock()
    clock.start(100.0)
    assert clock.active_elapsed(110.0) == 10.0

    # Pause requested at 110; current file finishes at 114 (4s active).
    clock.request_pause(110.0)
    clock.note_activity(114.0)
    assert clock.active_elapsed(200.0) == 14.0
    assert clock.site_elapsed(200.0) == 14.0

    # Resumed at 214 (100s actually paused).
    clock.resume(214.0)
    assert clock.active_elapsed(220.0) == 20.0

    # Second pause at 220, cancelled at 280 without resuming.
    clock.request_pause(220.0)
    clock.finish(280.0)
    assert clock.active_elapsed(280.0) == 20.0


def test_suyb_window_simulated_pause_resume_repeat_and_cancel(monkeypatch, tmp_path):
    now = [1000.0]
    monkeypatch.setattr(suyb_qt.time, "monotonic", lambda: now[0])

    win = _make_window(monkeypatch, tmp_path)
    win._start_backup(["Timer Site"])

    # 10s active processing reaches 25%
    now[0] = 1010.0
    win._on_progress("media", "file 1", 0.25)
    win._on_stats("Timer Site", 1, 4, 0, 1000, 4000, 0)
    assert "Elapsed 0:10" in win.time_stats.text()
    assert "ETA 0:30" in win.time_stats.text()

    # Pause requested at 1010s; current file finishes at 1012s (+2s active)
    win._toggle_pause()
    now[0] = 1012.0
    win._on_progress("media", "file 1 done", 0.25)
    win._on_stats("Timer Site", 1, 4, 0, 1000, 4000, 0)

    # Long pause (120s), then resume at 1132s
    now[0] = 1132.0
    win._toggle_pause()
    win._refresh_stats()
    assert "Elapsed 0:12" in win.time_stats.text()
    assert "ETA 0:36" in win.time_stats.text()

    # 8s more active -> 50% (20s active total -> ETA 0:20)
    now[0] = 1140.0
    win._on_progress("media", "file 2", 0.50)
    win._on_stats("Timer Site", 2, 4, 0, 2000, 4000, 0)
    assert "Elapsed 0:20" in win.time_stats.text()
    assert "ETA 0:20" in win.time_stats.text()

    # Second pause at 1140s, then cancelled at 1240s (100s paused)
    win._toggle_pause()
    now[0] = 1240.0
    win._backup_done({"success": False, "cancelled": True, "profiles": []})
    assert "Elapsed 0:20" in win.time_stats.text()
    win.close()

# ===== SNAPSMACK EOF =====
