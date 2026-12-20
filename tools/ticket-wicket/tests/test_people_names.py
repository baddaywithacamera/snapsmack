"""SS-2073: a person's name written into a ticket's text is never posted.

WHY. The post check only searched for the ticket's OWN reporter. On 20
December 2026 a dry run of the forum sync showed 17 tickets whose text named
the owner ("Sean was adding a new site to a hub") passing the check, because
their reporter field was empty or named someone else -- and each post still
ended "Nothing on this ticket identifies who reported it." They were held by
hand. Now the owner keeps a list of names beside the ticket store
(people.txt, outside the public repository) and a post naming anyone on it is
refused, whoever reported the ticket.

The names used here are placeholders, not real people.

Run:  .python-build/python.exe -m pytest tools/ticket-wicket/tests -q

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
import os
import sys

import pytest

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if BASE not in sys.path:
    sys.path.insert(0, BASE)

import tw                                           # noqa: E402
from ticketwicket import anonymise, model, store as storemod   # noqa: E402


class FakeForum:
    def __init__(self):
        self.posted = []

    def categories(self):
        return [{"id": 3, "name": "Roach Motel"}]

    def ensure_board(self, *a, **k):
        raise AssertionError("post must never create a board")

    def post_ticket(self, category_id, title, body):
        self.posted.append((category_id, title, body))
        return 700 + len(self.posted)


@pytest.fixture()
def store(tmp_path):
    s = storemod.Store(path=str(tmp_path / "t.db"), actor=model.CLAUDE)
    yield s
    s.close()


def _args(**over):
    base = dict(id="SS-1", board="Roach Motel", again=False, dry_run=False,
                forum_url="https://forum.invalid/api", forum_key="k",
                json=False, db=None, actor=model.CLAUDE)
    base.update(over)
    return type("Args", (), base)()


def _named_ticket(store, reporter=""):
    return store.create(
        "Registration form names the wrong site",
        body="WHAT HAPPENED: Cordwainer was adding a new site to a hub and the "
             "form asked for the wrong code.",
        reporter=reporter)


def test_a_listed_name_in_the_text_is_caught_whatever_the_reporter():
    text = "WHAT HAPPENED: Cordwainer was adding a new site."
    assert anonymise.check(text) == []                       # the old gap
    problems = anonymise.check(text, people=["Cordwainer"])
    assert problems == ["a person's name: Cordwainer"]


def test_names_match_whole_words_and_ignore_case():
    assert anonymise.check("ask cordwainer", people=["Cordwainer"])
    assert anonymise.check("Ray said so", people=["Ray"])
    assert anonymise.check("an array of images", people=["Ray"]) == []
    assert anonymise.check("Rayleigh scattering", people=["Ray"]) == []
    # A hyphen is a word boundary, so "x-ray" holds a post back. That errs on
    # the safe side: a false alarm keeps a ticket off the board, it never
    # publishes a name.
    assert anonymise.check("an x-ray image", people=["Ray"])


def test_the_list_lives_beside_the_store_and_skips_comments(tmp_path):
    db = tmp_path / "t.db"
    path = anonymise.people_path(str(db))
    assert path == str(tmp_path / "people.txt")
    assert anonymise.load_people(path) == []                 # missing: old behaviour
    with open(path, "w", encoding="utf-8") as handle:
        handle.write("# who must never be posted\n\nCordwainer\n  Bird  \n")
    assert anonymise.load_people(path) == ["Cordwainer", "Bird"]


def test_post_refuses_a_ticket_naming_a_listed_person(store, tmp_path, monkeypatch, capsys):
    with open(anonymise.people_path(store.path), "w", encoding="utf-8") as handle:
        handle.write("Cordwainer\n")
    forum = FakeForum()
    monkeypatch.setattr(tw.forummod, "Forum", lambda *a, **k: forum)
    monkeypatch.setattr(tw, "_store", lambda args: store)
    ticket = _named_ticket(store)                            # empty reporter

    code = tw.cmd_post(_args(id=ticket.id))

    assert code == 1
    assert forum.posted == []                                # nothing published
    assert "a person's name: Cordwainer" in capsys.readouterr().err
    assert (store.get(ticket.id).forum_thread or 0) == 0


def test_post_still_works_when_no_listed_name_appears(store, monkeypatch):
    with open(anonymise.people_path(store.path), "w", encoding="utf-8") as handle:
        handle.write("Bartholomew\n")
    forum = FakeForum()
    monkeypatch.setattr(tw.forummod, "Forum", lambda *a, **k: forum)
    monkeypatch.setattr(tw, "_store", lambda args: store)
    ticket = _named_ticket(store)

    code = tw.cmd_post(_args(id=ticket.id))

    assert code == 0
    assert len(forum.posted) == 1


def test_a_listed_name_in_the_title_alone_is_refused(store, monkeypatch, capsys):
    # Muse's review of 8174b3052: the thread title is published too.
    with open(anonymise.people_path(store.path), "w", encoding="utf-8") as handle:
        handle.write("Cordwainer\n")
    forum = FakeForum()
    monkeypatch.setattr(tw.forummod, "Forum", lambda *a, **k: forum)
    monkeypatch.setattr(tw, "_store", lambda args: store)
    ticket = store.create("Cordwainer's site shows the wrong border",
                          body="The border on the grid is the wrong colour.")

    code = tw.cmd_post(_args(id=ticket.id))

    assert code == 1
    assert forum.posted == []
    assert "a person's name: Cordwainer" in capsys.readouterr().err


def test_the_window_refuses_too_and_rechecks_at_the_click(tmp_path, monkeypatch):
    # Muse's review of 8174b3052: the TICKET WICKET window posted with its own
    # check, which never saw the names list. Drive the real window, offscreen,
    # on a scratch store (SNAPSMACK_HOME points it away from the owner's).
    pytest.importorskip("PySide6")
    monkeypatch.setenv("QT_QPA_PLATFORM", "offscreen")
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path))
    monkeypatch.setenv("SNAPSMACK_FORUM_URL", "https://forum.invalid/api")
    monkeypatch.setenv("SNAPSMACK_FORUM_KEY", "k")
    from PySide6.QtWidgets import QApplication, QMessageBox
    from ticketwicket import ui
    app = QApplication.instance() or QApplication([])
    forum = FakeForum()
    real_forum = ui.forummod.Forum

    class _Forum:                       # keeps the class helper the window uses
        public_affected = staticmethod(real_forum.public_affected)

        def __new__(cls, *a, **k):
            return forum

    monkeypatch.setattr(ui.forummod, "Forum", _Forum)
    warned = []
    monkeypatch.setattr(QMessageBox, "warning", lambda *a, **k: warned.append(a[2] if len(a) > 2 else ""))
    monkeypatch.setattr(QMessageBox, "information", lambda *a, **k: warned.append(a[2] if len(a) > 2 else ""))

    window = ui.Wicket()
    assert str(tmp_path) in window.store.path           # never the owner's store
    ticket = window.store.create("Registration form names the wrong site",
                                 body="WHAT HAPPENED: Cordwainer was adding a site.")
    window.refresh()
    window.current = window.store.get(ticket.id)

    # The list did not exist when the ticket was selected ...
    window.select_ticket = lambda: None
    with open(anonymise.people_path(window.store.path), "w", encoding="utf-8") as handle:
        handle.write("Cordwainer\n")
    # ... and is checked again at the click.
    window.do_post()

    assert forum.posted == []
    assert any("a person's name: Cordwainer" in w for w in warned)
    assert (window.store.get(ticket.id).forum_thread or 0) == 0
    window.close()
    app.processEvents()


def test_an_allowed_reporter_identifier_no_longer_blocks_a_post(store, monkeypatch):
    # PM ruling, room 19106: the owner waived his own name; agent names are
    # AI authorship stated plainly. allowed.txt beside the store lists them.
    forum = FakeForum()
    monkeypatch.setattr(tw.forummod, "Forum", lambda *a, **k: forum)
    monkeypatch.setattr(tw, "_store", lambda args: store)
    ticket = store.create("Border colour", body="Bartholomew found the border wrong.",
                          reporter="Bartholomew")
    assert anonymise.post_problems(store.get(ticket.id), store.path)   # refused without it
    with open(anonymise.allowed_path(store.path), "w", encoding="utf-8") as handle:
        handle.write("# waived\nbartholomew\n")
    assert anonymise.post_problems(store.get(ticket.id), store.path) == []
    assert tw.cmd_post(_args(id=ticket.id)) == 0
    assert len(forum.posted) == 1


def test_the_allow_list_never_overrides_the_people_list(store):
    with open(anonymise.allowed_path(store.path), "w", encoding="utf-8") as handle:
        handle.write("cordwainer\n")
    with open(anonymise.people_path(store.path), "w", encoding="utf-8") as handle:
        handle.write("Cordwainer\n")
    ticket = store.create("x", body="Cordwainer reported it.", reporter="cordwainer")
    assert anonymise.post_problems(store.get(ticket.id), store.path) == ["a person's name: Cordwainer"]


def test_room_and_audit_are_where_a_ticket_came_from_not_who():
    assert anonymise.check("found in the Brain Trust room", extra=["room"]) == []
    assert anonymise.check("raised by the audit", extra=["audit"]) == []


def test_the_two_false_alarms_are_gone_and_real_ones_stay():
    # Exactly the two forms the PM approved (room 19106) pass ...
    assert anonymise.check("saved from Paint.NET as a PNG") == []
    assert anonymise.check("| Static (1920 / 2560 / 3840, %@3840, centred) |") == []
    # ... and the link, the other spellings and the bare identifier are still
    # held (Codex review, room 19113).
    assert anonymise.check("download it from https://www.paint.net/download/x")
    assert anonymise.check("see paint.net/forum for it")
    # The capitalised spelling of a link is a link (Muse review, room 19115).
    assert anonymise.check("see Paint.NET/forum for it")
    assert anonymise.check("Paint.NET:8080 is open")
    assert anonymise.check("Paint.NET?ref=x")
    assert anonymise.check("Paint.NET#top")
    assert anonymise.check("it ends Paint.NET.") == []      # a full stop ends the sentence
    assert anonymise.check("try Paint.NET.com instead")      # an address, still caught
    assert anonymise.check("reviewed by @3840 yesterday")
    assert anonymise.check("thanks @12345")
    # A digit-leading handle with a suffix is not a width (Codex review, room 19121).
    assert anonymise.check("ask %@3840-name about it")
    assert anonymise.check("ask %@3840.social about it")
    assert anonymise.check("width (%@3840)") == []
    assert anonymise.check("ping @alice@mastodon.social about it")
    assert anonymise.check("see wheatland.photography for it")
# ===== SNAPSMACK EOF =====
