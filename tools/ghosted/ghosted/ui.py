"""Qt review-and-import interface for GHOSTED."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

from __future__ import annotations

import hashlib
import os
import sys
import threading
from pathlib import Path

from PySide6.QtCore import QObject, Qt, QSettings, QTimer, Signal
from PySide6.QtGui import QIcon
from PySide6.QtWidgets import (
    QApplication, QCheckBox, QComboBox, QFileDialog, QFrame, QHBoxLayout,
    QLabel, QLineEdit, QListWidget, QListWidgetItem, QMainWindow, QMessageBox,
    QProgressBar, QPushButton, QSplitter, QTextBrowser, QTextEdit, QVBoxLayout,
    QWidget,
)

import snap_connections
import snap_creds
import snap_home
import snap_profiles
try:
    import snap_native_creds
except Exception:
    snap_native_creds = None

from _version import BUILD_VERSION
from .archive_reader import discover_archives, read_candidate
from .destination_client import DestinationClient
from .ghost_parser import parse_ghost_json
from .import_engine import ImportEngine
from .job_store import JobStore
from .report import write as write_report


STYLE = """
QWidget{background:#0d120f;color:#f4f7f2;font-family:'Segoe UI';font-size:14px}
QMainWindow{background:#090c0a} QFrame#header{background:#121a15;border-bottom:1px solid #29392f}
QFrame#card{background:#17221b;border:1px solid #2b3d31;border-radius:12px}
QLabel#brand{color:#73f04b;font-size:22px;font-weight:800} QLabel#muted{color:#8e9b8d}
QPushButton{background:#202e25;border:1px solid #3b5142;border-radius:8px;padding:10px 15px;font-weight:650}
QPushButton:hover{border-color:#73f04b;background:#283a2e} QPushButton:disabled{color:#606a61;background:#151a16}
QPushButton#primary{background:#73f04b;color:#071006;border-color:#73f04b;font-weight:850}
QLineEdit,QComboBox,QListWidget,QTextEdit,QTextBrowser{background:#090e0b;border:1px solid #2b3d31;border-radius:8px;padding:8px}
QProgressBar{background:#090e0b;border:1px solid #2b3d31;border-radius:6px;text-align:center}
QProgressBar::chunk{background:#73f04b;border-radius:5px}
"""


def _asset(name):
    root = getattr(sys, "_MEIPASS", str(Path(__file__).resolve().parents[1]))
    return os.path.join(root, "assets", name)


class Bridge(QObject):
    progress = Signal(int, int, str)
    log = Signal(str)
    finished = Signal(object)
    failed = Signal(str)


class Window(QMainWindow):
    def __init__(self):
        super().__init__()
        self.setWindowTitle(f"GHOSTED — {BUILD_VERSION}")
        self.setWindowIcon(QIcon(_asset("ghosted.ico")))
        self.resize(1320, 820)
        self.setMinimumSize(1040, 680)
        self.blog = None
        self.candidates = []
        self._window_settings = QSettings("SnapSmack", "GHOSTED")
        geometry = self._window_settings.value("window/normal_geometry")
        if geometry:
            self.restoreGeometry(geometry)
        self._restore_maximized = self._window_settings.value("window/maximized", False, type=bool)
        self.entries = {}
        self.engine = None
        self.store = None
        self.bridge = Bridge()
        self.bridge.progress.connect(self._progress)
        self.bridge.finished.connect(self._finished)
        self.bridge.failed.connect(self._failed)
        self._build()
        self._load_profiles()
        self.bridge.log.connect(self.activity.append)
        if self._restore_maximized:
            QTimer.singleShot(0, self.showMaximized)

    def _build(self):
        root = QWidget()
        outer = QVBoxLayout(root)
        outer.setContentsMargins(0, 0, 0, 0)
        outer.setSpacing(0)

        header = QFrame()
        header.setObjectName("header")
        row = QHBoxLayout(header)
        row.setContentsMargins(22, 14, 22, 14)
        brand = QLabel("GHOSTED")
        brand.setObjectName("brand")
        row.addWidget(brand)
        row.addWidget(QLabel("Ghost → SMACKTALK"))
        row.addStretch(1)
        self.folder_btn = QPushButton("EXPORT FOLDER")
        self.folder_btn.clicked.connect(self._choose_folder)
        row.addWidget(self.folder_btn)
        self.source_btn = QPushButton("GHOST EXPORT")
        self.source_btn.clicked.connect(self._choose)
        row.addWidget(self.source_btn)
        self.help_btn = QPushButton("Help (F1)")
        row.addWidget(self.help_btn)
        outer.addWidget(header)
        import snap_help
        self._help_shortcut, _open_help = snap_help.bind_f1_qt(
            self, snap_help.TOOL_HELP_TOPICS["ghosted"], title="GHOSTED — Help", stylesheet=STYLE
        )
        self.help_btn.clicked.connect(_open_help)

        body = QSplitter()
        left = QFrame()
        ll = QVBoxLayout(left)
        ll.setContentsMargins(18, 18, 9, 18)
        ll.addWidget(QLabel("SOURCE ARCHIVE"))
        self.feed_combo = QComboBox()
        self.feed_combo.currentIndexChanged.connect(self._feed_changed)
        ll.addWidget(self.feed_combo)
        self.source_info = QLabel("Choose a Ghost JSON export, ZIP archive, or extracted folder.")
        self.source_info.setObjectName("muted")
        self.source_info.setWordWrap(True)
        ll.addWidget(self.source_info)
        ll.addWidget(QLabel("WHAT MOVES"))
        self.list = QListWidget()
        self.list.currentItemChanged.connect(self._preview)
        ll.addWidget(self.list, 1)
        body.addWidget(left)

        middle = QFrame()
        ml = QVBoxLayout(middle)
        ml.setContentsMargins(9, 18, 9, 18)
        ml.addWidget(QLabel("SOURCE PREVIEW"))
        self.preview = QTextBrowser()
        ml.addWidget(self.preview, 1)
        body.addWidget(middle)

        right = QFrame()
        rl = QVBoxLayout(right)
        rl.setContentsMargins(9, 18, 18, 18)
        rl.addWidget(QLabel("DESTINATION"))
        self.profile = QComboBox()
        self.profile.currentIndexChanged.connect(self._profile_changed)
        rl.addWidget(self.profile)
        self.profile_warning = QLabel()
        self.profile_warning.setTextFormat(Qt.TextFormat.PlainText)
        self.profile_warning.setWordWrap(True)
        rl.addWidget(self.profile_warning)
        self.key = QLineEdit()
        self.key.setEchoMode(QLineEdit.Password)
        self.key.setPlaceholderText("BLOGGER FLOGGER / SMACKTALK migration key")
        rl.addWidget(self.key)
        save_key = QPushButton("SAVE KEY SECURELY")
        save_key.clicked.connect(self._save_key)
        rl.addWidget(save_key)
        self.preserve = QCheckBox("Preserve published state (default is drafts)")
        rl.addWidget(self.preserve)
        self.media = QCheckBox("Import feature & inline images into SNAPSMACK")
        self.media.setChecked(True)
        rl.addWidget(self.media)
        self.test_btn = QPushButton("TEST DESTINATION")
        self.test_btn.clicked.connect(self._test)
        rl.addWidget(self.test_btn)
        self.dry_btn = QPushButton("DRY RUN")
        self.dry_btn.clicked.connect(self._dry_run)
        rl.addWidget(self.dry_btn)
        self.status = QLabel("No destination tested.")
        self.status.setObjectName("muted")
        self.status.setWordWrap(True)
        rl.addWidget(self.status)
        rl.addStretch(1)
        self.run_btn = QPushButton("GHOST IT")
        self.run_btn.setObjectName("primary")
        self.run_btn.setEnabled(False)
        self.run_btn.clicked.connect(self._run)
        rl.addWidget(self.run_btn)
        body.addWidget(right)
        body.setSizes([350, 610, 360])
        outer.addWidget(body, 1)

        footer = QFrame()
        fl = QVBoxLayout(footer)
        fl.setContentsMargins(22, 10, 22, 14)
        self.progress = QProgressBar()
        self.progress.setRange(0, 100)
        fl.addWidget(self.progress)
        self.activity = QTextEdit()
        self.activity.setReadOnly(True)
        self.activity.setMaximumHeight(95)
        fl.addWidget(self.activity)
        outer.addWidget(footer)
        self.setCentralWidget(root)

    def _load_profiles(self):
        self.profiles, skipped = snap_connections.connection_inventory("bloggerflogger")
        self.profile_warning.setText(snap_profiles.skipped_profile_message(skipped))
        self.profile_warning.setVisible(bool(skipped))
        self.profile.clear()
        for profile in self.profiles:
            self.profile.addItem(profile["name"], profile)
        self._profile_changed()

    def _profile_changed(self):
        profile = self.profile.currentData()
        self.key.setText((profile or {}).get("api_key", ""))
        self.status.setText("Destination not tested.")
        self.run_btn.setEnabled(False)

    def _save_key(self):
        profile = self.profile.currentData()
        key = self.key.text().strip()
        if not profile or not key:
            QMessageBox.warning(self, "Missing connection", "Choose a destination and enter its migration key.")
            return
        if snap_native_creds and snap_native_creds.set_site(profile["site_url"], "bloggerflogger", key):
            self.status.setText("Key saved in Windows Credential Manager.")
        else:
            snap_creds.set_site(profile["site_url"], "api_key_bloggerflogger", key)
            self.status.setText("Key saved in the shared encrypted credential vault.")
        # Otherwise choosing another site and coming back shows the old key.
        self.profile.setItemData(self.profile.currentIndex(), {**profile, "api_key": key})

    def _choose(self):
        path, _ = QFileDialog.getOpenFileName(
            self, "Choose Ghost Export", "", "Ghost export (*.json *.zip);;All files (*)"
        )
        if path:
            self._load_source(path)

    def _choose_folder(self):
        path = QFileDialog.getExistingDirectory(self, "Choose extracted Ghost export folder")
        if path:
            self._load_source(path)

    def _load_source(self, path):
        try:
            self.candidates = discover_archives(path)
            if not self.candidates:
                raise ValueError("No Ghost JSON export was found.")
            self.feed_combo.clear()
            for candidate in self.candidates:
                self.feed_combo.addItem(candidate.label)
            self._feed_changed(0)
        except Exception as exc:
            QMessageBox.critical(self, "Could not open Ghost export", str(exc))

    def _feed_changed(self, index=0):
        if index < 0 or index >= len(self.candidates):
            return
        # If this one cannot be read, the one before it must not be imported instead.
        self.blog = None
        self.entries = {}
        self.list.clear()
        self.preview.clear()
        try:
            raw, media_root, zip_path = read_candidate(self.candidates[index])
            self.blog = parse_ghost_json(
                raw, source_name=self.candidates[index].path.stem,
                media_root=media_root, zip_path=zip_path,
            )
            self.entries = {e.source_id: e for e in self.blog.entries}
            for entry in self.blog.entries:
                item = QListWidgetItem(f"{entry.kind.upper()}  ·  {entry.title} ({entry.slug})")
                item.setData(Qt.UserRole, entry.source_id)
                item.setFlags(item.flags() | Qt.ItemIsUserCheckable)
                item.setCheckState(Qt.Checked)
                self.list.addItem(item)
            counts = self.blog.counts()
            self.source_info.setText(
                f"{self.blog.title}\n"
                f"{counts['posts']} posts · {counts['pages']} pages · "
                f"{counts['images']} images · {counts['tags']} tags\n"
                f"Leftover Ghost cards: {counts['leftover_cards']}"
            )
            if self.list.count():
                self.list.setCurrentRow(0)
        except Exception as exc:
            self.source_info.setText("This export could not be read.")
            self.run_btn.setEnabled(False)
            QMessageBox.critical(self, "Could not read Ghost export", str(exc))

    def _preview(self, item, _old):
        if not item:
            return
        entry = self.entries.get(item.data(Qt.UserRole))
        if not entry:
            self.preview.setHtml("")
            return
        banner = ""
        if entry.leftover_cards:
            items = "".join(f"<li><b>{lc.kind}</b>: {lc.detail}</li>" for lc in entry.leftover_cards)
            banner = f"<div style='background:#231b12;border:1px solid #9a6b2f;padding:8px;margin-bottom:10px'><b>Leftover Ghost cards:</b><ul>{items}</ul></div>"
        meta = f"<p style='color:#8e9b8d'>Slug: <code>{entry.slug}</code> · Date: {entry.published} · Tags: {', '.join(entry.tags) or 'none'}</p>"
        self.preview.setHtml(banner + meta + entry.content_html)

    def _selected_ids(self) -> set[str]:
        return {
            self.list.item(i).data(Qt.UserRole)
            for i in range(self.list.count())
            if self.list.item(i).checkState() == Qt.Checked
        }

    def _client(self):
        profile = self.profile.currentData()
        if not profile:
            raise RuntimeError("Choose a SNAPSMACK destination.")
        return DestinationClient(profile["site_url"], self.key.text().strip())

    def _test(self):
        try:
            result = self._client().preflight()
            compatible = result.get("compatible")
            self.status.setText(
                f"Mode: {result.get('site_mode')} · Content: {result.get('content_count')} · "
                + ("Ready." if result.get("import_authorized") else "Import authorization required.")
            )
            self.run_btn.setEnabled(bool(compatible and result.get("import_authorized")
                                         and self.blog and not self.engine))
        except Exception as exc:
            self.status.setText(str(exc))
            self.run_btn.setEnabled(False)

    def _dry_run(self):
        if not self.blog:
            QMessageBox.information(self, "No Ghost export", "Load a Ghost export first.")
            return
        selected = self._selected_ids()
        engine = ImportEngine(self.blog, None, None)
        dry = engine.dry_run(selected, check_remote=False)
        self.activity.append(
            f"DRY RUN — {dry['posts']} posts, {dry['pages']} pages, "
            f"{dry['images']} images, {dry['tags']} tags, "
            f"{dry['leftover_cards']} leftover Ghost cards."
        )
        for detail in dry["leftover_details"]:
            self.activity.append(f"  WARN: {detail}")
        QMessageBox.information(
            self, "Dry Run",
            f"Posts: {dry['posts']}\nPages: {dry['pages']}\n"
            f"Images: {dry['images']}\nTags: {dry['tags']}\n"
            f"Leftover Ghost cards: {dry['leftover_cards']}",
        )

    def _run(self):
        if self.engine or not self.blog:
            return
        selected = self._selected_ids()
        if not selected:
            QMessageBox.warning(self, "Nothing selected", "Select at least one post or page.")
            return
        profile = self.profile.currentData()
        token = hashlib.sha256((self.blog.source_id + profile["site_url"]).encode()).hexdigest()[:20]
        job_dir = Path(snap_home.config_dir("ghosted"), "jobs", token)
        job_dir.mkdir(parents=True, exist_ok=True)
        # The owner may open another export or pick another site meanwhile.
        blog = self.blog
        self._run_site = profile["site_url"]
        self.store = JobStore(job_dir / "job.sqlite")
        self.engine = engine = ImportEngine(
            blog, self._client(), self.store,
            preserve_published=self.preserve.isChecked(),
            fetch_media=self.media.isChecked(),
            on_progress=lambda d, t, m: self.bridge.progress.emit(d, t, m),
            on_log=self.bridge.log.emit,
        )
        self.run_btn.setEnabled(False)
        self.activity.append("Import started.")

        def work():
            try:
                self.bridge.finished.emit((engine.run(selected), job_dir, blog))
            except Exception as exc:
                self.bridge.failed.emit(str(exc))

        threading.Thread(target=work, daemon=True).start()

    def _progress(self, done, total, message):
        self.progress.setValue(int(done * 100 / max(1, total)))
        self.activity.append(f"{done}/{total} — {message}")

    def _finished(self, payload):
        result, job_dir, blog = payload
        self.engine = None
        self.run_btn.setEnabled(self._still_the_tested_site())
        _manifest, report = write_report(
            job_dir, blog, result["summary"], [*result["not_imported"], *blog.warnings])
        self.activity.append(f"Finished. Report: {report}")
        QMessageBox.information(
            self, "Ghosting complete",
            f"Reconciliation: {result['summary']}\n\nReport:\n{report}",
        )
        if self.store:
            self.store.close()
            self.store = None

    def _still_the_tested_site(self) -> bool:
        profile = self.profile.currentData() or {}
        return bool(self.blog) and profile.get("site_url") == self._run_site

    def _failed(self, message):
        self.engine = None
        self.run_btn.setEnabled(self._still_the_tested_site())
        self.activity.append("STOPPED — " + message)
        QMessageBox.critical(self, "Import stopped safely", message)
        if self.store:
            self.store.close()
            self.store = None

    def closeEvent(self, event):
        if self.engine:
            answer = QMessageBox.question(
                self, "Import is running", "Stop safely and close?",
                QMessageBox.Yes | QMessageBox.No, QMessageBox.No,
            )
            if answer != QMessageBox.Yes:
                event.ignore()
                return
            self.engine.cancel()
        if self.store:
            self.store.close()
        if not self.isMinimized():
            self._window_settings.setValue("window/maximized", self.isMaximized())
            if not self.isMaximized():
                self._window_settings.setValue("window/normal_geometry", self.saveGeometry())
            self._window_settings.sync()
        event.accept()


def run():
    app = QApplication.instance() or QApplication(sys.argv)
    app.setStyle("Fusion")
    app.setStyleSheet(STYLE)
    app.setApplicationName("GHOSTED")
    app.setWindowIcon(QIcon(_asset("ghosted.ico")))
    window = Window()
    window.show()
    return app.exec()

# ===== SNAPSMACK EOF =====
