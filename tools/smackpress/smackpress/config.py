# SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
"""
SmackPress — config.py
Persistent configuration via SQLite.  All user-facing settings (WordPress
credentials, SnapSmack API key, AI provider, etc.) live here.

# ===== SNAPSMACK EOF =====
"""

import sqlite3
import os
import sys
import json
from pathlib import Path

_SHARED_DIR = Path(__file__).resolve().parents[2] / "_shared"
if _SHARED_DIR.is_dir() and str(_SHARED_DIR) not in sys.path:
    sys.path.insert(0, str(_SHARED_DIR))
try:
    import snap_connections
except Exception:
    snap_connections = None


# --- Secret-at-rest hardening -------------------------------------------------
# The WordPress app password, SnapSmack API key, and AI key are live credentials.
# When an OS keychain is available (Windows Credential Manager / macOS Keychain /
# Linux Secret Service) they are stored there instead of in plaintext inside
# smackpress.db. With no keychain backend we fall back to the DB so the tool keeps
# working — see README for why you shouldn't then share/sync smackpress.db.
_SECRET_KEYS = frozenset({"wp_app_password", "snap_api_key", "ai_api_key"})
_KR_SERVICE = "SmackPress"

try:
    import keyring as _keyring
except Exception:
    _keyring = None


def _keyring_ok() -> bool:
    if _keyring is None:
        return False
    try:
        backend = _keyring.get_keyring()
        # keyring.backends.fail.Keyring is the "no usable backend" sentinel.
        return backend is not None and "fail" not in type(backend).__module__.lower()
    except Exception:
        return False


def _app_dir() -> Path:
    """Portable: state rides next to the .exe when frozen, else next to app.py."""
    if getattr(sys, "frozen", False):
        return Path(sys.executable).resolve().parent
    return Path(__file__).resolve().parent.parent


DB_DIR  = _app_dir()
DB_PATH = DB_DIR / "smackpress.db"

_SCHEMA = """
CREATE TABLE IF NOT EXISTS config (
    key   TEXT PRIMARY KEY,
    value TEXT NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS posts (
    wp_id           INTEGER PRIMARY KEY,
    wp_slug         TEXT,
    wp_title        TEXT,
    wp_date         TEXT,
    wp_status       TEXT    DEFAULT 'publish',
    snap_post_id    INTEGER DEFAULT NULL,
    snap_url        TEXT    DEFAULT NULL,
    migrated_at     TEXT    DEFAULT NULL,
    hidden_at       TEXT    DEFAULT NULL,
    notes           TEXT    DEFAULT '',
    wp_type         TEXT    DEFAULT 'post'
);

CREATE INDEX IF NOT EXISTS idx_posts_status ON posts(wp_status);

-- A WordPress number means one post on one blog only. `posts` above is from
-- before the blog was recorded; it is read, and never rewritten into this one.
CREATE TABLE IF NOT EXISTS site_posts (
    wp_site         TEXT    NOT NULL,
    wp_id           INTEGER NOT NULL,
    wp_slug         TEXT,
    wp_title        TEXT,
    wp_date         TEXT,
    wp_status       TEXT    DEFAULT 'publish',
    snap_post_id    INTEGER DEFAULT NULL,
    snap_url        TEXT    DEFAULT NULL,
    migrated_at     TEXT    DEFAULT NULL,
    hidden_at       TEXT    DEFAULT NULL,
    notes           TEXT    DEFAULT '',
    wp_type         TEXT    DEFAULT 'post',
    from_old        INTEGER DEFAULT 0,  -- 1: copied from `posts`, so its blog is a guess
    PRIMARY KEY (wp_site, wp_id)
);

CREATE TABLE IF NOT EXISTS migration_profiles (
    source_url   TEXT PRIMARY KEY,
    profile_json TEXT NOT NULL DEFAULT '{}',
    analyzed_at  TEXT DEFAULT NULL
);
"""

_DEFAULTS = {
    "wp_url":           "",
    "wp_user":          "",
    "wp_app_password":  "",
    "snap_url":         "",
    "snap_api_key":     "",
    "ai_provider":      "none",   # none | gemini | openai | anthropic | deepseek | kimi
    "ai_model":         "",
    "ai_api_key":       "",
    "ai_system_prompt": (
        "You are helping migrate WordPress blog posts to SnapSmack. "
        "Given the original post, rewrite it for a photography-focused audience. "
        "Preserve the author's voice. Output clean prose paragraphs separated by "
        "blank lines. Do not add markdown headers or bullet points."
    ),
    "last_wp_page":     "1",
    "last_wp_status":   "publish",
    "caption_from_filename": "1",
    "window_width":     "1400",
    "window_height":    "900",
}


def _conn() -> sqlite3.Connection:
    DB_DIR.mkdir(parents=True, exist_ok=True)
    con = sqlite3.connect(DB_PATH)
    con.row_factory = sqlite3.Row
    con.executescript(_SCHEMA)
    # Migrate DBs created before pages support (adds wp_type if absent).
    try:
        con.execute("ALTER TABLE posts ADD COLUMN wp_type TEXT DEFAULT 'post'")
    except sqlite3.OperationalError:
        pass  # column already exists
    con.commit()
    # Seed defaults for any missing keys
    for k, v in _DEFAULTS.items():
        con.execute(
            "INSERT OR IGNORE INTO config (key, value) VALUES (?, ?)", (k, v)
        )
    con.commit()
    return con


# SS-1088: secrets that exist but could not be opened on the last read. A
# locked vault used to hand back the sealed text itself, the settings pane put
# that in the password field, and Save sealed it a second time: the stored
# password became the sealed text. Now an unreadable secret reads as '' and
# set() will not replace it with ''.
_UNREADABLE: set = set()


def unreadable() -> frozenset:
    """Secret keys that are stored but could not be opened on the last read."""
    return frozenset(_UNREADABLE)   # this module defines its own set()


def get(key: str) -> str:
    if key in _SESSION_ONLY:
        return _SESSION_ONLY[key]
    keychain_failed = False
    if key in _SECRET_KEYS and _keyring_ok():
        try:
            v = _keyring.get_password(_KR_SERVICE, key)
            if v is not None:
                _UNREADABLE.discard(key)
                return v
        except Exception:
            # The keychain could not be asked. Fall back to the database copy as
            # before (an install that predates the keychain may still hold a
            # usable sealed value there), but the keychain's own value is now
            # unknown, so a later save with '' must not replace it (Codex 20647).
            keychain_failed = True
    with _conn() as con:
        row = con.execute("SELECT value FROM config WHERE key=?", (key,)).fetchone()
    if not row:
        if keychain_failed:
            _UNREADABLE.add(key)
            return ''
        return _DEFAULTS.get(key, "")
    if key in _SECRET_KEYS and keychain_failed:
        value = _open_db_secret(str(row["value"]))
        _UNREADABLE.add(key)          # usable or not, the keychain value is unknown
        return value
    if key in _SECRET_KEYS:
        # Vault-sealed (enc1:) since 2026-09-21; an older plaintext row still reads
        # and is re-sealed on the next set(). Never written as plaintext again.
        stored = str(row["value"])
        if not stored.startswith("enc1:"):
            _UNREADABLE.discard(key)
            return stored
        try:
            import snap_creds
            opened = snap_creds.open_local(stored)
        except Exception:
            # Never the sealed text: it would be shown, saved and sealed again.
            _UNREADABLE.add(key)
            return ''
        _UNREADABLE.discard(key)
        return opened
    return row["value"]


def _open_db_secret(stored: str) -> str:
    """A database copy of a secret as text, or '' -- never the sealed text."""
    if not stored.startswith("enc1:"):
        return stored
    try:
        import snap_creds
        return snap_creds.open_local(stored)
    except Exception:
        return ''


def set(key: str, value: str) -> None:
    value = str(value)
    if key in _SECRET_KEYS:
        if value.startswith("enc1:"):
            # Already sealed text is never a password; sealing it again would
            # replace the real secret with this text.
            return
        if not value and key in _UNREADABLE:
            # The stored secret could not be read, so '' here means "unknown",
            # not "clear it". Keep what is stored.
            return
    if key in _SECRET_KEYS and _keyring_ok():
        try:
            _keyring.set_password(_KR_SERVICE, key, value)
            # Clear any plaintext copy an older version left in the DB.
            with _conn() as con:
                con.execute(
                    "INSERT INTO config (key, value) VALUES (?, '') "
                    "ON CONFLICT(key) DO UPDATE SET value=''",
                    (key,),
                )
                con.commit()
            return
        except Exception:
            pass  # fall through to DB storage
    if key in _SECRET_KEYS and value:
        # No keychain: the shared vault seals it (SECAUDIT 054 — vault mandatory
        # for keys). If the vault cannot seal, the secret is NOT written; it works
        # for this session only and the caller's status line says so.
        try:
            import snap_creds
            value = snap_creds.seal_local(value)
        except Exception as e:  # noqa: BLE001
            _SESSION_ONLY[key] = str(value)
            raise VaultRequired(str(e)) from e
    with _conn() as con:
        con.execute(
            "INSERT INTO config (key, value) VALUES (?, ?) "
            "ON CONFLICT(key) DO UPDATE SET value=excluded.value",
            (key, value),
        )
        con.commit()


_SESSION_ONLY: dict = {}


class VaultRequired(RuntimeError):
    """A secret could not be sealed; it is held for this session only."""


def get_all() -> dict:
    with _conn() as con:
        rows = con.execute("SELECT key, value FROM config").fetchall()
        out = {r["key"]: r["value"] for r in rows}
    # Overlay keychain-held secrets (DB copies are blanked when the keychain is used).
    # Secrets go through get(), so a sealed or unreadable one is never handed out as text.
    for k in _SECRET_KEYS:
        out[k] = get(k)
    if snap_connections:
        shared = snap_connections.resolve(out.get("snap_url", ""), "smackpress")
        if shared and shared.get("api_key"):
            out["snap_url"] = shared["site_url"]
            out["snap_api_key"] = shared["api_key"]
    return out


def get_db() -> sqlite3.Connection:
    """Return an open connection for callers that need direct DB access."""
    return _conn()


def _source_key(source_url: str) -> str:
    return str(source_url or "").strip().lower().rstrip("/")


def get_migration_profile(source_url: str) -> dict:
    """Return the saved interpretation rules for one source site.

    Profiles describe source conventions only. Their output is still written
    into SnapSmack's ordinary post/page fields; neither core nor a skin reads
    this local migration database.
    """
    key = _source_key(source_url)
    if not key:
        return {}
    with _conn() as con:
        row = con.execute(
            "SELECT profile_json FROM migration_profiles WHERE source_url=?", (key,)
        ).fetchone()
    if not row:
        return {}
    try:
        value = json.loads(row["profile_json"] or "{}")
    except (TypeError, ValueError):
        return {}
    return value if isinstance(value, dict) else {}


def save_migration_profile(source_url: str, profile: dict, analyzed_at: str = "") -> None:
    """Persist confirmed AI/manual source rules without site-specific code."""
    key = _source_key(source_url)
    if not key:
        raise ValueError("source_url is required")
    payload = json.dumps(dict(profile or {}), ensure_ascii=False, sort_keys=True)
    with _conn() as con:
        con.execute(
            "INSERT INTO migration_profiles(source_url,profile_json,analyzed_at) VALUES(?,?,NULLIF(?,'')) "
            "ON CONFLICT(source_url) DO UPDATE SET profile_json=excluded.profile_json, "
            "analyzed_at=excluded.analyzed_at",
            (key, payload, str(analyzed_at or "")),
        )
        con.commit()

# ===== SNAPSMACK EOF =====
