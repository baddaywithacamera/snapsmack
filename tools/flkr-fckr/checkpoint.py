"""
FLKR FCKR — checkpoint.py
Atomic crash-recovery checkpoint for the import pipeline.

Adapted from tools/smack-up-your-backup/checkpoint.py — simplified
for FLKR FCKR's needs: tracks which Flickr IDs have been imported and
their corresponding SnapSmack image IDs.

Written after every successful photo import. If the process is killed
mid-import, the checkpoint survives on disk. On next launch FLKR FCKR
detects it and offers to resume rather than restart from scratch.

Atomic write: temp file + rename — safe against power cuts mid-write.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.


import json
import os
import sys
from datetime import datetime, timezone
from typing import Dict, Optional


class ImportCheckpoint:

    VERSION = 1

    def __init__(self, path: str):
        self.path = path
        self.data: dict = {}

    # ------------------------------------------------------------------
    # Factory helpers
    # ------------------------------------------------------------------

    @classmethod
    def path_for(cls) -> str:
        """Return checkpoint path alongside the exe / script."""
        if getattr(sys, 'frozen', False):
            base = os.path.dirname(sys.executable)
        else:
            base = os.path.dirname(os.path.abspath(__file__))
        return os.path.join(base, 'flkrfckr_checkpoint.json')

    @classmethod
    def load(cls) -> Optional['ImportCheckpoint']:
        """Return an existing checkpoint, or None if none exists / is corrupt.
        With none in use, the latest one put aside takes its place."""
        path = cls.path_for()
        if not os.path.exists(path):
            aside = cls._put_aside()
            if not aside:
                return None
            os.replace(max(aside, key=os.path.getmtime), path)
        return cls._read(path)

    @classmethod
    def take_up(cls, export_folder: str, site_url: str) -> Optional['ImportCheckpoint']:
        """The unfinished progress of this export on this site, in use or put aside."""
        path = cls.path_for()
        for found in [path, *cls._put_aside()]:
            cp = cls._read(found)
            if cp and cp.belongs_to(export_folder, site_url):
                if found != path:
                    cls._set_current_aside()
                    os.replace(found, path)
                    cp.path = path
                return cp
        return None

    def belongs_to(self, export_folder: str, site_url: str) -> bool:
        import snap_home
        return (self.data.get('export_folder') == export_folder
                and snap_home.exact_site(self.data.get('site_url', '')) == snap_home.exact_site(site_url))

    @classmethod
    def _put_aside(cls) -> list:
        import glob
        return glob.glob(glob.escape(os.path.splitext(cls.path_for())[0]) + '-*.json')

    @classmethod
    def _set_current_aside(cls) -> None:
        """Another import is taking the file: keep what it says if anything was done."""
        cp = cls._read(cls.path_for())
        if cp and cp.data.get('imported'):
            import hashlib
            import snap_home
            job = json.dumps([cp.data.get('export_folder'), snap_home.exact_site(cp.data.get('site_url', ''))])
            name = hashlib.sha256(job.encode('utf-8')).hexdigest()[:16]
            os.replace(cp.path, f'{os.path.splitext(cp.path)[0]}-{name}.json')

    @classmethod
    def _read(cls, path: str) -> Optional['ImportCheckpoint']:
        try:
            with open(path, 'r', encoding='utf-8') as f:
                data = json.load(f)
            if data.get('version') != cls.VERSION:
                return None
            cp = cls(path)
            cp.data = data
            return cp
        except Exception:
            return None

    # ------------------------------------------------------------------
    # Lifecycle
    # ------------------------------------------------------------------

    def start(self, export_folder: str, site_url: str, total_photos: int) -> None:
        """Initialise a fresh checkpoint at the beginning of an import run."""
        current = self._read(self.path)
        if current and not current.belongs_to(export_folder, site_url):
            self._set_current_aside()
        self.data = {
            'version':       self.VERSION,
            'export_folder': export_folder,
            'site_url':      site_url,
            'total_photos':  total_photos,
            'imported':      {},   # flickr_id → snapsmack_image_id
            'failed':        [],   # flickr_ids that errored
            'skipped':       [],   # flickr_ids explicitly skipped
            'created_at':    datetime.now(timezone.utc).isoformat(),
            'updated_at':    datetime.now(timezone.utc).isoformat(),
        }
        self._write()

    def update_total(self, total_photos: int) -> None:
        """Update the expected photo count (e.g. when resuming a run)."""
        self.data['total_photos'] = total_photos
        self.data['updated_at'] = datetime.now(timezone.utc).isoformat()
        self._write()

    def record_imported(self, flickr_id: str, snapsmack_image_id: int, comments: bool = False) -> None:
        """Record a successfully imported photo. Flushes to disk immediately.
        `comments`: it has comments that are still to be sent."""
        self.data.setdefault('imported', {})[flickr_id] = snapsmack_image_id
        if comments:
            self.data.setdefault('comments_due', []).append(flickr_id)
        # Clear any prior failure for this id so a successful retry lets the
        # checkpoint auto-delete on completion instead of lingering forever.
        failed = self.data.get('failed')
        if failed and flickr_id in failed:
            failed.remove(flickr_id)
        self.data['updated_at'] = datetime.now(timezone.utc).isoformat()
        self._write()

    def comments_due(self, flickr_id: str) -> bool:
        return flickr_id in self.data.get('comments_due', [])

    def comments_sent(self, flickr_id: str) -> list:
        return list(self.data.get('comments_sent', {}).get(flickr_id, []))

    def record_comment_sent(self, flickr_id: str, comment: str) -> None:
        self.data.setdefault('comments_sent', {}).setdefault(flickr_id, []).append(comment)
        self._write()

    def record_comments_done(self, flickr_id: str) -> None:
        self.data.get('comments_sent', {}).pop(flickr_id, None)
        self.data['comments_due'] = [f for f in self.data.get('comments_due', []) if f != flickr_id]
        self._write()

    def record_failed(self, flickr_id: str) -> None:
        """Record a failed photo. Flushes to disk."""
        self.data.setdefault('failed', [])
        if flickr_id not in self.data['failed']:
            self.data['failed'].append(flickr_id)
        self.data['updated_at'] = datetime.now(timezone.utc).isoformat()
        self._write()

    def record_skipped(self, flickr_id: str) -> None:
        """Record a skipped (excluded) photo. Flushes to disk."""
        self.data.setdefault('skipped', [])
        if flickr_id not in self.data['skipped']:
            self.data['skipped'].append(flickr_id)
        self.data['updated_at'] = datetime.now(timezone.utc).isoformat()
        self._write()

    def already_imported(self) -> Dict[str, int]:
        """Dict of flickr_id → snapsmack_image_id for already-imported photos."""
        return dict(self.data.get('imported', {}))

    def progress(self) -> dict:
        """Summary stats for display."""
        return {
            'total':    self.data.get('total_photos', 0),
            'imported': len(self.data.get('imported', {})),
            'failed':   len(self.data.get('failed', [])),
            'skipped':  len(self.data.get('skipped', [])),
            'comments_due': len(self.data.get('comments_due', [])),
        }

    def delete(self) -> None:
        """Remove checkpoint on successful import completion."""
        try:
            os.unlink(self.path)
        except Exception:
            pass

    # ------------------------------------------------------------------
    # Internals
    # ------------------------------------------------------------------

    def _write(self) -> None:
        """Atomic write: temp file → rename. Safe against power cuts."""
        tmp = self.path + '.tmp'
        try:
            with open(tmp, 'w', encoding='utf-8') as f:
                json.dump(self.data, f, indent=2)
            os.replace(tmp, self.path)
        except Exception:
            try:
                os.unlink(tmp)
            except Exception:
                pass
# ===== SNAPSMACK EOF =====
