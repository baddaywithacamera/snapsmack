"""
Smack Up Your Backup — cloud_client.py
Cloud upload/download: Google Drive, Box, Backblaze B2.

Google Drive — OAuth (InstalledAppFlow). OAuth client secret JSON from
Google Cloud Console → APIs & Services → Credentials → Desktop app.

Box — OAuth2. Create a Box app at developer.box.com (Custom App, OAuth 2.0).
Credentials JSON: {"client_id": "...", "client_secret": "..."}

Backblaze B2 — API key auth. Get keys from backblaze.com → App Keys.
Credentials JSON: {"account_id": "...", "application_key": "...", "bucket_name": "..."}
No OAuth needed for B2 — just paste the keys.

Microsoft OneDrive is NOT supported. Use Box or B2.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.


import json
import os
import sys
import tempfile
from typing import Callable, List, Optional

ProgressCallback = Callable[[int, int], None]   # (bytes_done, bytes_total)

CHUNK_SIZE = 5 * 1024 * 1024   # 5 MB


def _restrict_perms(path: str) -> None:
    """Best-effort tighten a secret file to owner-only (SECAUDIT 037, Finding A).

    OAuth/Box token caches hold long-lived refresh tokens. On POSIX this makes
    them 0600 so a shared-machine user cannot read them; on Windows and on FAT
    thumb drives chmod is a no-op, which is fine — this is defence-in-depth, not
    the primary protection. The SUYB folder itself remains secret-equivalent."""
    try:
        os.chmod(path, 0o600)
    except Exception:
        pass


def _seal_token_text(text: str) -> str:
    """Wrap OAuth/Box token JSON for at-rest storage — sealed when the vault is
    active (SECAUDIT 037), otherwise returned verbatim (legacy plaintext JSON)."""
    import secret_vault
    if secret_vault.is_enabled():
        if not secret_vault.is_unlocked():
            raise RuntimeError("Credential vault is locked; refusing plaintext token write.")
        return json.dumps({"suyb_sealed": secret_vault.encrypt(text)})
    return text


def _write_token(path: str, text: str) -> None:
    """Write a token cache, sealing it when the vault is active, then tighten perms."""
    sealed = _seal_token_text(text)
    tmp = path + ".tmp"
    with open(tmp, "w") as f:
        f.write(sealed)
        f.flush()
        os.fsync(f.fileno())
    os.replace(tmp, path)
    _restrict_perms(path)


def _read_token_dict(path: str) -> dict:
    """Read a token cache as a dict, transparently unsealing a vault-sealed file.
    Returns {} if the file is missing/unreadable, or sealed while the vault is
    locked (callers treat {} as 'not authenticated' and prompt for re-auth)."""
    try:
        with open(path) as f:
            data = json.loads(f.read())
    except Exception:
        return {}
    if isinstance(data, dict) and "suyb_sealed" in data:
        try:
            import secret_vault
            if not secret_vault.is_unlocked():
                return {}
            return json.loads(secret_vault.decrypt(data["suyb_sealed"]))
        except Exception:
            return {}
    return data if isinstance(data, dict) else {}


# ---------------------------------------------------------------------------
# Google Drive — OAuth (InstalledAppFlow) + SS-1562 shared vault persistence
# ---------------------------------------------------------------------------

_TOKEN_VAULT_KEY = "suyb_google_drive_authorized_user"
_READONLY_TOKEN_VAULT_KEY = "suyb_google_drive_readonly_authorized_user"
_SYBU_TOKEN_VAULT_KEY = "sybu_google_drive_authorized_user"


class DriveAuthorizationExpired(RuntimeError):
    """The saved Google authorization is missing, expired, or withdrawn; reconnect is needed."""


def _shared_credential_store():
    """Return SnapSmack's protected shared vault (snap_creds), initialized if available."""
    base = (
        os.path.dirname(sys.executable)
        if getattr(sys, "frozen", False)
        else os.path.dirname(os.path.abspath(__file__))
    )
    shared = os.path.abspath(os.path.join(base, "..", "_shared"))
    if os.path.isdir(shared) and shared not in sys.path:
        sys.path.insert(0, shared)
    try:
        import snap_creds
        snap_creds.init()
        return snap_creds
    except Exception:  # noqa: BLE001
        return None


def _token_file_path(credentials_file: str, readonly: bool = False) -> str:
    if not credentials_file:
        return ""
    suffix = "_readonly_token.json" if readonly else "_token.json"
    return credentials_file.replace(".json", suffix)


def _vault_key(readonly: bool = False) -> str:
    return _READONLY_TOKEN_VAULT_KEY if readonly else _TOKEN_VAULT_KEY


def _saved_authorization(credentials_file: str = "", readonly: bool = False) -> str:
    """Read authorized-user JSON from snap_creds first, migrating legacy _token.json copy-first."""
    store = _shared_credential_store()
    primary_key = _vault_key(readonly)
    if store is not None:
        try:
            protected = store.get(primary_key, "")
            if protected:
                return protected
            if not readonly:
                sybu_token = store.get(_SYBU_TOKEN_VAULT_KEY, "")
                if sybu_token:
                    return sybu_token
        except Exception:  # noqa: BLE001
            pass

    token_file = _token_file_path(credentials_file, readonly=readonly)
    if token_file and os.path.exists(token_file):
        info = _read_token_dict(token_file)
        if info:
            text = json.dumps(info)
            if store is not None:
                try:
                    store.set(primary_key, text)
                except Exception:  # noqa: BLE001
                    pass
            return text
    return ""


def _store_authorization(text: str, credentials_file: str = "", readonly: bool = False) -> None:
    """Persist authorized-user JSON in snap_creds (and legacy file if vault unavailable)."""
    store = _shared_credential_store()
    key = _vault_key(readonly)
    if store is not None:
        store.set(key, text)
        if store.get(key, "") != text:
            raise RuntimeError(
                "Google Drive connected, but SUYB could not verify the saved authorization in the vault."
            )
        return
    token_file = _token_file_path(credentials_file, readonly=readonly)
    if not token_file:
        raise RuntimeError(
            "Google Drive connected, but the protected credential vault is unavailable."
        )
    _write_token(token_file, text)


def _get_drive_service(credentials_file: str, readonly: bool = False, allow_consent: bool = False):
    """Build an authenticated Drive service from the shared vault (silent restore + refresh).

    readonly=True uses drive.readonly scope (for reading user's own files as
    a sync source). A separate vault key/cache is used so the upload token
    (drive.file) is unaffected.
    """
    try:
        from google.auth.exceptions import RefreshError
        from google.oauth2.credentials import Credentials
        from google_auth_oauthlib.flow import InstalledAppFlow
        from google.auth.transport.requests import Request
        from googleapiclient.discovery import build
    except ImportError:
        raise RuntimeError(
            "google-api-python-client and google-auth-oauthlib are required "
            "for Google Drive support."
        )

    SCOPES = (
        ["https://www.googleapis.com/auth/drive.readonly"]
        if readonly
        else ["https://www.googleapis.com/auth/drive.file"]
    )

    creds = None
    saved = _saved_authorization(credentials_file, readonly=readonly)
    if saved:
        try:
            info = json.loads(saved)
            creds = Credentials.from_authorized_user_info(info)
        except Exception:  # noqa: BLE001
            creds = None

    if not creds or not creds.valid:
        if creds and creds.expired and creds.refresh_token:
            try:
                creds.refresh(Request())
            except RefreshError as exc:
                rejected = any(
                    isinstance(arg, dict) and arg.get("error") == "invalid_grant"
                    for arg in exc.args
                )
                if not rejected:
                    raise
                creds = None
            except Exception as exc:  # noqa: BLE001
                raise DriveAuthorizationExpired(
                    f"Google Drive token refresh failed ({exc}). Reconnect Google Drive."
                ) from exc

        if not creds or not creds.valid:
            if not allow_consent:
                raise DriveAuthorizationExpired(
                    "Google Drive authorization is missing or expired. Reconnect Google Drive to sign in again."
                )
            flow = InstalledAppFlow.from_client_secrets_file(credentials_file, SCOPES)
            creds = flow.run_local_server(port=0)

        _store_authorization(creds.to_json(), credentials_file=credentials_file, readonly=readonly)

    return build("drive", "v3", credentials=creds)


def _is_service_account_key(path: str) -> bool:
    """Return True if the file looks like a Google service account key JSON."""
    if not path or not os.path.isfile(path):
        return False
    try:
        with open(path) as f:
            data = json.load(f)
        return data.get("type") == "service_account"
    except Exception:
        return False


def _is_oauth_client_secret(path: str) -> bool:
    """Return True if the file looks like an OAuth client secret JSON."""
    if not path or not os.path.isfile(path):
        return False
    try:
        with open(path) as f:
            data = json.load(f)
        return "installed" in data or "web" in data
    except Exception:
        return False


def get_oauth_token_status(credentials_file: str, readonly: bool = False) -> str:
    """Return a human-readable status string for the OAuth token from shared vault or legacy file."""
    if not credentials_file or not os.path.isfile(credentials_file):
        return ""
    if not _is_oauth_client_secret(credentials_file):
        return ""
    saved = _saved_authorization(credentials_file, readonly=readonly)
    if not saved:
        return "Not authenticated — click Authenticate"
    try:
        from google.oauth2.credentials import Credentials
        from google.auth.transport.requests import Request
        _info = json.loads(saved)
        if not isinstance(_info, dict) or not _info:
            return "Not authenticated — click Authenticate"
        creds = Credentials.from_authorized_user_info(_info)
        if creds.valid:
            return "✓ Authenticated"
        if creds.expired and creds.refresh_token:
            try:
                creds.refresh(Request())
                _store_authorization(creds.to_json(), credentials_file=credentials_file, readonly=readonly)
                return "✓ Token refreshed"
            except Exception as e:
                return f"Token expired — re-authenticate ({e})"
        return "Token invalid — re-authenticate"
    except Exception as e:
        return f"Token error: {e}"


def authenticate_oauth(credentials_file: str, readonly: bool = False) -> tuple:
    """
    Run the OAuth consent flow explicitly. Opens a browser window and saves to shared vault.
    Returns (success: bool, message: str).
    readonly=True uses drive.readonly scope (for Cloud Sync source).
    """
    if not credentials_file or not os.path.isfile(credentials_file):
        return False, "Credentials file not found."
    if not _is_oauth_client_secret(credentials_file):
        return False, "Not an OAuth client secret file. Service account keys don't need authentication."
    try:
        from google_auth_oauthlib.flow import InstalledAppFlow
        SCOPES = (
            ["https://www.googleapis.com/auth/drive.readonly"]
            if readonly
            else ["https://www.googleapis.com/auth/drive.file"]
        )
        flow = InstalledAppFlow.from_client_secrets_file(credentials_file, SCOPES)
        creds = flow.run_local_server(port=0)
        _store_authorization(creds.to_json(), credentials_file=credentials_file, readonly=readonly)
        return True, "✓ Authenticated successfully. Token saved to shared vault."
    except Exception as e:
        return False, f"Authentication failed: {e}"


def _upload_json(upload_file, data: dict, remote_name: str) -> str:
    with tempfile.TemporaryDirectory() as tmp:
        path = os.path.join(tmp, "cloud-state.json")
        with open(path, "w", encoding="utf-8") as out:
            json.dump(data, out, indent=2)
        return upload_file(path, remote_name)


def _hash_file(path: str, algo: str) -> str:
    """Stream a file through a hashlib algorithm and return the hex digest."""
    import hashlib
    h = hashlib.new(algo)
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


class DriveClient:
    # Name of the app-owned folder SUYB creates/uses when no app-VISIBLE folder
    # ID is configured. The OAuth 'drive.file' scope can only see files/folders
    # the app itself created, so we never rely on a folder made by hand in the
    # Drive web UI (files().get on one of those 404s).
    APP_FOLDER_NAME = "SUYB Backups"

    def __init__(self, credentials_file: str, folder_id: str, readonly: bool = False):
        self.credentials_file = credentials_file
        self.folder_id        = folder_id
        self._readonly        = readonly
        self._service         = None
        self._resolved_folder = None

    def _svc(self):
        if not self._service:
            self._service = _get_drive_service(self.credentials_file, readonly=self._readonly)
        return self._service

    def _folder(self) -> str:
        """Resolve the Drive folder to back up into, creating it if needed.

        drive.file only lets the app see files/folders it created, so a folder
        made by hand in the browser is invisible (files().get 404s — the classic
        "File not found" on a folder that plainly exists). Logic: if a folder ID
        is configured AND the app can actually see it, use it; otherwise
        find-or-create an app-owned APP_FOLDER_NAME folder and use that. Cached
        for the session."""
        if self._resolved_folder:
            return self._resolved_folder
        svc = self._svc()
        fid = (self.folder_id or "").strip()
        if fid:
            try:
                svc.files().get(fileId=fid, fields="id").execute()
                self._resolved_folder = fid
                return fid
            except Exception:
                pass  # not app-visible (made by hand?) — fall through and self-heal
        # Reuse our own folder if we made one before, else create it.
        try:
            q = ("mimeType='application/vnd.google-apps.folder' and "
                 f"name='{self.APP_FOLDER_NAME}' and trashed=false")
            hits = svc.files().list(
                q=q, spaces="drive", fields="files(id,name)", pageSize=1
            ).execute().get("files", [])
            if hits:
                self._resolved_folder = hits[0]["id"]
                return self._resolved_folder
        except Exception:
            pass
        meta = {"name": self.APP_FOLDER_NAME,
                "mimeType": "application/vnd.google-apps.folder"}
        created = svc.files().create(body=meta, fields="id").execute()
        self._resolved_folder = created["id"]
        return self._resolved_folder

    def resolved_folder_id(self) -> str:
        """The Drive folder ID actually in use — resolves/creates it if needed.
        Callers write this back into the profile so the user can see/keep it."""
        return self._folder()

    def upload_file(
        self,
        local_path:  str,
        remote_name: str,
        on_progress: Optional[ProgressCallback] = None,
    ) -> str:
        """Upload a file to the configured Drive folder. Returns file ID."""
        from googleapiclient.http import MediaFileUpload

        svc       = self._svc()
        file_size = os.path.getsize(local_path)
        media     = MediaFileUpload(
            local_path,
            mimetype="application/octet-stream",
            resumable=True,
            chunksize=CHUNK_SIZE,
        )
        meta = {"name": remote_name, "parents": [self._folder()]}
        req  = svc.files().create(body=meta, media_body=media, fields="id")

        response = None
        while response is None:
            status, response = req.next_chunk()
            if status and on_progress:
                on_progress(int(status.resumable_progress), file_size)

        if on_progress:
            on_progress(file_size, file_size)
        return response.get("id", "")

    def upload_json(self, data: dict, remote_name: str) -> str:
        """Upload a dict as JSON to the configured Drive folder."""
        return _upload_json(self.upload_file, data, remote_name)

    def list_files(self, name_filter: str = "") -> List[dict]:
        """
        List files in the configured folder.
        Returns list of {id, name, size, modifiedTime, md5Checksum}.
        md5Checksum is None for Google Workspace native files (Docs, Sheets, etc).
        Paginates automatically — Google Drive caps each page at 1000 items.
        """
        svc   = self._svc()
        query = f"'{self._folder()}' in parents and trashed=false"
        if name_filter:
            safe_filter = name_filter.replace("'", "\\'")
            query += f" and name contains '{safe_filter}'"
        all_files  = []
        page_token = None
        while True:
            kwargs = dict(
                q=query,
                fields="nextPageToken,files(id,name,size,modifiedTime,md5Checksum)",
                pageSize=1000,
                # orderBy omitted intentionally — Drive API re-sorts between paginated
                # requests when orderBy is specified, causing files to be skipped across
                # page boundaries. Stable enumeration requires no ordering constraint.
            )
            if page_token:
                kwargs["pageToken"] = page_token
            results    = svc.files().list(**kwargs).execute()
            page_files = results.get("files", [])
            page_token = results.get("nextPageToken")
            all_files += page_files
            if not page_token:
                break
        return all_files

    def delete_file(self, file_id: str, file_name: str = "") -> None:
        """Disabled (SS-1413): SUYB is write-only in the cloud."""
        raise PermissionError("SUYB is write-only in the cloud — cloud deletion belongs to DRIVE BY.")

    def download_file(
        self,
        file_id:     str,
        local_path:  str,
        on_progress: Optional[ProgressCallback] = None,
    ) -> None:
        """Download a Drive file by ID to local_path."""
        from googleapiclient.http import MediaIoBaseDownload
        import io

        svc = self._svc()
        req = svc.files().get_media(fileId=file_id)

        os.makedirs(os.path.dirname(local_path) or ".", exist_ok=True)
        with open(local_path, "wb") as f:
            downloader = MediaIoBaseDownload(f, req, chunksize=CHUNK_SIZE)
            done = False
            while not done:
                status, done = downloader.next_chunk()
                if status and on_progress:
                    on_progress(
                        int(status.resumable_progress),
                        int(status.total_size or 0),
                    )

    def read_json(self, file_id: str) -> dict:
        """Download and parse a JSON file from Drive."""
        import io
        from googleapiclient.http import MediaIoBaseDownload

        svc = self._svc()
        req = svc.files().get_media(fileId=file_id)
        buf = io.BytesIO()
        dl  = MediaIoBaseDownload(buf, req)
        done = False
        while not done:
            _, done = dl.next_chunk()
        return json.loads(buf.getvalue())

    def find_file_id(self, name: str) -> Optional[str]:
        """Return the Drive file ID for a file by name, or None."""
        files = self.list_files(name_filter=name)
        for f in files:
            if f["name"] == name:
                return f["id"]
        return None

    def verify_upload(self, file_id: str, local_path: str) -> bool:
        """Confirm the uploaded file on Drive matches the local source by SIZE
        and MD5 content hash (Drive returns md5Checksum for binary uploads).

        FAIL-CLOSED: any error, a size mismatch, or a missing remote hash we
        cannot compare returns False — we never report a backup as good unless
        the bytes are provably identical.
        """
        try:
            svc  = self._svc()
            meta = svc.files().get(
                fileId=file_id, fields="size,md5Checksum"
            ).execute()
            if int(meta.get("size", -1)) != os.path.getsize(local_path):
                return False
            drive_md5 = meta.get("md5Checksum")
            if not drive_md5:
                return False  # binary ZIPs always have one — absence = can't trust
            return drive_md5 == _hash_file(local_path, "md5")
        except Exception:
            return False

    def test_connection(self, *, probe_only: bool = False) -> tuple:
        """Lightweight auth + access check for the Settings 'Test' button.
        Builds the Drive service (validates the credentials) and, when a folder
        is configured, fetches its metadata — this catches the most common silent
        failure: a service-account key that authenticates fine but was never
        granted access to the target folder. Returns (ok: bool, msg: str)."""
        try:
            svc = self._svc()
            if probe_only:
                # The launchpad checks authorization without creating a folder.
                svc.about().get(fields="user").execute()
                return True, "Connected"
            fid  = self._folder()   # resolves + creates the app-owned folder if needed
            meta = svc.files().get(fileId=fid, fields="id,name").execute()
            return True, f"✓ Connected — backing up to '{meta.get('name', fid)}'"
        except Exception as e:
            return False, f"✗ {e}"


# ---------------------------------------------------------------------------
# Box — OAuth 2.0 (no SDK, raw requests + local redirect server)
# ---------------------------------------------------------------------------

def _box_token_file(credentials_file: str) -> str:
    return credentials_file.replace(".json", "_box_token.json")


def get_box_token_status(credentials_file: str) -> str:
    """Return human-readable Box auth status."""
    if not credentials_file or not os.path.isfile(credentials_file):
        return ""
    token_file = _box_token_file(credentials_file)
    if not os.path.exists(token_file):
        return "Not authenticated — click Authenticate"
    try:
        import requests
        with open(credentials_file) as f:
            creds = json.load(f)
        tok = _read_token_dict(token_file)
        if not tok:
            return "Not authenticated — click Authenticate"
        # Try a lightweight API call to validate the token
        resp = requests.get(
            "https://api.box.com/2.0/users/me",
            headers={"Authorization": f"Bearer {tok['access_token']}"},
            timeout=8,
        )
        if resp.status_code == 200:
            name = resp.json().get("name", "")
            return f"✓ Authenticated{(' — ' + name) if name else ''}"
        if resp.status_code == 401:
            # Try refresh
            refreshed, msg = _box_refresh_token(credentials_file, tok)
            return "✓ Token refreshed" if refreshed else f"Token expired — re-authenticate"
        return f"Token status unknown ({resp.status_code})"
    except Exception as e:
        return f"Token error: {e}"


def _box_refresh_token(credentials_file: str, tok: dict) -> tuple:
    """Attempt to refresh a Box access token. Returns (ok, message)."""
    try:
        import requests
        with open(credentials_file) as f:
            creds = json.load(f)
        resp = requests.post("https://api.box.com/oauth2/token", data={
            "grant_type":    "refresh_token",
            "refresh_token": tok["refresh_token"],
            "client_id":     creds["client_id"],
            "client_secret": creds["client_secret"],
        }, timeout=15)
        resp.raise_for_status()
        new_tok = resp.json()
        _write_token(_box_token_file(credentials_file), json.dumps(new_tok))
        return True, "✓ Token refreshed"
    except Exception as e:
        return False, str(e)


def authenticate_box(credentials_file: str) -> tuple:
    """
    Run Box OAuth2 authorization code flow. Opens system browser with
    a local redirect server to capture the code.
    Returns (success: bool, message: str).
    """
    if not credentials_file or not os.path.isfile(credentials_file):
        return False, "Credentials file not found."
    try:
        import requests
        import socket
        import threading
        import webbrowser
        from http.server import BaseHTTPRequestHandler, HTTPServer
        from urllib.parse import parse_qs, urlparse

        with open(credentials_file) as f:
            creds = json.load(f)
        client_id     = creds.get("client_id", "")
        client_secret = creds.get("client_secret", "")
        if not client_id or not client_secret:
            return False, "credentials JSON must contain client_id and client_secret."

        # Find a free port
        s = socket.socket()
        s.bind(("", 0))
        port = s.getsockname()[1]
        s.close()

        redirect_uri = f"http://localhost:{port}"
        code_holder  = [None]
        error_holder = [None]

        class _Handler(BaseHTTPRequestHandler):
            def do_GET(self):
                params = parse_qs(urlparse(self.path).query)
                code_holder[0]  = params.get("code",  [None])[0]
                error_holder[0] = params.get("error", [None])[0]
                self.send_response(200)
                self.send_header("Content-Type", "text/html")
                self.end_headers()
                self.wfile.write(
                    b"<html><body style='font-family:sans-serif;padding:40px'>"
                    b"<h2>Authenticated! You can close this window.</h2>"
                    b"</body></html>"
                )
            def log_message(self, *args):
                pass

        server = HTTPServer(("localhost", port), _Handler)
        threading.Thread(target=server.handle_request, daemon=True).start()

        auth_url = (
            f"https://account.box.com/api/oauth2/authorize"
            f"?client_id={client_id}&redirect_uri={redirect_uri}&response_type=code"
        )
        webbrowser.open(auth_url)

        import time
        deadline = time.time() + 120
        while code_holder[0] is None and error_holder[0] is None and time.time() < deadline:
            time.sleep(0.2)

        if error_holder[0]:
            return False, f"Box auth error: {error_holder[0]}"
        if not code_holder[0]:
            return False, "Authentication timed out (2 min). Try again."

        # Exchange code for tokens
        resp = requests.post("https://api.box.com/oauth2/token", data={
            "grant_type":   "authorization_code",
            "code":         code_holder[0],
            "client_id":    client_id,
            "client_secret": client_secret,
            "redirect_uri": redirect_uri,
        }, timeout=15)
        resp.raise_for_status()
        tok = resp.json()
        _write_token(_box_token_file(credentials_file), json.dumps(tok))
        return True, "✓ Authenticated with Box."
    except Exception as e:
        return False, f"Authentication failed: {e}"


class BoxClient:
    API_BASE    = "https://api.box.com/2.0"
    UPLOAD_BASE = "https://upload.box.com/api/2.0"

    def __init__(self, credentials_file: str, folder_id: str = "0"):
        """folder_id: Box folder ID. '0' = root."""
        self.credentials_file = credentials_file
        self.folder_id        = folder_id or "0"

    def _headers(self) -> dict:
        token_file = _box_token_file(self.credentials_file)
        if not os.path.exists(token_file):
            raise RuntimeError(
                "Box not authenticated. Click 'Authenticate with Box' first."
            )
        tok = _read_token_dict(token_file)
        if not tok:
            raise RuntimeError(
                "Box token could not be read. If credential encryption is on, "
                "unlock SUYB first; otherwise re-authenticate with Box."
            )
        # Proactively refresh if we can (access tokens last 1 hour)
        try:
            import requests as _req
            r = _req.get(f"{self.API_BASE}/users/me",
                         headers={"Authorization": f"Bearer {tok['access_token']}"},
                         timeout=5)
            if r.status_code == 401:
                ok, _ = _box_refresh_token(self.credentials_file, tok)
                if ok:
                    tok = _read_token_dict(token_file)
        except Exception:
            pass
        return {"Authorization": f"Bearer {tok['access_token']}"}

    def list_files(self, name_filter: str = "") -> List[dict]:
        import requests
        url  = f"{self.API_BASE}/folders/{self.folder_id}/items"
        resp = requests.get(url, headers=self._headers(),
                            params={"limit": 1000, "fields": "id,name,size,modified_at"},
                            timeout=30)
        resp.raise_for_status()
        items = resp.json().get("entries", [])
        if name_filter:
            items = [i for i in items if name_filter in i.get("name", "")]
        return [
            {
                "id":           i["id"],
                "name":         i["name"],
                "size":         i.get("size", 0),
                "modifiedTime": i.get("modified_at", ""),
            }
            for i in items if i.get("type") == "file"
        ]

    def delete_file(self, file_id: str, file_name: str = "") -> None:
        """Disabled (SS-1413): SUYB is write-only in the cloud."""
        raise PermissionError("SUYB is write-only in the cloud — cloud deletion belongs to DRIVE BY.")

    def upload_file(
        self,
        local_path:  str,
        remote_name: str,
        on_progress: Optional[ProgressCallback] = None,
    ) -> str:
        """Upload a file to the configured Box folder. Returns item ID."""
        import requests

        file_size = os.path.getsize(local_path)
        url       = f"{self.UPLOAD_BASE}/files/content"
        with open(local_path, "rb") as f:
            resp = requests.post(
                url,
                headers=self._headers(),
                files={"file": (remote_name, f, "application/octet-stream")},
                data={"attributes": json.dumps({
                    "name": remote_name,
                    "parent": {"id": self.folder_id},
                })},
                timeout=600,
            )
        # 409 = file exists, use upload new version endpoint
        if resp.status_code == 409:
            existing_id = resp.json().get("context_info", {}).get(
                "conflicts", [{}]
            )[0].get("id", "")
            if existing_id:
                url = f"{self.UPLOAD_BASE}/files/{existing_id}/content"
                with open(local_path, "rb") as f:
                    resp = requests.post(
                        url,
                        headers=self._headers(),
                        files={"file": (remote_name, f, "application/octet-stream")},
                        data={"attributes": json.dumps({"name": remote_name})},
                        timeout=600,
                    )
        resp.raise_for_status()
        if on_progress:
            on_progress(file_size, file_size)
        entries = resp.json().get("entries", [{}])
        return entries[0].get("id", "") if entries else ""

    def download_file(
        self,
        file_id:     str,
        local_path:  str,
        on_progress: Optional[ProgressCallback] = None,
    ) -> None:
        """Download a Box file by ID to local_path."""
        import requests
        url  = f"{self.API_BASE}/files/{file_id}/content"
        resp = requests.get(url, headers=self._headers(), stream=True, timeout=60)
        resp.raise_for_status()
        total    = int(resp.headers.get("Content-Length", 0))
        received = 0
        os.makedirs(os.path.dirname(local_path) or ".", exist_ok=True)
        with open(local_path, "wb") as f:
            for chunk in resp.iter_content(CHUNK_SIZE):
                f.write(chunk)
                received += len(chunk)
                if on_progress:
                    on_progress(received, total)

    def upload_json(self, data: dict, remote_name: str) -> str:
        return _upload_json(self.upload_file, data, remote_name)

    def read_json(self, file_id: str) -> dict:
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "cloud-state.json")
            self.download_file(file_id, path)
            with open(path, encoding="utf-8") as source:
                return json.load(source)

    def verify_upload(self, file_id: str, local_path: str) -> bool:
        """Confirm the uploaded file on Box matches the local source by SIZE and
        SHA1 (Box stores a sha1 for every file).

        FAIL-CLOSED: any error, a size mismatch, or a missing remote sha1
        returns False — a Box backup is only reported good when the bytes are
        provably identical.
        """
        import requests
        try:
            resp = requests.get(
                f"{self.API_BASE}/files/{file_id}",
                headers=self._headers(),
                params={"fields": "size,sha1"},
                timeout=30,
            )
            resp.raise_for_status()
            meta = resp.json()
            if int(meta.get("size", -1)) != os.path.getsize(local_path):
                return False
            box_sha1 = (meta.get("sha1") or "").lower()
            if not box_sha1:
                return False
            return box_sha1 == _hash_file(local_path, "sha1")
        except Exception:
            return False


# ---------------------------------------------------------------------------
# Backblaze B2 — API key auth (no OAuth, no app registration)
# ---------------------------------------------------------------------------

def test_b2_connection(key_id: str, app_key: str, bucket_name: str) -> tuple:
    """
    Validate B2 credentials by calling b2_authorize_account.
    Returns (success: bool, message: str).
    """
    key_id     = (key_id or "").strip()
    app_key    = (app_key or "").strip()
    bucket_name = (bucket_name or "").strip()
    if not key_id or not app_key:
        return False, "Key ID and Application Key are required."
    try:
        import base64
        import requests
        token = base64.b64encode(f"{key_id}:{app_key}".encode()).decode()
        resp  = requests.get(
            "https://api.backblazeb2.com/b2api/v2/b2_authorize_account",
            headers={"Authorization": f"Basic {token}"},
            timeout=15,
        )
        if resp.status_code == 401:
            return False, "401 Unauthorized — check Key ID and Application Key."
        resp.raise_for_status()
        display = resp.json().get("accountId", key_id)
        return True, f"✓ Connected (account {display}, bucket: {bucket_name or 'not set'})"
    except Exception as e:
        return False, f"Connection failed: {e}"


class B2Client:
    AUTH_URL = "https://api.backblazeb2.com/b2api/v2/b2_authorize_account"

    def __init__(self, key_id: str, app_key: str, bucket_name: str, folder: str = ""):
        """
        key_id:      Backblaze Key ID  (from App Keys page)
        app_key:     Application Key   (from App Keys page)
        bucket_name: Name of the bucket (not the bucket ID)
        folder:      Optional path prefix within the bucket
        """
        self._key_id      = (key_id or "").strip()
        self._app_key     = (app_key or "").strip()
        self._bucket_name = (bucket_name or "").strip()
        self.folder       = folder.strip("/")
        self._auth_cache      = None
        self._bucket_id_cache = None

    def _auth(self) -> dict:
        if self._auth_cache:
            return self._auth_cache
        import base64
        import requests
        token = base64.b64encode(
            f"{self._key_id}:{self._app_key}".encode()
        ).decode()
        resp = requests.get(
            self.AUTH_URL,
            headers={"Authorization": f"Basic {token}"},
            timeout=15,
        )
        resp.raise_for_status()
        self._auth_cache = resp.json()
        return self._auth_cache

    def _bucket_id(self) -> str:
        if self._bucket_id_cache:
            return self._bucket_id_cache
        import requests
        auth = self._auth()
        resp = requests.post(
            f"{auth['apiUrl']}/b2api/v2/b2_list_buckets",
            headers={"Authorization": auth["authorizationToken"]},
            json={"accountId": auth["accountId"], "bucketName": self._bucket_name},
            timeout=15,
        )
        resp.raise_for_status()
        buckets = resp.json().get("buckets", [])
        if not buckets:
            raise RuntimeError(f"B2 bucket '{self._bucket_name}' not found.")
        self._bucket_id_cache = buckets[0]["bucketId"]
        return self._bucket_id_cache

    def list_files(self, name_filter: str = "") -> List[dict]:
        """List latest version of each file. Returns {id, name, size, sha1}."""
        import requests
        auth   = self._auth()
        prefix = (self.folder + "/") if self.folder else ""
        # b2_list_file_names returns at most 10,000 names per call. This used to
        # make ONE call, so a bucket over 10,000 files was silently cut short:
        # Manage showed a partial list and Cloud Sync treated the rest as missing.
        # Follow nextFileName until B2 says there is no more.
        files, start = [], None
        while True:
            body = {
                "bucketId":     self._bucket_id(),
                "prefix":       prefix,
                "maxFileCount": 10000,
            }
            if start:
                body["startFileName"] = start
            resp = requests.post(
                f"{auth['apiUrl']}/b2api/v2/b2_list_file_names",
                headers={"Authorization": auth["authorizationToken"]},
                json=body,
                timeout=30,
            )
            resp.raise_for_status()
            page = resp.json()
            files.extend(page.get("files", []))
            start = page.get("nextFileName")
            if not start:
                break
        result = []
        for f in files:
            name = f["fileName"]
            if prefix and name.startswith(prefix):
                name = name[len(prefix):]
            if "/" in name:                  # skip subfolders
                continue
            if not name:
                continue
            if name.startswith("_suyb_"):    # skip internal manifest files
                continue
            if name_filter and name_filter not in name:
                continue
            sha1 = f.get("contentSha1", "")
            if sha1 == "none":               # B2 returns "none" for unverified legacy uploads
                sha1 = ""
            result.append({
                "id":   f["fileId"],
                "name": name,
                "size": f.get("contentLength", 0),
                "sha1": sha1,
            })
        return result

    def upload_file(
        self,
        local_path:  str,
        remote_name: str,
        on_progress: Optional[ProgressCallback] = None,
    ) -> dict:
        """Upload a file to B2. Returns {"file_id": str, "sha1": str}.
        B2 verifies the SHA1 server-side on receipt — if they don't match
        B2 returns an error, so a successful upload is an implicit integrity check.
        """
        import hashlib
        import requests
        from urllib.parse import quote

        auth          = self._auth()
        file_name     = (self.folder + "/" + remote_name) if self.folder else remote_name
        file_name_enc = quote(file_name, safe="/")
        file_size     = os.path.getsize(local_path)

        # Compute SHA1 before upload — sent as header; B2 verifies on receipt
        sha1 = hashlib.sha1()
        with open(local_path, "rb") as f:
            for chunk in iter(lambda: f.read(CHUNK_SIZE), b""):
                sha1.update(chunk)
        sha1_hex = sha1.hexdigest()

        # Get upload URL
        up_resp = requests.post(
            f"{auth['apiUrl']}/b2api/v2/b2_get_upload_url",
            headers={"Authorization": auth["authorizationToken"]},
            json={"bucketId": self._bucket_id()},
            timeout=15,
        )
        up_resp.raise_for_status()
        up = up_resp.json()

        class _ProgressReader:
            def __init__(self_, fh):
                self_._fh   = fh
                self_._sent = 0
            def read(self_, n=-1):
                data = self_._fh.read(n)
                self_._sent += len(data)
                if on_progress:
                    on_progress(self_._sent, file_size)
                return data

        with open(local_path, "rb") as fh:
            resp = requests.post(
                up["uploadUrl"],
                headers={
                    "Authorization":     up["authorizationToken"],
                    "X-Bz-File-Name":    file_name_enc,
                    "Content-Type":      "application/octet-stream",
                    "Content-Length":    str(file_size),
                    "X-Bz-Content-Sha1": sha1_hex,
                },
                data=_ProgressReader(fh),
                timeout=600,
            )
        resp.raise_for_status()
        data = resp.json()
        # B2 echoes back the SHA1 it stored — should always match sha1_hex
        confirmed_sha1 = data.get("contentSha1", sha1_hex)
        if confirmed_sha1 == "none":
            confirmed_sha1 = sha1_hex
        return {"file_id": data.get("fileId", ""), "sha1": confirmed_sha1}

    def download_file(
        self,
        file_id:     str,
        local_path:  str,
        on_progress: Optional[ProgressCallback] = None,
    ) -> None:
        """Download a B2 file by ID to local_path."""
        import requests
        auth = self._auth()
        url  = f"{auth['downloadUrl']}/b2api/v2/b2_download_file_by_id?fileId={file_id}"
        resp = requests.get(
            url,
            headers={"Authorization": auth["authorizationToken"]},
            stream=True,
            timeout=60,
        )
        resp.raise_for_status()
        total    = int(resp.headers.get("Content-Length", 0))
        received = 0
        os.makedirs(os.path.dirname(local_path) or ".", exist_ok=True)
        with open(local_path, "wb") as f:
            for chunk in resp.iter_content(CHUNK_SIZE):
                f.write(chunk)
                received += len(chunk)
                if on_progress:
                    on_progress(received, total)

    def list_all_versions(self, name_filter: str = "") -> List[dict]:
        """Return ALL historical versions of every file in the bucket/folder.

        Each entry: {id, name, size, sha1, uploaded_ms}
        Only 'upload' actions are included (hides delete markers).
        SHA1 is "" if B2 stored "none" (legacy unverified upload).
        """
        import requests
        auth   = self._auth()
        prefix = (self.folder + "/") if self.folder else ""
        results = []
        start_file_name = None
        start_file_id   = None
        while True:
            payload: dict = {
                "bucketId":     self._bucket_id(),
                "prefix":       prefix,
                "maxFileCount": 1000,
            }
            if start_file_name:
                payload["startFileName"] = start_file_name
            if start_file_id:
                payload["startFileId"] = start_file_id
            resp = requests.post(
                f"{auth['apiUrl']}/b2api/v2/b2_list_file_versions",
                headers={"Authorization": auth["authorizationToken"]},
                json=payload,
                timeout=30,
            )
            resp.raise_for_status()
            data = resp.json()
            for f in data.get("files", []):
                if f.get("action") != "upload":
                    continue
                name = f["fileName"]
                if prefix and name.startswith(prefix):
                    name = name[len(prefix):]
                if "/" in name or not name:
                    continue
                if name.startswith("_suyb_"):    # skip internal files
                    continue
                if name_filter and name_filter not in name:
                    continue
                sha1 = f.get("contentSha1", "")
                if sha1 == "none":
                    sha1 = ""
                results.append({
                    "id":          f["fileId"],
                    "name":        name,
                    "size":        f.get("contentLength", 0),
                    "sha1":        sha1,
                    "uploaded_ms": f.get("uploadTimestamp", 0),
                })
            next_name = data.get("nextFileName")
            next_id   = data.get("nextFileId")
            if not next_name:
                break
            start_file_name = next_name
            start_file_id   = next_id
        return results

    def upload_manifest(self, local_path: str, remote_name: str) -> None:
        """Upload a file to the bucket ROOT (no folder prefix). Used for manifest files."""
        import hashlib
        import requests
        from urllib.parse import quote

        auth      = self._auth()
        file_size = os.path.getsize(local_path)

        sha1 = hashlib.sha1()
        with open(local_path, "rb") as f:
            for chunk in iter(lambda: f.read(CHUNK_SIZE), b""):
                sha1.update(chunk)
        sha1_hex = sha1.hexdigest()

        up_resp = requests.post(
            f"{auth['apiUrl']}/b2api/v2/b2_get_upload_url",
            headers={"Authorization": auth["authorizationToken"]},
            json={"bucketId": self._bucket_id()},
            timeout=15,
        )
        up_resp.raise_for_status()
        up = up_resp.json()

        with open(local_path, "rb") as fh:
            resp = requests.post(
                up["uploadUrl"],
                headers={
                    "Authorization":     up["authorizationToken"],
                    "X-Bz-File-Name":    quote(remote_name, safe="/"),
                    "Content-Type":      "application/json",
                    "Content-Length":    str(file_size),
                    "X-Bz-Content-Sha1": sha1_hex,
                },
                data=fh,
                timeout=60,
            )
        resp.raise_for_status()

    def download_manifest(self, remote_name: str, local_path: str) -> None:
        """Download a file from the bucket ROOT by name. Used for manifest files."""
        import requests
        auth = self._auth()
        url  = f"{auth['downloadUrl']}/file/{self._bucket_name}/{remote_name}"
        resp = requests.get(
            url,
            headers={"Authorization": auth["authorizationToken"]},
            timeout=30,
        )
        resp.raise_for_status()
        os.makedirs(os.path.dirname(local_path) or ".", exist_ok=True)
        with open(local_path, "wb") as f:
            f.write(resp.content)

    def delete_file(self, file_id: str, file_name: str = "") -> None:
        """Disabled (SS-1413): SUYB is write-only in the cloud."""
        raise PermissionError("SUYB is write-only in the cloud — cloud deletion belongs to DRIVE BY.")

    def delete_file_version(self, file_id: str, file_name: str) -> None:
        """Disabled (SS-1413): SUYB is write-only in the cloud."""
        raise PermissionError("SUYB is write-only in the cloud — cloud deletion belongs to DRIVE BY.")

# ---------------------------------------------------------------------------
# Factory
# ---------------------------------------------------------------------------

def backup_destination(profile: dict, global_cloud: Optional[dict] = None) -> tuple:
    """Resolve the provider, credential path and folder used by a backup."""
    defaults = global_cloud or {}
    default_provider = str(defaults.get("cloud_provider") or "").strip().lower()
    provider = str(profile.get("cloud_provider") or default_provider or "none").strip().lower()
    if default_provider and default_provider != provider:
        defaults = {}
    return (
        provider,
        profile.get("cloud_credentials_file") or defaults.get("cloud_credentials_file") or "",
        profile.get("cloud_folder_id") or defaults.get("cloud_folder_id") or "",
    )


def backup_destinations(profile: dict, global_cloud: Optional[dict] = None) -> list:
    """Return the enabled backup destinations, primary first."""
    primary = backup_destination(profile, global_cloud)
    secondary = (
        str(profile.get("secondary_cloud_provider") or "none").strip().lower(),
        profile.get("secondary_cloud_credentials_file") or "",
        profile.get("secondary_cloud_folder_id") or "",
    )
    return [destination for destination in (primary, secondary)
            if destination[0] not in ("", "none", "local", "disabled")]


def backup_provider_label(provider: str) -> str:
    return {"google_drive": "Google Drive", "box": "Box",
            "backblaze_b2": "Backblaze B2", "b2": "Backblaze B2"}.get(
                provider, "Unsupported provider")


def check_backup_destination(destination: tuple) -> tuple:
    """Return a short status and whether an interactive run should warn."""
    provider, credentials, folder = destination
    if provider in ("", "none", "local", "disabled"):
        return "Cloud · None configured", False
    if provider in ("backblaze_b2", "b2"):
        return "Backblaze B2 · Cloud Sync only", True
    if provider == "google_drive":
        if not credentials:
            return "Google Drive · Not connected", True
        ok, _ = DriveClient(credentials, folder).test_connection(probe_only=True)
        if ok:
            return "Google Drive · Connected", False
        return "Google Drive · Not connected or expired", True
    if provider == "box":
        if not credentials:
            return "Box · Not connected", True
        try:
            BoxClient(credentials, folder).list_files()
        except Exception:
            return "Box · Not connected or expired", True
        return "Box · Connected", False
    return "Cloud · Destination unsupported", True


def get_cloud_client(profile: dict, global_cloud: Optional[dict] = None, *, provider: str = ""):
    """Return a cloud client for a backup profile's configured provider, falling
    back to the global cloud config (profile settings win, global fills the gaps).
    Returns None when no usable cloud is configured (local/FTP-only profiles).
    Resolution mirrors backup_engine's own provider/creds derivation."""
    destination = backup_destination(profile, global_cloud)
    if provider:
        destination = next((item for item in backup_destinations(profile, global_cloud)
                            if item[0] == provider), ("none", "", ""))
    provider, creds, folder = destination
    if provider == "google_drive" and creds:
        return DriveClient(creds, folder)
    if provider == "box" and creds:
        return BoxClient(creds, folder)
    # B2 is only used in cloud sync jobs, not backup profiles.
    # Sync jobs call B2Client(key_id, app_key, bucket_name) directly.
    return None
# ===== SNAPSMACK EOF =====
