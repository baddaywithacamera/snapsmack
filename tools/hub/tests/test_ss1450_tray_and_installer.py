"""SNAP HQ offers a normal quit from the tray and before installation."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be # ===== SNAPSMACK EOF =====

from pathlib import Path
import shutil
import subprocess

import pytest

from test_ss2172_hq_device_auth import hq  # noqa: F401 (shared fixture)


HUB = Path(__file__).resolve().parents[1]


def test_tray_quit_uses_normal_window_close(hq, monkeypatch):
    app, qt_main, _, _ = hq

    class Tray:
        def __init__(self, _icon, _parent):
            self.visible = False

        @staticmethod
        def isSystemTrayAvailable():
            return True

        def setContextMenu(self, menu):
            self.menu = menu

        def setToolTip(self, _text):
            pass

        def show(self):
            self.visible = True

        def hide(self):
            self.visible = False

    monkeypatch.setattr(qt_main, "QSystemTrayIcon", Tray)
    window = qt_main.Window()
    window.show()
    app.processEvents()
    actions = {action.text(): action for action in window.tray_icon.menu.actions()}
    assert {"Show SNAP HQ", "Quit SNAP HQ"} <= actions.keys()
    assert window.tray_icon.visible
    actions["Quit SNAP HQ"].trigger()
    assert not window.isVisible()
    assert not window.tray_icon.visible
    assert window.settings.contains("window/normal_geometry")


@pytest.mark.skipif(not shutil.which("powershell"), reason="Windows PowerShell required")
@pytest.mark.parametrize(("scenario", "expected"), [
    ("absent", "True:0"), ("blank", "False:0"), ("decline", "False:0"),
    ("accept", "True:1"), ("stays_open", "False:1"),
    ("unreadable_path", "blocked:0"), ("enumeration_failed", "blocked:0"),
])
def test_installer_requires_consent_and_observes_exit(tmp_path, scenario, expected):
    harness = tmp_path / "exercise-close.ps1"
    harness.write_text(r"""
param([string]$ScriptPath, [string]$Scenario)
$ErrorActionPreference = 'Stop'
. $ScriptPath -Executable 'C:\fixture\SNAP HQ.exe'
$script:requests = 0
$imagePath = if ($Scenario -eq 'unreadable_path') { $null } else { 'C:\fixture\SNAP HQ.exe' }
$process = [pscustomobject]@{
    HasExited = $false
    ProcessName = 'SNAP HQ'
    MainModule = [pscustomobject]@{FileName = $imagePath}
}
$process | Add-Member ScriptMethod CloseMainWindow {
    $script:requests++
    return $true
}
function Get-Process([string]$ErrorAction) {
    if ($ErrorAction -ne 'Stop') { throw 'process enumeration errors must be fatal' }
    if ($Scenario -eq 'enumeration_failed') { throw 'fixture cannot enumerate processes' }
    if ($Scenario -eq 'absent' -or ($Scenario -eq 'accept' -and $script:requests)) { return }
    $process
}
function Read-Host([string]$Prompt) {
    if ($Prompt -notlike '*SNAP HQ is still running*') { throw 'missing running-HQ notice' }
    switch ($Scenario) {
        'blank' { return '' }
        'decline' { return 'no' }
        'absent' { throw 'must not prompt when HQ is absent' }
        default { return 'yes' }
    }
}
try { $closed = Confirm-HqClosed 'C:\fixture\SNAP HQ.exe' }
catch { $closed = 'blocked' }
Write-Output "${closed}:$script:requests"
""", encoding="utf-8")
    result = subprocess.run(
        ["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", str(harness),
         "-ScriptPath", str(HUB / "close-running-hq.ps1"), "-Scenario", scenario],
        capture_output=True, text=True, check=True, timeout=25,
    )
    assert result.stdout.strip() == expected


# ===== SNAPSMACK EOF =====
