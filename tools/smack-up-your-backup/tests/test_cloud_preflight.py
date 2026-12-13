"""Regression coverage for the Launchpad cloud check and run-before-work gate.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
from pathlib import Path
import sys
from unittest.mock import Mock

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
TOOL = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(TOOL), str(TOOL.parent / "_shared")]

from PySide6.QtCore import QTimer
from PySide6.QtWidgets import QApplication, QMessageBox

import cloud_client
import suyb_qt

_APP = QApplication.instance() or QApplication([])


def test_drive_status_authenticates_without_creating_a_folder(monkeypatch):
    service = Mock()
    monkeypatch.setattr(cloud_client, "_get_drive_service", lambda *args, **kwargs: service)
    assert cloud_client.check_backup_destination(("google_drive", "creds.json", "")) == (
        "Google Drive · Connected", False,
    )
    service.about.return_value.get.assert_called_once_with(fields="user")
    service.about.return_value.get.return_value.execute.assert_called_once()
    service.files.assert_not_called()

    service.about.return_value.get.return_value.execute.side_effect = (
        cloud_client.DriveAuthorizationExpired("test expired")
    )
    assert cloud_client.check_backup_destination(("google_drive", "creds.json", "")) == (
        "Google Drive · Not connected or expired", True,
    )


def test_status_uses_same_destination_resolution_as_backup():
    defaults = {"cloud_provider": "google_drive", "cloud_credentials_file": "default"}
    profile = {"cloud_credentials_file": "override", "cloud_folder_id": "folder"}
    assert cloud_client.backup_destination(profile, defaults) == ("google_drive", "override", "folder")
    client = cloud_client.get_cloud_client(profile, defaults)
    assert (client.credentials_file, client.folder_id) == ("override", "folder")
    assert cloud_client.check_backup_destination(("none", "", "")) == ("Cloud · None configured", False)
    assert cloud_client.check_backup_destination(("backblaze_b2", "", "")) == (
        "Backblaze B2 · Cloud Sync only", True,
    )


def test_interactive_preflight_checks_shared_destination_once_and_allows_continue(monkeypatch):
    defaults = {"cloud_provider": "google_drive", "cloud_credentials_file": "shared"}
    monkeypatch.setattr(suyb_qt.InAppScheduler, "start", lambda *args: None)
    monkeypatch.setattr(suyb_qt.SuybWindow, "_load_profiles", lambda self: None)
    monkeypatch.setattr(suyb_qt.SuybWindow, "_global_cloud", lambda self: defaults)
    monkeypatch.setattr(suyb_qt.profile_manager, "load_profile", lambda name: {"name": name, "backup_dir": "."})
    check = Mock(return_value=("Google Drive · Not connected or expired", True))
    monkeypatch.setattr(cloud_client, "check_backup_destination", check)
    original_exec = QMessageBox.exec
    seen = []

    def choose_continue(box):
        if box.windowTitle() == "Cloud destination is unavailable":
            seen.append(box.text())
            button = next(b for b in box.buttons() if b.text() == "Continue anyway")
            QTimer.singleShot(0, button.click)
        return original_exec(box)

    monkeypatch.setattr(QMessageBox, "exec", choose_continue)
    window = suyb_qt.SuybWindow()
    window.current_profile = {"name": "One"}
    window.resize(1920, 1080)
    window.show()
    _APP.processEvents()
    assert window.cloud_connection.isVisible()
    assert window.connection.geometry().right() < window.cloud_connection.geometry().left()
    assert window.cloud_connection.geometry().right() < window.cloud_connection.parentWidget().width()
    assert window._preflight(["One", "Two"]) == ["One", "Two"]
    check.assert_called_once_with(("google_drive", "shared", ""))
    assert "One: Google Drive" in seen[0] and "Two: Google Drive" in seen[0]
    assert "cloud-settings" in window.cloud_connection.text()
    window._quitting = True
    window.close()


# ===== SNAPSMACK EOF =====
