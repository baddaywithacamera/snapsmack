"""Web traffic & log controls for the TRAFFIC COP window.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
from datetime import datetime
import ftplib
from threading import Event, Thread
from types import SimpleNamespace

from PySide6.QtCore import Qt, Signal
from PySide6.QtWidgets import (
    QCheckBox, QComboBox, QFileDialog, QFormLayout, QFrame, QGridLayout,
    QHBoxLayout, QInputDialog, QLabel, QLineEdit, QMessageBox,
    QPlainTextEdit, QPushButton, QScrollArea, QSpinBox, QVBoxLayout, QWidget,
)

from .report import scrub
from .site_lookup import (
    discover_container_for_domain,
    find_proxvox_dir,
    load_container_cache,
    load_site_catalog,
)
from .web_sources import run_web


def _stat_card(title: str, value: str, subtitle: str) -> QFrame:
    card = QFrame()
    card.setStyleSheet(
        'QFrame { background: #101511; border: 1px solid #29342c; border-radius: 10px; padding: 10px; }'
    )
    box = QVBoxLayout(card)
    box.setSpacing(4)
    lbl_t = QLabel(title)
    lbl_t.setStyleSheet('color: #9ab09e; font-size: 11px; font-weight: 700; border: none; padding: 0;')
    lbl_v = QLabel(value)
    lbl_v.setStyleSheet('color: #63ef3d; font-size: 24px; font-weight: 800; border: none; padding: 0;')
    lbl_s = QLabel(subtitle)
    lbl_s.setWordWrap(True)
    lbl_s.setStyleSheet('color: #b7c4b9; font-size: 11px; border: none; padding: 0;')
    box.addWidget(lbl_t)
    box.addWidget(lbl_v)
    box.addWidget(lbl_s)
    return card


def _list_card(title: str, rows: list[str], empty_text: str) -> QFrame:
    card = QFrame()
    card.setStyleSheet(
        'QFrame { background: #101511; border: 1px solid #29342c; border-radius: 10px; padding: 10px; }'
    )
    box = QVBoxLayout(card)
    box.setSpacing(6)
    hdr = QLabel(title)
    hdr.setStyleSheet('color: #63ef3d; font-size: 12px; font-weight: 700; border: none; padding: 0;')
    box.addWidget(hdr)
    body = QLabel('\n'.join(rows) if rows else empty_text)
    body.setWordWrap(True)
    body.setTextInteractionFlags(Qt.TextSelectableByMouse)
    body.setStyleSheet('color: #e4ebe5; font-size: 12px; border: none; padding: 0;')
    box.addWidget(body)
    box.addStretch(1)
    return card


class WebTab(QWidget):
    result_ready = Signal(object, str)
    question_ready = Signal(str, str, object)
    container_found = Signal(object, str)

    def __init__(self):
        super().__init__()
        layout = QVBoxLayout(self)

        picker_row = QHBoxLayout()
        picker_lbl = QLabel('Site')
        picker_row.addWidget(picker_lbl)
        self.site_picker = QComboBox()
        self._known_sites, self._site_load_message = load_site_catalog()
        for entry in self._known_sites:
            self.site_picker.addItem(entry['label'], entry)
        self.site_picker.addItem('Custom / manual domain…', None)
        picker_row.addWidget(self.site_picker, 1)
        self.find_container_btn = QPushButton('Find Container')
        self.find_container_btn.clicked.connect(self.lookup_container)
        picker_row.addWidget(self.find_container_btn)
        layout.addLayout(picker_row)

        self.setup_status = QLabel()
        self.setup_status.setWordWrap(True)
        self.setup_status.setStyleSheet('color: #b7c4b9; font-size: 12px;')
        layout.addWidget(self.setup_status)

        self.form_host = QWidget()
        self.form_host.setVisible(False)
        self.form = QFormLayout(self.form_host)
        self.form.setContentsMargins(0, 0, 0, 0)
        layout.addWidget(self.form_host)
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
        self.form.addRow('Saved backup profile', self.profile)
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
        self.form.addRow('Largest log to read (MB)', self.max_file_mb)
        self.identify = QCheckBox('Show site, safe routes and referrers')
        self.form.addRow('Report', self.identify)

        btn_row = QHBoxLayout()
        self.run = QPushButton('ANALYSE WEB LOGS')
        self.run.setObjectName('primary')
        self.run.clicked.connect(self.start)
        btn_row.addWidget(self.run)
        self.setup_toggle = QPushButton('Advanced')
        self.setup_toggle.setCheckable(True)
        self.setup_toggle.setVisible(True)
        self.setup_toggle.toggled.connect(self._toggle_setup)
        btn_row.addWidget(self.setup_toggle)
        layout.addLayout(btn_row)

        self.cards_scroll = QScrollArea()
        self.cards_scroll.setWidgetResizable(True)
        self.cards_scroll.setFrameShape(QFrame.NoFrame)
        self.cards_host = QWidget()
        self.cards_layout = QVBoxLayout(self.cards_host)
        self.cards_layout.setContentsMargins(0, 6, 0, 6)
        self.cards_layout.setSpacing(10)
        self.cards_scroll.setWidget(self.cards_host)
        layout.addWidget(self.cards_scroll, 1)

        self.raw_toggle = QPushButton('Show Raw Text Report')
        self.raw_toggle.setCheckable(True)
        self.raw_toggle.setVisible(False)
        self.raw_toggle.toggled.connect(self._toggle_raw)
        layout.addWidget(self.raw_toggle)

        self.receipt = QPlainTextEdit()
        self.receipt.setReadOnly(True)
        self.receipt.setVisible(False)
        layout.addWidget(self.receipt, 1)
        self.result_ready.connect(self.finished)
        self.question_ready.connect(self.ask)
        self.container_found.connect(self._on_container_found)
        self.source.currentIndexChanged.connect(self.update_fields)
        self.site_picker.currentIndexChanged.connect(self._on_site_picked)
        self._auto_proxvox = find_proxvox_dir()
        if self._auto_proxvox:
            self.proxvox_dir.setText(self._auto_proxvox)
        self._on_site_picked()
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

    def build_args(self):
        key = self.source.currentData()
        server = key != 'local'
        direct = key not in ('local', 'proxvox')
        return SimpleNamespace(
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

    def start(self):
        self.run.setEnabled(False)
        self.cards_scroll.setVisible(False)
        self.raw_toggle.setChecked(False)
        self.raw_toggle.setVisible(False)
        self.receipt.setVisible(True)
        self.receipt.setPlainText('Reading the selected site’s web logs…')
        args = self.build_args()
        Thread(target=self.read, args=(args,), daemon=True).start()

    def _toggle_raw(self, checked: bool):
        self.receipt.setVisible(checked)
        self.raw_toggle.setText('Hide Raw Text Report' if checked else 'Show Raw Text Report')

    def _toggle_setup(self, checked: bool):
        self.form_host.setVisible(checked)
        self.setup_toggle.setText('Hide Advanced' if checked else 'Advanced')

    def _on_site_picked(self):
        entry = self.site_picker.currentData()
        cache = load_container_cache()
        cached_domains = cache.get('domains') or {}
        if entry is None:
            self.setup_status.setText(
                self._site_load_message
                or 'Custom site selected: open Advanced to enter the domain and connection details.'
            )
            return
        domain = entry['domain']
        self.site.setText(domain)
        if entry.get('suyb_profile'):
            self.profile.setText(entry['suyb_profile'])
        if entry.get('host'):
            self.host.setText(entry['host'])
        elif cache.get('pve_host') and not self.host.text().strip():
            self.host.setText(str(cache['pve_host']))
        if entry.get('user'):
            self.user.setText(entry['user'])
        if entry.get('port'):
            self.port.setValue(int(entry['port']))
        if domain in cached_domains:
            self.container.setValue(int(cached_domains[domain]))
        else:
            self.container.setValue(0)

        if entry.get('host') and entry.get('user'):
            idx = self.source.findData('sftp')
            if idx >= 0:
                self.source.setCurrentIndex(idx)
            self.setup_status.setText(f'Ready: {domain} will read via saved SFTP login.')
        elif self._auto_proxvox:
            idx = self.source.findData('proxvox')
            if idx >= 0:
                self.source.setCurrentIndex(idx)
            if self.container.value() > 0 and self.host.text().strip():
                self.setup_status.setText(
                    f'Ready: {domain} → container {self.container.value()} on {self.host.text().strip()} (PROX VOX auto-detected).'
                )
            elif not self.host.text().strip():
                self.setup_status.setText(
                    f'PROX VOX folder found. Open Advanced to enter your Proxmox Server host, then click Find Container for {domain}.'
                )
            else:
                self.setup_status.setText(
                    f'Container ID for {domain} is not cached yet — open a PROX VOX window and click Find Container.'
                )
        else:
            self.setup_status.setText(
                f'PROX VOX client folder was not found automatically. Open Advanced to pick SFTP or a local log folder for {domain}.'
            )

    def lookup_container(self):
        domain = self.site.text().strip()
        prox = self.proxvox_dir.text().strip() or self._auto_proxvox
        host = self.host.text().strip()
        if not prox or not host:
            self.setup_status.setText(
                'Open Advanced and enter the Proxmox Server host (PROX VOX folder is auto-detected when present), then click Find Container.'
            )
            return
        self.find_container_btn.setEnabled(False)
        self.setup_status.setText(f'Checking Proxmox containers for {domain}…')
        cached = self.container.value() or None

        def _worker():
            try:
                vmid, msg = discover_container_for_domain(domain, prox, host, cached_vmid=cached)
            except Exception as exc:
                vmid, msg = None, 'Could not check containers: ' + scrub(str(exc))
            self.container_found.emit(vmid, msg)

        Thread(target=_worker, daemon=True).start()

    def _on_container_found(self, vmid, msg: str):
        self.find_container_btn.setEnabled(True)
        if vmid is not None:
            self.container.setValue(int(vmid))
            idx = self.source.findData('proxvox')
            if idx >= 0:
                self.source.setCurrentIndex(idx)
        self.setup_status.setText(msg)

    @staticmethod
    def _format_local_span(from_iso: str, through_iso: str) -> str:
        def _fmt(raw: str) -> str:
            if not raw or raw == '?':
                return '?'
            try:
                dt = datetime.fromisoformat(raw.replace('Z', '+00:00'))
                if dt.tzinfo is not None:
                    dt = dt.astimezone()
                return dt.strftime('%d %b %Y, %I:%M %p').lstrip('0')
            except ValueError:
                return raw

        return f"{_fmt(from_iso)} – {_fmt(through_iso)}"

    def _clear_cards(self):
        while self.cards_layout.count():
            item = self.cards_layout.takeAt(0)
            widget = item.widget()
            if widget is not None:
                widget.deleteLater()

    def _render_cards(self, payload: dict):
        self._clear_cards()
        cov = payload.get('coverage', {})
        t = payload.get('traffic', {})
        ua = t.get('requests_by_user_agent', {})
        bots = int(ua.get('crawler', 0)) + int(ua.get('tool', 0)) + int(ua.get('other', 0))
        fleet = int(t.get('fleet_requests', 0))
        span = self._format_local_span(str(cov.get('from', '?')), str(cov.get('through', '?')))

        header = QLabel(
            f"{payload.get('site', 'Site')}  ·  {span} "
            f"({cov.get('days', 0)} days with activity)"
        )
        header.setStyleSheet('color: #eef2ed; font-size: 13px; font-weight: 700;')
        self.cards_layout.addWidget(header)

        kpi = QGridLayout()
        kpi.setSpacing(10)
        kpi.addWidget(_stat_card(
            'VISITS (ESTIMATE)', f"~{int(t.get('visits_estimate', 0)):,}",
            'Activity >30 min apart counts as a new visit'
        ), 0, 0)
        kpi.addWidget(_stat_card(
            'PAGE VIEWS', f"{int(t.get('human_page_views', 0)):,}",
            'Pages opened by human browsers'
        ), 0, 1)
        kpi.addWidget(_stat_card(
            'UNIQUE VISITORS (EST.)', f"~{int(t.get('unique_visitors_estimate', 0)):,}",
            'Estimated from browser & network (no addresses kept)'
        ), 0, 2)
        kpi.addWidget(_stat_card(
            'MACHINES, NOT PEOPLE', f"{fleet + bots:,}",
            f"{fleet:,} fleet updates · {bots:,} bots & crawlers"
        ), 0, 3)
        kpi_box = QWidget()
        kpi_box.setLayout(kpi)
        self.cards_layout.addWidget(kpi_box)

        grid = QGridLayout()
        grid.setSpacing(10)
        pages = [f"{r['name']}  —  {r['requests']:,}" for r in t.get('top_pages', [])[:8]]
        grid.addWidget(_list_card('TOP PAGES (PEOPLE)', pages, 'No human page views in this window.'), 0, 0)

        refs = [f"{r['name']}  —  {r['requests']:,}" for r in t.get('top_referrers', [])[:6]]
        if t.get('top_countries'):
            if refs:
                refs.append('')
            refs.append('Origin countries (server log):')
            refs.extend(f"  {c['name']}  —  {c['requests']:,}" for c in t['top_countries'][:5])
        grid.addWidget(_list_card(
            'WHERE PEOPLE CAME FROM', refs,
            'No external referrers in this log.'
        ), 0, 1)

        cf = payload.get('cloudflare') or {}
        machines = [f"Fleet update: {r['name']}  —  {r['requests']:,}" for r in t.get('top_fleet_endpoints', [])[:4]]
        machines.extend(f"Bot/crawler: {r['name']}  —  {r['requests']:,}" for r in t.get('top_bot_agents', [])[:4])
        for spike in t.get('bot_spikes', [])[:3]:
            machines.append(f"Origin spike ({spike['country']}): {spike['bot_requests']:,} of {spike['total_requests']:,} automated")
        for spike in cf.get('country_spikes', [])[:3]:
            machines.append(f"Cloudflare spike ({spike['country']}): {spike['share_percent']}% of traffic")
        if cf.get('top_countries'):
            machines.append('')
            machines.append('All requests incl. machines (Cloudflare):')
            machines.extend(f"  {c['name']}  —  {c['requests']:,}" for c in cf['top_countries'][:5])
        grid.addWidget(_list_card(
            'MACHINES, UPDATES & SPIKES (SEPARATE)', machines,
            'No fleet update pings or bot spikes detected.'
        ), 1, 0)

        err = payload.get('http_errors', {})
        probe_total = sum(int(v) for v in (payload.get('probes') or {}).values() if isinstance(v, (int, float)))
        health = [
            f"Missing / client errors (4xx): {int(err.get('4xx', {}).get('count', 0)):,}",
            f"Server errors (5xx): {int(err.get('5xx', {}).get('count', 0)):,}",
            f"Security probe hits: {probe_total:,}",
        ]
        silences = payload.get('silences', [])
        health.append('Silences: ' + (', '.join(f"{x['route']} ({x['days']}d)" for x in silences) or 'none'))
        if cf:
            health.append(f"Cloudflare totals: ~{int(cf.get('visits', 0)):,} visits · {int(cf.get('pageviews', 0)):,} page views")
        grid.addWidget(_list_card('SITE HEALTH & PROBES', health, 'No errors recorded.'), 1, 1)

        grid_box = QWidget()
        grid_box.setLayout(grid)
        self.cards_layout.addWidget(grid_box)

        notes = QLabel('Notes: Visits and unique visitors are estimates (no addresses kept). Fleet updates and bots are kept separate from people.')
        notes.setWordWrap(True)
        notes.setStyleSheet('color: #8fa393; font-size: 11px;')
        self.cards_layout.addWidget(notes)
        self.cards_layout.addStretch(1)

    def read(self, args):
        try:
            payload, text = run_web(args)
        except (ValueError, RuntimeError, OSError, ftplib.Error, ImportError) as exc:
            payload, text = None, 'Could not read web logs. ' + scrub(str(exc))
        self.result_ready.emit(payload, text)

    def finished(self, payload, text):
        self.receipt.setPlainText(text)
        self.raw_toggle.setVisible(True)
        if isinstance(payload, dict):
            self.form_host.setVisible(False)
            self.setup_toggle.setChecked(False)
            self.setup_toggle.setVisible(True)
            self.cards_scroll.setVisible(True)
            self._render_cards(payload)
        else:
            self.form_host.setVisible(True)
            self.setup_toggle.setChecked(True)
            self.cards_scroll.setVisible(False)
            self.receipt.setVisible(True)
        self.run.setEnabled(True)


# ===== SNAPSMACK EOF =====
