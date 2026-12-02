"""BLOGGER FLOGGER desktop CLI (Protocol 1). SNAPSMACK_EOF_HEADER."""
from __future__ import annotations

import hashlib
import json
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "_shared"))
import snap_cli as C


def configure(sub):
    p = sub.add_parser("inspect-archive", help="Discover and summarise a Blogger export (.xml, .atom, or .zip)")
    p.add_argument("--input", required=True, help="Path to Blogger XML, Atom, directory, or Takeout ZIP")

    sub.add_parser("jobs", help="List saved BLOGGER FLOGGER import jobs")

    pre = sub.add_parser("preflight", help="Check destination SMACKTALK compatibility and import authorization")
    pre.add_argument("--site", required=True, help="Saved destination SMACKTALK site URL")

    imp = sub.add_parser("import", help="Import a Blogger export into a saved SMACKTALK destination")
    imp.add_argument("--input", required=True, help="Path to Blogger XML, Atom, directory, or Takeout ZIP")
    imp.add_argument("--site", required=True, help="Saved destination SMACKTALK site URL")
    imp.add_argument("--blog-index", type=int, default=0, help="0-based blog index when archive has multiple blogs")
    imp.add_argument("--blog-id", default="", help="Optional Blogger source_id to select instead of --blog-index")
    imp.add_argument("--preserve-published", action="store_true", help="Keep published status instead of importing as draft")
    imp.add_argument("--no-media", action="store_true", help="Skip downloading and uploading referenced media")
    imp.add_argument("--no-comments", action="store_true", help="Exclude comments from import")
    imp.add_argument("--no-pages", action="store_true", help="Exclude static pages from import")
    imp.add_argument("--apply", action="store_true", help="Execute writes (default is dry-run plan)")


def _load_blogs(input_path: str):
    from blogger_flogger import archive_reader, atom_parser

    candidates = archive_reader.discover_archives(input_path)
    blogs = []
    for cand in candidates:
        raw = archive_reader.read_candidate(cand)
        blog = atom_parser.parse_feed(raw)
        blogs.append((cand, blog))
    return blogs


def _select_blog(blogs, *, blog_index: int = 0, blog_id: str = ""):
    if not blogs:
        raise ValueError("No Blogger feeds found in the supplied input.")
    if blog_id:
        for _cand, blog in blogs:
            if blog.source_id == blog_id:
                return blog
        raise ValueError(f"Blog source_id {blog_id!r} not found in archive.")
    if not 0 <= blog_index < len(blogs):
        raise ValueError(f"--blog-index {blog_index} out of range (found {len(blogs)} blog(s)).")
    return blogs[blog_index][1]


def _job_dir(source_id: str, site_url: str) -> Path:
    import snap_home

    token = hashlib.sha256((source_id + site_url).encode()).hexdigest()[:20]
    return Path(snap_home.config_dir("blogger-flogger"), "jobs", token)


def execute(args):
    from blogger_flogger import destination_client, import_engine, job_store, report
    import snap_home

    if args.command == "inspect-archive":
        items = []
        for cand, blog in _load_blogs(args.input):
            entries = getattr(blog, "entries", []) or []
            items.append({
                "source": getattr(cand, "display_name", str(args.input)),
                "source_id": getattr(blog, "source_id", ""),
                "title": getattr(blog, "title", ""),
                "canonical_url": getattr(blog, "canonical_url", ""),
                "counts": blog.counts() if hasattr(blog, "counts") else {},
                "warnings": list(getattr(blog, "warnings", []) or []),
                "entry_count": len(entries),
            })
        return {"archives": items, "count": len(items)}

    if args.command == "jobs":
        jobs_root = Path(snap_home.config_dir("blogger-flogger"), "jobs")
        jobs = []
        if jobs_root.is_dir():
            for child in sorted(jobs_root.iterdir()):
                if not child.is_dir():
                    continue
                db_path = child / "job.sqlite"
                summary = {}
                if db_path.is_file():
                    store = job_store.JobStore(db_path)
                    try:
                        summary = store.summary()
                    finally:
                        store.close()
                manifest_path = child / "blogger-flogger-manifest.json"
                manifest = None
                if manifest_path.is_file():
                    try:
                        manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
                    except (OSError, ValueError):
                        manifest = None
                jobs.append({
                    "job_id": child.name,
                    "job_dir": str(child),
                    "summary": summary,
                    "source_title": manifest.get("source_title", "") if isinstance(manifest, dict) else "",
                    "source_url": manifest.get("source_url", "") if isinstance(manifest, dict) else "",
                })
        return {"jobs": jobs, "count": len(jobs)}

    if args.command == "preflight":
        prof = C.profile(args.site, "bloggerflogger")
        client = destination_client.DestinationClient(prof["site_url"], prof["api_key"])
        return {"site_url": prof["site_url"], "preflight": client.preflight()}

    if args.command == "import":
        prof = C.profile(args.site, "bloggerflogger")
        blog = _select_blog(_load_blogs(args.input), blog_index=args.blog_index, blog_id=args.blog_id)
        selected = [
            e for e in blog.entries
            if e.kind in {"post", "page", "comment"}
            and not (args.no_comments and e.kind == "comment")
            and not (args.no_pages and e.kind == "page")
        ]
        if not selected:
            raise ValueError("No importable posts, pages, or comments matched the selection.")
        selected_ids = {e.source_id for e in selected}
        selected_counts = {
            "posts": sum(1 for e in selected if e.kind == "post"),
            "pages": sum(1 for e in selected if e.kind == "page"),
            "comments": sum(1 for e in selected if e.kind == "comment"),
            "media": sum(len(e.media) for e in selected if e.kind in {"post", "page"}),
        }
        client = destination_client.DestinationClient(prof["site_url"], prof["api_key"])
        if not args.apply:
            preflight = client.preflight()
            return {
                "status": "planned",
                "site_url": prof["site_url"],
                "source_id": blog.source_id,
                "source_title": blog.title,
                "selected_counts": selected_counts,
                "preserve_published": bool(args.preserve_published),
                "fetch_media": not args.no_media,
                "preflight": preflight,
            }

        job_dir = _job_dir(blog.source_id, prof["site_url"])
        job_dir.mkdir(parents=True, exist_ok=True)
        store = job_store.JobStore(job_dir / "job.sqlite")
        try:
            engine = import_engine.ImportEngine(
                blog,
                client,
                store,
                preserve_published=bool(args.preserve_published),
                fetch_media=not args.no_media,
            )
            result = engine.run(selected_ids)
        finally:
            store.close()
        manifest_path, report_path = report.write(job_dir, blog, result["summary"], blog.warnings)
        return {
            "status": "completed",
            "site_url": prof["site_url"],
            "source_id": blog.source_id,
            "source_title": blog.title,
            "job_dir": str(job_dir),
            "summary": result["summary"],
            "manifest_path": str(manifest_path),
            "report_path": str(report_path),
            "warnings": list(blog.warnings),
        }

    raise ValueError(f"Unknown command: {args.command}")


COMMAND_SCOPES = {
    "inspect-archive": "inspect",
    "jobs": "read",
    "preflight": "read",
    "import": "write",
}


def main(argv=None):
    return C.run("blogger-flogger", configure, execute, argv, command_scopes=COMMAND_SCOPES)


if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
