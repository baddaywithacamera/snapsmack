# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""One bad thumbnail must not stop the rest of the queue's thumbnails loading.

EntryList._drain_thumb_results logged a failed thumbnail through a name `log`
that main.py never defined. The first unreadable image raised NameError, which
ended the drain before its `self.after(30, ...)` re-armed it, so every
thumbnail queued behind the bad one never appeared. The fix logs through the
'sybu' logger main.py already configures (its audit log). This drives the real
method with a failure followed by good results and checks the good ones load,
the failure is logged, and the drain re-arms itself.
"""

import importlib
import logging
import queue
import sys
from types import SimpleNamespace

import pytest


@pytest.fixture
def main_module(tmp_path, monkeypatch):
    # main.py redirects stdout/stderr into a log and opens an audit log under
    # the shared home at import. Point the home at scratch and undo both.
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path))
    out, err = sys.stdout, sys.stderr
    logger = logging.getLogger("sybu")
    before = list(logger.handlers)
    try:
        module = sys.modules.get("main") or importlib.import_module("main")
    finally:
        sys.stdout, sys.stderr = out, err
    yield module
    for handler in list(logger.handlers):
        if handler not in before:
            logger.removeHandler(handler)
            handler.close()


class _Row:
    def __init__(self, name):
        self.entry = SimpleNamespace(file=name)
        self.thumb = None

    def winfo_exists(self):
        return True

    def set_thumb(self, img):
        self.thumb = img


def test_a_failed_thumbnail_is_logged_and_the_rest_still_load(main_module, monkeypatch, caplog):
    monkeypatch.setattr(main_module.ImageTk, "PhotoImage", lambda canvas: ("photo", canvas))

    bad, good1, good2 = _Row("broken.jpg"), _Row("a.jpg"), _Row("b.jpg")
    results = queue.Queue()
    results.put((7, bad, None, "cannot identify image file"))
    results.put((7, good1, "canvas-a", None))
    results.put((7, good2, "canvas-b", None))

    rearmed = []
    fake = SimpleNamespace(
        _thumb_shutdown=False,
        _thumb_results=results,
        _thumb_generation=7,
        after=lambda ms, fn: rearmed.append((ms, fn)),
    )
    fake._drain_thumb_results = lambda: main_module.EntryList._drain_thumb_results(fake)

    with caplog.at_level(logging.WARNING, logger="sybu"):
        main_module.EntryList._drain_thumb_results(fake)

    assert bad.thumb is None
    assert good1.thumb == ("photo", "canvas-a")
    assert good2.thumb == ("photo", "canvas-b")
    assert rearmed == [(30, fake._drain_thumb_results)], \
        "the drain must re-arm itself after a failure"
    failures = [r for r in caplog.records
                if r.name == "sybu" and "THUMBNAIL FAILED" in r.getMessage()]
    assert len(failures) == 1
    assert "broken.jpg" in failures[0].getMessage()
    assert "cannot identify image file" in failures[0].getMessage()

# ===== SNAPSMACK EOF =====
