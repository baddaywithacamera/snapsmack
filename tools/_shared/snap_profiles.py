"""
SNAPSMACK — snap_profiles.py  (the ONE cross-tool connection-profile store)

Every SnapSmack desktop tool used to keep its own per-site connection profiles in
its own folder — SYBU in `sybu\\profiles`, GYSS in `config_files\\gyss`, and so on —
so a blog you set up in one tool was invisible to the next. This is the shared
store that fixes that: one JSON file per site under

    <root>\\shared_library\\profiles\\<site_key>.json

keyed by the site's address (snap_home.site_key), so EVERY tool computes the same
filename for the same blog and therefore finds what another tool saved. Set a blog
up once; the rest pick it up.

CANONICAL ON-DISK SHAPE:

    {
      "schema": 2,
      "name":        "Forever Photograph",         # display name
      "site_url":    "https://foreverphotograph.ing",
      "last_connected": null,
      "extras": { ... }                             # tool-specific / blog-default
                                                    #   keys. A tool that doesn't
                                                    #   know a key ignores it; the
                                                    #   value still travels intact.
    }

In memory a profile carries a plaintext ``api_key`` hydrated from the protected
shared credential vault.  No credential is written to profile JSON.  Schema-1
base64/plaintext fields are accepted only as migration input, verified in the
vault, and then atomically scrubbed from the profile.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""

from contextvars import ContextVar
import json
import logging
import os

# snap_home is a sibling in tools/_shared; tools put _shared on sys.path before
# importing this, exactly as they do for snap_home / shared creds.
from snap_home import legacy_site_key, profiles_dir, site_key
import snap_creds
import snap_site_settings


SCHEMA = 2
_log = logging.getLogger(__name__)
_inventory_warnings = ContextVar("profile_inventory_warnings", default=None)

# Keys that live at the top level of a canonical profile. Anything else a caller
# hands us is preserved under "extras" so tool-specific fields travel with the
# profile without polluting the shared core.
_CORE_KEYS = {"name", "site_url", "api_key", "last_connected", "extras",
              "portable", "portable_sync"}
_SECRET_EXTRA_KEYS = {
    "api_key", "api_key_local", "api_key_remote", "api_key_backup",
    "api_key_gyss", "api_key_sybu", "api_key_ohsnap", "api_key_tyswy",
    "api_key_unzucker", "api_key_flkrfckr", "api_key_smackpress",
    "api_key_bloggerflogger", "api_key_smackthemup_publish",
    "heartbeat_key", "backup_key",
}


def _legacy_deobfuscate(blob: str) -> str:
    if not blob:
        return ""
    return snap_creds.decode_legacy_base64(blob)


def _path_for_site(site_url: str) -> str:
    return os.path.join(profiles_dir(), site_key(site_url) + ".json")


def _atomic_write(path: str, data: dict) -> None:
    """Recovered post-652D-merge — save() calls this; the merge dropped it and
    every profile save crashed with NameError."""
    os.makedirs(os.path.dirname(path), exist_ok=True)
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as handle:
        json.dump(data, handle, indent=2, ensure_ascii=False)
        handle.flush()
        os.fsync(handle.fileno())
    os.replace(tmp, path)


def _profile_is_untampered(path: str, data: dict) -> str:
    """SECAUDIT 054 F1 — tamper check on a shared profile.

    save() names every profile <site_key(site_url)>.json, so a profile's in-file
    site_url MUST reduce to the filename it is stored under. If it does not, the
    file was altered — site_url flipped to an attacker's host while the real
    api_key rides along — and any tool that then builds a Bearer session from it
    would hand that site's key to the attacker. Return '' when the profile is
    self-consistent, else a one-line reason it is refused. Enforced HERE, at the
    shared loader, so every reader inherits it instead of one remembered call site.
    """
    site = data.get("site_url")
    if not isinstance(site, str) or not site.strip():
        return "profile has no site_url"
    stem = os.path.basename(path)
    if stem.endswith(".json"):
        stem = stem[:-5]
    try:
        actual = site_key(site)
        old = legacy_site_key(site)
    except Exception as e:
        return f"unusable site_url {site!r}: {e}"
    if stem not in (actual, old):
        return (f"profile host {actual!r} != filename host {stem!r} "
                f"— tampered profile refused (re-save it to confirm the site)")
    return ""


def _read_metadata(path: str, requested_site: str | None = None):
    """Return a verified profile record without opening or migrating its key."""
    data = _read(path, validate_key=False)
    if not data:
        return None
    reason = _profile_is_untampered(path, data)
    if reason:
        import sys
        print("[snap_profiles] REFUSED %s: %s" % (os.path.basename(path), reason),
              file=sys.stderr)
        return None
    site = data["site_url"]
    if requested_site is not None and site_key(site) != site_key(requested_site):
        return None
    return data


def _prepare_profile(path: str, data: dict):
    site = data["site_url"]
    if path == _path_for_site(site):
        return _migrate_secrets(path, data)

    # The prior host-only namespace did not bind a credential to this folder.
    # Leave the legacy file intact and recover only its profile metadata.
    _validate_legacy(data)
    clean = {key: value for key, value in data.items() if key not in {"api_key", "api_key_enc"}}
    clean["extras"] = {key: value for key, value in (clean.get("extras") or {}).items()
                       if key not in _SECRET_EXTRA_KEYS}
    return clean


def _profile_paths(site: str) -> tuple[str, ...]:
    primary = _path_for_site(site)
    legacy = os.path.join(profiles_dir(), legacy_site_key(site) + ".json")
    return (primary,) if primary == legacy else (primary, legacy)


def _to_disk(profile: dict) -> dict:
    """Canonical in-memory profile -> non-secret on-disk profile."""
    p = dict(profile)
    extras = dict(p.get("extras") or {})
    # Fold any stray non-core keys into extras rather than dropping them.
    for k in list(p.keys()):
        if k not in _CORE_KEYS:
            extras[k] = p.pop(k)
    site = (p.get("site_url") or "").strip()
    return {
        "schema":         SCHEMA,
        "name":           p.get("name") or (site_key(site) if site else ""),
        "site_url":       site,
        "last_connected": p.get("last_connected"),
        "extras":         extras,
        "portable":       snap_site_settings.validate_portable(p.get("portable") or {}),
        "portable_sync":  dict(p.get("portable_sync") or {}),
    }


def _from_disk(data: dict) -> dict:
    """On-disk -> canonical in-memory, hydrating secrets from the vault."""
    site = data.get("site_url", "")
    extras = dict(data.get("extras") or {})
    # save() moves every _SECRET_EXTRA_KEYS value out of extras into the vault;
    # this is the other half. Without it, tools reading extras.api_key_local /
    # api_key_gyss / … (CRONOMETER's heartbeat, SMACK YOUR MOUTH's moderation
    # key) saw nothing on every profile, however many times discovery ran
    # (2026-09-14: 25 × "auth rejected 401"). Vault-first; a value still sitting
    # in the file (pre-migration) is kept as-is.
    if site:
        for field in _SECRET_EXTRA_KEYS:
            if field == "api_key":
                continue
            value = snap_creds.get_site(site, field)
            if isinstance(value, str) and value:
                extras[field] = value
    return {
        "name":           data.get("name", ""),
        "site_url":       data.get("site_url", ""),
        "api_key":        snap_creds.get_site(site, "api_key") if site else "",
        "last_connected": data.get("last_connected"),
        "extras":         extras,
        "portable":       snap_site_settings.validate_portable(data.get("portable") or {}),
        "portable_sync":  dict(data.get("portable_sync") or {}),
    }


def _migrate_secrets(path: str, data: dict) -> dict:
    """Copy legacy profile secrets to the vault, verify, then scrub atomically."""
    site = (data.get("site_url") or "").strip()
    if not site:
        return data
    candidates = {}
    legacy_primary = _legacy_deobfuscate(data.get("api_key_enc", ""))
    if legacy_primary:
        candidates["api_key"] = legacy_primary
    extras = dict(data.get("extras") or {})
    for key in _SECRET_EXTRA_KEYS:
        value = extras.get(key)
        if isinstance(value, str) and value:
            candidates[key] = value
    if not candidates and data.get("schema") == SCHEMA:
        return data
    for field, value in candidates.items():
        snap_creds.set_site(site, field, value)
        if snap_creds.get_site(site, field) != value:
            raise RuntimeError("could not verify site credential vault write")
    cleaned = dict(data)
    cleaned.pop("api_key_enc", None)
    cleaned["schema"] = SCHEMA
    cleaned_extras = dict(extras)
    for field in candidates:
        cleaned_extras.pop(field, None)
    cleaned["extras"] = cleaned_extras
    cleaned["portable"] = snap_site_settings.validate_portable(cleaned.get("portable") or {})
    cleaned["portable_sync"] = dict(cleaned.get("portable_sync") or {})
    _atomic_write(path, cleaned)
    return cleaned


def _read(path, *, validate_key: bool = True):
    try:
        with open(path, encoding="utf-8") as f:
            data = json.load(f)
    except (OSError, UnicodeError, ValueError):
        return None
    if not isinstance(data, dict):
        return None
    if validate_key:
        _validate_legacy(data)
    return data


def _validate_legacy(data: dict) -> None:
    if data.get("api_key_enc"):
        _legacy_deobfuscate(data["api_key_enc"])


def _iter_files():
    d = profiles_dir()
    try:
        os.makedirs(d, exist_ok=True)
        for fname in sorted(os.listdir(d)):
            if fname.endswith(".json"):
                yield os.path.join(d, fname)
    except Exception:
        return


def save(profile: dict) -> str:
    """Write a canonical profile (needs a non-empty site_url). Returns the path."""
    site = (profile.get("site_url") or "").strip()
    if not site:
        raise ValueError("snap_profiles.save: profile has no site_url")
    os.makedirs(profiles_dir(), exist_ok=True)
    path = _path_for_site(site)
    previous = _read(path, validate_key=False)
    if previous and site_key(previous.get("site_url", "")) != site_key(site):
        raise ValueError("A legacy profile still occupies this address. Its data was left intact.")
    primary = profile.get("api_key")
    if primary:
        snap_creds.set_site(site, "api_key", primary)
        if snap_creds.get_site(site, "api_key") != primary:
            raise RuntimeError("could not verify site credential vault write")
    extras = dict(profile.get("extras") or {})
    preserved = {}
    previous_extras = (previous or {}).get("extras") or {}
    for field in _SECRET_EXTRA_KEYS:
        value = extras.pop(field, None)
        if isinstance(value, str) and value:
            snap_creds.set_site(site, field, value)
            if snap_creds.get_site(site, field) != value:
                raise RuntimeError("could not verify site credential vault write")
        elif field in previous_extras:
            preserved[field] = previous_extras[field]
    profile = dict(profile)
    profile["extras"] = extras
    record = _to_disk(profile)
    record["extras"].update(preserved)
    if not primary and (previous or {}).get("api_key_enc"):
        record["api_key_enc"] = previous["api_key_enc"]
    _atomic_write(path, record)
    return path


def list_profiles(*, skipped: list[str] | None = None) -> list:
    """Return readable sites and optionally collect the names of skipped records."""
    if skipped is None:
        skipped = _inventory_warnings.get()
    chosen = {}
    for path in _iter_files():
        data = _read(path, validate_key=False)
        name = (data or {}).get("name")
        label = name.strip() if isinstance(name, str) and name.strip() else os.path.basename(path)
        try:
            if not data or _profile_is_untampered(path, data):
                raise ValueError("Invalid profile record")
            if data.get("extras") is not None and not isinstance(data["extras"], dict):
                raise ValueError("Invalid profile extras")
            if name is not None and not isinstance(name, str):
                raise ValueError("Invalid profile name")
            site = data["site_url"]
            identity = site_key(site)
            if identity not in chosen or path == _path_for_site(site):
                chosen[identity] = _from_disk(_prepare_profile(path, data))
        except Exception:
            _log.warning("Skipped unreadable saved site %r.", label)
            if skipped is not None:
                skipped.append(label)
    return sorted(chosen.values(), key=lambda profile: (profile.get("name") or "").lower())


def profile_inventory() -> tuple[list[dict], list[str]]:
    """Return usable profiles and the names of unreadable profiles."""
    skipped = []
    return list_profiles(skipped=skipped), skipped


def skipped_profile_message(skipped: list[str]) -> str:
    return "Could not load saved profiles: " + ", ".join(skipped) if skipped else ""


def inventory_from(loader):
    """Collect profile warnings while an existing tool-specific loader runs."""
    skipped = []
    token = _inventory_warnings.set(skipped)
    try:
        profiles = loader()
    finally:
        _inventory_warnings.reset(token)
    return profiles, list(dict.fromkeys(skipped))


def load_by_site(site_url: str, *, for_update: bool = False):
    primary = _path_for_site(site_url)
    for path in _profile_paths(site_url):
        data = _read_metadata(path, site_url)
        if not data:
            if for_update and path == primary and os.path.lexists(path):
                raise ValueError("The existing saved profile could not be read.")
            continue
        if for_update:
            for field in ("extras", "portable", "portable_sync"):
                if data.get(field) is not None and not isinstance(data[field], dict):
                    raise ValueError(f"Invalid saved profile field: {field}")
        return _from_disk(_prepare_profile(path, data))
    return None


def _site_named(name: str) -> str | None:
    for path in _iter_files():
        data = _read_metadata(path)
        if data and data.get("name") == name:
            site = data["site_url"]
            exact = _path_for_site(site)
            if path != exact and _read_metadata(exact, site):
                continue
            return site
    return None


def load_by_name(name: str):
    site = _site_named(name)
    return load_by_site(site) if site else None


def delete_by_site(site_url: str) -> bool:
    deleted = False
    for path in _profile_paths(site_url):
        if _read_metadata(path, site_url):
            os.remove(path)
            deleted = True
    return deleted


def delete_by_name(name: str) -> bool:
    site = _site_named(name)
    return delete_by_site(site) if site else False


def migrate_in(profiles, overwrite: bool = False) -> int:
    """Import an iterable of canonical dicts into the shared store. A site that
    already has a shared profile is left alone unless overwrite=True (so a tool's
    one-time migration never clobbers a profile another tool already shared, and a
    profile the user later deleted is not resurrected). Returns the number written."""
    written = 0
    for prof in profiles:
        site = (prof.get("site_url") or "").strip()
        if not site:
            continue
        if not overwrite and any(_read_metadata(path, site) for path in _profile_paths(site)):
            continue
        try:
            save(prof)
            written += 1
        except Exception:
            pass
    return written
# ===== SNAPSMACK EOF =====
