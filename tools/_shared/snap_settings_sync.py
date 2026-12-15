"""One network boundary for hub-owned portable per-site settings."""

from datetime import datetime, timezone

import requests

import snap_creds
import snap_profiles
import snap_site_settings

try:
    import snap_site_scope   # X-Snap-Site header (mutual-auth A1, SECAUDIT 054)
except Exception:  # noqa: BLE001
    # tools/_shared may not be on sys.path yet at this point in the file (each
    # tool adds it at a different spot). Find it from here; frozen exes bundle
    # it next to the entry script.
    import os as _sso, sys as _sss
    _d = _sso.path.dirname(_sso.path.abspath(__file__))
    for _up in range(4):
        _cand = _sso.path.join(_d, "_shared")
        if _sso.path.isdir(_cand):
            if _cand not in _sss.path:
                _sss.path.insert(0, _cand)
            break
        _d = _sso.path.dirname(_d)
    try:
        import snap_site_scope
    except Exception:  # noqa: BLE001
        snap_site_scope = None


def _site_scope(site_url):
    return snap_site_scope.header(site_url) if snap_site_scope else {}



class SyncError(RuntimeError):
    pass


def _connection():
    snap_creds.init()
    hub = snap_creds.get("hub_url").strip().rstrip("/")
    key = snap_creds.get("hub_key").strip()
    if not hub or not key:
        raise SyncError("SNAP HQ needs a hub URL and hub API key")
    return hub, key


def refresh_all(timeout=25):
    """Refresh every portable mirror the hub knows about.

    Saved settings survive any failure, and a site the hub says nothing about is
    left exactly as it is. An empty answer used to replace every profile's prompts
    and sizes with the built-in defaults (SS-1974).
    """
    hub, key = _connection()
    try:
        reply = requests.get(hub + "/suyb-data.php",
            headers={"Authorization": "Bearer " + key, "User-Agent": "SnapHQ/0.3"},
            timeout=timeout)
        reply.raise_for_status()
        rows = reply.json().get("portable_sites") or {}
    except Exception as exc:
        raise SyncError(str(exc)) from exc
    synced = datetime.now(timezone.utc).isoformat()
    updated = []
    for profile in snap_profiles.list_profiles():
        site = (profile.get("site_url") or "").rstrip("/")
        row = rows.get(site) if isinstance(rows, dict) else None
        if not isinstance(row, dict) or not row.get("settings"):
            continue
        # What the hub sends is laid over what is saved, so a setting it does not
        # mention is kept rather than reset.
        profile["portable"] = snap_site_settings.validate_portable(
            {**(profile.get("portable") or {}), **row["settings"]})
        profile["portable_sync"] = {"synced_at": synced, "hub_updated_at": row.get("updated_at")}
        snap_profiles.save(profile)
        updated.append(site)
    if not updated:
        raise SyncError("The hub sent no saved settings for any site, so nothing was changed.")
    return {"synced_at": synced, "sites": updated}


def save(site_url, values, timeout=25):
    """Write through to the hub. Cache only after the hub accepts the write."""
    hub, key = _connection()
    portable = snap_site_settings.validate_portable(values)
    try:
        reply = requests.post(hub + "/suyb-data.php",
            headers={"Authorization": "Bearer " + key, "User-Agent": "SnapHQ/0.3",
                     **_site_scope(hub)},
            json={"action": "save-site-settings", "site_url": site_url,
                  "settings": portable}, timeout=timeout)
        data = reply.json()
        if reply.status_code >= 400 or not data.get("ok"):
            raise SyncError(data.get("error") or "Hub rejected settings")
    except SyncError:
        raise
    except Exception as exc:
        raise SyncError(str(exc)) from exc
    profile = snap_profiles.load_by_site(site_url)
    if profile:
        profile["portable"] = portable
        profile["portable_sync"] = {"synced_at": datetime.now(timezone.utc).isoformat()}
        snap_profiles.save(profile)
    return data


def combined(site_url):
    profile = snap_profiles.load_by_site(site_url) or {}
    meta = profile.get("portable_sync") or {}
    return snap_site_settings.combined(site_url, profile.get("portable"),
        synced_at=meta.get("synced_at"), offline=True)

# ===== SNAPSMACK EOF =====
