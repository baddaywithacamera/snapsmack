"""SS-1611: a link added in Visual, saved in a draft, reaches the published post.

The owner added a link on the words "openly gay thermal camera" in a COLD TAKE
draft, saved it, and later sent it as an update to the live post. The post went
out with the words and no link. The 0.7.58 Visual exporter (and, by the record
in test_ss1611_legacy_saved_links.py, 0.7.64's) wrote each paragraph as
``block.text()``, which is the visible words only: the URL never reached the
saved draft, so nothing downstream could send it.

The other two SS-1611 tests send straight from the editor's in-memory draft.
This one goes through the steps the owner took: link added in Visual, draft
written to disk by the same calls TakeMode._save makes, the editor closed, the
send done by SyncEngine from the draft file on disk, then the draft reopened in
a fresh editor and sent again as an update, in Visual and in Text.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""

import json
from types import SimpleNamespace

import pytest
from PIL import Image
from PySide6.QtWidgets import QApplication

import sumna_offline as O
from coldsnap_qt import biggie, canvas
from coldsnap_qt.mode_take import TakeMode
from parity_capture import isolated_settings
from sumna_post import SmacktalkPoster

URL = "https://example.test/gear?kind=thermal&who=camera"
LABEL = "openly gay thermal camera"
WIRE_LINK = ('<a href="https://example.test/gear?kind=thermal&amp;who=camera"'
             ' target="_blank" rel="noopener">openly gay thermal camera</a>')


class FakeSite:
    """Answers the SMACKPRESS post endpoint. Reads after the send (the
    published-post cache and verify) get an empty, non-exact answer."""

    def __init__(self):
        self.headers = {}
        self.requests = []
        self.reads = []

    def post(self, url, json, timeout):
        assert url.endswith("smackpress/posts"), url
        self.requests.append(json)
        return self

    def get(self, url, **kwargs):
        assert "smackpress/posts" in url, url
        self.reads.append(url)
        return SimpleNamespace(status_code=200, raise_for_status=lambda: None,
                               json=lambda: {"posts": [], "exact": False})

    def raise_for_status(self):
        pass

    @property
    def status_code(self):
        return 200

    def json(self):
        return {"post_id": 4, "slug": "the-original-url"}


def _poster(site):
    poster = SmacktalkPoster("https://example.test", "fixture", session=site)
    poster._record_to_library = lambda *args: None
    return poster


def _close(mode, app):
    mode.close()
    mode.deleteLater()
    app.processEvents()


@pytest.mark.parametrize("reopen_in_visual", [True, False])
def test_visual_link_survives_save_disk_send_and_reopened_update(
        tmp_path, monkeypatch, reopen_in_visual):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    app = QApplication.instance() or QApplication([])
    blocks = [
        {"type": "para", "text": f"I took the {LABEL} to the show."},
        {"type": "para", "text": "Second paragraph & no link."},
    ]
    # The live post already has its photograph on the site (an update).
    photo = tmp_path / "camera.jpg"
    Image.new("RGB", (600, 400), (40, 110, 180)).save(str(photo), "JPEG")
    seed = O.Draft(draft_id="ss1611-disk", kind=O.KIND_SMACKTALK,
                   mode=O.MODE_SMACKTALK, title="Thermal essay",
                   body_blocks=biggie.blocks_to_json(blocks),
                   images=[O.DraftImage(local_path=str(photo), filename="camera.jpg",
                                        remote_image_id=81)],
                   remote_post_id=4, destination_url="https://example.test", slug="the-original-url")

    with isolated_settings(tmp_path):
        # 1. Add the link in Visual and save the draft the way _save does.
        mode = TakeMode(lambda: {})
        try:
            session = mode.rail.ensure_session()
            session.add_draft(seed, copy_images=False)
            mode._edit(session.load_draft(seed.draft_id))
            assert mode.body.is_biggie()
            visual = mode.body.canvas
            found = visual.document().find(LABEL)
            assert not found.isNull()
            visual.setTextCursor(found)
            monkeypatch.setattr(canvas, "link_values", lambda *_: (URL, LABEL, True, False))
            visual.insert_link()
            saved = mode._build_draft(session)
            saved.status = O.ST_READY
            session.add_draft(saved, copy_images=False)
            draft_id = saved.draft_id
        finally:
            _close(mode, app)

        # 2. The URL is in the draft file on disk, not only in the editor.
        on_disk = json.loads(open(session._draft_path(draft_id), encoding="utf-8").read())
        assert WIRE_LINK in json.loads(on_disk["body_blocks"])[0]["text"], on_disk["body_blocks"]

        # 3. Send from disk, as DraftsPanel._send does.
        first = FakeSite()
        results = O.SyncEngine(session, _poster(first)).sync_all()
        assert results[draft_id].ok, results[draft_id].message
        assert len(first.requests) == 1
        assert first.requests[0]["post_id"] == 4
        assert WIRE_LINK in first.requests[0]["content"], first.requests[0]["content"]

        # 4. Reopen the saved draft in a fresh editor and send it again as an update.
        mode = TakeMode(lambda: {})
        try:
            session = mode.rail.ensure_session()
            mode._edit(session.load_draft(draft_id))
            visual = mode.body.canvas
            assert visual.toPlainText().startswith(f"I took the {LABEL} to the show.")
            if not reopen_in_visual:
                mode.body._set_biggie(False)
                assert WIRE_LINK in mode.body.toPlainText(), mode.body.toPlainText()
            resent = mode._build_draft(session)
        finally:
            _close(mode, app)
        second = FakeSite()
        result = _poster(second).sync_smacktalk(resent)
        assert result.ok, result.message
        assert len(second.requests) == 1
        packet = second.requests[0]
        assert (packet["post_id"], packet["slug"]) == (4, "the-original-url")
        assert WIRE_LINK in packet["content"], packet["content"]
        assert "Second paragraph" in packet["content"]


# ===== SNAPSMACK EOF =====
