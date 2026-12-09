"""
Smack Up Your Backup — coverage_engine.py

Scans every backup ZIP in a directory and cross-references against the
manifest to find:
  - Files that appear in more than one ZIP (over-backed — wasting space)
  - Files that never appear in any ZIP (genuinely missed)
  - Files that appear in exactly one ZIP (good)

It only reads and reports. It never rewrites a backup (Sean, 7 Dec 2026:
old backups are never tampered with).

This is distinct from AuditEngine, which audits the *live server*.
Coverage checks what actually landed in your *local backup archives*.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.


import os
import zipfile
from dataclasses import dataclass, field
from typing import Dict, List, Optional, Set, Tuple

import manifest_reader


# ---------------------------------------------------------------------------
# Result types
# ---------------------------------------------------------------------------

COVERED      = "covered"        # in exactly one ZIP
OVER_BACKED  = "over_backed"    # in two or more ZIPs
NEVER_BACKED = "never_backed"   # not in any ZIP


@dataclass
class CoverageEntry:
    manifest_key:  str
    restores_to:   str
    manifest_size: int
    status:        str                    # COVERED | OVER_BACKED | NEVER_BACKED
    zip_count:     int = 0               # how many ZIPs contain this file
    zip_names:     List[str] = field(default_factory=list)  # which ZIPs


@dataclass
class CoverageReport:
    site_name:    str = ""
    backup_dir:   str = ""
    scan_date:    str = ""
    zips_scanned: List[str] = field(default_factory=list)
    entries:      List[CoverageEntry] = field(default_factory=list)
    summary:      Dict[str, int]      = field(default_factory=dict)

    def by_status(self, status: str) -> List[CoverageEntry]:
        return [e for e in self.entries if e.status == status]

    def count(self, status: str) -> int:
        return self.summary.get(status, 0)


# ---------------------------------------------------------------------------
# Engine
# ---------------------------------------------------------------------------

class CoverageEngine:
    """
    Scan every *.zip in backup_dir, index their contents, and compare
    against the manifest to classify each file as covered / over-backed
    / never-backed.
    """

    def __init__(
        self,
        backup_dir:  str,
        manifest:    manifest_reader.Manifest,
        blog_name:   str = "",
        on_progress=None,
        on_log=None,
    ):
        self.backup_dir  = backup_dir
        self.manifest    = manifest
        self.blog_name   = blog_name
        self.on_progress = on_progress or (lambda s, m, p: None)
        self.on_log      = on_log or print

    def run(self) -> CoverageReport:
        from datetime import datetime, timezone

        report = CoverageReport(
            site_name  = self.manifest.site_name,
            backup_dir = self.backup_dir,
            scan_date  = datetime.now(timezone.utc).isoformat(),
        )

        # ── Find ZIPs ────────────────────────────────────────────────
        self.on_progress("scan", "Finding backup ZIPs…", 0.02)

        zip_files = sorted([
            f for f in os.listdir(self.backup_dir)
            if f.lower().endswith(".zip")
        ])

        if not zip_files:
            self.on_log("No ZIP files found in backup directory.")
            return report

        report.zips_scanned = zip_files
        self.on_log(f"Found {len(zip_files)} backup ZIP(s).")

        # ── Index ZIP contents ────────────────────────────────────────
        # zip_index[normalised_path] = [zip_filename, ...]
        zip_index: Dict[str, List[str]] = {}
        total_zips = len(zip_files)

        for i, zname in enumerate(zip_files):
            pct = 0.05 + 0.45 * (i / max(total_zips, 1))
            self.on_progress("index", f"Indexing: {zname}", pct)
            zpath = os.path.join(self.backup_dir, zname)
            try:
                with zipfile.ZipFile(zpath, "r") as zf:
                    for info in zf.infolist():
                        if info.is_dir():
                            continue
                        # Normalise path separators
                        norm = info.filename.replace("\\", "/")
                        zip_index.setdefault(norm, []).append(zname)
            except Exception as e:
                self.on_log(f"Could not read {zname}: {e}")

        self.on_log(f"Indexed {len(zip_index)} unique paths across all ZIPs.")

        # ── Cross-reference with manifest ─────────────────────────────
        self.on_progress("check", "Checking manifest coverage…", 0.52)

        media_files = {k: v for k, v in self.manifest.files.items()
                       if not v.bundled}
        total = len(media_files)

        for i, (key, record) in enumerate(media_files.items()):
            pct = 0.52 + 0.44 * (i / max(total, 1))
            rel = record.restores_to.replace("\\", "/")

            containing = zip_index.get(rel, [])
            n = len(containing)

            if n == 0:
                status = NEVER_BACKED
            elif n == 1:
                status = COVERED
            else:
                status = OVER_BACKED

            report.entries.append(CoverageEntry(
                manifest_key  = key,
                restores_to   = rel,
                manifest_size = record.size,
                status        = status,
                zip_count     = n,
                zip_names     = containing,
            ))

            if i % 100 == 0:
                self.on_progress("check", f"Checking {i}/{total}…", pct)

        # ── Summary ───────────────────────────────────────────────────
        report.summary = {
            COVERED:      len(report.by_status(COVERED)),
            OVER_BACKED:  len(report.by_status(OVER_BACKED)),
            NEVER_BACKED: len(report.by_status(NEVER_BACKED)),
        }

        self.on_progress("done", "Coverage check complete.", 1.0)
        self.on_log(
            f"Coverage: {report.summary[COVERED]} covered, "
            f"{report.summary[OVER_BACKED]} over-backed, "
            f"{report.summary[NEVER_BACKED]} never backed up."
        )
        return report


# ---------------------------------------------------------------------------
# No deduplication. Sean, 7 Dec 2026 (SS-1758 gap 3): "when i do a new full
# backup i want a new full backup. i dont tamper with old backups. that's
# buying trouble." DedupeEngine, which rewrote older backup ZIPs in place to
# strip files also held in newer ones, was removed. Coverage Check above only
# reads and reports. Old backups free space only when the owner marks them
# for deletion in SUYB and DRIVE BY deletes them.
# ---------------------------------------------------------------------------
# ===== SNAPSMACK EOF =====
