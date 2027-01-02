"""
SNAPSMACK — snap_home.py  (shared on-disk layout for the desktop tool family)

The single directory contract every SnapSmack tool shares. One root — default
C:\\snapsmack, overridable with the SNAPSMACK_HOME env var — under which:

    <tool>/                  each tool INSTALLS here (e.g. C:\\snapsmack\\sybu). The
                             .exe and its bundled assets live here.
    shared_library/
        auth/                ONE shared credential vault (snap_vault) — configure
                             the hub key / Gemini key / Drive creds ONCE, every
                             tool reads them here instead of each being set up.
        <site>/db/           SQLite content mirror (manifest + post/asset rows)
        <site>/thumbs/       downloaded thumbs, shared so tools don't re-fetch
    config_files/
        <tool>/              each tool's own config (config.ini etc.), moved off
                             next-to-exe into one shared, backed-up-together place.
    logs/
        <tool>_<logname>_YYYY-MM-DD-HH-MM.log    per-run log files, all in one place.
    <app>/out/               per-tool FINISHED output (e.g. coldsnap/out)

LAYOUT HISTORY. Tools used to keep config.ini next to their exe (SUYB was a
portable thumb-drive tool that NEVER wrote to fixed locations). As of the
C:\\snapsmack consolidation that is retired family-wide: config + logs live under
the shared root. On first run each tool MIGRATES its old next-to-exe config into
config_files/ via adopt_legacy() so nobody loses their settings. Shared data +
credentials already lived here; this extends the contract to config and logs.

<site> folders are derived from a site URL/hostname. A hostname is data, and data
is untrusted: a crafted value like '..\\..\\Windows' must never escape the root.
site_dir() therefore routes every site segment through snap_paths.contained_local_path,
the same containment SUYB has shipped since the recovery-kit work.

Usage:
    import snap_home
    auth = snap_home.auth_dir()                 # C:\\snapsmack\\shared_library\\auth
    db   = snap_home.site_db_dir(site_url)      # …\\shared_library\\<site>\\db
    out  = snap_home.app_out_dir('coldsnap')    # C:\\snapsmack\\coldsnap\\out

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""

from hashlib import sha256
import os
import re
import shutil
import sys
from urllib.parse import quote, urlsplit

# snap_paths is a sibling in tools/_shared/. Tools put _shared on sys.path before
# importing snap_home, so this plain import resolves the same way snap_stepup does.
from snap_paths import contained_local_path


_DEFAULT_ROOT = r"C:\snapsmack"


def _is_test_process() -> bool:
    if getattr(sys, "frozen", False):
        return False
    if os.environ.get("SNAPSMACK_ALLOW_REAL_HOME_IN_TESTS") == "1":
        return False
    return bool(
        os.environ.get("PYTEST_CURRENT_TEST")
        or "pytest" in sys.modules
        or "_pytest" in sys.modules
    )


# ── Root ─────────────────────────────────────────────────────────────────────
def home() -> str:
    """The SnapSmack root. SNAPSMACK_HOME overrides the C:\\snapsmack default so
    tests (and non-Windows dev) can point it at a scratch dir. Refuses to touch
    the real C:\\snapsmack profile when running inside a test runner."""
    raw = (os.environ.get("SNAPSMACK_HOME") or "").strip()
    resolved = os.path.abspath(raw or _DEFAULT_ROOT)
    if _is_test_process() and os.path.normcase(resolved) == os.path.normcase(os.path.abspath(_DEFAULT_ROOT)):
        raise RuntimeError(
            f"Refusing to access real profile path {_DEFAULT_ROOT!r} during tests. "
            "Set SNAPSMACK_HOME to a temporary directory before calling snap_home."
        )
    return resolved


def _ensure(path: str) -> str:
    os.makedirs(path, exist_ok=True)
    return path


# ── Shared library ───────────────────────────────────────────────────────────
def shared_library() -> str:
    """…/shared_library — the tool-agnostic store (created on first use)."""
    return _ensure(os.path.join(home(), "shared_library"))


def auth_dir() -> str:
    """…/shared_library/auth — the ONE shared credential vault location."""
    return _ensure(os.path.join(shared_library(), "auth"))


def profiles_dir() -> str:
    """…/shared_library/profiles — the ONE cross-tool connection-profile store.

    One JSON file per site, named by site_key(), so every tool computes the same
    filename for the same blog and therefore sees what another tool saved. Set a
    blog up in one tool; the rest find it. See snap_profiles.py for the format."""
    return _ensure(os.path.join(shared_library(), "profiles"))


def prompts_dir() -> str:
    """…/shared_library/prompts — the ONE cross-tool Gemini prompt-preset store.

    A single gemini_prompts.json of user-saved presets, shared so a prompt written
    in SYBU shows up in COLD SNAP and survives a tool reinstall (the old per-tool
    config_files/<tool>/gemini_prompts.json was lost when an install moved). See
    snap_prompts.py for the format."""
    return _ensure(os.path.join(shared_library(), "prompts"))


# ── Per-site ─────────────────────────────────────────────────────────────────
def legacy_site_key(site: str) -> str:
    """Return the hostname-only name used before folder sites were supported."""
    raw = (site or "").strip()
    if not raw:
        raise ValueError("site is empty")
    parsed = urlsplit(raw if "://" in raw else "https://" + raw)
    host = (parsed.hostname or raw).lower()
    key = re.sub(r"[^a-z0-9.-]", "-", host).strip(".-")
    key = re.sub(r"-{2,}", "-", key)
    if not key:
        raise ValueError("site has no usable host")
    return key


def site_key(site: str) -> str:
    """Keep legacy root names, but give each folder and nondefault port its own key."""
    raw = (site or "").strip()
    if re.fullmatch(r"[a-z0-9.-]+--[0-9a-f]{64}", raw):
        return raw  # Library and draft callers also pass already computed keys.
    host_key = legacy_site_key(raw)
    host, port, path = _site_address_parts(raw)
    if not path and port is None:
        return host_key
    authority = host if port is None else f"{host}:{port}"
    digest = sha256((authority + path).encode("utf-8")).hexdigest()
    return f"{host_key[:120]}--{digest}"


def site_address(site: str) -> str:
    """Return the host, any nondefault port, and the case-sensitive install path."""
    host, port, path = _site_address_parts((site or "").strip())
    authority = host if port is None else f"{host}:{port}"
    return authority + (path or "/")


def exact_site(site: str) -> str:
    """The scheme and exact address, for telling one destination from another.

    http and https on their usual ports can be two different sites. Text that is
    not an address yet is returned as typed.
    """
    raw = str(site or "").strip()
    try:
        scheme = raw.split("://", 1)[0].lower() if "://" in raw else "https"
        return f"{scheme}://{site_address(raw)}"
    except ValueError:
        return raw


def site_name(site: str, fallback: str = "your site") -> str:
    """How a question names a site: the domain, plus the folder when it has one."""
    raw = str(site or "").strip()
    if not raw:
        return fallback
    try:
        host = urlsplit(raw if "://" in raw else "https://" + raw).netloc
        return host + _site_address_parts(raw)[2]
    except ValueError:
        return raw


def _site_address_parts(raw: str) -> tuple[str, int | None, str]:
    parsed = urlsplit(raw if "://" in raw else "https://" + raw)
    host = (parsed.hostname or "").rstrip(".")
    if not host:
        raise ValueError("site has no usable host")
    authority = f"[{host}]" if ":" in host else host

    def normalize_escape(match):
        decoded = chr(int(match[0][1:], 16))
        return decoded if re.fullmatch(r"[a-zA-Z0-9._~-]", decoded) else match[0].upper()

    path = quote(parsed.path, safe="/%:@!$&'()*+,;=-._~")
    path = re.sub(r"%[0-9a-fA-F]{2}", normalize_escape, path).rstrip("/")
    if path.rsplit("/", 1)[-1].lower().endswith(".php"):
        path = path.rpartition("/")[0]
    default_port = 80 if parsed.scheme.lower() == "http" else 443
    port = parsed.port
    return authority, None if port == default_port else port, path


def site_dir(site: str) -> str:
    """…/shared_library/<site> — contained under the library root (never escapes)."""
    lib = shared_library()
    # contained_local_path validates the segment and blocks traversal/absolute paths.
    return _ensure(contained_local_path(lib, site_key(site)))


def site_db_dir(site: str) -> str:
    """…/shared_library/<site>/db — the SQLite content mirror lives here."""
    return _ensure(os.path.join(site_dir(site), "db"))


def site_thumbs_dir(site: str) -> str:
    """…/shared_library/<site>/thumbs — downloaded thumbs, shared across tools."""
    return _ensure(os.path.join(site_dir(site), "thumbs"))


def site_media_dir(site: str) -> str:
    """…/shared_library/<site>/media — ORIGINAL/full media a tool posted, kept so
    other tools compose offline. Sibling of thumbs/; files are named by asset id."""
    return _ensure(os.path.join(site_dir(site), "media"))


# ── Per-app output ───────────────────────────────────────────────────────────
def app_out_dir(app_name: str) -> str:
    """C:\\snapsmack\\<app>\\out — a tool's finished output. <app> is a fixed,
    code-supplied name (e.g. 'coldsnap'), but contain it anyway for consistency."""
    name = re.sub(r"[^A-Za-z0-9_.-]", "-", (app_name or "").strip()).strip(".-")
    if not name:
        raise ValueError(f"app_name yields no usable folder name: {app_name!r}")
    return _ensure(os.path.join(contained_local_path(home(), name), "out"))


# ── Tool name → safe folder segment ──────────────────────────────────────────
def _tool_key(tool: str) -> str:
    """Normalise a tool name to a safe, lowercase single folder segment.
    'COLDSNAP' -> 'coldsnap'. Raises on input that yields nothing usable."""
    name = re.sub(r"[^A-Za-z0-9_.-]", "-", (tool or "").strip()).strip(".-").lower()
    name = re.sub(r"-{2,}", "-", name)
    if not name:
        raise ValueError(f"tool yields no usable folder name: {tool!r}")
    return name


# ── Install dir (where a tool's exe lives) ───────────────────────────────────
def install_dir(tool: str) -> str:
    """C:\\snapsmack\\<tool> — where a tool installs (exe + bundled assets)."""
    return _ensure(contained_local_path(home(), _tool_key(tool)))


# ── Config files (shared config location) ────────────────────────────────────
def config_dir(tool: str = None) -> str:
    """C:\\snapsmack\\config_files[\\<tool>] — configs moved off next-to-exe. With no
    tool, the parent bucket; with a tool, that tool's own contained subfolder."""
    base = _ensure(os.path.join(home(), "config_files"))
    if tool is None:
        return base
    return _ensure(contained_local_path(base, _tool_key(tool)))


def config_path(tool: str, name: str = "config.ini") -> str:
    """Full path to one of a tool's config files under config_files/<tool>/.
    `name` is code-supplied but contained anyway."""
    return contained_local_path(config_dir(tool), name)


# ── Logs (shared, one file per run) ──────────────────────────────────────────
def logs_dir() -> str:
    """C:\\snapsmack\\logs — every tool's run logs in one place."""
    return _ensure(os.path.join(home(), "logs"))


def log_path(tool: str, logname: str = "run", when=None) -> str:
    """C:\\snapsmack\\logs\\<tool>_<logname>_YYYY-MM-DD-HH-MM.log for this run.
    Pass `when` (a datetime) in tests for a deterministic name; defaults to now."""
    from datetime import datetime
    stamp = (when or datetime.now()).strftime("%Y-%m-%d-%H-%M")
    seg = re.sub(r"[^A-Za-z0-9_.-]", "-", (logname or "run").strip()).strip(".-").lower() or "run"
    return os.path.join(logs_dir(), f"{_tool_key(tool)}_{seg}_{stamp}.log")


# ── First-run migration ──────────────────────────────────────────────────────
def adopt_legacy(old_path: str, new_path: str) -> bool:
    """Migrate a legacy next-to-exe file into the new shared location: if `new_path`
    does not yet exist but `old_path` does, copy old -> new (preserving the old file
    so a downgrade still finds it). Returns True iff a copy happened. Never raises."""
    try:
        if old_path and os.path.isfile(old_path) and not os.path.exists(new_path):
            os.makedirs(os.path.dirname(new_path), exist_ok=True)
            shutil.copy2(old_path, new_path)
            return True
    except Exception:
        pass
    return False


def adopt_legacy_tree(old_dir: str, new_dir: str) -> bool:
    """Directory form of adopt_legacy: if `new_dir` does not yet exist (or is empty)
    but `old_dir` exists with contents, copy the whole tree old -> new, preserving the
    old dir. Returns True iff a copy happened. Never raises."""
    try:
        if not old_dir or not os.path.isdir(old_dir):
            return False
        if not os.listdir(old_dir):
            return False
        if os.path.isdir(new_dir) and os.listdir(new_dir):
            return False  # new location already populated — don't clobber
        shutil.copytree(old_dir, new_dir, dirs_exist_ok=True)
        return True
    except Exception:
        pass
    return False
# ===== SNAPSMACK EOF =====
