"""SMACKPRESS tracking CLI; existing migration tools remain unchanged. SNAPSMACK_EOF_HEADER."""
from pathlib import Path
import sqlite3
import sys
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "_shared"))
import snap_cli as C


def configure(sub):
    for name in ("tracked", "set-note"):
        p = sub.add_parser(name)
        state = Path(sys.executable).resolve().parent if getattr(sys, "frozen", False) else Path(__file__).resolve().parent
        p.add_argument("--db", default=str(state / "smackpress.db"))
        if name == "tracked":
            p.add_argument("--after", type=int, default=0); p.add_argument("--limit", type=int, default=100)
        else:
            p.add_argument("--id", type=int, required=True); p.add_argument("--note", required=True)
            p.add_argument("--apply", action="store_true")


def execute(args):
    path = Path(args.db).resolve(strict=True)
    if args.command == "tracked":
        if not 1 <= args.limit <= 500:
            raise ValueError("--limit must be between 1 and 500")
        with sqlite3.connect(path.as_uri() + "?mode=ro", uri=True) as conn:
            conn.row_factory = sqlite3.Row
            have = {row["name"] for row in conn.execute("SELECT name FROM sqlite_master WHERE type='table'")}
            rows = [dict(row) for table in ("posts", "site_posts") if table in have
                    for row in conn.execute(f"SELECT * FROM {table} WHERE wp_id > ?", (args.after,))]
        rows.sort(key=lambda row: (row["wp_id"], row.get("wp_site") or ""))
        end = args.limit
        while 0 < end < len(rows) and rows[end]["wp_id"] == rows[end - 1]["wp_id"]:
            end += 1                    # two blogs can use one number: keep them together
        return {"items": rows[:end], "next_after": rows[end - 1]["wp_id"] if len(rows) > end else None}
    if args.id <= 0 or len(args.note) > 20000:
        raise ValueError("Invalid note or post ID")
    if not args.apply:
        return {"status": "planned", "id": args.id, "note": args.note}
    from smackpress import config, db
    config.DB_PATH = path
    db.set_note(args.id, args.note)
    return {"status": "saved", "id": args.id}


COMMAND_SCOPES = {
    "tracked": "read",
    "set-note": "local_write",
}


def main(argv=None):
    return C.run("smackpress", configure, execute, argv, command_scopes=COMMAND_SCOPES)


if __name__ == "__main__":
    raise SystemExit(main())
# ===== SNAPSMACK EOF =====
