"""TICKET WICKET — command line.

Sean: "the support tools need to have a CLI that you can slot into and work with
without needing me" and "Be sure to include CLI for yourself and CODEX".

So --as claude | chatgpt | sean | assistant is on every command, and the store
stamps it on everything. Everyone signs as themselves; nobody signs as another.

    tw queue                      what needs attention, worst band first
    tw show SS-1042               one ticket, whole history
    tw new --title "..."          open a ticket
    tw triage SS-1042 --security --usability stopped --affected 3
    tw amend SS-1042 --body-file draft.txt   new body text; the state stays
    tw post SS-1042               put it in the tracking forum (anonymised)
    tw reply SS-1042 --text "..." QUEUE a reply. does not send.
    tw ack SS-1042                queue the fixed acknowledgement
    tw escalate SS-1042 --why     hand to Sean, by name
    tw state SS-1042 --resolved
    tw link SS-1042 --build 0.7.901D
    tw merge SS-1042 --into SS-1037
    tw stale                      what is past the clock for its band
    tw outbox                     what is waiting to go out
    tw mod-check                  does my forum key have the role it needs?

THERE IS NO `tw send`. The CLI queues; a separate armed sender delivers. A
compromised CLI — or a Claude talked into something by a malicious support
message — can write a bad draft and cannot deliver one.

THERE IS NO `tw delete`. close, withdraw, merge. (GL-6.)

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import argparse
import json
import os
import re
import sys
import io
import contextlib
from datetime import datetime, timedelta

BASE = os.path.dirname(os.path.abspath(__file__))
if BASE not in sys.path:
    sys.path.insert(0, BASE)

from ticketwicket import agent, anonymise, forum as forummod, model, store as storemod
import snap_forum                      # noqa: E402  (forum.py put it on the path)


def _store(args):
    return storemod.Store(path=args.db, actor=args.as_who)


def _out(args, payload, text):
    if getattr(args, "json", False):
        print(json.dumps(payload, indent=2, default=str))
    else:
        print(text)


def _line(t) -> str:
    pulse = " [PULSE]" if t.pulse else ""
    thread = f" forum#{t.forum_thread}" if t.forum_thread else ""
    return f"  {t.id:<9} {t.band:<17} {t.state:<9} {t.title[:52]}{pulse}{thread}"


def cmd_queue(args):
    if not args.compact and (args.page is not None or args.limit is not None):
        print("Queue pagination requires --compact.", file=sys.stderr)
        return 2
    page = args.page if args.page is not None else 1
    limit = args.limit if args.limit is not None else 25
    if page < 1 or not 1 <= limit <= 50:
        print("Use a page of at least 1 and a page size from 1 to 50.", file=sys.stderr)
        return 2

    s = _store(args)
    tickets = s.queue(open_only=not args.all)
    if args.band:
        tickets = [t for t in tickets if t.band == args.band.upper()]
    if args.compact:
        start = (page - 1) * limit
        stop = start + limit
        rows = [
            {"id": t.id, "state": t.state, "band": t.band, "title": t.title[:240]}
            for t in tickets[start:stop]
        ]
        next_page = page + 1 if stop < len(tickets) else None
        payload = {"tickets": rows, "total": len(tickets), "page": page,
                   "limit": limit, "next_page": next_page}
        lines = [f"{len(tickets)} tickets, page {page}", ""]
        lines += [f"  {row['id']}  {row['band']}  {row['state']}  {row['title']}"
                  for row in rows]
        if next_page is not None:
            lines.extend(["", f"Next page: {next_page}"])
        _out(args, payload, "\n".join(lines))
        return 0

    text = "\n".join([f"{len(tickets)} tickets", ""] + [_line(t) for t in tickets])
    _out(args, [t.public_dict() for t in tickets], text or "Nothing open.")
    return 0


def cmd_show(args):
    s = _store(args)
    t = s.get(args.id)
    if not t:
        print(f"No such ticket: {args.id}", file=sys.stderr); return 2
    lines = [
        f"{t.id}  {t.band}  {t.state}" + ("  [PULSE]" if t.pulse else ""),
        f"  {t.title}", "",
        t.body or "(no public description yet)", "",
        f"  opened {t.created}   updated {t.updated}",
        f"  affected {t.affected}   usability {t.usability}"
        f"   security {t.security}   data at risk {t.data_at_risk}",
    ]
    if t.forum_thread:
        lines.append(f"  forum thread {t.forum_thread}")
    if t.merged_into:
        lines.append(f"  merged into {t.merged_into}")
    if t.links:
        lines.append("  links: " + ", ".join(f"{k}={v}" for k, v in t.links.items()))
    if args.private:
        lines += ["", "PRIVATE — never posted:",
                  f"  reporter: {t.reporter or '(none)'} via {t.reporter_channel or '-'}",
                  f"  original: {(t.original or '')[:400]}"]
    lines += ["", "History:"]
    for e in t.entries:
        lines.append(f"  {e.at}  {e.author:<9} {e.kind:<9} {e.text[:70]}")
    _out(args, t.public_dict(), "\n".join(lines))
    return 0


def _body_from_args(args):
    """The body text, from --body or --body-file.

    SS-1133. --body puts the WHOLE body on the command line, and Windows caps
    a command line near 32767 characters. SS-1013's body is 30149 and was
    already unamendable: the attempt raised an OS exception part-way through,
    which is worse than a refusal, because a caller that does not check its
    exit status loses the text and reports success. On a record-keeping tool a
    silent loss is the worst available failure -- the ticket looks updated, the
    evidence is gone, and nobody knows to look.

    The tickets that most need updating are the longest ones: the audit tickets
    where evidence accumulates. Those are exactly the ones the limit refuses.

    --body-file was already documented before it existed: the wrapped-line
    refusal in cmd_triage tells the reader to run `--body-file draft.txt`. This
    makes that true. `tw reply` has carried --text-file all along, so the
    pattern is the tool's own.
    """
    path = getattr(args, "body_file", "") or ""
    if path:
        if getattr(args, "body", ""):
            print("Pass --body or --body-file, not both.", file=sys.stderr)
            raise SystemExit(2)
        with open(path, encoding="utf-8") as fh:
            return fh.read()
    return getattr(args, "body", "") or ""


def cmd_new(args):
    s = _store(args)
    t = s.create(title=args.title, body=_body_from_args(args), reporter=args.reporter,
                 reporter_channel=args.channel, original=args.original,
                 security=args.security, data_at_risk=args.data_at_risk,
                 usability=args.usability, affected=args.affected, pulse=args.pulse)
    _out(args, t.public_dict(), f"{t.id} opened as {t.band}")
    return 0


def cmd_triage(args):
    s = _store(args)
    fields = {}
    if args.security: fields["security"] = True
    if args.data_at_risk: fields["data_at_risk"] = True
    if args.usability: fields["usability"] = args.usability
    if args.affected is not None: fields["affected"] = args.affected
    if args.pulse: fields["pulse"] = True
    _triage_body = _body_from_args(args)
    if _triage_body: fields["body"] = _triage_body
    fields["state"] = model.TRIAGED
    t = s.update(args.id, **fields)
    note = f"{t.id} is {t.band}"
    if t.pulse:
        note += "\n  PULSE set. Nothing auto-sends on this ticket now (GL-4)."
    _out(args, t.public_dict(), note)
    return 0


def cmd_amend(args):
    """Replace a ticket's body without touching its state.

    SS-1125. `tw triage --body` was the only way to write a body, and triage
    also sets the state to TRIAGED: adding a note to a resolved ticket moved
    it back to triaged, and a new ticket was triaged as a side effect of
    being written to, with nothing in the output to say so. On a store whose
    states are published on the board, that is drift nobody asked for.
    """
    s = _store(args)
    body = _body_from_args(args)
    if not body.strip():
        print("Nothing to write: pass --body or --body-file.", file=sys.stderr)
        return 2
    before = s.get(args.id)
    if before is None:
        print(f"No such ticket: {args.id}", file=sys.stderr)
        return 2
    t = s.update(args.id, body=body)
    _out(args, t.public_dict(), f"{t.id} body updated; state stays {t.state}")
    return 0


def cmd_post(args):
    """Put the ticket in the tracking forum. Anonymised, and refused if not."""
    s = _store(args)
    t = s.get(args.id)
    if not t:
        print(f"No such ticket: {args.id}", file=sys.stderr); return 2

    body = anonymise.forum_post(t)
    problems = anonymise.post_problems(t, s.path)
    if problems:
        print("REFUSING TO POST — this ticket still identifies someone:\n  "
              + "\n  ".join(problems)
              + "\n\nTickets never contain info that identifies who submitted them. "
                "Rewrite the body about the problem, not the person.", file=sys.stderr)
        return 1

    # ALREADY ON THE BOARD? THEN THIS WOULD BE A SECOND COPY.
    #
    # On 29 October 2026 this command created three duplicate threads in one
    # evening -- SS-1006 (48 and 89), SS-1033 (71 and 87) and SS-1064 (86 and
    # 93) -- because it posts unconditionally and then OVERWRITES forum_thread
    # with the new id. So the ticket stopped pointing at the thread that had
    # the reply history, and the board showed the same ticket twice. The owner
    # noticed the board before anyone noticed the duplicates.
    #
    # I wrote down that this needed a guard and then did it once more an hour
    # later, which is the argument for the guard rather than for being careful.
    # `reply` is what updates a ticket that is already published.
    # WILL THE FORUM RENDER IT THE WAY IT READS HERE?
    #
    # Thread 94 answered that. It went up hard-wrapped at ~72 columns, the
    # renderer honours every newline, and Sean's screenshot showed a stack of
    # short ragged lines with a gap under each. 21 of the 49 threads already on
    # the board are like that. Checked on the COMPOSED post, because the
    # template contributes to it as much as the ticket body does.
    shape = snap_forum.body_shape_complaints(body)
    if shape and args.unwrap:
        body = snap_forum.unwrap_body(body)
        shape = snap_forum.body_shape_complaints(body)
    if shape:
        print("REFUSING TO POST — the forum would not render this the way it "
              "reads here:\n\n  " + "\n\n  ".join(shape)
              + "\n\nNothing has been posted. The stored ticket is unchanged."
              + ("" if args.unwrap else
                 "\n\nPass --unwrap to join the wrapped lines for this post, "
                 "or rewrite the body properly:\n"
                 "    tw.py --as <you> triage " + str(t.id) + " --body-file draft.txt"),
              file=sys.stderr)
        return 1

    # WILL THE FORUM ACCEPT IT AT ALL?
    #
    # It rejects a body over 20,000 characters with 400 BODY_TOO_LONG, and
    # nothing here knew that until a bulk sync hit it live: SS-1013 is 31,062
    # characters, SS-1114 is 31,960, SS-1073 is 20,293. The server is the only
    # thing that was enforcing it, so the failure arrived as an unhandled
    # HTTPError in the middle of a run that had already created 20 threads.
    #
    # Checked on the COMPOSED body, like the shape check above, because the
    # template counts toward the limit too -- SS-1095's body is 15,857 and the
    # composed post is longer than that.
    if len(body) > FORUM_BODY_LIMIT:
        print("REFUSING TO POST — the forum rejects a body over "
              f"{FORUM_BODY_LIMIT:,} characters and this one composes to "
              f"{len(body):,}.\n"
              f"\nNothing has been posted. The stored ticket is unchanged, and "
              f"its full text is still in the store for whoever needs it.\n"
              f"\nShorten the PUBLIC body to the problem and what it means for "
              f"the owner; the investigation belongs in the ticket's entry log, "
              f"not in the post:\n"
              f"    tw.py --as <you> triage {t.id} --body-file shorter.txt",
              file=sys.stderr)
        return 1

    existing = getattr(t, "forum_thread", 0) or 0
    if existing and not args.again:
        print(f"REFUSING TO POST — {t.id} is already forum thread {existing}.\n"
              f"\nPosting again creates a SECOND thread for the same ticket and "
              f"repoints the ticket at the copy, leaving the original and its "
              f"replies orphaned.\n"
              f"\nTo add to the existing thread:\n"
              f"    tw.py --as <you> reply {t.id} --text \"...\"\n"
              f"\nIf a second thread is genuinely wanted, pass --again.",
              file=sys.stderr)
        return 1

    if args.dry_run or not args.forum_url:
        _out(args, {"would_post": body, "posted": False},
             "DRY RUN — would post:\n\n" + body
             + "\n\n(no --forum-url given, or --dry-run)")
        return 0

    f = forummod.Forum(args.forum_url, args.forum_key)
    cat = _board_id(f, args.board)
    if not cat:
        message = [
            "REFUSING TO POST - there is no board called "
            + repr(args.board) + ".",
            "",
            "This command LOOKS UP the board and never creates one. On",
            "17 October it defaulted to a board named 'Tickets', the forum",
            "did not have one, and ensure_board invented it: a board nobody",
            "asked for, sorted above every real board because it was created",
            "without a sort order. The owner found it on his own board list",
            "twelve days later.",
            "",
            "Creating a board is a deliberate act someone types:",
            "    fc.py board-new " + repr(args.board) + " --sort N",
            "",
            "Or pass --board with the name of a board that exists.",
        ]
        print("\n".join(message), file=sys.stderr)
        return 1
    thread_id = f.post_ticket(cat, anonymise.post_title(t), body)
    s.update(t.id, forum_thread=thread_id)
    s.add_entry(t.id, "post", f"posted to forum thread {thread_id}", "forum")
    _out(args, {"thread": thread_id, "posted": True},
         f"Posted {t.id} as forum thread {thread_id}")
    return 0


def _board_id(forum, name: str) -> int:
    """The id of an EXISTING board, or 0.

    Deliberately not snap_forum.ensure_board, which creates on a miss. A
    publishing tool must not be able to invent a board: AGENTS.md names one
    board for tickets, and anything else is a typo or a drifted default, not an
    instruction to make somewhere new to put things.
    """
    return forummod.board_id(forum, name)


def _title_is_for_ticket(title, ticket_id):
    """True only when a thread title names THIS ticket as a WHOLE id.

    The board search is a prefix query: searching SS-1 returns SS-1, SS-12,
    SS-100... A bare startswith() backfilled SS-1's thread id from an SS-12
    thread and misrouted every later delivery for SS-1 (Muse, 989D pass). The id
    must be followed by a boundary -- end of string, or a non-word character --
    never another digit or letter.
    """
    title = (title or "").strip()
    if not title.startswith(ticket_id):
        return False
    rest = title[len(ticket_id):]
    return rest == "" or not (rest[0].isalnum() or rest[0] in "-_")


def _find_thread(f, ticket_id):
    """The thread on the board titled for this ticket, or 0. Raises if the board
    cannot be asked. Reads only."""
    data = f.search(ticket_id)
    items = (data.get("threads") or data.get("items") or data.get("results")
             or (data if isinstance(data, list) else []))
    for th in items:
        if _title_is_for_ticket(th.get("title"), ticket_id):
            tid = int(th.get("id") or 0)
            if tid > 0:
                return tid
    return 0


def _resolve_thread(s, f, ticket_id):
    """The ticket's forum thread id, backfilling the store when the DB lost it.

    A ticket published through FORUM CLI or by another seat never wrote its
    thread id back into TICKET WICKET's own forum_thread, so a queued reply had
    nowhere the tool knew to go. Here we trust the DB first, then find the thread
    on the board by the ticket id in its title and record it, so next time it is
    known.
    """
    try:
        thread = int(getattr(s.get(ticket_id), "forum_thread", 0) or 0)
    except Exception:
        return 0
    if thread > 0:
        return thread
    try:
        tid = _find_thread(f, ticket_id)
        if tid > 0:
            try:
                s.update(ticket_id, forum_thread=tid)
            except Exception:
                pass
            return tid
    except Exception:
        pass
    return 0


def cmd_reply(args):
    s = _store(args)
    text = args.text
    if args.text_file:
        with open(args.text_file, encoding="utf-8") as fh:
            text = fh.read()
    if not text:
        print("Nothing to say. --text or --text-file.", file=sys.stderr); return 2
    sig = model.SIGNATURES[args.as_who]
    body = f"{text.rstrip()}\n\n{sig}"
    # A queued reply is not sent from here, but it is written to be published,
    # and a wrapped draft that sits in the outbox gets published wrapped. 3 of
    # the 7 rows in there are hard-wrapped right now.
    shape = snap_forum.body_shape_complaints(body)
    if shape and args.unwrap:
        body = snap_forum.unwrap_body(body)
        shape = snap_forum.body_shape_complaints(body)
    if shape:
        print("REFUSING TO QUEUE — the forum would not render this the way it "
              "reads here:\n\n  " + "\n\n  ".join(shape)
              + "\n\nNothing has been queued."
              + ("" if args.unwrap else "\n\nPass --unwrap to join the "
                 "wrapped lines for you."),
              file=sys.stderr)
        return 1
    try:
        row = s.enqueue(args.id, args.channel, body)
    except PermissionError as exc:
        print(str(exc), file=sys.stderr); return 1
    # SS-1099: a forum reply to a PUBLISHED ticket is delivered now, with the
    # forum key, instead of sitting unsent in the outbox forever. Delivery still
    # needs the credential (the armed part); without a key, or for email, or for
    # an unpublished ticket, it stays queued and `tw deliver-forum` drains it.
    if args.channel == "forum" and args.forum_url and args.forum_key:
        _f = forummod.Forum(args.forum_url, args.forum_key)
        thread = _resolve_thread(s, _f, args.id)
        if thread > 0:
            # Idempotent like the drain path: reply now defaults to forum, so a
            # repeated `tw reply` must NOT double-post to the public board. If the
            # thread already carries this update, reconcile the row, do not repost.
            if _already_on_thread(_f, thread, body):
                s.mark_sent(row, f"already on thread {thread}; reconciled, not reposted")
                _out(args, {"outbox": row, "sent": False, "thread": thread, "duplicate": True},
                     f"Already on forum thread {thread}; not reposted. Row reconciled.")
                return 0
            try:
                reply_id = _f.reply(thread, body)
                s.mark_sent(row, f"forum reply {reply_id} on thread {thread}")
                _out(args, {"outbox": row, "sent": True, "thread": thread, "reply": reply_id},
                     f"Delivered to forum thread {thread} (reply {reply_id}), signed {sig}.")
                return 0
            except Exception as exc:
                _out(args, {"outbox": row, "sent": False, "error": str(exc)},
                     f"Queued for forum, signed {sig}. Delivery FAILED ({exc}); "
                     f"it stays in the outbox for `tw deliver-forum`.")
                return 0
    _out(args, {"outbox": row, "sent": False},
         f"Queued for {args.channel}, signed {sig}. "
         + ("NOT SENT — email is the owner's to send."
            if args.channel == "email"
            else "NOT SENT — no forum key, or the ticket is not published yet. "
                 "Run `tw deliver-forum` with a key once it is."))
    return 0


def _already_on_thread(f, thread, body):
    """True when the thread already carries this update, so delivery is idempotent.

    An update can reach a thread by more than one path -- posted as a reply, or
    edited into the opening post as an inline UPDATE block -- and the outbox row
    is not always marked sent when that happens (SS-1043's 0.7.970D note is on
    thread 77 that way). Reposting it would double it on a PUBLIC board, so we
    read the thread first and match on a distinctive line of the body.
    """
    probe = _probe_line(body)
    if not probe:
        return False
    try:
        return probe in _thread_text(f, thread)
    except Exception:
        return False   # cannot read the thread: do not block delivery on it


def _collapse(text):
    return " ".join((text or "").split())   # whitespace-insensitive


def _thread_text(f, thread):
    """Everything said on a thread, as one line. Raises if it cannot be read."""
    data = f.thread(thread)
    texts = [(data.get("thread") or {}).get("body", "")]
    texts += [x.get("body", "") for x in (data.get("replies") or [])]
    return _collapse("\n".join(texts))


def _probe_line(body):
    """The line that says whether a thread already carries this update."""
    # Probe on the TEXT, never the signature. Every reply ends with a fixed
    # signature, and the ASSISTANT one is exactly 24 chars, so a short
    # --as assistant reply would otherwise probe on the signature line and match
    # ANY earlier assistant-signed reply -- suppressing a genuinely new one
    # (Muse, 989D re-pass). Drop any line that is a known signature.
    sigs = {_collapse(s) for s in model.SIGNATURES.values()}
    content = [c for c in (_collapse(l) for l in (body or "").splitlines()) if c and c not in sigs]
    probe = ""
    for line in content:                              # prefer a distinctive text line
        if len(line) >= 24:
            probe = line[:80]
            break
    if not probe:                                     # short reply: all the text, signature excluded
        probe = " ".join(content)[:80]
    return probe


class _DryBoard:
    """What a real sync would find on the board. Reads only (SS-1639).

    The dry run used to count every queued update and every closed ticket as
    work, because only the real run looked at the threads: it once promised 44
    closing notes and then posted none. So it looks too. What a real run would
    have posted by then counts as being there, because a later phase of the
    same run would see it. When the board cannot be read the answer is None,
    which is reported as NOT CHECKED and never as work.
    """

    def __init__(self, args):
        self.f = (forummod.Forum(args.forum_url, args.forum_key)
                  if args.forum_url else None)
        self.new = {}          # ticket id -> what this run would have put there
        self.down = ""

    def _ask(self, fn, *a):
        if self.f is None or self.down:
            return None
        try:
            return fn(self.f, *a)
        except (forummod.ForumError, OSError) as exc:
            # One unreadable thread is that thread. A board that cannot be
            # reached is not worth waiting for again on every ticket.
            if not re.match(r"(404|410)\b", str(exc)):
                self.down = _first_line(str(exc)) or type(exc).__name__
            return None

    def would_add(self, ticket_id):
        self.new.setdefault(ticket_id, "")

    def thread_of(self, ticket):
        """The ticket's thread, 0 if it has none, None if that is not known."""
        if (ticket.forum_thread or 0) > 0:
            return int(ticket.forum_thread)
        return self._ask(_find_thread, ticket.id)

    def carries(self, ticket, body):
        """True, False, or None when it could not be checked."""
        probe = _probe_line(body)
        said = self.new.get(ticket.id, "")
        found = bool(probe) and probe in said
        if not found and not (ticket.id in self.new and not ticket.forum_thread):
            thread = self.thread_of(ticket)
            text = self._ask(_thread_text, thread) if thread else None
            if text is None:
                return None
            found = bool(probe) and probe in text
        if not found:
            self.new[ticket.id] = said + " " + _collapse(body)
        return found


def _outbox_fate(ticket, row, held_out, include_security):
    """What the armed sender does with one queued row, before the board is asked:
    "hold", "security", "mail", or "send"."""
    if row.get("ticket") in held_out:
        return "hold"
    if (not include_security
            and getattr(ticket, "band", "") == "DOOR OPEN"
            and getattr(ticket, "state", "") in model.OPEN_STATES):
        return "security"
    if row.get("channel") == "forum":
        return "send"
    if row.get("channel") == "email" and "@" not in (getattr(ticket, "reporter", "") or ""):
        return "send"
    return "mail"


def cmd_deliver_forum(args):
    """The armed sender: deliver every queued FORUM reply to its ticket's thread.

    This is what SS-1099 was missing -- replies queued and nothing ever sent
    them. It needs the forum key (the credential is still held separately from
    authoring), posts each queued forum reply to the ticket's published thread,
    and marks the outbox row sent so it is never double-posted. It also RESCUES an
    update parked as email on a ticket that is published to the forum and has no
    email address on file -- there is no inbox and the ticket is public, so its
    thread is where it belongs. Genuine mail (a real address, or no thread) is
    left untouched: sending that is the owner's.
    """
    s = _store(args)
    if not args.forum_url or not args.forum_key:
        print("The armed sender needs a forum key: --forum-url and --forum-key "
              "(or SNAPSMACK_FORUM_URL / SNAPSMACK_FORUM_KEY).", file=sys.stderr)
        return 2
    f = forummod.Forum(args.forum_url, args.forum_key)
    delivered, skipped, failed = [], [], []
    held_security = []
    include_security = bool(getattr(args, "include_security", False))
    held_out = {str(x).strip() for x in (getattr(args, "hold", None) or []) if str(x).strip()}
    for r in s.outbox("queued"):
        ticket_id = r.get("ticket")
        channel = r.get("channel")
        # HELD OUT BY NAME. Sean, 24 November 2026, on a bulk sync: "Please
        # don't publish open holes." The armed sender was all-or-nothing, so
        # one update you are still deciding about meant holding back eleven
        # that were ready. A named ticket is skipped and reported, and the row
        # stays queued -- nothing is marked sent, so it goes out whenever it is
        # released. SS-1284's updates were the first use: fixed issue, but they
        # name a live spoke and its tampered-file count, which its thread does
        # not already say.
        ticket = s.get(ticket_id)
        fate = _outbox_fate(ticket, r, held_out, include_security)
        if fate == "hold":
            skipped.append({"ticket": ticket_id, "why": "held out by --hold"})
            continue
        # AN OPEN HOLE IS NOT ANNOUNCED BY ITS UPDATES EITHER.
        #
        # Codex's review, 24 November 2026. sync held an OPEN DOOR OPEN ticket
        # back from the ADD phase and then delivered a queued reply about that
        # same ticket with no band check at all. On a thread that is already on
        # the board there is no first post left to withhold, so the ADD guard
        # never gets a chance to apply -- the reply IS the publication.
        #
        # The hold lives here rather than in sync because this is the
        # publishing boundary: every caller gets it, not just the bulk one.
        # It keys on the BAND and on the ticket still being OPEN, which is the
        # same rule the ADD phase uses -- hold while open, publish when fixed,
        # so a closure note on a security ticket that HAS been fixed still goes
        # out. The row stays queued; nothing is marked sent.
        if fate == "security":
            held_security.append({"ticket": ticket_id,
                                  "why": "open DOOR OPEN; --include-security overrules"})
            continue
        # Decide candidacy BEFORE touching the board. A genuine email row (a real
        # address) is never searched, so its ticket's forum_thread can never be
        # backfilled as a side effect (Muse, 989D pass). A forum row, or an email
        # row for a public ticket with no inbox, is a candidate; nothing else is.
        if fate == "mail":
            continue                        # genuine mail: the owner's to send
        rescued = channel == "email"
        thread = _resolve_thread(s, f, ticket_id)
        if thread <= 0:
            skipped.append({"ticket": ticket_id, "why": "ticket not published to the forum"})
            continue
        body = r.get("body", "")
        if _already_on_thread(f, thread, body):
            s.mark_sent(r["rowid_"], f"already on thread {thread}; reconciled, not reposted")
            skipped.append({"ticket": ticket_id, "why": f"already on thread {thread} (reconciled)"})
            continue
        # The email drafts were never vetted for forum rendering; make sure a
        # hard-wrapped one does not post as a ladder of broken lines.
        if snap_forum.body_shape_complaints(body):
            body = snap_forum.unwrap_body(body)
        try:
            reply_id = f.reply(thread, body)
            note = f"forum reply {reply_id} on thread {thread}"
            if rescued:
                note += " (rescued from email: public ticket, no inbox)"
            s.mark_sent(r["rowid_"], note)
            delivered.append({"ticket": ticket_id, "thread": thread, "reply": reply_id,
                              "rescued": rescued})
        except Exception as exc:
            # A REFUSAL IS NOT A SKIP. These two were in one list and the
            # command returned 0 over both, so a thread that refused a reply
            # was reported by sync as a thread that ALREADY HAD it -- not
            # merely silent, the opposite of what happened. "Skipped" is for
            # rows that need nothing doing; this is a row that needed doing
            # and did not get done.
            failed.append({"ticket": ticket_id, "why": f"delivery failed: {exc}"})
    _out(args, {"delivered": delivered, "skipped": skipped,
                "failed": failed, "held_security": held_security},
         f"Delivered {len(delivered)} forum repl"
         f"{'y' if len(delivered) == 1 else 'ies'}; {len(skipped)} skipped; "
         f"{len(held_security)} held (open security); {len(failed)} FAILED. "
         f"Genuine email replies -- no forum thread, or a real address -- are left "
         f"for the owner to send.")
    # Non-zero when anything was refused, so a caller cannot read a failed run
    # as an empty one. A held row is a decision, not a failure, and does not
    # change the exit code.
    return 1 if failed else 0


def cmd_ack(args):
    """The one fixed text the always-awake tier may send. Not composed."""
    s = _store(args)
    row = s.enqueue(args.id, args.channel, model.ACKNOWLEDGEMENT,
                    author=model.ASSISTANT)
    _out(args, {"outbox": row}, "Acknowledgement queued:\n\n" + model.ACKNOWLEDGEMENT)
    return 0


def cmd_escalate(args):
    s = _store(args)
    s.update(args.id, pulse=True)
    s.add_entry(args.id, "escalate", args.why or "needs Sean")
    _out(args, {"escalated": args.id},
         f"{args.id} escalated to Sean: {args.why or 'needs a human'}\n"
         "  Nothing auto-sends on it now.")
    return 0


def cmd_state(args):
    s = _store(args)
    state = next((x for x in model.STATES if getattr(args, x.replace("-", "_"), False)),
                 "")
    if not state:
        print("Pick a state: --triaged --answered --waiting --blocked "
              "--resolved --closed", file=sys.stderr); return 2
    t = s.update(args.id, state=state)
    _out(args, t.public_dict(), f"{t.id} is now {t.state}")
    return 0


def cmd_link(args):
    s = _store(args)
    for key in ("build", "opaudit", "commit", "pr"):
        val = getattr(args, key, "")
        if val:
            s.set_link(args.id, key, val)
    t = s.get(args.id)
    _out(args, t.links, f"{t.id} links: "
         + ", ".join(f"{k}={v}" for k, v in t.links.items()))
    return 0


def cmd_merge(args):
    s = _store(args)
    s.merge(args.id, args.into)
    _out(args, {"merged": args.id, "into": args.into},
         f"{args.id} merged into {args.into}. Both stay readable; the reporter "
         "of the merged one still reported something real.")
    return 0


def cmd_stale(args):
    s = _store(args)
    rows = s.stale()
    lines = [f"{len(rows)} tickets past the clock for their band", ""]
    for t in rows:
        window = t.stale_after()
        lines.append(_line(t) + f"   (band allows {window.days}d)")
    if not rows:
        lines = ["Nothing stale. Every open ticket is inside its band's window."]
    _out(args, [t.public_dict() for t in rows], "\n".join(lines))
    return 0


def _entry_field(entry, name):
    """One field of an entry, whether it arrived as an Entry or a dict."""
    if isinstance(entry, dict):
        return entry.get(name) or ''
    return getattr(entry, name, '') or ''


def _last_post_index(ticket):
    """Where in the log this ticket was last PUT ON THE BOARD, or -1 if never.

    AN INDEX, NOT A TIMESTAMP, and that is a correctness fix rather than a
    style choice. store._audit() stamps every entry with
    datetime.now().isoformat(timespec="seconds"), so a ticket posted and then
    changed inside the SAME SECOND has two entries carrying the identical
    time, and "changed after publication" asked as at > published is false.
    Scripted work does exactly that: tw post followed by tw triage in one
    shell line. The first version of this command compared timestamps and
    silently reported such a ticket as up to date; its own tests caught it.

    store.get() reads entries ORDER BY rowid_ and the log is append-only, so
    the position in the list IS the order things happened. That cannot tie.

    ONLY A 'post' ENTRY COUNTS, AND THE FIRST VERSION OF THIS GOT IT WRONG.
    It treated a forum reply as publication, reasoning that a reply is an
    update the board carries. That conflates two different things, which is
    Codex's finding of 31 October, accepted by the coordinator as a blocker:

      THE BOARD'S STATE LIVES IN THE FIRST LINE of the published body --
      "SS-1006 - DOOR OPEN - resolved" -- and the listing excerpt is built
      from the first 300 characters of that body (make_excerpt,
      api/forum/index.php:217). A REPLY DOES NOT TOUCH EITHER. It appends a
      post to the thread; the first line and the excerpt keep saying whatever
      they said. So a reply can never be evidence that the board's STATE was
      brought up to date, and counting it as such made a drifted thread look
      current.

    Only publication of the original post, or an edit that rewrites that first
    line, resets the board state. Both are recorded as kind 'post'.
    """
    last = -1
    for i, e in enumerate(ticket.entries or []):
        if _entry_field(e, 'kind') == 'post':
            last = i
    return last


def _delivered_forum_replies(store, ticket):
    """Which of this ticket's forum-reply log entries were actually DELIVERED.

    Returns the set of log indexes that are forum replies the sender has sent.

    QUEUED IS NOT SENT, and treating the two alike was the second half of
    Codex's finding. store.enqueue() writes the outbox row and audits
    "queued for <channel>" as kind 'reply' IN THE SAME TRANSACTION -- so a
    reply that never left the machine produces a log entry identical to one
    that went out. store.mark_sent() updates the outbox row and audits
    NOTHING, so the ticket's own log cannot tell delivered from queued at all.
    The only record of delivery is outbox.state.

    THIS IS NOT HYPOTHETICAL. SS-1099: the sender does not exist, so nothing
    in that outbox has been delivered, and every reply in it was being counted
    as the board having heard.

    Pairing: a log entry carries no outbox id, so match by ORDER. Both the
    audit log and the outbox are append-only and both rows are written in the
    same transaction, so the Nth forum reply entry for a ticket is the Nth
    forum outbox row for that ticket. Same argument as the index-not-timestamp
    one above, and it cannot tie.
    """
    try:
        rows = list(store.outbox(state='queued')) + list(store.outbox(state='sent'))
    except Exception:
        return set()
    rows = [r for r in rows if (r.get('ticket') or '') == ticket.id]
    rows.sort(key=lambda r: r.get('rowid_') or 0)
    sent_by_channel = {}
    for r in rows:
        sent_by_channel.setdefault(r.get('channel') or '', []).append(
            (r.get('state') or '') == 'sent')

    seen = {}
    delivered = set()
    for i, e in enumerate(ticket.entries or []):
        if _entry_field(e, 'kind') != 'reply':
            continue
        ch = _entry_field(e, 'channel')
        n = seen.get(ch, 0)
        seen[ch] = n + 1
        if ch != 'forum':
            continue
        flags = sent_by_channel.get(ch) or []
        if n < len(flags) and flags[n]:
            delivered.add(i)
    return delivered


def _board_state(ticket, after_index):
    """The state the BOARD still shows, read out of the audit trail.

    store.update() records a change as "state: 'triaged' -> 'resolved'", so the
    state as published is the OLD half of the FIRST state change after the last
    publication. If nothing changed it, the board is current on that point and
    this returns ''. No network, no re-fetch of the thread.

    after_index MUST be the last 'post' index, never a reply's. A reply does
    not rewrite the first line the state lives in, so feeding it a reply's
    index reads the state as of a moment the board never published.
    """
    for e in (ticket.entries or [])[after_index + 1:]:
        m = re.search(r"state: '([a-z]+)' -> '([a-z]+)'", _entry_field(e, 'text'))
        if m:
            return m.group(1)
    return ''


def cmd_forum_gap(args):
    """Published tickets that have changed since the board last heard.

    A ticket is published once and then keeps changing; nothing re-publishes
    it, so the public board drifts away from the record. This counts the drift
    rather than estimating it, and it is READ ONLY -- it builds no forum
    client, reaches no network and posts nothing.
    """
    s = _store(args)
    rows = []
    for t in s.queue(open_only=False):
        if not (t.forum_thread or 0):
            continue
        full = s.get(t.id) or t
        at = _last_post_index(full)
        if at < 0:
            rows.append({'id': full.id, 'thread': full.forum_thread,
                         'published': '', 'board_state': '', 'state': full.state,
                         'changes': 0, 'queued': 0,
                         'security': bool(full.security),
                         'note': 'carries a thread number but no post entry'})
            continue
        delivered = _delivered_forum_replies(s, full)
        # What the board DOES NOT already carry. A delivered forum reply is on
        # the thread, so it is not drift. Everything else after the last post
        # is: state changes, body edits, links, merges, email replies, and a
        # forum reply still sitting in the outbox.
        since = [e for i, e in enumerate(full.entries or [])
                 if i > at and i not in delivered]
        queued = len([1 for i, e in enumerate(full.entries or [])
                      if i > at and i not in delivered
                      and _entry_field(e, 'kind') == 'reply'
                      and _entry_field(e, 'channel') == 'forum'])
        if not since:
            continue
        rows.append({
            'id': full.id, 'thread': full.forum_thread,
            'published': _entry_field((full.entries or [])[at], 'at'),
            'board_state': _board_state(full, at), 'state': full.state,
            'changes': len(since), 'queued': queued,
            'security': bool(full.security), 'note': '',
        })

    rows.sort(key=lambda r: (-r['changes'], r['id']))
    wrong = [r for r in rows if r['board_state'] and r['board_state'] != r['state']]
    sec = [r for r in rows if r['security']]

    lines = [
        f"{len(rows)} published tickets have changed since the board last heard.",
        f"{len(wrong)} of them show a STATE on the board that is no longer true.",
        "",
        "  %-9s %-7s %-11s %-10s %-8s %s" % (
            'TICKET', 'THREAD', 'BOARD SAYS', 'NOW', 'CHANGES', 'LAST PUBLISHED'),
    ]
    for r in rows:
        lines.append("  %-9s %-7s %-11s %-10s %-8s %s%s" % (
            r['id'], r['thread'], r['board_state'] or '(same)', r['state'],
            r['changes'], (r['published'] or '-')[:16],
            '   SECURITY' if r['security'] else ''))
    stuck = [r for r in rows if r.get('queued')]
    if stuck:
        lines += ["", f"{len(stuck)} of these have a forum reply WRITTEN AND "
                      "NEVER DELIVERED, still in the outbox. Those threads show "
                      "no reply at all. The sender is armed separately and "
                      "SS-1099 says it does not exist, so this is the expected "
                      "state rather than a surprise -- but a queued reply is "
                      "not an answer the reader can see."]
    if sec:
        lines += ["", f"{len(sec)} of these are security-flagged. They are NOT "
                      "candidates for any standing permission: when a hole is "
                      "disclosed is the owner's decision, every time."]
    if not rows:
        lines = ["Nothing has drifted. Every published ticket matches its thread."]

    _out(args, rows, "\n".join(lines))
    return 0


def cmd_outbox(args):
    s = _store(args)
    rows = s.outbox(state=args.state)
    lines = [f"{len(rows)} waiting in the outbox", ""]
    for r in rows:
        lines.append(f"  #{r['rowid_']} {r['ticket']} via {r['channel']} "
                     f"by {r['author']}  queued {r['queued']}")
    lines += ["", "Nothing here has been sent. The sender is armed separately, "
                  "with Sean's TOTP, and only it holds a credential."]
    _out(args, rows, "\n".join(lines))
    return 0


def cmd_mod_check(args):
    """Can my key do the job? Asked rather than assumed."""
    if not args.forum_url:
        print("--forum-url needed.", file=sys.stderr); return 2
    f = forummod.Forum(args.forum_url, args.forum_key)
    try:
        ok = f.am_i_admin()
        boards = [c.get("name") for c in f.categories()]
    except forummod.ForumError as exc:
        _out(args, {"admin": False, "error": str(exc)}, f"Could not ask: {exc}")
        return 1
    _out(args, {"admin": ok, "boards": boards},
         ("This key is ADMIN (role 3). It can create the Tickets board, post, "
          "lock and pin — everything this tool needs."
          if ok else
          "This key is NOT admin (role 3), so it cannot create the Tickets "
          "board. It may still be a moderator (role 2) and able to post, lock "
          "and pin: no endpoint reports your own role, so that cannot be "
          "checked from here. Sean grants role with "
          "PATCH installs/{id}/role in the forum admin.")
         + f"\nBoards: {', '.join(b for b in boards if b) or '(none)'}")
    return 0


def cmd_agent(args):
    """What Claude and Codex can do here. Refusals first: this tool cannot
    send and cannot delete, and knowing that saves looking for the button."""
    _out(args, agent.sheet(), agent.text())
    return 0


# ── THE WHOLE BOARD, RECONCILED ──────────────────────────────────────────────
#
# Sean, 24 November 2026: "can you synchronize the tickets with the support
# forum? add open ones, put in updates in replies, close those that are
# closed." By hand that is three commands per ticket across 540 tickets, and
# the hand version is exactly what produced the duplicate threads cmd_post now
# guards against.
#
# So it is one command, and it REUSES post, reply and deliver-forum instead of
# talking to the forum itself. Every guard those carry applies here unchanged:
# the anonymiser, the body-shape check, the duplicate-thread guard, the pulse
# refusal, and reply's already-on-thread check. Nothing about publishing is
# re-implemented, because a second implementation is a second set of bugs.
#
# WHAT IT WILL NOT PUBLISH, and why that is measured rather than invented:
# the store holds 51 DOOR OPEN tickets and 7 of them are on the board. Every
# other band sits between 62% and 89% published. 14% is a practice, not an
# accident -- an open security hole is not announced while it is still open.
# The DOOR OPEN tickets that ARE published are the fixed ones, which is the
# disclosure owners should get. So: an OPEN security ticket is held back and
# counted, a CLOSED one is posted like anything else, and --include-security
# is the one explicit way to overrule that.

# The forum refuses a body over this with 400 BODY_TOO_LONG. Its number,
# not ours: taken from the API's own refusal message.
FORUM_BODY_LIMIT = 20000


CLOSURE_OPENING = ("THIS TICKET IS CLOSED. The report stays on the board and "
                   "stays readable; nothing here is removed.")


def _closure_note(t) -> str:
    """The closing update for one ticket. Deterministic, and that is the point.

    The same ticket must compose the same bytes on every run, because that is
    what makes running the sync twice safe. cmd_reply's _already_on_thread()
    probes the first content line of 24 characters or more, and CLOSURE_OPENING
    is that line, so a thread that already carries a closure never gets a
    second one. No timestamps, no counts, nothing that moves between runs.

    One paragraph per line with a blank line between, and no markdown: the
    forum honours every newline and renders no markdown, so anything else
    arrives as a stack of short lines or a row of asterisks.
    """
    out = [CLOSURE_OPENING]
    if t.state == model.RESOLVED:
        out.append("STATE: RESOLVED. The problem described above was fixed.")
    elif t.state == model.WITHDRAWN:
        out.append("STATE: WITHDRAWN. This was a duplicate of another report, "
                   "or was raised in error. It was still a real thing to "
                   "report, and the record is kept either way.")
    else:
        out.append("STATE: CLOSED.")
    links = {k: v for k, v in dict(getattr(t, "links", None) or {}).items()
             if str(v).strip()}
    if links:
        out.append("What carries it: "
                   + "; ".join(str(k).upper() + " " + str(v)
                               for k, v in sorted(links.items())) + ".")
    else:
        # The capability sheet says a ticket should not close as fixed with
        # nothing to point at. Some did anyway, and inventing a build number
        # to fill the gap would be worse than saying the gap is there.
        out.append("No build or commit is recorded against this ticket, so "
                   "this note does not claim one.")
    release = _release_line(t, links)
    if release:
        out.append(release)
    if str(getattr(t, "merged_into", "") or "").strip():
        out.append("Carried on under " + str(t.merged_into) + ".")
    return "\n\n".join(out)


# The two published channels, as the updater reads them (core/updater.php).
# What is published is what these say, not what git tags say (AGENTS.md:
# shipped truth is the manifest, not git tag).
_PUBLISHED_MANIFESTS = (
    ("stable", "https://snapsmack.ca/releases/latest.json"),
    ("development", "https://snapsmack.ca/releases/latest-dev.json"),
)
_published_cache = None


def _repo_root() -> str:
    """The SnapSmack checkout this tool lives in, or TW_REPO for tests."""
    return os.environ.get("TW_REPO") or os.path.dirname(os.path.dirname(
        os.path.dirname(os.path.abspath(__file__))))


def _published_versions():
    """{channel: version} read from the published manifests, once per run;
    None if any manifest cannot be read. TW_PUBLISHED (a JSON object) stands
    in for the manifests in tests."""
    global _published_cache
    override = os.environ.get("TW_PUBLISHED")
    if override is not None:
        try:
            got = json.loads(override)
        except ValueError:
            return None
        return got if isinstance(got, dict) and got else None
    if _published_cache is not None:
        return _published_cache or None
    import urllib.request
    got = {}
    for channel, url in _PUBLISHED_MANIFESTS:
        try:
            req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0 (TicketWicket)"})
            with urllib.request.urlopen(req, timeout=20) as r:
                version = str(json.loads(r.read().decode("utf-8")).get("version") or "").strip()
        except Exception:
            _published_cache = {}
            return None
        if not re.fullmatch(r"\d+\.\d+\.\d+[A-Za-z]?", version):
            _published_cache = {}
            return None
        got[channel] = version
    _published_cache = got
    return got


def _git_ok(*args) -> bool:
    import subprocess
    try:
        return subprocess.run(["git", "-C", _repo_root(), *args],
                              capture_output=True, timeout=60).returncode == 0
    except (OSError, subprocess.SubprocessError):
        return False


def _release_line(t, links) -> str:
    """Whether a resolved ticket's fix is in a PUBLISHED release.

    A ticket can be resolved because its fix is on dev, before any published
    build carries it, and a tag alone is not a published build. So the line
    names a channel only when that channel's manifest says which version is
    published AND every commit the ticket was ever linked to is inside that
    version's tag. It names that exact version and nothing after it. Anything
    it cannot establish -- a manifest it cannot read, a published version
    with no tag in this checkout, a commit git cannot find or a short sha
    naming two commits -- makes it say it did not check, never more.
    """
    if t.state != model.RESOLVED:
        return ""
    commit = str(links.get("commit", "") or "").strip()
    if not re.fullmatch(r"[0-9a-fA-F]{7,40}", commit):
        return ""
    # A ticket keeps one commit link, and a later link overwrites the earlier
    # one; the history keeps them all. Every one of them must be published.
    commits = [commit]
    for e in getattr(t, "entries", None) or []:
        m = re.fullmatch(r"link commit=([0-9a-fA-F]{7,40})",
                         str(getattr(e, "text", "") or "").strip())
        if m and m.group(1) not in commits:
            commits.append(m.group(1))
    unchecked = "Whether this fix is in a published release was not checked."
    for c in commits:
        if not _git_ok("cat-file", "-e", c + "^{commit}"):
            return unchecked
    published = _published_versions()
    if not published:
        return unchecked
    carries = {}
    for channel, version in published.items():
        tag = "v" + version
        if not _git_ok("cat-file", "-e", "refs/tags/" + tag + "^{commit}"):
            return unchecked
        carries[channel] = all(_git_ok("merge-base", "--is-ancestor", c, "refs/tags/" + tag)
                               for c in commits)
    stable, dev = published.get("stable"), published.get("development")
    if carries.get("stable") and carries.get("development"):
        return ("Released: the fix is in the published release " + stable
                + " and the published development release " + dev + ".")
    if carries.get("stable"):
        return "Released: the fix is in the published release " + stable + "."
    if carries.get("development"):
        return ("Released for testing: the fix is in the published development "
                "release " + dev + ". It is not yet in the published release"
                + (" " + stable if stable else "") + ".")
    return "Fixed in development. It is not yet in a published release."


def _sub(args, **over):
    """A copy of args for one reused sub-command. Credentials ride along."""
    d = dict(vars(args))
    d.update(over)
    return argparse.Namespace(**d)


def _quietly(fn, sub_args):
    """Run a sub-command without letting its own report reach the terminal.

    sync prints counts and the refusals. Letting post and reply each print
    their full success text as well would bury that in a 65-ticket run, and
    the refusals are the part worth reading.

    AND IT CATCHES. The first real run of this command died on ticket 21 of 85
    with an unhandled HTTP 400 -- BODY_TOO_LONG, from a ticket whose body is
    31,062 characters -- and took the other 64 tickets, the queued updates and
    all 38 closures down with it. 20 threads had already been created, so the
    board was left half synchronised with a traceback for a report. One bad
    ticket is a refusal against that ticket, not the end of the run.
    """
    buf, err = io.StringIO(), io.StringIO()
    try:
        with contextlib.redirect_stdout(buf), contextlib.redirect_stderr(err):
            rc = fn(sub_args)
    except Exception as exc:                       # noqa: BLE001 - see above
        return 1, buf.getvalue().strip(), (type(exc).__name__ + ": " + str(exc))
    return rc, buf.getvalue().strip(), err.getvalue().strip()


def _first_line(*texts) -> str:
    for t in texts:
        for line in (t or "").splitlines():
            if line.strip():
                return line.strip()
    return "refused"


def cmd_sync_forum(args):
    s = _store(args)
    tickets = s.queue(open_only=False)
    board = args.board

    added, updated, closed = [], [], []
    # Delivery problems only -- see the note on the return at the end.
    delivery_failed = []
    held_security, held_pulse, refused, already = [], [], [], []
    board_now = _DryBoard(args) if args.dry_run else None
    unchecked = []          # dry run only: the board could not be read
    # A ticket named with --hold is left out of every phase, not just the
    # updates: if it is not ready to be published it is not ready to be
    # posted or closed in public either.
    held_out = {str(x).strip() for x in (args.hold or []) if str(x).strip()}

    want_add = args.phase in ("all", "add")
    want_upd = args.phase in ("all", "update")
    want_cls = args.phase in ("all", "close")

    # ── 1. ADD: open tickets that are not on the board ───────────────────────
    # Before the updates, deliberately: a reply queued against a ticket that
    # this same run publishes can then go out in the same run.
    if want_add:
        for t in tickets:
            if t.state not in model.OPEN_STATES or (t.forum_thread or 0) > 0:
                continue
            if t.pulse:
                held_pulse.append(t.id)
                continue
            if t.band == "DOOR OPEN" and not args.include_security:
                held_security.append(t.id)
                continue
            if t.id in held_out:
                already.append(t.id)
                continue
            if args.limit and len(added) >= args.limit:
                already.append(t.id)
                continue
            rc, out, err = _quietly(cmd_post, _sub(
                args, id=t.id, board=board, again=False, json=False))
            if rc == 0:
                added.append(t.id)
                if board_now:
                    board_now.would_add(t.id)
            else:
                refused.append((t.id, "post", _first_line(err, out)))

    # ── 2. UPDATE: drain every queued forum reply to its thread ──────────────
    if want_upd and not args.dry_run:
        rc, out, err = _quietly(cmd_deliver_forum, _sub(args, json=True))
        try:
            payload = json.loads(out) if out else {}
        except ValueError:
            payload = {}
        updated = payload.get("delivered") or []

        # THE RETURN CODE AND THE ERROR TEXT WERE BOTH THROWN AWAY.
        #
        # Codex's review, 24 November 2026. rc was captured and never read, so
        # a delivery that failed outright printed the same line as a run with
        # nothing to deliver -- "UPDATES delivered: 0" -- and exited 0 either
        # way. Nobody downstream could tell the two apart, and the wrong one
        # means updates the owner believes are on the board are not on it.
        if rc != 0 and not payload:
            refused.append(("(delivery)", "update", _first_line(err, out)))
            delivery_failed.append("(delivery)")

        # A row the board REFUSED is not a row that was already in place. The
        # sender used to file both under "skipped"; it now separates them, and
        # the failures are reported as failures.
        for row in (payload.get("failed") or []):
            tid = row.get("ticket") if isinstance(row, dict) else str(row)
            why = row.get("why") if isinstance(row, dict) else "delivery failed"
            refused.append((tid, "update", why))
            delivery_failed.append(tid)
        for row in (payload.get("held_security") or []):
            tid = row.get("ticket") if isinstance(row, dict) else str(row)
            held_security.append(tid)
        already += [r if isinstance(r, str) else str(r.get("ticket", r))
                    for r in (payload.get("skipped") or [])]
    elif want_upd:
        for r in s.outbox("queued"):
            tid = r.get("ticket")
            t = s.get(tid)
            fate = _outbox_fate(t, r, held_out, bool(args.include_security))
            if fate == "hold":
                already.append(tid)
            elif fate == "security":
                held_security.append(tid)
            elif fate == "send":
                if tid not in board_now.new and board_now.thread_of(t) == 0:
                    already.append(tid)     # not on the board: the sender skips it
                    continue
                there = board_now.carries(t, r.get("body", ""))
                (unchecked if there is None else already if there else updated).append(tid)

    # ── 3. CLOSE: a closed ticket whose thread does not say so ───────────────
    if want_cls:
        for t in tickets:
            if t.state in model.OPEN_STATES or (t.forum_thread or 0) <= 0:
                continue
            if t.pulse:
                held_pulse.append(t.id)
                continue
            if t.id in held_out:
                already.append(t.id)
                continue
            if board_now:
                there = board_now.carries(t, _closure_note(t))
                (unchecked if there is None else already if there else closed).append(t.id)
                continue
            rc, out, err = _quietly(cmd_reply, _sub(
                args, id=t.id, text=_closure_note(t), text_file="",
                channel="forum", json=True))
            if rc != 0:
                refused.append((t.id, "close", _first_line(err, out)))
                continue
            try:
                payload = json.loads(out) if out else {}
            except ValueError:
                payload = {}
            if payload.get("duplicate"):
                already.append(t.id)
            else:
                closed.append(t.id)

    # ── 4. SCOREBOARD: rewrite the pinned counts thread, LAST ────────────────
    # After every phase, so the counts it prints are the ones this run left.
    # It follows the run's own --dry-run, and its failure is its own line: a
    # scoreboard that did not update is not a ticket that did not publish.
    sb_rc, out, err = _quietly(cmd_scoreboard, _sub(
        args, thread=SCOREBOARD_THREAD, json=True))
    try:
        scoreboard = (json.loads(out) if out else {}).get("status") or ""
    except ValueError:
        scoreboard = ""
    if sb_rc != 0:
        scoreboard = "FAILED: " + _first_line(err, out)

    held_pulse = sorted(set(held_pulse))
    # Muse's nit on this branch, and it became true the moment the hold was
    # extended to the update phase: one ticket can now be held TWICE in a
    # single run -- once as a post the ADD phase will not make, once as a
    # queued reply the sender will not deliver. held_pulse was already deduped
    # and held_security was not, so the report counted that ticket twice and
    # the number stopped being a count of tickets. Same treatment for both.
    held_security = sorted(set(held_security))
    data = {"board": board, "dry_run": bool(args.dry_run), "phase": args.phase,
            "added": added, "updated": updated, "closed": closed,
            "held_security": held_security, "held_pulse": held_pulse,
            "already": already, "not_checked": unchecked, "scoreboard": scoreboard,
            "refused": [{"ticket": a, "phase": b, "why": c}
                        for a, b, c in refused]}

    lines = []
    if args.dry_run:
        lines.append("DRY RUN - nothing was published.")
    lines += ["Board: " + str(board),
              "",
              "ADDED to the board      : %d" % len(added),
              "UPDATES delivered       : %d" % len(updated),
              "CLOSED on the board     : %d" % len(closed),
              "",
              "HELD, open security     : %d  (DOOR OPEN while still open; "
              "--include-security overrules)" % len(held_security),
              "HELD, pulse             : %d  (a human answers these; escalate)"
              % len(held_pulse),
              "ALREADY in place        : %d" % len(already),
              "REFUSED                 : %d" % len(refused)]
    if unchecked:
        lines.append("NOT CHECKED             : %d  (%s; these may need an update "
                     "or a closing note, or may have it already)"
                     % (len(unchecked),
                        "no --forum-url given" if board_now.f is None else
                        "the board could not be read"))
    lines += [
              "SCOREBOARD thread %-5d : %s" % (SCOREBOARD_THREAD, scoreboard)]
    for a, b, c in refused[:12]:
        lines.append("    %-9s %-6s %s" % (a, b, c[:96]))
    _out(args, data, "\n".join(lines))
    # WHICH REFUSALS CHANGE THE EXIT CODE, AND WHY ONLY THOSE.
    #
    # A post or a closure the TOOL refused -- a body that still identifies
    # someone, one that is too long, a pulse ticket -- is a guard doing its
    # job. The run completed, every other ticket went through, and the
    # refusals are named in the report. That stays exit 0, which is the
    # decision test_a_raising_ticket_is_recorded_and_the_run_continues holds
    # in place and I am not overturning it.
    #
    # A DELIVERY failure is the other thing: the tool approved the reply and
    # the board would not take it, or the sender never ran. Nothing guarded
    # anything; something broke. Those exit non-zero, because the alternative
    # is the fault Codex found -- a failed delivery reading exactly like a run
    # with nothing to deliver.
    #
    # The scoreboard is the same kind of failure: nothing guarded anything,
    # the counts thread simply did not get rewritten, so that exits non-zero
    # too rather than reading like a clean run.
    return 1 if (delivery_failed or sb_rc != 0) else 0


# ── THE SCOREBOARD THREAD ────────────────────────────────────────────────────
#
# Sean, via the PM, 25 December 2026, asking for a small command here that
# "rewrites that same thread's body from the store (edit, never a new thread), run at
# the end of sync-forum, with --dry-run and tests".
#
# The thread already exists: it was made by hand, pinned on the ticket board,
# and its first body is the agreed format. So the thread is a fixed address,
# named once here, and --thread overrides it. This command EDITS that one
# thread and has no path that creates one: a missing thread, or a thread that
# is not titled "Ticket scoreboard", is a refusal, never a reason to post.
#
# DOOR OPEN is counted and never described. The body is built from counts
# only; no ticket id or title is ever read into it.
SCOREBOARD_THREAD = 987
SCOREBOARD_TITLE = "Ticket scoreboard"

_STATE_CHANGE = re.compile(r"state: '(\w+)' -> '(\w+)'")


def _when(value):
    try:
        return datetime.fromisoformat(str(value or ""))
    except (TypeError, ValueError):
        return None


# The "as of" line is the machine's own clock, labelled "Alberta time".
# Alberta stopped changing clocks on 1 November 2026 and stays on UTC-6 all
# year (alberta.ca/albertas-new-time-system); the owner's machine is set to
# it. A Python zone database can predate that law and give UTC-7 for
# America/Edmonton in winter, which is wrong, so no zone database is used
# here. Nor is astimezone(): measured on the owner's machine on 25 December
# 2026, Python 3.10 and 3.12 turn noon on 15 January 2027 into UTC-7 through
# the operating system's C clock rules, while Windows itself gives UTC-6.
# So nothing is converted at all. The caller passes the machine's local
# time -- cmd_scoreboard passes datetime.now() -- and its own hour and minute
# are what is printed and what the counts compare against.
SCOREBOARD_TIME_LABEL = "Alberta time"


def _store_clock(now):
    """The machine-local wall clock, naive, as the store writes it. An aware
    value keeps its own hour and minute and loses only its zone; it is never
    converted."""
    return now.replace(tzinfo=None)


def _as_of_text(now):
    """'25 December 2026, 10:28 Alberta time', from the machine's clock."""
    moment = _store_clock(now)
    return f"{moment.day} {moment:%B %Y}, {moment:%H:%M} {SCOREBOARD_TIME_LABEL}"


def scoreboard_counts(tickets, now):
    """Every number the scoreboard prints, from the store's tickets.

    CLOSED IN THE LAST 7 DAYS is read from the audit log, because the ticket
    row only knows its state now, not when it got there. A ticket counts when
    its LATEST move from an open state to a non-open one is inside the window
    AND it is not open now -- so a ticket reopened and closed again counts
    once, and one closed then reopened does not count at all. It is filed
    under the state it holds now.
    """
    now = _store_clock(now)
    since = now - timedelta(days=7)
    non_open = [s for s in model.STATES if s not in model.OPEN_STATES]
    c = {
        "open": 0,
        "band": {b: 0 for b in model.BANDS},
        "state": {s: 0 for s in model.STATES},
        "merged": {s: 0 for s in non_open},
        "opened_7d": 0,
        "closed_7d": {s: 0 for s in non_open},
    }
    for t in tickets:
        if t.state in c["state"]:
            c["state"][t.state] += 1
        if t.state in model.OPEN_STATES:
            c["open"] += 1
            if t.band in c["band"]:
                c["band"][t.band] += 1
        elif str(t.merged_into or "").strip() and t.state in c["merged"]:
            c["merged"][t.state] += 1

        created = _when(t.created)
        if created is not None and created >= since:
            c["opened_7d"] += 1

        if t.state in model.OPEN_STATES or t.state not in c["closed_7d"]:
            continue
        last = None
        for e in t.entries:
            if e.kind != "audit":
                continue
            for old, new in _STATE_CHANGE.findall(e.text or ""):
                if old in model.OPEN_STATES and new not in model.OPEN_STATES:
                    at = _when(e.at)
                    if at is not None and (last is None or at >= last):
                        last = at
        if last is not None and last >= since:
            c["closed_7d"][t.state] += 1
    return c


def _a_count(n, noun):
    """'One closed ticket' / '2 closed tickets', for the start of a sentence."""
    return ("One " + noun) if n == 1 else (str(n) + " " + noun + "s")


def _and_list(parts):
    return parts[0] if len(parts) == 1 else ", ".join(parts[:-1]) + " and " + parts[-1]


def scoreboard_body(c, now):
    """The thread body. Plain text: the forum renders no markdown, so emphasis
    is CAPITALS, and one paragraph or list item per line."""
    st = c["state"]
    withdrawn = st[model.WITHDRAWN]
    merged_w = c["merged"][model.WITHDRAWN]
    if withdrawn and merged_w == withdrawn:
        merged_line = f"All {withdrawn} were merged into another ticket."
    elif merged_w:
        merged_line = f"{merged_w} of them were merged into another ticket."
    else:
        merged_line = ""
    others = [(s, c["merged"][s]) for s in (model.RESOLVED, model.CLOSED)
              if c["merged"][s]]
    if others:
        total = merged_w + sum(n for _s, n in others)
        first = _a_count(others[0][1], others[0][0] + " ticket")
        rest = [_a_count(n, s + " ticket").replace("One ", "one ", 1)
                for s, n in others[1:]]
        verb = "was" if len(others) == 1 and others[0][1] == 1 else "were"
        merged_line += (" " if merged_line else "") + (
            f"{_and_list([first] + rest)} {verb} also merged, "
            f"so {total} tickets in all were merged.")
    withdrawn_line = f"- withdrawn: {withdrawn}." + (" " + merged_line if merged_line else "")

    shut = [(s, n) for s, n in c["closed_7d"].items() if n]
    closed_total = sum(n for _s, n in shut)
    closed_line = f"- closed: {closed_total}."
    if shut:
        verb = "was" if shut[0][1] == 1 else "were"
        parts = [f"{shut[0][1]} {verb} {shut[0][0]}"] + [f"{n} {s}" for s, n in shut[1:]]
        closed_line += " " + _and_list(parts) + "."

    when = _as_of_text(now)
    lines = [
        f"TICKET SCOREBOARD, as of {when}.",
        "",
        f"OPEN: {c['open']}",
        "",
        "By band:",
    ]
    lines += [f"- {b}: {c['band'][b]}" for b in model.BANDS]
    lines += ["", "By state:"]
    lines += [f"- {s}: {st[s]}" for s in model.STATES if s in model.OPEN_STATES]
    lines += [
        "",
        "NOT OPEN:",
        f"- resolved: {st[model.RESOLVED]}",
        f"- closed: {st[model.CLOSED]}",
        withdrawn_line,
        "",
        "LAST 7 DAYS:",
        f"- opened: {c['opened_7d']}",
        closed_line,
        "",
        "What the words mean:",
        "- Open means not finished. It includes fixes that are built but not yet released.",
        "- Band is how badly it hurts. LOSING WORK means data can be lost. DOOR OPEN is a "
        "security weakness, so it is counted here and never described. STOPPED means "
        "someone cannot do the thing. WORKING ROUND IT means there is a way around it. "
        "WANTED is a request.",
        "- new means not yet looked at, triaged means banded, answered means the reporter "
        "has a reply, waiting means waiting on the person who reported it, and blocked "
        "means waiting on us, for a bug fix, a build or a decision.",
        "- resolved means fixed. closed means finished with no more work to do. withdrawn "
        "means it was a duplicate or a mistake, and the original is still readable.",
        "",
        "This post was written and counted by Claude, an AI agent, from the TICKET "
        "WICKET record.",
    ]
    return "\n".join(lines) + "\n"


def _without_as_of(body):
    """The body minus its first line, which carries the 'as of' time."""
    return "\n".join((body or "").strip().replace("\r\n", "\n").split("\n")[1:])


def cmd_scoreboard(args, now=None):
    """Rewrite the scoreboard thread's body from the store. Edit only."""
    thread = int(getattr(args, "thread", 0) or SCOREBOARD_THREAD)
    s = _store(args)
    try:
        now = now or datetime.now()
        body = scoreboard_body(scoreboard_counts(s.queue(open_only=False), now), now)
    finally:
        s.close()
    data = {"thread": thread, "dry_run": bool(args.dry_run), "status": "", "body": body}

    problems = snap_forum.body_shape_complaints(body)
    if len(body) > FORUM_BODY_LIMIT:
        problems.append(f"The body is {len(body):,} characters; the forum "
                        f"rejects over {FORUM_BODY_LIMIT:,}.")
    if problems:
        data["status"] = "refused"
        print("REFUSING THE SCOREBOARD - the body would not render or would be "
              "rejected:\n  " + "\n  ".join(problems), file=sys.stderr)
        return 1

    current = None
    if args.forum_url:
        f = forummod.Forum(args.forum_url, args.forum_key)
        try:
            th = (f.thread(thread) or {})
            th = th.get("thread") or th
        except (forummod.ForumError, OSError) as exc:
            th, why = {}, _first_line(str(exc)) or type(exc).__name__
        else:
            why = ""
        title = str(th.get("title") or "").strip()
        if title != SCOREBOARD_TITLE:
            data["status"] = "refused"
            found = (f"could not be read ({why})" if why else
                     f"is titled {title!r}" if title else "has no title")
            print(f"REFUSING THE SCOREBOARD - thread {thread} {found}, and the "
                  f"scoreboard is the thread titled {SCOREBOARD_TITLE!r}.\n\n"
                  "This command only EDITS that thread. It never creates one: "
                  "if the thread is gone, making a new one is a decision for "
                  "a person. Pass --thread N if it has moved.", file=sys.stderr)
            return 1
        current = str(th.get("body") or "")
    elif not args.dry_run:
        print("--forum-url needed to edit the scoreboard thread.", file=sys.stderr)
        return 2

    unchanged = current is not None and _without_as_of(current) == _without_as_of(body)
    if args.dry_run:
        data["status"] = "dry-run"
        note = ("(the thread already says this apart from the time; a real run "
                "would leave it alone)" if unchanged else
                "(title not checked: no --forum-url)" if current is None else
                f"(thread {thread} is titled {SCOREBOARD_TITLE!r}; a real run "
                "would rewrite its body)")
        _out(args, data, f"DRY RUN - nothing was sent. Thread {thread} would "
                         f"read:\n\n{body}\n{note}")
        return 0
    if unchanged:
        data["status"] = "unchanged"
        _out(args, data, f"Scoreboard thread {thread} already says this apart "
                         "from the time; left alone.")
        return 0
    # A refused edit is a report, not a traceback. Run on its own, the first
    # version let the forum's ForumError escape main() as a stack trace; under
    # sync-forum _quietly caught it, so only the standalone run showed it.
    try:
        f.edit_thread(thread, body)
    except (forummod.ForumError, OSError) as exc:
        data["status"] = "refused"
        print(f"SCOREBOARD NOT EDITED - the forum refused the edit of thread "
              f"{thread}: {_first_line(str(exc)) or type(exc).__name__}",
              file=sys.stderr)
        return 1
    data["status"] = "edited"
    _out(args, data, f"Scoreboard thread {thread} rewritten.")
    return 0


def build_parser():
    p = argparse.ArgumentParser(prog="tw", description="TICKET WICKET")
    p.add_argument("--json", action="store_true")
    p.add_argument("--db", default="", help="ticket store (default C:/snapsmack/ticket-wicket)")
    p.add_argument("--as", dest="as_who", default=model.CLAUDE,
                   choices=[model.CLAUDE, model.CHATGPT, model.SEAN, model.ASSISTANT],
                   help="who is driving. everyone signs as themselves.")
    p.add_argument("--forum-url", default=os.environ.get("SNAPSMACK_FORUM_URL", ""))
    p.add_argument("--forum-key", default=os.environ.get("SNAPSMACK_FORUM_KEY", ""))
    sub = p.add_subparsers(dest="cmd", required=True)

    q = sub.add_parser("queue"); q.add_argument("--all", action="store_true")
    q.add_argument("--band", default="")
    q.add_argument("--compact", action="store_true", help="List only ID, state, band and title")
    q.add_argument("--page", type=int, help="Compact page number, starting at 1")
    q.add_argument("--limit", type=int, help="Compact page size, 1 to 50 (default: 25)")
    q.set_defaults(func=cmd_queue)

    sh = sub.add_parser("show"); sh.add_argument("id")
    sh.add_argument("--private", action="store_true",
                    help="also show the reporter and original (never posted)")
    sh.set_defaults(func=cmd_show)

    n = sub.add_parser("new")
    n.add_argument("--title", required=True); n.add_argument("--body", default="")
    n.add_argument("--body-file", default="",
                   help="read the body from a file instead of the command line (SS-1133)")
    n.add_argument("--reporter", default=""); n.add_argument("--channel", default="")
    n.add_argument("--original", default="")
    n.add_argument("--security", action="store_true")
    n.add_argument("--data-at-risk", action="store_true")
    n.add_argument("--usability", default="cosmetic",
                   choices=["stopped", "workaround", "cosmetic"])
    n.add_argument("--affected", type=int, default=1)
    n.add_argument("--pulse", action="store_true")
    n.set_defaults(func=cmd_new)

    tr = sub.add_parser("triage"); tr.add_argument("id")
    tr.add_argument("--security", action="store_true")
    tr.add_argument("--data-at-risk", action="store_true")
    tr.add_argument("--usability", default="",
                    choices=["", "stopped", "workaround", "cosmetic"])
    tr.add_argument("--affected", type=int, default=None)
    tr.add_argument("--pulse", action="store_true")
    tr.add_argument("--body", default="", help="the anonymised public description")
    tr.add_argument("--body-file", default="",
                    help="read the body from a file; the only safe way to amend a long ticket (SS-1133)")
    tr.set_defaults(func=cmd_triage)

    am = sub.add_parser("amend", help="replace a ticket's body; the state does not change (SS-1125)")
    am.add_argument("id")
    am.add_argument("--body", default="")
    am.add_argument("--body-file", default="",
                    help="read the body from a file; needed for long bodies (SS-1133)")
    am.set_defaults(func=cmd_amend)

    po = sub.add_parser("post"); po.add_argument("id")
    # AGENTS.md: "tickets are published to the ROACH MOTEL board". The
    # default was "Tickets" from the day this tool was written, which is
    # how a board nobody asked for came to exist.
    po.add_argument("--board", default=model.TICKET_BOARD)
    po.add_argument("--again", action="store_true",
                    help="post a SECOND thread for a ticket that already has one")
    po.add_argument("--dry-run", action="store_true")
    po.add_argument("--unwrap", action="store_true",
                    help="join hard-wrapped lines in this post; the stored "
                         "ticket is not changed")
    po.set_defaults(func=cmd_post)

    rp = sub.add_parser("reply"); rp.add_argument("id")
    rp.add_argument("--text", default=""); rp.add_argument("--text-file", default="")
    rp.add_argument("--channel", default="forum", choices=["email", "forum"],
                    help="where the reply goes; defaults to the ticket's forum "
                         "thread. Pass email only for a genuinely private note.")
    rp.add_argument("--unwrap", action="store_true",
                    help="join hard-wrapped lines before queueing")
    rp.set_defaults(func=cmd_reply)

    ak = sub.add_parser("ack"); ak.add_argument("id")
    ak.add_argument("--channel", default="email", choices=["email", "forum"])
    ak.set_defaults(func=cmd_ack)

    es = sub.add_parser("escalate"); es.add_argument("id")
    es.add_argument("--why", default=""); es.set_defaults(func=cmd_escalate)

    st = sub.add_parser("state"); st.add_argument("id")
    for s_ in ("triaged", "answered", "waiting", "blocked", "resolved", "closed"):
        st.add_argument(f"--{s_}", action="store_true")
    st.set_defaults(func=cmd_state)

    lk = sub.add_parser("link"); lk.add_argument("id")
    for k in ("build", "opaudit", "commit", "pr"):
        lk.add_argument(f"--{k}", default="")
    lk.set_defaults(func=cmd_link)

    mg = sub.add_parser("merge"); mg.add_argument("id")
    mg.add_argument("--into", required=True); mg.set_defaults(func=cmd_merge)

    sub.add_parser("forum-gap").set_defaults(func=cmd_forum_gap)
    sub.add_parser("stale").set_defaults(func=cmd_stale)

    df = sub.add_parser("deliver-forum")
    df.add_argument("--hold", action="append", default=[], metavar="TICKET",
                    help="do not deliver this ticket's queued replies; repeatable")
    df.add_argument("--include-security", action="store_true",
                    help="also deliver updates on OPEN DOOR OPEN tickets. They "
                         "are held back by default: an update describing a hole "
                         "that is still open publishes it.")
    df.set_defaults(func=cmd_deliver_forum)

    ob = sub.add_parser("outbox")
    ob.add_argument("--state", default="queued", choices=["queued", "sent"])
    ob.set_defaults(func=cmd_outbox)

    sy = sub.add_parser("sync-forum",
                        help="reconcile the whole board: add, update, close")
    sy.add_argument("--board", default="Roach Motel")
    sy.add_argument("--dry-run", action="store_true",
                    help="print the plan and publish nothing")
    sy.add_argument("--include-security", action="store_true",
                    help="also publish OPEN DOOR OPEN tickets. Off by "
                         "default: an open hole is not announced.")
    sy.add_argument("--phase", default="all",
                    choices=["all", "add", "update", "close"])
    sy.add_argument("--limit", type=int, default=0,
                    help="stop after N new threads; 0 means no cap")
    sy.add_argument("--unwrap", action="store_true")
    sy.add_argument("--hold", action="append", default=[], metavar="TICKET",
                    help="keep this ticket out of the whole sync; repeatable")
    sy.set_defaults(func=cmd_sync_forum)
    sb = sub.add_parser("scoreboard",
                        help="rewrite the pinned 'Ticket scoreboard' thread's "
                             "body from the store; edits, never creates")
    sb.add_argument("--thread", type=int, default=SCOREBOARD_THREAD,
                    help="the scoreboard thread id (default %(default)s)")
    sb.add_argument("--dry-run", action="store_true",
                    help="print the body and send nothing")
    sb.set_defaults(func=cmd_scoreboard)
    sub.add_parser("mod-check").set_defaults(func=cmd_mod_check)
    sub.add_parser("agent", help="what Claude and Codex can do here"
                   ).set_defaults(func=cmd_agent)

    # --json is documented as working on every command, and an agent will
    # naturally write it after the subcommand. argparse only accepts a
    # top-level flag before the subcommand, so mirror it onto each subparser.
    # SUPPRESS matters: without it the subparser's default would overwrite a
    # --json given before the subcommand.
    for _sp in sub.choices.values():
        _sp.add_argument("--json", action="store_true",
                         default=argparse.SUPPRESS,
                         help="machine-readable output")
    return p


def main(argv=None) -> int:
    args = build_parser().parse_args(argv)
    return args.func(args)


if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
