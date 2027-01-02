"""GHOSTED: the right photographs, the right posts, and nothing quietly lost."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

from __future__ import annotations

import json
import os
import sys
import zipfile
from dataclasses import replace
from pathlib import Path

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
ROOT = Path(__file__).resolve().parents[1]
for folder in (ROOT, ROOT / "tests", ROOT.parent / "_shared"):
    if str(folder) not in sys.path:
        sys.path.append(str(folder))

from ghosted import archive_reader, import_engine, job_store  # noqa: E402
from ghosted.destination_client import DestinationError  # noqa: E402
from ghosted.source_model import MediaRef, SourceBlog, SourceEntry  # noqa: E402
from test_ghosted import FakeDestinationClient  # noqa: E402

PICTURE = "__GHOST_URL__/content/images/2026/01/IMG_1.jpg"


def post(source_id="p1", *, title="Fog", slug="fog", body="<p>Words</p>", media=(), kind="post",
         published="2026-01-02 03:04:05"):
    return SourceEntry(source_id, kind, title, slug, body, published, published, published,
                       "published", media=tuple(MediaRef(u) for u in media), source_sha256="a" * 64)


def engine(tmp_path, entries, client, **more):
    blog = SourceBlog("ghost:1", "Blog", "", entries=tuple(entries), media_root=str(tmp_path / "export"))
    store = job_store.JobStore(tmp_path / "job.sqlite")
    said = []
    return import_engine.ImportEngine(blog, client, store, on_log=said.append, **more), store, said


def export_picture(tmp_path, name, data=b"PICTURE"):
    path = tmp_path / "export" / name
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_bytes(data)


# -- a different post already has the address ------------------------------

@pytest.mark.parametrize("kind", ["post", "page"])
def test_a_different_post_with_the_same_address_does_not_count_as_imported(tmp_path, kind):
    client = FakeDestinationClient()
    bucket = client.posts if kind == "post" else client.pages
    bucket[7] = {"slug": "about", "title": "About", "created_at": "2019-05-05 00:00:00"}
    run, store, said = engine(tmp_path, [post(title="About", slug="about", kind=kind)], client)
    result = run.run()
    assert result["summary"]["created"] == 1
    assert store.state("p1")["destination_id"] != 7
    assert any("already has a different" in line for line in said)


def test_a_new_export_of_the_same_blog_makes_no_duplicates(tmp_path):
    client = FakeDestinationClient()
    client.posts[7] = {"slug": "fog", "title": "Retitled since", "created_at": "2026-01-02 03:04:05"}
    run, store, _said = engine(tmp_path, [post()], client)
    assert run.run()["summary"]["created"] == 0
    assert store.state("p1")["destination_id"] == 7


@pytest.mark.parametrize("there, same", [
    ("2026-01-01 20:04:05", True),       # the same moment on a site in Calgary
    ("2026-01-02 08:49:05", True),       # and in Nepal, 5 hours 45 minutes ahead
    ("2026-01-02 03:05:05", False), ("2026-01-03 03:04:05", False), ("", False)])
def test_an_earlier_import_is_known_by_its_moment_in_any_time_zone(tmp_path, there, same):
    client = FakeDestinationClient()
    client.posts[7] = {"slug": "fog", "title": "Fog", "created_at": there}
    run, _store, _said = engine(tmp_path, [post()], client)
    assert run.run()["summary"]["created"] == (0 if same else 1)


@pytest.mark.parametrize("raw, utc", [
    ("2026-01-02T03:04:05.000Z", "2026-01-02 03:04:05"), ("2026-01-02 03:04:05", "2026-01-02 03:04:05"),
    ("2026-01-01T20:04:05-07:00", "2026-01-02 03:04:05"), ("2026-01-02T03:04:05.1Z", "2026-01-02 03:04:05"),
    ("", ""), ("soon", "")])
def test_ghost_times_are_read_as_utc(raw, utc):
    from ghosted.ghost_parser import _mysql_date
    assert _mysql_date(raw) == utc


# -- the right photograph ---------------------------------------------------

def test_a_folder_picture_with_the_same_name_elsewhere_is_not_used(tmp_path):
    export_picture(tmp_path, "content/images/IMG_1.jpg")
    with pytest.raises(FileNotFoundError):
        archive_reader.resolve_media(PICTURE, media_root=str(tmp_path / "export"), tempdir=tmp_path / "t")


def test_a_zip_picture_with_the_same_name_elsewhere_is_not_used(tmp_path):
    with zipfile.ZipFile(tmp_path / "g.zip", "w") as zf:
        zf.writestr("content/images/2025/12/IMG_1.jpg", b"OTHER")
    with pytest.raises(FileNotFoundError):
        archive_reader.resolve_media(PICTURE, zip_path=str(tmp_path / "g.zip"), tempdir=tmp_path / "t")


@pytest.mark.parametrize("inside", ["", "my-blog/"])
@pytest.mark.parametrize("url", [
    PICTURE,
    "https://example.invalid/content/images/2026/01/IMG_1.jpg",
    "https://example.invalid/blog/content/images/size/w1000/2026/01/IMG_1.jpg",
])
def test_the_picture_itself_is_found(tmp_path, inside, url):
    with zipfile.ZipFile(tmp_path / "g.zip", "w") as zf:
        zf.writestr("content/images/2025/12/IMG_1.jpg", b"OTHER")
        zf.writestr(inside + "content/images/2026/01/IMG_1.jpg", b"RIGHT")
    path, _sum, _mime = archive_reader.resolve_media(
        url, zip_path=str(tmp_path / "g.zip"), tempdir=tmp_path / "t")
    assert path.read_bytes() == b"RIGHT"


@pytest.mark.parametrize("held", ["content/images/", "images/", ""])
def test_the_chosen_folder_may_be_the_export_content_or_images(tmp_path, held):
    export_picture(tmp_path, held + "2026/01/IMG_1.jpg", b"RIGHT")
    path, _sum, _mime = archive_reader.resolve_media(
        PICTURE, media_root=str(tmp_path / "export"), tempdir=tmp_path / "t")
    assert path.read_bytes() == b"RIGHT"


def test_a_repeated_picture_and_its_caption_both_survive(tmp_path):
    export_picture(tmp_path, "content/images/2026/01/a.jpg")
    url = "https://example.invalid/content/images/2026/01/a.jpg?x=1&y=2"
    escaped = url.replace("&", "&amp;")
    body = (f'<figure class="kg-card"><img src="{escaped}"><figcaption>Low water</figcaption></figure>'
            f'<figure class="kg-card"><img src="{escaped}"></figure>')
    client = FakeDestinationClient()
    run, _store, _said = engine(tmp_path, [post(body=body, media=[url])], client)
    run.run()
    content = client.posts[201]["content"]
    assert content.count("[img:g101]") == 2
    assert "<img" not in content and "Low water" in content and content.count("<figure") == 1


# -- one bad item, and stopping --------------------------------------------

def test_one_missing_picture_does_not_hold_back_the_other_posts(tmp_path):
    client = FakeDestinationClient()
    run, store, _said = engine(tmp_path, [post(media=[PICTURE]), post("p2", slug="two")], client)
    result = run.run()
    assert [p["slug"] for p in client.posts.values()] == ["two"]
    assert store.state("p1")["state"] == "failed"
    assert len(result["not_imported"]) == 1 and "Fog" in result["not_imported"][0]
    # Once the picture is there, the next run brings the post.
    export_picture(tmp_path, "content/images/2026/01/IMG_1.jpg")
    assert run.run()["not_imported"] == []
    assert len(client.posts) == 2


@pytest.mark.parametrize("item_only", [True, False])
def test_only_a_refusal_of_one_post_is_stepped_over(tmp_path, item_only):
    client = FakeDestinationClient()
    create = client.create_post

    def refuse(body):
        if body["source_id"] == "p1":
            raise DestinationError("no", item_only=item_only)
        return create(body)

    client.create_post = refuse
    run, _store, _said = engine(tmp_path, [post(), post("p2", slug="two")], client)
    if item_only:
        run.run()
        assert len(client.posts) == 1
    else:
        with pytest.raises(DestinationError):
            run.run()
        assert client.posts == {}


def test_stopping_among_the_pictures_does_not_send_half_a_post(tmp_path):
    for name in ("a", "b"):
        export_picture(tmp_path, f"content/images/{name}.jpg", name.encode())
    client = FakeDestinationClient()
    urls = [f"__GHOST_URL__/content/images/{n}.jpg" for n in "ab"]
    run, store, _said = engine(tmp_path, [post(media=urls)], client)
    upload = client.upload_media

    def upload_then_stop(*a, **k):
        run.cancel()
        return upload(*a, **k)

    client.upload_media = upload_then_stop
    result = run.run()
    assert client.posts == {} and result["cancelled"]
    assert store.state("p1")["state"] == "pending"
    client.upload_media = upload
    run.cancelled.clear()
    run.run()
    assert len(client.posts[201]["bucket_image_ids"]) == 2


# -- the window -------------------------------------------------------------

@pytest.fixture
def window(monkeypatch, tmp_path):
    from PySide6.QtWidgets import QApplication, QMessageBox
    QApplication.instance() or QApplication([])
    from ghosted import ui
    sites = [{"name": n, "site_url": f"https://{n}.invalid", "api_key": "old-" + n} for n in ("one", "two")]
    monkeypatch.setattr(ui.snap_connections, "connection_inventory", lambda _kind: (sites, []))
    for name in ("information", "critical", "warning"):
        monkeypatch.setattr(QMessageBox, name, lambda *a, **k: None)
    monkeypatch.setattr(ui.snap_home, "config_dir", lambda _tool: str(tmp_path / "config"))
    monkeypatch.setattr(ui, "snap_native_creds", None)
    monkeypatch.setattr(ui.snap_creds, "set_site", lambda *a: None)
    # Never the saved window size of whoever runs this.
    settings = ui.QSettings(str(tmp_path / "window.ini"), ui.QSettings.Format.IniFormat)
    monkeypatch.setattr(ui, "QSettings", lambda *_a: settings)
    win = ui.Window()
    yield win
    win.engine = None
    win.close()


def test_the_new_key_is_still_shown_after_looking_at_another_site(window):
    window.key.setText("new-one")
    window._save_key()
    window.profile.setCurrentIndex(1)
    assert window.key.text() == "old-two"
    window.profile.setCurrentIndex(0)
    assert window.key.text() == "new-one"


def test_an_export_that_cannot_be_read_does_not_leave_the_last_one_ready(window, tmp_path):
    window.blog = SourceBlog("ghost:old", "Old blog", "", entries=(post(),))
    window.run_btn.setEnabled(True)
    window.candidates = [archive_reader.GhostCandidate("json", tmp_path / "missing.json")]
    window._feed_changed(0)
    assert window.blog is None and not window.run_btn.isEnabled()


def test_no_second_import_starts_and_the_report_is_about_the_one_that_ran(window, monkeypatch, tmp_path):
    first = SourceBlog("ghost:first", "First", "", entries=(post(),))
    window.blog, window._run_site, window.engine = first, "https://one.invalid", object()

    class Ready:
        def preflight(self):
            return {"compatible": True, "import_authorized": True}

    monkeypatch.setattr(window, "_client", Ready)
    window._test()
    assert not window.run_btn.isEnabled()
    window.blog = replace(first, source_id="ghost:second", title="Second")
    window.profile.setCurrentIndex(1)
    window._finished(({"summary": {"failed": 1}, "not_imported": ["NOT IMPORTED: post 'Fog': gone"]},
                      tmp_path, first))
    written = json.loads((tmp_path / "ghosted-manifest.json").read_text(encoding="utf-8"))
    assert written["source_title"] == "First"
    assert "NOT IMPORTED" in written["warnings"][0]
    # The other site has not been tested, so it does not become ready.
    assert not window.run_btn.isEnabled()


# -- the command line --------------------------------------------------------

def test_the_command_line_lists_saved_imports(monkeypatch, tmp_path):
    from argparse import Namespace
    import importlib.util
    import snap_home
    monkeypatch.setattr(snap_home, "config_dir", lambda _tool: str(tmp_path))
    store = job_store.JobStore(tmp_path / "jobs" / "abc" / "job.sqlite")
    store.seed([post()])
    store.close()
    spec = importlib.util.spec_from_file_location("ghosted_cli", ROOT / "app_cli.py")
    cli = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(cli)
    assert cli.execute(Namespace(command="jobs")) == {
        "jobs": [{"job": "abc", "items": {"pending": 1}}], "count": 1}

# ===== SNAPSMACK EOF =====
