"""Web traffic & log controls for the TRAFFIC COP window.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
import ftplib
from threading import Event, Thread
from types import SimpleNamespace

from PySide6.QtCore import Signal
from PySide6.QtWidgets import (
    QCheckBox, QComboBox, QFileDialog, QFormLayout, QHBoxLayout, QInputDialog,
    QLineEdit, QMessageBox, QPlainTextEdit, QPushButton, QSpinBox, QWidget, QVBoxLayout,
)

from .report import scrub
from .web_sources import run_web


class WebTab(QWidget):
    result_ready = Signal(str)
    question_ready = Signal(str, str, object)

    def __init__(self):
        super().__init__()
        layout = QVBoxLayout(self)
        self.form = QFormLayout()
        layout.addLayout(self.form)
        self.source = QComboBox()
        for name, key in (
            ('SFTP', 'sftp'), ('FTP over TLS', 'ftps'), ('Plain FTP', 'ftp'),
            ('Local log folder', 'local'), ('PROX VOX', 'proxvox'),
        ):
            self.source.addItem(name, key)
        self.form.addRow('Source', self.source)

        self.site = QLineEdit()
        self.site.setPlaceholderText('example.com')
        self.form.addRow('Site domain', self.site)
        self.host = QLineEdit()
        self.form.addRow('Server host', self.host)
        self.user = QLineEdit()
        self.form.addRow('Login', self.user)
        self.profile = QLineEdit()
        self.form.addRow('Existing SUYB profile', self.profile)
        self.port = QSpinBox()
        self.port.setRange(0, 65535)
        self.port.setSpecialValueText('Default')
        self.form.addRow('Port', self.port)
        self.trust = QCheckBox('Ask me to verify an untrusted certificate')
        self.form.addRow('FTPS certificate', self.trust)
        self.container = QSpinBox()
        self.container.setRange(0, 999999)
        self.form.addRow('Container ID', self.container)
        self.proxvox_dir = QLineEdit()
        self.form.addRow('Authorized PROX VOX client folder', self.proxvox_dir)

        folder_row = QWidget()
        folder_layout = QHBoxLayout(folder_row)
        folder_layout.setContentsMargins(0, 0, 0, 0)
        self.directory = QLineEdit()
        self.directory.setPlaceholderText('Automatic on the server, or enter a log folder')
        folder_layout.addWidget(self.directory)
        self.browse = QPushButton('Browse…')
        self.browse.clicked.connect(self.pick_directory)
        folder_layout.addWidget(self.browse)
        self.form.addRow('Log directory', folder_row)

        cf_row = QWidget()
        cf_layout = QHBoxLayout(cf_row)
        cf_layout.setContentsMargins(0, 0, 0, 0)
        self.cloudflare_file = QLineEdit()
        self.cloudflare_file.setPlaceholderText('Optional Cloudflare JSON/CSV export')
        cf_layout.addWidget(self.cloudflare_file)
        self.cf_browse = QPushButton('Browse…')
        self.cf_browse.clicked.connect(self.pick_cloudflare)
        cf_layout.addWidget(self.cf_browse)
        self.form.addRow('Cloudflare export', cf_row)

        self.days = QSpinBox()
        self.days.setRange(0, 3650)
        self.days.setSpecialValueText('All dates')
        self.days.setValue(30)
        self.form.addRow('Days to analyse', self.days)
        self.max_file_mb = QSpinBox()
        self.max_file_mb.setRange(0, 2048)
        self.max_file_mb.setSpecialValueText('Unlimited')
        self.max_file_mb.setValue(128)
        self.form.addRow('Max remote file (MiB)', self.max_file_mb)
        self.identify = QCheckBox('Show site, safe routes and referrers')
        self.form.addRow('Report', self.identify)

        self.run = QPushButton('ANALYSE WEB LOGS')
        self.run.setObjectName('primary')
        self.run.clicked.connect(self.start)
        layout.addWidget(self.run)

        self.receipt = QPlainTextEdit()
        self.receipt.setReadOnly(True)
        layout.addWidget(self.receipt, 1)
        self.result_ready.connect(self.finished)
        self.question_ready.connect(self.ask)
        self.source.currentIndexChanged.connect(self.update_fields)
        self.update_fields()

    def update_fields(self):
        key = self.source.currentData()
        self.form.setRowVisible(self.host, key != 'local')
        for field in (self.user, self.profile, self.port):
            self.form.setRowVisible(field, key not in ('local', 'proxvox'))
        for field in (self.container, self.proxvox_dir):
            self.form.setRowVisible(field, key == 'proxvox')
        self.form.setRowVisible(self.trust, key == 'ftps')
        self.browse.setVisible(key == 'local')

    def pick_directory(self):
        selected = QFileDialog.getExistingDirectory(self, 'Choose the site log directory')
        if selected:
            self.directory.setText(selected)

    def pick_cloudflare(self):
        selected, _ = QFileDialog.getOpenFileName(
            self, 'Choose Cloudflare Analytics/Log export', '', 'Data files (*.json *.ndjson *.csv);;All files (*.*)'
        )
        if selected:
            self.cloudflare_file.setText(selected)

    def ask(self, purpose, message, answer):
        if purpose == 'secret':
            value, accepted = QInputDialog.getText(self, message, message, QLineEdit.EchoMode.Password)
            answer['value'] = value if accepted else ''
        else:
            answer['value'] = QMessageBox.warning(
                self, 'Confirm server connection', message,
                QMessageBox.StandardButton.Yes | QMessageBox.StandardButton.Cancel,
                QMessageBox.StandardButton.Cancel,
            ) == QMessageBox.StandardButton.Yes
        answer['event'].set()

    def request(self, purpose, message):
        response = {'value': None, 'event': Event()}
        self.question_ready.emit(purpose, message, response)
        response['event'].wait()
        return response['value']

    def start(self):
        key = self.source.currentData()
        self.run.setEnabled(False)
        self.receipt.setPlainText('Reading the selected site’s web logs…')
        server = key != 'local'
        direct = key not in ('local', 'proxvox')
        args = SimpleNamespace(
            source=key,
            site=self.site.text().strip(),
            directory=self.directory.text().strip(),
            host=self.host.text().strip() if server else '',
            user=self.user.text().strip() if direct else '',
            profile=self.profile.text().strip() if direct else '',
            port=self.port.value() if direct else 0,
            trust_certificate=key == 'ftps' and self.trust.isChecked(),
            proxvox_dir=self.proxvox_dir.text().strip(),
            container=self.container.value(),
            access_file=[], error_file=[], error_utc_offset=0, sftp_key='',
            days=self.days.value(), max_file_mb=self.max_file_mb.value(),
            cloudflare_file=[self.cloudflare_file.text().strip()] if self.cloudflare_file.text().strip() else [],
            cloudflare_zone='',
            identify=self.identify.isChecked(),
            confirm_host=lambda message, _: self.request('confirmation', message),
            prompt_secret=lambda message: self.request('secret', message),
        )
        Thread(target=self.read, args=(args,), daemon=True).start()

    def read(self, args):
        try:
            _, text = run_web(args)
        except (ValueError, RuntimeError, OSError, ftplib.Error, ImportError) as exc:
            text = 'Could not read web logs. ' + scrub(str(exc))
        self.result_ready.emit(text)

    def finished(self, text):
        self.receipt.setPlainText(text)
        self.run.setEnabled(True)


# ===== SNAPSMACK EOF =====
