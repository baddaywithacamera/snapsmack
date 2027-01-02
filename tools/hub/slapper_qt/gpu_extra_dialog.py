"""Add the separate NVIDIA parts: what it is, the licence, then the download.

Nothing is downloaded until the licence box is ticked and DOWNLOAD is pressed.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import threading

from PySide6.QtCore import QThread, Signal
from PySide6.QtGui import QFontDatabase
from PySide6.QtWidgets import (
    QCheckBox, QDialog, QHBoxLayout, QLabel, QPlainTextEdit, QProgressBar,
    QPushButton, QVBoxLayout,
)

import gpu_extra
from . import theme

try:
    import snap_log
    _log = snap_log.get("snap_slapper")
except Exception:  # noqa: BLE001
    import logging
    _log = logging.getLogger("snapsmack.snap_slapper")


def megabytes(count):
    return f"{count / 1_000_000:.0f} MB"


class _Install(QThread):
    progress = Signal(str, int, int)
    failed = Signal(str)
    complete = Signal()

    def __init__(self, parent):
        super().__init__(parent)
        self.stop = threading.Event()
        self._last = ("", -1)

    def _progress(self, stage, done, total):
        percent = int(done * 100 / total) if total else 0
        if (stage, percent) != self._last:
            self._last = (stage, percent)
            self.progress.emit(stage, done // 1000, total // 1000)

    def run(self):
        try:
            gpu_extra.install(self._progress, self.stop.is_set)
        except gpu_extra.ExtraError as exc:
            _log.warning("NVIDIA parts not installed: %s", exc)
            self.failed.emit(str(exc))
        except Exception as exc:  # noqa: BLE001
            _log.exception("NVIDIA parts not installed")
            self.failed.emit(f"The NVIDIA parts could not be added. Nothing was "
                             f"installed.\n\nReason: {exc}")
        else:
            self.complete.emit()


class GpuExtraDialog(QDialog):
    def __init__(self, card, parent=None):
        super().__init__(parent)
        self.setWindowTitle("SNAP SLAPPER — Add NVIDIA parts")
        self.setStyleSheet(theme.stylesheet())
        self.resize(640, 620)
        self._worker = None
        size = megabytes(gpu_extra.DOWNLOAD_BYTES)

        root = QVBoxLayout(self)
        root.setContentsMargins(16, 16, 16, 16)
        root.setSpacing(12)
        intro = (f"Your card: {card['name']}\n\n"
                 "These parts let SNAP SLAPPER use your NVIDIA card, so large "
                 "photographs change faster while you edit. Your pictures come "
                 "out the same.\n\n"
                 f"The download is {size}. It uses about 340 MB on your disk. "
                 "It comes from PyPI, a public software library. You can "
                 "remove it again in Preferences.")
        if card["cuda"] < gpu_extra.DRIVER_CUDA:
            intro += ("\n\nYour NVIDIA driver is older than these parts were "
                      "made for. They may not work until you update the driver. "
                      "You can still try: they are tested before they are "
                      "installed.")
        self.intro = QLabel(intro)
        self.intro.setWordWrap(True)
        root.addWidget(self.intro)

        root.addWidget(QLabel("NVIDIA's licence for these parts:"))
        self.licence = QPlainTextEdit()
        self.licence.setReadOnly(True)
        self.licence.setFont(QFontDatabase.systemFont(QFontDatabase.FixedFont))
        self.licence.setAccessibleName("NVIDIA licence")
        root.addWidget(self.licence, 1)
        self.accept_licence = QCheckBox("I accept NVIDIA's licence")
        root.addWidget(self.accept_licence)

        self.status = QLabel("")
        self.status.setWordWrap(True)
        root.addWidget(self.status)
        self.bar = QProgressBar()
        self.bar.hide()
        root.addWidget(self.bar)

        row = QHBoxLayout()
        row.addStretch(1)
        self.cancel = QPushButton("Cancel")
        self.cancel.setObjectName("LayerOrderBtn")
        self.cancel.clicked.connect(self.reject)
        row.addWidget(self.cancel)
        self.download = QPushButton(f"Download {size}")
        self.download.setObjectName("LayerAddBtn")
        self.download.setEnabled(False)
        self.download.clicked.connect(self._start)
        row.addWidget(self.download)
        root.addLayout(row)
        self.accept_licence.toggled.connect(self.download.setEnabled)
        try:
            self.licence.setPlainText(gpu_extra.licence_text())
        except gpu_extra.ExtraError as exc:
            self.accept_licence.setEnabled(False)
            self.status.setText(str(exc))

    def _start(self):
        if self._worker is not None or not self.accept_licence.isChecked():
            return
        self.download.setEnabled(False)
        self.accept_licence.setEnabled(False)
        self.status.setText("Downloading…")
        self.bar.setRange(0, 0)
        self.bar.show()
        self._worker = _Install(self)
        self._worker.progress.connect(self._show)
        self._worker.failed.connect(self._failed)
        self._worker.complete.connect(self._complete)
        self._worker.start()

    def _show(self, stage, done, total):
        if self._worker is None or self._worker.stop.is_set():
            return
        self.bar.setRange(0, total)
        self.bar.setValue(done)
        self.status.setText({
            "download": f"Downloading: {done / 1000:.0f} of {total / 1000:.0f} MB",
            "unpack": "Unpacking…",
            "prepare": "Testing the parts on your card and getting it ready. "
                       "This can take a minute.",
        }[stage])

    def _finish(self):
        worker, self._worker = self._worker, None
        worker.wait()
        self.bar.hide()
        self.cancel.setEnabled(True)
        return worker.stop.is_set()

    def _failed(self, message):
        cancelled = self._finish()
        self.status.setText(message)
        self.accept_licence.setEnabled(True)
        self.download.setEnabled(self.accept_licence.isChecked())
        if cancelled:
            super().reject()

    def _complete(self):
        self._finish()
        self.accept()

    def reject(self):
        """Cancel, Escape and the window's X. Stops the work, then closes."""
        if self._worker is None:
            super().reject()
            return
        self._worker.stop.set()
        self.cancel.setEnabled(False)
        self.status.setText("Stopping…")

# ===== SNAPSMACK EOF =====
