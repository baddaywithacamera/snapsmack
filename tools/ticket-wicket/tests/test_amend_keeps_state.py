"""SS-1125. Amending a ticket's text does not change its state.

`tw triage --body` was the only way to write a body, and triage also sets the
state to TRIAGED, so appending a note to a resolved ticket moved it back to
triaged. `tw amend` writes the body and nothing else. These run the real
command line against a scratch store.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
import sys

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if BASE not in sys.path:
    sys.path.insert(0, BASE)

import tw                                             # noqa: E402
from ticketwicket import model, store as storemod     # noqa: E402


def _ticket(tmp_path, state):
    db = str(tmp_path / "t.db")
    s = storemod.Store(path=db, actor=model.CLAUDE)
    t = s.create(title="A fault", body="first body", reporter="", reporter_channel="",
                  original="", security=False, data_at_risk=False, usability="",
                  affected=1, pulse=False)
    if state != t.state:
        s.update(t.id, state=state)
    return db, t.id


def _run(db, *argv):
    return tw.main(["--db", db, "--as", "claude", *argv])


def _read(db, tid):
    return storemod.Store(path=db, actor=model.CLAUDE).get(tid)


def test_amend_keeps_a_resolved_ticket_resolved(tmp_path):
    db, tid = _ticket(tmp_path, model.RESOLVED)
    assert _run(db, "amend", tid, "--body", "first body\n\nA later note.") == 0
    t = _read(db, tid)
    assert t.body == "first body\n\nA later note."
    assert t.state == model.RESOLVED


def test_amend_keeps_a_new_ticket_new(tmp_path):
    db, tid = _ticket(tmp_path, model.NEW)
    assert _run(db, "amend", tid, "--body", "rewritten") == 0
    assert _read(db, tid).state == model.NEW


def test_amend_reads_a_body_file(tmp_path):
    db, tid = _ticket(tmp_path, model.WAITING)
    draft = tmp_path / "draft.txt"
    long_body = "x" * 40000          # past the Windows command-line limit (SS-1133)
    draft.write_text(long_body, encoding="utf-8")
    assert _run(db, "amend", tid, "--body-file", str(draft)) == 0
    t = _read(db, tid)
    assert t.body == long_body and t.state == model.WAITING


def test_amend_refuses_an_empty_body(tmp_path):
    db, tid = _ticket(tmp_path, model.RESOLVED)
    assert _run(db, "amend", tid, "--body", "   ") == 2
    assert _read(db, tid).body == "first body"


def test_triage_still_triages(tmp_path):
    # The control: the old route still moves the state, which is why amend exists.
    db, tid = _ticket(tmp_path, model.RESOLVED)
    assert _run(db, "triage", tid, "--body", "note") == 0
    assert _read(db, tid).state == model.TRIAGED

# ===== SNAPSMACK EOF =====
