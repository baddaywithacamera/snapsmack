"""Posts go to the site the question names, and progress names the right posts.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import queue
import sys
import threading
import time
from pathlib import Path
from types import SimpleNamespace

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import job_state
import main
import unzucker_core
from ig_parser import ParsedPost
from poster import PostResult

A, B = "https://one.test", "https://two.test"


class Client:
    gates, broken = {}, set()

    def __init__(self, url, key):
        self.base_url = url

    def ping(self):
        if self.base_url in self.gates:
            assert self.gates[self.base_url].wait(5)
        return (self.base_url not in self.broken), "answer"

    def fetch_site_data(self):
        return SimpleNamespace(_cat_display={}, _album_display={}, site=self.base_url)


@pytest.fixture(autouse=True)
def private_jobs(tmp_path, monkeypatch):
    jobs = tmp_path / "jobs"
    jobs.mkdir()
    monkeypatch.setattr(job_state, "_JOBS_DIR", str(jobs))
    monkeypatch.setattr(unzucker_core, "UnzuckerClient", Client)
    monkeypatch.setattr(main, "UnzuckerClient", Client)
    monkeypatch.setattr(Client, "gates", {})
    monkeypatch.setattr(Client, "broken", set())


@pytest.fixture
def runs(monkeypatch):
    """Every run posts its whole list at once and reports it uploaded."""
    seen = []

    def run_migration(client, posts, site_data, on_progress, **_):
        seen.append((client.base_url, site_data.site, [p.original_index for p in posts]))
        for n, _post in enumerate(posts):
            on_progress(n + 1, len(posts), PostResult(n, True, "Posted", post_id=100 + n))

    monkeypatch.setattr(unzucker_core.poster_module, "run_migration", run_migration)
    return seen


def posts(count=4):
    return [ParsedPost(ig_timestamp=n, original_index=n) for n in range(count)]


def session(count=4, site=A):
    s = unzucker_core.Session()
    s.posts = posts(count)
    s.job = job_state.JobState("job", "folder", site)
    return s


def finish(s):
    end = time.time() + 5
    while s.posting and time.time() < end:
        s.poll()
        time.sleep(0.01)
    assert not s.posting


# --- the page's engine (Linux) ---------------------------------------------

def test_the_question_names_the_connected_site_not_the_address_box():
    s = session()
    s.connect(A, "k")
    s.config["url"] = B
    assert s.migration_preview()["dest"] == "one.test"


def test_a_failed_connect_leaves_no_earlier_site_to_post_to():
    s = session()
    s.connect(A, "k")
    Client.broken.add(B)
    with pytest.raises(RuntimeError):
        s.connect(B, "k")
    assert "error" in s.migration_preview()
    assert "error" in s.start_migration()


def test_a_slow_earlier_connect_does_not_replace_the_later_one():
    s = session()
    Client.gates[A] = threading.Event()
    answers = []
    slow = threading.Thread(target=lambda: answers.append(s.connect(A, "k")))
    slow.start()
    while not s._connect_ticket:
        time.sleep(0.01)
    s.connect(B, "k")
    Client.gates[A].set()
    slow.join(5)
    assert answers == [{"stale": True}]
    assert s.client.base_url == B and s.config["url"] == B


def test_the_run_uses_the_site_the_question_named(runs):
    s = session()
    s.connect(A, "k")
    s.migration_preview()
    s.connect(B, "k")
    s.start_migration()
    finish(s)
    assert runs == [(A, A, [0, 1, 2, 3])]


def test_an_excluded_post_does_not_shift_the_saved_progress(runs):
    s = session()
    s.connect(A, "k")
    s.posts[0].excluded = True
    s.start_migration()
    finish(s)
    assert s.status == {1: "ok", 2: "ok", 3: "ok"}
    assert s.job.uploaded == {1: 100, 2: 101, 3: 102}


def test_progress_saved_for_one_site_is_not_mixed_with_another(runs):
    s = session()
    s.job.record_uploaded(2, 55)
    s.status = {2: "ok"}
    s.connect(B, "k")
    started = s.start_migration()
    assert [c["status"] for c in started["posts"]] == ["pending"] * 4
    finish(s)
    saved = job_state.JobState.find_for_folder("folder")
    assert saved.site_url == A and saved.uploaded == {2: 55}


@pytest.mark.parametrize("address, same", [
    ("http://one.test", False), ("https://ONE.test:443/", True)])
def test_http_and_https_keep_separate_progress(address, same):
    job = job_state.JobState("job", "folder", A)
    job.record_uploaded(2, 55)
    assert job.takes_uploads_to(address) is same


def test_a_move_to_https_posts_nothing_twice():
    """The site is asked what it already has, so the saved list is not needed."""
    sent = []

    class Moved(Client):
        def check_posts(self, ids):
            return {i: 100 + int(i) for i in ids}

        def __getattr__(self, name):
            sent.append(name)
            raise AssertionError(name)

    s = session(site="http://one.test")
    for n in range(4):
        s.job.record_uploaded(n, 100 + n)
    s.client, s.site_data = Moved(A, "k"), SimpleNamespace(categories={}, albums={})
    s.start_migration()
    finish(s)
    assert sent == []
    assert s.status == {n: "skip" for n in range(4)}
    assert job_state.JobState.find_for_folder("folder").uploaded == {n: 100 + n for n in range(4)}


def test_an_unreadable_saved_address_does_not_stop_the_run():
    job = job_state.JobState("job", "folder", "https://")
    job.record_uploaded(2, 55)
    assert job.takes_uploads_to(A) is False
    assert job.uploaded == {2: 55}


def test_a_job_with_nothing_uploaded_takes_the_site_it_is_posted_to(runs):
    s = session(site="")
    s.connect(B, "k")
    s.start_migration()
    finish(s)
    saved = job_state.JobState.find_for_folder("folder")
    assert saved.site_url == B and len(saved.uploaded) == 4


def test_saved_positions_follow_a_reorder():
    s = session(6)
    s.job.record_uploaded(0, 55)
    s.posts[1].excluded = True
    s.job.set_excluded({1})
    s.lock_trigram([3, 4, 5])
    saved = job_state.JobState.find_for_folder("folder")
    assert [s.posts[i].original_index for i in saved.uploaded] == [0]
    assert [s.posts[i].original_index for i in saved.excluded] == [1]
    s.lock_trigram([s.posts.index(p) for p in s.posts if p.original_index in (0, 1, 2)][::-1])
    saved = job_state.JobState.find_for_folder("folder")
    assert [s.posts[i].original_index for i in saved.uploaded] == [0]
    assert [s.posts[i].original_index for i in saved.excluded] == [1]


# --- the Windows window ----------------------------------------------------

class Var:
    def __init__(self, value=""):
        self.value = value

    def get(self):
        return self.value

    def set(self, value):
        self.value = value


class Widget(dict):
    def configure(self, **kw):
        self.update(kw)


def window(monkeypatch, address=A):
    asked, ticks = [], {}
    box = SimpleNamespace(
        askyesno=lambda title, text: asked.append(text) or True,
        showinfo=lambda title, text: asked.append(title),
        showerror=lambda title, text: asked.append(title))
    monkeypatch.setattr(main, "messagebox", box)
    monkeypatch.setattr(main, "confirm_insecure_transport", lambda *a, **k: True)
    w = SimpleNamespace(
        _url_var=Var(address), _api_key_var=Var("k"), _copy_var=Var(), _throttle_var=Var("0"),
        _offpeak_var=Var(False), _peak_start_var=Var("9"), _peak_end_var=Var("23"),
        _prog_var=Var(), _progress=Widget(), _prog_lbl=Widget(), _conn_dot=Widget(),
        _conn_lbl=Widget(), _posting=False, _posts=posts(), _tg_groups=[], _client=None,
        _site_data=None, _current_view="grid", _msg_queue=queue.Queue(), _run_posts=[],
        _run_job=None, _job=job_state.JobState("job", "folder", A),
        _grid=SimpleNamespace(set_cell_status=ticks.__setitem__),
        _set_status=lambda *a: None, update_idletasks=lambda: None,
        _save_config=lambda: None, after=lambda *a: None, _poll_queue=None)
    w._set_posting = lambda on: setattr(w, "_posting", on)
    for name in ("_post_thread", "_grid_index"):
        if hasattr(main.App, name):
            setattr(w, name, getattr(main.App, name).__get__(w))
    return w, asked, ticks


def post_and_finish(w):
    main.App._on_post(w)
    end = time.time() + 5
    while w._posting and time.time() < end:
        main.App._poll_queue(w)
        time.sleep(0.01)
    assert not w._posting


def test_windows_names_and_posts_to_the_connected_site(monkeypatch, runs):
    w, asked, ticks = window(monkeypatch)
    main.App._on_connect(w)
    w._url_var.set(B)
    w._posts[0].excluded = True
    post_and_finish(w)
    assert "to one.test?" in asked[-1]
    assert runs == [(A, A, [1, 2, 3])]
    assert ticks == {1: "ok", 2: "ok", 3: "ok"}
    assert w._job.uploaded == {1: 100, 2: 101, 3: 102}


def test_windows_failed_connect_leaves_no_earlier_site(monkeypatch, runs):
    w, asked, _ = window(monkeypatch)
    main.App._on_connect(w)
    w._url_var.set(B)
    Client.broken.add(B)
    main.App._on_connect(w)
    main.App._on_post(w)
    assert asked[-1] == "Not connected"
    assert runs == []


def test_windows_keeps_one_sites_progress_apart_from_another(monkeypatch, runs):
    w, _, ticks = window(monkeypatch, B)
    w._job.record_uploaded(2, 55)
    main.App._on_connect(w)
    cleared = []
    w._grid.set_cell_status = lambda i, status: cleared.append((i, status))
    post_and_finish(w)
    assert cleared[0] == (2, "pending")
    assert job_state.JobState.find_for_folder("folder").uploaded == {2: 55}


def test_the_resume_question_names_the_site_the_progress_is_for():
    assert main._to_site("https://one.test/Alice/") == " to one.test/Alice"
    assert main._to_site("") == ""
# ===== SNAPSMACK EOF =====
