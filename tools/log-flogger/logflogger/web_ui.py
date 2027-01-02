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

from .dashboard import (
    AudienceSplitChart, BarListWidget, HeatmapWidget, SparklineChart,
    country_name, make_scorecard, make_section_header,
)
from .report import scrub
from .site_lookup import (
    discover_container_for_domain,
    find_proxvox_dir,
    find_proxvox_host,
    load_container_cache,
    load_site_catalog,
    save_container_cache,
)
from .web_sources import run_web


class WebTab(QWidget):
    result_ready = Signal(object, str)
    question_ready = Signal(str, str, object)
    container_found = Signal(object, str, str)

    def __init__(self):
        super().__init__()
        layout = QVBoxLayout(self)

        picker_row = QHBoxLayout()
        picker_lbl = QLabel('Site')
        picker_row.addWidget(picker_lbl)
        self.site_picker = QComboBox()
        skipped = []
        self._known_sites, self._site_load_message = load_site_catalog(skipped=skipped)
        for entry in self._known_sites:
            self.site_picker.addItem(entry['label'], entry)
        self.site_picker.addItem('Custom / manual domain…', None)
        picker_row.addWidget(self.site_picker, 1)
        layout.addLayout(picker_row)
        if skipped:
            profile_warning = QLabel()
            profile_warning.setTextFormat(Qt.TextFormat.PlainText)
            profile_warning.setText("Could not load saved profiles: " + ", ".join(skipped))
            profile_warning.setWordWrap(True)
            layout.addWidget(profile_warning)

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
        container_row = QWidget()
        container_layout = QHBoxLayout(container_row)
        container_layout.setContentsMargins(0, 0, 0, 0)
        self.container = QSpinBox()
        self.container.setRange(0, 999999)
        container_layout.addWidget(self.container, 1)
        self.find_container_btn = QPushButton('Find Container')
        self.find_container_btn.clicked.connect(self.lookup_container)
        container_layout.addWidget(self.find_container_btn)
        self.form.addRow('Container ID', container_row)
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
        self.identify = QCheckBox('Show page paths and referrers')
        self.identify.setChecked(True)
        self.form.addRow('Privacy', self.identify)

        btn_row = QHBoxLayout()
        self.run = QPushButton('VIEW TRAFFIC')
        self.run.setObjectName('primary')
        self.run.clicked.connect(self.start)
        btn_row.addWidget(self.run)
        self.setup_toggle = QPushButton('Advanced')
        self.setup_toggle.setCheckable(True)
        self.setup_toggle.setVisible(True)
        self.setup_toggle.toggled.connect(self._toggle_setup)
        btn_row.addWidget(self.setup_toggle)
        btn_row.addStretch(1)
        layout.addLayout(btn_row)

        self.cards_scroll = QScrollArea()
        self.cards_scroll.setWidgetResizable(True)
        self.cards_scroll.setFrameShape(QFrame.NoFrame)
        self.cards_host = QWidget()
        self.cards_layout = QVBoxLayout(self.cards_host)
        self.cards_layout.setContentsMargins(4, 8, 8, 12)
        self.cards_layout.setSpacing(14)
        self.cards_scroll.setWidget(self.cards_host)
        layout.addWidget(self.cards_scroll, 1)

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
        self._auto_proxvox_host = find_proxvox_host()
        if self._auto_proxvox:
            self.proxvox_dir.setText(self._auto_proxvox)
        if self._auto_proxvox_host and not self.host.text().strip():
            self.host.setText(self._auto_proxvox_host)
        self._on_site_picked()
        self.update_fields()

    def update_fields(self):
        key = self.source.currentData()
        self.form.setRowVisible(self.host, key != 'local')
        for field in (self.user, self.profile, self.port):
            self.form.setRowVisible(field, key not in ('local', 'proxvox'))
        self.form.setRowVisible(self.container.parentWidget(), key == 'proxvox')
        self.form.setRowVisible(self.proxvox_dir, key == 'proxvox')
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
        elif purpose == 'host':
            value, accepted = QInputDialog.getText(self, 'Proxmox server host', message)
            answer['value'] = value.strip() if accepted else ''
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
        self.receipt.setVisible(True)
        self.receipt.setPlainText('Reading the selected site’s web logs…')
        args = self.build_args()
        Thread(target=self.read, args=(args,), daemon=True).start()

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
        # Everything here belongs to the site picked: what this one has no value
        # for is emptied, never left over from the site before it. The Proxmox
        # host is shared by every site, so one typed in is kept.
        self.profile.setText(entry.get('suyb_profile') or '')
        typed_proxmox = self.host.text().strip() if self.source.currentData() == 'proxvox' else ''
        self.host.setText(str(entry.get('host') or typed_proxmox or cache.get('pve_host')
                              or self._auto_proxvox_host or ''))
        self.user.setText(entry.get('user') or '')
        self.port.setValue(int(entry.get('port') or 0))
        if domain in cached_domains:
            self.container.setValue(int(cached_domains[domain]))
        else:
            self.container.setValue(0)

        if entry.get('host') and entry.get('user'):
            idx = self.source.findData('sftp')
            if idx >= 0:
                self.source.setCurrentIndex(idx)
            self.setup_status.setText(f'Ready: {domain} — press VIEW TRAFFIC.')
        elif self._auto_proxvox:
            idx = self.source.findData('proxvox')
            if idx >= 0:
                self.source.setCurrentIndex(idx)
            if self.container.value() > 0:
                self.setup_status.setText(f'Ready: {domain} — press VIEW TRAFFIC.')
            else:
                self.setup_status.setText(
                    f'Ready: {domain} — press VIEW TRAFFIC to find its container and load stats.'
                )
        else:
            self.setup_status.setText(
                f'PROX VOX client was not found automatically. Open Advanced to pick SFTP or a local log folder for {domain}.'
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
            self.container_found.emit(vmid, msg, domain)

        Thread(target=_worker, daemon=True).start()

    def _on_container_found(self, vmid, msg: str, domain: str):
        self.find_container_btn.setEnabled(True)
        if self.site.text().strip() != domain:
            return  # an answer for a site that is no longer the one picked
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
        human_req = int(ua.get('likely_browser', t.get('human_page_views', 0)))
        bots_req = int(ua.get('bot', 0)) + int(ua.get('crawler', 0)) + int(ua.get('tool', 0))
        unknown_req = int(ua.get('unknown', 0)) + int(ua.get('other', 0))
        bot_hits = bots_req
        fleet_req = int(t.get('fleet_requests', 0))
        span = self._format_local_span(str(cov.get('from', '?')), str(cov.get('through', '?')))

        title_lbl = QLabel('TRAFFIC STATS')
        title_lbl.setStyleSheet('color: #cccccc; font-size: 18px; font-weight: 700; letter-spacing: 1px;')
        self.cards_layout.addWidget(title_lbl)

        header = QLabel(
            f"{payload.get('site', 'Selected site')}  ·  {span} "
            f"({cov.get('days', 0)} days with activity)"
        )
        header.setStyleSheet('color: #9a9a9a; font-size: 12px;')
        self.cards_layout.addWidget(header)

        # 1. Scorecards (Total Views, Unique Visitors, Views Today, Bot Hits)
        kpi = QGridLayout()
        kpi.setSpacing(14)
        kpi.addWidget(make_scorecard(
            'Total Views', f"{int(t.get('human_page_views', 0)):,}",
            'Human page views (estimated)'
        ), 0, 0)
        kpi.addWidget(make_scorecard(
            'Unique Visitors', f"~{int(t.get('unique_visitors_estimate', 0)):,}",
            'Estimated from IP + browser'
        ), 0, 1)
        kpi.addWidget(make_scorecard(
            'Views Today', f"{int(t.get('views_today', 0)):,}",
            'Human views today'
        ), 0, 2)
        kpi.addWidget(make_scorecard(
            'Bot Hits', f"{bot_hits:,}",
            'Crawlers & automated'
        ), 0, 3)
        kpi_box = QWidget()
        kpi_box.setLayout(kpi)
        self.cards_layout.addWidget(kpi_box)

        # 2. 30-Day Traffic sparkline
        daily_views = t.get('daily_views') or []
        self.cards_layout.addWidget(make_section_header('30-Day Traffic'))
        if daily_views:
            self.cards_layout.addWidget(SparklineChart(daily_views))
        else:
            no_trend = QLabel('No daily view data yet.')
            no_trend.setStyleSheet('color: #7d7d7d; font-size: 12px; font-style: italic;')
            self.cards_layout.addWidget(no_trend)

        # 3. Two-column: Top Referrers | Browsers + Platforms
        cols = QHBoxLayout()
        cols.setSpacing(24)

        left_col = QVBoxLayout()
        left_col.setSpacing(10)
        left_col.addWidget(make_section_header('Top Referrers'))
        left_col.addWidget(BarListWidget(
            t.get('top_referrers', [])[:15], '#39FF14', 'No referrer data yet.'
        ))
        left_col.addStretch(1)

        right_col = QVBoxLayout()
        right_col.setSpacing(10)
        right_col.addWidget(make_section_header('Browsers'))
        right_col.addWidget(BarListWidget(
            t.get('top_browsers', [])[:10], '#6cb4ee', 'No browser data yet.'
        ))
        right_col.addWidget(make_section_header('Platforms'))
        right_col.addWidget(BarListWidget(
            t.get('top_platforms', [])[:10], '#c080e0', 'No platform data yet.'
        ))
        right_col.addStretch(1)

        cols.addLayout(left_col, 1)
        cols.addLayout(right_col, 1)
        cols_box = QWidget()
        cols_box.setLayout(cols)
        self.cards_layout.addWidget(cols_box)

        # 4. Most Viewed Pages
        self.cards_layout.addWidget(make_section_header('Most Viewed Pages'))
        self.cards_layout.addWidget(BarListWidget(
            t.get('top_pages', [])[:12], '#e0b860', 'No page views recorded yet.'
        ))

        # 5. Peak Hours heatmap
        self.cards_layout.addWidget(make_section_header('Peak Hours'))
        heatmap_grid = t.get('hourly_heatmap') or []
        has_heat = any(any(cell > 0 for cell in row) for row in heatmap_grid)
        if has_heat:
            self.cards_layout.addWidget(HeatmapWidget(heatmap_grid))
        else:
            no_heat = QLabel('No hourly activity recorded yet.')
            no_heat.setStyleSheet('color: #7d7d7d; font-size: 12px; font-style: italic;')
            self.cards_layout.addWidget(no_heat)

        # 6. Countries
        self.cards_layout.addWidget(make_section_header('Countries'))
        countries = [
            {'name': country_name(c.get('name', '')), 'requests': c.get('requests', 0)}
            for c in t.get('top_countries', [])[:20]
        ]
        self.cards_layout.addWidget(BarListWidget(
            countries, '#80d090', 'No country data in these logs.'
        ))

        # 7. Web-log extra 1: Human / Bot / Fleet Split (chart)
        self.cards_layout.addWidget(make_section_header('Human / Bot / Fleet Split (Estimated)'))
        self.cards_layout.addWidget(AudienceSplitChart(human_req, bots_req, fleet_req, unknown_req))

        # 8. Web-log extra 2: One-line Probes Verdict
        self.cards_layout.addWidget(make_section_header('Probes Check'))
        snapsmack_probes = int((payload.get('probes') or {}).get('snapsmack_route_requests', 0))
        files = payload.get('files') or {}
        if snapsmack_probes == 0 and files.get('access_files') == 0:
            verdict_text = 'No access log read. Nothing can be said.'
            verdict_color = '#e0b860'
        elif snapsmack_probes == 0 and files.get('unavailable_files'):
            verdict_text = (f"None seen in the logs that were read. "
                            f"Log files that could not be read: {files['unavailable_files']}")
            verdict_color = '#e0b860'
        elif snapsmack_probes == 0:
            verdict_text = 'Nobody is probing for SNAPSMACK'
            verdict_color = '#39FF14'
        else:
            verdict_text = f'Someone is probing for SNAPSMACK: {snapsmack_probes:,} requests'
            verdict_color = '#e0b860'
        verdict_lbl = QLabel(verdict_text)
        verdict_lbl.setStyleSheet(
            f'color: {verdict_color}; background: #1a1a1a; border: 1px solid #333333; '
            f'border-radius: 4px; padding: 10px 12px; font-size: 13px; font-weight: 600;'
        )
        self.cards_layout.addWidget(verdict_lbl)

        self.cards_layout.addStretch(1)

    def read(self, args):
        try:
            if args.source == 'proxvox' and args.container <= 0:
                host = (args.host or '').strip() or find_proxvox_host()
                if not host:
                    host = (self.request('host', 'Enter your Proxmox Server host (saved for future runs):') or '').strip()
                    if host:
                        cache = load_container_cache()
                        cache['pve_host'] = host
                        save_container_cache(cache)
                if not host:
                    raise RuntimeError('Proxmox server host is required to look up the container.')
                args.host = host
                vmid, msg = discover_container_for_domain(args.site, args.proxvox_dir, host)
                self.container_found.emit(vmid, msg, args.site)
                if vmid is None:
                    raise RuntimeError(msg)
                args.container = int(vmid)
            payload, text = run_web(args)
        except (ValueError, RuntimeError, OSError, ftplib.Error, ImportError) as exc:
            payload, text = None, 'Could not read web logs. ' + scrub(str(exc))
        self.result_ready.emit(payload, text)

    def finished(self, payload, text):
        if isinstance(payload, dict):
            self.form_host.setVisible(False)
            self.setup_toggle.setChecked(False)
            self.setup_toggle.setVisible(True)
            self.receipt.setVisible(False)
            self.cards_scroll.setVisible(True)
            self._render_cards(payload)
        else:
            self.receipt.setPlainText(text)
            self.form_host.setVisible(True)
            self.setup_toggle.setChecked(True)
            self.cards_scroll.setVisible(False)
            self.receipt.setVisible(True)
        self.run.setEnabled(True)


# ===== SNAPSMACK EOF =====
