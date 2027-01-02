# SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
"""
SmackPress — db.py
Local SQLite helpers for tracking migration state.

Records belong to one WordPress blog: the one set as wp_url, unless a caller
names another. A record from before the blog was kept is shown for a post with
the same number, slug and date, but a copied blog has those too. So it never
decides which destination post is replaced; only the destination can say that.

# ===== SNAPSMACK EOF =====
"""

from __future__ import annotations
import re
import sqlite3
from datetime import datetime, timezone
from typing import Any

from smackpress import config   # explicit: tools/coldsnap on sys.path also has a `config`


def _con() -> sqlite3.Connection:
    return config.get_db()


# --------------------------------------------------------------------------
# Post tracking
# --------------------------------------------------------------------------

def _site() -> str:
    import snap_home
    return snap_home.exact_site(config.get("wp_url"))


def _old_record(con, wp_id: int, source: dict | None) -> sqlite3.Row | None:
    """The record from before blogs were kept, if it is about this post."""
    row = con.execute("SELECT * FROM posts WHERE wp_id=?", (wp_id,)).fetchone()
    if row is None or source is None:
        return row
    slug = str(source.get("slug") or "")
    days = {str(source.get(k) or "")[:10] for k in ("date", "date_gmt")} - {""}
    same = slug and slug == (row["wp_slug"] or "") and (row["wp_date"] or "")[:10] in days
    return row if same else None


def upsert_post(wp_id: int, **fields) -> None:
    """Insert or update a post tracking record."""
    con   = _con()
    site  = _site()
    known = con.execute("SELECT 1 FROM site_posts WHERE wp_site=? AND wp_id=?",
                        (site, wp_id)).fetchone()
    if not known and "wp_slug" in fields:
        old = _old_record(con, wp_id, {"slug": fields["wp_slug"], "date": fields.get("wp_date")})
        if old is not None:
            fields = {**{k: old[k] for k in old.keys() if k != "wp_id"}, **fields, "from_old": 1}
    elif not known and _old_record(con, wp_id, None) is not None:
        # A note about a post nobody has named: it stays with the old record.
        fields.pop("from_old", None)
        con.execute(f"UPDATE posts SET {', '.join(f'{k}=?' for k in fields)} WHERE wp_id=?",
                    [*fields.values(), wp_id])
        con.commit()
        return
    cols  = ["wp_site", "wp_id"] + list(fields.keys())
    vals  = [site, wp_id] + list(fields.values())
    ph    = ", ".join(["?"] * len(vals))
    names = ", ".join(cols)
    updates = ", ".join(f"{k}=excluded.{k}" for k in fields)
    con.execute(
        f"INSERT INTO site_posts ({names}) VALUES ({ph}) "
        f"ON CONFLICT(wp_site, wp_id) DO UPDATE SET {updates}",
        vals,
    )
    con.commit()


def get_post(wp_id: int, source: dict | None = None) -> sqlite3.Row | None:
    """The record of this post on the current blog. `source` is the post as
    WordPress lists it; without it an old record cannot be told apart."""
    con = _con()
    row = con.execute("SELECT * FROM site_posts WHERE wp_site=? AND wp_id=?",
                      (_site(), wp_id)).fetchone()
    return row if row is not None else _old_record(con, wp_id, source)


def moved_to(record, destination: str) -> int:
    """The post's number on this destination, or 0 when it went elsewhere or the
    record cannot say which blog it came from."""
    if not record or not record["snap_post_id"]:
        return 0
    if "wp_site" not in record.keys() or record["from_old"]:
        return 0
    import snap_home
    base = re.sub(r"(/post/[^/?#]*|/page\.php\?.*|/\?p=\d+)/?$", "", record["snap_url"] or "")
    if base and destination and snap_home.exact_site(base) != snap_home.exact_site(destination):
        return 0
    return int(record["snap_post_id"])


def mark_migrated(wp_id: int, snap_post_id: int, snap_url: str) -> None:
    now = datetime.now(timezone.utc).isoformat()
    upsert_post(wp_id,
                snap_post_id=snap_post_id,
                snap_url=snap_url,
                migrated_at=now,
                from_old=0)


def mark_hidden(wp_id: int) -> None:
    now = datetime.now(timezone.utc).isoformat()
    upsert_post(wp_id, hidden_at=now)


def get_all_posts(status_filter: str | None = None) -> list[sqlite3.Row]:
    """The current blog's records, then the older ones that name no blog."""
    con, out = _con(), []
    for table, where, args in (("site_posts", "wp_site=?", [_site()]), ("posts", "1", [])):
        if status_filter:
            where, args = where + " AND wp_status=?", args + [status_filter]
        out += con.execute(f"SELECT * FROM {table} WHERE {where} ORDER BY wp_date DESC", args)
    return out


def set_note(wp_id: int, note: str) -> None:
    upsert_post(wp_id, notes=note)


def add_note_lines(wp_id: int, lines) -> int:
    """APPEND notes without losing what is already there, and without
    repeating a line that is already recorded.

    set_note() overwrites. The link report runs on every import and on every
    repair, so overwriting would mean the last run's findings replaced the
    previous run's -- and a note nobody can accumulate is a note that loses
    the thing it was written down for. Returns how many lines were added.
    """
    lines = [str(line).strip() for line in (lines or []) if str(line).strip()]
    if not lines:
        return 0
    row = get_post(wp_id)
    existing = ""
    if row is not None:
        try:
            existing = (row["notes"] or "")
        except (KeyError, IndexError, TypeError):
            existing = ""
    have = {line.strip() for line in existing.splitlines() if line.strip()}
    fresh = []
    for line in lines:
        if line not in have:
            fresh.append(line)
            have.add(line)
    if not fresh:
        return 0
    joined = ("\n".join([existing.rstrip()] + fresh) if existing.strip()
              else "\n".join(fresh))
    upsert_post(wp_id, notes=joined)
    return len(fresh)

# ===== SNAPSMACK EOF =====
