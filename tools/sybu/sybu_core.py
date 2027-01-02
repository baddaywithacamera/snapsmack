"""
Smack Your Batch Up — sybu_core.py

Headless engine for the Linux Chrome/Blink port. This holds ALL of SYBU's real
work — connect, scan, load a manifest, Gemini enrich, post (solo + gram), audit,
repair (rename / re-enrich / backfill), advanced visual match, and site profiles —
factored out of the tkinter window in main.py so the web port (linux/app.py) can
call it with no tkinter, no widgets, no threads owned by Tk.

It REUSES the tool's proven modules unchanged:
    config (cfg_module)  poster  gemini  drive  manifest_parser  profile_manager
    recovery  matcher  snap_stepup
Nothing here re-implements a network / file / Gemini / Drive call — it wires the
same functions the desktop app called, keeping the shared-library contract
(config.py / profile_manager.py already route creds/config/profiles/prompts
through snap_home / snap_creds / snap_profiles / snap_prompts).

State model
    The tkinter App kept live state inside widgets (the queue rows, the connected
    client, the drive service). The web page is stateless between calls, so that
    state lives here in one module-level Engine singleton. The page reads/writes it
    through the blink.call handlers in app.py.

Long jobs
    Enrich / post / audit / rename / re-enrich / match / drive-auth run in a
    background thread and stream per-item events into an Op record. The page polls
    op_poll(key, seen) and applies the new events to the table — the same shape the
    desktop app's _msg_queue / _poll_queue loop used.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""

import base64
import io
import os
import re
import sys
import threading
import time
from dataclasses import asdict

import schedule_plan
from typing import Dict, List, Optional

# The tool's own modules live one directory up (tools/sybu). app.py puts that on
# sys.path; guard here too so sybu_core is importable on its own for tests.
_TOOL_ROOT = os.path.dirname(os.path.abspath(__file__))
if _TOOL_ROOT not in sys.path:
    sys.path.insert(0, _TOOL_ROOT)
_SHARED = os.path.join(_TOOL_ROOT, "..", "_shared")
if os.path.isdir(_SHARED) and os.path.abspath(_SHARED) not in sys.path:
    sys.path.insert(0, os.path.abspath(_SHARED))

import config as cfg_module
import manifest_parser
import poster as poster_module
import profile_manager
import recovery as recovery_module
from manifest_parser import ManifestEntry
from poster import SnapSmackClient, WrongSiteModeError

# gemini / drive / matcher pull heavy optional deps (google-generativeai, the
# Google API client, opencv). Import them lazily so the app still opens and the
# POST tab works even when those libraries are absent — exactly what the desktop
# tool does via gemini_module.is_available().
gemini_module = None
drive_module = None


def _gemini():
    global gemini_module
    if gemini_module is None:
        import gemini as _g
        gemini_module = _g
    return gemini_module


def _drive():
    global drive_module
    if drive_module is None:
        import drive as _d
        drive_module = _d
    return drive_module


# Shared transport guard — same warn-and-confirm the desktop app uses so a Bearer
# API key is never sent over plain http:// without an explicit OK.
try:
    from snap_stepup import insecure_transport_reason
except Exception:                      # helper absent from an old build
    def insecure_transport_reason(base_url):
        u = str(base_url).strip().lower()
        if u.startswith('https://'):
            return ''
        for host in ('http://localhost', 'http://127.', 'http://[::1]'):
            if u.startswith(host):
                return ''
        return ('This site URL is not https://, so your API key would be sent '
                'across the network in the clear.')


IMAGE_EXTS = {'.jpg', '.jpeg', '.png', '.webp'}

# Orientation: the queue stores the API value; the UI shows the friendly label.
ORIENT_DISPLAY_TO_API = {
    'auto': 'auto', 'landscape': '0', 'portrait': '1', 'square': '2',
    '0': '0', '1': '1', '2': '2', '': 'auto',
}
ORIENT_API_TO_DISPLAY = {'auto': 'Auto', '0': 'Landscape', '1': 'Portrait', '2': 'Square'}


def _orient_to_api(value: str) -> str:
    return ORIENT_DISPLAY_TO_API.get((value or 'auto').strip().lower(), 'auto')


def merge_additional_hashtags(existing: str, additional: str) -> str:
    """Append temporary batch hashtags without duplicating existing tags."""
    return manifest_parser.normalize_tags(f"{existing or ''} {additional or ''}")


# ---------------------------------------------------------------------------
# Background op record — one active long job per key
# ---------------------------------------------------------------------------

class Op:
    """One background job. Events are appended as work progresses; the page polls
    for the slice it hasn't seen yet, so a batch shows row-by-row like the
    desktop tool's progress loop."""

    def __init__(self, key: str):
        self.key = key
        self.running = True
        self.error = ''
        self.result = None
        self.events: List[dict] = []
        self.cancel = threading.Event()
        self.thread: Optional[threading.Thread] = None
        self.active_conn = None     # gram GramConnection, so cancel can close it


# ---------------------------------------------------------------------------
# The engine — the whole tool's live state
# ---------------------------------------------------------------------------

class Engine:

    def __init__(self):
        self.config: dict = cfg_module.load()
        self.prompts: dict = cfg_module.load_prompts()

        self.client: Optional[SnapSmackClient] = None
        self.site_data = None
        self.drive_service = None

        self.image_folder: str = ''
        self.entries: List[ManifestEntry] = []
        self.rowstate: List[dict] = []   # index-aligned: {selected, status, message}

        # Gemini-failure latch. Keyed like the desktop app (folder|file); while a
        # key is present the matching image is blocked from posting until the user
        # re-enriches or explicitly clears the warning.
        self.enrichment_warnings: Dict[str, str] = {}

        self.recovery: Optional[recovery_module.RecoveryStore] = None

        self.audit_summary: Optional[dict] = None
        self.audit_data: Optional[list] = None

        # Advanced-match review rows: id -> {record, result}
        self.match_rows: Dict[int, dict] = {}
        self._match_next_id = 1

        self.ops: Dict[str, Op] = {}
        self._lock = threading.Lock()
        self._connect_ticket = 0    # the newest connection asked for wins
        self._lists_site = ''       # whose posts the audit and match lists hold

    # ── generic op plumbing ─────────────────────────────────────────────────
    def start_op(self, key: str, target) -> dict:
        """Run target(op) in a daemon thread. Refuses if the same op is running."""
        cur = self.ops.get(key)
        if cur and cur.running:
            raise RuntimeError(f"{key} is already running.")
        op = Op(key)
        self.ops[key] = op

        def _run():
            try:
                target(op)
            except Exception as exc:            # surface, never crash the server
                op.error = f"{type(exc).__name__}: {exc}"
                op.events.append({'type': 'error', 'message': op.error})
            finally:
                op.running = False
                op.events.append({'type': 'done'})

        op.thread = threading.Thread(target=_run, daemon=True)
        op.thread.start()
        return {'started': True, 'key': key}

    def op_poll(self, key: str, seen: int = 0) -> dict:
        op = self.ops.get(key)
        if op is None:
            return {'exists': False, 'running': False, 'events': [], 'total_seen': seen}
        seen = max(0, int(seen or 0))
        running = op.running        # read first, so its last event is never missed
        new = op.events[seen:]
        return {
            'exists': True,
            'running': running,
            'error': op.error,
            'result': op.result,
            'events': [self._page_event(ev) for ev in new],
            'total_seen': seen + len(new),
        }

    def _page_event(self, event: dict) -> dict:
        """Find the photograph's row NOW. The queue can be reordered or replaced
        while a batch runs, and a row number kept from the start would put one
        photograph's text and result on another."""
        if '_entry' not in event:
            return event
        event = dict(event)
        entry = event.pop('_entry')
        index = next((i for i, e in enumerate(self.entries) if e is entry), None)
        event['index'] = index
        if event.get('ok'):
            event['row'] = self._serialize_entry(index) if index is not None else None
        return event

    def cancel_op(self, key: str) -> dict:
        op = self.ops.get(key)
        if op and op.running:
            op.cancel.set()
            conn = op.active_conn
            if conn is not None:
                try:
                    threading.Thread(target=conn.session.close, daemon=True).start()
                except Exception:
                    pass
            return {'cancelling': True}
        return {'cancelling': False}

    # ── serialisation ───────────────────────────────────────────────────────
    def _serialize_entry(self, i: int) -> dict:
        e = self.entries[i]
        rs = self.rowstate[i]
        d = {
            'index': i,
            'file': e.file,
            'title': e.title,
            'tags': e.tags,
            'category': e.category,
            'album': e.album,
            'orientation': _orient_to_api(e.orientation),
            'orientation_label': ORIENT_API_TO_DISPLAY.get(_orient_to_api(e.orientation), 'Auto'),
            'colors': e.colors,
            'caption': e.caption,
            'alt': getattr(e, 'alt', ''),
            'color_mode': getattr(e, 'color_mode', ''),
            'publish_at': getattr(e, 'publish_at', ''),
            'publish_manual': bool(getattr(e, 'publish_manual', False)),
            'selected': rs['selected'],
            'status': rs['status'],
            'message': rs['message'],
            'warning': self._warn_key(e) in self.enrichment_warnings,
        }
        d['size'] = self._size_text(e, rs)
        return d

    def _size_text(self, entry, state, folder=None) -> str:
        """What the SIZE column says (Sean, 15 Dec 2026: every photograph, and accurate)."""
        path = os.path.join((self.image_folder if folder is None else folder) or '', entry.file or '')
        try:
            stamp = os.path.getmtime(path)
        except OSError:
            stamp = None
        if stamp is not None and state.get('_size_stamp') != stamp:
            try:
                from PIL import Image
                with Image.open(path) as img:
                    w, h = img.size
                    turned = img.getexif().get(274, 1) in (5, 6, 7, 8)
                state['_original'], state['_size_stamp'] = ((h, w) if turned else (w, h)), stamp
            except Exception:  # noqa: BLE001
                state['_original'], state['_size_stamp'] = None, stamp
        original = state.get('_original')
        if not original:
            return 'SIZE UNKNOWN'
        shown = lambda size: f"{size[0]}x{size[1]}"
        if state.get('stored_size'):
            return f"{shown(original)}\nstored {shown(state['stored_size'])}"
        if state.get('sent_size'):
            return f"{shown(original)}\nsent {shown(state['sent_size'])}\nstored size not checked"
        if self.client is None:
            return f"{shown(original)}\nconnect to see posting size"
        limits = self.posting_limits()
        post = poster_module.posting_size(*original, **limits['size'])
        if limits['max_pixels'] and post[0] * post[1] > limits['max_pixels']:
            return (f"{shown(original)}\nTOO BIG: over the site's "
                    f"{limits['max_pixels'] / 1e6:.0f} megapixels")
        quality = (f", quality {limits['quality']}" if limits['quality']
                   and entry.file.lower().endswith(('.jpg', '.jpeg')) else '')
        return (f"{shown(original)}\nposts whole{quality}" if post == original
                else f"{shown(original)}\nposts at {shown(post)}{quality}")

    def posting_limits(self) -> dict:
        """The size this batch will be posted at, and who said so."""
        url = getattr(self.client, 'base_url', '') if self.client else ''
        mode = (getattr(self.site_data, 'site_mode', '') or '').strip().lower() if self.site_data else ''
        import snap_image_size
        report = snap_image_size.from_site(getattr(self.site_data, 'image', None))
        if report:
            size, source = report['size'], 'site'
        else:
            (size, source), report = self.site_image_size(url), {}
        quality = report.get('quality')
        limit = (f"{size['max_width_landscape']} wide, {size['max_height_portrait']} tall"
                 if size['image_resize_enabled'] else 'no limit, resizing is off')
        said = {'site': 'from the site itself',
                'profile': 'from the profile saved in SNAP HQ, because this site is too old to say',
                'default': 'the built-in 4K default, because neither the site nor SNAP HQ says'}[source]
        return {'size': size, 'source': source, 'grams': mode == 'carousel',
                'max_pixels': report.get('max_pixels') or 0, 'quality': quality,
                'text': f"Posting size: {limit} ({said})."
                        + (f" JPEG quality {quality}, from the site." if quality else '')}

    def serialize_queue(self) -> dict:
        rows = [self._serialize_entry(i) for i in range(len(self.entries))]
        return {
            'image_folder': self.image_folder,
            'rows': rows,
            'count': len(rows),
            'selected': sum(1 for r in self.rowstate if r['selected']),
            'warnings': len(self.enrichment_warnings),
            'failed': sum(1 for r in self.rowstate if r['status'] == 'error'),
        }

    # ── enrichment-warning latch ────────────────────────────────────────────
    def _warn_key(self, entry, folder=None) -> str:
        folder = os.path.normcase(os.path.abspath(
            (self.image_folder if folder is None else folder) or ''))
        return f"{folder}|{(entry.file or '').lower()}"

    # ── connection status for the LED bar ───────────────────────────────────
    def connection_state(self) -> dict:
        mode = ''
        if self.site_data is not None:
            mode = (getattr(self.site_data, 'site_mode', '') or '').strip().lower()
        return {
            'connected': self.client is not None and self.site_data is not None,
            'site_mode': mode,
            'mode_tab': {'photoblog': 'solo', 'carousel': 'gram'}.get(mode, ''),
            'drive': self.drive_service is not None,
            'gemini_key': bool((self.config.get('gemini_api_key') or '').strip()),
            'base_url': getattr(self.client, 'base_url', '') if self.client else '',
        }

    def categories(self) -> List[str]:
        return sorted(self.site_data._cat_display.values()) if self.site_data else []

    def albums(self) -> List[str]:
        return sorted(self.site_data._album_display.values()) if self.site_data else []

    # ── config field helpers ────────────────────────────────────────────────
    def config_fields(self) -> dict:
        """The subset of config the POST-tab form binds to (secrets included so the
        page can prefill; this is a localhost-only window)."""
        c = self.config
        return {
            'url': c.get('url', ''),
            'api_key': c.get('api_key', ''),
            'remember': bool(c.get('remember', False)),
            'default_category': c.get('default_category', ''),
            'default_album': c.get('default_album', ''),
            'default_orientation': c.get('default_orientation', 'auto') or 'auto',
            'last_image_folder': c.get('last_image_folder', ''),
            'last_manifest_file': c.get('last_manifest_file', ''),
            'google_credentials': c.get('google_credentials', ''),
            'drive_folder_id': c.get('drive_folder_id', ''),
            'drive_enabled': bool(c.get('drive_enabled', True)),
            'gemini_api_key': c.get('gemini_api_key', ''),
            'gemini_last_prompt': c.get('gemini_last_prompt', ''),
            'copyright_text': c.get('copyright_text', ''),
        }

    def shared_service_fields(self) -> dict:
        """Reload global service credentials from SNAP HQ's shared store.

        Site profiles may contain historical copies from before services became
        global. They must never override the current protected shared values.
        """
        fresh = cfg_module.load()
        fields = {
            'gemini_api_key': fresh.get('gemini_api_key', ''),
            'google_credentials': fresh.get('google_credentials', ''),
            'drive_folder_id': fresh.get('drive_folder_id', ''),
        }
        self.config.update(fields)
        return fields

    def save_config(self, fields: dict):
        """Persist POST-tab fields through config.save (which also pushes shared
        secrets and preserves [ui] keys)."""
        self.config.update({
            'url': fields.get('url', self.config.get('url', '')),
            'api_key': fields.get('api_key', self.config.get('api_key', '')),
            'remember': bool(fields.get('remember', self.config.get('remember', False))),
            'default_category': fields.get('default_category', self.config.get('default_category', '')),
            'default_album': fields.get('default_album', self.config.get('default_album', '')),
            'default_orientation': fields.get('default_orientation', self.config.get('default_orientation', 'auto')),
            'last_image_folder': fields.get('last_image_folder', self.config.get('last_image_folder', '')),
            'last_manifest_file': fields.get('last_manifest_file', self.config.get('last_manifest_file', '')),
            'google_credentials': fields.get('google_credentials', self.config.get('google_credentials', '')),
            'drive_folder_id': fields.get('drive_folder_id', self.config.get('drive_folder_id', '')),
            'gemini_api_key': fields.get('gemini_api_key', self.config.get('gemini_api_key', '')),
            'gemini_last_prompt': fields.get('gemini_last_prompt', self.config.get('gemini_last_prompt', '')),
            'copyright_text': fields.get('copyright_text', self.config.get('copyright_text', '')),
        })
        cfg_module.save(self.config)
        # SECAUDIT 054: the key is vault-sealed or not written. If the vault
        # could not seal it, say so — the key works this session only.
        return self.config.get('vault_warning') or None

    # ────────────────────────────────────────────────────────────────────────
    # CONNECT
    # ────────────────────────────────────────────────────────────────────────
    @staticmethod
    def _same_site(one: str, two: str) -> bool:
        import snap_home
        try:
            return snap_home.site_address(one) == snap_home.site_address(two)
        except ValueError:
            return False

    def leave_site(self, url: str = '') -> int:
        """Stop using the connected site, because `url` is the one wanted now.

        The Tk window did this on every site change and the Qt rebuild lost it:
        while the new site was connecting, or if it failed, the window named one
        site and POST still went to the last one. A batch already running keeps
        the connection it started with. Returns the ticket for connect().
        """
        with self._lock:
            self._connect_ticket += 1
            self.client = None
            self.site_data = None
            if self._lists_site and not self._same_site(url, self._lists_site):
                # Post numbers from one site mean other posts on the next.
                self._lists_site = ''
                self.audit_summary = self.audit_data = None
                self.match_rows = {}
            return self._connect_ticket

    def connect(self, url: str, api_key: str, remember: bool, ack_insecure: bool = False,
                ticket: Optional[int] = None) -> dict:
        url = (url or '').strip()
        api_key = (api_key or '').strip()
        if ticket is None:
            ticket = self.leave_site(url)
        if not url or not api_key:
            raise RuntimeError("Enter both a site URL and an API key.")
        reason = insecure_transport_reason(url)
        if reason and not ack_insecure:
            return {'needs_insecure_ack': True, 'reason': reason}

        client = SnapSmackClient(url, api_key=api_key)
        try:
            client.verify()
            site_data = client.fetch_site_data()
        except WrongSiteModeError as e:
            if e.site_mode == 'smacktalk':
                raise RuntimeError(
                    "This is a SMACKTALK site — SMACK YOUR BATCH UP can't post to it. "
                    "Use COLD SNAP for SMACKTALK.")
            raise RuntimeError(str(e))

        with self._lock:
            if ticket != self._connect_ticket:
                return {'superseded': True}     # another site was chosen meanwhile
            self.client = client
            self.site_data = site_data
            self._lists_site = client.base_url

            # Persist connection like the desktop app does on success.
            self.config['url'] = url
            self.config['api_key'] = api_key
            self.config['remember'] = bool(remember)
            cfg_module.save(self.config)

        mode = (getattr(site_data, 'site_mode', '') or '').strip().lower()
        return {
            'ok': True,
            'site_mode': mode,
            'mode_tab': {'photoblog': 'solo', 'carousel': 'gram'}.get(mode, ''),
            'categories': sorted(site_data._cat_display.values()),
            'albums': sorted(site_data._album_display.values()),
            'base_url': client.base_url,
        }

    # ────────────────────────────────────────────────────────────────────────
    # QUEUE — scan / load / edit / select / reorder / clear
    # ────────────────────────────────────────────────────────────────────────
    def _set_entries(self, entries: List[ManifestEntry], image_folder: str) -> dict:
        """Replace the queue with a fresh entry list; offer recovery restore."""
        self.image_folder = image_folder
        self.entries = entries
        self.rowstate = [{'selected': True, 'status': 'pending', 'message': ''} for _ in entries]
        self.ensure_recovery(image_folder)
        restorable = 0
        try:
            if self.recovery and self.recovery.exists():
                restorable = self.recovery.enriched_count_for(entries)
        except Exception:
            restorable = 0
        out = self.serialize_queue()
        out['cats'] = self.categories()
        out['albums'] = self.albums()
        out['restorable'] = restorable
        return out

    def scan_folder(self, image_folder: str, def_cat: str, def_album: str, def_orient: str) -> dict:
        image_folder = (image_folder or '').strip()
        if not image_folder:
            raise RuntimeError("Select an image folder first.")
        if not os.path.isdir(image_folder):
            raise RuntimeError(f"Cannot find folder:\n{image_folder}")
        files = sorted(
            f for f in os.listdir(image_folder)
            if os.path.splitext(f)[1].lower() in IMAGE_EXTS
        )
        if not files:
            raise RuntimeError(
                f"No JPG / JPEG / PNG / WebP files found directly in:\n{image_folder}\n\n"
                "Check the selected image folder. Subfolders are not scanned."
            )
        orient_api = _orient_to_api(def_orient)
        entries = []
        for fname in files:
            e = ManifestEntry()
            e.file = fname
            e.category = (def_cat or '').strip()
            e.album = (def_album or '').strip()
            e.orientation = orient_api
            entries.append(e)
        return self._set_entries(entries, image_folder)

    def load_manifest(self, manifest_path: str, image_folder: str) -> dict:
        manifest_path = (manifest_path or '').strip()
        image_folder = (image_folder or '').strip()
        if not manifest_path or not os.path.isfile(manifest_path):
            raise RuntimeError("Pick a manifest .txt file that exists.")
        if not image_folder or not os.path.isdir(image_folder):
            raise RuntimeError("Pick an image folder that exists.")
        parsed = manifest_parser.parse(manifest_path)
        if not parsed.entries:
            raise RuntimeError("No valid entries in the manifest.\n" + "\n".join(parsed.errors[:10]))
        out = self._set_entries(parsed.entries, image_folder)
        out['manifest_errors'] = parsed.errors
        return out

    def apply_resume(self) -> dict:
        """Restore saved enrichment for the current folder (the dollar-saver)."""
        if not self.recovery:
            return self.serialize_queue()
        before = {i: bool(self.entries[i].title or self.entries[i].tags) for i in range(len(self.entries))}
        self.recovery.restore_into(self.entries)
        for i, e in enumerate(self.entries):
            rec = self.recovery.lookup(e)
            if rec and rec.get('status') in ('enriched', 'ok') and (rec.get('title') or rec.get('tags')):
                self.rowstate[i]['status'] = 'enriched'
        return self.serialize_queue()

    def ensure_recovery(self, image_folder: str) -> None:
        try:
            store = recovery_module.RecoveryStore(image_folder)
            if store.exists():
                store.load()
            self.recovery = store
        except Exception:
            self.recovery = None

    def update_entry(self, index: int, patch: dict) -> dict:
        if not (0 <= index < len(self.entries)):
            raise RuntimeError("Row out of range.")
        e = self.entries[index]
        for k in ('title', 'tags', 'category', 'album', 'colors', 'caption', 'alt', 'color_mode'):
            if k in patch:
                value = patch[k] or ''
                if k == 'tags':
                    value = manifest_parser.normalize_tags(value)
                setattr(e, k, value)
        if 'orientation' in patch:
            e.orientation = _orient_to_api(patch['orientation'])
        if 'publish_at' in patch:
            value = (patch['publish_at'] or '').strip()
            if not schedule_plan.valid_slot(value):
                raise RuntimeError(f"Publish time must be YYYY-MM-DD HH:MM:SS (site time), not {value!r}.")
            e.publish_at = value
            e.publish_manual = bool(patch.get('publish_manual', False)) and value != ''
        return self._serialize_entry(index)

    def apply_schedule(self, start, gap_seconds: int) -> list:
        """start=None: everything posts now (manual times cleared too). Otherwise give
        each selected row its slot; hand-set rows keep their time.

        SS-1895: a hand-set time this call throws away is recorded in
        last_schedule_dropped as (file, time, reason), reason 'now' (WHEN TO
        PUBLISH is Now) or 'unticked' (the row is not ticked to post), so the
        window can say so instead of losing it without a word."""
        dropped = []
        if start is None:
            for e in self.entries:
                if getattr(e, 'publish_manual', False) and getattr(e, 'publish_at', ''):
                    dropped.append((e.file, e.publish_at, 'now'))
                e.publish_at, e.publish_manual = '', False
            self.last_schedule_dropped = dropped
            return ['' for _ in self.entries]
        rows = [(rs['selected'], getattr(e, 'publish_at', '') if getattr(e, 'publish_manual', False) else '')
                for e, rs in zip(self.entries, self.rowstate)]
        times = schedule_plan.plan(rows, start, gap_seconds)
        for e, t in zip(self.entries, times):
            if not t and getattr(e, 'publish_manual', False) and getattr(e, 'publish_at', ''):
                dropped.append((e.file, e.publish_at, 'unticked'))
            e.publish_at = t
            if not t:
                e.publish_manual = False
        self.last_schedule_dropped = dropped
        return times

    @staticmethod
    def schedule_drop_notice(dropped) -> str:
        """One plain line for the activity log about hand-set times just thrown
        away (SS-1895). Empty when nothing was dropped."""
        if not dropped:
            return ''
        def names(rows):
            shown = ', '.join(f"{f} ({t[:16]})" for f, t, _ in rows[:3])
            return shown + (f" and {len(rows) - 3} more" if len(rows) > 3 else '')
        parts = []
        now = [d for d in dropped if d[2] == 'now']
        unticked = [d for d in dropped if d[2] == 'unticked']
        if now:
            parts.append(f"WHEN TO PUBLISH is Now, so the hand-set time on {names(now)} was cleared. "
                         "Choosing Schedule again will not bring it back.")
        if unticked:
            parts.append(f"The hand-set time on {names(unticked)} was cleared because that post is not ticked. "
                         "Ticking it again puts it on the batch schedule.")
        return ' '.join(parts)

    def clear_manual_times(self) -> None:
        for e in self.entries:
            e.publish_manual = False

    def set_selected(self, index: int, on: bool) -> None:
        if 0 <= index < len(self.rowstate):
            self.rowstate[index]['selected'] = bool(on)

    def set_all_selected(self, on: bool) -> None:
        for rs in self.rowstate:
            rs['selected'] = bool(on)

    def reorder(self, from_index: int, to_index: int) -> dict:
        n = len(self.entries)
        if not (0 <= from_index < n) or not (0 <= to_index < n):
            raise RuntimeError("Reorder index out of range.")
        e = self.entries.pop(from_index)
        rs = self.rowstate.pop(from_index)
        self.entries.insert(to_index, e)
        self.rowstate.insert(to_index, rs)
        return self.serialize_queue()

    def shuffle(self) -> dict:
        import random
        pairs = list(zip(self.entries, self.rowstate))
        random.shuffle(pairs)
        if pairs:
            self.entries, self.rowstate = [list(t) for t in zip(*pairs)]
            self.entries = list(self.entries)
            self.rowstate = list(self.rowstate)
        return self.serialize_queue()

    def clear_queue(self) -> dict:
        """Clear, but KEEP failed rows so an accidental clear never wipes uploads
        that didn't land (mirrors EntryList.clear(keep_errors=True))."""
        keep_e, keep_r = [], []
        for e, rs in zip(self.entries, self.rowstate):
            if rs['status'] == 'error':
                keep_e.append(e)
                keep_r.append(rs)
        self.entries, self.rowstate = keep_e, keep_r
        # Prune warnings to surviving files.
        live = {self._warn_key(e) for e in self.entries}
        self.enrichment_warnings = {k: v for k, v in self.enrichment_warnings.items() if k in live}
        return self.serialize_queue()

    def clear_enrichment_warning(self) -> dict:
        n = len(self.enrichment_warnings)
        self.enrichment_warnings.clear()
        return {'cleared': n, **self.serialize_queue()}

    # ── thumbnails ──────────────────────────────────────────────────────────
    def thumb(self, index: int, size: int = 144) -> str:
        if not (0 <= index < len(self.entries)):
            raise RuntimeError("Row out of range.")
        path = os.path.join(self.image_folder, self.entries[index].file)
        # A posted photo is moved to <site>/completed (0.7.68), sometimes renamed
        # "name (2).jpg" to avoid overwriting — the preview went blank after
        # posting because it only looked in upload/ (Sean, 2026-09-27).
        if not os.path.isfile(path):
            moved = self.rowstate[index].get('archived_path', '') if index < len(self.rowstate) else ''
            if moved and os.path.isfile(moved):
                path = moved
            else:
                completed = self.completed_dir_for(self.image_folder)
                guess = os.path.join(completed, os.path.basename(self.entries[index].file)) if completed else ''
                if guess and os.path.isfile(guess):
                    path = guess
        return thumb_data_uri(path, (size, size))

    # ────────────────────────────────────────────────────────────────────────
    # GEMINI presets + test
    # ────────────────────────────────────────────────────────────────────────
    def preset_names(self) -> List[str]:
        return sorted(self.prompts.keys())

    def preset_text(self, name: str) -> str:
        return self.prompts.get(name, '')

    def preset_save(self, name: str, text: str) -> dict:
        name = (name or '').strip()
        text = (text or '').strip()
        if not name:
            raise RuntimeError("Give the preset a name.")
        if not text:
            raise RuntimeError("Write a prompt before saving it as a preset.")
        self.prompts[name] = text
        cfg_module.save_prompts(self.prompts)
        return {'names': self.preset_names(), 'selected': name}

    def preset_delete(self, name: str) -> dict:
        name = (name or '').strip()
        if not name or name not in self.prompts:
            return {'names': self.preset_names(), 'message': ''}
        is_builtin = name in cfg_module.DEFAULT_PROMPTS
        is_override = is_builtin and self.prompts.get(name) != cfg_module.DEFAULT_PROMPTS.get(name)
        if is_builtin and not is_override:
            return {'names': self.preset_names(),
                    'refused': True,
                    'message': f'"{name}" is a built-in preset and can\'t be deleted. '
                               'Edit it and Save under a new name to make your own.'}
        del self.prompts[name]
        cfg_module.save_prompts(self.prompts)
        # Reload so an overridden built-in reverts to shipped text.
        self.prompts = cfg_module.load_prompts()
        msg = (f'Reset "{name}" to the built-in text.' if is_override else f'Deleted "{name}".')
        return {'names': self.preset_names(), 'message': msg}

    def gemini_test(self, api_key: str) -> dict:
        api_key = (api_key or '').strip()
        if not api_key:
            raise RuntimeError("No key entered.")
        g = _gemini()
        if not g.is_available():
            raise RuntimeError("google-generativeai library not installed.")

        def _target(op: Op):
            ok, msg = g.test_connection(api_key)
            op.result = {'ok': ok, 'message': msg}
        return self.start_op('gemini_test', _target)

    # ────────────────────────────────────────────────────────────────────────
    # ENRICH
    # ────────────────────────────────────────────────────────────────────────
    def _already_enriched(self, i: int) -> bool:
        """One rule for "this photo is done", used by the table AND the enricher.

        The table called a row enriched when it had a title OR TAGS; the enricher
        skipped only rows with a title OR CAPTION. A row with tags but no caption
        showed "enriched" and was sent to Gemini again — paid for twice, and its
        text overwritten (Sean, 2026-09-27).
        """
        e = self.entries[i]
        if self.rowstate[i].get('status') in ('enriched', 'ok', 'warning'):
            return True
        return bool((e.title or '').strip() or (e.caption or '').strip() or str(e.tags or '').strip())

    def selected_already_enriched(self) -> int:
        """How many ticked rows are already enriched (the window asks before redoing them)."""
        return sum(1 for i in range(len(self.entries))
                   if self.rowstate[i]['selected'] and self._already_enriched(i))

    def restore_enrichment_for(self, sel, custom_prompt, cats, albums):
        """Fill in whatever Sean has already paid for. Returns (remaining, restored).

        SS-1137, the money bug. Lifted out of enrich_start so it returns values
        a test can ask about: a cache consulted inside the paid path can only be
        checked by watching the bill.

        The prompt hashed here comes from gemini.base_prompt, the SAME function
        enrich_batch uses, so the key written at enrich time and the key looked
        up here cannot drift. If they ever did, every lookup would miss and he
        would quietly pay twice again -- the exact fault this repairs.
        """
        try:
            import library_bridge
            g = _gemini()
            base = g.base_prompt(custom_prompt, cats, albums,
                                 cat_descriptions=getattr(self.site_data, 'cat_descriptions', None),
                                 album_descriptions=getattr(self.site_data, 'album_descriptions', None),
                                 existing_tags=getattr(self.site_data, 'tags', None))
            model = getattr(g, 'MODEL_NAME', '') or ''
        except Exception:
            return sel, 0                       # never block enrichment on the cache

        site = getattr(self.client, 'base_url', '') or self.config.get('url', '')
        remaining, restored = [], 0
        for i, entry in sel:
            path = os.path.join(self.image_folder, getattr(entry, 'file', '') or '')
            try:
                hit = library_bridge.restore_enrichment(site, path, base, model)
            except Exception:
                hit = None
            if not hit:
                remaining.append((i, entry))
                continue
            bundle = hit.get('bundle') or {}
            for field, value in bundle.items():
                if value != '':
                    setattr(entry, field, value)
            # Stamp the same provenance a paid run would, so a later save
            # writes the same key rather than a second, unmatchable one.
            entry._enrichment_base_prompt = base
            entry._enrichment_model = model
            entry._enrichment_prompt = getattr(entry, '_enrichment_prompt', '') or base
            entry._enrichment_restored_from = hit.get('reused_from_domain', '') or 'library'
            self.rowstate[i]['status'] = 'enriched'
            # SAY IT. Reuse must never be silent in either direction: he has to
            # be able to see money not being spent, and know a fresh answer
            # means ticking the image and using REDO.
            self.rowstate[i]['message'] = ('restored from your library (%s) — no API call'
                                           % (entry._enrichment_restored_from or 'library'))
            try:
                if self.recovery:
                    self.recovery.upsert(entry, 'enriched')
            except Exception:
                pass
            restored += 1
        return remaining, restored

    def enrich_start(self, api_key: str, custom_prompt: str, redo: bool = False) -> dict:
        api_key = (api_key or '').strip()
        if not api_key:
            raise RuntimeError("Enter a Gemini API key first.")
        g = _gemini()
        if not g.is_available():
            raise RuntimeError("google-generativeai library not installed.")
        # Selected subset, keyed by identity for row mapping.
        sel = [(i, self.entries[i]) for i in range(len(self.entries)) if self.rowstate[i]['selected']]
        if not sel:
            raise RuntimeError("Tick at least one image to enrich.")
        if not redo:
            sel = [(i, e) for i, e in sel if not self._already_enriched(i)]
            if not sel:
                raise RuntimeError("Every ticked image is already enriched. Nothing to do.")
        image_folder = self.image_folder
        self.ensure_recovery(image_folder)
        recovery = self.recovery
        # Each photograph's own state, not its row number: rows move.
        states = {id(e): rs for e, rs in zip(self.entries, self.rowstate)}
        cats = self.categories()
        albums = self.albums()
        sd = self.site_data

        # SS-1137: CONSULT THE LIBRARY BEFORE SPENDING. Anything already paid
        # for is filled in here and never reaches Gemini.
        # REDO means he asked for a fresh answer and is willing to pay for it,
        # so the library is not consulted on a redo. Restoring there would make
        # the button do nothing, which is worse than the cost.
        restored = 0
        if not redo:
            sel, restored = self.restore_enrichment_for(sel, custom_prompt, cats, albums)
        if not sel and restored:
            raise RuntimeError(
                "Nothing to enrich: all %d restored from your library, no API calls."
                % restored)
        sel_entries = [e for _, e in sel]

        def _target(op: Op):
            def on_progress(idx, total, entry, error):
                state = states[id(entry)]
                if error:
                    key = self._warn_key(entry, image_folder)
                    self.enrichment_warnings[key] = error
                    state['status'] = 'error'
                    state['message'] = error
                    op.events.append({'type': 'progress', '_entry': entry, 'current': idx,
                                      'total': total, 'ok': False, 'message': error})
                else:
                    state['status'] = 'enriched'
                    state['message'] = ''
                    # As the Tk window did: enriching again is what lifts the block.
                    self.enrichment_warnings.pop(self._warn_key(entry, image_folder), None)
                    try:
                        if recovery:
                            recovery.upsert(entry, 'enriched')
                    except Exception:
                        pass
                    op.events.append({'type': 'progress', '_entry': entry, 'current': idx,
                                      'total': total, 'ok': True})

            g.enrich_batch(
                api_key=api_key,
                entries=sel_entries,
                image_folder=image_folder,
                categories=cats,
                albums=albums,
                on_progress=on_progress,
                skip_filled=not redo,
                custom_prompt=custom_prompt or '',
                # A REDO must reach the API. Skipping restore_enrichment_for
                # above is not enough: enrich_batch restores on its own.
                restore=not redo,
                cat_descriptions=getattr(sd, 'cat_descriptions', None),
                album_descriptions=getattr(sd, 'album_descriptions', None),
                existing_tags=getattr(sd, 'tags', None),
                existing_titles=getattr(sd, 'titles', None),
                cancel_event=op.cancel,
            )
            op.result = {'warnings': len(self.enrichment_warnings)}
        return self.start_op('enrich', _target)

    # ────────────────────────────────────────────────────────────────────────
    # VALIDATE
    # ────────────────────────────────────────────────────────────────────────
    def validate(self, def_cat: str, def_album: str) -> dict:
        if not (self.client and self.site_data):
            raise RuntimeError("Connect first.")
        if not self.entries:
            raise RuntimeError("Load or scan images first.")
        cats = list(self.site_data._cat_display.values())
        albums = list(self.site_data._album_display.values())
        issues = manifest_parser.validate(
            entries=self.entries,
            image_folder=self.image_folder,
            known_categories=cats,
            known_albums=albums,
            default_category=(def_cat or '').strip(),
            default_album=(def_album or '').strip(),
        )
        out = []
        for entry, warnings in issues:
            for w in warnings:
                out.append(f"{entry.file}: {w}")
        return {'ok': not out, 'count': len(self.entries), 'issues': out}

    # ────────────────────────────────────────────────────────────────────────
    # POST — preflight + run (solo or gram)
    # ────────────────────────────────────────────────────────────────────────
    def post_preflight(self, as_grams: bool, drive_enabled: bool) -> dict:
        if not (self.client and self.site_data):
            raise RuntimeError("Connect first.")
        if not self.entries:
            raise RuntimeError("Load or scan images first.")
        sel_idx = [i for i in range(len(self.entries)) if self.rowstate[i]['selected']]
        if not sel_idx:
            raise RuntimeError("Tick at least one image to post (or use Select all).")

        blocked = []
        for i in sel_idx:
            key = self._warn_key(self.entries[i])
            if key in self.enrichment_warnings:
                blocked.append(f"{self.entries[i].file}: {self.enrichment_warnings[key]}")

        # Destination site for the confirm text: domain, plus any folder.
        import snap_home
        base = getattr(self.client, 'base_url', '') or self.config.get('url', '')
        dest = snap_home.site_name(base)

        want_mode = 'carousel' if as_grams else 'photoblog'
        site_mode = (getattr(self.site_data, 'site_mode', '') or '').strip().lower()
        tab_label = 'GRAM' if as_grams else 'SOLO'
        site_label = {'photoblog': 'SOLO (SmackOneOut photoblog)',
                      'carousel': 'GRAM (GramOfSmack / The Grid)',
                      'smacktalk': 'SMACKTALK'}.get(site_mode, site_mode or 'unknown')
        if site_mode and site_mode == want_mode:
            mode_state = 'match'
        elif site_mode in ('photoblog', 'carousel', 'smacktalk'):
            mode_state = 'known_mismatch'
        else:
            mode_state = 'unknown'

        return {
            'count': len(sel_idx),
            'total': len(self.entries),
            'dest': dest,
            'blocked_enrichment': blocked,
            'drive_missing': bool(drive_enabled and self.drive_service is None),
            'drive_required': bool(getattr(self.site_data, 'download_link_required', False)),
            'mode_state': mode_state,
            'tab_label': tab_label,
            'site_label': site_label,
            'site_mode': site_mode,
        }

    @staticmethod
    def completed_dir_for(image_folder: str) -> str:
        """<site>/upload -> <site>/completed (created); any other folder -> '' (untouched)."""
        folder = os.path.normpath((image_folder or '').strip())
        if not folder or os.path.basename(folder).lower() != 'upload':
            return ''
        completed = os.path.join(os.path.dirname(folder), 'completed')
        try:
            os.makedirs(completed, exist_ok=True)
        except OSError:
            return ''
        return completed

    @staticmethod
    def site_image_size(site_url: str) -> tuple:
        """The photograph size saved in SNAP HQ for this site, and where it came from.

        Used only for a site too old to report its own size (posting_limits asks
        the site first). It is looked up by the address being posted to, not by
        the profile shown on screen, so a batch can never carry another site's
        size. A site with nothing saved gets the 4K default both ways, and the
        window says that is what it is. The site applies its own limit after that.
        """
        source = 'default'
        size = {'max_width_landscape': 3840, 'max_height_portrait': 3840,
                'image_resize_enabled': True}

        def host(url):
            text = str(url or '').strip().lower()
            text = text.split('://', 1)[-1].split('/', 1)[0]
            return text[4:] if text.startswith('www.') else text

        wanted = host(site_url)
        for name in profile_manager.list_profiles():
            profile = profile_manager.load_profile(name) or {}
            if wanted and host(profile.get('url')) == wanted:
                for key in size:
                    if profile.get(key) not in (None, ''):
                        size[key] = profile[key]
                        source = 'profile'
                break
        return size, source

    def post_start(self, as_grams: bool, def_cat: str, def_album: str, def_orient: str,
                   def_color: str, copyright_text: str, drive_folder_id: str,
                   ack_no_drive: bool = False, ack_unknown_mode: bool = False,
                   drive_enabled: bool = True, additional_tags: str = '') -> dict:
        pf = self.post_preflight(as_grams, drive_enabled)
        if pf['blocked_enrichment']:
            raise RuntimeError("Posting blocked — %d image(s) failed enrichment. "
                               "Re-run ENRICH or Clear AI Warning." % len(pf['blocked_enrichment']))
        if pf['mode_state'] == 'known_mismatch':
            raise RuntimeError(
                f"Wrong mode — post blocked. You're posting {pf['tab_label']}, but "
                f"{pf['dest']} is a {pf['site_label']} site. Switch tabs or connect to a "
                f"matching site.")
        if pf['drive_required'] and self.drive_service is None:
            raise RuntimeError(
                "Posting blocked — this site requires every post to have a Google "
                "Drive download link. Connect Drive, then post again.")
        if pf['drive_missing'] and not ack_no_drive:
            return {'needs_ack': 'no_drive'}
        if pf['mode_state'] == 'unknown' and not ack_unknown_mode:
            return {'needs_ack': 'unknown_mode', 'dest': pf['dest'], 'tab_label': pf['tab_label']}

        sel = [(i, self.entries[i]) for i in range(len(self.entries)) if self.rowstate[i]['selected']]
        states = {id(e): rs for e, rs in zip(self.entries, self.rowstate)}
        sel_entries = [e for _, e in sel]
        # The batch stays with this site and this folder, whatever is chosen next.
        client, site_data, drive_service = self.client, self.site_data, self.drive_service
        for entry in sel_entries:
            entry.tags = merge_additional_hashtags(entry.tags, additional_tags)
        image_folder = self.image_folder
        self.ensure_recovery(image_folder)
        recovery = self.recovery
        # Managed SNAP HQ workflow: a file posted from `...\\upload` moves to its sibling
        # `...\\completed` (poster._archive_success). The Tk window computed this; the Qt
        # rebuild never passed it, so posted files sat in upload (Sean, 2026-09-15).
        completed_dir = self.completed_dir_for(image_folder)
        limits = self.posting_limits()
        image_size = {**limits['size'], 'max_pixels': limits['max_pixels'],
                                            **({'jpeg_quality': limits['quality']} if limits['quality'] else {})}

        # Read from the site's own profile at the moment of posting, so one
        # site's choice can never be used for another.
        keep_location = self.keeps_location()

        # Batch COLOUR/B&W tag → color_mode on entries lacking one.
        batch_color = {'colour': 'color', 'color': 'color', 'b&w': 'bw', 'bw': 'bw'}.get(
            (def_color or '').strip().lower(), '')
        if batch_color:
            for e in sel_entries:
                if not (getattr(e, 'color_mode', '') or '').strip():
                    e.color_mode = batch_color

        orient_val = _orient_to_api(def_orient)

        # Mark selected rows 'posting'.
        for i, _ in sel:
            self.rowstate[i]['status'] = 'posting'

        def _target(op: Op):
            def on_progress(current, total, result):
                state = states[id(result.entry)]
                state['sent_size'] = tuple(getattr(result, 'sent_size', ()) or ())
                state['stored_size'] = tuple(getattr(result, 'stored_size', ()) or ())
                size_ok = getattr(result, 'size_ok', True)
                # A size that was never read back is not a pass (Muse 17942, PM 17948).
                if result.success and not getattr(result, 'stored_size', ()):
                    size_ok = False
                    result.message += (" The size the site stored could not be checked."
                                       " Look at the photograph on the site.")
                if result.success:
                    status = 'ok' if result.exif_ok and size_ok else 'warning'
                    if recovery:
                        try:
                            recovery.mark_status(result.entry, 'ok')
                        except Exception:
                            pass
                else:
                    status = 'error'
                state['status'] = status
                state['message'] = result.message
                if getattr(result, 'archived_path', ''):
                    state['archived_path'] = result.archived_path
                op.events.append({'type': 'progress', '_entry': result.entry, 'current': current,
                                  'total': total, 'success': result.success,
                                  'status': status, 'message': result.message,
                                  'size_ok': size_ok,
                                  'size': self._size_text(result.entry, state, image_folder),
                                  'file': result.entry.file})

            if as_grams:
                auth = client.session.headers.get("Authorization", "")
                key = auth[7:].strip() if auth.lower().startswith("bearer ") else ""
                conn = poster_module.GramConnection(client.base_url, key)
                op.active_conn = conn
                results = poster_module.run_gram_batch(
                    conn=conn, entries=sel_entries, image_folder=image_folder,
                    on_progress=on_progress,
                    drive_service=drive_service,
                    drive_folder_id=(drive_folder_id or '').strip(),
                    download_link_required=pf['drive_required'],
                    completed_dir=completed_dir,
                    cancel_event=op.cancel,
                    keep_location=keep_location, image_size=image_size)
            else:
                results = poster_module.run_batch(
                    client=client, entries=sel_entries, image_folder=image_folder,
                    site_data=site_data,
                    default_category=(def_cat or '').strip(),
                    default_album=(def_album or '').strip(),
                    default_orientation=orient_val,
                    on_progress=on_progress,
                    drive_service=drive_service,
                    drive_folder_id=(drive_folder_id or '').strip(),
                    download_link_required=pf['drive_required'],
                    copyright_text=(copyright_text or '').strip(),
                    keep_location=keep_location,
                    completed_dir=completed_dir,
                    cancel_event=op.cancel,
                    **image_size)
            op.active_conn = None
            cancelled = op.cancel.is_set()
            failed = sum(1 for r in results if not r.success)
            # Whole batch clean → recovery file no longer needed.
            if not cancelled and failed == 0 and recovery:
                try:
                    if recovery.all_posted():
                        recovery.delete()
                        if self.recovery is recovery:
                            self.recovery = None
                except Exception:
                    pass
            op.result = {'processed': len(results), 'failed': failed, 'cancelled': cancelled,
                         'dest': pf['dest']}
        return self.start_op('post', _target)

    def cancel_post(self) -> dict:
        return self.cancel_op('post')

    # ────────────────────────────────────────────────────────────────────────
    # GOOGLE DRIVE
    # ────────────────────────────────────────────────────────────────────────
    def drive_toggle(self, enabled: bool) -> dict:
        self.config['drive_enabled'] = bool(enabled)
        cfg_module.save(self.config)
        if not enabled:
            self.drive_service = None
            return {'enabled': False, 'connected': False}
        return {'enabled': True, 'connected': self.drive_service is not None}

    def auth_drive(self, creds_path: str) -> dict:
        creds_path = (creds_path or '').strip()
        if not creds_path or not os.path.isfile(creds_path):
            raise RuntimeError("Pick a valid Google credentials .json first.")
        d = _drive()

        def _target(op: Op):
            # NOTE(port): first-run Drive auth opens a browser tab for OAuth consent
            # (drive.authenticate → run_local_server); after that token.json is silent.
            service = d.authenticate(creds_path)
            self.drive_service = service
            op.result = {'connected': True}
        return self.start_op('drive_auth', _target)

    def restore_drive(self, creds_path: str) -> dict:
        """Restore a saved Drive grant without ever opening a consent browser."""
        creds_path = (creds_path or '').strip()
        if not self.config.get('drive_enabled'):
            return {'started': False, 'state': 'disabled'}
        d = _drive()
        state, detail = d.authorization_state(creds_path)
        if state in ('never', 'no_client', 'unreadable'):
            return {'started': False, 'state': state, 'detail': detail}

        def _target(op: Op):
            self.drive_service = d.authenticate(creds_path, allow_consent=False)
            op.result = {'connected': True, 'restored': True}
        return self.start_op('drive_auth', _target)

    def drive_status(self) -> dict:
        return {'connected': self.drive_service is not None}

    def drive_check(self, drive_folder_id: str = '') -> dict:
        """Is Drive actually usable? NO SITE, NO QUEUE, NO IMAGES REQUIRED.

        SS-1171, the owner's words: Validate refuses an empty queue. It did --
        validate() raises "Connect first." without a site and "Load or scan
        images first." without entries, and then only checks the MANIFEST. It
        never asked Drive anything. So the one button next to "Attach Google
        Drive originals" could not tell him whether Drive worked, and
        drive_status() only reported that authenticate() had returned an object.

        This is deliberately independent of everything else: it needs no blog
        connection, no scanned folder and no queue, because the question "will
        my originals upload" is not a question about the queue. Read-only --
        one files().get on the folder, no upload and no write.

        Falls back to the configured folder id when none is passed, so the
        check uses what a publish would actually use rather than whatever is
        typed in the box at the time.
        """
        folder_id = (drive_folder_id or '').strip() or str(
            self.config.get('drive_folder_id', '') or '').strip()
        if not self.config.get('drive_enabled'):
            return {'ok': False, 'reason': 'disabled', 'folder_id': folder_id,
                    'detail': 'Google Drive attachment is switched off, so nothing '
                              'would be uploaded.', 'name': ''}
        out = _drive().probe_folder(self.drive_service, folder_id)
        out['folder_id'] = folder_id
        return out

    # ────────────────────────────────────────────────────────────────────────
    # AUDIT
    # ────────────────────────────────────────────────────────────────────────
    def audit_refresh(self) -> dict:
        client = self.client
        if not client:
            raise RuntimeError("Connect first.")

        def _target(op: Op):
            summary = client.audit_summary()
            posts = client.audit_list()
            with self._lock:
                if self.client is client:
                    self.audit_summary = summary
                    self.audit_data = posts
            dups, missing = self._compute_audit_issues(posts)
            op.result = {
                'summary': summary,
                'total': len(posts),
                'duplicates': [
                    {'title': t, 'posts': [{'snap_id': p.get('snap_id'),
                                            'img_title': p.get('img_title', ''),
                                            'img_date': p.get('img_date', '')} for p in ps]}
                    for t, ps in dups.items()
                ],
                'missing_drive': [
                    {'snap_id': p.get('snap_id'), 'img_title': p.get('img_title', ''),
                     'img_date': p.get('img_date', '')} for p in missing
                ],
            }
        return self.start_op('audit', _target)

    def _compute_audit_issues(self, posts):
        by_title: Dict[str, list] = {}
        missing = []
        for p in posts or []:
            title = (p.get('img_title') or '').strip()
            if title:
                by_title.setdefault(title.lower(), []).append(p)
            if not (p.get('download_url') or '').strip():
                missing.append(p)
        dups = {}
        for _k, group in by_title.items():
            if len(group) > 1:
                dups[group[0].get('img_title', _k)] = group
        return dups, missing

    # ────────────────────────────────────────────────────────────────────────
    # REPAIR — rename / re-enrich / backfill
    # ────────────────────────────────────────────────────────────────────────
    @staticmethod
    def _drive_file_id(download_url: str) -> str:
        if not download_url:
            return ''
        m = re.search(r'/file/d/([A-Za-z0-9_\-]+)', download_url) or \
            re.search(r'[?&]id=([A-Za-z0-9_\-]+)', download_url)
        return m.group(1) if m else ''

    def rename_start(self) -> dict:
        if self.drive_service is None:
            raise RuntimeError("Auth Google Drive first.")
        if not self.audit_data:
            raise RuntimeError("Run an Audit refresh first.")
        d = _drive()
        drive_service = self.drive_service
        posts = [p for p in self.audit_data if (p.get('download_url') or '').strip()]

        def _target(op: Op):
            done = errors = 0
            total = len(posts)
            for n, p in enumerate(posts, start=1):
                if op.cancel.is_set():
                    break
                sid = p.get('snap_id')
                fid = self._drive_file_id(p.get('download_url', ''))
                if not fid:
                    errors += 1
                    op.events.append({'type': 'log', 'level': 'warn', 'current': n, 'total': total,
                                      'message': f"#{sid}: no Drive file id in URL — skipped"})
                    continue
                try:
                    new_name = f"{sid}.jpg"
                    d.rename(drive_service, fid, new_name)
                    done += 1
                    op.events.append({'type': 'log', 'level': 'ok', 'current': n, 'total': total,
                                      'message': f"#{sid} → {new_name}"})
                except Exception as exc:
                    errors += 1
                    op.events.append({'type': 'log', 'level': 'err', 'current': n, 'total': total,
                                      'message': f"#{sid}: {exc}"})
                time.sleep(0.15)
            op.result = {'done': done, 'errors': errors, 'total': total}
        return self.start_op('rename', _target)

    def rename_stop(self) -> dict:
        return self.cancel_op('rename')

    def reenrich_start(self) -> dict:
        if self.drive_service is None:
            raise RuntimeError("Auth Google Drive first.")
        if not self.audit_data:
            raise RuntimeError("Run an Audit refresh first.")
        client, audit_data, drive_service = self.client, self.audit_data, self.drive_service
        if not client:
            raise RuntimeError("Connect first.")
        api_key = (self.config.get('gemini_api_key') or '').strip()
        if not api_key:
            raise RuntimeError("Set a Gemini API key (Settings or POST tab) first.")
        g = _gemini()
        d = _drive()
        dups, _missing = self._compute_audit_issues(self.audit_data)
        to_fix = []
        for _title, group in dups.items():
            to_fix.extend(group[1:])   # keep the first of each duplicate group
        used_titles = {(p.get('img_title') or '').strip().lower()
                       for p in self.audit_data if (p.get('img_title') or '').strip()}
        cats = self.categories()
        albums = self.albums()

        def _target(op: Op):
            genai = g._import_genai()
            genai.configure(api_key=api_key)
            model = genai.GenerativeModel(g.MODEL_NAME)
            prompt = g._build_prompt(cats, albums)
            done = errors = 0
            total = len(to_fix)
            for n, p in enumerate(to_fix, start=1):
                if op.cancel.is_set():
                    break
                sid = p.get('snap_id')
                fid = self._drive_file_id(p.get('download_url', ''))
                if not fid:
                    errors += 1
                    op.events.append({'type': 'log', 'level': 'warn', 'current': n, 'total': total,
                                      'message': f"#{sid}: no Drive file id — skipped"})
                    continue
                tmp = ''
                try:
                    tmp = d.download_to_temp(drive_service, fid)
                    img_part = g._load_image_part(None, tmp)
                    new_title = ''
                    for attempt in range(1, 5):
                        run_prompt = prompt if attempt == 1 else (
                            f'The title "{new_title}" is already used. Generate a DIFFERENT '
                            f'unique title.\n\n' + prompt)
                        resp = model.generate_content([run_prompt, img_part])
                        cand = (g._parse_response(resp.text).get('title') or '').strip()
                        if cand and cand.lower() not in used_titles:
                            new_title = cand
                            break
                        new_title = cand or new_title
                    if not new_title or new_title.lower() in used_titles:
                        errors += 1
                        op.events.append({'type': 'log', 'level': 'err', 'current': n, 'total': total,
                                          'message': f"#{sid}: no unique title after retries"})
                    else:
                        client.audit_update_title(sid, new_title)
                        used_titles.add(new_title.lower())
                        done += 1
                        op.events.append({'type': 'log', 'level': 'ok', 'current': n, 'total': total,
                                          'message': f"#{sid} → {new_title}"})
                except Exception as exc:
                    errors += 1
                    op.events.append({'type': 'log', 'level': 'err', 'current': n, 'total': total,
                                      'message': f"#{sid}: {exc}"})
                finally:
                    if tmp and os.path.isfile(tmp):
                        try:
                            os.unlink(tmp)
                        except OSError:
                            pass
                time.sleep(0.5)
            # Mark audit stale so the next refresh re-pulls.
            if self.audit_data is audit_data:
                self.audit_data = None
                self.audit_summary = None
            op.result = {'done': done, 'errors': errors, 'total': total}
        return self.start_op('reenrich', _target)

    def reenrich_stop(self) -> dict:
        return self.cancel_op('reenrich')

    def backfill_list(self, drive_folder_id: str) -> dict:
        """The missing-drive posts from the last audit + whether auto-search is
        possible (drive connected AND a folder id set)."""
        _dups, missing = self._compute_audit_issues(self.audit_data or [])
        drive_ready = self.drive_service is not None and bool((drive_folder_id or '').strip())
        return {
            'drive_ready': drive_ready,
            'site': self._lists_site,       # send it back with each link
            'rows': [{'snap_id': p.get('snap_id'), 'img_title': p.get('img_title', ''),
                      'img_date': p.get('img_date', '')} for p in missing],
        }

    def backfill_auto(self, snap_id: int, title: str, drive_folder_id: str, site: str) -> dict:
        if self.drive_service is None or not (drive_folder_id or '').strip():
            return {'found': False, 'message': 'Drive not ready — type the link.'}
        d = _drive()
        try:
            results = d.search(self.drive_service, drive_folder_id.strip(), title or '')
        except Exception as exc:
            return {'found': False, 'message': str(exc)}
        if not results:
            return {'found': False, 'message': 'No matching Drive file — type the link.'}
        url = results[0]['url']
        return self.backfill_save(snap_id, url, site)

    def backfill_save(self, snap_id, url: str, site: str) -> dict:
        url = (url or '').strip()
        if not url:
            raise RuntimeError("Enter a download URL.")
        client = self.client
        if not client:
            raise RuntimeError("Connect first.")
        if not self._same_site(site, client.base_url):
            # The post number is another site's.
            raise RuntimeError("The site changed. Load the missing-link posts again.")
        try:
            client.keepalive()
            r = client.session.post(
                f"{client.base_url}/smack-backfill.php",
                data={'action': 'update', 'snap_id': snap_id, 'download_url': url},
                timeout=15,
            )
            r.raise_for_status()
            data = r.json()
        except Exception as exc:
            raise RuntimeError(f"Backfill failed: {exc}")
        if not data.get('ok'):
            raise RuntimeError(data.get('error', 'Backfill rejected by server.'))
        self.audit_data = None   # mark audit stale
        return {'ok': True, 'snap_id': snap_id, 'url': url}

    # ────────────────────────────────────────────────────────────────────────
    # ADVANCED VISUAL MATCH
    # ────────────────────────────────────────────────────────────────────────
    def match_start(self, srv_folder: str, orig_folder: str) -> dict:
        srv_folder = (srv_folder or '').strip()
        orig_folder = (orig_folder or '').strip()
        if not os.path.isdir(srv_folder):
            raise RuntimeError("Pick a valid SERVER folder (local FTP copy).")
        if not os.path.isdir(orig_folder):
            raise RuntimeError("Pick a valid ORIGINALS folder.")
        srv_files = [os.path.join(srv_folder, f) for f in sorted(os.listdir(srv_folder))
                     if os.path.splitext(f)[1].lower() in IMAGE_EXTS]
        orig_files = [os.path.join(orig_folder, f) for f in sorted(os.listdir(orig_folder))
                      if os.path.splitext(f)[1].lower() in IMAGE_EXTS]
        if not srv_files:
            raise RuntimeError("No images in the SERVER folder.")
        if not orig_files:
            raise RuntimeError("No images in the ORIGINALS folder.")
        rows = self.match_rows = {}
        self._match_srv_folder = srv_folder
        self._match_orig_folder = orig_folder

        def _target(op: Op):
            from concurrent.futures import ProcessPoolExecutor, as_completed
            import matcher as matcher_module
            orig_pairs = [(op_path, matcher_module.phash_file(op_path)) for op_path in orig_files]
            total = len(srv_files)
            workers = max(1, min(4, int((os.cpu_count() or 2) * 0.75)))
            with ProcessPoolExecutor(max_workers=workers) as pool:
                futs = {pool.submit(matcher_module.match_one, (sp, orig_pairs)): sp
                        for sp in srv_files}
                done = 0
                for fut in as_completed(futs):
                    if op.cancel.is_set():
                        break
                    result = fut.result()
                    done += 1
                    sp = result.get('server_path', futs[fut])
                    base = os.path.splitext(os.path.basename(sp))[0]
                    record = {'snap_id': base, 'img_title': base, 'img_file': sp}
                    rid = self._match_next_id
                    self._match_next_id += 1
                    rows[rid] = {'record': record, 'result': result}
                    op.events.append({'type': 'row', 'row_id': rid,
                                      'current': done, 'total': total,
                                      'record': record,
                                      'confidence': result.get('confidence', 0.0),
                                      'match_count': result.get('match_count', 0),
                                      'label': result.get('label', 'none'),
                                      'match_path': result.get('match_path', ''),
                                      'server_path': sp})
            op.result = {'total': total, 'rows': len(rows)}
        return self.start_op('match', _target)

    def match_stop(self) -> dict:
        return self.cancel_op('match')

    def match_preview(self, row_id: int, which: str) -> str:
        row = self.match_rows.get(int(row_id))
        if not row:
            raise RuntimeError("No such match row.")
        if which == 'server':
            path = row['record'].get('img_file', '')
        else:
            path = row['result'].get('match_path', '')
        if not path or not os.path.isfile(path):
            return ''
        return thumb_data_uri(path, (380, 260))

    def match_pick(self, row_id: int, new_path: str) -> dict:
        row = self.match_rows.get(int(row_id))
        if not row:
            raise RuntimeError("No such match row.")
        new_path = (new_path or '').strip()
        if not new_path or not os.path.isfile(new_path):
            raise RuntimeError("Pick a file that exists.")
        row['result']['match_path'] = new_path
        return {'row_id': row_id, 'match_path': new_path}

    def match_skip(self, row_id: int) -> dict:
        self.match_rows.pop(int(row_id), None)
        return {'skipped': row_id}

    def match_upload(self, row_id: int, drive_folder_id: str) -> dict:
        row = self.match_rows.get(int(row_id))
        if not row:
            raise RuntimeError("No such match row.")
        match_path = row['result'].get('match_path', '')
        if not match_path or not os.path.isfile(match_path):
            raise RuntimeError("Choose the original first (Pick Different).")
        if self.drive_service is None:
            raise RuntimeError("Auth Google Drive first.")
        client, drive_service = self.client, self.drive_service
        if not client:
            raise RuntimeError("Connect first.")
        d = _drive()
        record = row['record']
        snap_id = record.get('snap_id')
        raw_title = (record.get('img_title', '') or '').strip()
        _, ext = os.path.splitext(match_path)
        fname = poster_module.haiku_to_filename(raw_title, ext.lower()) if raw_title \
            else os.path.basename(match_path)
        folder_id = (drive_folder_id or '').strip() or None

        def _target(op: Op):
            import socket
            prev = socket.getdefaulttimeout()
            socket.setdefaulttimeout(180)
            try:
                drive_url = d.upload(drive_service, match_path, fname, folder_id=folder_id)
                # snap_id from the filename stem may be non-numeric; only backfill
                # when it is a real post id.
                try:
                    client.backfill_update_link(int(snap_id), drive_url)
                except (TypeError, ValueError):
                    pass
                self.match_rows.pop(int(row_id), None)
                op.result = {'ok': True, 'url': drive_url, 'row_id': row_id}
            finally:
                socket.setdefaulttimeout(prev)
        return self.start_op('match_upload', _target)

    # ────────────────────────────────────────────────────────────────────────
    # SITE PROFILES (SETTINGS)
    # ────────────────────────────────────────────────────────────────────────
    def profiles_list(self) -> List[str]:
        return profile_manager.list_profiles()

    def profile_get(self, name: str) -> dict:
        p = profile_manager.load_profile(name) or {}
        return {
            'name': p.get('name', name),
            'url': p.get('url', ''),
            'api_key': p.get('api_key', ''),
            'google_credentials': p.get('google_credentials', ''),
            'drive_folder_id': p.get('drive_folder_id', ''),
            'drive_enabled': bool(p.get('drive_enabled', True)),
            'gemini_api_key': p.get('gemini_api_key', ''),
            'copyright_text': p.get('copyright_text', ''),
            'default_category': p.get('default_category', ''),
            'default_album': p.get('default_album', ''),
            'default_orientation': p.get('default_orientation', 'auto') or 'auto',
            'upload_dir': p.get('upload_dir', ''),
            'prompt': p.get('prompt', ''),
            'max_width_landscape': p.get('max_width_landscape', 3840),
            'max_height_portrait': p.get('max_height_portrait', 2160),
            'jpeg_quality': p.get('jpeg_quality', 85),
            'image_resize_enabled': bool(p.get('image_resize_enabled', True)),
            'export_sharpen': p.get('export_sharpen', 'auto'),
        }

    def profile_new(self) -> dict:
        existing = set(profile_manager.list_profiles())
        base = 'New Site'
        name = base
        n = 2
        while name in existing:
            name = f"{base} {n}"
            n += 1
        p = profile_manager.blank_profile()
        p['name'] = name
        profile_manager.save_profile(p)
        return {'name': name, 'profiles': profile_manager.list_profiles()}

    def profile_duplicate(self, name: str) -> dict:
        if not name:
            raise RuntimeError("Select a profile to duplicate.")
        existing = set(profile_manager.list_profiles())
        base = f"{name} (copy)"
        new_name = base
        n = 2
        while new_name in existing:
            new_name = f"{base} {n}"
            n += 1
        profile_manager.duplicate_profile(name, new_name)
        return {'name': new_name, 'profiles': profile_manager.list_profiles()}

    def profile_save(self, fields: dict, old_name: str = '', overwrite: bool = False) -> dict:
        name = (fields.get('name') or '').strip()
        if not name:
            raise RuntimeError("Give the profile a name.")
        existing = set(profile_manager.list_profiles())
        renamed = bool(old_name) and old_name != name
        if name in existing and name != old_name and not overwrite:
            return {'needs_overwrite': True, 'name': name}
        profile = {
            'name': name,
            'url': fields.get('url', ''),
            'api_key': fields.get('api_key', ''),
            'google_credentials': fields.get('google_credentials', ''),
            'drive_folder_id': fields.get('drive_folder_id', ''),
            'drive_enabled': True,
            'gemini_api_key': fields.get('gemini_api_key', ''),
            'copyright_text': fields.get('copyright_text', ''),
            'default_category': fields.get('default_category', ''),
            'default_album': fields.get('default_album', ''),
            'default_orientation': fields.get('default_orientation', 'auto') or 'auto',
        }
        profile_manager.save_profile(profile)
        if renamed:
            profile_manager.delete_profile(old_name)
        return {'saved': True, 'name': name, 'profiles': profile_manager.list_profiles()}

    def profile_delete(self, name: str) -> dict:
        if not name:
            raise RuntimeError("Select a profile to delete.")
        profile_manager.delete_profile(name)
        return {'profiles': profile_manager.list_profiles()}

    def profile_apply_to_post(self, name: str) -> dict:
        """POST-tab values for a profile, inheriting shared/global creds from config
        when the profile leaves them blank (same as _apply_profile_to_post)."""
        p = profile_manager.load_profile(name) or {}
        c = self.config
        services = self.shared_service_fields()
        prompt = str(p.get('prompt', '') or '')
        portable = dict(p.get('portable') or {})
        presets = portable.get('prompt_presets')
        if not isinstance(presets, dict):
            presets = {}
        presets = {str(k).strip(): str(v or '') for k, v in presets.items()
                   if str(k).strip()}
        if not presets:
            presets = {'Default': prompt}
        default_preset = str(portable.get('default_prompt_preset', '') or '').strip()
        if default_preset not in presets:
            default_preset = next(iter(presets))
        selected_preset = str(portable.get('last_prompt_preset', '') or '').strip()
        if selected_preset not in presets:
            selected_preset = default_preset
        prompt = presets[selected_preset]
        return {
            'url': p.get('url', ''),
            'api_key': p.get('api_key', ''),
            'google_credentials': services['google_credentials'],
            'drive_folder_id': services['drive_folder_id'],
            'gemini_api_key': services['gemini_api_key'],
            'copyright_text': p.get('copyright_text', ''),
            'default_category': p.get('default_category', ''),
            'default_album': p.get('default_album', ''),
            'default_orientation': p.get('default_orientation', 'auto') or 'auto',
            'drive_enabled': bool(p.get('drive_enabled', True)),
            'image_folder': p.get('upload_dir', ''),
            'prompt': prompt,
            'prompt_presets': presets,
            'default_prompt_preset': default_preset,
            'selected_prompt_preset': selected_preset,
        }

    def keeps_location(self) -> bool:
        """Whether the connected site's own profile says to keep the place (SS-1998)."""
        import snap_location
        return snap_location.keeps_location(getattr(self.client, 'base_url', '') or '')

    def profile_keep_location(self, name: str, keep=None) -> bool:
        """Read, or with `keep` remember, one site's location choice. Off unless ticked."""
        profile = profile_manager.load_profile(name) or {}
        if keep is not None:
            if not profile:
                raise RuntimeError("Select a site before choosing this.")
            profile['keep_location'] = bool(keep)
            profile_manager.save_profile(profile)
            profile = profile_manager.load_profile(name) or {}
        return profile.get('keep_location') is True

    def profile_select_prompt(self, name: str, preset_name: str) -> dict:
        """Remember the selected named enrichment prompt for one site."""
        profile = profile_manager.load_profile(name) or {}
        if not profile:
            raise RuntimeError("Select a site before choosing its prompt.")
        portable = dict(profile.get('portable') or {})
        presets = portable.get('prompt_presets')
        if not isinstance(presets, dict) or not presets:
            presets = {'Default': str(profile.get('prompt', '') or '')}
        preset_name = str(preset_name or '').strip()
        if preset_name not in presets:
            raise RuntimeError("That prompt preset no longer exists.")
        prompt = str(presets[preset_name] or '')
        portable['prompt_presets'] = presets
        if portable.get('default_prompt_preset') not in presets:
            portable['default_prompt_preset'] = preset_name
        portable['last_prompt_preset'] = preset_name
        portable['prompt'] = prompt
        profile['portable'] = portable
        profile['prompt'] = prompt
        profile_manager.save_profile(profile)
        return {'name': name, 'prompt': prompt, 'selected_prompt_preset': preset_name,
                'default_prompt_preset': portable['default_prompt_preset'],
                'prompt_presets': presets}

    def profile_save_prompt(self, name: str, text: str, preset_name: str = 'Default',
                            make_default: bool = False) -> dict:
        """Save or update a named prompt in the selected shared SNAP HQ profile."""
        profile = profile_manager.load_profile(name) or {}
        if not profile:
            raise RuntimeError("Select a site before saving its prompt.")
        prompt = str(text or '').strip()
        preset_name = str(preset_name or '').strip()
        if not preset_name:
            raise RuntimeError("Give the prompt preset a name.")
        portable = dict(profile.get('portable') or {})
        presets = portable.get('prompt_presets')
        if not isinstance(presets, dict) or not presets:
            presets = {'Default': str(profile.get('prompt', '') or '')}
        presets[preset_name] = prompt
        portable['prompt_presets'] = presets
        if make_default or portable.get('default_prompt_preset') not in presets:
            portable['default_prompt_preset'] = preset_name
        portable['last_prompt_preset'] = preset_name
        portable['prompt'] = prompt
        profile['portable'] = portable
        profile['prompt'] = prompt
        profile_manager.save_profile(profile)
        # Mirror the site-keyed value into the common prompt pool used by other
        # Gemini tools.  The profile remains the authoritative SNAP HQ record.
        try:
            import snap_home
            import snap_prompts
            prompts = snap_prompts.load()
            prompts[snap_home.site_key(profile.get('url', ''))] = prompt
            snap_prompts.save(prompts)
        except Exception:
            pass
        return {'saved': True, 'name': name, 'prompt': prompt,
                'prompt_presets': presets,
                'selected_prompt_preset': preset_name,
                'default_prompt_preset': portable['default_prompt_preset']}

    def profile_delete_prompt(self, name: str, preset_name: str) -> dict:
        """Delete a named prompt while always leaving the site with one choice."""
        profile = profile_manager.load_profile(name) or {}
        if not profile:
            raise RuntimeError("Select a site before deleting its prompt.")
        portable = dict(profile.get('portable') or {})
        presets = portable.get('prompt_presets')
        if not isinstance(presets, dict) or not presets:
            presets = {'Default': str(profile.get('prompt', '') or '')}
        preset_name = str(preset_name or '').strip()
        if preset_name not in presets:
            raise RuntimeError("That prompt preset no longer exists.")
        if len(presets) == 1:
            raise RuntimeError("A site must keep at least one prompt preset.")
        del presets[preset_name]
        selected = portable.get('default_prompt_preset')
        if selected not in presets:
            selected = next(iter(presets))
        portable['prompt_presets'] = presets
        portable['default_prompt_preset'] = selected
        portable['last_prompt_preset'] = selected
        portable['prompt'] = str(presets[selected] or '')
        profile['portable'] = portable
        profile['prompt'] = portable['prompt']
        profile_manager.save_profile(profile)
        return {'saved': True, 'name': name, 'prompt': portable['prompt'],
                'prompt_presets': presets, 'selected_prompt_preset': selected,
                'default_prompt_preset': selected}

    def sp_test(self, url: str, api_key: str, ack_insecure: bool = False) -> dict:
        url = (url or '').strip()
        api_key = (api_key or '').strip()
        if not url or not api_key:
            raise RuntimeError("Enter both a URL and an API key.")
        reason = insecure_transport_reason(url)
        if reason and not ack_insecure:
            return {'needs_insecure_ack': True, 'reason': reason}

        def _target(op: Op):
            client = SnapSmackClient(url, api_key=api_key)
            client.verify()
            op.result = {'ok': True, 'message': 'Connected — key accepted.'}
        return self.start_op('sp_test', _target)

    def sp_gemini_test(self, api_key: str) -> dict:
        api_key = (api_key or '').strip()
        if not api_key:
            raise RuntimeError("No key entered.")
        g = _gemini()
        if not g.is_available():
            raise RuntimeError("google-generativeai library not installed.")

        def _target(op: Op):
            ok, msg = g.test_connection(api_key)
            op.result = {'ok': ok, 'message': msg}
        return self.start_op('sp_gem_test', _target)


# ---------------------------------------------------------------------------
# Thumbnail helper — Pillow → base64 data URI (the web port's stand-in for the
# desktop ImageTk thumbnails).
# ---------------------------------------------------------------------------

def thumb_data_uri(path: str, size=(144, 144)) -> str:
    try:
        from PIL import Image
        with Image.open(path) as src:
            img = src.convert("RGB")
            img.thumbnail(size, Image.LANCZOS)
        canvas = Image.new("RGB", size, (10, 10, 14))
        offset = ((size[0] - img.width) // 2, (size[1] - img.height) // 2)
        canvas.paste(img, offset)
        buf = io.BytesIO()
        canvas.save(buf, format="JPEG", quality=82)
        return "data:image/jpeg;base64," + base64.b64encode(buf.getvalue()).decode("ascii")
    except Exception:
        return ""


# One process-wide engine — the tool's whole live state.
ENGINE = Engine()

# ===== SNAPSMACK EOF =====
