"""KEYS PLEASE fleet key status, revoke/delete actions and audit."""

import os
import sys

from PySide6.QtCore import Qt, QThread
from PySide6.QtWidgets import (
    QFrame, QHBoxLayout, QHeaderView, QLabel, QLineEdit,
    QListWidget, QMainWindow, QPushButton, QTableWidget, QTableWidgetItem,
    QVBoxLayout, QWidget,
)

from _version import BUILD_VERSION
from keysplease_core.audit_log import append_action_record, mark_live_audit
from keysplease_core.models import SiteKeyRecord


class _SiteTask(QThread):
    def __init__(self, operation, parent):
        super().__init__(parent)
        self.operation = operation
        self.result = None
        self.error = None

    def run(self):
        try:
            self.result = self.operation()
        except Exception as exc:
            self.error = exc
        finally:
            self.operation = None


KEY_ACTIONS_UNAVAILABLE = "Use the site's API Keys page to create, revoke or delete keys."


class MainWindow(QMainWindow):
    """Read the fleet and run confirmed key actions with step-up authentication."""

    def __init__(self, provider, log_path: str = None, *, background: bool = True, key_actions_available: bool = False):
        super().__init__()
        self.setWindowTitle(f"KEYS PLEASE — build {BUILD_VERSION}")
        self.resize(1220, 820)
        self.setMinimumSize(940, 640)

        self._provider = provider
        self._log_path = log_path
        self._background = background
        self._key_actions_available = key_actions_available
        self._task = None
        self._task_finished = None
        self._rows: list[SiteKeyRecord | None] = []
        self._batch_action: str = ""  # "revoke" or "delete"
        self._batch_items: list[SiteKeyRecord] = []

        central = QWidget()
        root = QVBoxLayout(central)
        root.setContentsMargins(0, 0, 0, 0)
        root.setSpacing(0)

        # Header
        header = QFrame()
        header.setObjectName("HeaderBar")
        h_row = QHBoxLayout(header)
        h_row.setContentsMargins(16, 10, 16, 10)
        h_row.setSpacing(10)
        title = QLabel("KEYS PLEASE")
        title.setObjectName("AppTitle")
        h_row.addWidget(title)
        self.status_lbl = QLabel("Reading discovered sites…")
        self.status_lbl.setObjectName("Muted")
        self.status_lbl.setTextFormat(Qt.PlainText)
        self.status_lbl.setWordWrap(True)
        h_row.addWidget(self.status_lbl, 1)
        self.refresh_btn = QPushButton("Refresh")
        self.refresh_btn.setObjectName("Primary")
        self.refresh_btn.clicked.connect(self.refresh_keys)
        h_row.addWidget(self.refresh_btn)
        self.help_btn = QPushButton("Help (F1)")
        h_row.addWidget(self.help_btn)
        root.addWidget(header)

        shared_dir = os.path.normpath(os.path.join(os.path.dirname(__file__), "..", "..", "_shared"))
        if os.path.isdir(shared_dir) and shared_dir not in sys.path:
            sys.path.insert(0, shared_dir)
        import snap_help
        self._help_shortcut, _open_help = snap_help.bind_f1_qt(
            self, snap_help.TOOL_HELP_TOPICS["keysplease"], title="KEYS PLEASE — Help"
        )
        self.help_btn.clicked.connect(_open_help)

        # Session-only step-up auth bar (never persisted)
        auth_bar = QFrame()
        auth_bar.setObjectName("SummaryBar")
        a_row = QHBoxLayout(auth_bar)
        a_row.setContentsMargins(16, 8, 16, 8)
        a_row.setSpacing(10)
        a_row.addWidget(QLabel("Session Password:"))
        self.pw_input = QLineEdit()
        self.pw_input.setEchoMode(QLineEdit.Password)
        self.pw_input.setPlaceholderText("Typed per session (never stored)")
        a_row.addWidget(self.pw_input, 1)
        a_row.addWidget(QLabel("TOTP:"))
        self.totp_input = QLineEdit()
        self.totp_input.setMaxLength(6)
        self.totp_input.setMaximumWidth(95)
        self.totp_input.setPlaceholderText("123456")
        a_row.addWidget(self.totp_input)
        self.clear_auth_btn = QPushButton("Clear Session Auth")
        self.clear_auth_btn.clicked.connect(self.clear_session_auth)
        a_row.addWidget(self.clear_auth_btn)
        root.addWidget(auth_bar)

        # Key ledger table (multi-row selection for batch preview)
        self.table = QTableWidget(0, 9)
        self.table.setHorizontalHeaderLabels([
            "Site", "Label", "Type", "Prefix", "Created", "Expires",
            "Last Used", "State", "Attention Flags",
        ])
        self.table.setEditTriggers(QTableWidget.NoEditTriggers)
        self.table.setSelectionBehavior(QTableWidget.SelectRows)
        self.table.setSelectionMode(QTableWidget.ExtendedSelection)
        self.table.verticalHeader().setVisible(False)
        hdr = self.table.horizontalHeader()
        hdr.setSectionResizeMode(QHeaderView.ResizeToContents)
        hdr.setSectionResizeMode(8, QHeaderView.Stretch)
        self.table.itemSelectionChanged.connect(self._sync_selection_actions)
        root.addWidget(self.table, 1)

        # Batch preview and confirmation.
        actions = QFrame()
        actions.setObjectName("SummaryBar")
        p_col = QVBoxLayout(actions)
        p_col.setContentsMargins(16, 10, 16, 12)
        p_col.setSpacing(8)

        actions_row = QHBoxLayout()
        guidance = "Create keys on the site's API Keys page." if key_actions_available else KEY_ACTIONS_UNAVAILABLE
        actions_row.addWidget(QLabel(guidance), 1)

        self.preview_revoke_btn = QPushButton("Preview Revoke Selected")
        self.preview_revoke_btn.clicked.connect(lambda: self.preview_batch("revoke"))
        actions_row.addWidget(self.preview_revoke_btn)

        self.preview_delete_btn = QPushButton("Preview Delete Selected (Revoked Only)")
        self.preview_delete_btn.setEnabled(False)
        self.preview_delete_btn.clicked.connect(lambda: self.preview_batch("delete"))
        actions_row.addWidget(self.preview_delete_btn)

        self.rotate_fleet_btn = QPushButton("Rotate Fleet Login Address")
        self.rotate_fleet_btn.clicked.connect(self.rotate_fleet_login_address)
        actions_row.addWidget(self.rotate_fleet_btn)
        p_col.addLayout(actions_row)

        self.preview_list = QListWidget()
        self.preview_list.setMaximumHeight(110)
        p_col.addWidget(self.preview_list)

        confirm_row = QHBoxLayout()
        self.confirm_prompt_lbl = QLabel("Select keys and preview a batch action:")
        confirm_row.addWidget(self.confirm_prompt_lbl)
        self.confirm_input = QLineEdit()
        self.confirm_input.setPlaceholderText("Typed confirmation required")
        self.confirm_input.textChanged.connect(self._sync_execute_btn)
        confirm_row.addWidget(self.confirm_input, 1)
        self.execute_btn = QPushButton("Execute Batch")
        self.execute_btn.setObjectName("Danger")
        self.execute_btn.setEnabled(False)
        self.execute_btn.clicked.connect(self.execute_batch)
        confirm_row.addWidget(self.execute_btn)
        p_col.addLayout(confirm_row)
        for control in (self.preview_revoke_btn, self.preview_delete_btn):
            control.setToolTip(KEY_ACTIONS_UNAVAILABLE if not key_actions_available else "")
        for control in (self.preview_list, self.confirm_prompt_lbl, self.confirm_input, self.execute_btn):
            control.setVisible(key_actions_available)

        root.addWidget(actions)
        self.setCentralWidget(central)
        self.refresh_keys()

    def clear_session_auth(self):
        self.pw_input.clear()
        self.totp_input.clear()

    def closeEvent(self, event):
        self.clear_session_auth()
        if self._task is not None:
            self.status_lbl.setText("The site request is still running.")
            event.ignore()
            return
        super().closeEvent(event)

    def _start_task(self, operation, finished):
        if self._task is not None:
            return None
        if not self._background:
            try:
                result = operation()
            except Exception as exc:
                return finished(None, exc)
            return finished(result, None)
        self._task_finished = finished
        self._task = _SiteTask(operation, self)
        self._task.finished.connect(self._finish_task)
        self._sync_selection_actions()
        self._task.start()
        return None

    def _finish_task(self):
        task, done = self._task, self._task_finished
        self._task = self._task_finished = None
        done(task.result, task.error)
        task.deleteLater()
        self._sync_selection_actions()

    def refresh_keys(self, _checked=False, *, notice=""):
        if self._task is not None:
            return
        self._batch_items = []
        self.preview_list.clear()
        self.confirm_input.clear()
        self.status_lbl.setText("Reading discovered sites…")
        self._start_task(self._provider.list_keys, lambda records, error: self._draw_keys(records, error, notice))

    def _draw_keys(self, records, error, notice):
        self.table.clearSelection()
        self.table.setRowCount(0)
        self._rows = []
        if error:
            self.status_lbl.setText(f"Fleet not read: {error}")
            self._sync_selection_actions()
            return
        for rec in records:
            self._add_row(rec, (
                rec.site_name,
                rec.label,
                rec.key_type,
                rec.key_prefix,
                rec.created_at,
                rec.expires_at or "Never",
                rec.last_used_at or "Never",
                "ACTIVE" if rec.is_active else "REVOKED",
                ", ".join(rec.flags) if rec.flags else "OK",
            ))
        reads = self._provider.site_reads
        for read in reads:
            if read.count:
                continue
            state = "NOT READ" if read.error else "NO KEYS"
            self._add_row(None, (read.site_name, "", "", "", "", "", "", state, read.error))
        if not reads:
            summary = "No discovered sites. Run discovery in SNAP HQ."
        else:
            unread = sum(bool(read.error) for read in reads)
            summary = f"{len(records)} keys · {unread} of {len(reads)} sites not read"
        self.status_lbl.setText(f"{notice} · {summary}" if notice else summary)
        self._sync_selection_actions()

    def _add_row(self, record, values):
        row = self.table.rowCount()
        self._rows.append(record)
        self.table.insertRow(row)
        for col, value in enumerate(values):
            item = QTableWidgetItem(str(value))
            if record is None:
                item.setFlags(item.flags() & ~Qt.ItemIsSelectable)
            self.table.setItem(row, col, item)

    def selected_records(self) -> list[SiteKeyRecord]:
        rows = sorted({idx.row() for idx in self.table.selectionModel().selectedRows()})
        return [self._rows[r] for r in rows if 0 <= r < len(self._rows) and self._rows[r] is not None]

    def _sync_selection_actions(self):
        sel = self.selected_records()
        ready = self._task is None
        # SS-1400: Delete is ONLY offered when every selected key is already revoked.
        can_delete = self._key_actions_available and ready and bool(sel) and all(not r.is_active for r in sel)
        self.preview_delete_btn.setEnabled(can_delete)
        self.preview_revoke_btn.setEnabled(self._key_actions_available and ready and any(r.is_active for r in sel))
        self.refresh_btn.setEnabled(ready)
        self.rotate_fleet_btn.setEnabled(ready)
        self._sync_execute_btn()

    def preview_batch(self, action: str) -> list[SiteKeyRecord]:
        if not self._key_actions_available:
            return []
        sel = self.selected_records()
        self._batch_action = action
        if action == "delete":
            # SS-1400: refuse active keys from delete batch
            self._batch_items = [r for r in sel if not r.is_active]
        else:
            self._batch_items = [r for r in sel if r.is_active]

        self.preview_list.clear()
        for r in self._batch_items:
            self.preview_list.addItem(
                f"{action.upper()} · {r.site_name} · {r.key_type} ({r.key_prefix}…)"
            )
        n = len(self._batch_items)
        verb = "DELETE" if action == "delete" else "REVOKE"
        self.confirm_prompt_lbl.setText(f"Type {verb} {n} KEYS to confirm:")
        self.confirm_input.clear()
        self._sync_execute_btn()
        return list(self._batch_items)

    def _expected_confirm(self) -> str:
        verb = "DELETE" if self._batch_action == "delete" else "REVOKE"
        return f"{verb} {len(self._batch_items)} KEYS"

    def _sync_execute_btn(self):
        ok = (
            self._key_actions_available
            and self._task is None
            and bool(self._batch_items)
            and self.confirm_input.text().strip() == self._expected_confirm()
        )
        self.execute_btn.setEnabled(ok)

    def execute_batch(self):
        if not self.execute_btn.isEnabled():
            return 0
        pw = self.pw_input.text()
        totp = self.totp_input.text().strip()
        if not pw.strip() or not (len(totp) == 6 and totp.isascii() and totp.isdigit()):
            self.status_lbl.setText("Enter the site's password and a six-digit authenticator code.")
            return 0
        items, action = list(self._batch_items), self._batch_action
        self._batch_items = []
        self.preview_list.clear()
        self.confirm_input.clear()
        self.clear_session_auth()
        self.status_lbl.setText(f"Waiting for the site to confirm {action}…")
        return self._start_task(lambda: self._run_batch(items, action, pw, totp), self._batch_done)

    def _run_batch(self, items, action, password, totp):
        mark_live_audit(self._log_path)
        change = self._provider.delete_key if action == "delete" else self._provider.revoke_key
        count = 0
        problem = ""
        for rec in items:
            try:
                outcome = change(rec, password, totp)
                count += 1
            except Exception as exc:
                problem = f"{rec.site_name}: {exc}"
                outcome = str(exc)
            try:
                append_action_record(
                    action=action,
                    site_url=rec.site_url,
                    key_id=rec.key_id,
                    key_type=rec.key_type,
                    key_prefix=rec.key_prefix,
                    outcome=outcome,
                    log_path=self._log_path,
                )
            except OSError:
                problem = (problem + " " if problem else "") + "Could not write the local audit log."
            if problem:
                break
        return count, problem

    def _batch_done(self, result, error):
        if error:
            self.status_lbl.setText(f"Action could not start: {error}")
            return 0
        count, problem = result
        notice = f"{count} change(s) verified"
        if problem:
            notice += f" · {problem}"
        self.refresh_keys(notice=notice)
        return count

    def rotate_fleet_login_address(self):
        from keysplease_core.fleet_login import generate_fleet_login_slug, save_to_keepassxc
        from PySide6.QtWidgets import QInputDialog, QMessageBox

        pw = self.pw_input.text()
        totp = self.totp_input.text().strip()
        if not pw.strip() or not (len(totp) == 6 and totp.isascii() and totp.isdigit()):
            QMessageBox.warning(self, "Step-Up Required", "Enter the hub password and a six-digit authenticator code first.")
            return

        choices = [read.site_url for read in self._provider.site_reads]
        if not choices:
            QMessageBox.warning(self, "No Discovered Sites", "Run discovery in SNAP HQ and refresh first.")
            return
        hub_url, ok = QInputDialog.getItem(self, "Rotate Fleet Login Address", "Hub URL:", choices, 0, False)
        if not ok:
            return
        slug = generate_fleet_login_slug(24)
        self.clear_session_auth()

        def finished(res, error):
            if error:
                QMessageBox.critical(self, "Fleet Rotation Failed", str(error))
                return
            self.status_lbl.setText(f"Fleet login rotated on {hub_url}.")
            kdbx, save = QInputDialog.getText(
                self, "Fleet Login Rotated",
                f"New address:\n{hub_url}/{slug}\n\nEnter a .kdbx path to save it in KeePassXC, or leave it blank:",
            )
            if save and kdbx.strip():
                saved, message = save_to_keepassxc(kdbx.strip(), f"SnapSmack Fleet ({hub_url})", hub_url, slug)
                if not saved:
                    QMessageBox.warning(self, "KeePassXC", message)

        self._start_task(lambda: self._provider.rotate_login(hub_url, slug, pw, totp), finished)


# ===== SNAPSMACK EOF =====
