"""A WordPress number means one post on one blog. Two blogs moved with the same
SMACKPRESS must not share records, or the second overwrites the first's posts.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import importlib.util
import os
import sqlite3
import sys
import time
from pathlib import Path
from types import SimpleNamespace

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import smackpress_qt  # noqa: F401  (puts coldsnap + _shared on sys.path)
from smackpress import config, db, wp_client, wp_source
from sumna_offline import KIND_SMACKTALK, MODE_SMACKTALK, Draft

# COLD SNAP has an app_cli too, so this one is loaded by its path.
_spec = importlib.util.spec_from_file_location("smackpress_app_cli", ROOT / "app_cli.py")
app_cli = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(app_cli)

A, B, SNAP = "https://blog-a.test", "https://blog-b.test", "https://snap.test/one"
HELLO_A = {"id": 1, "slug": "hello-world", "title": "Hello world!", "date": "2019-03-01T10:00:00"}
HELLO_B = {**HELLO_A, "date": "2022-07-09T10:00:00"}


@pytest.fixture(autouse=True)
def records(tmp_path, monkeypatch):
    monkeypatch.setattr(config, "DB_DIR", tmp_path)
    monkeypatch.setattr(config, "DB_PATH", tmp_path / "smackpress.db")
    config.set("wp_url", A)


def _moved(post, snap_id, site=SNAP):
    db.upsert_post(post["id"], wp_slug=post["slug"], wp_date=post["date"], wp_title=post["title"])
    db.mark_migrated(post["id"], snap_id, f"{site}/post/{post['slug']}")


def _old(post, snap_id):
    """A record as the earlier program wrote it: no blog."""
    con = config.get_db()
    con.execute("INSERT INTO posts (wp_id, wp_slug, wp_date, snap_post_id, snap_url, notes) "
                "VALUES (?,?,?,?,?,'print size')",
                (post["id"], post["slug"], post["date"], snap_id, f"{SNAP}/post/{post['slug']}"))
    con.commit()


@pytest.fixture
def pane(monkeypatch, tmp_path):
    from PySide6.QtWidgets import QApplication
    from smackpress_qt.source_pane import SourcePane
    QApplication.instance() or QApplication([])
    monkeypatch.setattr(wp_source, "draft_from_wp", lambda full, *_a, **_k: Draft(
        draft_id="d", kind=KIND_SMACKTALK, mode=MODE_SMACKTALK, title=full["title"], slug=full["slug"], post_date=full["date"]))
    shown = SourcePane()
    shown.workdir_provider = lambda: str(tmp_path)
    shown.destination_url_provider = lambda: SNAP
    yield shown
    shown.close()


def _pull(pane, monkeypatch, post):
    from PySide6.QtWidgets import QApplication
    monkeypatch.setattr(wp_client, "get_post", lambda _id: dict(post))
    got = []
    pane.draft_ready.connect(lambda draft, *_a: got.append(draft))
    pane._on_listed({"posts": [post]}, "post")
    pane.list.setCurrentRow(0)
    pane._pull()
    until = time.monotonic() + 10
    while not got and time.monotonic() < until:
        QApplication.processEvents()
        time.sleep(0.01)
    assert got, pane.status.text()
    return got[0]


def test_the_second_blogs_post_does_not_replace_the_firsts(pane, monkeypatch):
    _moved(HELLO_A, 501)
    config.set("wp_url", B)
    assert not _pull(pane, monkeypatch, HELLO_B).remote_post_id
    config.set("wp_url", A)
    assert _pull(pane, monkeypatch, HELLO_A).remote_post_id == 501


def test_a_post_moved_to_one_site_is_new_on_another(pane, monkeypatch):
    _moved(HELLO_A, 501, "https://snap.test/two")
    assert not _pull(pane, monkeypatch, HELLO_A).remote_post_id


def test_an_older_record_is_used_only_for_the_same_post(pane, monkeypatch):
    _old(HELLO_A, 501)
    config.set("wp_url", B)
    assert not _pull(pane, monkeypatch, HELLO_B).remote_post_id
    assert db.get_post(1)["snap_post_id"] is None
    config.set("wp_url", A)
    _pull(pane, monkeypatch, HELLO_A)
    assert db.get_post(1)["snap_post_id"] == 501       # still shown as moved
    con = config.get_db()
    assert tuple(con.execute("SELECT snap_post_id, notes FROM posts").fetchone()) == (501, "print size")


def test_an_older_record_never_picks_the_post_to_replace(pane, monkeypatch):
    """A copy of blog A has the same number, slug and date."""
    _old(HELLO_A, 501)
    config.set("wp_url", B)
    for _again in range(2):
        assert not _pull(pane, monkeypatch, HELLO_A).remote_post_id
    # The destination itself can still say the post is there.
    pane.existing_destination_lookup = lambda slug, _kind: 501 if slug == "hello-world" else 0
    config.set("wp_url", A)
    assert _pull(pane, monkeypatch, HELLO_A).remote_post_id == 501
    db.mark_migrated(1, 501, f"{SNAP}/post/hello-world")
    del pane.existing_destination_lookup
    assert _pull(pane, monkeypatch, HELLO_A).remote_post_id == 501


def test_an_older_record_can_still_be_marked_moved():
    _old(HELLO_A, 501)
    db.mark_migrated(1, 502, f"{SNAP}/post/hello-world")
    assert db.get_post(1)["snap_post_id"] == 502


def test_a_new_address_clears_the_earlier_blogs_list(pane):
    pane.wp_url.setText(A)
    pane._on_listed({"posts": [HELLO_A]}, "post")
    pane._save_creds()
    assert pane.list.count() == 1
    pane.wp_url.setText(B)
    pane._save_creds()
    assert pane.list.count() == 0


@pytest.mark.parametrize("url", [
    f"{SNAP}/post/a", f"{SNAP}/page.php?slug=a", f"{SNAP}/page.php?id=5", f"{SNAP}/?p=5"])
def test_the_destination_is_read_from_every_kind_of_link(url):
    record = {"wp_site": A, "from_old": 0, "snap_post_id": 5, "snap_url": url}
    assert db.moved_to(record, SNAP + "/") == 5
    assert db.moved_to(record, "https://snap.test") == 0


def test_the_command_line_lists_both_blogs_and_loses_none_between_pages():
    _moved(HELLO_A, 501)
    config.set("wp_url", B)
    _moved(HELLO_B, 502)
    _moved({**HELLO_B, "id": 2, "slug": "two"}, 503)
    args = SimpleNamespace(db=str(config.DB_PATH), command="tracked", after=0, limit=1)
    first = app_cli.execute(args)
    assert {r["snap_post_id"] for r in first["items"]} == {501, 502}
    args.after = first["next_after"]
    assert [r["snap_post_id"] for r in app_cli.execute(args)["items"]] == [503]


def test_the_command_line_reads_a_file_from_before_blogs_were_kept(tmp_path):
    path = tmp_path / "before.db"
    with sqlite3.connect(path) as con:
        con.execute("CREATE TABLE posts (wp_id INTEGER PRIMARY KEY, wp_slug TEXT)")
        con.execute("INSERT INTO posts VALUES (7, 'seven')")
    con.close()
    args = SimpleNamespace(db=str(path), command="tracked", after=0, limit=5)
    assert app_cli.execute(args) == {"items": [{"wp_id": 7, "wp_slug": "seven"}], "next_after": None}


# ===== SNAPSMACK EOF =====
