"""`tw.py scoreboard` — the pinned counts thread, rewritten from the store.

Sean, via the PM, 25 December 2026: "a small tw.py command that rewrites that
same thread's body from the store (edit, never a new thread), run at the end
of sync-forum, with --dry-run and tests".

What must hold, each driven rather than read off the code:

  1. THE COUNTS ARE RIGHT, for every band and state, merged tickets, and the
     7-day window at its edges -- including a ticket reopened and closed again,
     which counts once, and one closed then reopened, which does not count.
  2. THE FORMAT IS THE AGREED ONE. Given the counts the hand-built first body
     carried, the composer produces that body byte for byte.
  3. DOOR OPEN IS A NUMBER, NEVER A DESCRIPTION: no ticket id or title reaches
     the body, and the body carries no markdown the forum would show raw.
  4. --dry-run SENDS NOTHING, and a missing or wrongly titled thread is
     REFUSED with no edit and no new thread.
  5. sync-forum CALLS IT LAST, and passes its own --dry-run down.

Every test uses a scratch store and a fake forum. None touches the live board
or the real store.

Run:  python -m pytest tools/ticket-wicket/tests/test_scoreboard.py -q

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import json
import os
import sys
from datetime import datetime, timedelta, timezone

import pytest

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if BASE not in sys.path:
    sys.path.insert(0, BASE)

SHARED = os.path.join(os.path.dirname(BASE), "_shared")
if SHARED not in sys.path:
    sys.path.insert(0, SHARED)

import tw                                            # noqa: E402
import snap_forum                                    # noqa: E402
from ticketwicket import model, store as storemod     # noqa: E402

NOW = datetime(2026, 12, 25, 10, 28)
# The same wall-clock moment, aware, in whatever zone the machine running the
# test is set to. The "as of" line is the machine's own clock labelled
# "Alberta time" and is never converted through a zone database, so on any
# machine both read 10:28.
AT = NOW.astimezone()
WEEK = timedelta(days=7)
SECOND = timedelta(seconds=1)

# The hand-built body of thread 987 as first published, and the counts it
# carried. The composer must give back exactly this.
V1_BODY = """TICKET SCOREBOARD, as of 25 December 2026, 10:28 Alberta time.

OPEN: 864

By band:
- LOSING WORK: 18
- DOOR OPEN: 58
- STOPPED: 44
- WORKING ROUND IT: 472
- WANTED: 272

By state:
- new: 534
- triaged: 258
- answered: 1
- waiting: 68
- blocked: 3

NOT OPEN:
- resolved: 164
- closed: 103
- withdrawn: 21. All 21 were merged into another ticket. One closed ticket was also merged, so 22 tickets in all were merged.

LAST 7 DAYS:
- opened: 96
- closed: 34. 29 were resolved, 4 closed and 1 withdrawn.

What the words mean:
- Open means not finished. It includes fixes that are built but not yet released.
- Band is how badly it hurts. LOSING WORK means data can be lost. DOOR OPEN is a security weakness, so it is counted here and never described. STOPPED means someone cannot do the thing. WORKING ROUND IT means there is a way around it. WANTED is a request.
- new means not yet looked at, triaged means banded, answered means the reporter has a reply, waiting means waiting on the person who reported it, and blocked means waiting on us, for a bug fix, a build or a decision.
- resolved means fixed. closed means finished with no more work to do. withdrawn means it was a duplicate or a mistake, and the original is still readable.

This post was written and counted by Claude, an AI agent, from the TICKET WICKET record.
"""

V1_COUNTS = {
    "open": 864,
    "band": {"LOSING WORK": 18, "DOOR OPEN": 58, "STOPPED": 44,
             "WORKING ROUND IT": 472, "WANTED": 272},
    "state": {"new": 534, "triaged": 258, "answered": 1, "waiting": 68,
              "blocked": 3, "resolved": 164, "closed": 103, "withdrawn": 21},
    "merged": {"resolved": 0, "closed": 1, "withdrawn": 21},
    "opened_7d": 96,
    "closed_7d": {"resolved": 29, "closed": 4, "withdrawn": 1},
}


# ── NO TEST HERE MAY REACH THE LIVE BOARD ────────────────────────────────────
#
# This happened while this file was being written, on 25 December 2026 at
# 10:34 Alberta time. --forum-url and --forum-key default to SNAPSMACK_FORUM_URL and
# SNAPSMACK_FORUM_KEY, the owner's machine exports both, and a test that
# meant "no forum URL" built its arguments through the real parser, got the
# live URL and key, found the real thread titled "Ticket scoreboard", and
# rewrote the public scoreboard with this file's fixture counts.
#
# So, for every test in this file: both variables are removed before any
# parser is built, and the real client is replaced by one that fails on
# construction. A test that wants a forum installs its own fake.

class _NoRealForum:
    def __init__(self, *a, **k):
        raise AssertionError("a test reached for the real forum client")


@pytest.fixture(autouse=True)
def _never_the_live_board(monkeypatch):
    monkeypatch.delenv("SNAPSMACK_FORUM_URL", raising=False)
    monkeypatch.delenv("SNAPSMACK_FORUM_KEY", raising=False)
    monkeypatch.setattr(tw.forummod, "Forum", _NoRealForum)


def test_the_guard_is_in_place():
    assert tw.forummod.Forum is _NoRealForum
    a = tw.build_parser().parse_args(["scoreboard"])
    assert a.forum_url == "" and a.forum_key == ""


# ── the scratch store ────────────────────────────────────────────────────────

def _db(tmp_path):
    return os.path.join(str(tmp_path), "tickets.db")


def _store(tmp_path):
    return storemod.Store(path=_db(tmp_path), actor=model.CLAUDE)


def _iso(when):
    return when.isoformat(timespec="seconds")


def _ticket(s, state, band=model.WANTED, created=NOW - timedelta(days=30),
            merged_into="", moves=(), title="a ticket"):
    """One ticket with a chosen state, band, creation time and audit history.

    moves is a list of (when, old, new) state changes, written as the store
    writes them: "state: 'old' -> 'new'".
    """
    t = s.create(title=title, body="Something about the archive page.")
    s.db.execute("UPDATE tickets SET state=?, band=?, created=?, merged_into=? "
                 "WHERE id=?", (state, band, _iso(created), merged_into, t.id))
    s.db.execute("UPDATE entries SET at=? WHERE ticket=?", (_iso(created), t.id))
    for when, old, new in moves:
        s.db.execute("INSERT INTO entries(ticket,at,author,kind,text,channel) "
                     "VALUES(?,?,?,?,?,?)",
                     (t.id, _iso(when), "claude", "audit",
                      f"state: {old!r} -> {new!r}", ""))
    s.db.commit()
    return t.id


def _counts(s):
    return tw.scoreboard_counts(s.queue(open_only=False), NOW)


# ── 1. the counts ────────────────────────────────────────────────────────────

def test_every_band_and_state_is_counted(tmp_path):
    s = _store(tmp_path)
    for band, state in zip(model.BANDS, sorted(model.OPEN_STATES)):
        _ticket(s, state, band)
    _ticket(s, model.NEW, model.STOPPED)
    _ticket(s, model.RESOLVED, model.STOPPED)
    _ticket(s, model.CLOSED, model.DOOR_OPEN)
    _ticket(s, model.WITHDRAWN, merged_into="SS-1001")
    c = _counts(s)
    s.close()

    assert c["open"] == 6
    assert c["band"] == {model.LOSING_WORK: 1, model.DOOR_OPEN: 1,
                         model.STOPPED: 2, model.WORKING_ROUND_IT: 1,
                         model.WANTED: 1}
    assert c["state"] == {"new": 2, "triaged": 1, "answered": 1, "waiting": 1,
                          "blocked": 1, "resolved": 1, "closed": 1, "withdrawn": 1}
    # A closed ticket's band is not an open band.
    assert sum(c["band"].values()) == c["open"]


def test_every_band_is_shown_even_when_empty(tmp_path):
    s = _store(tmp_path)
    _ticket(s, model.NEW, model.WANTED)
    body = tw.scoreboard_body(_counts(s), NOW)
    s.close()
    for band in model.BANDS:
        assert ("- " + band + ": ") in body, band
    assert "- LOSING WORK: 0" in body and "- DOOR OPEN: 0" in body
    for state in model.OPEN_STATES:
        assert ("- " + state + ": ") in body, state


def test_merged_is_counted_by_the_state_it_is_in(tmp_path):
    s = _store(tmp_path)
    _ticket(s, model.WITHDRAWN, merged_into="SS-1001")
    _ticket(s, model.WITHDRAWN, merged_into="SS-1001")
    _ticket(s, model.CLOSED, merged_into="SS-1002")
    _ticket(s, model.CLOSED)
    _ticket(s, model.RESOLVED)
    c = _counts(s)
    body = tw.scoreboard_body(c, NOW)
    s.close()
    assert c["merged"] == {"resolved": 0, "closed": 1, "withdrawn": 2}
    assert ("- withdrawn: 2. All 2 were merged into another ticket. One closed "
            "ticket was also merged, so 3 tickets in all were merged.") in body


def test_opened_window_edges(tmp_path):
    s = _store(tmp_path)
    _ticket(s, model.NEW, created=NOW - WEEK)               # on the edge: in
    _ticket(s, model.NEW, created=NOW - WEEK - SECOND)      # just outside
    _ticket(s, model.NEW, created=NOW - timedelta(hours=1))
    c = _counts(s)
    s.close()
    assert c["opened_7d"] == 2


def test_closed_window_edges(tmp_path):
    s = _store(tmp_path)
    _ticket(s, model.RESOLVED, moves=[(NOW - WEEK, "new", "resolved")])
    _ticket(s, model.RESOLVED, moves=[(NOW - WEEK - SECOND, "new", "resolved")])
    _ticket(s, model.CLOSED, moves=[(NOW - timedelta(days=1), "triaged", "closed")])
    c = _counts(s)
    s.close()
    assert c["closed_7d"] == {"resolved": 1, "closed": 1, "withdrawn": 0}


def test_reopened_then_reclosed_counts_once_under_its_state_now(tmp_path):
    s = _store(tmp_path)
    _ticket(s, model.CLOSED, moves=[
        (NOW - timedelta(days=3), "new", "resolved"),
        (NOW - timedelta(days=2), "resolved", "triaged"),
        (NOW - timedelta(days=1), "triaged", "closed"),
    ])
    # Closed long ago, reopened, closed again this week: in.
    _ticket(s, model.RESOLVED, moves=[
        (NOW - timedelta(days=20), "new", "resolved"),
        (NOW - timedelta(days=10), "resolved", "blocked"),
        (NOW - timedelta(days=2), "blocked", "resolved"),
    ])
    # Closed this week and reopened since: open now, so not closed.
    _ticket(s, model.TRIAGED, moves=[
        (NOW - timedelta(days=2), "new", "resolved"),
        (NOW - timedelta(days=1), "resolved", "triaged"),
    ])
    c = _counts(s)
    s.close()
    assert c["closed_7d"] == {"resolved": 1, "closed": 1, "withdrawn": 0}


def test_a_move_between_two_closed_states_is_not_a_closing(tmp_path):
    s = _store(tmp_path)
    _ticket(s, model.CLOSED, moves=[
        (NOW - timedelta(days=20), "new", "resolved"),
        (NOW - timedelta(days=1), "resolved", "closed"),
    ])
    c = _counts(s)
    s.close()
    assert sum(c["closed_7d"].values()) == 0


def test_a_merge_is_read_from_the_stores_own_audit_text(tmp_path):
    """Store.merge writes the state change among other changes on one line."""
    s = _store(tmp_path)
    keep = s.create(title="kept", body="The archive page will not load.")
    gone = s.create(title="dupe", body="The archive page will not load.")
    s.merge(gone.id, keep.id)
    c = tw.scoreboard_counts(s.queue(open_only=False), datetime.now())
    s.close()
    assert c["closed_7d"]["withdrawn"] == 1
    assert c["merged"]["withdrawn"] == 1


# ── 2. the agreed format ────────────────────────────────────────────────────

def test_the_composer_reproduces_the_agreed_body_exactly():
    assert tw.scoreboard_body(V1_COUNTS, AT) == V1_BODY


def test_the_as_of_line_uses_the_day_without_a_leading_zero():
    body = tw.scoreboard_body(V1_COUNTS, datetime(2027, 1, 5, 9, 7))
    assert body.splitlines()[0] == "TICKET SCOREBOARD, as of 5 January 2027, 09:07 Alberta time."


# Alberta has been on UTC-6 all year since 1 November 2026. A zone database
# older than that law gives UTC-7 for America/Edmonton in January, so the
# line must print the machine's own clock and never convert through one.

def test_an_aware_local_time_keeps_its_own_clock_digits():
    """A January 2027 instant, given as Alberta's UTC-6 and as the machine's
    own zone: the line shows the hour and minute it was given, labelled
    Alberta time. A zone database that predates the law would say 09:28 for
    the first; so would astimezone() on the owner's machine (measured)."""
    utc6 = datetime(2027, 1, 15, 10, 28, tzinfo=timezone(timedelta(hours=-6)))
    assert tw._as_of_text(utc6) == "15 January 2027, 10:28 Alberta time"
    jan = datetime(2027, 1, 15, 10, 28).astimezone()     # machine-local, aware
    assert tw._as_of_text(jan) == "15 January 2027, 10:28 Alberta time"


def test_a_naive_time_is_printed_as_it_stands():
    """cmd_scoreboard's default is datetime.now(), naive machine-local."""
    for naive in (datetime(2027, 1, 15, 10, 28), datetime(2027, 7, 15, 10, 28)):
        assert tw._as_of_text(naive) == f"{naive.day} {naive:%B %Y}, 10:28 Alberta time"


def test_the_heading_renders_with_no_zone_database_at_all(monkeypatch):
    """If anything on the scoreboard path reached for zoneinfo, this would
    raise. The heading and the counts still come out."""
    import zoneinfo

    def _refuse(*a, **k):
        raise AssertionError("the scoreboard reached for a zone database")
    monkeypatch.setattr(zoneinfo, "ZoneInfo", _refuse)
    body = tw.scoreboard_body(tw.scoreboard_counts([], AT), AT)
    assert body.splitlines()[0] == \
        "TICKET SCOREBOARD, as of 25 December 2026, 10:28 Alberta time."
    body = tw.scoreboard_body(tw.scoreboard_counts([], NOW), NOW)
    assert body.splitlines()[0] == \
        "TICKET SCOREBOARD, as of 25 December 2026, 10:28 Alberta time."
    assert " MT" not in body


def test_counts_compare_on_the_store_s_naive_local_clock(tmp_path):
    """The store writes naive machine-local times. now, naive or aware, is
    compared on that clock by its own hour and minute: a ticket made now is
    opened in the last 7 days, and is not once 7 days and a minute pass."""
    s = _store(tmp_path)
    t = s.create(title="fresh", body="The archive page will not load.")
    tickets = s.queue(open_only=False)
    s.close()
    made = datetime.fromisoformat(t.created)
    assert made.tzinfo is None                       # the store writes naive
    for now in (made, made.astimezone(),
                made.replace(tzinfo=timezone(timedelta(hours=-6)))):
        assert tw.scoreboard_counts(tickets, now)["opened_7d"] == 1, now
        assert tw.scoreboard_counts(tickets, now + WEEK)["opened_7d"] == 1, now
        assert tw.scoreboard_counts(tickets, now + WEEK + SECOND)["opened_7d"] == 0, now


def test_the_seven_day_closed_line_reads_for_one_and_for_none():
    c = json.loads(json.dumps(V1_COUNTS))
    c["closed_7d"] = {"resolved": 1, "closed": 0, "withdrawn": 0}
    assert "- closed: 1. 1 was resolved.\n" in tw.scoreboard_body(c, NOW)
    c["closed_7d"] = {"resolved": 0, "closed": 0, "withdrawn": 0}
    assert "- closed: 0.\n" in tw.scoreboard_body(c, NOW)


# ── 3. nothing described, nothing the forum would show raw ──────────────────

def test_door_open_never_leaks_a_title_or_an_id(tmp_path):
    s = _store(tmp_path)
    ids = [_ticket(s, model.NEW, model.DOOR_OPEN, title="XYZZY-SECRET-HOLE"),
           _ticket(s, model.TRIAGED, model.DOOR_OPEN, title="PLUGH-OPEN-PORT"),
           _ticket(s, model.RESOLVED, model.DOOR_OPEN, title="FROTZ-FIXED-HOLE",
                   moves=[(NOW - timedelta(days=1), "new", "resolved")])]
    body = tw.scoreboard_body(_counts(s), NOW)
    s.close()
    assert "- DOOR OPEN: 2" in body
    for needle in ["XYZZY", "PLUGH", "FROTZ", "SS-"] + ids:
        assert needle not in body, needle


def test_the_body_has_no_markdown_and_passes_the_real_shape_check(tmp_path):
    s = _store(tmp_path)
    _ticket(s, model.NEW, model.STOPPED)
    for body in (tw.scoreboard_body(_counts(s), NOW), V1_BODY):
        assert "**" not in body
        assert snap_forum.body_shape_complaints(body) == []
    s.close()


# ── 4. the command: dry run, refusals, the edit ─────────────────────────────

class _FakeForum:
    """Records every call. Has no post or reply: if the scoreboard ever tried
    to make a thread, it would fail loudly rather than quietly succeed."""

    calls = []
    title = tw.SCOREBOARD_TITLE
    body = ""
    missing = False

    def __init__(self, *a, **k):
        pass

    def thread(self, tid):
        type(self).calls.append(("thread", tid))
        if type(self).missing:
            raise tw.forummod.ForumError("404 Not Found: no such thread")
        return {"thread": {"id": tid, "title": type(self).title,
                           "body": type(self).body}, "replies": []}

    def edit_thread(self, tid, body):
        type(self).calls.append(("edit", tid, body))


def _forum(monkeypatch, **state):
    class F(_FakeForum):
        calls = []
    for k, v in state.items():
        setattr(F, k, v)
    monkeypatch.setattr(tw.forummod, "Forum", F)
    return F


def _sb_args(tmp_path, *extra, url=True):
    argv = []
    if url:
        argv += ["--forum-url", "https://forum.test", "--forum-key", "test-key"]
    argv += ["--db", _db(tmp_path), "scoreboard", *extra]
    return tw.build_parser().parse_args(argv)


def _seed(tmp_path):
    s = _store(tmp_path)
    _ticket(s, model.NEW, model.STOPPED)
    s.close()


def test_parser_defaults_to_the_named_thread(tmp_path):
    a = _sb_args(tmp_path)
    assert a.thread == tw.SCOREBOARD_THREAD == 987 and a.dry_run is False
    assert _sb_args(tmp_path, "--thread", "12").thread == 12


def test_dry_run_sends_nothing(tmp_path, monkeypatch, capsys):
    _seed(tmp_path)
    F = _forum(monkeypatch)
    rc = tw.cmd_scoreboard(_sb_args(tmp_path, "--dry-run"), now=AT)
    out = capsys.readouterr().out
    assert rc == 0
    assert F.calls == [("thread", 987)], F.calls      # one read, no edit
    assert "DRY RUN - nothing was sent" in out
    assert "TICKET SCOREBOARD, as of 25 December 2026, 10:28 Alberta time." in out


def test_dry_run_without_a_forum_does_not_even_construct_one(tmp_path, monkeypatch, capsys):
    _seed(tmp_path)

    def _boom(*a, **k):
        raise AssertionError("a forum client was made on an offline dry run")
    monkeypatch.setattr(tw.forummod, "Forum", _boom)
    rc = tw.cmd_scoreboard(_sb_args(tmp_path, "--dry-run", url=False), now=NOW)
    assert rc == 0
    assert "title not checked" in capsys.readouterr().out


def test_a_missing_thread_is_refused_and_nothing_is_made(tmp_path, monkeypatch, capsys):
    _seed(tmp_path)
    F = _forum(monkeypatch, missing=True)
    rc = tw.cmd_scoreboard(_sb_args(tmp_path), now=NOW)
    err = capsys.readouterr().err
    assert rc == 1
    assert [c[0] for c in F.calls] == ["thread"], F.calls
    assert "REFUSING THE SCOREBOARD" in err and "never creates" in err


def test_a_wrongly_titled_thread_is_refused(tmp_path, monkeypatch, capsys):
    _seed(tmp_path)
    F = _forum(monkeypatch, title="SS-1042: some ticket")
    rc = tw.cmd_scoreboard(_sb_args(tmp_path), now=NOW)
    assert rc == 1
    assert [c[0] for c in F.calls] == ["thread"], F.calls
    assert "'SS-1042: some ticket'" in capsys.readouterr().err


def test_a_wrong_title_is_refused_on_a_dry_run_too(tmp_path, monkeypatch):
    _seed(tmp_path)
    F = _forum(monkeypatch, title="Something else")
    assert tw.cmd_scoreboard(_sb_args(tmp_path, "--dry-run"), now=NOW) == 1
    assert [c[0] for c in F.calls] == ["thread"]


def test_a_real_run_edits_that_thread_with_the_composed_body(tmp_path, monkeypatch):
    _seed(tmp_path)
    F = _forum(monkeypatch, body="TICKET SCOREBOARD, as of yesterday.\n\nOPEN: 0\n")
    rc = tw.cmd_scoreboard(_sb_args(tmp_path, "--thread", "55"), now=AT)
    assert rc == 0
    edits = [c for c in F.calls if c[0] == "edit"]
    assert len(edits) == 1 and edits[0][1] == 55
    assert edits[0][2].startswith("TICKET SCOREBOARD, as of 25 December 2026, 10:28 Alberta time.")
    assert "- STOPPED: 1" in edits[0][2]


def test_a_body_that_differs_only_in_its_time_is_left_alone(tmp_path, monkeypatch, capsys):
    _seed(tmp_path)
    s = _store(tmp_path)
    earlier = NOW - timedelta(minutes=30)
    old = tw.scoreboard_body(tw.scoreboard_counts(s.queue(open_only=False), earlier), earlier)
    s.close()
    F = _forum(monkeypatch, body=old)
    rc = tw.cmd_scoreboard(_sb_args(tmp_path, "--json"), now=NOW)
    assert rc == 0
    assert [c[0] for c in F.calls] == ["thread"], F.calls
    assert json.loads(capsys.readouterr().out)["status"] == "unchanged"


def test_a_real_run_without_a_forum_url_refuses(tmp_path, monkeypatch):
    _seed(tmp_path)
    assert tw.cmd_scoreboard(_sb_args(tmp_path, url=False), now=NOW) == 2


# ── a refused edit, run on its own, is one line and a non-zero exit ─────────

def test_a_refused_edit_is_one_line_not_a_traceback(tmp_path, monkeypatch, capsys):
    _seed(tmp_path)
    F = _forum(monkeypatch, body="TICKET SCOREBOARD, as of yesterday.\n\nOPEN: 0\n")

    def _refuse(self, tid, body):
        type(self).calls.append(("edit", tid, body))
        raise tw.forummod.ForumError("403 from the forum. If posting, this key "
                                     "is probably not a mod key. {\"error\":\"FORBIDDEN\"}")
    monkeypatch.setattr(F, "edit_thread", _refuse)
    rc = tw.main(["--forum-url", "https://forum.test", "--forum-key", "k",
                  "--db", _db(tmp_path), "scoreboard"])
    err = capsys.readouterr().err
    assert rc == 1
    assert err.strip().count("\n") == 0, err
    assert err.startswith("SCOREBOARD NOT EDITED - the forum refused the edit "
                          "of thread 987: 403 from the forum."), err
    assert "Traceback" not in err


def test_an_unreachable_forum_on_edit_is_one_line_too(tmp_path, monkeypatch, capsys):
    _seed(tmp_path)
    F = _forum(monkeypatch, body="old\n")

    def _gone(self, tid, body):
        raise TimeoutError("timed out")
    monkeypatch.setattr(F, "edit_thread", _gone)
    rc = tw.main(["--forum-url", "https://forum.test", "--forum-key", "k",
                  "--db", _db(tmp_path), "scoreboard"])
    err = capsys.readouterr().err
    assert rc == 1 and err.strip().count("\n") == 0, err
    assert err.endswith(": timed out\n"), err


def test_standalone_process_exits_non_zero_with_no_traceback(tmp_path):
    """The real command in its own process, against a fake forum on this
    machine's loopback that serves the scoreboard thread and refuses the
    PATCH with 403 -- the whole path: urllib, ForumError, main(), exit code."""
    import subprocess
    import threading
    from http.server import BaseHTTPRequestHandler, HTTPServer

    _seed(tmp_path)
    seen = []

    class H(BaseHTTPRequestHandler):
        def log_message(self, *a):
            pass

        def _send(self, code, payload):
            data = json.dumps(payload).encode()
            self.send_response(code)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)

        def do_GET(self):
            seen.append(("GET", self.path))
            self._send(200, {"thread": {"id": 987, "title": tw.SCOREBOARD_TITLE,
                                        "body": "old\n"}, "replies": []})

        def do_PATCH(self):
            self.rfile.read(int(self.headers.get("Content-Length") or 0))
            seen.append(("PATCH", self.path))
            self._send(403, {"error": "FORBIDDEN"})

    srv = HTTPServer(("127.0.0.1", 0), H)
    t = threading.Thread(target=srv.serve_forever, daemon=True)
    t.start()
    try:
        env = dict(os.environ)          # the conftest guard already took the live pair out
        assert "SNAPSMACK_FORUM_URL" not in env and "SNAPSMACK_FORUM_KEY" not in env
        r = subprocess.run(
            [sys.executable, os.path.join(BASE, "tw.py"),
             "--forum-url", f"http://127.0.0.1:{srv.server_port}/api/forum/",
             "--forum-key", "test-key", "--db", _db(tmp_path), "scoreboard"],
            capture_output=True, text=True, timeout=60, env=env)
    finally:
        srv.shutdown()
        srv.server_close()
    assert seen == [("GET", "/api/forum/threads/987"),
                    ("PATCH", "/api/forum/threads/987")], seen
    assert r.returncode == 1, (r.returncode, r.stdout, r.stderr)
    assert "Traceback" not in r.stderr, r.stderr
    assert r.stderr.strip().count("\n") == 0, r.stderr
    assert r.stderr.startswith("SCOREBOARD NOT EDITED - the forum refused the "
                               "edit of thread 987: 403 from the forum."), r.stderr


# ── 5. sync-forum runs it last ──────────────────────────────────────────────

def _sync_args(tmp_path, **over):
    ns = tw.build_parser().parse_args(["sync-forum"])
    ns.db = _db(tmp_path)
    ns.as_who = model.CLAUDE
    ns.forum_url = "https://forum.test"
    ns.forum_key = "test-key"
    ns.json = True
    for k, v in over.items():
        setattr(ns, k, v)
    return ns


def _sync_fixture(tmp_path, monkeypatch):
    s = _store(tmp_path)
    s.create(title="new one", body="The archive page takes a long time to open.")
    done = s.create(title="fixed", body="The borders went missing on the archive.")
    s.update(done.id, state=model.RESOLVED, forum_thread=79)
    s.close()
    calls = []
    monkeypatch.setattr(tw, "cmd_post", lambda a: calls.append("post") or 0)
    monkeypatch.setattr(tw, "cmd_reply", lambda a: calls.append("reply") or 0)
    monkeypatch.setattr(tw, "cmd_deliver_forum",
                        lambda a: calls.append("deliver") or 0)

    def _sb(a):
        calls.append(("scoreboard", a.dry_run, a.thread))
        print(json.dumps({"status": "dry-run" if a.dry_run else "edited"}))
        return 0
    monkeypatch.setattr(tw, "cmd_scoreboard", _sb)
    return calls


def test_sync_forum_calls_the_scoreboard_last(tmp_path, monkeypatch, capsys):
    calls = _sync_fixture(tmp_path, monkeypatch)
    rc = tw.cmd_sync_forum(_sync_args(tmp_path))
    assert rc == 0
    assert {"post", "deliver", "reply"} <= set(calls[:-1]), calls
    assert calls[-1] == ("scoreboard", False, tw.SCOREBOARD_THREAD), calls
    assert [c for c in calls if isinstance(c, tuple)] == [calls[-1]]
    assert json.loads(capsys.readouterr().out)["scoreboard"] == "edited"


def test_sync_forum_dry_run_makes_the_scoreboard_a_dry_run(tmp_path, monkeypatch, capsys):
    calls = _sync_fixture(tmp_path, monkeypatch)
    _forum(monkeypatch)             # the dry run reads the threads it plans for
    rc = tw.cmd_sync_forum(_sync_args(tmp_path, dry_run=True))
    assert rc == 0
    assert calls[-1] == ("scoreboard", True, tw.SCOREBOARD_THREAD), calls
    assert json.loads(capsys.readouterr().out)["scoreboard"] == "dry-run"


def test_sync_forum_reports_a_scoreboard_failure_and_exits_non_zero(
        tmp_path, monkeypatch, capsys):
    _sync_fixture(tmp_path, monkeypatch)

    def _refuses(a):
        print("REFUSING THE SCOREBOARD - thread 987 could not be read", file=sys.stderr)
        return 1
    monkeypatch.setattr(tw, "cmd_scoreboard", _refuses)
    rc = tw.cmd_sync_forum(_sync_args(tmp_path))
    out = json.loads(capsys.readouterr().out)
    assert rc == 1
    assert out["scoreboard"].startswith("FAILED: REFUSING THE SCOREBOARD")

# ===== SNAPSMACK EOF =====
