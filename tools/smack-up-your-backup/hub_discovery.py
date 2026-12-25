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
from urllib.parse import urlsplit, urlunsplit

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


class DiscoverySaveError(DiscoveryError):
    """A discovery save stopped after zero or more successful writes."""

    def __init__(self, created, skipped, remaining):
        self.created = created
        self.skipped = skipped
        self.remaining = remaining
        super().__init__(
            f"Discovery stopped while saving. Saved {len(created)}, skipped {skipped}, "
            f"and did not finish {len(remaining)}. Retry discovery to save the rest."
        )


def _without_url_credentials(url: str) -> str:
    """Keep endpoint addresses separate from discovery credentials."""
    value = str(url or "").strip()
    try:
        parts = urlsplit(value)
    except ValueError:
        raise DiscoveryError("Discovery received an invalid site URL.") from None
    if not parts.netloc and "@" in parts.path.lstrip("/").split("/", 1)[0]:
        raise DiscoveryError("Discovery received an invalid site URL.")
    if "@" in parts.netloc:
        value = urlunsplit(parts._replace(netloc=parts.netloc.rsplit("@", 1)[1]))
    # SS-1948: a password holding "/", "?" or "#" ends the address early, so
    # its tail and the real host land after the authority and survive the
    # strip above. A site address never contains "@"; refuse rather than keep
    # what may be part of a password.
    if "@" in value:
        raise DiscoveryError("Discovery received an invalid site URL.")
    return value


class HubDiscovery:
    """Connects to a SnapSmack hub and discovers its spoke network."""

    def __init__(self, site_url: str, admin_user: str = "", admin_pass: str = "",
                 api_key: str = "", timeout: int = 30, login_slug: str = "snap-in"):
        self.site_url = _without_url_credentials(site_url).rstrip("/")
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
            "site_url":      _without_url_credentials(data.get("site_url", self.site_url)),
            "site_name":     data.get("site_name", ""),
            "cloud_config":  data.get("cloud_config", {}),
            "backup_status": data.get("backup_status", {}),
        }

        ms = data.get("multisite", {})
        all_nodes = ms.get("nodes", [])
        # Filter to spokes only — the hub itself is not a "spoke"
        spokes = [
            dict(node, site_url=_without_url_credentials(node.get("site_url", "")))
            for node in all_nodes if node.get("role") == "spoke"
        ]

        return hub_info, spokes

    def fetch_spoke_backup_config(self, spoke_url: str,
                                  api_key: str) -> Optional[Dict]:
        """Query a spoke's multisite/backup/config endpoint using its API key.

        Returns dict with: site_url, site_name, cloud_provider, cloud_folder_id, version
        or None on failure.
        """
        try:
            site_url = _without_url_credentials(spoke_url).rstrip("/")
        except DiscoveryError:
            return None
        url = f"{site_url}/api.php?route=multisite/backup/config"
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
    hub_cloud = hub_info.get("cloud_config", {})
    hub_url = _without_url_credentials(hub_info.get("site_url", ""))
    hub_tmpl = profile_manager.new_profile_template()
    hub_tmpl.update({
        "name":                   hub_info.get("site_name", "Hub"),
        "site_url":               hub_url,
        "discovered_from_hub":    hub_url,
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
        raw_url = spoke.get("site_url", "").rstrip("/")
        url = _without_url_credentials(raw_url)
        name = spoke.get("site_name", "") or _name_from_url(url)
        cfg = spoke_configs.get(url, spoke_configs.get(raw_url, {}))

        tmpl = profile_manager.new_profile_template()
        tmpl.update({
            "name":                   name,
            "site_url":               url,
            "discovered_from_hub":    hub_url,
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


def _site_identity(url):
    """Match site addresses without merging distinct schemes or install paths."""
    value = _without_url_credentials(url)
    parts = urlsplit(value)
    if not parts.scheme or not parts.netloc:
        return value.rstrip("/")
    return urlunsplit((parts.scheme.lower(), parts.netloc.lower(),
                       parts.path.rstrip("/"), parts.query, parts.fragment))


def _backup_dir_identity(path):
    """Compare Windows aliases and resolve existing directory links."""
    target = os.path.normcase(os.path.realpath(path))
    if os.name == "nt":
        target = os.sep.join(part.rstrip(" .") for part in target.split(os.sep))
    return target


# Characters Windows refuses in a file name. ":" also turns "Q:Photos.json"
# into a path on drive Q, outside the profiles folder.
_RESERVED_CHARS = set('<>:"|?*')
_RESERVED_STEMS = {"CON", "PRN", "AUX", "NUL",
                   *("COM%d" % i for i in range(1, 10)),
                   *("LPT%d" % i for i in range(1, 10))}


def _storable_name(name) -> str:
    """A profile name whose file is a plain file inside the profiles folder."""
    out = "".join("_" if ch in _RESERVED_CHARS or ord(ch) < 32 else ch
                  for ch in str(name or "")).strip()
    return _unreserved_stem(out)


def _unreserved_stem(name: str) -> str:
    """Windows reserves CON, NUL, COM1 and the rest by the part before the
    FIRST dot, so "CON.txt" and "nul.tar.gz" are reserved too. The underscore
    goes on that stem: "CON.txt" -> "CON_.txt", "Com1" -> "Com1_"."""
    stem, dot, rest = name.partition(".")
    core = stem.rstrip(" ")
    if core.upper() in _RESERVED_STEMS:
        return core + "_" + stem[len(core):] + dot + rest
    return name


def _profile_file_key(name) -> str:
    """The profile file a name is stored in (profile_manager._profile_path),
    compared the way Windows compares file names."""
    return str(name).replace("/", "_").replace("\\", "_").casefold()


def _taken_profile_files(manager, names) -> set:
    """Every profile file in use: saved names, and on real storage every .json
    already in the folder, profile or not (a Drive auth file lives there)."""
    taken = {_profile_file_key(n) for n in names}
    folder = getattr(manager, "PROFILES_DIR", "")
    if isinstance(folder, str) and folder and os.path.isdir(folder):
        for fname in os.listdir(folder):
            if fname.lower().endswith(".json"):
                taken.add(fname[:-5].casefold())
    return taken


def _unused_profile_name(name: str, site: str, taken: set) -> str:
    """Keep the name if its file is free, else name it after its site."""
    if _profile_file_key(name) not in taken:
        return name
    base = name + " (" + _safe_dirname(site) + ")"
    candidate = base
    suffix = 2
    while _profile_file_key(candidate) in taken:
        candidate = base + " " + str(suffix)
        suffix += 1
    return candidate


def save_discovered_profiles(profiles, manager):
    """Add new sites only; preserve existing names, secrets and local settings.

    Every name, profile file and backup folder is settled for the whole batch
    before the first write, so a failure part-way reports exactly what was
    saved and what was not, and a retry skips the saved sites by address.
    """
    names = set(manager.list_profiles())
    sites = set()
    destinations = set()
    for name in names:
        saved = manager.load_profile(name)
        if not saved:
            continue
        if saved.get("site_url"):
            try:
                sites.add(_site_identity(saved["site_url"]))
            except DiscoveryError:
                sites.add(str(saved["site_url"]).strip().rstrip("/"))
        if saved.get("backup_dir"):
            destinations.add(_backup_dir_identity(saved["backup_dir"]))
    taken = _taken_profile_files(manager, names)
    plan = []
    skipped = 0
    for profile in list(profiles):
        original = profile.get("name", "")
        url = _without_url_credentials(profile.get("site_url", ""))
        site = _site_identity(url)
        name = _storable_name(original)
        if not name or not site or site in sites:
            skipped += 1
            continue
        profile = dict(profile, site_url=url)
        if "discovered_from_hub" in profile:
            profile["discovered_from_hub"] = _without_url_credentials(profile["discovered_from_hub"])
        name = _unused_profile_name(name, site, taken)
        if name != original:
            profile["name"] = name
            if profile.get("backup_dir"):
                profile["backup_dir"] = os.path.join(
                    os.path.dirname(profile["backup_dir"]), _safe_dirname(name))
        destination = profile.get("backup_dir")
        if destination:
            identity = _backup_dir_identity(destination)
            if identity in destinations:
                base = os.path.normpath(destination).rstrip(" .")
                suffix = 2
                while identity in destinations:
                    destination = f"{base}-{suffix}"
                    identity = _backup_dir_identity(destination)
                    suffix += 1
                profile["backup_dir"] = destination
            destinations.add(identity)
        taken.add(_profile_file_key(name))
        sites.add(site)
        plan.append(profile)
    created = []
    for index, profile in enumerate(plan):
        try:
            manager.save_profile(profile)
        except Exception:
            remaining = [p["name"] for p in plan[index:]]
            raise DiscoverySaveError(created, skipped, remaining) from None
        created.append(profile["name"])
    return created, skipped


def _safe_dirname(name: str) -> str:
    """Turn a blog name into a safe directory component."""
    safe = "".join("_" if ch in "/\\" or ch in _RESERVED_CHARS or ord(ch) < 32 else ch
                   for ch in name).strip()
    return _unreserved_stem(safe) or "blog"


def _name_from_url(url: str) -> str:
    """Extract a readable name from a URL."""
    from urllib.parse import urlparse
    host = urlparse(url).hostname or url
    return host.replace("www.", "")
# ===== SNAPSMACK EOF =====
