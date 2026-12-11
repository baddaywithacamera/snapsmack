"""SYBU batch scheduling: turn a start time and a gap into each row's publish time.

Times are SITE time, which is UTC on every SNAPSMACK site today (the CMS does
not apply its time zone setting yet). A post sent with a future date goes up
now, published, and the site holds it back until that time: photo blogs read
img_date, GRAMOFSMACK reads the post's created_at; the fediverse sweep also
waits for the date. '' means "post now".

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

from __future__ import annotations

import datetime as _dt
import re

SLOT_FORMAT = "%Y-%m-%d %H:%M:%S"
UNITS = {"minutes": 60, "hours": 3600, "days": 86400}
_SLOT_RE = re.compile(r"^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$")


def valid_slot(value: str) -> bool:
    """A publish time the site accepts: '' (now) or 'YYYY-MM-DD HH:MM:SS' that parses."""
    if value == "":
        return True
    if not isinstance(value, str) or not _SLOT_RE.match(value):
        return False
    try:
        _dt.datetime.strptime(value, SLOT_FORMAT)
    except ValueError:
        return False
    return True


def plan(rows, start: _dt.datetime, gap_seconds: int) -> list[str]:
    """Publish time for each row, in queue order.

    rows: sequence of (selected, manual_time). Selected rows take start, start+gap,
    start+2*gap... in order. A row with a manual time keeps it and still uses its
    slot, so the rows after it do not move. Unselected rows get ''.
    """
    if gap_seconds < 0:
        raise ValueError("The gap between posts cannot be negative.")
    out, k = [], 0
    for selected, manual in rows:
        if not selected:
            out.append("")
            continue
        if manual and valid_slot(manual):
            out.append(manual)
        else:
            out.append((start + _dt.timedelta(seconds=gap_seconds * k)).strftime(SLOT_FORMAT))
        k += 1
    return out


def summary(times, now: _dt.datetime | None = None) -> str:
    """One plain line about the scheduled times, e.g. '14 posts: first ..., last ...'."""
    slots = sorted(t for t in times if t)
    if not slots:
        return "Nothing scheduled: selected posts go up now."
    fmt = lambda s: _dt.datetime.strptime(s, SLOT_FORMAT).strftime("%a %d %b %H:%M")
    line = f"{len(slots)} post{'s' if len(slots) != 1 else ''}: first {fmt(slots[0])}, last {fmt(slots[-1])} (site time, UTC)"
    now = now or _dt.datetime.now(_dt.timezone.utc).replace(tzinfo=None)
    past = sum(1 for s in slots if _dt.datetime.strptime(s, SLOT_FORMAT) <= now)
    if past:
        line += f". {past} of them {'is' if past == 1 else 'are'} already past and will appear at once"
    return line

# ===== SNAPSMACK EOF =====
