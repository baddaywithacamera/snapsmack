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

from .cloudflare import load_cloudflare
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


def run_probes_for_site(args):
    """Scan only the picked site's web access logs for SNAPSMACK-specific probes."""
    from . import probes as probes_mod

    site = args.site.lower().rstrip('.')
    if not re.fullmatch(r'[a-z0-9-]+(?:\.[a-z0-9-]+)+', site):
        raise ValueError("Pick a site on the Web logs tab (or enter a valid domain under Advanced).")
    if args.source == 'proxvox' and not (args.host and args.proxvox_dir and args.container):
        raise ValueError("PROX VOX needs its host and container ID on the Web logs tab.")
    if args.source == 'local' and not (args.directory or getattr(args, 'access_file', ())):
        raise ValueError("Choose a local log folder under Web logs → Advanced.")

    rep = probes_mod.ProbeReport()
    with source_for(args) as source:
        selected = discover_site_logs(source, site, args.directory)
        access_files = [path for kind, path in selected if kind == 'access']
        for path in access_files:
            with source.open(path) as raw:
                content = gzip.GzipFile(fileobj=raw) if path.lower().endswith('.gz') else raw
                with io.TextIOWrapper(content, encoding='utf-8', errors='replace') as lines:
                    probes_mod.scan_access_log(lines.read(), report=rep)
    return rep


def run_web(args):
    site = args.site.lower().rstrip('.')
    if not re.fullmatch(r'[a-z0-9-]+(?:\.[a-z0-9-]+)+', site):
        raise ValueError("Enter the site's domain without a scheme, port or path.")
    if args.days < 0:
        raise ValueError("Choose 0 (all dates) or a positive number of days.")
    if args.source == 'proxvox' and not (args.host and args.proxvox_dir and args.container):
        raise ValueError("PROX VOX needs its authorized client directory, host and container ID.")
    cf_files = getattr(args, 'cloudflare_file', ()) or ()
    cf_zone = (getattr(args, 'cloudflare_zone', '') or '').strip()
    if args.source == 'local' and not (args.directory or args.access_file or args.error_file or cf_files or cf_zone):
        raise ValueError("Choose a local log folder, access/error files, or Cloudflare input.")
    if args.profile and (args.host or args.user or args.port or args.sftp_key):
        raise ValueError("Choose an existing profile or an explicitly entered login.")
    if args.sftp_key and args.source != 'sftp':
        raise ValueError("An SSH key is only used with SFTP.")
    if args.trust_certificate and args.source != 'ftps':
        raise ValueError("Certificate trust applies only to FTPS.")
    if not -23 <= args.error_utc_offset <= 23:
        raise ValueError("Enter the server error log's UTC offset in hours.")

    until = datetime.now(timezone.utc)
    since = None if args.days == 0 else (until - timedelta(days=args.days))
    a = WebLogAnalysis(site, since, until,
                       error_zone=timezone(timedelta(hours=args.error_utc_offset)))
    selected = [('access', path) for path in args.access_file] + [('error', path) for path in args.error_file]
    if args.source != 'local' and selected:
        for kind, path in selected:
            name = path.rsplit('/', 1)[-1]
            if (not re.fullmatch(r'[A-Za-z0-9_.-]+', name) or not path.startswith('/')
                    or '..' in path.split('/') or (kind not in name.lower() and not name.startswith(site))):
                raise ValueError("Use absolute server paths to named access and error logs.")
    files = {'access_files': 0, 'error_files': 0, 'unavailable_files': 0}
    if args.source != 'local' or args.directory or selected:
        with source_for(args) as source:
            files = read_site(source, a, args.directory, selected)
    payload = a.report(identify=args.identify)
    cf_since = (since or (until - timedelta(days=30))).isoformat()
    cloudflare = load_cloudflare(files=cf_files, zone_id=cf_zone, since_iso=cf_since, until_iso=until.isoformat())
    if cloudflare is not None:
        payload["cloudflare"] = cloudflare
    payload["files"] = files
    payload["notes"] = [
        "Visits and unique visitors are estimates from salted hashed IP+UA (raw IPs are never stored or emitted).",
        "User-agent classifications estimate request types; fleet/update requests are separated from human traffic.",
        "Absent origin activity may be served by Cloudflare cache; compare with Cloudflare totals when provided.",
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
    t = payload['traffic']
    lines = [
        f"TRAFFIC COP report for {payload['site']}",
        f"Access coverage: {coverage['from']} to {coverage['through']} ({coverage['days']} days with requests).",
        "Silences: " + (", ".join(f"{x['route']} ({x['days']} days)" for x in payload['silences']) or "none found"),
        (
            f"Traffic: {t['requests']:,} total origin requests | "
            f"{t['human_page_views']:,} human page views | "
            f"~{t['visits_estimate']:,} visits (est.) | "
            f"~{t['unique_visitors_estimate']:,} unique visitors (est.) | "
            f"{t['fleet_requests']:,} fleet/update requests | "
            f"UA split: {t['requests_by_user_agent']}."
        ),
        f"4xx: {payload['http_errors']['4xx']['count']:,}. 5xx: {payload['http_errors']['5xx']['count']:,}.",
        f"Apache error events by severity: {payload['web_server_error_events']}.",
        f"Log files: {files['access_files']} access, {files['error_files']} error, {files['unavailable_files']} unavailable.",
    ]
    for heading, rows in (("Top pages", t["top_pages"]),
                          ("Top fleet endpoints", t["top_fleet_endpoints"]),
                          ("Top referrers", t["top_referrers"]),
                          ("Top origin countries", t["top_countries"]),
                          ("Top bot/crawler UAs", t["top_bot_agents"]),
                          ("4xx routes", payload["http_errors"]["4xx"]["routes"]),
                          ("5xx routes", payload["http_errors"]["5xx"]["routes"])):
        if rows:
            lines.append(heading + ": " + ", ".join(f"{row['name']} ({row['requests']:,})" for row in rows))
    if t["bot_spikes"]:
        lines.append("Bot/crawler geo spikes: " + ", ".join(
            f"{s['country']} ({s['bot_requests']:,}/{s['total_requests']:,} bot)" for s in t["bot_spikes"]))
    if cloudflare is not None:
        lines.append(
            f"Cloudflare: {cloudflare['requests']:,} requests | "
            f"{cloudflare['visits']:,} visits | {cloudflare['pageviews']:,} pageviews."
        )
        if cloudflare["top_countries"]:
            lines.append("Cloudflare countries: " + ", ".join(
                f"{r['name']} ({r['requests']:,})" for r in cloudflare["top_countries"]))
        if cloudflare["top_paths"]:
            lines.append("Cloudflare top paths: " + ", ".join(
                f"{r['name']} ({r['requests']:,})" for r in cloudflare["top_paths"]))
        if cloudflare["country_spikes"]:
            lines.append("Cloudflare geo spikes: " + ", ".join(
                f"{s['country']} ({s['share_percent']}%)" for s in cloudflare["country_spikes"]))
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
