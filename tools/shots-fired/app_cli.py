"""SHOTS FIRED scheduling commands using its existing transport. SNAPSMACK_EOF_HEADER."""
from pathlib import Path
from dataclasses import asdict
import sys
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "_shared"))
import snap_cli as C


def configure(sub):
    for name in ("scheduled", "reschedule"):
        p = sub.add_parser(name); p.add_argument("--site", required=True)
        p.add_argument("--days", type=int, default=60)
        if name == "reschedule":
            p.add_argument("--id", type=int, required=True); p.add_argument("--date", required=True)
            p.add_argument("--kind", choices=("image", "longform"),
                           help="Post type; by default it is read from the site's schedule")
            p.add_argument("--apply", action="store_true")
            C.add_stepup_options(p)


def execute(args):
    import schedule_client as client
    from fleet import Site
    if not 1 <= args.days <= 366:
        raise ValueError("--days must be between 1 and 366")
    selected = C.profile(args.site, "hub")
    site = Site(selected["name"], selected["site_url"], selected["api_key"])
    if args.command == "scheduled":
        reply = client.list_scheduled(site, args.days)
        if reply.status != client.ApiStatus.OK:
            raise ValueError(f"Scheduling API: {reply.status.value}")
        return {"items": [{**{k: v for k, v in asdict(post).items() if k not in {"raw", "img_date"}},
                           "img_date": post.img_date.isoformat()} for post in reply.posts]}
    date = client.parse_dt(args.date)
    if date is None or args.id <= 0:
        raise ValueError("A valid post ID and date are required")
    if not args.apply:
        return {"status": "planned", "site": site.url, "id": args.id, "date": date.isoformat()}
    C.require_stepup(site.url, site.api_key, route="multisite/authorize", action="reschedule", args=args)
    # SS-1855: a SMACKTALK site refuses a reschedule that does not say it is
    # for a long-form post (409). Send the kind the site's own schedule gives
    # the post, as the window does; a post not in the schedule keeps the old
    # default, image.
    kind = getattr(args, "kind", None)
    if not kind:
        listed = client.list_scheduled(site, args.days)
        kind = next((p.kind for p in listed.posts if p.snap_id == args.id), "image")
    reply = client.reschedule(site, args.id, date, kind=kind)
    if reply.status != client.ApiStatus.OK:
        detail = f" ({reply.message})" if reply.message else ""
        raise ValueError(f"Scheduling API: {reply.status.value}{detail}")
    return {"status": "rescheduled", "id": args.id, "date": date.isoformat()}


COMMAND_SCOPES = {
    "scheduled": "read",
    "reschedule": "reschedule",
}


def main(argv=None):
    return C.run("shots-fired", configure, execute, argv, command_scopes=COMMAND_SCOPES)


if __name__ == "__main__":
    raise SystemExit(main())
# ===== SNAPSMACK EOF =====
