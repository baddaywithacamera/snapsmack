"""Logs may be deleted once a summary covers them. Gathering a different set of
logs must not leave them covered by findings about the earlier set.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
import sys
from datetime import datetime, timedelta

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if BASE not in sys.path:
    sys.path.insert(0, BASE)

pytest.importorskip("PySide6")
from PySide6.QtWidgets import QApplication, QMessageBox

from logflogger import summarize, ui


@pytest.fixture
def window(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path))
    logs = tmp_path / "logs"
    logs.mkdir()
    now = datetime.now()
    for app, days, text in (("sybu", 1, "Traceback (most recent call last)\nKeyError: 1"), ("coldsnap", 60, "Traceback (most recent call last)\nValueError: lost")):
        when = now - timedelta(days=days)
        (logs / f"{app}_debug_{when:%Y-%m-%d-%H-%M}.log").write_text(text, encoding="utf-8")
    QApplication.instance() or QApplication([])
    shown = []
    monkeypatch.setattr(QMessageBox, "warning", staticmethod(lambda *a, **k: shown.append(a[1])))
    monkeypatch.setattr(QMessageBox, "question",
                        staticmethod(lambda *a, **k: QMessageBox.StandardButton.Yes))
    w = ui.Flogger()
    w.shown, w.logs = shown, logs
    yield w
    w.close()


def test_every_log_a_summary_covers_has_been_read(window):
    window.days.setValue(7)
    window.do_analyze()
    assert {app for app in window.harvest.apps} == {"sybu"}
    window.days.setValue(0)
    window.do_gather()
    window.do_summary()
    assert "coldsnap" in {f["app"] for f in window.summary.findings}


def test_an_earlier_summary_does_not_clear_a_new_list_for_deletion(window):
    window.do_summary()
    window.do_gather()
    window.do_clean(True)
    assert window.shown == ["No summary"]
    assert len(list(window.logs.glob("*.log"))) == 2


def test_a_log_that_could_not_be_deleted_is_named(window, monkeypatch):
    window.do_summary()

    def refuse(_path):
        raise PermissionError("in use")

    monkeypatch.setattr(summarize.os, "remove", refuse)
    window.do_clean(True)
    text = window.clean_out.toPlainText()
    assert "Could not delete 1:" in text and "coldsnap_debug" in text


# ===== SNAPSMACK EOF =====
