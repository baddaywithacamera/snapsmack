"""Native Qt agenda for SHOTS FIRED."""

from itertools import groupby
from pathlib import Path
import sys
from threading import Thread

if not getattr(sys, "frozen", False):
    sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "_shared"))

from PySide6.QtCore import Qt, QTimer, Signal
from PySide6.QtWidgets import (
    QApplication, QComboBox, QDateTimeEdit, QDialog, QDialogButtonBox,
    QHBoxLayout, QLabel, QMainWindow, QMessageBox, QPlainTextEdit,
    QPushButton, QTreeWidget, QTreeWidgetItem, QVBoxLayout, QWidget,
)

import config
from fleet import load_fleet
from schedule_client import ApiStatus, list_scheduled, reschedule
from snap_help import TOOL_HELP_TOPICS, bind_f1_qt


class ShotsWindow(QMainWindow):
    completed = Signal(object, object, str)

    def __init__(self, version, *, autoload=True):
        super().__init__()
        self.config = config.load()
        self.fleet = {}
        self.busy = False
        self.completed.connect(self.finish)
        self.setWindowTitle(f"SHOTS FIRED — build {version}")
        self.resize(1000, 720)
        self.setMinimumSize(900, 600)
        root = QWidget()
        self.setCentralWidget(root)
        layout = QVBoxLayout(root)
        bar = QHBoxLayout()
        bar.addWidget(QLabel("LOOK AHEAD"))
        self.days = QComboBox()
        for days in (14, 30, 60, 90, 180, 365):
            self.days.addItem(f"{days} days", days)
        index = self.days.findData(self.config.get("lookahead_days", 60))
        self.days.setCurrentIndex(index if index >= 0 else self.days.findData(60))
        self.days.currentIndexChanged.connect(self.refresh)
        bar.addWidget(self.days)
        bar.addStretch()
        self.button(bar, "REFRESH", self.refresh)
        self.help_shortcut, show_help = bind_f1_qt(
            self, TOOL_HELP_TOPICS["shots-fired"], "SHOTS FIRED — Help"
        )
        self.button(bar, "HELP (F1)", show_help)
        layout.addLayout(bar)
        self.notes = QPlainTextEdit()
        self.notes.setAccessibleName("Site status")
        self.notes.setReadOnly(True)
        self.notes.setMaximumHeight(125)
        layout.addWidget(self.notes)
        self.agenda = QTreeWidget()
        self.agenda.setAccessibleName("Scheduled posts")
        self.agenda.setHeaderLabels(["Time", "Post", "Site"])
        self.agenda.setColumnWidth(0, 220)
        self.agenda.setColumnWidth(1, 370)
        self.agenda.itemDoubleClicked.connect(lambda item, column: self.move())
        self.agenda.itemSelectionChanged.connect(self.update_move)
        layout.addWidget(self.agenda, 1)
        bottom = QHBoxLayout()
        self.status = QLabel()
        self.status.setTextFormat(Qt.TextFormat.PlainText)
        bottom.addWidget(self.status, 1)
        self.move_button = self.button(bottom, "MOVE…", self.move)
        self.move_button.setEnabled(False)
        layout.addLayout(bottom)
        if autoload:
            QTimer.singleShot(0, self.refresh)

    def button(self, layout, text, handler):
        button = QPushButton(text)
        button.clicked.connect(lambda checked=False: handler())
        layout.addWidget(button)
        return button

    def selected(self):
        item = self.agenda.currentItem()
        return item.data(0, Qt.ItemDataRole.UserRole) if item else None

    def update_move(self):
        self.move_button.setEnabled(not self.busy and self.selected() is not None)

    def refresh(self):
        if self.busy:
            return
        days = self.days.currentData()
        self.config["lookahead_days"] = days
        config.save(self.config)
        self.run(lambda: self.load(days), self.render, "Loading scheduled posts…")

    def load(self, days):
        sites = load_fleet()
        posts, notes = [], []
        for site in sites:
            result = list_scheduled(site, lookahead_days=days)
            if result.status is ApiStatus.OK and result.posts:
                posts.extend(result.posts)
            else:
                notes.append(f"{site.display} — {result.message or 'no scheduled posts'}")
        if not sites:
            notes.append("No sites configured. Add a blog in SYBU or COLD SNAP.")
        return sites, posts, notes

    def render(self, data):
        sites, posts, notes = data
        self.fleet = {site.url: site for site in sites}
        self.notes.setPlainText("\n".join(notes))
        self.notes.setVisible(bool(notes))
        self.agenda.clear()
        for day, group in groupby(sorted(posts, key=lambda post: post.img_date),
                                  key=lambda post: post.img_date.date()):
            entries = list(group)
            section = QTreeWidgetItem([day.strftime("%A, %b %d"), f"{len(entries)} scheduled"])
            self.agenda.addTopLevelItem(section)
            for post in entries:
                row = QTreeWidgetItem([post.img_date.strftime("%H:%M"), post.title or "(untitled)", post.site_name])
                row.setData(0, Qt.ItemDataRole.UserRole, post)
                section.addChild(row)
            section.setExpanded(True)
        self.status.setText(f"{len(posts)} scheduled posts across {len(sites)} sites · "
                            f"{self.days.currentData()}-day look-ahead")
        self.update_move()

    def move(self):
        post = self.selected()
        if self.busy or post is None:
            return
        site = self.fleet.get(post.site_url)
        if site is None:
            QMessageBox.warning(self, "Reschedule", "This site is no longer in the fleet. Refresh the schedule.")
            return
        dialog = QDialog(self)
        dialog.setWindowTitle("Reschedule")
        body = QVBoxLayout(dialog)
        label = QLabel(f"{post.title or '(untitled)'}\n{post.site_name} · currently {post.img_date:%Y-%m-%d %H:%M}")
        label.setTextFormat(Qt.TextFormat.PlainText)
        body.addWidget(label)
        when = QDateTimeEdit(post.img_date, dialog)
        when.setCalendarPopup(True)
        when.setDisplayFormat("yyyy-MM-dd HH:mm")
        when.setAccessibleName("New publication date and time")
        body.addWidget(when)
        buttons = QDialogButtonBox(QDialogButtonBox.StandardButton.Save | QDialogButtonBox.StandardButton.Cancel)
        buttons.button(QDialogButtonBox.StandardButton.Save).setText("MOVE POST")
        buttons.button(QDialogButtonBox.StandardButton.Cancel).setDefault(True)
        buttons.accepted.connect(dialog.accept)
        buttons.rejected.connect(dialog.reject)
        body.addWidget(buttons)
        if dialog.exec() == QDialog.DialogCode.Accepted:
            new_date = when.dateTime().toPython().replace(tzinfo=None)
            self.run(lambda: reschedule(site, post.snap_id, new_date, kind=post.kind),
                     lambda result: self.moved(post, result), "Rescheduling post…")

    def moved(self, post, result):
        if result.status is ApiStatus.OK:
            self.refresh()
        else:
            message = f"{post.site_name} — {result.message}"
            self.status.setText(message)
            QMessageBox.warning(self, "Reschedule failed", message)

    def run(self, operation, callback, status):
        self.busy = True
        self.centralWidget().setEnabled(False)
        self.status.setText(status)

        def worker():
            try:
                self.completed.emit(callback, operation(), "")
            except Exception as exc:
                self.completed.emit(callback, None, str(exc))

        Thread(target=worker, daemon=True).start()

    def finish(self, callback, result, error):
        self.busy = False
        self.centralWidget().setEnabled(True)
        self.update_move()
        if error:
            self.status.setText(error)
        else:
            callback(result)

    def closeEvent(self, event):
        if self.busy:
            event.ignore()
        else:
            super().closeEvent(event)


def main():
    from snap_single_instance import acquire
    from shots_version import BUILD_VERSION

    if not acquire("shots-fired", "SHOTS FIRED"):
        return 0
    app = QApplication(sys.argv)
    app.setStyle("Fusion")
    app.setStyleSheet("""
        QWidget { background: #131713; color: #e8efe6; }
        QPlainTextEdit, QTreeWidget, QComboBox, QDateTimeEdit {
            background: #171c17; border: 1px solid #374536; padding: 5px;
        }
        QPushButton { border: 1px solid #374536; border-radius: 4px; padding: 8px; }
        QPushButton:hover, QTreeWidget::item:selected { border-color: #39e518; }
        QTreeWidget::item:selected { background: #265122; }
        QPushButton:disabled { color: #657463; }
    """)
    window = ShotsWindow(BUILD_VERSION)
    window.show()
    return app.exec()


if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
