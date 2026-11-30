"""Website log report entry point shared by the CLI and desktop window.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
from datetime import datetime, timedelta, timezone
import ftplib
import gzip
import io
from pathlib import Path
import re
import sys

from .web import WebLogAnalysis


SUYB = str(Path(__file__).resolve().parents[2] / 'smack-up-your-backup')
if SUYB not in sys.path:
    sys.path.insert(0, SUYB)

from web_log_reader import discover_site_logs, source_for


def read_site(source, analyzer, directory=None, files=()):
    selected = list(files) or discover_site_logs(source, analyzer.site, directory)
    coverage = {'access_files': 0, 'error_files': 0, 'unavailable_files': 0}
    for kind, path in selected:
        try:
            with source.open(path) as raw:
                content = gzip.GzipFile(fileobj=raw) if path.lower().endswith('.gz') else raw
                with io.TextIOWrapper(content, encoding='utf-8', errors='replace') as lines:
                    parse = analyzer.read_access if kind == 'access' else analyzer.read_errors
                    parse(lines)
            coverage[kind + '_files'] += 1
        except (OSError, ftplib.Error, EOFError):
            coverage['unavailable_files'] += 1
    return coverage


def run_web(args):
    site = args.site.lower().rstrip('.')
    if not re.fullmatch(r'[a-z0-9-]+(?:\.[a-z0-9-]+)+', site):
        raise ValueError("Enter the site's domain without a scheme, port or path.")
    if args.days < 1 or args.days > 365:
        raise ValueError("Choose a report window from 1 to 365 days.")
    if args.source == 'proxvox' and not (args.host and args.proxvox_dir and args.container):
        raise ValueError("PROX VOX needs its authorized client directory, host and container ID.")
    if args.source == 'local' and not (args.directory or args.access_file or args.error_file):
        raise ValueError("Choose a local log folder or explicitly name the access or error files.")
    if args.profile and (args.host or args.user or args.port or args.sftp_key):
        raise ValueError("Choose an existing profile or an explicitly entered login.")
    if args.sftp_key and args.source != 'sftp':
        raise ValueError("An SSH key is only used with SFTP.")
    if args.trust_certificate and args.source != 'ftps':
        raise ValueError("Certificate trust applies only to FTPS.")
    if not -23 <= args.error_utc_offset <= 23:
        raise ValueError("Enter the server error log's UTC offset in hours.")

    until = datetime.now(timezone.utc)
    a = WebLogAnalysis(site, until - timedelta(days=args.days), until,
                       error_zone=timezone(timedelta(hours=args.error_utc_offset)))
    selected = [('access', path) for path in args.access_file] + [('error', path) for path in args.error_file]
    if args.source != 'local' and selected:
        for kind, path in selected:
            name = path.rsplit('/', 1)[-1]
            if (not re.fullmatch(r'[A-Za-z0-9_.-]+', name) or not path.startswith('/')
                    or '..' in path.split('/') or (kind not in name.lower() and not name.startswith(site))):
                raise ValueError("Use absolute server paths to named access and error logs.")
    with source_for(args) as source:
        files = read_site(source, a, args.directory, selected)
    payload = a.report(identify=args.identify)
    payload["files"] = files
    payload["notes"] = [
        "User-agent classifications estimate request types. They are not unique visitor counts.",
        "Absent activity may be served by a proxy cache or omitted from the access log.",
        "Probe counts cover requested paths and include ordinary traffic to application routes.",
        "Reported sources depend on which client address the server logs.",
    ]
    if not files["error_files"]:
        payload["notes"].append("No per-site Apache error log was read.")
    if not files["access_files"]:
        payload["notes"].append("No per-site Apache access log was read.")
    if not payload["timing_samples"]:
        payload["notes"].append("No recognised response timings were recorded.")
    coverage = payload['coverage']
    lines = [f"Web log report for {payload['site']}",
             f"Access coverage: {coverage['from']} to {coverage['through']} ({coverage['days']} days with requests).",
             "Silences: " + (", ".join(f"{x['route']} ({x['days']} days)" for x in payload['silences']) or "none found"),
             f"Traffic: {payload['traffic']['requests']:,} requests. Estimates: {payload['traffic']['requests_by_user_agent']}.",
             f"4xx: {payload['http_errors']['4xx']['count']:,}. 5xx: {payload['http_errors']['5xx']['count']:,}.",
             f"Apache error events by severity: {payload['web_server_error_events']}.",
             f"Log files: {files['access_files']} access, {files['error_files']} error, {files['unavailable_files']} unavailable."]
    for heading, rows in (("Top pages", payload["traffic"]["top_pages"]),
                          ("Top referrers", payload["traffic"]["top_referrers"]),
                          ("4xx routes", payload["http_errors"]["4xx"]["routes"]),
                          ("5xx routes", payload["http_errors"]["5xx"]["routes"])):
        if rows:
            lines.append(heading + ": " + ", ".join(f"{row['name']} ({row['requests']:,})" for row in rows))
    for item in payload["timings"]:
        lines.append(f"Timing {item['route']}: {item['samples']} samples, mean {item['mean_ms']} ms, max {item['max_ms']} ms.")
    lines.append("Security trends")
    for group in payload["security_trends"]["groups"]:
        paths = ", ".join(f"{row['name']} ({row['requests']:,})" for row in group["paths"])
        lines.append(f"  {group['system']}: {group['requests']:,} requests. {paths}")
    for week, counts in payload["security_trends"]["weeks_beginning_utc"].items():
        split = ", ".join(f"{label}: {count:,}" for label, count in sorted(counts.items()))
        lines.append(f"  Week of {week} UTC: {split}")
    lines.append("Security: " + ", ".join(f"{k.replace('_', ' ')}: {v:,}" for k, v in payload["probes"].items()))
    return payload, "\n".join(lines + payload["notes"])


# ===== SNAPSMACK EOF =====
