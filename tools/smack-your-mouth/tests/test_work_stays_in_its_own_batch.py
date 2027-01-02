"""A pull or a send belongs to the batch it was started from.

On Linux another batch can be chosen while one is running.

# SNAPSMACK_EOF_HEADER
"""
import os
import sys

import pytest

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path[:0] = [ROOT, os.path.join(os.path.dirname(ROOT), "_shared")]

import fleet  # noqa: E402
import moderation_offline as mo  # noqa: E402
import smackmouth_core as sc  # noqa: E402

ROW = {"id": 7, "comment_author": "Cordwainer Bird", "comment_text": "hi"}


@pytest.fixture()
def core(tmp_path, monkeypatch):
    """A controller with no settings file, no key store and no network."""
    monkeypatch.setattr(sc.cfg_module, "save", lambda *_a: None)
    it = sc.MouthCore.__new__(sc.MouthCore)
    it.config, it.reply_author = {}, ""
    it.one_off_url = it.one_off_key = ""
    it.skipped_profiles = []
    it.store = mo.SessionStore(str(tmp_path / "batches"))
    it.session = it.store.create("first")
    it.fleet = [fleet.SiteEntry(name=n, site_url=f"https://{n}.test",
                                site_key=f"{n}.test", api_key="k") for n in ("one", "two")]
    return it


def switch_on(core, monkeypatch, method, answer):
    """The owner picks a new batch while the first site is being asked."""
    first = core.session

    def asked(*_a, **_k):
        if core.session is first:
            core.new_session()
        return answer
    monkeypatch.setattr(sc.MouthConnection, method, asked)
    return first


@pytest.mark.parametrize("pull", [
    lambda core: core.pull_all(),
    lambda core: core.pull_one("https://one.test", "k"),
])
def test_pulled_comments_land_in_the_batch_that_asked(core, monkeypatch, pull):
    first = switch_on(core, monkeypatch, "pull_pending", [ROW])
    added = pull(core)["added"]
    assert core.session is not first
    assert len(first.list_items()) == added
    assert core.session.list_items() == []


def test_a_send_records_every_result_in_the_batch_it_came_from(core, monkeypatch):
    for entry in core.fleet:
        core.session.ingest_pull(entry.as_ingest_site(), [ROW])
    for item in core.session.list_items():
        core.set_decision(item.item_id, "approve")
    monkeypatch.setattr(sc.MouthPoster, "verify_decision", lambda *_a: True)
    first = switch_on(core, monkeypatch, "apply_action", (True, ""))
    assert core.sync_run()["ok"] == 2
    assert [it.status for it in first.list_items()] == [mo.ST_SYNCED] * 2
    assert core.session.list_items() == []


def test_a_reply_typed_while_the_batch_changed_is_saved_in_its_own(core, monkeypatch):
    monkeypatch.setattr(sc.MouthConnection, "pull_pending", lambda *_a, **_k: [ROW])
    core.pull_one("https://one.test", "k")
    first, item = core.session, core.session.list_items()[0]
    core.new_session()
    assert core.flush_replies([[item.item_id, "thanks"]], first.session_id) == {"saved": 1}
    assert core.store.load(first.session_id).list_items()[0].reply_text == "thanks"
    assert core.session.list_items() == []


def test_a_site_nobody_has_asked_does_not_claim_an_empty_queue(core):
    assert [row["tag"] for row in core.fleet_payload()] == ["not probed"] * 2


def test_clearing_a_decision_is_shown_as_cleared(core):
    core.session.ingest_pull(core.fleet[0].as_ingest_site(), [ROW])
    item_id = core.session.list_items()[0].item_id
    assert core.set_decision(item_id, "delete")["status"] == mo.ST_READY
    assert core.set_decision(item_id, "none")["status"] == mo.ST_PULLED

# ===== SNAPSMACK EOF =====
