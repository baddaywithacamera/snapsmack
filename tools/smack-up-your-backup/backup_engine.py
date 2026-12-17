"""
Smack Up Your Backup — backup_engine.py
Six-stage backup pipeline.

Stage 1 — Pull recovery kit (HTTP, authenticated)
Stage 2 — Parse manifest
Stage 3 — Differential download via FTP
Stage 4 — Package into dated ZIP
Stage 5 — Cloud push (ZIP + cloud state JSON)
Stage 6 — Verify (local checksums + cloud size + server state upload)
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.




import hashlib
import io
import json
import os
import re
import shutil
import stat
import tarfile
import threading
import time
import zipfile
from datetime import datetime, timezone
from typing import Callable, Dict, List, Optional, Tuple

# Pause and ask the user after this many download failures (already retried once each).
# 1 = stop on the very first unrecoverable failure.  0 = disable the prompt entirely.
FAILURE_PROMPT_THRESHOLD = 1

import requests

import cloud_client as cloud_module
import cloud_manifest
import checkpoint as checkpoint_module
import ftp_client as ftp_module
import transport
import manifest_reader
import config as config_module
try:
    from _version import BUILD_VERSION as _SUYB_VERSION
except Exception:                                                  # noqa: BLE001
    _SUYB_VERSION = "dev"
from path_safety import contained_local_path

# Shared transport guard (tools/_shared/snap_stepup.py). SECAUDIT 037 deferred
# "refusing plaintext-http admin login"; SECAUDIT 040 recorded it as resolved by
# the shared helper; SECAUDIT 042 found neither this file nor hub_discovery.py
# ever imported it, so it never was. This path carries the ACCOUNT PASSWORD, so
# it refuses rather than warns — the line 039/040 drew.
import os as _os
import sys as _sys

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

_SHARED_DIR = _os.path.join(_os.path.dirname(_os.path.abspath(__file__)), '..', '_shared')
if _os.path.isdir(_SHARED_DIR) and _SHARED_DIR not in _sys.path:
    _sys.path.insert(0, _SHARED_DIR)
try:
    from snap_stepup import insecure_transport_reason as _insecure_transport_reason
except Exception:                      # helper absent from an old build
    def _insecure_transport_reason(base_url: str) -> str:
        """Fail CLOSED: if we cannot verify the URL, only https:// is accepted."""
        u = str(base_url).strip().lower()
        if u.startswith('https://'):
            return ''
        for host in ('http://localhost', 'http://127.', 'http://[::1]'):
            if u.startswith(host):
                return ''
        return ('This site URL is not https://, so your admin password would be '
                'sent across the network in the clear.')


def _safe_local_download_path(root: str, relative: str) -> str:
    """Resolve a server-supplied manifest path strictly below the staging root."""
    return contained_local_path(root, relative)


def _media_stage_identity(path: str) -> Tuple[int, int]:
    entry = os.lstat(path)
    if not stat.S_ISDIR(entry.st_mode) or getattr(entry, "st_file_attributes", 0) & stat.FILE_ATTRIBUTE_REPARSE_POINT:
        raise ValueError("Media staging path is not an ordinary directory.")
    return entry.st_dev, entry.st_ino


def _remove_verified_media_stage(path: str, expected: str, identity: Tuple[int, int]) -> None:
    canonical = os.path.normcase(os.path.abspath(expected))
    if (os.path.normcase(os.path.abspath(path)) != canonical
            or os.path.normcase(os.path.realpath(path)) != canonical
            or _media_stage_identity(path) != identity):
        raise ValueError("Media staging directory no longer matches this run.")

    def raise_walk_error(error: OSError) -> None:
        raise error

    for directory, directories, files in os.walk(path, onerror=raise_walk_error, followlinks=False):
        for name in directories + files:
            entry = os.lstat(os.path.join(directory, name))
            if (stat.S_ISLNK(entry.st_mode)
                    or getattr(entry, "st_file_attributes", 0) & stat.FILE_ATTRIBUTE_REPARSE_POINT):
                raise ValueError("Media staging contains a link or reparse point.")
    if _media_stage_identity(path) != identity:
        raise ValueError("Media staging directory changed during cleanup check.")
    shutil.rmtree(path)

# Progress callback: (stage, message, pct_overall)
ProgressCallback = Callable[[str, str, float], None]


def filename_token(site_url: str, fallback: str = "blog") -> str:
    """Slugify a site URL into a filesystem-safe token used in backup filenames,
    so archives from different sites are unambiguous in one shared directory.
    e.g. 'https://photowalk.ing/' -> 'photowalk-ing'. Falls back to `fallback`
    (the profile name) if no usable URL is given."""
    s = (site_url or "").strip().lower()
    for pre in ("https://", "http://"):
        if s.startswith(pre):
            s = s[len(pre):]
            break
    s = s.strip("/")
    token = "".join(ch if ch.isalnum() else "-" for ch in s)
    while "--" in token:
        token = token.replace("--", "-")
    token = token.strip("-")
    if token:
        return token
    fb = "".join(ch if ch.isalnum() else "-" for ch in (fallback or "").strip().lower())
    return fb.strip("-") or "blog"


# ---------------------------------------------------------------------------
# HTTP session (shared with SYBU auth pattern)
# ---------------------------------------------------------------------------

class SnapSmackSession:
    """Cookie-based HTTP session to the SnapSmack admin panel."""

    def __init__(self, site_url: str, api_key: str = "", login_slug: str = "snap-in"):
        self.site_url = site_url.rstrip("/")
        self.login_slug = (login_slug or "snap-in").strip().strip("/") or "snap-in"
        self.session  = requests.Session()
        self.session.headers.update({"User-Agent": "smack-up-your-backup/1.0"})
        self._username = ""
        self._password = ""
        self._api_key  = (api_key or "").strip()
        self._logged_in = False
        if self._api_key:
            # Scoped key auth: every request carries the 'suyb' typed key as a
            # Bearer token — no login, no session to time out on long jobs.
            # Validated by core/api-auth.php against snap_ohsnap_keys (key_type).
            self.session.headers["Authorization"] = f"Bearer {self._api_key}"
            self.session.headers.update(_site_scope(self.site_url))
            self._logged_in = True

    def refresh_login_slug(self, timeout: int = 10) -> str:
        """Fetch current login_slug via GET multisite/login-address when an API key is set (SS-1875)."""
        if not self._api_key:
            return self.login_slug
        try:
            resp = self.session.get(
                f"{self.site_url}/api.php?route=multisite/login-address",
                timeout=timeout,
            )
            if resp.status_code == 200:
                data = resp.json()
                slug = str(data.get("login_slug") or "").strip().strip("/")
                if slug:
                    self.login_slug = slug
        except Exception:
            pass
        return self.login_slug

    def login(self, username: str = "", password: str = "") -> None:
        # API-key profiles never log in — the key header is already set.
        if self._api_key:
            self._logged_in = True
            return
        # Checked BEFORE the password is assigned or sent. A hard refusal, not a
        # warning: this carries the operator's account password, and unlike a
        # scoped key a password cannot be revoked without locking them out of
        # their own site. Loopback is exempt (SECAUDIT 042 finding D).
        _reason = _insecure_transport_reason(self.site_url)
        if _reason:
            raise RuntimeError(_reason)

        self._username = username
        self._password = password
        url  = f"{self.site_url}/{self.login_slug}"
        resp = self.session.post(
            url,
            data={"username": username, "password": password},
            timeout=15,
            allow_redirects=True,
        )
        resp.raise_for_status()
        # Success redirects away from the login slug (to smack-admin.php); still
        # sitting on the slug means the credentials were rejected.
        if self.login_slug in resp.url:
            raise RuntimeError("SnapSmack login failed — check admin credentials.")
        self._logged_in = True

    def is_alive(self) -> bool:
        if self._api_key:
            return True   # key auth doesn't expire
        if not self._logged_in:
            return False
        try:
            resp = self.session.get(
                f"{self.site_url}/smack-admin.php", timeout=10, allow_redirects=True
            )
            return self.login_slug not in resp.url
        except Exception:
            return False

    def keepalive(self) -> bool:
        if self.is_alive():
            return True
        return self.relogin()

    def relogin(self) -> bool:
        if self._api_key:
            return True   # nothing to refresh — the key is stateless
        if not self._username:
            return False
        try:
            self.login(self._username, self._password)
            return True
        except Exception:
            return False

    def _raise_friendly(self, resp) -> None:
        """Like resp.raise_for_status(), but surface the server's JSON error —
        and the key_expired code specifically — instead of a bare HTTP status,
        so the user is told exactly what to do. Use only on the suyb-export.php
        calls that authenticate with the SUYB key (not the admin login, where a
        401 means a wrong password)."""
        if resp.ok:
            return
        detail = ""
        code = ""
        try:
            body = resp.json()
            detail = str(body.get("error", "")).strip()
            code = str(body.get("code", "")).strip()
        except (ValueError, TypeError):
            pass
        if code == "key_expired" or (resp.status_code in (401, 403) and "expired" in detail.lower()):
            raise RuntimeError(
                "API KEY EXPIRED — this site's backup key has expired. Generate a "
                "new SUYB key in the site's Admin → API Keys, update this "
                "profile's key (Edit), then run the backup again."
            )
        if resp.status_code in (401, 403):
            raise RuntimeError(
                "NOT AUTHORIZED (HTTP %d) — the backup key was rejected%s. Check the "
                "key in this profile (Edit) or generate a fresh one in Admin "
                "→ API Keys." % (resp.status_code, (": " + detail) if detail else "")
            )
        resp.raise_for_status()

    def download_sql_dump(self, local_path: str, dump_type: str = "full",
                         on_progress: Optional[Callable] = None) -> None:
        """Download a SQL dump via the suyb-export.php endpoint.

        dump_type: 'schema', 'full', 'keys'
        """
        url = f"{self.site_url}/suyb-export.php?type={dump_type}"
        resp = self.session.get(url, stream=True, timeout=120)
        self._raise_friendly(resp)

        content_type = resp.headers.get("Content-Type", "")
        if "application/sql" not in content_type and "text/" not in content_type:
            # Might be a JSON error response
            try:
                data = resp.json()
                raise RuntimeError(data.get("error", "Unknown export error"))
            except (ValueError, KeyError):
                raise RuntimeError(
                    f"Unexpected response from suyb-export.php "
                    f"(Content-Type: {content_type})"
                )

        self._stream_to_file(resp, local_path, on_progress)

    def fetch_inventory(self) -> dict:
        """Fetch the lightweight file inventory (client-side manifest gen).

        Returns the manifest dict (paths + sizes, checksums null) from
        suyb-export.php?type=inventory. The client fills in the checksums as it
        downloads each file, then builds the recovery kit itself — so the server
        never hashes anything. Fast JSON call, no multi-minute build."""
        url = f"{self.site_url}/suyb-export.php?type=inventory"
        resp = self.session.get(url, timeout=(30, 120))
        self._raise_friendly(resp)
        ctype = resp.headers.get("Content-Type", "")
        if "application/json" not in ctype:
            raise RuntimeError(
                f"Unexpected response from suyb-export.php?type=inventory "
                f"(Content-Type: {ctype or 'none'}) — likely not authenticated "
                "or an older SnapSmack without the inventory endpoint."
            )
        data = resp.json()
        if not data.get("ok") or "manifest" not in data:
            raise RuntimeError(data.get("error", "inventory: unexpected response"))
        return data["manifest"]

    def report_backup_complete(self, status: str = "clean",
                               size_bytes: int = 0,
                               destination: str = "") -> None:
        """Tell the site a backup just completed, so the Multisite dashboard can
        show backup freshness. POSTs to suyb-complete.php using the logged-in
        admin session (same auth as the rest of SUYB). Best-effort — the caller
        treats any failure here as non-fatal."""
        url  = f"{self.site_url}/suyb-complete.php"
        data = {"status": status}
        if size_bytes:
            data["size_bytes"] = str(int(size_bytes))
        if destination:
            data["destination"] = destination
        resp = self.session.post(url, data=data, timeout=30)
        resp.raise_for_status()
        # A 2xx with a non-JSON body almost always means we were bounced to the
        # HTML login page (session not authenticated). Surface that plainly
        # rather than letting json() raise "Expecting value: line 1 column 1".
        ctype = resp.headers.get("Content-Type", "")
        if "application/json" not in ctype:
            raise RuntimeError(
                "backup-complete endpoint returned a non-JSON response "
                f"(Content-Type: {ctype or 'none'}) — likely not authenticated "
                "or suyb-complete.php is not deployed on this site."
            )
        body = resp.json()
        if not body.get("ok"):
            raise RuntimeError(body.get("error", "backup-complete rejected"))

    def download_spoke_sql_dump(self, spoke_url: str, api_key: str,
                                local_path: str, dump_type: str = "full",
                                on_progress: Optional[Callable] = None) -> None:
        """Download a SQL dump from a spoke via the multisite/backup/export
        API endpoint using Bearer token authentication."""
        url = f"{spoke_url.rstrip('/')}/multisite-api.php?resource=backup&sub_action=export&dump={dump_type}"
        resp = requests.get(
            url,
            headers={
                "Authorization": f"Bearer {api_key}",
                "User-Agent": "smack-up-your-backup/1.0",
                **_site_scope(spoke_url),
            },
            stream=True,
            timeout=120,
        )
        resp.raise_for_status()

        content_type = resp.headers.get("Content-Type", "")
        if "application/sql" not in content_type and "text/" not in content_type:
            try:
                data = resp.json()
                raise RuntimeError(data.get("error", "Unknown export error"))
            except (ValueError, KeyError):
                raise RuntimeError(
                    f"Unexpected response from spoke export endpoint "
                    f"(Content-Type: {content_type})"
                )

        self._stream_to_file(resp, local_path, on_progress)

    def download_recovery_kit(self, local_path: str, on_progress: Optional[Callable] = None,
                              on_status: Optional[Callable] = None) -> None:
        """Trigger recovery kit export and download the .tar.gz.

        on_status(elapsed_seconds) is ticked once a second WHILE the server builds
        the kit — the POST returns nothing until the whole tar is ready, which on a
        big archive is minutes — so the UI shows a live "still building" counter
        instead of looking hung. on_progress(received, total) takes over the moment
        bytes actually start streaming."""
        import threading, time
        trigger_url = f"{self.site_url}/smack-disaster.php"

        # Heartbeat thread: keep the UI alive during the (possibly multi-minute)
        # server-side build. Stops the instant the POST returns and streaming begins.
        _build_done = threading.Event()
        def _heartbeat():
            t0 = time.time()
            while not _build_done.wait(1.0):
                if on_status:
                    try:
                        on_status(int(time.time() - t0))
                    except Exception:
                        pass
        _hb = threading.Thread(target=_heartbeat, daemon=True)
        _hb.start()
        try:
            # (connect, read). The recovery kit is built server-side BEFORE the
            # first byte comes back, so on a big archive (10k+ images) that build
            # can take minutes (a flat 60s read timeout used to kill it mid-build,
            # while the site was never down). Generous read window; the heartbeat
            # above keeps the UI moving meanwhile.
            resp = self.session.post(
                trigger_url,
                data={"action": "export", "type": "recovery_kit"},
                timeout=(30, 600),
                allow_redirects=True,
            )
            resp.raise_for_status()
        finally:
            _build_done.set()

        # The export returns a download URL or streams directly
        # Try streaming the response as the kit file
        if "application/x-gzip" in resp.headers.get("Content-Type", "") or \
           "application/octet-stream" in resp.headers.get("Content-Type", ""):
            self._stream_to_file(resp, local_path, on_progress)
            return

        # Fallback: parse a JSON response with a download URL
        try:
            data = resp.json()
            kit_url = data.get("download_url") or data.get("url", "")
            if kit_url:
                if not kit_url.startswith("http"):
                    kit_url = f"{self.site_url}/{kit_url.lstrip('/')}"
                dl_resp = self.session.get(kit_url, stream=True, timeout=(30, 600))
                dl_resp.raise_for_status()
                self._stream_to_file(dl_resp, local_path, on_progress)
                return
        except Exception:
            pass

        raise RuntimeError(
            "Could not download recovery kit — check that smack-disaster.php "
            "is accessible and the export completed."
        )

    def _stream_to_file(self, resp, local_path: str, on_progress: Optional[Callable]) -> None:
        total    = int(resp.headers.get("Content-Length", 0))
        received = 0
        os.makedirs(os.path.dirname(local_path) or ".", exist_ok=True)
        with open(local_path, "wb") as f:
            for chunk in resp.iter_content(65536):
                f.write(chunk)
                received += len(chunk)
                if on_progress:
                    on_progress(received, total)


# ---------------------------------------------------------------------------
# Backup state (differential engine)
# ---------------------------------------------------------------------------

def load_backup_state(ftp: ftp_module.FTPClient, backup_state_rel: str = "backups/backup-state.json") -> dict:
    """Download backup-state.json from the server. Returns {} if not found."""
    import tempfile
    try:
        with tempfile.NamedTemporaryFile(suffix=".json", delete=False) as tmp:
            tmp_path = tmp.name
        ok, _ = ftp.download_file(backup_state_rel, tmp_path)
        if ok and os.path.exists(tmp_path):
            with open(tmp_path) as f:
                return json.load(f)
    except Exception:
        pass
    finally:
        try:
            os.unlink(tmp_path)
        except Exception:
            pass
    return {}


def _local_state_path(profile_name: str) -> str:
    """Per-profile differential state kept LOCALLY, used by the HTTP transport — a
    read-only channel cannot write the server's backups/backup-state.json back, so the
    'what changed since last time' record lives on the operator's machine instead."""
    import config
    safe = "".join(c if (c.isalnum() or c in "-_.") else "_" for c in (profile_name or "blog"))
    d = config.resolve_dir("backup_state")
    os.makedirs(d, exist_ok=True)
    return os.path.join(d, f"{safe}.json")


def load_local_state(profile_name: str) -> dict:
    """Load the local differential state for a profile. {} on first run / any error."""
    try:
        p = _local_state_path(profile_name)
        if os.path.exists(p):
            with open(p, encoding="utf-8") as f:
                return json.load(f)
    except Exception:
        pass
    return {}


def save_local_state(profile_name: str, state: dict) -> bool:
    """Persist the local differential state. Non-fatal on failure (next run re-downloads)."""
    try:
        with open(_local_state_path(profile_name), "w", encoding="utf-8") as f:
            json.dump(state, f, indent=2)
        return True
    except Exception:
        return False


def save_backup_state(
    ftp:          ftp_module.FTPClient,
    state:        dict,
    backup_state_rel: str = "backups/backup-state.json",
) -> bool:
    """Upload updated backup-state.json to the server."""
    import tempfile
    try:
        with tempfile.NamedTemporaryFile(
            mode="w", suffix=".json", delete=False
        ) as tmp:
            json.dump(state, tmp, indent=2)
            tmp_path = tmp.name
        # Ensure backups/ directory exists
        ftp.makedirs(f"{ftp.remote_dir}/backups")
        ok = ftp.upload_file(tmp_path, backup_state_rel)
        return ok
    except Exception:
        return False
    finally:
        try:
            os.unlink(tmp_path)
        except Exception:
            pass


def needs_download(record: manifest_reader.FileRecord, state: dict) -> bool:
    """Return True if the file needs to be downloaded (new or changed)."""
    prev = state.get("files", {}).get(record.key)
    if not prev:
        return True
    return prev.get("checksum") != record.checksum or prev.get("size") != record.size


# ---------------------------------------------------------------------------
# Main backup engine
# ---------------------------------------------------------------------------

_SECRET_FIELD_PARTS = ("pass", "key", "secret", "token")


def settings_bundle_profile(profile: dict) -> dict:
    """The profile as written into suyb-settings.json: every secret removed.

    Drops ftp_pass, snap_admin_pass, api_key, their *_enc sealed forms, and any
    future field whose name says pass/key/secret/token. Values are never read.
    """
    return {k: v for k, v in profile.items()
            if not any(part in str(k).lower() for part in _SECRET_FIELD_PARTS)}


class BackupEngine:
    def __init__(
        self,
        profile:          dict,
        on_progress:      Optional[ProgressCallback] = None,
        on_log:           Optional[Callable[[str], None]] = None,
        on_ask:           Optional[Callable[[str], None]] = None,
        on_stats:         Optional[Callable[[int, int, int, int, int, int], None]] = None,
        force_full:       bool = False,
        include_settings: bool = False,
        global_config:    Optional[dict] = None,
        global_cloud:     Optional[dict] = None,
        resume_checkpoint: Optional["checkpoint_module.BackupCheckpoint"] = None,
        on_before_checkpoint_clear: Optional[Callable[[dict], None]] = None,
    ):
        self.profile           = profile
        self.on_progress       = on_progress or (lambda stage, msg, pct: None)
        self.on_log            = on_log or print
        self.on_ask            = on_ask   # Callable[[str], None] — engine blocks until caller responds
        # on_stats(files_done, files_total, files_failed, bytes_done, bytes_total, bytes_failed)
        self.on_stats          = on_stats or (lambda *a: None)
        self.force_full        = force_full
        self.include_settings  = include_settings
        self.global_config     = global_config or {}
        self.global_cloud      = global_cloud or {}
        self._cancelled        = False
        self._resume_cp        = resume_checkpoint
        self._on_before_cp_clear = on_before_checkpoint_clear
        self._run_gate         = threading.Event()
        self._run_gate.set()
        self._paused           = False
        self._prompt_event     = threading.Event()
        self._prompt_continue  = False
        self._asked_once       = False    # only prompt the user once per run
        self._exit_cancel      = threading.Event()   # handed to the exit-package engine

    def cancel(self) -> None:
        self._cancelled = True
        self._exit_cancel.set()
        self._run_gate.set()
        self._prompt_event.set()   # unblock engine if it's waiting for a prompt response

    def pause(self) -> None:
        """Pause at the next safe file boundary; never strand a partial record."""
        self._paused = True
        self._run_gate.clear()

    def resume(self) -> None:
        self._paused = False
        self._run_gate.set()

    def is_paused(self) -> bool:
        return self._paused

    def _wait_if_paused(self) -> None:
        while self._paused and not self._cancelled:
            self._run_gate.wait(0.25)

    def prompt_continue(self) -> None:
        """Called by the UI when the user chooses to continue after a failure prompt."""
        self._prompt_continue = True
        self._prompt_event.set()

    def _ask_user(self, msg: str) -> bool:
        """Pause the engine thread and ask the UI whether to abort or continue.

        Returns True if the user chose to continue, False if they chose to abort
        (or if there is no on_ask handler, which is the case for scheduled backups).
        Only fires once per run — subsequent failures won't re-prompt.
        """
        if self._asked_once:
            return True   # user already said continue; keep going
        self._asked_once = True

        if not self.on_ask:
            # No interactive handler (e.g. scheduled backup) — abort automatically.
            self._log("✗ Failure threshold reached — aborting (unattended run).")
            return False

        self._prompt_event.clear()
        self._prompt_continue = False
        self.on_ask(msg)
        self._prompt_event.wait()   # blocks until prompt_continue() or cancel() is called
        return self._prompt_continue

    def _progress(self, stage: str, msg: str, pct: float) -> None:
        self.on_progress(stage, msg, pct)

    def _log(self, msg: str) -> None:
        self.on_log(msg)

    def _write_log_file(self, backup_dir: str, blog_name: str,
                        timestamp: str, result: dict) -> None:
        """Write a persistent session log to backup_dir/logs/."""
        try:
            log_dir = os.path.join(backup_dir, "logs")
            os.makedirs(log_dir, exist_ok=True)
            log_path = os.path.join(log_dir, f"{blog_name}_backup_{timestamp}.log")
            with open(log_path, "w", encoding="utf-8") as f:
                f.write(f"Smack Up Your Backup — session log\n")
                f.write(f"Blog:      {self.profile.get('name', '')}\n")
                f.write(f"Site:      {self.profile.get('site_url', '')}\n")
                f.write(f"Timestamp: {timestamp}\n")
                f.write(f"Mode:      {'Full' if self.force_full else 'Differential'}\n")
                f.write("─" * 60 + "\n\n")
                f.write(f"Files downloaded: {result.get('files_downloaded', 0)}\n")
                f.write(f"Files skipped:    {result.get('files_skipped', 0)}\n")
                f.write(f"Files failed:     {result.get('files_failed', 0)}\n")
                if result.get('files_cancelled', 0):
                    f.write(f"Files cancelled:  {result.get('files_cancelled', 0)}\n")
                f.write(f"ZIP:              {result.get('zip_path', '')}\n")
                f.write(f"Cloud ID:         {result.get('cloud_id', '') or 'Not uploaded'}\n")
                if result.get('cancelled'):
                    f.write(f"Status:           Cancelled\n")
                else:
                    f.write(f"Success:          {result.get('success', False)}\n")
                if result.get("site_told"):
                    f.write(f"Site told:        {result['site_told']}\n")
                if result.get("errors"):
                    f.write("\nERRORS:\n")
                    for err in result["errors"]:
                        f.write(f"  ✗ {err}\n")
                else:
                    f.write("\nNo errors.\n")
        except Exception:
            pass  # never let logging break a backup

    # ------------------------------------------------------------------

    def run(self) -> dict:
        """
        Execute all six stages.  Returns a result dict with keys:
          success, kit_path, zip_path, cloud_id, files_downloaded,
          files_skipped, files_failed, errors

        If self._resume_cp is set, stages 1-2 are skipped (kit already
        on disk) and Stage 3 skips files already recorded in the checkpoint.
        """
        result = {
            "success":          False,
            "kit_path":         "",
            "zip_path":         "",
            "cloud_id":         "",
            "files_downloaded": 0,
            "files_skipped":    0,
            "files_failed":     0,
            "files_cancelled":  0,
            "cancelled":        False,
            "errors":           [],
        }

        # Resolve the self-healing SUYB key once for this entire run. The normal
        # backup, HTTP media transport, optional exit package, and completion
        # ping must all authenticate with the same current credential. Reading
        # profile["api_key"] later reintroduced an expired pre-Hub key after the
        # recovery backup itself had already succeeded with this resolved one.
        effective_key = config_module.effective_backup_key(self.profile)

        # Default staging root: C:\snapsmack\staging (honours SNAPSMACK_HOME for the
        # thumb-drive layout). A one-time default — inherited by every profile, still
        # overridable per profile — so the backup directory is never entered 24×.
        backup_dir = self.profile.get("backup_dir", "") or os.path.join(
            (os.environ.get("SNAPSMACK_HOME") or "").strip() or r"C:\snapsmack", "staging")
        if not backup_dir:
            result["errors"].append("No backup directory configured.")
            return result
        os.makedirs(backup_dir, exist_ok=True)

        blog_name = self.profile.get("name", "blog")
        # File prefix is the site-URL slug (unambiguous across sites in one
        # shared cloud folder); falls back to the profile name if no URL.
        file_token = filename_token(self.profile.get("site_url", ""), blog_name)
        cp        = self._resume_cp  # None for fresh run, populated for resume
        resuming  = cp is not None

        # Bound here, not only inside the fresh-run branch below: Stage 1 (which
        # creates the authenticated session) lives in the `else`, so a RESUMED run
        # never set it. See the backup-complete ping at the end of this method.
        http = None

        if resuming:
            # ── Restore state from checkpoint ────────────────────────
            cp.reset_for_resume()
            timestamp       = cp.data["timestamp"]
            kit_path        = cp.data["kit_path"]
            sql_full_path   = cp.data.get("sql_full_path", "")
            sql_schema_path = cp.data.get("sql_schema_path", "")
            local_media_dir = cp.data["local_media_dir"]
            zip_name        = cp.data["zip_name"]
            prev_state      = cp.data.get("prev_state", {})
            already_done    = cp.already_processed()
            result["files_downloaded"] = cp.data.get("files_downloaded", 0)
            result["files_skipped"]    = cp.data.get("files_skipped", 0)
            result["files_failed"]     = 0
            result["sql_full_path"]    = sql_full_path
            result["sql_schema_path"]  = sql_schema_path
            self._log(f"Resuming interrupted backup from {cp.data.get('created_at', 'unknown time')}.")
            self._log(f"Already safely processed: {len(already_done)} files — skipping those.")
        else:
            timestamp       = datetime.now().strftime("%Y-%m-%d_%H-%M-%S")
            kit_path        = os.path.join(backup_dir, f"{file_token}_recovery_kit_{timestamp}.tar.gz")
            sql_full_path   = ""
            sql_schema_path = ""
            local_media_dir = ""
            zip_name        = ""
            prev_state      = {}
            already_done    = set()

            # ── Stage 1: Connect + authenticate ──────────────────────
            if self._cancelled:
                return result
            self._progress("stage1", "Connecting to site…", 0.02)
            # 546D hub-key model: authenticate with the ONE fleet backup key from
            # The Hub when it's set, else the profile's own key (non-breaking).
            http = SnapSmackSession(self.profile["site_url"],
                                    effective_key,
                                    self.profile.get("login_slug", "snap-in"))
            try:
                http.login(
                    self.profile.get("snap_admin_user", ""),
                    self.profile.get("snap_admin_pass", ""),
                )
            except Exception as e:
                result["errors"].append(f"Login failed: {e}")
                self._write_log_file(backup_dir, file_token, timestamp, result)
                return result

            # ── Stage 1a: Pull SQL dumps ─────────────────────────────
            # SQL is fetched BEFORE the inventory: generateSqlDump() on the server
            # get-or-creates site_uuid, so the inventory then reports it for the
            # cross-mode restore guard. No server-side kit build anymore — the
            # client assembles the kit itself in Stage 4.
            if self._cancelled:
                return result
            self._progress("stage1", "Downloading SQL dumps…", 0.12)

            sql_full_path   = os.path.join(backup_dir, f"{file_token}_full_{timestamp}.sql")
            sql_schema_path = os.path.join(backup_dir, f"{file_token}_schema_{timestamp}.sql")
            result["sql_full_path"]   = ""
            result["sql_schema_path"] = ""

            try:
                http.download_sql_dump(
                    sql_full_path, dump_type="full",
                    on_progress=lambda r, t: self._progress(
                        "stage1", f"SQL dump (full)… {r // 1024}KB", 0.12
                    ),
                )
                result["sql_full_path"] = sql_full_path
                self._log(f"Full SQL dump saved: {sql_full_path}")
            except Exception as e:
                # A backup without its database dump is NOT restorable — FATAL.
                self._log(f"✗ FATAL: full SQL dump failed — this backup has NO database data: {e}")
                result["errors"].append(f"✗ SQL dump (full) failed — FATAL (no DB data in backup): {e}")
                result["sql_full_failed"] = True

            try:
                http.download_sql_dump(
                    sql_schema_path, dump_type="schema",
                    on_progress=lambda r, t: self._progress(
                        "stage1", f"SQL dump (schema)… {r // 1024}KB", 0.14
                    ),
                )
                result["sql_schema_path"] = sql_schema_path
                self._log(f"Schema SQL dump saved: {sql_schema_path}")
            except Exception as e:
                self._log(f"Schema SQL dump failed (non-fatal): {e}")
                result["errors"].append(f"SQL dump (schema) failed: {e}")

            # ── Stage 1b: Fetch file inventory (client-side manifest) ──
            # Lightweight list (paths + sizes, NO server hashing). Persisted to a
            # deterministic path so a resumed run can reload it — the kit itself
            # isn't built until Stage 4.
            if self._cancelled:
                return result
            self._progress("stage1", "Fetching file inventory…", 0.15)
            try:
                inv_manifest = http.fetch_inventory()
            except Exception as e:
                result["errors"].append(f"Inventory fetch failed: {e}")
                self._write_log_file(backup_dir, file_token, timestamp, result)
                return result
            inventory_path = os.path.join(backup_dir, f"{file_token}_inventory_{timestamp}.json")
            try:
                with open(inventory_path, "w", encoding="utf-8") as _invf:
                    json.dump(inv_manifest, _invf)
            except Exception as e:
                result["errors"].append(f"Could not save inventory: {e}")
                return result
            self._log(f"Inventory: {len(inv_manifest.get('files', {}))} files "
                      f"(client hashes each on download)")

        # ── Stage 2: Load manifest (from the saved inventory) ────────
        # Deterministic path — works for both fresh and resumed runs (the
        # original run persisted it; the kit isn't built until Stage 4).
        if self._cancelled:
            return result
        self._progress("stage2", "Reading inventory…", 0.15)
        inventory_path = os.path.join(backup_dir, f"{file_token}_inventory_{timestamp}.json")
        try:
            with open(inventory_path, "r", encoding="utf-8") as _invf:
                manifest = manifest_reader.from_dict(json.load(_invf))
        except Exception as e:
            result["errors"].append(f"Manifest load error: {e}")
            return result

        media_files = {k: v for k, v in manifest.files.items() if not v.bundled}
        self._log(f"Manifest: {len(media_files)} media files, {manifest.stats.get('total_media_bytes', 0) // 1048576}MB")

        # ── Stage 3: Differential download ──────────────────────────
        if self._cancelled:
            return result

        # Use the same run-specific name for cleanup, even when resuming.
        if not re.fullmatch(r"\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}", str(timestamp)):
            result["errors"].append("Invalid media staging timestamp in the backup checkpoint.")
            return result
        expected_media_dir = os.path.join(os.path.realpath(backup_dir), f"{file_token}_media_{timestamp}")
        if not resuming:
            local_media_dir = expected_media_dir
            zip_name        = f"{file_token}_backup_{timestamp}.zip"

        try:
            if os.path.normcase(os.path.realpath(local_media_dir)) != os.path.normcase(expected_media_dir):
                raise ValueError("Media staging path does not match this backup run.")
            os.makedirs(local_media_dir, exist_ok=resuming)
            media_stage_identity = _media_stage_identity(local_media_dir)
        except (OSError, ValueError) as exc:
            result["errors"].append(f"Could not use this run's media staging directory: {exc}")
            return result

        # Check if all files are already done (crash during packaging).
        # SS-1486: verify every 'already_downloaded' file is actually present on
        # disk (and matches its expected size if recorded). If any staged file is
        # missing or truncated, drop it from already_done so Stage 3 re-downloads it.
        verified_done = set()
        for key, record in media_files.items():
            if key not in already_done:
                continue
            if key in cp.already_downloaded() if cp else False:
                try:
                    lp = _safe_local_download_path(local_media_dir, record.restores_to)
                except ValueError:
                    continue
                if not os.path.isfile(lp):
                    continue
                if record.size and os.path.getsize(lp) != record.size:
                    continue
                if not record.checksum:
                    record.checksum = ftp_module.FTPClient.sha256_file(lp)
            verified_done.add(key)
        if resuming and len(verified_done) != len(already_done):
            result["files_downloaded"] = sum(
                1 for k in verified_done if cp and k in cp.already_downloaded()
            )
            result["files_skipped"] = sum(
                1 for k in verified_done if cp and k not in cp.already_downloaded()
            )
        already_done = verified_done
        remaining = {k: v for k, v in media_files.items() if k not in already_done}
        need_ftp  = bool(remaining)

        _use_http = str(self.profile.get("transport", "ftp")).lower() == "http"
        if need_ftp:
            self._progress("stage3", "Connecting…", 0.18)
            if _use_http:
                # HTTP media transport: pull files through suyb-export.php?type=file
                # using the SAME authenticated session as the DB/kit stages. No FTP
                # credentials — the friction remover on a large fleet.
                from http_file_client import HttpFileClient
                if resuming:
                    http = SnapSmackSession(
                        self.profile["site_url"],
                        effective_key,
                        self.profile.get("login_slug", "snap-in"),
                    )
                    http.login(
                        self.profile.get("snap_admin_user", ""),
                        self.profile.get("snap_admin_pass", ""),
                    )
                ftp = HttpFileClient(
                    self.profile["site_url"], http,
                    transfer_delay = float(self.profile.get("pacing_delay") or 0),
                )
            else:
                ftp = transport.make_client(
                    self.profile,
                    transfer_delay = float(self.profile.get("pacing_delay") or 0),
                    batch_size     = int(self.profile.get("batch_size", 0)),
                )
            try:
                if hasattr(ftp, "on_log"):
                    ftp.on_log = self._log
                ftp.connect()
            except Exception as e:
                try:
                    import ftps_pins
                    if isinstance(e, ftps_pins.CertificateChanged):
                        result["certificate_change"] = {
                            "host": e.host,
                            "port": int(self.profile.get("ftp_port") or 21),
                            "old_fp": e.old_fp,
                            "new_fp": e.new_fp,
                            "why": e.why,
                        }
                except ImportError:
                    pass
                result["errors"].append(f"Connection failed: {e}")
                return result
        else:
            ftp = None
            self._log("All files already downloaded — skipping FTP stage.")

        # Load prev_state for fresh runs (resuming already has it from checkpoint)
        if not resuming and need_ftp:
            self._progress("stage3", "Checking previous backup state…", 0.20)
            if self.force_full:
                prev_state = {}
                self._log("Full backup mode — ignoring previous backup state.")
            elif _use_http:
                # HTTP is read-only; the differential record lives locally.
                prev_state = load_local_state(blog_name)
            else:
                prev_state = load_backup_state(ftp)

        # Create checkpoint for this run (fresh only — resume uses existing cp)
        if not resuming:
            cp_path = checkpoint_module.BackupCheckpoint.path_for(backup_dir, blog_name)
            cp = checkpoint_module.BackupCheckpoint(cp_path)
            cp.start(
                blog_name       = blog_name,
                timestamp       = timestamp,
                kit_path        = kit_path,
                sql_full_path   = sql_full_path,
                sql_schema_path = sql_schema_path,
                local_media_dir = local_media_dir,
                zip_name        = zip_name,
                prev_state      = prev_state,
                force_full      = self.force_full,
            )

        total_files     = len(media_files)
        bytes_total     = sum(r.size for r in media_files.values() if r.size)
        bytes_done      = 0
        bytes_processed = 0
        bytes_failed    = 0
        done            = 0
        consec_failures = 0   # counts up to FAILURE_PROMPT_THRESHOLD then triggers prompt

        self.on_stats(0, total_files, 0, 0, bytes_total, 0)

        for key, record in media_files.items():
            self._wait_if_paused()
            if self._cancelled:
                break

            pct = 0.20 + 0.45 * (done / max(total_files, 1))

            # Skip files already confirmed downloaded in a previous run
            if key in already_done:
                bytes_processed += record.size or 0
                done += 1
                self._progress("stage3", f"Resume skip: {record.restores_to}", pct)
                self.on_stats(done, total_files, result["files_failed"],
                              bytes_processed, bytes_total, bytes_failed)
                continue

            if not needs_download(record, prev_state):
                result["files_skipped"] += 1
                bytes_processed += record.size or 0
                done += 1
                cp.record(key, skipped=True)
                self._progress("stage3", f"Skip (unchanged): {record.restores_to}", pct)
                self.on_stats(done, total_files, result["files_failed"],
                              bytes_processed, bytes_total, bytes_failed)
                continue

            try:
                local_path = _safe_local_download_path(local_media_dir, record.restores_to)
            except ValueError as exc:
                result["files_failed"] += 1
                result["errors"].append(str(exc))
                self._log(f"✗ Unsafe download target rejected: {record.restores_to}")
                cp.record(key, failed=True)
                done += 1
                continue
            self._progress("stage3", f"Downloading: {record.restores_to}", pct)

            ok, dl_err = ftp.download_file(
                record.restores_to, local_path,
                on_progress=lambda fn, r, t, s: None,
            )

            # ── Post-download integrity: size check + capture client hash ──
            # The inventory carries no checksums (server did no hashing). We verify
            # the transfer by expected size, then record the SHA-256 we compute
            # here — that client hash becomes the kit manifest's authoritative
            # checksum.
            if ok and os.path.exists(local_path):
                actual_size = os.path.getsize(local_path)
                if record.size and actual_size != record.size:
                    self._log(f"✗ Size mismatch: {record.restores_to} "
                              f"(expected {record.size}, got {actual_size}) — retrying once")
                    ok, dl_err = ftp.download_file(
                        record.restores_to, local_path,
                        on_progress=lambda fn, r, t, s: None,
                    )
                    if ok:
                        actual_size = os.path.getsize(local_path)
                        if record.size and actual_size != record.size:
                            dl_err = (f"size wrong after retry "
                                      f"(expected {record.size}, got {actual_size})")
                            self._log(f"✗ Size wrong after retry: {record.restores_to}")
                            ok = False
                if ok:
                    record.checksum = ftp_module.FTPClient.sha256_file(local_path)

            if ok:
                result["files_downloaded"] += 1
                bytes_done += record.size or 0
                cp.record(key, downloaded=True)
                consec_failures = 0   # reset streak on success
            elif self._cancelled:
                # In-flight file interrupted by cancel — not a real failure.
                # Do NOT record as failed in checkpoint, and remove any partial file.
                result["files_cancelled"] += 1
                try:
                    if os.path.exists(local_path):
                        os.unlink(local_path)
                except OSError:
                    pass
                self._log(f"↩ Cancelled: {record.restores_to}")
            else:
                result["files_failed"] += 1
                bytes_failed += record.size or 0
                cp.record(key, failed=True)
                err_msg = f"Download/verify failed: {record.restores_to}"
                if dl_err:
                    err_msg += f" — {dl_err}"
                self._log(f"✗ {err_msg}")
                result["errors"].append(err_msg)
                consec_failures += 1

                # ── Failure threshold prompt ──────────────────────────
                if (FAILURE_PROMPT_THRESHOLD > 0
                        and consec_failures >= FAILURE_PROMPT_THRESHOLD
                        and not self._asked_once):
                    ask_msg = (
                        f"Download failed (retried once — not recoverable).\n\n"
                        f"Error: {dl_err or 'unknown'}\n"
                        f"File:  {record.restores_to}\n\n"
                        f"Downloaded so far: {result['files_downloaded']}    "
                        f"Failed: {result['files_failed']}    "
                        f"Remaining: {total_files - done - 1}"
                    )
                    should_continue = self._ask_user(ask_msg)
                    if not should_continue:
                        self._cancelled = True
                        break
                    consec_failures = 0   # user said continue — reset streak

            bytes_processed += record.size or 0
            self.on_stats(
                done + 1,
                total_files,
                result["files_failed"],
                bytes_processed,
                bytes_total,
                bytes_failed,
            )

            done += 1

        # ── Stage 4: Package ─────────────────────────────────────────
        # ── Stage 3b: Exit package (optional, off by default) ─────────────
        # TAKE YOUR SHIT WITH YOU's canonical archive + WordPress + Ghost
        # packages, written to <backup_dir>/exit/ and zipped in below, so the
        # backup that goes to the cloud is also the exit. Never fails the backup:
        # a problem here is logged and reported, the recovery copy stands.
        exit_dir = os.path.join(backup_dir, "exit")
        result["exit_package"] = None
        if self.profile.get("exit_package") and not self._cancelled:
            self._progress("stage3b", "Writing the exit package (canonical archive + WordPress + Ghost)…", 0.60)
            try:
                import exit_package as exit_module
                summary = exit_module.write_exit_package(
                    self.profile.get("site_url", ""), effective_key, backup_dir,
                    on_log=self._log,
                    on_progress=lambda stage, msg, frac: self._progress(
                        "stage3b", f"exit package: {msg}", 0.60 + 0.05 * float(frac or 0)),
                    cancel_event=self._exit_cancel,
                    allow_http=bool(self.profile.get("allow_http")),
                    app_version=f"suyb-{_SUYB_VERSION}")
                result["exit_package"] = summary
                for err in summary.get("errors", []):
                    result["errors"].append(err)
                if summary.get("ok"):
                    self._log("Exit package written: canonical archive, WordPress and Ghost packages in exit/.")
            except Exception as e:                                   # noqa: BLE001
                result["errors"].append(f"exit package skipped: {e}")
                self._log(f"⚠ Exit package skipped: {e}")

        if self._cancelled:
            result["cancelled"] = True
            if ftp:
                ftp.disconnect()
            return result

        self._progress("stage4", "Packaging backup ZIP…", 0.66)
        zip_path = os.path.join(backup_dir, zip_name)

        # Build new backup state
        new_state_files = dict(prev_state.get("files", {}))
        now_iso = datetime.now(timezone.utc).isoformat()
        downloaded_keys = cp.already_downloaded()
        expected_staged_media = {}

        for key, record in media_files.items():
            try:
                local_path = _safe_local_download_path(local_media_dir, record.restores_to)
            except ValueError:
                continue
            if key in downloaded_keys:
                archive_path = os.path.relpath(local_path, local_media_dir).replace(os.sep, "/")
                expected_staged_media[archive_path] = record.size
            if os.path.exists(local_path):
                new_state_files[key] = {
                    "size":      record.size,
                    "checksum":  record.checksum,
                    "backed_up": now_iso,
                }

        new_state = {
            "blog_name":          blog_name,
            "last_backup":        now_iso,
            "snapsmack_version":  manifest.snapsmack_version,
            "total_files":        len(new_state_files),
            "total_bytes":        sum(v["size"] for v in new_state_files.values()),
            "files":              new_state_files,
        }

        # ── Build the recovery kit client-side (manifest.json + SQL) ──
        # The server built no kit; we assemble it here from the inventory — now
        # carrying our client-computed checksums — plus the SQL dump. Identical
        # .tar.gz layout to the server's kit, so restore is unchanged.
        try:
            final_manifest = json.loads(json.dumps(manifest.raw))  # deep copy of inventory
            for _k, _rec in manifest.files.items():
                if _rec.checksum and _k in final_manifest.get("files", {}):
                    final_manifest["files"][_k]["checksum"] = _rec.checksum
            final_manifest["export_type"] = "recovery-kit"
            if result.get("sql_full_path") and os.path.exists(result["sql_full_path"]):
                with open(result["sql_full_path"], "rb") as _sf:
                    _sql_bytes = _sf.read()
                final_manifest.setdefault("files", {})["database.sql"] = {
                    "size":     len(_sql_bytes),
                    "checksum": "sha256:" + hashlib.sha256(_sql_bytes).hexdigest(),
                    "bundled":  True,
                }
            kit_prefix   = os.path.splitext(os.path.splitext(os.path.basename(kit_path))[0])[0]
            manifest_tmp = os.path.join(backup_dir, f"{file_token}_manifest_{timestamp}.json")
            with open(manifest_tmp, "w", encoding="utf-8") as _mf:
                json.dump(final_manifest, _mf, indent=2)
            with tarfile.open(kit_path, "w:gz") as _tf:
                _tf.add(manifest_tmp, arcname=f"{kit_prefix}/manifest.json")
                if result.get("sql_full_path") and os.path.exists(result["sql_full_path"]):
                    _tf.add(result["sql_full_path"], arcname=f"{kit_prefix}/database.sql")
            os.remove(manifest_tmp)
            result["kit_path"] = kit_path
            self._log(f"Recovery kit built client-side: {os.path.basename(kit_path)}")
        except Exception as e:
            result["errors"].append(f"Kit build failed: {e}")
            if ftp:
                ftp.disconnect()
            return result

        try:
            with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_DEFLATED) as zf:
                # Include the recovery kit (built above, client-side)
                zf.write(kit_path, os.path.basename(kit_path))
                # Include SQL dumps (if available)
                if result.get("sql_full_path") and os.path.exists(result["sql_full_path"]):
                    zf.write(result["sql_full_path"], f"database/{os.path.basename(result['sql_full_path'])}")
                if result.get("sql_schema_path") and os.path.exists(result["sql_schema_path"]):
                    zf.write(result["sql_schema_path"], f"database/{os.path.basename(result['sql_schema_path'])}")
                # Include backup-state.json
                zf.writestr("backup-state.json", json.dumps(new_state, indent=2))
                # Include all downloaded media files
                for dirpath, _, fnames in os.walk(local_media_dir):
                    for fname in fnames:
                        full = os.path.join(dirpath, fname)
                        arc  = os.path.relpath(full, local_media_dir)
                        zf.write(full, arc)
                for archive_path, expected_size in expected_staged_media.items():
                    try:
                        packaged_size = zf.getinfo(archive_path).file_size
                    except KeyError as exc:
                        raise ValueError(f"Downloaded media missing from the archive: {archive_path}") from exc
                    if expected_size and packaged_size != expected_size:
                        raise ValueError(f"Downloaded media size changed while packaging: {archive_path}")
                # Include the exit package, if one was written this run
                if result.get("exit_package") and result["exit_package"].get("ok") and os.path.isdir(exit_dir):
                    for dirpath, _, fnames in os.walk(exit_dir):
                        for fname in fnames:
                            full = os.path.join(dirpath, fname)
                            zf.write(full, os.path.join("exit", os.path.relpath(full, exit_dir)))
                # Optionally include SUYB settings (profile + global config)
                if self.include_settings:
                    # No secret ever rides in the package. This used to drop only
                    # the two passwords, so the site's backup key (api_key) went
                    # into every zip — including the nightly headless runs and
                    # the copy pushed to the cloud. Nothing reads this file back.
                    settings_bundle = {
                        "export_version": 1,
                        "profile":        settings_bundle_profile(self.profile),
                        "global_config":  self.global_config,
                    }
                    zf.writestr("suyb-settings.json", json.dumps(settings_bundle, indent=2))
                    self._log("SUYB settings bundled into backup.")
        except Exception as e:
            result["errors"].append(f"Packaging failed: {e}")
            if ftp:
                ftp.disconnect()
            return result

        result["zip_path"] = zip_path
        self._log(f"Backup package: {zip_path}")

        # ── Stage 5: Cloud push ──────────────────────────────────────
        self._progress("stage5", "Pushing to cloud…", 0.72)

        if result["files_failed"] > 0:
            msg = (
                f"Cloud upload skipped — {result['files_failed']} file(s) failed to download. "
                f"Pushing an incomplete backup would overwrite a good one."
            )
            self._log(f"✗ {msg}")
            result["errors"].append(msg)
            if ftp:
                ftp.disconnect()
            return result

        cloud_provider = str(
            self.profile.get("cloud_provider")
            or (self.global_cloud or {}).get("cloud_provider")
            or "none"
        ).strip().lower()
        cloud_required = cloud_provider not in ("", "none", "local", "disabled")
        cloud = cloud_module.get_cloud_client(self.profile, global_cloud=self.global_cloud)
        cloud_id = ""
        cloud_upload_ok = False

        if not cloud:
            if cloud_required:
                msg = (
                    f"Cloud upload failed — provider '{cloud_provider}' is configured "
                    "but cloud client/credentials are unavailable."
                )
                self._log(f"✗ {msg}")
                result["errors"].append(msg)
            else:
                self._log("Cloud upload skipped — no cloud provider configured.")

        if cloud:
            def _do_cloud_push():
                self._log("Connecting to cloud storage…")
                cid = cloud.upload_file(
                    zip_path, zip_name,
                    on_progress=lambda r, t: self._progress(
                        "stage5", f"Cloud upload… {r // 1048576}MB / {t // 1048576}MB",
                        0.72 + 0.18 * (r / max(t, 1))
                    ),
                )
                result["cloud_id"] = cid
                self._log(f"Cloud upload complete: {cid}")

                # List current ZIPs for the cloud state index
                available_zips = cloud_manifest.list_available_backups(cloud)
                cloud_manifest.push_cloud_state(cloud, self.profile, new_state, available_zips)
                self._log("Cloud state JSON updated.")
                return bool(cid)

            try:
                cloud_upload_ok = _do_cloud_push()
            except cloud_module.DriveAuthorizationExpired as auth_exc:
                reconnected = False
                creds_file = getattr(cloud, "credentials_file", "")
                if self.on_ask and creds_file:
                    want_reauth = bool(self.on_ask(
                        f"{auth_exc}\n\nReconnect Google Drive now to complete this backup?"
                    ))
                    if want_reauth:
                        ok_auth, msg_auth = cloud_module.authenticate_oauth(
                            creds_file, readonly=bool(getattr(cloud, "_readonly", False))
                        )
                        self._log(msg_auth)
                        if ok_auth:
                            cloud._service = None
                            reconnected = True
                if reconnected:
                    try:
                        cloud_upload_ok = _do_cloud_push()
                    except Exception as e:
                        err = f"Cloud push failed: {e}"
                        result["errors"].append(err)
                        self._log(f"✗ {err}")
                else:
                    err = f"Cloud push failed: {auth_exc}"
                    result["errors"].append(err)
                    self._log(f"✗ {err}")
            except Exception as e:
                err = f"Cloud push failed: {e}"
                result["errors"].append(err)
                self._log(f"✗ {err}")   # always visible in log pane

        # ── Stage 6: Verify ──────────────────────────────────────────
        self._progress("stage6", "Verifying…", 0.92)
        zip_verified = True

        # Local verification: spot-check the zip is readable
        try:
            with zipfile.ZipFile(zip_path, "r") as zf:
                bad = zf.testzip()
                if bad:
                    result["errors"].append(f"ZIP CRC error on: {bad}")
                    zip_verified = False
        except Exception as e:
            result["errors"].append(f"ZIP verification failed: {e}")
            zip_verified = False

        # Cloud verification — content-hash check via the provider. FAIL-CLOSED:
        # if cloud is configured/required, both upload and destination verification
        # must succeed; never report clean or clear checkpoint without it.
        cloud_verified = False
        cloud_id = str(result.get("cloud_id") or "")
        if cloud and cloud_upload_ok and cloud_id:
            verifier = getattr(cloud, "verify_upload", None)
            if not callable(verifier):
                result["errors"].append(
                    "Cloud destination provides no upload verification — "
                    "backup NOT confirmed."
                )
            elif not verifier(cloud_id, zip_path):
                result["errors"].append(
                    "Cloud verification FAILED (size or content-hash mismatch) "
                    "— backup NOT confirmed."
                )
            else:
                cloud_verified = True
                self._log("✓ Cloud copy verified — size + content hash match.")
        elif cloud_required and cloud and not cloud_upload_ok:
            result["errors"].append("Cloud upload did not produce a destination object — backup NOT confirmed.")

        verify_ok = zip_verified and (not cloud_required or cloud_verified)
        result["zip_verified"] = zip_verified
        result["cloud_required"] = cloud_required
        result["cloud_verified"] = cloud_verified

        # Persist updated backup-state: HTTP mode saves it locally (read-only channel),
        # FTP/SFTP upload it back to the server as before.
        self._progress("stage6", "Updating server state…", 0.96)
        if _use_http:
            if not save_local_state(blog_name, new_state):
                result["errors"].append("Could not save local backup-state (non-fatal).")
            if ftp:
                ftp.disconnect()
        elif ftp:
            state_ok = save_backup_state(ftp, new_state)
            if not state_ok:
                result["errors"].append("Could not upload backup-state.json to server (non-fatal).")
            ftp.disconnect()

        # ── Log any errors that weren't already logged ───────────────
        non_fatal = [e for e in result["errors"]
                     if not e.startswith("✗") and "Cloud push failed" not in e
                     and "Download" not in e]
        for err in non_fatal:
            self._log(f"⚠ {err}")

        # A full SQL dump failure is FATAL: the backup cannot restore the database.
        sql_ok = not result.get("sql_full_failed")
        # Missing media is ALSO fatal to "clean": a backup that silently dropped photos
        # is worse than none — you find out at restore. This matters most for the HTTP
        # media transport, which has NO FTP fallback, so a failed pull means the file is
        # simply absent. Never mark a run clean with media missing. (Web-Claude review,
        # 2026-08-21.)
        media_ok = (result.get("files_failed", 0) == 0)
        if verify_ok and sql_ok and media_ok:
            result["success"] = True
            self._log("Backup successful.")
            if callable(self._on_before_cp_clear):
                self._on_before_cp_clear(dict(result))
            cp.delete()
            if (not self._cancelled and not os.path.lexists(cp.path)
                    and not os.path.lexists(cp.path + cp.JOURNAL_SUFFIX)):
                self._log("Checkpoint cleared.")
                try:
                    _remove_verified_media_stage(local_media_dir, expected_media_dir, media_stage_identity)
                    self._log("Verified backup's media staging removed.")
                except (OSError, ValueError) as exc:
                    self._log(f"Verified backup is intact; its media staging could not be removed: {exc}")
            else:
                self._log("Media staging retained because checkpoint clearance was not confirmed or the run was cancelled.")
            self._progress("done", f"Backup complete — {result['files_downloaded']} downloaded, {result['files_skipped']} skipped.", 1.0)
        elif not sql_ok:
            result["success"] = False
            self._progress("done", "Backup FAILED — full SQL dump failed; the database is NOT in this backup.", 1.0)
            self._log("✗ Backup FAILED: the full SQL dump did not complete, so this backup has NO database data and is NOT restorable. Server-side cause: suyb-export.php?type=full builds the entire dump in memory and 500s (OOM) on large sites — stream it instead. Checkpoint kept so a re-run can resume.")
        elif not media_ok:
            result["success"] = False
            self._progress("done", f"Backup INCOMPLETE — {result.get('files_failed', 0)} media file(s) failed; photos are MISSING. NOT marked clean.", 1.0)
            self._log(f"✗ Backup INCOMPLETE: {result.get('files_failed', 0)} media file(s) failed to download — this backup is missing photos and is NOT safe to restore from. Checkpoint kept for a re-run.")
        else:
            result["success"] = False
            self._progress("done", "Backup completed with errors — check the log file.", 1.0)
            self._log(f"✗ Backup completed with {len(result['errors'])} error(s). See log file in {backup_dir}")

        # ── Write session log file ────────────────────────────────────
        # SS-2034: only now is it known whether the backup succeeded. Written before
        # the verdict, every log said "Success: False", good backups included.
        self._write_log_file(backup_dir, file_token, timestamp, result)

        # ── Report completion to the site (Multisite dashboard freshness) ─────
        # Best-effort: never let a reporting hiccup fail an otherwise-good backup.
        try:
            status_str = "clean" if (verify_ok and sql_ok and media_ok) else ("failed" if not sql_ok else "partial")
            size_b = os.path.getsize(zip_path) if (zip_path and os.path.exists(zip_path)) else 0
            dest = (self.profile.get("cloud_provider", "") or "cloud") if (cloud and cloud_id) else "local"
            # Reuse the session that already authenticated for the whole backup
            # (it carries the scoped 'suyb' Bearer key). Spinning up a fresh
            # SnapSmackSession + re-login here was the bug: the fresh session had
            # no api_key, and if the re-login didn't stick the POST hit the
            # endpoint unauthenticated, got redirected to a 200 HTML login page,
            # and resp.json() blew up with "Expecting value: line 1 column 1".
            # A resumed run whose media was already fully downloaded never built
            # a session: Stage 1 only runs on a fresh run, and the HTTP media
            # client is only created when files still need pulling. The ping then
            # died with "cannot access local variable 'http'" and the site never
            # learned the backup had finished — its dashboard kept showing a stale
            # last-backup time for a backup that was actually good (Sean, 2026-09-23).
            if http is None:
                http = SnapSmackSession(
                    self.profile["site_url"],
                    effective_key,
                    self.profile.get("login_slug", "snap-in"),
                )
                http.login(
                    self.profile.get("snap_admin_user", ""),
                    self.profile.get("snap_admin_pass", ""),
                )
            http.report_backup_complete(status_str, size_b, dest)
            self._log(f"Reported backup status to site: {status_str}.")
            result["site_told"] = status_str
        except Exception as e:
            self._log(f"Backup-complete ping failed (non-fatal): {e}")
            result["site_told"] = f"no ({e})"
        # Again, with whether the site was told: that is why a hub can show an old date.
        self._write_log_file(backup_dir, file_token, timestamp, result)

        return result
# ===== SNAPSMACK EOF =====
