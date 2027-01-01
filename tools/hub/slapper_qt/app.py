"""Application bootstrap for the Qt editor shell."""

import os
import subprocess
import sys
import time

from PySide6.QtCore import QTimer
from PySide6.QtWidgets import QApplication, QMessageBox

from . import theme, BUILD_VERSION
from .editor_window import EditorWindow
from .library_window import LibraryWindow
import snap_device_auth
from snap_exe import program

try:
    import snap_log
    _log = snap_log.setup("snap_slapper")
except Exception:  # noqa: BLE001 — never let logging setup stop the app
    snap_log = None
    _log = None


class _nullspan:
    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False


def _trace(event, **fields):
    """SS-1350 DEV LOG. Silent and nearly free when the switch is off, and it
    must never be the reason the application fails to start."""
    if snap_log is None:
        return
    try:
        snap_log.trace("snap_slapper", event, **fields)
    except Exception:  # noqa: BLE001
        pass


def main(argv=None):
    argv = list(sys.argv if argv is None else argv)
    core_gate_report = os.environ.get("SNAP_SLAPPER_CORE_GATE_REPORT", "").strip()
    if core_gate_report:
        import core_release_gate
        return 0 if core_release_gate.run(core_gate_report) else 1
    import snap_single_instance
    qa_mode = bool(os.environ.get("SNAP_SLAPPER_QA_IMAGE") and
                   os.environ.get("SNAP_SLAPPER_QA_MARKER"))
    # SS-1350. argv[0] only -- the rest of the command line can be a
    # photograph path, and a path is the user's business, not trace data.
    _trace("process.start", exe=os.path.basename(argv[0] if argv else ""),
           frozen=bool(getattr(sys, "frozen", False)), qa=qa_mode)
    acquired = qa_mode or snap_single_instance.acquire("snap-slapper", "SNAP SLAPPER")
    _trace("single_instance.acquire", acquired=acquired)
    if not acquired:
        _trace("process.exit", code=0, reason="another instance is running")
        return 0
    app = QApplication.instance() or QApplication(argv)
    app.setApplicationName("SNAP SLAPPER")
    # Windows appends the application display name to individual window titles.
    # Keep it to the product name so title bars do not repeat the name or carry
    # a marketing description.
    app.setApplicationDisplayName("SNAP SLAPPER")
    app.setApplicationVersion(BUILD_VERSION)
    app.setStyleSheet(theme.stylesheet())
    if _log is not None:
        _log.info("SNAP SLAPPER Qt UI ready")

        def report_uncaught(exc_type, exc_value, exc_traceback):
            _log.critical("Unhandled SNAP SLAPPER error", exc_info=(
                exc_type, exc_value, exc_traceback))
            QMessageBox.critical(
                None, "SNAP SLAPPER stopped an error",
                f"The operation could not continue. Your original photographs were not changed.\n\n"
                f"{exc_value}\n\nDetails were saved to:\n{_log.log_path}")
        sys.excepthook = report_uncaught

    # A file path on the command line opens straight into the editor;
    # otherwise the library browser is the entry point. The frozen-build gate
    # supplies its real test photo through the environment and must exercise
    # this same editor path, including layered PSD export.
    qa_image = os.environ.get("SNAP_SLAPPER_QA_IMAGE", "")
    qa_marker = os.environ.get("SNAP_SLAPPER_QA_MARKER", "")
    qa_psd = os.environ.get("SNAP_SLAPPER_QA_PSD", "")
    target = qa_image or next(
        (c for c in argv[1:] if c and not c.startswith("-")), None)
    authorization = snap_device_auth.decision()
    restricted = not authorization.get("authorized", False)
    if target:
        window = EditorWindow()
        if os.path.splitext(target)[1].lower() == ".slapper":
            window.open_project_path(target)
        else:
            window.open_path(target)
        window.set_restricted_mode(restricted)
    else:
        window = LibraryWindow()
        window.set_restricted_mode(restricted)
    window.show()
    auth_watch = QTimer(window)
    auth_watch.setInterval(1000)
    def refresh_authorization():
        if snap_device_auth.decision().get("authorized", False):
            window.set_restricted_mode(False)
            auth_watch.stop()
    auth_watch.timeout.connect(refresh_authorization)
    if restricted:
        auth_watch.start()
    if restricted and not qa_image:
        QTimer.singleShot(100, lambda: _show_restricted_notice(window))

    # Packaged-build smoke test: open a real image, prove the Qt event loop can
    # start, write a marker, and exit without requiring desktop interaction.
    if qa_image and qa_marker:
        qa_deadline = time.monotonic() + 30.0
        qa_state = {"edited": False}
        def finish_qa():
            if (isinstance(window, EditorWindow) and
                    (window.doc is None or window._last_rendered is None) and
                    time.monotonic() < qa_deadline):
                QTimer.singleShot(50, finish_qa)
                return
            if (isinstance(window, EditorWindow) and window.doc and
                    window._last_rendered is not None and not qa_state["edited"]):
                # Installed-build gate must exercise an actual edit and a
                # second revision, not merely prove that a window launched.
                window.doc.adjustments["exposure"] = .35
                window.doc.notify_change()
                window._last_rendered = None
                qa_state["edited"] = True
                window._render_preview()
                QTimer.singleShot(10, finish_qa)
                return
            try:
                ready = (os.path.isfile(qa_image) and
                         isinstance(window, EditorWindow) and
                         window.doc is not None and window._last_rendered is not None)
                if ready and qa_psd and isinstance(window, EditorWindow) and window.doc:
                    from .psd_export import export_layered_psd
                    export_layered_psd(window.doc, qa_psd)
                    ready = os.path.isfile(qa_psd)
                if ready:
                    with open(qa_marker, "w", encoding="utf-8") as marker:
                        marker.write("ok\n")
            finally:
                app.quit()
        QTimer.singleShot(50, finish_qa)

    with snap_log.trace_span("snap_slapper", "event_loop")             if snap_log is not None else _nullspan():
        code = app.exec()
    _trace("process.exit", code=code, reason="event loop returned")
    return code


def _snap_hq_executable():
    try:
        import snap_home
        return os.path.join(snap_home.install_dir("hub"), program("SNAP HQ"))
    except Exception:  # noqa: BLE001
        return r"C:\snapsmack\hub\SNAP HQ.exe"


def _open_snap_hq_authorization(parent=None):
    executable = _snap_hq_executable()
    if not os.path.isfile(executable):
        QMessageBox.warning(
            parent, "SNAP HQ not found",
            f"SNAP HQ is not installed where SNAP SLAPPER expected it:\n\n{executable}")
        return False
    try:
        subprocess.Popen([executable, "--authorize"], cwd=os.path.dirname(executable))
        return True
    except OSError as exc:
        QMessageBox.warning(parent, "Could not open SNAP HQ", str(exc))
        return False


def _show_restricted_notice(parent):
    box = QMessageBox(parent)
    box.setIcon(QMessageBox.Information)
    box.setWindowTitle("SNAP SLAPPER restricted mode")
    box.setText("This computer is not currently authorized by a SnapSmack CMS.")
    box.setInformativeText(
        "You can browse and open photographs, then export them in another format. "
        "Editing, organizing, publishing, and LEWK AGAIN stay locked until this "
        "computer is authorized in SNAP HQ.")
    authorize = box.addButton("AUTHORIZE IN SNAP HQ", QMessageBox.ActionRole)
    box.addButton("CONTINUE RESTRICTED", QMessageBox.RejectRole)
    box.exec()
    if box.clickedButton() is authorize:
        _open_snap_hq_authorization(parent)


if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
