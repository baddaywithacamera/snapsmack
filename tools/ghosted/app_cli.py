"""GHOSTED desktop CLI (Protocol 1). SNAPSMACK_EOF_HEADER."""
from __future__ import annotations

from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "_shared"))
import snap_cli as C


def configure(sub):
    p = sub.add_parser("inspect-archive", help="Discover and summarise a Ghost export (.json or .zip)")
    p.add_argument("--input", required=True, help="Path to Ghost JSON or ZIP export")
    sub.add_parser("jobs", help="List saved GHOSTED import jobs")


def execute(args):
    from ghosted import archive_reader, ghost_parser, job_store

    if args.command == "inspect-archive":
        candidates = archive_reader.discover_archives(args.input)
        exports = []
        for cand in candidates:
            raw, _media_root, _zip_path = archive_reader.read_candidate(cand)
            source_name = cand.label
            blog = ghost_parser.parse_ghost_json(raw, source_name=source_name)
            entries = getattr(blog, "entries", []) or []
            exports.append({
                "source": source_name,
                "title": getattr(blog, "title", ""),
                "entry_count": len(entries),
            })
        return {"archives": exports, "count": len(exports)}

    if args.command == "jobs":
        import snap_home
        jobs = job_store.list_jobs(Path(snap_home.config_dir("ghosted"), "jobs"))
        return {"jobs": jobs, "count": len(jobs)}

    raise ValueError(f"Unknown command: {args.command}")


COMMAND_SCOPES = {'inspect-archive': 'inspect', 'jobs': 'read'}

def main(argv=None):
    return C.run("ghosted", configure, execute, argv, command_scopes=COMMAND_SCOPES)


if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
