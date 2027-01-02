"""
Smack Up Your Backup — profile_manager.py
Blog profile CRUD. One JSON file per blog in profiles/.

SECURITY (SECAUDIT 037, Finding A): the `_enc` fields below are base64, which is
OBFUSCATION, NOT ENCRYPTION — it reverses with one function call. The scoped
`api_key` bearer token is stored verbatim. There is no confidentiality boundary
here: the profiles/ folder holds working FTP, admin, and API credentials and MUST
be treated as secret-equivalent to those passwords. On a portable thumb drive,
whoever holds the drive holds the credentials. Real at-rest protection needs a
passphrase-derived key (a separate, owner-approved build); it is deliberately not
faked here with an app-baked key, which would be theatre. save_profile() tightens
the file to owner-only where the OS supports it (no-op on FAT/Windows).
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.




import base64
import json
import os
import sys
from typing import Dict, List, Optional, Tuple

import secret_vault
import config  # resolve_dir/resolve_file → shared C:\snapsmack layout
import config as config_module
import sync_manager


# ── Secret sealing (SECAUDIT 037, Finding A) ───────────────────────────────
# When the vault is enabled and unlocked, secrets are encrypted (enc1: tag).
# Otherwise they fall back to the historical encoding so existing profiles keep
# loading unchanged: passwords stay base64, the api_key stays plaintext. The
# on-disk tag (enc1: vs not) is self-describing, so a store can hold a mix during
# migration and every value still decodes correctly.

class UnreadableCredentialsError(RuntimeError):
    """Raised when saving a profile whose stored sealed credentials could not be decrypted."""


def _seal_pw(plain: str) -> str:
    if secret_vault.is_enabled():
        if not secret_vault.is_unlocked():
            raise RuntimeError("Credential vault is locked; refusing legacy password write.")
        return secret_vault.encrypt(plain or "")
    return _obfuscate(plain or "")

def _open_pw_checked(blob: str) -> Tuple[str, bool]:
    """Return (plaintext, unreadable). Never conflates corrupt/locked with absent."""
    if not blob:
        return "", False
    if secret_vault.is_encrypted(blob):
        if not secret_vault.is_unlocked():
            return "", True
        try:
            return secret_vault.decrypt(blob), False
        except Exception:
            return "", True
    return _deobfuscate(blob), False

def _open_pw(blob: str) -> str:
    return _open_pw_checked(blob)[0]

def _seal_key(plain: str) -> str:
    if secret_vault.is_enabled():
        if not secret_vault.is_unlocked():
            raise RuntimeError("Credential vault is locked; refusing plaintext API-key write.")
        return secret_vault.encrypt(plain or "")
    return plain or ""           # legacy: api_key stored verbatim

def _open_key_checked(blob: str) -> Tuple[str, bool]:
    """Return (plaintext, unreadable). Never conflates corrupt/locked with absent."""
    if not blob:
        return "", False
    if secret_vault.is_encrypted(blob):
        if not secret_vault.is_unlocked():
            return "", True
        try:
            return secret_vault.decrypt(blob), False
        except Exception:
            return "", True
    return blob or "", False

def _open_key(blob: str) -> str:
    return _open_key_checked(blob)[0]


def _app_dir() -> str:
    """Persistent app directory — next to the .exe when frozen, source dir otherwise.
    Portable app: profiles ride next to the executable, never in %APPDATA%."""
    if getattr(sys, 'frozen', False):
        return os.path.dirname(sys.executable)
    return os.path.dirname(os.path.abspath(__file__))


PROFILES_DIR = config.resolve_dir("profiles")


def sync_shared_profiles() -> int:
    """Add sites discovered by The Hub without touching existing backup settings."""
    try:
        shared_dir = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "_shared"))
        if shared_dir not in sys.path:
            sys.path.insert(0, shared_dir)
        import snap_profiles
        shared = snap_profiles.list_profiles()
    except Exception:
        return 0

    # SS-1152 / SS-1948: the same name, address and file rules as hub
    # discovery. A shared name can share a profile FILE with a saved site
    # ("A/B" and "A_B", "Foo" and "foo"), and a shared address can carry a
    # user:password that must never reach a profile name, file or address.
    try:
        import hub_discovery
    except Exception:
        return 0

    def identity(address):
        # Capitals in a folder's name matter: /Alice and /alice are two sites.
        try:
            return hub_discovery._site_identity(address)
        except (ValueError, hub_discovery.DiscoveryError):
            return address.rstrip("/")

    os.makedirs(PROFILES_DIR, exist_ok=True)
    existing_sites, taken = set(), set()
    for fname in os.listdir(PROFILES_DIR):
        if not fname.lower().endswith(".json"):
            continue
        taken.add(fname[:-5].casefold())
        try:
            with open(os.path.join(PROFILES_DIR, fname), encoding="utf-8") as handle:
                row = json.load(handle)
        except Exception:
            continue
        if isinstance(row, dict):
            taken.add(hub_discovery._profile_file_key(str(row.get("name", "")).strip()))
            existing_sites.add(identity(str(row.get("site_url", "")).strip()))

    added = 0
    for shared_profile in shared:
        try:
            site = hub_discovery._without_url_credentials(shared_profile.get("site_url", ""))
        except hub_discovery.DiscoveryError:
            continue
        if not site or identity(site) in existing_sites:
            continue
        profile = new_profile_template()
        from urllib.parse import urlsplit
        try:
            hostname = urlsplit(site).hostname or site
        except ValueError:
            hostname = site
        hostname = hub_discovery._storable_name(hostname)
        name = hub_discovery._storable_name(str(shared_profile.get("name", "")).strip()) or hostname
        if hub_discovery._profile_file_key(name) in taken:
            name = hostname
        name = hub_discovery._unused_profile_name(name, site, taken)
        profile.update({"name": name, "site_url": site})
        try:
            save_profile(profile)
        except Exception:
            continue
        taken.add(hub_discovery._profile_file_key(name))
        existing_sites.add(identity(site))
        added += 1
    return added


def _obfuscate(plain: str) -> str:
    return base64.b64encode(plain.encode()).decode()


def _deobfuscate(blob: str) -> str:
    try:
        return base64.b64decode(blob.encode()).decode()
    except Exception:
        return ""


def _profile_path(name: str) -> str:
    safe = name.replace("/", "_").replace("\\", "_")
    return os.path.join(PROFILES_DIR, f"{safe}.json")


def list_profiles() -> List[str]:
    """Return sorted list of profile display names.

    Only JSONs that are actually profiles (a dict with a non-empty 'name') count.
    Stray JSONs that happen to live in this folder — e.g. a saved
    google-drive-auth.json — are skipped so they can't poison the profile list or
    crash the loader downstream.
    """
    os.makedirs(PROFILES_DIR, exist_ok=True)
    sync_shared_profiles()
    names = []
    for fname in os.listdir(PROFILES_DIR):
        if not fname.endswith(".json"):
            continue
        try:
            with open(os.path.join(PROFILES_DIR, fname)) as f:
                data = json.load(f)
        except Exception:
            continue
        if isinstance(data, dict) and str(data.get("name", "")).strip():
            names.append(data["name"])
    return sorted(names, key=lambda n: (n.casefold(), n))


def which_site(profile) -> tuple:
    """Tells one site from another: the saved name and the address together.

    The address can be edited under the same name, and that is another site.
    """
    import snap_home
    profile = profile or {}
    address = str(profile.get("site_url", "") or "").strip()
    try:
        address = snap_home.site_address(address)
    except ValueError:
        pass                    # no site yet, or a half-typed address
    return str(profile.get("name", "") or ""), address


def load_profile(name: str) -> Optional[Dict]:
    """Load a profile by display name. Returns dict with plain-text passwords."""
    path = _profile_path(name)
    if not os.path.exists(path):
        # Try scanning all profiles for matching name
        for fname in os.listdir(PROFILES_DIR):
            if fname.endswith(".json"):
                candidate = os.path.join(PROFILES_DIR, fname)
                try:
                    with open(candidate) as f:
                        data = json.load(f)
                    if data.get("name") == name:
                        path = candidate
                        break
                except Exception:
                    pass
        else:
            return None

    with open(path) as f:
        data = json.load(f)

    # A JSON without a 'name' isn't a profile (e.g. a stray creds file dropped in
    # the profiles folder). Return None rather than a half-built dict the UI would
    # choke on (KeyError: 'name' on startup).
    if not (isinstance(data, dict) and str(data.get("name", "")).strip()):
        return None

    # Unseal secrets (vault-aware; falls back to legacy encoding — see _open_*).
    unreadable: List[str] = []
    ftp_pass, ftp_bad = _open_pw_checked(data.get("ftp_pass_enc", ""))
    if ftp_bad:
        unreadable.append("ftp_pass")
    snap_pass, snap_bad = _open_pw_checked(data.get("snap_admin_pass_enc", ""))
    if snap_bad:
        unreadable.append("snap_admin_pass")
    api_key, key_bad = _open_key_checked(data.get("api_key", ""))
    if key_bad:
        unreadable.append("api_key")
    data["ftp_pass"]        = ftp_pass
    data["snap_admin_pass"] = snap_pass
    data["api_key"]         = api_key
    if unreadable:
        data["_unreadable_credentials"] = unreadable
    return data


def _disk_unreadable_fields(path: str, incoming: Dict) -> List[str]:
    """Return stored credential field names that are unreadable on disk and empty in incoming."""
    if not os.path.isfile(path):
        return []
    try:
        with open(path, "r", encoding="utf-8") as f:
            disk = json.load(f)
    except Exception:
        return []
    if not isinstance(disk, dict):
        return []
    bad: List[str] = []
    for plain_key, disk_key, checker in (
        ("ftp_pass", "ftp_pass_enc", _open_pw_checked),
        ("snap_admin_pass", "snap_admin_pass_enc", _open_pw_checked),
        ("api_key", "api_key", _open_key_checked),
    ):
        if not str(incoming.get(plain_key, "") or ""):
            if checker(disk.get(disk_key, ""))[1]:
                bad.append(plain_key)
    return bad


def save_profile(profile: Dict) -> None:
    """Save a profile. Obfuscates passwords before writing."""
    os.makedirs(PROFILES_DIR, exist_ok=True)
    data = dict(profile)
    marked_unreadable = [
        k for k in (data.pop("_unreadable_credentials", None) or [])
        if not str(data.get(k, "") or "")
    ]
    path = _profile_path(data["name"])
    disk_unreadable = _disk_unreadable_fields(path, data)
    blocked = sorted(set(marked_unreadable) | set(disk_unreadable))
    if blocked:
        raise UnreadableCredentialsError(
            f"Refusing to save profile '{data.get('name', '')}': stored credential(s) "
            f"({', '.join(blocked)}) could not be decrypted. Unlock or repair the "
            "credential vault before saving so existing secrets are not overwritten."
        )

    # Seal and remove plain-text secrets (vault-aware — see _seal_*).
    data["ftp_pass_enc"]        = _seal_pw(data.pop("ftp_pass", ""))
    data["snap_admin_pass_enc"] = _seal_pw(data.pop("snap_admin_pass", ""))
    if "api_key" in data:
        data["api_key"] = _seal_key(data.get("api_key", ""))

    _atomic_write_bytes(path, json.dumps(data, indent=2).encode("utf-8"))
    # Owner-only where supported (SECAUDIT 037). No-op on FAT/Windows; the folder
    # itself remains secret-equivalent — see the module SECURITY note.
    try:
        os.chmod(path, 0o600)
    except Exception:
        pass


def delete_profile(name: str) -> None:
    path = _profile_path(name)
    if os.path.exists(path):
        os.remove(path)


def new_profile_template() -> Dict:
    """Return a blank profile with all required keys."""
    return {
        "name":                  "",
        "site_url":              "",
        "transport":             "http",           # "http" (primary — pulls media via suyb-export.php?type=file, NO FTP creds) | "ftp" | "sftp"
        "ftp_host":              "",
        "ftp_port":              21,
        "ftp_user":              "",
        "ftp_pass":              "",
        "ftp_remote_dir":        "/",
        "ftp_ssl":               True,
        "ftp_verify_cert":       False,
        "snap_admin_user":       "",
        "snap_admin_pass":       "",
        "api_key":               "",             # scoped 'suyb' key (Bearer); preferred over admin login
        "login_slug":            "snap-in",       # admin-login path (CMS login slug); /login.php 403s on slug-login installs
        "backup_method":         "cloud",         # "ftp" | "cloud" | "local"
        "exit_package":          False,           # also write TYSWY archive + WordPress + Ghost into exit/ (doubles size; OFF by default)
        "schedule_enabled":      False,
        "schedule_type":         "daily",        # "daily" | "weekly"
        "schedule_day":          "monday",       # weekday for weekly schedule
        "schedule_time":         "02:00",        # HH:MM 24-hour local time
        "last_scheduled_run":    "",
        "cloud_provider":        "google_drive", # "google_drive" | "none" — GDrive is the default cloud target
        "cloud_credentials_file":"",
        "cloud_folder_id":       "",
        "secondary_cloud_provider": "none",
        "secondary_cloud_credentials_file": "",
        "secondary_cloud_folder_id": "",
        "backup_dir":            os.path.join((os.environ.get("SNAPSMACK_HOME") or "").strip() or r"C:\snapsmack", "staging"),
        "last_backup_date":      "",
        "pacing_delay":          0,              # Full Send — FTP download doesn't strain a server; throttle per-profile only for fragile shared hosts
        "batch_size":            0,
    }


def duplicate_profile(name: str, new_name: str) -> Optional[Dict]:
    """Duplicate an existing profile under a new name."""
    profile = load_profile(name)
    if profile is None:
        return None
    profile["name"] = new_name
    profile["last_backup_date"] = ""
    save_profile(profile)
    return profile


# ── Encryption lifecycle (SECAUDIT 037, Finding A) ─────────────────────────
# These re-seal EVERY profile so the whole store converges on the current vault
# state. Each loads all secrets into memory first, then flips the vault, then
# rewrites — so no profile is left sealed under a key that no longer exists.

_MIGRATION_JOURNAL = config.resolve_file("vault-migration.json")


def _atomic_write_bytes(path: str, content: bytes) -> None:
    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    tmp = path + ".tmp"
    with open(tmp, "wb") as f:
        f.write(content)
        f.flush()
        os.fsync(f.fileno())
    os.replace(tmp, path)
    try:
        os.chmod(path, 0o600)
    except Exception:
        pass


def _sync_jobs() -> List[Dict]:
    return [job for job in (sync_manager.load_job(n) for n in sync_manager.list_jobs()) if job]


def _credential_refs(profiles: List[Dict], jobs: List[Dict]) -> List[str]:
    refs = {str(p.get(key, "") or "") for p in profiles
            for key in ("cloud_credentials_file", "secondary_cloud_credentials_file")}
    for job in jobs:
        refs.add(str(job.get("source_credentials_file", "") or ""))
        refs.add(str(job.get("dest_credentials_file", "") or ""))
    try:
        cfg = config_module.load()
        refs.add(cfg.get("cloud", "credentials_file", fallback=""))
    except Exception:
        pass
    return sorted(ref for ref in refs if ref)


def _token_paths(profiles: List[Dict], jobs: Optional[List[Dict]] = None) -> List[str]:
    found = set()
    for creds in _credential_refs(profiles, jobs or []):
        stem = creds[:-5] if creds.lower().endswith(".json") else creds
        found.update((stem + "_token.json", stem + "_readonly_token.json",
                      stem + "_box_token.json"))
    return sorted(path for path in found if os.path.isfile(path))


def _snapshot(paths: List[str]) -> dict:
    result = {}
    for path in paths:
        if path and os.path.exists(path):
            with open(path, "rb") as f:
                result[os.path.abspath(path)] = base64.b64encode(f.read()).decode("ascii")
    return result


def _write_journal(snapshot: dict, expected_paths: Optional[List[str]] = None) -> None:
    existing = set(snapshot)
    absent = [os.path.abspath(p) for p in (expected_paths or [])
              if p and os.path.abspath(p) not in existing]
    payload = {"version": 1, "state": "rollback-required", "files": snapshot,
               "absent": absent}
    _atomic_write_bytes(_MIGRATION_JOURNAL,
                        json.dumps(payload, indent=2).encode("utf-8"))


def recover_pending_migration() -> bool:
    """Restore pre-migration files before any profiles or tokens are loaded."""
    if not os.path.exists(_MIGRATION_JOURNAL):
        return False
    with open(_MIGRATION_JOURNAL, encoding="utf-8") as f:
        journal = json.load(f)
    if journal.get("state") != "rollback-required":
        raise RuntimeError("Unknown vault migration state; refusing startup.")
    for path, encoded in journal.get("files", {}).items():
        _atomic_write_bytes(path, base64.b64decode(encoded))
    for path in journal.get("absent", []):
        try:
            os.remove(path)
        except FileNotFoundError:
            pass
    os.remove(_MIGRATION_JOURNAL)
    secret_vault.lock()
    return True


def migration_pending() -> bool:
    return os.path.exists(_MIGRATION_JOURNAL)


def _plain_token(path: str) -> str:
    with open(path, encoding="utf-8") as f:
        raw = f.read()
    data = json.loads(raw)
    if isinstance(data, dict) and "suyb_sealed" in data:
        if not secret_vault.is_unlocked():
            raise RuntimeError("Vault is locked; cannot migrate cloud token cache.")
        return secret_vault.decrypt(data["suyb_sealed"])
    return raw


def _sealed_token(plain: str) -> bytes:
    if secret_vault.is_enabled():
        if not secret_vault.is_unlocked():
            raise RuntimeError("Vault is locked; refusing plaintext token migration.")
        return json.dumps({"suyb_sealed": secret_vault.encrypt(plain)}).encode("utf-8")
    return plain.encode("utf-8")


def _serialize_profile(profile: Dict) -> bytes:
    data = dict(profile)
    data["ftp_pass_enc"] = _seal_pw(data.pop("ftp_pass", ""))
    data["snap_admin_pass_enc"] = _seal_pw(data.pop("snap_admin_pass", ""))
    if "api_key" in data:
        data["api_key"] = _seal_key(data.get("api_key", ""))
    return json.dumps(data, indent=2).encode("utf-8")


def _serialize_legacy_job(job: Dict) -> bytes:
    return json.dumps(dict(job), indent=2).encode("utf-8")


def _commit_migration(outputs: dict, snapshot: dict) -> None:
    if not os.path.exists(_MIGRATION_JOURNAL):
        _write_journal(snapshot, list(outputs))
    try:
        for path, content in outputs.items():
            _atomic_write_bytes(path, content)
        os.remove(_MIGRATION_JOURNAL)
    except Exception:
        for path, encoded in snapshot.items():
            _atomic_write_bytes(path, base64.b64decode(encoded))
        try:
            os.remove(_MIGRATION_JOURNAL)
        except FileNotFoundError:
            pass
        raise


def _vault_state():
    return (getattr(secret_vault, "enabled", None),
            getattr(secret_vault, "unlocked", None),
            getattr(secret_vault, "key", None))


def _restore_in_memory_vault(state) -> None:
    # Test doubles expose their state; the production vault is restored from meta.
    if state[0] is not None:
        secret_vault.enabled, secret_vault.unlocked, secret_vault.key = state
    else:
        secret_vault.lock()


def enable_encryption(passphrase: str, store_machine_key: bool = False) -> None:
    """Turn on credential encryption and re-save every profile sealed.
    Raises on empty passphrase, missing crypto backend, or existing vault."""
    loaded = [p for p in (load_profile(n) for n in list_profiles()) if p]
    jobs = _sync_jobs()
    tokens = _token_paths(loaded, jobs)
    token_plain = {p: _plain_token(p) for p in tokens}
    job_paths = [sync_manager._job_path(j["name"]) for j in jobs]
    paths = [_profile_path(p["name"]) for p in loaded] + job_paths + tokens
    meta = getattr(secret_vault, "_meta_path", lambda: "")()
    snapshot = _snapshot(paths + ([meta] if meta else []))
    prior = _vault_state()
    _write_journal(snapshot, paths + ([meta] if meta else []))
    try:
        secret_vault.enable(passphrase, store_machine_key=False)
        outputs = {_profile_path(p["name"]): _serialize_profile(p) for p in loaded}
        outputs.update({sync_manager._job_path(j["name"]): sync_manager._serialize_job(j)
                        for j in jobs})
        outputs.update({p: _sealed_token(text) for p, text in token_plain.items()})
        _commit_migration(outputs, snapshot)
        if store_machine_key:
            secret_vault.store_machine_key_now()
    except Exception:
        if meta and meta not in snapshot and os.path.exists(meta):
            os.remove(meta)
        try:
            os.remove(_MIGRATION_JOURNAL)
        except FileNotFoundError:
            pass
        _restore_in_memory_vault(prior)
        raise

def change_encryption_passphrase(old_passphrase: str, new_passphrase: str) -> bool:
    """Re-key the vault and re-seal every profile under the new passphrase.
    Returns False if the old passphrase is wrong; raises on empty new passphrase."""
    if not new_passphrase:
        raise ValueError("New passphrase must not be empty.")
    if not secret_vault.unlock(old_passphrase):
        return False
    loaded = [p for p in (load_profile(n) for n in list_profiles()) if p]
    jobs = _sync_jobs()
    tokens = _token_paths(loaded, jobs)
    token_plain = {p: _plain_token(p) for p in tokens}
    job_paths = [sync_manager._job_path(j["name"]) for j in jobs]
    paths = [_profile_path(p["name"]) for p in loaded] + job_paths + tokens
    meta = getattr(secret_vault, "_meta_path", lambda: "")()
    snapshot = _snapshot(paths + ([meta] if meta else []))
    prior = _vault_state()
    had_machine_key = secret_vault.has_machine_key()
    _write_journal(snapshot, paths + ([meta] if meta else []))
    try:
        if not secret_vault.change_passphrase(old_passphrase, new_passphrase):
            raise RuntimeError("Vault changed state while preparing re-key.")
        outputs = {_profile_path(p["name"]): _serialize_profile(p) for p in loaded}
        outputs.update({sync_manager._job_path(j["name"]): sync_manager._serialize_job(j)
                        for j in jobs})
        outputs.update({p: _sealed_token(text) for p, text in token_plain.items()})
        _commit_migration(outputs, snapshot)
        if had_machine_key:
            secret_vault.store_machine_key_now()
    except Exception:
        if meta and os.path.abspath(meta) in snapshot:
            _atomic_write_bytes(meta, base64.b64decode(snapshot[os.path.abspath(meta)]))
        _restore_in_memory_vault(prior)
        if prior[0] is None:
            secret_vault.unlock(old_passphrase)
        raise
    return True

def disable_encryption() -> None:
    """Turn off encryption and rewrite every profile in the legacy encoding.
    Requires the vault unlocked (so secrets can be read before the key is dropped)."""
    loaded = [p for p in (load_profile(n) for n in list_profiles()) if p]
    jobs = _sync_jobs()
    tokens = _token_paths(loaded, jobs)
    token_plain = {p: _plain_token(p) for p in tokens}
    job_paths = [sync_manager._job_path(j["name"]) for j in jobs]
    paths = [_profile_path(p["name"]) for p in loaded] + job_paths + tokens
    meta = getattr(secret_vault, "_meta_path", lambda: "")()
    snapshot = _snapshot(paths + ([meta] if meta else []))
    prior = _vault_state()
    _write_journal(snapshot, paths + ([meta] if meta else []))
    outputs = {}
    for p in loaded:
        data = dict(p)
        data["ftp_pass_enc"] = _obfuscate(data.pop("ftp_pass", "") or "")
        data["snap_admin_pass_enc"] = _obfuscate(data.pop("snap_admin_pass", "") or "")
        data["api_key"] = data.get("api_key", "") or ""
        outputs[_profile_path(data["name"])] = json.dumps(data, indent=2).encode("utf-8")
    outputs.update({p: text.encode("utf-8") for p, text in token_plain.items()})
    outputs.update({sync_manager._job_path(j["name"]): _serialize_legacy_job(j)
                    for j in jobs})
    secret_vault.disable()
    try:
        _commit_migration(outputs, snapshot)
        secret_vault.clear_machine_key()
    except Exception:
        if meta and os.path.abspath(meta) in snapshot:
            _atomic_write_bytes(meta, base64.b64decode(snapshot[os.path.abspath(meta)]))
        _restore_in_memory_vault(prior)
        raise
# ===== SNAPSMACK EOF =====
