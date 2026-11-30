"""Read-only analysis of one site's Apache access and error logs.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
from collections import Counter, defaultdict
from datetime import datetime, timedelta, timezone
import re
from urllib.parse import urlsplit

from .probes import GENERIC, SNAPSMACK, ProbeReport, scan_access_log
from .report import scrub


_ACCESS = re.compile(
    r'^\S+ \S+ \S+ \[(?P<date>[^\]]+)\] "(?P<method>[A-Z]+) '
    r'(?P<path>\S+) [^"]+" (?P<status>\d{3}) \S+'
    r'(?: "(?P<ref>(?:[^"\\]|\\.)*)" "(?P<agent>(?:[^"\\]|\\.)*)")?'
    r'(?P<tail>.*)$'
)
_ERROR = re.compile(
    r'^\[(?P<date>[^\]]+)\] \[(?:(?P<module>[a-z0-9_]+):)?'
    r'(?P<severity>emerg|alert|crit|error|warn|notice|info|debug|trace[1-8])\]'
)
_DURATION = re.compile(r'(?:^|\s)duration_(us|ms)=(\d+(?:\.\d+)?)(?:\s|$)')
# Same terms as core/stats-logger.php. A UA classification is an estimate.
_BOT = re.compile(
    'bot|crawl|spider|slurp|wget|curl|fetch|scraper|archive|mediapartners|google|'
    'bing|yandex|baidu|duckduck|facebook|twitter|linkedin|whatsapp|semrush|'
    'ahrefs|mj12bot|dotbot|bytespider|amazonbot|claudebot|gptbot|applebot|petalbot',
    re.I,
)
_ACTIVITY = re.compile(r'cron|/feed(?:[/.]|$)|/rss(?:[/.]|$)|federation|activitypub|/inbox(?:[/.]|$)', re.I)
_PAGES = re.compile(r'\.(?:js|css|jpe?g|gif|png|webp|avif|svg|ico|woff2?|ttf|mp[34])$', re.I)
_PATH_GROUPS = (
    ('WordPress login or admin', re.compile(r'/(?:wp-login\.php|wp-admin)(?:/|$)', re.I)),
    ('WordPress XML-RPC', re.compile(r'/xmlrpc\.php(?:/|$)', re.I)),
    ('WordPress plugins', re.compile(r'/wp-content/plugins(?:/|$)', re.I)),
    ('Other WordPress routes', re.compile(r'/wp-(?:content|includes|json|config)(?:[/.]|$)', re.I)),
    ('Admin panels', re.compile(r'/(?:phpmyadmin|adminer|pma|cpanel|administrator)(?:[/.]|$)', re.I)),
    ('Configuration or repository files', re.compile(r'/(?:\.env|\.git|\.aws|\.svn|\.ssh)(?:[./]|$)', re.I)),
    ('Backup or database dump filenames', re.compile(r'/(?:backup|dump|database)(?:[-_/\.]|$)|\.(?:sql|bak)(?:\.gz)?$', re.I)),
)
_KNOWN_PLUGINS = frozenset({'woocommerce', 'elementor', 'wordfence', 'wp-rocket',
                             'litespeed-cache', 'contact-form-7', 'wordpress-seo'})



def _time(value, error_zone=None):
    try:
        if error_zone is None:
            return datetime.strptime(value, '%d/%b/%Y:%H:%M:%S %z').astimezone(timezone.utc)
        pattern = '%a %b %d %H:%M:%S.%f %Y' if '.' in value else '%a %b %d %H:%M:%S %Y'
        return datetime.strptime(value, pattern).replace(tzinfo=error_zone).astimezone(timezone.utc)
    except ValueError:
        return None


def _path(target):
    try:
        path = urlsplit(target).path
    except ValueError:
        return '[invalid route]'
    # Do not display paths with email addresses, tokens or unescaped controls.
    if (not path.startswith('/') or len(path) > 180 or '%' in path or '@' in path
            or scrub(path) != path or not re.fullmatch(r'/[A-Za-z0-9_./~+-]*', path)):
        return '[redacted route]'
    return path


def _host(ref):
    if not ref or ref == '-':
        return ''
    try:
        host = urlsplit(ref).hostname or ''
    except ValueError:
        return ''
    return host if re.fullmatch(r'[a-z0-9.-]{1,200}', host) and scrub(host) == host else ''


def _probe_group(path):
    for name, pattern in _PATH_GROUPS:
        if pattern.search(path):
            if name == 'WordPress plugins':
                plugin = path.lower().partition('/wp-content/plugins/')[2].split('/', 1)[0]
                if plugin in _KNOWN_PLUGINS:
                    return f'WordPress plugin: {plugin}'
            return name
    if GENERIC.search(path):
        return 'Other generic probes'
    if SNAPSMACK.search(path):
        return 'SnapSmack routes'
    return None


class WebLogAnalysis:
    """Accumulate aggregate findings, with no raw lines or source IDs in output."""

    def __init__(self, site, since, until, error_zone=timezone.utc):
        self.site = site
        self.since = since
        self.until = until
        self.error_zone = error_zone
        self.coverage = Counter()
        self.unparsed = Counter()
        self.visitors = Counter()
        self.pages = Counter()
        self.referrers = Counter()
        self.errors = Counter()
        self.error_urls = {4: Counter(), 5: Counter()}
        self.server_errors = Counter()
        self.activity = defaultdict(set)
        self.timing = defaultdict(lambda: [0, 0.0, 0.0])
        self.probes = ProbeReport()
        self.probe_paths = defaultdict(Counter)
        self.probe_weeks = defaultdict(Counter)
        self.first = None
        self.last = None

    def read_access(self, lines):
        for raw in lines:
            record = _ACCESS.match(raw)
            stamp = _time(record['date']) if record else None
            if stamp is None:
                self.unparsed['access'] += 1
                continue
            if not self.since <= stamp < self.until:
                continue
            self.first = min(stamp, self.first or stamp)
            self.last = max(stamp, self.last or stamp)
            day = stamp.date()
            self.coverage[day] += 1
            agent = record['agent']
            audience = 'unknown' if agent in (None, '', '-') else 'bot' if _BOT.search(agent) else 'likely_browser'
            self.visitors[audience] += 1
            path = _path(record['path'])
            status = int(record['status'])
            group = status // 100
            if group in self.error_urls:
                self.errors[group] += 1
                self.error_urls[group][path] += 1
            if status < 400 and record['method'] == 'GET' and not _PAGES.search(path):
                self.pages[path] += 1
                referrer = _host(record['ref'])
                if referrer and referrer != self.site:
                    self.referrers[referrer] += 1
            if 200 <= status < 300 and _ACTIVITY.search(path):
                self.activity[path].add(day)
            timing = _DURATION.search(record['tail'])
            if timing:
                ms = float(timing[2]) / (1000 if timing[1] == 'us' else 1)
                count, total, longest = self.timing[path]
                self.timing[path] = [count + 1, total + ms, max(longest, ms)]
            scan_access_log(raw, self.probes)
            group = _probe_group(path)
            if group:
                week = (day - timedelta(days=day.weekday())).isoformat()
                self.probe_weeks[week][group] += 1
                self.probe_paths[group][path] += 1

    def read_errors(self, lines):
        for raw in lines:
            record = _ERROR.match(raw)
            stamp = _time(record['date'], self.error_zone) if record else None
            if stamp is None:
                self.unparsed['error'] += 1
                continue
            if self.since <= stamp < self.until:
                self.server_errors[record['severity']] += 1

    def report(self, *, identify=False, limit=10):
        labels = {}

        def route(value):
            return value if identify else labels.setdefault(value, f'Route {len(labels) + 1}')

        def ranked(counter, label):
            return [{'name': label(name), 'requests': n} for name, n in counter.most_common(limit)]

        # Call a route quiet only when raw access logs continued for three full
        # days after a repeated daily pattern. Missing logs are a coverage gap.
        recent = [(self.until - timedelta(days=n)).date() for n in (1, 2, 3)]
        coverage_ok = all(day in self.coverage for day in recent)
        silences = [
            {'band': 'WORKING ROUND IT', 'route': route(path), 'days': 3}
            for path, days in sorted(self.activity.items())
            if coverage_ok and len(days) >= 5 and all(day not in days for day in recent)
        ]
        summed = sum(self.coverage.values())
        return {
            'site': self.site if identify else 'Selected site',
            'coverage': {'from': self.first, 'through': self.last, 'days': len(self.coverage),
                         'unparsed': dict(self.unparsed)},
            'silences': silences[:limit],
            'traffic': {'requests': summed, 'requests_by_user_agent': dict(self.visitors),
                        'top_pages': ranked(self.pages, route),
                        'top_referrers': ranked(self.referrers, lambda host: host if identify else
                                                labels.setdefault(host, f'Referrer {len(labels) + 1}'))},
            'http_errors': {
                f'{group}xx': {'count': self.errors[group],
                               'rate_percent': round(100 * self.errors[group] / max(summed, 1), 2),
                               'routes': ranked(self.error_urls[group], route)}
                for group in (4, 5)
            },
            'web_server_error_events': dict(self.server_errors),
            'timings': [{'route': route(path), 'samples': count,
                         'mean_ms': round(total / count, 2), 'max_ms': round(longest, 2)}
                        for path, (count, total, longest) in
                        sorted(self.timing.items(), key=lambda item: item[1][2], reverse=True)[:limit]],
            'timing_samples': sum(row[0] for row in self.timing.values()),
            'security_trends': {
                'groups': [{'system': group, 'requests': sum(paths.values()), 'paths': ranked(paths, route)}
                           for group, paths in sorted(self.probe_paths.items(),
                                                      key=lambda item: sum(item[1].values()), reverse=True)],
                'weeks_beginning_utc': {week: dict(groups) for week, groups in sorted(self.probe_weeks.items())},
            },
            'probes': {'generic_requests': self.probes.generic_hits,
                       'snapsmack_route_requests': self.probes.snapsmack_hits,
                       'sensitive_route_requests': self.probes.sensitive_hits,
                       'distinct_hashed_sources': self.probes.distinct_sources},
        }


# ===== SNAPSMACK EOF =====
