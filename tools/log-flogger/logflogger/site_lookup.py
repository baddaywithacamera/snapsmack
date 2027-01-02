"""HQ/SUYB site discovery and read-only PROX VOX container lookup for TRAFFIC COP.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from __future__ import annotations

import json
import os
from pathlib import Path
import re
import sys
from urllib.parse import urlparse


def _shared_root() -> Path:
    return Path(os.path.abspath((os.environ.get('SNAPSMACK_HOME') or '').strip() or r'C:\snapsmack'))


def find_proxvox_dir() -> str:
    """Return the auto-detected PROX VOX client directory, or '' if absent."""
    candidates = [
        _shared_root() / 'proxvox' / 'current',
        _shared_root() / 'proxvox',
    ]
    for cand in candidates:
        if (cand / 'proxvox' / 'root_read.py').is_file():
            return str(cand)
    return ''


def find_proxvox_host() -> str:
    """Return the saved Proxmox host from PROX VOX config or container-map cache."""
    cfg = _shared_root() / 'config_files' / 'proxvox' / 'config.json'
    try:
        data = json.loads(cfg.read_text(encoding='utf-8'))
        base_url = str(data.get('base_url') or '').strip()
        if base_url:
            host = (urlparse(base_url).hostname or '').strip()
            if host:
                return host
    except Exception:
        pass
    cache = load_container_cache()
    return str(cache.get('pve_host') or '').strip()


def _cache_path() -> Path:
    base = Path(os.environ.get('APPDATA') or os.path.expanduser('~')) / 'SnapSmack' / 'traffic-cop'
    return base / 'container-map.json'


def load_container_cache() -> dict:
    try:
        data = json.loads(_cache_path().read_text(encoding='utf-8'))
        return data if isinstance(data, dict) else {}
    except Exception:
        return {}


def save_container_cache(cache: dict) -> None:
    path = _cache_path()
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(cache, indent=2, sort_keys=True), encoding='utf-8')


def load_site_catalog(*, skipped: list[str] | None = None) -> tuple[list[dict], str]:
    """Return (sites, plain_error) known to SNAP HQ (snap_profiles) and SUYB."""
    by_domain: dict[str, dict] = {}
    errors: list[str] = []
    try:
        import snap_profiles

        profiles = snap_profiles.list_profiles() if skipped is None else snap_profiles.list_profiles(skipped=skipped)
        for prof in profiles:
            url = str(prof.get('site_url') or '').strip()
            domain = (urlparse(url).hostname or '').lower().rstrip('.')
            if not domain:
                continue
            name = str(prof.get('site_name') or prof.get('name') or domain).strip()
            by_domain[domain] = {
                'domain': domain,
                'label': f'{domain} — {name}' if name and name.lower() != domain else domain,
                'site_url': url,
                'suyb_profile': '',
                'host': '',
                'user': '',
                'port': 0,
            }
    except Exception as exc:
        errors.append(f'SNAP HQ: {exc}')

    try:
        import profile_manager

        for pname in profile_manager.list_profiles():
            prof = profile_manager.load_profile(pname) or {}
            url = str(prof.get('site_url') or '').strip()
            domain = (urlparse(url).hostname or pname or '').lower().rstrip('.')
            if not domain:
                continue
            entry = by_domain.setdefault(domain, {
                'domain': domain,
                'label': f'{domain} — {pname}' if pname.lower() != domain else domain,
                'site_url': url,
                'suyb_profile': pname,
                'host': '',
                'user': '',
                'port': 0,
            })
            entry['suyb_profile'] = pname
            if prof.get('host'):
                entry['host'] = str(prof['host']).strip()
            if prof.get('user') or prof.get('username'):
                entry['user'] = str(prof.get('user') or prof.get('username')).strip()
            if prof.get('port'):
                try:
                    entry['port'] = int(prof['port'])
                except (TypeError, ValueError):
                    pass
    except Exception as exc:
        errors.append(f'SUYB: {exc}')

    sites = sorted(by_domain.values(), key=lambda item: item['domain'])
    if not sites and errors:
        return [], 'Could not load saved sites from SNAP HQ or SUYB; open Advanced to enter a site manually.'
    if not sites:
        return [], 'No sites are saved in SNAP HQ or SUYB yet; run Discover Fleet in SNAP HQ or open Advanced to enter one.'
    return sites, ''


def list_known_sites() -> list[dict]:
    """Return deduplicated sites known to SNAP HQ (snap_profiles) and SUYB."""
    sites, _ = load_site_catalog()
    return sites


def _vhost_matches_domain(conf_text: str, domain: str) -> bool:
    target = domain.lower().removeprefix('www.')
    cleaned = '\n'.join(line.split('#', 1)[0] for line in conf_text.splitlines())
    for pattern in (
        r'(?im)^\s*ServerName\s+(.+)$',
        r'(?im)^\s*ServerAlias\s+(.+)$',
        r'(?i)\bserver_name\s+([^;{}\n]+);',
    ):
        for match in re.finditer(pattern, cleaned):
            for token in match.group(1).split():
                cand = token.strip().lower().rstrip('.;')
                if cand == domain.lower() or cand.removeprefix('www.') == target:
                    return True
    return False


def _container_serves_domain(broker, vmid: int, domain: str) -> bool:
    for vhost_dir in ('/etc/apache2/sites-enabled', '/etc/nginx/sites-enabled'):
        try:
            entries = broker.listdir(vhost_dir, vmid=vmid)
        except Exception:
            continue
        for entry in entries:
            name = entry.get('name') if isinstance(entry, dict) else str(entry)
            if not name or name.startswith('.'):
                continue
            try:
                raw = broker.read_file(f'{vhost_dir}/{name}', vmid=vmid)
            except Exception:
                continue
            text = raw.decode('utf-8', 'replace') if isinstance(raw, bytes) else str(raw)
            if _vhost_matches_domain(text, domain):
                return True
    return False


def discover_container_for_domain(
    domain: str,
    proxvox_dir: str,
    host: str,
    *,
    cached_vmid: int | None = None,
    broker=None,
) -> tuple[int | None, str]:
    """Ask PROX VOX read-only which running LXC container serves `domain`."""
    domain = domain.lower().rstrip('.')
    if not domain:
        return None, 'Pick or enter a site domain first.'
    if not proxvox_dir or not host:
        return None, 'Proxmox host and PROX VOX client folder are needed to look up the container.'

    if broker is None:
        resolved = str(Path(proxvox_dir).resolve())
        if resolved not in sys.path:
            sys.path.insert(0, resolved)
        from proxvox.audit import AuditBuffer
        from proxvox.root_read import RootReadBroker
        from proxvox.session_access import call
        from snap_home import log_path

        status = call({'operation': 'status'})
        if not status.get('ok') or status['data']['seconds_remaining'] <= 0:
            return None, 'Open an active PROX VOX authorization window, then click Find Container.'
        broker = RootReadBroker(host, 'proxvox-root-ro', AuditBuffer(log_path('proxvox', 'web-read')))

    if cached_vmid is not None and cached_vmid > 0:
        if _container_serves_domain(broker, int(cached_vmid), domain):
            return int(cached_vmid), f'Confirmed container {cached_vmid} serves {domain}.'
        cache = load_container_cache()
        if (cache.get('domains') or {}).pop(domain, None) is not None:
            save_container_cache(cache)

    for item in broker.inventory():
        if str(item.get('status', '')).lower() != 'running':
            continue
        vmid = item.get('vmid')
        if vmid is None:
            continue
        vmid_int = int(vmid)
        if _container_serves_domain(broker, vmid_int, domain):
            cache = load_container_cache()
            domains = cache.setdefault('domains', {})
            domains[domain] = vmid_int
            cache['pve_host'] = host
            save_container_cache(cache)
            return vmid_int, f'Found container {vmid_int} serving {domain}.'

    cache = load_container_cache()
    if (cache.get('domains') or {}).pop(domain, None) is not None:
        save_container_cache(cache)
    return None, f'No container on the Proxmox host serves {domain}; it may be on shared hosting, so pick SFTP.'


# ===== SNAPSMACK EOF =====
