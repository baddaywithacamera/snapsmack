"""
Smack Up Your Backup — hub_discovery.py
Multisite hub/spoke discovery and auto-populate from blog settings.

Connects to a SnapSmack blog, authenticates as admin, hits suyb-data.php
to pull the spoke list and cloud configuration. For spoke blogs that are
already in the multisite network, can also query them via the multisite
API (Bearer token) to fetch their backup config.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.


import json
import os
import sys
import requests
from typing import Dict, List, Optional, Tuple

# Shared transport guard. This is the file SECAUDIT 037 named when it deferred
# "refusing plaintext-http admin login", and that SECAUDIT 040 recorded as
# resolved. SECAUDIT 042 found it had never imported the helper. It posts an
# account password, so it refuses rather than warns.
_SHARED_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '_shared')
if os.path.isdir(_SHARED_DIR) and _SHARED_DIR not in sys.path:
    sys.path.insert(0, _SHARED_DIR)
try:
    from snap_stepup import insecure_transport_reason
except Exception:                      # helper absent from an old build
    def insecure_transport_reason(base_url: str) -> str:
        """Fail CLOSED: if we cannot verify the URL, only https:// is accepted."""
        u = str(base_url).strip().lower()
        if u.startswith('https://'):
            return ''
        for host in ('http://localhost', 'http://127.', 'http://[::1]'):
            if u.startswith(host):
                return ''
        return ('This site URL is not https://, so your admin password would be '
                'sent across the network in the clear.')


class DiscoveryError(Exception):
    """Raised when hub discovery fails."""
    pass


class HubDiscovery:
    """Connects to a SnapSmack hub and discovers its spoke network."""

    def __init__(self, site_url: str, admin_user: str = "", admin_pass: str = "",
                 api_key: str = "", timeout: int = 30, login_slug: str = "snap-in"):
        self.site_url = site_url.rstrip("/")
        self.admin_user = admin_user
        self.admin_pass = admin_pass
        self.api_key = (api_key or "").strip()
        self.timeout = timeout
        self.login_slug = (login_slug or "snap-in").strip().strip("/") or "snap-in"
        self._session: Optional[requests.Session] = None

    def _ensure_session(self) -> requests.Session:
        """Log into the blog's admin panel and return an authenticated session."""
        if self._session is not None:
            return self._session

        s = requests.Session()
        s.headers["User-Agent"] = "SmackUpYourBackup/1.0"

        # Scoped key auth (preferred): no login, send the 'suyb' typed key as a
        # Bearer token on every request. Validated by core/api-auth.php.
        if self.api_key:
            s.headers["Authorization"] = f"Bearer {self.api_key}"
            self._session = s
            return s

        # Refused before the password leaves the process. Note this sits AFTER
        # the api_key branch above on purpose: a Bearer key path returns earlier
        # and is not gated here, matching the key-vs-password line 039 drew.
        _reason = insecure_transport_reason(self.site_url)
        if _reason:
            raise DiscoveryError(_reason)

        login_url = f"{self.site_url}/{self.login_slug}"
        try:
            resp = s.post(login_url, data={
                "username": self.admin_user,
                "password": self.admin_pass,
            }, timeout=self.timeout, allow_redirects=True)
        except requests.RequestException as e:
            raise DiscoveryError(f"Could not connect to {login_url}: {e}")

        # Check login succeeded — SnapSmack redirects to smack-admin.php
        if resp.status_code != 200:
            raise DiscoveryError(
                f"Login failed (HTTP {resp.status_code}). Check URL and credentials."
            )
        # Verify we have an admin session — look for a session cookie
        if not any("PHPSESSID" in c.name or "snapsess" in c.name.lower()
                    for c in s.cookies):
            # Some installs use custom cookie names — check response content
            if "login" in resp.url.lower() and "error" in resp.text.lower():
                raise DiscoveryError("Login failed. Check admin username and password.")

        self._session = s
        return s

    def fetch_suyb_data(self) -> Dict:
        """Hit suyb-data.php and return the full response dict.

        Returns dict with keys: ok, site_url, site_name, cloud_config,
        backup_status, multisite.
        """
        s = self._ensure_session()
        url = f"{self.site_url}/suyb-data.php"
        try:
            resp = s.get(url, timeout=self.timeout)
        except requests.RequestException as e:
            raise DiscoveryError(f"Could not reach {url}: {e}")

        if resp.status_code != 200:
            raise DiscoveryError(
                f"suyb-data.php returned HTTP {resp.status_code}. "
                "Is the blog running SnapSmack v0.7.9g or later?"
            )

        try:
            data = resp.json()
        except (ValueError, json.JSONDecodeError):
            raise DiscoveryError("suyb-data.php returned invalid JSON.")

        if not data.get("ok"):
            raise DiscoveryError("suyb-data.php returned an error response.")

        return data

    def discover_spokes(self) -> Tuple[Dict, List[Dict]]:
        """Connect to a hub, return (hub_info, spoke_list).

        hub_info is a dict with: site_url, site_name, cloud_config, backup_status
        spoke_list is a list of dicts from multisite.nodes with role='spoke'
        """
        data = self.fetch_suyb_data()

        hub_info = {
            "site_url":      data.get("site_url", self.site_url),
            "site_name":     data.get("site_name", ""),
            "cloud_config":  data.get("cloud_config", {}),
            "backup_status": data.get("backup_status", {}),
        }

        ms = data.get("multisite", {})
        all_nodes = ms.get("nodes", [])
        # Filter to spokes only — the hub itself is not a "spoke"
        spokes = [n for n in all_nodes if n.get("role") == "spoke"]

        return hub_info, spokes

    def fetch_spoke_backup_config(self, spoke_url: str,
                                  api_key: str) -> Optional[Dict]:
        """Query a spoke's multisite/backup/config endpoint using its API key.

        Returns dict with: site_url, site_name, cloud_provider, cloud_folder_id, version
        or None on failure.
        """
        url = f"{spoke_url.rstrip('/')}/api.php?route=multisite/backup/config"
        try:
            resp = requests.get(url, headers={
                "Authorization": f"Bearer {api_key}",
                "User-Agent": "SmackUpYourBackup/1.0",
            }, timeout=self.timeout)
        except requests.RequestException:
            return None

        if resp.status_code != 200:
            return None

        try:
            data = resp.json()
        except (ValueError, json.JSONDecodeError):
            return None

        return data if data.get("ok") else None

    def close(self) -> None:
        """Close the HTTP session."""
        if self._session:
            self._session.close()
            self._session = None


def build_profiles_from_spokes(
    hub_info: Dict,
    spokes: List[Dict],
    spoke_configs: Dict[str, Dict],
    default_backup_dir: str = "",
    global_cloud: Optional[Dict] = None,
    hub_api_key: str = "",
) -> List[Dict]:
    """Turn discovered spokes into SUYB profile dicts ready for save_profile().

    Args:
        hub_info:        Dict from discover_spokes() with hub's own config
        spokes:          List of spoke dicts from discover_spokes()
        spoke_configs:   Map of spoke site_url → backup/config response
        default_backup_dir: Base directory for backups (subfolders per blog)

    Returns:
        List of profile dicts compatible with profile_manager.save_profile()
    """
    import os
    import profile_manager

    profiles = []

    gc = global_cloud or {}

    # Hub profile first
    hub_url = hub_info.get("site_url", "").rstrip("/")
    hub_cloud = hub_info.get("cloud_config", {})
    hub_tmpl = profile_manager.new_profile_template()
    hub_tmpl.update({
        "name":                   hub_info.get("site_name", "Hub"),
        "site_url":               hub_info.get("site_url", ""),
        "discovered_from_hub":    normalize_site_url(hub_url),
        "api_key":                hub_api_key,
        "backup_method":          "cloud",
        "cloud_provider":         gc.get("cloud_provider") or hub_cloud.get("provider") or "google_drive",
        "cloud_credentials_file": "",   # inherit the one global Drive credential
        "cloud_folder_id":        hub_cloud.get("folder_id", ""),
        "backup_dir":             os.path.join(default_backup_dir,
                                         _safe_dirname(hub_info.get("site_name", "hub")))
                                  if default_backup_dir else "",
    })
    profiles.append(hub_tmpl)

    # Spoke profiles
    for spoke in spokes:
        url  = spoke.get("site_url", "").rstrip("/")
        name = spoke.get("site_name", "") or _name_from_url(url)
        cfg  = spoke_configs.get(url, {})

        tmpl = profile_manager.new_profile_template()
        tmpl.update({
            "name":                   name,
            "site_url":               url,
            "discovered_from_hub":    normalize_site_url(hub_url),
            # 0.7.261: PREFER the least-privilege backup key (valid only on
            # multisite/backup/*). Fall back to the full api_key_local for spokes
            # that have not re-joined since the scoped-key release.
            "api_key":                spoke.get("api_key_backup") or spoke.get("api_key_local", ""),
            "backup_method":          "cloud",
            "cloud_provider":         gc.get("cloud_provider") or cfg.get("cloud_provider") or "google_drive",
            "cloud_credentials_file": "",   # inherit the one global Drive credential
            "cloud_folder_id":        cfg.get("cloud_folder_id", ""),
        })

        if default_backup_dir:
            tmpl["backup_dir"] = os.path.join(default_backup_dir,
                                               _safe_dirname(name))

        profiles.append(tmpl)

    return profiles


def resolve_cloud_config(global_cloud: Optional[Dict],
                         hub_cloud: Optional[Dict]) -> Dict:
    """Work out the effective Drive/cloud setup for hub-pull backups, drawing on
    what is ALREADY configured so a guided setup asks ONLY for what is missing.

    Sean's rule: "enter Drive info once IF NOT PRESENT ALREADY SOMEWHERE." This
    is the pure-logic core of that — the guided wizard calls it, then prompts for
    nothing that came back auto-filled.

    Sources, most-trusted first:
      1. SUYB's own global cloud config (the [cloud] ini section, entered once).
         Shape: {cloud_provider, cloud_credentials_file, cloud_folder_id}.
      2. The hub's advertised cloud_config from suyb-data.php. Shape:
         {provider, folder_id}. The hub NEVER sends the credential — that is a
         local OAuth file SUYB holds — so it can supply provider + folder only.

    Returns:
      {
        'provider':         str,        # effective provider (default google_drive)
        'credentials_file': str,        # local OAuth file; '' if not set anywhere
        'folder_id':        str,        # target folder; '' if unknown
        'source':           {field: 'global'|'hub'|'default'|''},
        'missing':          [fields the user must still supply, in ask order],
        'ready':            bool,       # True when nothing is missing
      }

    'missing' only ever holds fields that cannot be auto-filled:
      - 'credentials_file' when no local OAuth file is configured (enter once)
      - 'folder_id' when neither global nor hub advertises a target folder
    provider is never "missing"; it falls back to google_drive.
    """
    gc = global_cloud or {}
    hc = hub_cloud or {}

    g_provider = (gc.get("cloud_provider") or "").strip()
    g_creds    = (gc.get("cloud_credentials_file") or "").strip()
    g_folder   = (gc.get("cloud_folder_id") or "").strip()
    h_provider = (hc.get("provider") or "").strip()
    h_folder   = (hc.get("folder_id") or "").strip()

    source = {}

    # provider — global wins, then hub, then a sensible default
    if g_provider and g_provider != "none":
        provider, source["provider"] = g_provider, "global"
    elif h_provider and h_provider != "none":
        provider, source["provider"] = h_provider, "hub"
    else:
        provider, source["provider"] = "google_drive", "default"

    # credentials_file — LOCAL only; the hub cannot supply it
    if g_creds:
        credentials_file, source["credentials_file"] = g_creds, "global"
    else:
        credentials_file, source["credentials_file"] = "", ""

    # folder_id — global wins, then hub
    if g_folder:
        folder_id, source["folder_id"] = g_folder, "global"
    elif h_folder:
        folder_id, source["folder_id"] = h_folder, "hub"
    else:
        folder_id, source["folder_id"] = "", ""

    missing = []
    if not credentials_file:
        missing.append("credentials_file")
    if not folder_id:
        missing.append("folder_id")

    return {
        "provider":         provider,
        "credentials_file": credentials_file,
        "folder_id":        folder_id,
        "source":           source,
        "missing":          missing,
        "ready":            not missing,
    }


def normalize_site_url(url: str) -> str:
    """Normalise a site URL for duplicate detection (lowercase scheme/host, no trailing slash)."""
    raw = str(url or "").strip()
    if not raw:
        return ""
    from urllib.parse import urlparse, urlunparse
    parsed = urlparse(raw)
    scheme = (parsed.scheme or "https").lower()
    netloc = (parsed.netloc or "").lower()
    path = (parsed.path or "").rstrip("/")
    if not netloc and path:
        return path.lower()
    return urlunparse((scheme, netloc, path, "", "", ""))


def _unique_profile_name(base_name: str, site_url: str, existing_names: set) -> str:
    """Return a profile name not present in existing_names (case-insensitive)."""
    candidate = (base_name or "").strip() or _name_from_url(site_url) or "Blog"
    if candidate.lower() not in existing_names:
        return candidate
    host = _name_from_url(site_url)
    disambiguated = f"{candidate} ({host})" if host else candidate
    if disambiguated.lower() not in existing_names:
        return disambiguated
    n = 2
    while f"{disambiguated} #{n}".lower() in existing_names:
        n += 1
    return f"{disambiguated} #{n}"


def _unique_backup_dir(base_dir: str, profile_name: str, existing_dirs: set) -> str:
    """Return a backup_dir path not used by any existing profile."""
    import os
    parent = os.path.dirname(base_dir) if base_dir else ""
    stem = _safe_dirname(profile_name)
    candidate = os.path.join(parent, stem) if parent else (base_dir or "")
    if not candidate:
        return ""
    norm = lambda p: os.path.normcase(os.path.abspath(p))
    if norm(candidate) not in existing_dirs:
        return candidate
    n = 2
    while norm(f"{candidate}_{n}") in existing_dirs:
        n += 1
    return f"{candidate}_{n}"


def save_discovered_profiles(
    profiles: List[Dict],
    profile_manager_mod,
    default_backup_dir: str = "",
) -> Dict:
    """Save discovered profiles using normalized site_url dedupe and unique names/dirs.

    Returns {'created': int, 'skipped': int, 'names': list[str], 'skipped_items': list[dict]}.
    """
    import os
    existing_names = set()
    existing_nameless = set()
    existing_urls = set()
    existing_dirs = set()
    for existing_name in profile_manager_mod.list_profiles():
        existing_names.add(str(existing_name).strip().lower())
        loaded = profile_manager_mod.load_profile(existing_name) or {}
        u = normalize_site_url(loaded.get("site_url", ""))
        if u:
            existing_urls.add(u)
        else:
            existing_nameless.add(str(existing_name).strip().lower())
        d = str(loaded.get("backup_dir", "") or "").strip()
        if d:
            existing_dirs.add(os.path.normcase(os.path.abspath(d)))

    created = skipped = 0
    created_names = []
    skipped_items = []
    for p in profiles:
        candidate = dict(p)
        site_url = str(candidate.get("site_url", "") or "").strip()
        norm_url = normalize_site_url(site_url)
        orig_name = str(candidate.get("name", "") or "").strip()

        if (norm_url and norm_url in existing_urls) or (orig_name.lower() in existing_nameless):
            skipped += 1
            skipped_items.append({"name": orig_name, "site_url": site_url, "reason": "duplicate_url"})
            continue

        unique_name = _unique_profile_name(orig_name, site_url, existing_names)
        candidate["name"] = unique_name

        bdir = str(candidate.get("backup_dir", "") or "").strip()
        if not bdir and default_backup_dir:
            bdir = os.path.join(default_backup_dir, _safe_dirname(unique_name))
        if bdir:
            bdir = _unique_backup_dir(bdir, unique_name, existing_dirs)
            candidate["backup_dir"] = bdir
            existing_dirs.add(os.path.normcase(os.path.abspath(bdir)))

        profile_manager_mod.save_profile(candidate)
        existing_names.add(unique_name.lower())
        if norm_url:
            existing_urls.add(norm_url)
        created += 1
        created_names.append(unique_name)

    return {
        "created": created,
        "skipped": skipped,
        "names": created_names,
        "skipped_items": skipped_items,
    }


def _safe_dirname(name: str) -> str:
    """Turn a blog name into a safe directory component."""
    safe = name.replace("/", "_").replace("\\", "_").replace(":", "_").strip()
    return safe or "blog"


def _name_from_url(url: str) -> str:
    """Extract a readable name from a URL."""
    from urllib.parse import urlparse
    host = urlparse(url).hostname or url
    return host.replace("www.", "")
# ===== SNAPSMACK EOF =====
