"""Native Qt window for the shared SMACK YOUR MOUTH moderation controller."""

import os
from pathlib import Path
import sys
from threading import Thread

# Desktop CLI (Protocol 1) runs before the GUI or log capture, exactly as the
# Tk main.py did. Moved here verbatim when qt_main.py became the exe entry, so
# the packaged executable still answers --cli.
if "--cli" in sys.argv:
    _base = getattr(sys, "_MEIPASS", os.path.dirname(os.path.abspath(__file__)))
    for _p in (_base, os.path.abspath(os.path.join(_base, "..", "_shared"))):
        if _p not in sys.path:
            sys.path.insert(0, _p)
    import app_cli as _desktop_cli
    raise SystemExit(_desktop_cli.main(sys.argv[sys.argv.index("--cli") + 1:]))

if not getattr(sys, "frozen", False):
    sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "_shared"))


def _setup_log(version) -> str:
    """Open the SMACK YOUR MOUTH debug log. Moved from the Tk main.py: prefers
    the shared C:\\snapsmack\\logs\\smackmouth_debug_<ts>.log and falls back to
    a next-to-exe file when the shared home isn't reachable. Returns the path."""
    if getattr(sys, "frozen", False):
        base = os.path.dirname(sys.executable)
    else:
        base = os.path.dirname(os.path.abspath(__file__))
    log_path = os.path.join(base, "smackmouth-debug.log")
    try:
        import snap_home
        log_path = snap_home.log_path("smackmouth", "debug")
    except Exception:
        pass
    try:
        _lf = open(log_path, "a", encoding="utf-8", buffering=1)
        import datetime
        _lf.write(f"\n{'='*60}\n"
                  f"  SMACK YOUR MOUTH {version}  —  "
                  f"{datetime.datetime.now().strftime('%Y-%m-%d %H:%M:%S')}\n"
                  f"{'='*60}\n")
        sys.stdout = _lf
        sys.stderr = _lf
    except Exception:
        pass
    return log_path


from PySide6.QtCore import Qt, Signal
from PySide6.QtWidgets import (
    QApplication, QComboBox, QFileDialog, QFormLayout, QHBoxLayout, QLabel,
    QLineEdit, QListWidget, QMainWindow, QMessageBox, QPlainTextEdit,
    QPushButton, QSplitter, QVBoxLayout, QWidget,
)

from smackmouth_core import BUILD_VERSION, MouthCore
from snap_help import TOOL_HELP_TOPICS, bind_f1_qt


class MouthWindow(QMainWindow):
    finished = Signal(object, str)

    def __init__(self, core):
        super().__init__()
        self.core = core
        self.busy = False
        self.items = []
        self.active = None
        self.setWindowTitle(f"SMACK YOUR MOUTH — build {BUILD_VERSION}")
        self.resize(1120, 720)
        self.finished.connect(self.finish)
        root = QWidget()
        self.setCentralWidget(root)
        self.layout = QVBoxLayout(root)

        session_bar = QHBoxLayout()
        self.sessions = QComboBox()
        self.sessions.currentIndexChanged.connect(self.select_session)
        session_bar.addWidget(self.sessions, 1)
        self.button(session_bar, "NEW SESSION", self.new_session)
        self.button(session_bar, "IMPORT BATCH", lambda: self.batch(True))
        self.button(session_bar, "EXPORT BATCH", lambda: self.batch(False))
        self.help_shortcut, show_help = bind_f1_qt(
            self, TOOL_HELP_TOPICS["smack-your-mouth"], "SMACK YOUR MOUTH — Help"
        )
        self.button(session_bar, "HELP", show_help)
        self.layout.addLayout(session_bar)

        connection = QFormLayout()
        self.url = QLineEdit(core.one_off_url)
        self.key = QLineEdit(core.one_off_key)
        self.key.setEchoMode(QLineEdit.EchoMode.Password)
        self.author = QLineEdit(core.reply_author)
        self.author.setPlaceholderText("Use the site's reply name")
        self.author.editingFinished.connect(self.save_author)
        connection.addRow("SITE URL", self.url)
        connection.addRow("HUB-TO-SPOKE KEY", self.key)
        connection.addRow("REPLY AS", self.author)
        self.layout.addLayout(connection)

        actions = QHBoxLayout()
        self.button(actions, "REFRESH FLEET", self.refresh_fleet)
        self.button(actions, "PROBE FLEET", lambda: self.run(core.probe_fleet, "Probing fleet…"))
        self.button(actions, "PULL ALL PENDING", lambda: self.run(core.pull_all, "Pulling pending comments…"))
        self.button(actions, "PULL THIS SITE", self.pull_one)
        self.button(actions, "SYNC DECISIONS + REPLIES", self.sync)
        self.layout.addLayout(actions)

        splitter = QSplitter()
        self.fleet = QListWidget()
        self.fleet.setAccessibleName("Fleet")
        self.queue = QListWidget()
        self.queue.setAccessibleName("Moderation queue")
        self.queue.currentRowChanged.connect(self.select_comment)
        splitter.addWidget(self.fleet)
        splitter.addWidget(self.queue)
        detail = QWidget()
        detail_layout = QVBoxLayout(detail)
        self.meta = QLabel()
        self.meta.setTextFormat(Qt.TextFormat.PlainText)
        self.meta.setWordWrap(True)
        detail_layout.addWidget(self.meta)
        self.comment = QPlainTextEdit()
        self.comment.setAccessibleName("Comment")
        self.comment.setReadOnly(True)
        detail_layout.addWidget(self.comment)
        decisions = QHBoxLayout()
        self.decision_buttons = {}
        for action, label in (
            ("approve", "APPROVE"), ("delete", "DELETE"),
            ("spam", "SPAM"), ("none", "CLEAR"),
        ):
            self.decision_buttons[action] = self.button(decisions, label, lambda a=action: self.decide(a))
        detail_layout.addLayout(decisions)
        self.reply = QPlainTextEdit()
        self.reply.setAccessibleName("Reply")
        self.reply.setPlaceholderText("Reply")
        detail_layout.addWidget(self.reply)
        self.save_button = self.button(detail_layout, "SAVE REPLY", self.save_reply)
        splitter.addWidget(detail)
        splitter.setSizes([240, 310, 540])
        self.layout.addWidget(splitter, 1)
        self.status = QLabel()
        self.status.setTextFormat(Qt.TextFormat.PlainText)
        self.status.setWordWrap(True)
        self.layout.addWidget(self.status)
        self.profile_warning = QLabel()
        self.profile_warning.setTextFormat(Qt.TextFormat.PlainText)
        self.profile_warning.setWordWrap(True)
        self.layout.addWidget(self.profile_warning)
        self.render()

    def button(self, layout, label, handler):
        button = QPushButton(label)
        button.clicked.connect(lambda checked=False: handler())
        layout.addWidget(button)
        return button

    def refresh_fleet(self):
        # render() repaints the reply box from the saved item, so keep what
        # the owner has typed first, as every other action does.
        self.store_reply()
        self.render(self.core.refresh_fleet()["note"])

    def save_author(self):
        author = self.author.text().strip()
        if author != self.core.reply_author:
            self.core.set_author(author)

    def render(self, note=""):
        state = self.core.state_payload()
        skipped = state.get("skipped_profiles", [])
        self.profile_warning.setText("Could not load saved profiles: " + ", ".join(skipped) if skipped else "")
        self.profile_warning.setVisible(bool(skipped))
        self.sessions.blockSignals(True)
        self.sessions.clear()
        for session in state["sessions"]:
            self.sessions.addItem(session["label"], session["session_id"])
        self.sessions.setCurrentIndex(self.sessions.findData(state["current_session"]))
        self.sessions.blockSignals(False)
        self.fleet.clear()
        for site in state["fleet"]:
            self.fleet.addItem(f"{site['name']} — {site['tag']}")
        previous = self.active["item_id"] if self.active else None
        self.items = state["queue"]["items"]
        self.queue.blockSignals(True)
        self.queue.clear()
        for item in self.items:
            self.queue.addItem(f"{item['status'].upper()} · {item['site_name']} · {item['who']}")
        row = next((i for i, item in enumerate(self.items) if item["item_id"] == previous), 0)
        self.queue.setCurrentRow(row if self.items else -1)
        self.queue.blockSignals(False)
        self.active = None
        self.select_comment(self.queue.currentRow())
        counts = state["queue"]["counts"]
        message = note or state["engine_err"]
        self.status.setText(f"{counts['total']} comments · {counts['ready']} ready · "
                            f"{counts['failed']} failed" + (f" — {message}" if message else ""))

    def select_comment(self, row):
        self.store_reply()
        self.active = self.items[row] if 0 <= row < len(self.items) else None
        item = self.active or {}
        self.meta.setText(" · ".join(item[k] for k in ("site_name", "who", "meta", "error") if item.get(k)))
        self.comment.setPlainText(item.get("text", ""))
        self.reply.setPlainText(item.get("reply_text", ""))
        editable = bool(item) and item["status"] != "synced"
        self.reply.setEnabled(editable)
        self.save_button.setEnabled(editable)
        for action, button in self.decision_buttons.items():
            button.setEnabled(editable)
            button.setCheckable(True)
            button.setChecked(editable and item["action"] == action)

    def store_reply(self):
        if self.active and self.active["status"] != "synced":
            text = self.reply.toPlainText().strip()
            if text != self.active["reply_text"]:
                self.save_author()
                updated = self.core.save_reply(self.active["item_id"], text)
                self.active.update(updated)

    def save_reply(self):
        self.store_reply()
        self.render("Reply saved.")

    def decide(self, action):
        if not self.active:
            return
        self.store_reply()
        self.core.set_decision(self.active["item_id"], action)
        self.render()

    def select_session(self, index):
        if index >= 0:
            self.store_reply()
            self.core.select_session(self.sessions.itemData(index))
            self.active = None
            self.render()

    def new_session(self):
        self.store_reply()
        self.core.new_session()
        self.active = None
        self.render()

    def batch(self, importing):
        folder = QFileDialog.getExistingDirectory(self, "Choose batch folder")
        if folder:
            self.store_reply()
            operation = self.core.import_session if importing else self.core.export_session
            self.run(lambda: operation(folder), "Opening batch…" if importing else "Exporting batch…")

    def pull_one(self):
        url, key = self.url.text(), self.key.text()
        self.run(lambda: self.core.pull_one(url, key), "Pulling pending comments…")

    def sync(self):
        self.store_reply()
        self.save_author()
        preview = self.core.sync_preview()
        if not preview["count"]:
            self.render("No decisions or replies to sync.")
            return
        message = f"Apply {preview['count']} queued item(s) to:\n\n" + "\n".join(preview["sites"])
        if preview["deletes"]:
            message += f"\n\nPermanent deletions: {preview['deletes']}"
        answer = QMessageBox.question(self, "Confirm sync", message,
                                      QMessageBox.StandardButton.Yes | QMessageBox.StandardButton.No,
                                      QMessageBox.StandardButton.No)
        if answer == QMessageBox.StandardButton.Yes:
            self.run(self.core.sync_run, "Syncing decisions and replies…")

    def run(self, operation, note):
        if self.busy:
            return
        self.store_reply()
        self.busy = True
        self.status.setText(note)
        self.centralWidget().setEnabled(False)

        def worker():
            try:
                self.finished.emit(operation(), "")
            except Exception as exc:
                self.finished.emit({}, str(exc))

        Thread(target=worker, daemon=True).start()

    def finish(self, result, error):
        self.busy = False
        self.centralWidget().setEnabled(True)
        details = error or result.get("note", "")
        if result.get("errors"):
            details += "\n" + "\n".join(result["errors"])
        self.render(details)

    def closeEvent(self, event):
        if self.busy:
            event.ignore()
        else:
            self.store_reply()
            super().closeEvent(event)


def main():
    _setup_log(BUILD_VERSION)
    import snap_single_instance
    if not snap_single_instance.acquire("smack-your-mouth", "SMACK YOUR MOUTH"):
        return 0
    app = QApplication(sys.argv)
    app.setStyle("Fusion")
    app.setStyleSheet("""
        QWidget { background: #131713; color: #e8efe6; }
        QLineEdit, QPlainTextEdit, QListWidget, QComboBox {
            background: #171c17; border: 1px solid #374536; padding: 5px;
        }
        QPushButton { border: 1px solid #374536; border-radius: 4px; padding: 8px; }
        QPushButton:hover, QPushButton:checked { border-color: #39e518; }
        QPushButton:disabled { color: #657463; }
        QListWidget::item:selected { background: #265122; }
    """)
    window = MouthWindow(MouthCore())
    window.show()
    return app.exec()


if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
