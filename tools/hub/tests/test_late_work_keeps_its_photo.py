# SNAPSMACK_EOF_HEADER
"""Work that finishes late must act on the photograph it was started for.

Real editor and library windows, real documents, real files. Each test changes
the photograph on screen, or the state behind it, before the late work lands.
"""

import os
import sys
import threading

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
HUB = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, HUB)
sys.path.insert(0, os.path.join(os.path.dirname(HUB), "_shared"))

import pytest
from PIL import Image
from PySide6.QtWidgets import QApplication

import editor_engine
from slapper_qt import editor_window, library_window

APP = QApplication.instance() or QApplication([])


@pytest.fixture()
def window(tmp_path):
    editor = editor_window.EditorWindow()
    editor._recovery_dir = str(tmp_path / "recovery")
    os.makedirs(editor._recovery_dir)
    editor._recovery_dirs = lambda: [editor._recovery_dir]
    yield editor
    editor.doc = None
    editor.close()


def _document(tmp_path, name, exposure=0.0):
    source = tmp_path / name
    Image.new("RGB", (80, 60), (20, 40, 60)).save(source)
    document = editor_engine.EditorDocument(source)
    if exposure:
        document.adjustments["exposure"] = exposure
        document.record("Exposure")
    return document


def _show(window, document):
    window._adopt_document(
        document, editor_window.inspect_source(document.source_path),
        document.source_path, "image")


def _export(window, tmp_path, monkeypatch):
    """Start a real export and return its job without running it."""
    started = []
    monkeypatch.setattr(
        editor_window.QFileDialog, "getSaveFileName",
        lambda *args, **kwargs: (str(tmp_path / "out.jpg"), "JPEG (*.jpg)"))
    monkeypatch.setattr(window, "_background_pool",
                        type("Pool", (), {"start": lambda self, job: started.append(job)})())
    window.export_image()
    assert len(started) == 1
    return started[0]


def test_an_export_does_not_mark_another_photograph_saved(window, tmp_path, monkeypatch):
    first, second = (_document(tmp_path, "first.png", 0.5),
                     _document(tmp_path, "second.png", 0.7))
    _show(window, first)
    job = _export(window, tmp_path, monkeypatch)
    _show(window, second)
    second.revision = job.revision  # both photographs count from zero
    assert second.is_dirty()
    job.run()
    APP.processEvents()
    assert os.path.isfile(tmp_path / "out.jpg")
    assert second.is_dirty(), "the other photograph was marked saved"


def test_an_export_still_marks_its_own_photograph_saved(window, tmp_path, monkeypatch):
    document = _document(tmp_path, "first.png", 0.5)
    _show(window, document)
    job = _export(window, tmp_path, monkeypatch)
    document.revision = job.revision
    job.run()
    APP.processEvents()
    assert not document.is_dirty()


def test_autosave_keeps_the_edits_of_an_exported_photograph(window, tmp_path):
    document = _document(tmp_path, "photo.png", 0.5)
    window.doc = document
    window._write_recovery(force=True)
    document.mark_saved()          # what a finished export does
    window._write_recovery()       # what the autosave timer does next
    window._recovery_pool.waitForDone()
    APP.processEvents()
    saved = editor_engine.EditorDocument.load_project(
        window._recovery_path(), trust_external_source=True)
    assert saved.adjustments["exposure"] == 0.5


def test_an_untouched_photograph_still_clears_its_old_autosave(window, tmp_path):
    document = _document(tmp_path, "photo.png")
    window.doc = document
    window._write_recovery(force=True)
    assert os.path.isfile(window._recovery_path())
    window._write_recovery()
    assert not os.path.isfile(window._recovery_path())


def test_edits_made_while_the_next_photograph_loads_are_kept(window, tmp_path):
    first, second = _document(tmp_path, "first.png"), _document(tmp_path, "second.png")
    _show(window, first)
    path = window._recovery_path()
    window._confirm_discard()      # opening the next photograph saves, then loads
    first.adjustments["exposure"] = 0.5
    first.record("Exposure")       # edited while the next one is still loading
    first.notify_change()
    job = type("Job", (), {})()
    window._accept_open_job(window._open_generation,
                            (second, editor_window.inspect_source(second.source_path),
                             second.source_path, "image", None), job)
    assert window.doc is second
    saved = editor_engine.EditorDocument.load_project(path, trust_external_source=True)
    assert saved.adjustments["exposure"] == 0.5


def test_an_older_autosave_cannot_land_on_a_newer_one(window, tmp_path, monkeypatch):
    document = _document(tmp_path, "photo.png", 0.5)
    window.doc = document
    path = window._recovery_path()
    started, release = threading.Event(), threading.Event()
    ui_thread = threading.get_ident()
    original = editor_engine.EditorDocument.save_recovery

    def slow(self, target):
        if threading.get_ident() != ui_thread:
            started.set()
            assert release.wait(10)
        return original(self, target)

    monkeypatch.setattr(editor_engine.EditorDocument, "save_recovery", slow)
    window._write_recovery()
    assert started.wait(10)
    document.adjustments["exposure"] = 0.9
    document.record("Exposure")
    threading.Timer(.3, release.set).start()
    window._write_recovery(force=True)
    window._recovery_pool.waitForDone()
    saved = editor_engine.EditorDocument.load_project(path, trust_external_source=True)
    assert saved.adjustments["exposure"] == 0.9


@pytest.mark.parametrize("retry", ["waiting", "scheduled"])
@pytest.mark.parametrize("newest", [0.8, 0.0])
def test_a_waiting_autosave_is_saved_for_its_own_photograph(
        window, tmp_path, monkeypatch, retry, newest):
    """An older autosave is still being written, so the newest edit waits behind
    it with no timer running. Then the next photograph finishes loading."""
    first, second = _document(tmp_path, "first.png", 0.3), _document(tmp_path, "second.png")
    _show(window, first)
    path = window._recovery_path()
    started, release = threading.Event(), threading.Event()
    ui_thread = threading.get_ident()
    original = editor_engine.EditorDocument.save_recovery

    def slow(self, target):
        if threading.get_ident() != ui_thread:
            started.set()
            assert release.wait(10)
        return original(self, target)

    monkeypatch.setattr(editor_engine.EditorDocument, "save_recovery", slow)
    window._write_recovery()
    assert started.wait(10)
    if newest:
        first.adjustments["exposure"] = newest
        first.record("Exposure")
    else:
        first.undo()
        first.mark_saved()
    window._recovery_timer.stop()
    window._write_recovery()       # what the timer does; it has to wait
    assert window._recovery_pending and not window._recovery_timer.isActive()
    if retry == "scheduled":
        release.set()
        window._recovery_pool.waitForDone()
        # Deliver only the finished autosave, not the retry it schedules.
        window._recovery_finished(next(iter(window._recovery_jobs)), path)
    else:
        threading.Timer(.3, release.set).start()
    window._accept_open_job(window._open_generation,
                            (second, editor_window.inspect_source(second.source_path),
                             second.source_path, "image", None), type("Job", (), {})())
    assert window.doc is second
    second_path = window._recovery_path()
    for _ in range(3):
        APP.processEvents()
        window._recovery_pool.waitForDone()
    if newest:
        saved = editor_engine.EditorDocument.load_project(path, trust_external_source=True)
        assert saved.adjustments["exposure"] == newest
    else:
        assert not os.path.isfile(path), "an undone edit came back"
    assert not os.path.isfile(second_path)


def test_moving_two_photographs_with_one_name_follows_the_one_that_moved(
        tmp_path, monkeypatch):
    for name in ("warning", "question", "information"):
        monkeypatch.setattr(library_window.QMessageBox, name, lambda *a, **k: None)
    library = library_window.LibraryWindow()
    monkeypatch.setattr(library, "_reload_current", lambda: None)
    catalog = library.catalog
    for folder in ("one", "two", "target"):
        (tmp_path / folder).mkdir()
    one, two = str(tmp_path / "one" / "a.jpg"), str(tmp_path / "two" / "a.jpg")
    Image.new("RGB", (8, 8), (255, 0, 0)).save(one)
    Image.new("RGB", (8, 8), (0, 0, 255)).save(two)
    catalog.set_details([one], rating=5)
    catalog.set_details([two], rating=1)
    target = str(tmp_path / "target")
    task = library_window._FileTask([one, two], target, False, library._file_signals)
    task.run()
    APP.processEvents()
    moved = os.path.join(target, "a.jpg")
    assert not os.path.exists(one) and os.path.isfile(two)
    assert catalog.details(moved)["rating"] == 5
    assert catalog.details(two)["rating"] == 1
    catalog.undo_last_move()
    assert os.path.isfile(one), "undo put the photograph in the other folder"
    assert sorted(os.listdir(tmp_path / "two")) == ["a.jpg"]
    assert catalog.details(one)["rating"] == 5
    library.close()


# ===== SNAPSMACK EOF =====
