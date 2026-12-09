# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.

import os
import sys
import zipfile
from pathlib import Path

from PIL import Image


HUB = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
if HUB not in sys.path:
    sys.path.insert(0, HUB)

SHARED = os.path.join(os.path.dirname(HUB), "_shared")
if SHARED not in sys.path:
    sys.path.insert(0, SHARED)

import editor_engine


def _photo(tmp_path):
    path = tmp_path / "photo.jpg"
    Image.new("RGB", (8, 8), "white").save(path)
    return str(path)


def test_project_round_trip_keeps_history_and_active_position(tmp_path):
    document = editor_engine.EditorDocument(_photo(tmp_path))
    document.adjustments["brightness"] = 10
    document.record("Brightness")
    document.adjustments["contrast"] = 20
    document.record("Contrast")
    document.undo()

    project = str(tmp_path / "photo.slapper")
    document.save_project(project)
    loaded = editor_engine.EditorDocument.load_project(project)

    assert loaded.browse_source_path == os.path.abspath(document.source_path)
    assert loaded.original_filename == "photo.jpg"

    assert [item["label"] for item in loaded.history] == [
        "Open image", "Brightness", "Contrast"]
    assert loaded.history_index == 1
    assert loaded.adjustments["brightness"] == 10
    assert loaded.adjustments["contrast"] == 0
    assert loaded.redo()
    assert loaded.adjustments["contrast"] == 20


def test_legacy_source_adjustments_open_as_visible_pixel_identical_rows(tmp_path):
    document = editor_engine.EditorDocument(_photo(tmp_path))
    overlay = tmp_path / "overlay.png"
    Image.new("RGBA", (8, 8), (100, 30, 50, 160)).save(overlay)
    layer = document.add_image_layer(str(overlay), "Overlay")
    layer["adjustments"] = {"exposure": .75}
    layer["opacity"] = .6
    layer["blend"] = "multiply"
    layer["mask"] = editor_engine._mask_to_text(Image.new("L", (8, 8), 180))
    document.record("Adjust legacy layer")
    original = document.render_float().pixels.tobytes()
    project = str(tmp_path / "legacy.slapper")
    document.save_project(project)
    file_before = Path(project).read_bytes()

    loaded = editor_engine.EditorDocument.load_project(project, trust_external_source=True)
    assert [item["type"] for item in loaded.layers] == ["image", "adjustment"]
    source, adjustment = loaded.layers
    assert adjustment["source_adjustment_for"] == source["id"]
    assert adjustment["name"] == "Overlay adjustments"
    assert loaded.render_float().pixels.tobytes() == original
    assert Path(project).read_bytes() == file_before
    assert not loaded.is_dirty()
    assert loaded.undo()
    assert len(loaded.layers) == 1
    assert loaded.redo()
    assert loaded.render_float().pixels.tobytes() == original

    reopened_path = str(tmp_path / "updated.slapper")
    loaded.save_project(reopened_path)
    reopened = editor_engine.EditorDocument.load_project(
        reopened_path, trust_external_source=True)
    assert len(reopened.layers) == 2
    assert reopened.render_float().pixels.tobytes() == original


def test_project_contains_and_can_restore_untouched_original(tmp_path):
    source = _photo(tmp_path)
    original = Path(source).read_bytes()
    document = editor_engine.EditorDocument(source)
    project = str(tmp_path / "portable.slapper")
    document.save_project(project)

    with zipfile.ZipFile(project) as archive:
        members = archive.namelist()
        # This looked for "original/source*". The archive writes the embedded
        # photograph at PROJECT_ORIGINAL_NAME + the source extension, which is
        # "original/original.jpg" here, so the search found nothing and raised
        # StopIteration instead of reporting a missing original. Read the name
        # off the constant so the two cannot drift apart again.
        embedded = next(
            (name for name in members
             if name.startswith(editor_engine.PROJECT_ORIGINAL_NAME)), None)
        assert embedded is not None, (
            f"no embedded original in the project: {members}")
        assert archive.read(embedded) == original

    os.remove(source)
    loaded = editor_engine.EditorDocument.load_project(project)
    assert Path(loaded.source_path).read_bytes() == original
    assert loaded.browse_source_path is None
    assert loaded.original_filename == "photo.jpg"
    assert loaded.recorded_source_path == os.path.abspath(source)


def test_101st_edit_is_rejected_when_checkpoint_is_cancelled(tmp_path):
    document = editor_engine.EditorDocument(_photo(tmp_path))
    for step in range(1, editor_engine.MAX_HISTORY_STEPS):
        document.adjustments["brightness"] = step
        assert document.record(f"Step {step}")

    document.history_limit_handler = lambda _document: False
    document.adjustments["brightness"] = 999

    assert not document.record("Rejected")
    assert len(document.history) == editor_engine.MAX_HISTORY_STEPS
    assert document.adjustments["brightness"] == 99


def test_101st_edit_follows_a_saved_checkpoint(tmp_path):
    document = editor_engine.EditorDocument(_photo(tmp_path))
    for step in range(1, editor_engine.MAX_HISTORY_STEPS):
        document.adjustments["brightness"] = step
        document.record(f"Step {step}")

    checkpoint = str(tmp_path / "checkpoint.slapper")

    def save(current):
        current.save_project(checkpoint)
        return True

    document.history_limit_handler = save
    document.adjustments["brightness"] = 100

    assert document.record("Step 100")
    assert [item["label"] for item in document.history] == [
        "Saved checkpoint", "Step 100"]
    assert document.adjustments["brightness"] == 100

    saved = editor_engine.EditorDocument.load_project(checkpoint)
    assert len(saved.history) == editor_engine.MAX_HISTORY_STEPS
    assert saved.adjustments["brightness"] == 99

# ===== SNAPSMACK EOF =====
