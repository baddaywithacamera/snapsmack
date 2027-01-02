# SNAPSMACK_EOF_HEADER
"""Ratings, albums and face names stay with a photograph that is moved or renamed.

A real library window, catalogue, face store and files in a private folder.
"""

import os
import sys

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
HUB = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, HUB)
sys.path.insert(0, os.path.join(os.path.dirname(HUB), "_shared"))

import pytest
from PIL import Image
from PySide6.QtWidgets import QApplication

import slapper_faces
from slapper_qt import library_window

APP = QApplication.instance() or QApplication([])


@pytest.fixture()
def library(monkeypatch):
    for name in ("warning", "question", "information"):
        monkeypatch.setattr(library_window.QMessageBox, name, lambda *a, **k: None)
    window = library_window.LibraryWindow()
    monkeypatch.setattr(window, "_reload_current", lambda: None)
    yield window
    window.close()


def _photo(library, folder, name, person, rating):
    path = str(folder / name)
    Image.new("RGB", (8, 8), (rating * 40, 0, 0)).save(path)
    library.catalog.set_details([path], rating=rating)
    library.catalog.add_to_album("Best", [path])
    store = library.people_panel.store
    store.photos[store.key(path)] = {"mtime": os.path.getmtime(path), "faces": [
        {"box": [0, 0, 1, 1], "emb": [0.1], "person": person, "confirmed": True,
         "suggested": None, "rejected": []}]}
    return path


def _details(library, path):
    saved = slapper_faces.FaceStore(library.catalog.directory)  # read back from disk
    return (library.catalog.details(path)["rating"], saved.people_in(path),
            path in library.catalog.albums["Best"])


def _typed(monkeypatch, text):
    monkeypatch.setattr(library_window.QInputDialog, "getText",
                        lambda *args, **kwargs: (text, True))


def test_moving_a_photograph(library, tmp_path):
    path = _photo(library, tmp_path, "a.jpg", "Cordwainer Bird", 5)
    target = tmp_path / "target"
    target.mkdir()
    library_window._FileTask([path], str(target), False, library._file_signals).run()
    APP.processEvents()
    moved = str(target / "a.jpg")
    assert _details(library, moved) == (5, ["Cordwainer Bird"], True)
    library.catalog.undo_last_move()
    assert _details(library, path) == (5, ["Cordwainer Bird"], True)


def test_renaming_a_folder_and_undoing_it(library, tmp_path, monkeypatch):
    folder = tmp_path / "Old Name"
    (folder / "deep").mkdir(parents=True)
    first = _photo(library, folder, "a.jpg", "Cordwainer Bird", 5)
    second = _photo(library, folder / "deep", "B.jpg", "Someone", 2)
    beside = tmp_path / "Old Name 2"
    beside.mkdir()
    other = _photo(library, beside, "a.jpg", "Other", 3)
    _typed(monkeypatch, "New Name")
    library._rename_path(str(folder), folder=True)
    renamed = tmp_path / "New Name"
    assert _details(library, str(renamed / "a.jpg")) == (5, ["Cordwainer Bird"], True)
    assert _details(library, str(renamed / "deep" / "B.jpg")) == (2, ["Someone"], True)
    assert _details(library, other) == (3, ["Other"], True)
    library._undo_file_operation()
    assert os.path.isfile(first) and os.path.isfile(second)
    assert _details(library, first) == (5, ["Cordwainer Bird"], True)


def test_a_batch_rename_that_reuses_a_name(library, tmp_path, monkeypatch):
    first = _photo(library, tmp_path, "1.jpg", "First", 1)
    second = _photo(library, tmp_path, "2.jpg", "Second", 2)
    monkeypatch.setattr(library, "_selected_photo_paths", lambda: [second, first])
    before = sorted(os.listdir(tmp_path))
    _typed(monkeypatch, "{n}")       # 2.jpg becomes 1.jpg and 1.jpg becomes 2.jpg
    library._batch_rename_selected()
    assert _details(library, first) == (2, ["Second"], True)
    assert _details(library, second) == (1, ["First"], True)
    library._undo_file_operation()
    assert sorted(os.listdir(tmp_path)) == before
    assert _details(library, first) == (1, ["First"], True)
    assert _details(library, second) == (2, ["Second"], True)


def _swapped(library, folder, monkeypatch):
    first = _photo(library, folder, "1.jpg", "First", 1)
    second = _photo(library, folder, "2.jpg", "Second", 2)
    third = _photo(library, folder, "x.jpg", "Third", 3)
    monkeypatch.setattr(library, "_selected_photo_paths", lambda: [second, first, third])
    _typed(monkeypatch, "{n}")       # 2 becomes 1, 1 becomes 2 and x becomes 3
    library._batch_rename_selected()
    return first, second, third


def test_undo_leaves_another_file_that_took_the_name(library, tmp_path, monkeypatch):
    first, second, third = _swapped(library, tmp_path, monkeypatch)
    with open(third, "wb") as other:
        other.write(b"not part of the batch")
    library._undo_file_operation()
    assert open(third, "rb").read() == b"not part of the batch"
    assert _details(library, first) == (1, ["First"], True)
    assert _details(library, second) == (2, ["Second"], True)
    assert _details(library, str(tmp_path / "x_2.jpg")) == (3, ["Third"], True)


def test_undo_puts_the_rest_back_when_one_photograph_is_gone(library, tmp_path, monkeypatch):
    first, second, third = _swapped(library, tmp_path, monkeypatch)
    os.remove(tmp_path / "3.jpg")
    library._undo_file_operation()
    assert _details(library, first) == (1, ["First"], True)
    assert _details(library, second) == (2, ["Second"], True)
    assert not [name for name in os.listdir(tmp_path) if name.startswith(".snap")]


def test_an_undo_that_fails_part_way_leaves_no_hidden_file(library, tmp_path, monkeypatch):
    _swapped(library, tmp_path, monkeypatch)
    from slapper_qt import catalog

    def refuse(*_args, **_kwargs):
        raise PermissionError("in use")

    monkeypatch.setattr(catalog.photo_manager, "atomic_move", refuse)
    library._undo_file_operation()
    here = str(tmp_path / "1.jpg"), str(tmp_path / "2.jpg")
    assert _details(library, here[0]) == (2, ["Second"], True)
    assert _details(library, here[1]) == (1, ["First"], True)
    assert not [name for name in os.listdir(tmp_path) if name.startswith(".snap")]


# ===== SNAPSMACK EOF =====
