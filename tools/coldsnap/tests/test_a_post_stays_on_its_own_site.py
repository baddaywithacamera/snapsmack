# SNAPSMACK_EOF_HEADER
"""A published post opened from one site must never be sent to another.

Real windows, real drafts on disk and the real sender; only the network is fake.
"""

import os
import sys

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, ROOT)

import pytest
from PySide6.QtWidgets import QApplication

import config as cfg_module
import profile_manager
import sumna_offline as O
import sumna_post
from coldsnap_qt.connect_panel import ConnectPanel
from coldsnap_qt.mode_take import TakeMode

A, B = "https://example.test/one", "https://example.test/two"


@pytest.fixture()
def take(tmp_path, monkeypatch):
    QApplication.instance() or QApplication([])
    config = {"url": A}
    mode = TakeMode(lambda: config)
    mode.rail.store = O.SessionStore(str(tmp_path / "sessions"))
    mode.rail.session = mode.rail.store.create("Batch", O.MODE_SMACKTALK)
    monkeypatch.setattr(mode, "_mirror_sqlite", lambda _draft, **_kwargs: None)
    yield mode, mode.rail.session, config
    mode.close()


class _Network:
    def __init__(self):
        self.sent = []
        self.headers = {}

    def post(self, url, json=None, **_kwargs):
        self.sent.append((url, json))

        class Reply:
            status_code = 200

            @staticmethod
            def raise_for_status():
                pass

            @staticmethod
            def json():
                return {"ok": True, "post_id": json.get("post_id") or 7}

        return Reply()

    def get(self, *_args, **_kwargs):
        class Reply:
            status_code = 200

            @staticmethod
            def json():
                return {"posts": [], "exact": True}

        return Reply()


def _send(session, draft, site):
    network = _Network()
    poster = sumna_post.SmacktalkPoster(site, "k" * 64, session=network)
    poster._record_to_library = lambda *a, **k: None
    poster._cache_published_post = lambda *a, **k: None
    result = O.SyncEngine(session, poster).sync_all([draft])[draft.draft_id]
    return result, network.sent


def _opened(mode, session):
    """Open post 42 from site A, as the window does, and queue it."""
    post = {"id": 42, "slug": "about-light", "title": "About light",
            "content": "<p>Words.</p>", "status": "published"}
    mode._published_post_loaded({
        "post": post, "draft": mode._draft_from_remote(post, site=A),
        "action": "separate", "session": session, "active_id": "", "selected_site": A})
    draft = mode._build_draft(session)
    draft.images = [O.DraftImage(local_path="", filename="a.jpg", remote_image_id=5,
                                 is_cover=True)]
    draft.status = O.ST_READY
    session.save_draft(draft)
    return session.load_draft(draft.draft_id)


def test_an_opened_post_is_not_sent_to_another_site(take):
    mode, session, config = take
    draft = _opened(mode, session)
    config["url"] = B
    result, sent = _send(session, draft, B)
    assert sent == [], "post 42 on the other site was overwritten"
    assert not result.ok
    assert "example.test/one" in result.message and "example.test/two" in result.message
    assert session.load_draft(draft.draft_id).status == O.ST_READY


def test_the_same_address_over_http_is_another_site(take):
    mode, session, _config = take
    plain = A.replace("https:", "http:")
    result, sent = _send(session, _opened(mode, session), plain)
    assert sent == [] and not result.ok
    assert A in result.message and plain in result.message
    assert "Open published" in result.message        # the way back after a move


def test_an_opened_post_still_updates_its_own_site(take):
    mode, session, _config = take
    result, sent = _send(session, _opened(mode, session), A + "/")
    assert result.ok, result.message
    assert sent[-1][0].startswith(A) and sent[-1][1]["post_id"] == 42


def test_an_attached_draft_remembers_the_site_of_its_post(take):
    mode, session, _config = take
    draft = O.Draft(draft_id="mine", kind=O.KIND_SMACKTALK, mode=O.MODE_SMACKTALK,
                    title="Mine", caption="Words")
    session.add_draft(draft, copy_images=False)
    mode._edit(draft)
    mode._published_post_loaded({
        "post": {"id": 42, "slug": "about-light"}, "draft": None, "action": "attach",
        "session": session, "active_id": "mine", "selected_site": A})
    assert session.load_draft("mine").destination_url == A


def test_a_sent_post_remembers_where_it_went(take):
    _mode, session, _config = take
    draft = O.Draft(draft_id="new", kind=O.KIND_SMACKTALK, mode=O.MODE_SMACKTALK,
                    title="New", caption="Words", status=O.ST_READY,
                    images=[O.DraftImage(local_path="", filename="a.jpg",
                                         remote_image_id=5, is_cover=True)])
    session.save_draft(draft)
    result, _sent = _send(session, draft, A)
    assert result.ok, result.message
    result, sent = _send(session, session.load_draft("new"), B)
    assert sent == [] and not result.ok


@pytest.mark.parametrize("site", [A, B])
def test_an_older_draft_that_names_no_site_is_kept_but_not_sent(take, site):
    mode, session, config = take
    draft = _opened(mode, session)
    draft.destination_url = ""            # as saved before the site was kept
    session.save_draft(draft)
    mode._edit(session.load_draft(draft.draft_id))
    config["url"] = site
    draft = mode._build_draft(session)
    draft.status = O.ST_READY
    session.save_draft(draft)
    result, sent = _send(session, draft, site)
    assert sent == [] and not result.ok
    assert "Open published" in result.message
    kept = session.load_draft(draft.draft_id)
    assert (kept.status, kept.title, kept.remote_post_id, kept.destination_url) == (
        O.ST_READY, "About light", 42, "")


def test_an_older_draft_is_sent_after_it_is_attached_again(take):
    mode, session, _config = take
    draft = _opened(mode, session)
    draft.destination_url = ""
    session.save_draft(draft)
    mode._edit(session.load_draft(draft.draft_id))
    mode._published_post_loaded({
        "post": {"id": 42, "slug": "about-light"}, "draft": None, "action": "attach",
        "session": session, "active_id": draft.draft_id, "selected_site": A})
    draft = mode._build_draft(session)
    draft.status = O.ST_READY
    session.save_draft(draft)
    result, sent = _send(session, draft, A)
    assert result.ok, result.message
    assert sent[-1][1]["post_id"] == 42


def test_a_list_that_arrives_after_a_site_change_is_not_offered(take, monkeypatch):
    mode, _session, config = take
    workers = []

    class Later:
        def __init__(self, *, target, **_kwargs):
            workers.append(target)

        def start(self):
            pass

    class Poster:
        base_url = A

        @staticmethod
        def list_posts():
            return [{"id": 42, "title": "About light"}]

    monkeypatch.setattr("coldsnap_qt.mode_take.threading.Thread", Later)
    offered = []

    class Dialog:
        def __init__(self, posts):
            offered.append(posts)

        @staticmethod
        def exec():
            return 0

    monkeypatch.setattr(mode, "_build_open_published_dialog", Dialog)
    mode._start_published_list(Poster())
    config["url"] = B
    workers[0]()
    QApplication.processEvents()
    assert offered == []
    assert mode._published_list_active is False

    config["url"] = A
    mode._start_published_list(Poster())
    workers[1]()
    QApplication.processEvents()
    assert len(offered) == 1


def test_finished_background_checks_do_not_change_the_chosen_site(monkeypatch):
    QApplication.instance() or QApplication([])
    sites = {name: {"url": f"https://{name}.test", "api_key": "k", "smackpress_key": "",
                    "site_mode": "photoblog"} for name in ("one", "two")}
    monkeypatch.setattr(cfg_module, "load", lambda: {"url": "https://one.test", "api_key": "k"})
    monkeypatch.setattr(cfg_module, "save", lambda _config: None)
    monkeypatch.setattr(profile_manager, "list_profiles", lambda: list(sites))
    monkeypatch.setattr(profile_manager, "load_profile", lambda name: dict(sites[name]))
    monkeypatch.setattr(profile_manager, "cache_site_mode", lambda *_args: None)
    monkeypatch.setattr(ConnectPanel, "_begin_async_load", lambda self: None)
    monkeypatch.setattr(ConnectPanel, "_start_mode_discovery", lambda self: None)
    panel = ConnectPanel()
    panel.set_suite_mode("photoblog", "SOLO")
    panel._apply_loaded_sites({"config": cfg_module.load(), "cache": {
        name: {"url": row["url"], "api_key": "k", "mode": "photoblog"}
        for name, row in sites.items()}})
    panel.set_suite_mode("carousel", "STACK")
    panel.set_suite_mode("photoblog", "SOLO")
    panel.profile_combo.setCurrentIndex(panel.profile_combo.findData("two"))
    assert panel.config["url"] == "https://two.test"
    panel._apply_discovered_modes({"one": "photoblog"})
    assert panel.profile_combo.currentData() == "two"
    assert panel.config["url"] == "https://two.test"
    panel.close()


# ===== SNAPSMACK EOF =====
