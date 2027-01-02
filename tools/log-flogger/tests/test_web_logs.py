"""SS-1671: server log discovery, report privacy and trust boundaries.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
from datetime import datetime, timedelta, timezone
import gzip
import io
import socket
import threading
import json
import sys
from pathlib import Path
from types import SimpleNamespace

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import lf
from logflogger.web import WebLogAnalysis
from logflogger.web_sources import read_site
from web_log_reader import Local, _kind


def access(when, path, code=200, agent='Mozilla/5.0', duration=''):
    stamp = when.strftime('%d/%b/%Y:%H:%M:%S %z')
    return (
        f'192.0.2.4 - - [{stamp}] "GET {path} HTTP/1.1" {code} 100 '
        f'"https://referrer.example/foo?secret=hidden" "{agent}" {duration}\n'
    )


def test_vhost_rotations_and_anonymous_report(tmp_path):
    now = datetime.now(timezone.utc)
    first = now - timedelta(hours=3)
    site = 'example.test'
    folder = tmp_path / site
    folder.mkdir()
    (folder / 'access.log').write_text(access(first, '/public-album?token=private', 200))
    (folder / 'access.log.1.gz').write_bytes(gzip.compress(
        access(first, '/slow-url?token=private', 502, 'I am a bot', 'duration_us=350000').encode()
    ))
    (folder / 'error.log').write_text(
        f"[{first.strftime('%a %b %d %H:%M:%S.%f %Y')}] [proxy:error] client 192.0.2.4 hidden\n"
    )
    (folder / 'example.test.other-access.log').write_text(access(first, '/wrong-site'))
    assert _kind('example.test-ssl_log-Nov-2026.gz', site, False) == 'access'
    assert _kind('example.test.other-access.log', site, False) is None
    a = WebLogAnalysis(site, now - timedelta(days=30), now)
    assert read_site(Local(), a, tmp_path.as_posix()) == {
        'access_files': 2, 'error_files': 1, 'unavailable_files': 0,
    }
    anonymous = a.report()
    assert anonymous['traffic']['requests'] == 2
    assert anonymous['traffic']['requests_by_user_agent'] == {'likely_browser': 1, 'bot': 1}
    assert anonymous['web_server_error_events'] == {'error': 1}
    assert anonymous['http_errors']['5xx']['count'] == 1
    assert anonymous['timings'][0]['max_ms'] == 350
    emitted = json.dumps(anonymous, default=str)
    assert not any(x in emitted for x in (site, '192.0.2.4', '/public-album', 'private', 'referrer.example'))
    assert a.report(identify=True)['http_errors']['5xx']['routes'][0]['name'] == '/slow-url'


def test_silence_requires_recent_site_coverage():
    now = datetime.now(timezone.utc)
    a = WebLogAnalysis('example.test', now - timedelta(days=30), now)
    a.read_access(access(now - timedelta(days=i), '/cron.php') for i in range(4, 10))
    assert not a.report()['silences']
    a.read_access(access(now - timedelta(days=i), '/') for i in (1, 2, 3))
    assert a.report(identify=True)['silences'][0]['route'] == '/cron.php'


def test_ftps_first_trust_and_changed_fingerprint(monkeypatch, tmp_path):
    monkeypatch.syspath_prepend(str(Path(__file__).resolve().parents[2] / 'smack-up-your-backup'))
    import ftps_pins

    store = ftps_pins.PinStore(str(tmp_path / 'pins.json'))
    conn = SimpleNamespace(sock=SimpleNamespace(getpeercert=lambda **kw: b'first cert'))
    with pytest.raises(RuntimeError, match='declined'):
        ftps_pins.check_connection(conn, 'example.test', 21, store, confirm=lambda *args: False)
    assert store.get('example.test', 21) is None
    approved = ftps_pins.check_connection(conn, 'example.test', 21, store, confirm=lambda *args: True)
    assert store.get('example.test', 21) == approved
    conn.sock.getpeercert = lambda **kw: b'new cert'
    with pytest.raises(RuntimeError, match='declined'):
        ftps_pins.check_connection(conn, 'example.test', 21, store, confirm=lambda *args: False)
    assert store.get('example.test', 21) == approved


def test_cli_local_read_without_source_addresses(tmp_path, capsys):
    file = tmp_path / 'web-access'
    file.write_text(access(datetime.now(timezone.utc) - timedelta(minutes=2), '/test'))
    assert lf.main(['web', 'example.test', '--source', 'local', '--access-file', str(file), '--json']) == 0
    result = capsys.readouterr().out
    assert json.loads(result)['traffic']['requests'] == 1
    assert '192.0.2.4' not in result
    assert 'example.test' not in result



def test_sftp_runs_the_report_on_a_real_local_ssh_server(monkeypatch, tmp_path):
    paramiko = pytest.importorskip('paramiko')
    monkeypatch.syspath_prepend(str(Path(__file__).resolve().parents[2] / 'smack-up-your-backup'))
    import sftp_client
    from logflogger.web_sources import run_web

    monkeypatch.setattr(sftp_client, '_default_known_hosts', lambda: str(tmp_path / 'known_hosts'))
    path = '/logs/example.test-access.log'
    data = access(datetime.now(timezone.utc) - timedelta(minutes=1), '/shared-host').encode()

    class Auth(paramiko.ServerInterface):
        def check_auth_password(self, user, password):
            return paramiko.AUTH_SUCCESSFUL if (user, password) == ('fixture', 'synthetic') else paramiko.AUTH_FAILED

        def check_channel_request(self, kind, chanid):
            return paramiko.OPEN_SUCCEEDED if kind == 'session' else paramiko.OPEN_FAILED_ADMINISTRATIVELY_PROHIBITED

    class Files(paramiko.SFTPServerInterface):
        def list_folder(self, directory):
            if directory != '/logs':
                return paramiko.SFTP_NO_SUCH_FILE
            attrs = paramiko.SFTPAttributes()
            attrs.filename = path.rsplit('/', 1)[-1]
            attrs.st_size = len(data)
            return [attrs]

        def open(self, name, flags, attributes):
            if name != path or flags != 0:
                return paramiko.SFTP_PERMISSION_DENIED
            file = paramiko.SFTPHandle(flags)
            file.readfile = io.BytesIO(data)
            return file

    listener = socket.socket()
    listener.bind(('127.0.0.1', 0))
    listener.listen(1)
    port = listener.getsockname()[1]
    active = []
    done = threading.Event()

    def serve():
        conn, _ = listener.accept()
        with conn, paramiko.Transport(conn) as transport:
            active.append(transport)
            transport.add_server_key(paramiko.RSAKey.generate(2048))
            transport.set_subsystem_handler('sftp', paramiko.SFTPServer, Files)
            transport.start_server(server=Auth())
            done.wait(10)

    worker = threading.Thread(target=serve, daemon=True)
    worker.start()
    try:
        args = lf.build_parser().parse_args(['web', 'example.test', '--host', '127.0.0.1',
                                            '--port', str(port), '--user', 'fixture', '--directory', '/logs'])
        args.prompt_secret = lambda _: 'synthetic'
        result, _ = run_web(args)
        assert result['traffic']['requests'] == 1
        assert result['files']['access_files'] == 1
        assert (tmp_path / 'known_hosts').read_text()
    finally:
        done.set()
        listener.close()
        worker.join(3)
        if active:
            active[0].close()



def test_security_trends_report_products_and_weekly_mix():
    now = datetime.now(timezone.utc)
    a = WebLogAnalysis('example.test', now - timedelta(days=30), now)
    for path in ('/wp-content/plugins/woocommerce/readme.txt', '/phpmyadmin/', '/snap-in.php', '/.env'):
        a.read_access([access(now - timedelta(minutes=1), path, 404)])
    a.read_access([access(now - timedelta(days=10), '/xmlrpc.php', 404)])
    trends = a.report()['security_trends']
    assert {g['system'] for g in trends['groups']} == {
        'WordPress plugin: woocommerce', 'Admin panels', 'SNAPSMACK routes',
        'Configuration or repository files', 'WordPress XML-RPC',
    }
    assert len(trends['weeks_beginning_utc']) == 2
    assert '192.0.2.4' not in json.dumps(trends)


def test_plain_ftp_refusal_stops_before_credential_prompt(monkeypatch):
    from web_log_reader import source_for
    args = lf.build_parser().parse_args(['web', 'example.test', '--source', 'ftp',
                                        '--host', 'shared.example.test', '--user', 'reader'])
    prompted = []
    args.confirm_host = lambda message, host: prompted.append((message, host)) or False
    args.prompt_secret = lambda label: pytest.fail('A password was requested after FTP refusal')
    with pytest.raises(RuntimeError, match='not approved'):
        with source_for(args):
            pytest.fail('A plain FTP connection started despite refusal')
    assert prompted and prompted[0][1] == 'shared.example.test'
    assert 'unencrypted' in prompted[0][0]


def test_fleet_separation_visits_unique_estimate_and_geo_bot_spikes():
    now = datetime.now(timezone.utc)
    a = WebLogAnalysis('example.test', now - timedelta(days=7), now)
    t1 = now - timedelta(hours=3)
    t2 = t1 + timedelta(minutes=10)
    t3 = t1 + timedelta(hours=2)
    lines = [
        f'203.0.113.10 - - [{t1:%d/%b/%Y:%H:%M:%S} +0000] "GET / HTTP/1.1" 200 1024 "-" "Mozilla/5.0" cf-ipcountry=CA',
        f'203.0.113.10 - - [{t2:%d/%b/%Y:%H:%M:%S} +0000] "GET /archive HTTP/1.1" 200 1024 "https://example.test/" "Mozilla/5.0" cf-ipcountry=CA',
        f'203.0.113.10 - - [{t3:%d/%b/%Y:%H:%M:%S} +0000] "GET /about HTTP/1.1" 200 1024 "-" "Mozilla/5.0" cf-ipcountry=CA',
        f'203.0.113.20 - - [{t1:%d/%b/%Y:%H:%M:%S} +0000] "GET / HTTP/1.1" 200 1024 "https://search.example/" "Mozilla/5.0" cf-ipcountry=US',
        f'198.51.100.5 - - [{t1:%d/%b/%Y:%H:%M:%S} +0000] "GET /releases/skins/registry.json HTTP/1.1" 200 500 "-" "Mozilla/5.0"',
        f'198.51.100.6 - - [{t1:%d/%b/%Y:%H:%M:%S} +0000] "GET /releases/ping.php HTTP/1.1" 200 10 "-" "SnapSmack/0.7"',
    ]
    for i in range(30):
        lines.append(
            f'198.51.100.{50 + i} - - [{t1:%d/%b/%Y:%H:%M:%S} +0000] "GET / HTTP/1.1" 200 500 "-" "Bytespider" cf-ipcountry=BE'
        )
    a.read_access(lines)
    rep = a.report(identify=True)
    tr = rep['traffic']
    assert tr['human_page_views'] == 4
    assert tr['unique_visitors_estimate'] == 2
    assert tr['visits_estimate'] == 3
    assert tr['fleet_requests'] == 2
    assert [p['name'] for p in tr['top_fleet_endpoints']] == ['/releases/skins/registry.json', '/releases/ping.php']
    assert all(not p['name'].startswith('/releases/') for p in tr['top_pages'])
    assert tr['bot_spikes'] and tr['bot_spikes'][0]['country'] == 'BE'
    dumped = json.dumps(rep, default=str)
    assert '203.0.113.10' not in dumped and '198.51.100' not in dumped


def test_cloudflare_json_and_csv_inputs_with_all_dates(tmp_path):
    cf_json = tmp_path / 'cf.json'
    cf_json.write_text(json.dumps({
        'requests': 140730,
        'visits': 9710,
        'pageviews': 12270,
        'countries': {'Canada': 76830, 'Belgium': 24920},
        'paths': {'/': 5040, '/releases/skins/registry.json': 6670},
    }), encoding='utf-8')
    out_code = lf.main([
        'web', 'example.test', '--source', 'local',
        '--cloudflare-file', str(cf_json), '--days', '0', '--identify', '--json',
    ])
    assert out_code == 0

    from logflogger.cloudflare import load_cloudflare
    cf_csv = tmp_path / 'cf.csv'
    cf_csv.write_text('country,requests,visits,pageviews,path\nCA,100,20,30,/\nBE,50,10,10,/about\n', encoding='utf-8')
    res = load_cloudflare(files=[str(cf_csv)])
    assert res['requests'] == 150
    assert res['visits'] == 30
    assert res['pageviews'] == 40
    assert res['top_countries'][0]['name'] == 'CA'


def test_web_tab_renders_summary_cards(tmp_path):
    import os
    os.environ.setdefault('QT_QPA_PLATFORM', 'offscreen')
    from PySide6.QtWidgets import QApplication
    from logflogger.web_ui import WebTab

    app = QApplication.instance() or QApplication([])
    tab = WebTab()
    payload = {
        'site': 'snapsmack.ca',
        'coverage': {'from': '2026-12-01', 'through': '2026-12-09', 'days': 9},
        'traffic': {
            'visits_estimate': 12,
            'human_page_views': 25,
            'unique_visitors_estimate': 9,
            'fleet_requests': 4,
            'requests_by_user_agent': {'browser': 25, 'crawler': 3, 'tool': 0, 'other': 0},
            'top_pages': [{'name': '/', 'requests': 15}],
            'top_referrers': [{'name': 'google.com', 'requests': 5}],
            'top_countries': [],
            'top_fleet_endpoints': [{'name': '/releases/ping.php', 'requests': 4}],
            'top_bot_agents': [{'name': 'python-requests/2.31', 'requests': 3}],
            'bot_spikes': [],
        },
        'http_errors': {'4xx': {'count': 1}, '5xx': {'count': 0}},
        'probes': {'wordpress': 1},
        'silences': [],
    }
    tab.finished(payload, 'raw text')
    assert tab.cards_scroll.isHidden() is False
    assert tab.form_host.isHidden() is True
    assert tab.setup_toggle.isHidden() is False
    assert tab.receipt.isHidden() is True
    from PySide6.QtWidgets import QLabel
    texts = [lbl.text() for lbl in tab.cards_host.findChildren(QLabel)]
    assert any('TOTAL VIEWS' in t for t in texts)
    assert any('UNIQUE VISITORS' in t for t in texts)
    assert any('~9' in t for t in texts)
    assert any('Nobody is probing for SNAPSMACK' in t for t in texts)


def test_site_lookup_discovers_container_and_handles_missing(tmp_path, monkeypatch):
    from logflogger import site_lookup

    monkeypatch.setenv('APPDATA', str(tmp_path))

    class FakeBroker:
        def inventory(self):
            return [
                {'vmid': 101, 'name': 'ct-other', 'status': 'running'},
                {'vmid': 102, 'name': 'ct-web', 'status': 'running'},
            ]

        def listdir(self, path, vmid=None):
            if path == '/etc/apache2/sites-enabled':
                return ['000-default.conf']
            return []

        def read_file(self, path, vmid=None):
            if vmid == 102:
                return b'<VirtualHost *:80>\nServerName snapsmack.ca\nServerAlias www.snapsmack.ca\n</VirtualHost>\n'
            return b'<VirtualHost *:80>\nServerName example.org\n</VirtualHost>\n'

    vmid, msg = site_lookup.discover_container_for_domain(
        'snapsmack.ca', str(tmp_path), 'pve.local', broker=FakeBroker()
    )
    assert vmid == 102
    assert '102' in msg
    assert site_lookup.load_container_cache()['domains']['snapsmack.ca'] == 102

    miss_vmid, miss_msg = site_lookup.discover_container_for_domain(
        'shared.example.com', str(tmp_path), 'pve.local', broker=FakeBroker()
    )
    assert miss_vmid is None
    assert 'No container on the Proxmox host serves shared.example.com' in miss_msg


def test_site_lookup_single_line_nginx_evicts_stale_cache_and_reports_empty(tmp_path, monkeypatch):
    from logflogger import site_lookup

    monkeypatch.setenv('APPDATA', str(tmp_path))

    # 1. Single-line nginx server_name (and comments ignored)
    assert site_lookup._vhost_matches_domain(
        '# server_name fake.example.ca;\n'
        'server { listen 80; server_name photos.example.ca www.photos.example.ca; root /var/www; }',
        'photos.example.ca',
    ) is True
    assert site_lookup._vhost_matches_domain(
        '# server_name fake.example.ca;\n',
        'fake.example.ca',
    ) is False

    # 2. Stale cached container is evicted when domain no longer matches
    site_lookup.save_container_cache({'domains': {'moved.example.ca': 102}, 'pve_host': 'pve.local'})

    class EmptyBroker:
        def inventory(self):
            return [{'vmid': 102, 'name': 'ct-web', 'status': 'running'}]

        def listdir(self, path, vmid=None):
            return []

        def read_file(self, path, vmid=None):
            return b''

    vmid, msg = site_lookup.discover_container_for_domain(
        'moved.example.ca', str(tmp_path), 'pve.local', cached_vmid=102, broker=EmptyBroker()
    )
    assert vmid is None
    assert 'No container on the Proxmox host serves moved.example.ca' in msg
    assert 'moved.example.ca' not in site_lookup.load_container_cache().get('domains', {})

    # 3. Empty/error site catalog returns a plain sentence
    import builtins
    real_import = builtins.__import__

    def _fail_import(name, *args, **kwargs):
        if name in ('snap_profiles', 'profile_manager'):
            raise ImportError('missing store')
        return real_import(name, *args, **kwargs)

    monkeypatch.setattr(builtins, '__import__', _fail_import)
    sites, err = site_lookup.load_site_catalog()
    assert sites == []
    assert 'Could not load saved sites' in err


def test_flogger_ui_labels_analyze_stretch_and_probes_site(tmp_path):
    import os
    from types import SimpleNamespace
    os.environ.setdefault('QT_QPA_PLATFORM', 'offscreen')
    from PySide6.QtWidgets import QApplication, QHeaderView, QTabWidget
    from logflogger.ui import Flogger
    from logflogger.web_sources import run_probes_for_site

    app = QApplication.instance() or QApplication([])
    win = Flogger()
    assert win.centralWidget() is win.web_tab
    assert not hasattr(win.web_tab, 'raw_toggle')
    menu_titles = [act.text() for act in win.menuBar().actions()]
    assert 'Agent tools' in menu_titles
    win.open_agent_tools()
    tabs = win.agent_tools_dialog.findChild(QTabWidget)
    tab_titles = [tabs.tabText(i) for i in range(tabs.count())]
    assert 'Report to SNAPSMACK' in tab_titles
    assert all('Sean' not in title for title in tab_titles)
    assert win.findings_table.horizontalHeader().sectionResizeMode(2) == QHeaderView.ResizeMode.Stretch
    assert win.probe_adv_host.isHidden() is True

    (tmp_path / 'example.ca-access.log').write_text(
        '198.51.100.1 - - [09/Dec/2026:12:00:00 +0000] "GET /smack-api-keys.php HTTP/1.1" 404 120 "-" "curl/8.0"\n',
        encoding='utf-8',
    )
    args = SimpleNamespace(
        source='local', site='example.ca', directory=str(tmp_path),
        host='', user='', profile='', port=0, trust_certificate=False,
        proxvox_dir='', container=0, access_file=[], error_file=[],
        error_utc_offset=0, sftp_key='', days=0, max_file_mb=0,
    )
    rep = run_probes_for_site(args)
    assert rep.snapsmack_hits == 1
    assert 'SNAPSMACK-specific' in rep.verdict
    win.agent_tools_dialog.close()
    win.close()


def test_cms_dashboard_sections_and_metrics():
    import os
    os.environ.setdefault('QT_QPA_PLATFORM', 'offscreen')
    from PySide6.QtWidgets import QApplication, QLabel
    from logflogger.ui import Flogger
    from logflogger.web import WebLogAnalysis

    analysis = WebLogAnalysis('example.ca')
    analysis.read_access([
        '198.51.100.10 - - [08/Dec/2026:14:15:00 +0000] "GET / HTTP/1.1" 200 1200 "https://google.com/" "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36" country=CA',
        '198.51.100.11 - - [09/Dec/2026:16:30:00 +0000] "GET /gallery HTTP/1.1" 200 1200 "-" "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15" country=US',
        '198.51.100.12 - - [09/Dec/2026:16:35:00 +0000] "GET /smack-api-keys.php HTTP/1.1" 404 120 "-" "Googlebot/2.1"',
        '198.51.100.13 - - [09/Dec/2026:16:40:00 +0000] "GET /releases/registry.json HTTP/1.1" 200 400 "-" "SNAPSMACK-Fleet/1.0"',
        '198.51.100.14 - - [09/Dec/2026:16:45:00 +0000] "GET /robots.txt HTTP/1.1" 200 100 "-" "-"',
    ])
    payload = analysis.report(identify=True)
    t = payload['traffic']
    assert t['human_page_views'] == 2
    assert t['bot_hits'] == 1
    assert len(t['daily_views']) == 2
    assert {r['name'] for r in t['top_browsers']} == {'Chrome', 'Safari'}
    assert {r['name'] for r in t['top_platforms']} == {'Windows 10+', 'macOS'}
    assert sum(sum(row) for row in t['hourly_heatmap']) == 2
    assert any(g['system'] == 'SNAPSMACK routes' for g in payload['security_trends']['groups'])

    app = QApplication.instance() or QApplication([])
    win = Flogger()
    win.web_tab._render_cards(payload)
    labels = [lbl.text() for lbl in win.web_tab.cards_host.findChildren(QLabel)]
    joined = '\n'.join(labels)
    for expected in (
        'TRAFFIC STATS',
        'TOTAL VIEWS',
        'UNIQUE VISITORS',
        'VIEWS TODAY',
        'BOT HITS',
        '30-DAY TRAFFIC',
        'TOP REFERRERS',
        'BROWSERS',
        'PLATFORMS',
        'MOST VIEWED PAGES',
        'PEAK HOURS',
        'COUNTRIES',
        'Canada',
        'United States',
        'HUMAN / BOT / FLEET SPLIT (ESTIMATED)',
        'Bots (1)',
        'Someone is probing for SNAPSMACK: 1 requests',
    ):
        assert expected in joined, f'Missing {expected!r}'
    bot_card_idx = labels.index('BOT HITS') - 1
    assert labels[bot_card_idx] == '1'

    payload['probes']['snapsmack_route_requests'] = 0
    win.web_tab._render_cards(payload)
    labels2 = [lbl.text() for lbl in win.web_tab.cards_host.findChildren(QLabel)]
    assert 'Nobody is probing for SNAPSMACK' in '\n'.join(labels2)
    win.close()


def test_picked_site_matches_heading_and_proxvox_host_from_config(tmp_path, monkeypatch):
    import json
    import os
    os.environ.setdefault('QT_QPA_PLATFORM', 'offscreen')
    from PySide6.QtWidgets import QApplication, QLabel
    from logflogger import site_lookup
    from logflogger.ui import Flogger
    from logflogger.web import WebLogAnalysis

    cfg_dir = tmp_path / 'config_files' / 'proxvox'
    cfg_dir.mkdir(parents=True)
    (cfg_dir / 'config.json').write_text(json.dumps({'base_url': 'https://pve.example.net:8006'}), encoding='utf-8')
    monkeypatch.setenv('SNAPSMACK_HOME', str(tmp_path))
    assert site_lookup.find_proxvox_host() == 'pve.example.net'

    app = QApplication.instance() or QApplication([])
    win = Flogger()
    assert win.web_tab.form_host.isAncestorOf(win.web_tab.find_container_btn)
    idx = win.web_tab.site_picker.findText('Custom / manual domain…')
    assert idx >= 0
    win.web_tab.site_picker.setCurrentIndex(idx)
    win.web_tab.site.setText('picked.example.ca')
    args = win.web_tab.build_args()
    assert args.site == 'picked.example.ca'
    payload = WebLogAnalysis(args.site).report(identify=args.identify)
    win.web_tab.finished(payload, '')
    labels = [lbl.text() for lbl in win.web_tab.cards_host.findChildren(QLabel)]
    assert any(text.startswith('picked.example.ca') for text in labels)
    win.close()


def _tab(monkeypatch, tmp_path, sites):
    monkeypatch.setenv('QT_QPA_PLATFORM', 'offscreen')
    monkeypatch.setenv('SNAPSMACK_HOME', str(tmp_path))
    monkeypatch.setenv('APPDATA', str(tmp_path))
    from PySide6.QtWidgets import QApplication
    from logflogger import web_ui
    monkeypatch.setattr(web_ui, 'load_site_catalog', lambda **_k: (sites, ''))
    app = QApplication.instance() or QApplication([])
    tab = web_ui.WebTab()
    tab._app = app
    return tab


def _site(domain, **more):
    return {'domain': domain, 'label': domain, 'site_url': '', 'suyb_profile': '', 'host': '', 'user': '', 'port': 0, **more}


def test_another_site_never_keeps_the_last_ones_server(monkeypatch, tmp_path):
    tab = _tab(monkeypatch, tmp_path, [
        _site('one.example', host='ftp.one.example', user='one', port=2222, suyb_profile='One'), _site('two.example')])
    assert (tab.host.text(), tab.user.text(), tab.port.value(), tab.profile.text()) == ('ftp.one.example', 'one', 2222, 'One')
    tab.site_picker.setCurrentIndex(1)
    assert tab.site.text() == 'two.example'
    assert (tab.host.text(), tab.user.text(), tab.port.value(), tab.profile.text()) == ('', '', 0, '')


def test_a_typed_proxmox_host_is_kept_for_the_next_site(monkeypatch, tmp_path):
    tab = _tab(monkeypatch, tmp_path, [_site('one.example'), _site('two.example')])
    tab.source.setCurrentIndex(tab.source.findData('proxvox'))
    tab.host.setText('pve.example.net')
    tab.site_picker.setCurrentIndex(1)
    assert tab.host.text() == 'pve.example.net'


def test_a_late_container_answer_is_not_given_to_another_site(monkeypatch, tmp_path):
    tab = _tab(monkeypatch, tmp_path, [_site('one.example'), _site('two.example')])
    tab.site_picker.setCurrentIndex(1)
    tab.container_found.emit(101, 'Found container 101 serving one.example.', 'one.example')
    assert tab.container.value() == 0 and 'one.example' not in tab.setup_status.text()
    tab.container_found.emit(102, 'Found container 102 serving two.example.', 'two.example')
    assert tab.container.value() == 102


@pytest.mark.parametrize('files, said', [
    ({'access_files': 0, 'error_files': 0, 'unavailable_files': 0}, 'No access log read. Nothing can be said.'),
    ({'access_files': 1, 'error_files': 0, 'unavailable_files': 2}, 'could not be read: 2'),
    ({'access_files': 1, 'error_files': 0, 'unavailable_files': 0}, 'Nobody is probing for SNAPSMACK'),
])
def test_no_all_clear_when_the_logs_were_not_read(monkeypatch, tmp_path, files, said):
    tab = _tab(monkeypatch, tmp_path, [_site('one.example')])
    from PySide6.QtWidgets import QLabel
    tab.finished({**WebLogAnalysis('one.example').report(identify=True), 'files': files}, '')
    texts = [label.text() for label in tab.cards_host.findChildren(QLabel)]
    assert any(said in text for text in texts)
    assert any('Nobody is probing' in text for text in texts) is ('Nobody' in said)


def test_a_similar_domain_is_not_the_same_site():
    from logflogger.site_lookup import _vhost_matches_domain as matches
    assert matches('ServerName www.example.com', 'example.com')
    assert matches('ServerName example.com', 'www.example.com')
    assert not matches('ServerName wexample.com', 'example.com')


# ===== SNAPSMACK EOF =====
