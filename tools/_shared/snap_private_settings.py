"""Keep a check's window settings away from the person's own.

QSettings("SnapSmack", "COLD SNAP") is the Windows registry, which SNAPSMACK_HOME
does not move. Call this before importing the tool's windows, and that name opens
a file in the folder given instead.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

from pathlib import Path
from tempfile import TemporaryDirectory


def use_folder(folder) -> None:
    from PySide6 import QtCore

    real = getattr(QtCore.QSettings, "_snap_real", QtCore.QSettings)

    class PrivateSettings(real):
        _snap_real = real

        def __init__(self, *args):
            if len(args) == 2 and isinstance(args[0], str) and isinstance(args[1], str):
                args = (str(Path(folder) / args[0] / f"{args[1]}.ini"), real.Format.IniFormat)
            super().__init__(*args)

    QtCore.QSettings = PrivateSettings


def use_pytest_folder(config) -> None:
    """Install private Qt settings before pytest imports the application."""
    try:
        from PySide6 import QtCore
    except ImportError:
        return  # Suites that only exercise non-Qt code can run without Qt.

    previous = QtCore.QSettings
    scratch = TemporaryDirectory(prefix="snap-test-settings-")
    config.add_cleanup(scratch.cleanup)
    use_folder(scratch.name)
    config.add_cleanup(lambda: setattr(QtCore, "QSettings", previous))


# ===== SNAPSMACK EOF =====
