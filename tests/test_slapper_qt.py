"""Headless regression test for the SNAP SLAPPER Qt editor shell.

Runs offscreen (no display needed):  python tests/test_slapper_qt.py

Covers the load-bearing invariants of the Qt rebuild:
  - the editor drives the existing engine (open, render, export)
  - adjustments + undo/redo/reset
  - histogram + before/after + recipe/project round-trips
  - layers: editing a layer never touches the base; opacity/blend/reorder/delete
  - geometry rotate/flip
  - library scan + threaded thumbnails + open-in-editor
"""

import os
import sys
import tempfile
import time

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
os.environ["SNAPSMACK_HOME"] = tempfile.mkdtemp(prefix="slapper_qt_home_")

HUB = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))),
                   "tools", "hub")
sys.path.insert(0, HUB)
sys.path.insert(0, os.path.join(os.path.dirname(HUB), "_shared"))

from PIL import Image, ImageChops                        # noqa: E402
import editor_engine                                     # noqa: E402
from PySide6.QtWidgets import (QApplication, QPushButton, QMessageBox, QLineEdit,
                               QListWidgetItem)  # noqa: E402
from PySide6.QtCore import QDir, QThreadPool, Qt         # noqa: E402
from PySide6.QtGui import QKeySequence                   # noqa: E402
from PySide6.QtTest import QTest                         # noqa: E402
from slapper_qt import theme                             # noqa: E402
from slapper_qt.editor_window import EditorWindow        # noqa: E402
from slapper_qt.library_window import (                  # noqa: E402
    LibraryWindow, _ThumbTask, _transfer_photo_files,
)
from slapper_qt.layers_panel import BASE                 # noqa: E402
from slapper_qt.engine_bridge import (render_pixmap, original_pixmap,
                                      display_thumbnail)  # noqa: E402
from slapper_qt.output_tools import create_contact_sheet, SlideshowDialog  # noqa: E402
from slapper_qt.source_colour import inspect_source, workspace_label       # noqa: E402

TMP = tempfile.mkdtemp(prefix="slapper_qt_test_")
APP = QApplication.instance() or QApplication([])
APP.setStyleSheet(theme.stylesheet())


def _image(name, size=(400, 300), colour=(90, 120, 150)):
    path = os.path.join(TMP, name)
    Image.new("RGB", size, colour).save(path)
    return path


def _editor(path):
    win = EditorWindow()
    assert win.open_path(path) is True
    assert _wait_for(lambda: win.doc is not None and win._last_rendered is not None)
    # Tests invoke recovery explicitly. Leaving every prior test window's timer
    # running causes unrelated event-loop checks to autosave dozens of projects.
    win._recovery_timer.stop()
    win._recovery_dir = None
    return win


def _wait_for(predicate, timeout=5.0):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        APP.processEvents()
        if predicate():
            return True
        time.sleep(0.01)
    APP.processEvents()
    return bool(predicate())


def test_thumbnail_worker_ignores_signal_teardown_during_shutdown():
    class _DeletedSignal:
        def emit(self, *_args):
            raise RuntimeError("Signal source has been deleted")

    class _DeletedSignals:
        ready = _DeletedSignal()
        failed = _DeletedSignal()

    # Both a completed thumbnail and a failed decode may race window teardown.
    # Neither path may escape into the global modal exception handler.
    _ThumbTask(_image("shutdown-thumb.jpg"), _DeletedSignals()).run()
    _ThumbTask(os.path.join(TMP, "missing-shutdown-thumb.jpg"),
               _DeletedSignals()).run()


def test_high_bit_tiff_thumbnail_uses_authoritative_decoder(monkeypatch):
    path = _image("high-bit-library.tif", (640, 480), (31, 87, 143))
    calls = []

    class _Decoded:
        def display_proxy(self):
            return Image.new("RGB", (160, 120), (31, 87, 143))

    import highbit_image
    monkeypatch.setattr(
        highbit_image, "read",
        lambda source, maximum=None: calls.append((source, maximum)) or _Decoded())
    thumbnail = display_thumbnail(path, (256, 256))
    assert calls == [(path, (256, 256))]
    assert thumbnail.size == (160, 120)


def test_restricted_library_remains_browser_and_propagates_gate():
    library = LibraryWindow()
    library.set_restricted_mode(True)
    assert library.act_open.isEnabled()
    assert library.act_edit.isEnabled()
    assert not library.act_import.isEnabled()
    assert not library.act_rename.isEnabled()

    path = _image("restricted-browser.jpg")
    library._open_editor_path(path)
    assert len(library._editors) == 1
    assert library._editors[0]._restricted is True
    assert _wait_for(lambda: library._editors[0].doc is not None)
    library._editors[0].close()
    library.close()


def test_locked_histogram_lives_at_top_of_right_control_rail():
    win = EditorWindow()
    win.apply_mode("advanced")
    APP.processEvents()

    rail = win._controls_dock.widget()
    assert win._rail_layout.indexOf(win._histogram_wrap) == 0
    assert win._histogram_wrap.parentWidget() is rail

    win._set_histogram_locked(False)
    assert win._sections["LIGHT"].body_layout.indexOf(win._histogram_wrap) == 0

    win._set_histogram_locked(True)
    assert win._rail_layout.indexOf(win._histogram_wrap) == 0
    assert win._histogram_wrap.parentWidget() is rail
    win.close()


def test_bad_file_does_not_crash():
    # a corrupt/non-image file must fail cleanly, not crash the app
    from PySide6.QtWidgets import QMessageBox
    original = QMessageBox.critical
    errors = []
    QMessageBox.critical = staticmethod(lambda *a, **k: errors.append(a))
    try:
        bad = os.path.join(TMP, "not_an_image.jpg")
        with open(bad, "w") as handle:
            handle.write("this is not an image")
        win = EditorWindow()
        assert win.open_path(bad) is True    # accepted without blocking the UI
        assert _wait_for(lambda: bool(errors))
        assert win.doc is None
    finally:
        QMessageBox.critical = original


def test_open_render_export():
    win = _editor(_image("a.jpg"))
    assert win.doc is not None
    assert not render_pixmap(win.doc, (300, 300)).isNull()
    out = os.path.join(TMP, "a_out.jpg")
    win.doc.export(out)
    assert os.path.getsize(out) > 0


def test_workspace_discloses_source_depth_and_profile_assumption():
    path = _image("source-colour.png", (80, 60))
    info = inspect_source(path)
    assert info["bits_per_channel"] == 8
    assert info["model"] == "RGB"
    assert info["profile_source"] == "assumed"
    assert workspace_label(info) == (
        "RGB · 8-bit/channel · Unprofiled (assumed sRGB) · "
        "Working: float32 compositor")
    win = _editor(path)
    assert win.colour_status.text() == workspace_label(info)


def test_adjust_undo_reset():
    win = _editor(_image("b.jpg"))
    win.rows["exposure"]._on_slider(win.rows["exposure"]._to_step(1.5))
    win._on_commit("exposure")
    assert win.doc.adjustments["exposure"] == 1.5 and win.doc.is_dirty()
    win.undo()
    assert win.doc.adjustments["exposure"] == 0.0
    win.redo()
    assert win.doc.adjustments["exposure"] == 1.5
    win.reset_all()
    assert win.doc.adjustments["exposure"] == 0.0


def test_histogram_compare_recipe_project():
    win = _editor(_image("c.jpg"))
    win._refresh_histogram()
    assert len(win.histogram._data["luminance"]) == 256
    assert not original_pixmap(win.doc.source_path, (200, 200)).isNull()
    win.rows["contrast"]._on_slider(win.rows["contrast"]._to_step(40))
    win._on_commit("contrast")
    # recipe round-trip
    rp = os.path.join(TMP, "c.slaprecipe")
    editor_engine.save_recipe(rp, win.doc.recipe())
    fresh = editor_engine.EditorDocument(win.doc.source_path)
    fresh.apply_recipe(editor_engine.load_recipe(rp))
    assert fresh.adjustments["contrast"] == 40.0
    # project round-trip
    pp = os.path.join(TMP, "c.slapper")
    win.doc.save_project(pp)
    loaded = editor_engine.EditorDocument.load_project(pp)
    assert loaded.adjustments["contrast"] == 40.0 and not loaded.is_dirty()


def test_layers_isolation_and_ops():
    win = _editor(_image("d.jpg"))
    lp = win.layers_panel
    lp._add_adjustment()
    assert win.active_target != BASE
    base_before = win.doc.adjustments["exposure"]
    win.rows["exposure"]._on_slider(win.rows["exposure"]._to_step(2.0))
    win._on_commit("exposure")
    layer = lp._selected_layer()
    # editing a layer must NOT touch the base photograph
    assert win.doc.adjustments["exposure"] == base_before
    assert layer["adjustments"]["exposure"] == 2.0
    lp.opacity.setValue(60); lp._commit_opacity()
    lp.blend.setCurrentIndex(1)
    assert abs(layer["opacity"] - 0.60) < 1e-6 and layer["blend"] == "multiply"
    lp._toggle_visible(layer["id"], False)
    assert layer["visible"] is False
    lp._toggle_visible(layer["id"], True)
    win.set_target(win.doc.layers[-1]["id"])
    lp._delete()
    assert win.active_target == BASE
    win.undo()
    assert len(win.doc.layers) == 1


def test_delete_key_removes_selected_layer_but_not_base_or_typed_text():
    win = _editor(_image("delete-layer-key.jpg"))
    win.layers_panel._add_adjustment()
    assert len(win.doc.layers) == 1
    win._delete_layer_key()
    assert len(win.doc.layers) == 0 and win.active_target == BASE
    win.undo()
    assert len(win.doc.layers) == 1
    win.set_target(BASE)
    win._delete_layer_key()
    assert len(win.doc.layers) == 1
    win.set_target(win.doc.layers[0]["id"])
    field = QLineEdit(win); field.setText("keep me"); win.show(); field.show(); field.setFocus()
    APP.processEvents(); win._delete_layer_key()
    assert len(win.doc.layers) == 1 and field.text() == "keep me"
    win.close()


def test_adjustment_layer_reveals_masks_and_history_is_clickable():
    win = _editor(_image("discoverable-mask-history.jpg", (400, 300)))
    win.layers_panel._add_adjustment()
    assert not win.mask_section.isHidden()
    assert win.mask_section.header.isChecked()
    assert not win._mask_type_buttons["colour"].isHidden()
    assert win.history_list.count() == len(win.doc.history)
    win.rows["exposure"]._on_slider(win.rows["exposure"]._to_step(1.0))
    win._on_commit("exposure")
    assert "exposure" in win.history_list.item(win.doc.history_index).text().lower()
    win._history_selected(win.history_list.item(0))
    assert win.doc.history_index == 0


def test_layer_can_be_reselected_after_clicking_base():
    win = _editor(_image("reselect-adjustment.jpg", (400, 300)))
    layer = win.doc.add_adjustment_layer("Adjustment")
    win.set_target(layer["id"])
    win.layers_panel.rebuild()
    win.layers_panel._row_buttons[BASE].click()
    assert win.active_target == BASE
    assert layer["id"] in win.layers_panel._row_buttons
    win.layers_panel._row_buttons[layer["id"]].click()
    assert win.active_target == layer["id"]


def test_layer_selection_does_not_rebuild_or_decode_masks(monkeypatch):
    win = _editor(_image("instant-layer-select.jpg", (400, 300)))
    first = win.doc.add_adjustment_layer("First")
    second = win.doc.add_adjustment_layer("Second")
    first["mask"] = editor_engine._mask_to_text(Image.new("L", (400, 300), 255))
    second["mask"] = editor_engine._mask_to_text(Image.new("L", (400, 300), 128))
    win.set_target(first["id"])
    win.layers_panel.rebuild()  # thumbnails are validated/decoded here once
    monkeypatch.setattr(editor_engine, "_mask_from_text",
                        lambda *_args: pytest.fail("selection decoded a mask"))
    win.layers_panel._row_buttons[second["id"]].click()
    assert win.active_target == second["id"]


def test_layers_panel_exposes_found_textures_button():
    win = _editor(_image("texture-layer-button.jpg"))
    buttons = {button.text(): button for button in
               win.layers_panel.findChildren(QPushButton)}
    assert "Texture" in buttons

    opened = []
    win.open_textures = lambda: opened.append(True)
    buttons["Texture"].click()
    assert opened == [True]


def test_blank_fill_layer_any_blend_mode_and_copied_mask():
    win = _editor(_image("blank-fill-mask.jpg", (120, 80), (100, 100, 100)))
    source = win.doc.add_adjustment_layer("Sky selection")
    source_mask = Image.new("L", (120, 80), 0)
    source_mask.paste(255, (0, 0, 120, 40))
    source["mask"] = editor_engine._mask_to_text(source_mask)
    source["mask_kind"] = "colour"
    win.set_target(source["id"])
    win.layers_panel.rebuild()
    win.layers_panel._copy_mask()

    fill = win.doc.add_paint_layer("Blue sky")
    fill["fill"] = [30, 100, 230, 255]
    fill["blend"] = "color"
    win.set_target(fill["id"])
    win.layers_panel.rebuild()
    win.layers_panel._paste_mask()
    assert fill["mask"] == source["mask"]
    assert fill["mask_kind"] == "colour"
    assert fill["blend"] == "color"
    rendered = win.doc.render()
    assert rendered.getpixel((60, 20)) != rendered.getpixel((60, 60))
    # Copy semantics: replacing the destination mask cannot mutate the source.
    copied_text = source["mask"]
    fill["mask"] = editor_engine._mask_to_text(Image.new("L", (120, 80), 255))
    assert source["mask"] == copied_text


def test_direct_gradient_mask_and_stable_proxy_geometry():
    win = _editor(_image("direct-gradient.jpg", (400, 300)))
    layer = win.doc.add_adjustment_layer("Gradient")
    win.set_target(layer["id"])
    win._select_mask_type("linear")
    assert win.view._gradient_mode
    win._apply_drawn_gradient(0.0, 0.5, 1.0, 0.5)
    stored = editor_engine._mask_from_text(layer["mask"])
    assert stored.getpixel((0, stored.height // 2)) < 10
    assert stored.getpixel((stored.width - 1, stored.height // 2)) > 245

    layer["mask_kind"] = "colour"
    layer["mask"] = editor_engine._mask_to_text(Image.new("L", stored.size, 128))
    win._apply_drawn_gradient(0.0, 0.5, 1.0, 0.5)
    combined = editor_engine._mask_from_text(layer["mask"])
    assert layer["mask_kind"] == "colour+linear"
    assert combined.getpixel((0, combined.height // 2)) < 10
    assert 120 <= combined.getpixel((combined.width - 1, combined.height // 2)) <= 130

    # Each new drag must affect only its edge, not replace the previous one.
    layer["mask"] = ""
    win._apply_drawn_gradient(0.5, 0.0, 0.5, 0.35)
    win._apply_drawn_gradient(1.0, 0.5, 0.65, 0.5)
    around_edges = editor_engine._mask_from_text(layer["mask"])
    assert around_edges.getpixel((around_edges.width // 2, 0)) < 10
    assert around_edges.getpixel((around_edges.width - 1, around_edges.height // 2)) < 10
    assert around_edges.getpixel((around_edges.width // 2, around_edges.height // 2)) > 245
    assert len([entry for entry in win.doc.history if entry["label"] == "Hide with gradient"]) >= 2

    win.gradient_reveal.setChecked(True)
    win._apply_drawn_gradient(0.5, 0.0, 0.5, 0.35)
    revealed = editor_engine._mask_from_text(layer["mask"])
    assert revealed.getpixel((revealed.width // 2, 0)) > 245
    assert revealed.getpixel((revealed.width - 1, revealed.height // 2)) < 10

    scene_before = win.view.sceneRect()
    zoom_before = win.view.transform().m11()
    full = win.view._item.pixmap()
    proxy = full.scaled(max(1, full.width() // 3), max(1, full.height() // 3))
    win.view.set_pixmap(proxy, keep_view=True, stable_geometry=True)
    assert win.view.sceneRect() == scene_before
    assert win.view.transform().m11() == zoom_before
    assert abs(win.view._item.sceneBoundingRect().width() - scene_before.width()) < 1


def test_prefs_and_export_options():
    from slapper_qt import prefs
    # prefs round-trip against an isolated file
    pfile = os.path.join(TMP, "prefs.json")
    prefs._path = lambda: pfile
    prefs.save({"export_quality": 72, "copyright_text": "(c) Test",
                "add_copyright_if_missing": True, "strip_gps": True,
                "texture_site_hint": "foundtextures"})
    loaded = prefs.load()
    assert loaded["export_quality"] == 72 and loaded["strip_gps"] is True
    # corrupt/missing file falls back to defaults
    with open(pfile, "w") as handle:
        handle.write("not json{{{")
    assert prefs.load()["export_quality"] == prefs.DEFAULTS["export_quality"]
    # export honours the quality preference (smaller quality -> smaller file)
    prefs.save({"export_quality": 30, "copyright_text": "", "add_copyright_if_missing": False,
                "strip_gps": False, "texture_site_hint": "foundtextures"})
    win = _editor(_image("exp.jpg", (400, 300), (180, 90, 40)))
    out = os.path.join(TMP, "q30.jpg")
    # export via the engine with the loaded pref (dialog-free)
    settings = prefs.load()
    win.doc.export(out, quality=settings["export_quality"])
    assert os.path.getsize(out) > 0


def test_auto_enhance():
    # a low-contrast, slightly warm image — auto should recover range + neutralise
    path = os.path.join(TMP, "lowcon.png")
    image = Image.new("RGB", (200, 150))
    px = image.load()
    for y in range(150):
        for x in range(200):
            px[x, y] = (120 + (x % 25), 110 + (y % 15), 95)
    image.save(path)
    win = _editor(path)
    win.auto_enhance()
    adj = win.doc.adjustments
    assert adj["contrast"] == 0.0 and adj["vibrance"] == 6.0
    assert adj["level_white"] == 255.0 and adj["level_black"] == 0.0
    assert win.doc.render((150, 150))


def test_auto_exposure_preserves_highlight_headroom():
    image = Image.new("RGB", (256, 40))
    pixels = image.load()
    for x in range(256):
        for y in range(40):
            pixels[x, y] = (x, x, x)
    auto = editor_engine.auto_exposure_adjustments(image)
    assert set(auto) == {"exposure"}
    # A full-range photograph must never receive positive exposure.
    assert auto["exposure"] <= 0
    win = _editor(_image("auto-exposure.jpg", (300, 200), (80, 80, 80)))
    win.auto_exposure()
    row = win.rows["exposure"]
    assert row._from_step(row.slider.value()) == win.doc.adjustments["exposure"]


def test_normal_advanced_mode():
    win = _editor(_image("mode.jpg", (300, 200)))
    win.apply_mode("advanced")
    # Both modes are explicitly named in the toolbar; no secret unchecked state.
    assert [win.mode_combo.itemText(i) for i in range(win.mode_combo.count())] == [
        "Normal", "Advanced"]
    win.apply_mode("normal")
    assert win.mode == "normal"
    # advanced-only sections/rows hidden, curated ones shown
    assert win._sections["LEVELS"].isHidden()
    assert win._sections["PRESENCE"].isHidden()
    assert not win._sections["LIGHT"].isHidden()
    assert win.rows["exposure"].isHidden() and win.rows["whites"].isHidden()
    assert not win.rows["contrast"].isHidden()
    assert not win.rows["vibrance"].isHidden()
    assert not win.rows["vignette"].isHidden()
    assert not win.rows["clarity"].isHidden()
    assert not win.rows["dehaze"].isHidden()
    assert not win.rows["texture"].isHidden()
    assert not win.split_shadow_btn.icon().isNull()
    assert win.split_shadow_btn.styleSheet() == ""
    assert not win.rows["vignette_size"].isHidden()
    assert not win.rows["vignette_feather"].isHidden()
    assert win.grain_darken_check.isHidden()
    assert not win._histogram_wrap.isHidden()
    # advanced-only toolbar hidden, Normal tools kept
    assert win.act_textures.isVisible() is False
    assert win.act_save_project.isVisible() is False
    assert win.act_lewks.isVisible() is True and win.act_auto.isVisible() is True
    win._context_selectors["retouch"].trigger()
    normal_retouch = [action.text() for action in win.context_toolbar.actions()
                      if not action.isSeparator()]
    assert "AI Heal…" in normal_retouch
    assert "Generative Fill…" in normal_retouch
    assert "Generative Expand…" in normal_retouch
    # back to advanced restores everything
    win.apply_mode("advanced")
    assert win.mode == "advanced"
    assert not win._sections["LEVELS"].isHidden()
    assert not win.rows["exposure"].isHidden()
    assert win.act_textures.isVisible() is True
    advanced_retouch = [action.text() for action in win.context_toolbar.actions()
                        if not action.isSeparator()]
    assert "AI Heal…" in advanced_retouch
    assert "Generative Fill…" in advanced_retouch
    assert "Generative Expand…" in advanced_retouch


def test_generative_expand_uses_active_history_and_starts_with_no_border():
    from slapper_qt.ai_expand_dialog import AIExpandDialog
    win = _editor(_image("expand-budget.jpg", (100, 50)))
    dialog = AIExpandDialog(win)
    assert all(value == 0 for value in dialog.edges.values())
    assert not dialog.go.isEnabled()
    dialog._edges_changed({"left": 0, "top": 0, "right": 15, "bottom": 0})
    assert dialog.go.isEnabled()
    assert "15.0% of original this time" in dialog.measure.text()

    win.doc.layers.append({
        "id": "prior-expand", "name": "Generative Expand",
        "type": "generative_expand", "generated_area_pixels": 750,
        "expanded_edges": {"left": 0, "top": 0, "right": 15, "bottom": 0},
        "visible": False,
    })
    win.doc.record("Generative Expand")
    _original, _current, used, remaining = win.generative_expand_budget()
    assert used == 750 and remaining == 250
    win.doc.undo()
    _original, _current, used, remaining = win.generative_expand_budget()
    assert used == 0 and remaining == 1000
    dialog.close(); win.close()


def test_expand_corner_cursors_follow_the_drag_direction():
    from slapper_qt.expand_canvas import ExpandCanvas
    assert ExpandCanvas._cursor_for_edges(("left", "top")) == Qt.SizeFDiagCursor
    assert ExpandCanvas._cursor_for_edges(("right", "bottom")) == Qt.SizeFDiagCursor
    assert ExpandCanvas._cursor_for_edges(("right", "top")) == Qt.SizeBDiagCursor
    assert ExpandCanvas._cursor_for_edges(("left", "bottom")) == Qt.SizeBDiagCursor


def test_context_sensitive_toolbars():
    win = _editor(_image("context-bars.jpg", (300, 200)))
    win.apply_mode("advanced")

    assert [action.text() for action in win._context_selectors.values()] == [
        "EDIT", "IMPROVE", "LOOKS", "OUTPUT", "VIEW"]

    def visible_tools():
        return [action.text() for action in win.context_toolbar.actions()
                if not action.isSeparator()]

    assert visible_tools() == ["Crop", "Reset All", "Before/After"]
    win._context_selectors["retouch"].trigger()
    assert visible_tools() == ["Spot Heal", "Red-Eye", "Clone Stamp", "Patch", "AI Heal…",
                               "Generative Fill…", "Generative Expand…",
                               "Mask Brush", "Mask Gradient", "Colour Range"]
    win._context_selectors["looks"].trigger()
    assert visible_tools() == [
        "LEWKS…", "LEWK AGAIN…", "Filters…", "Textures…", "Save Recipe", "Apply Recipe"]
    win._context_selectors["output"].trigger()
    assert visible_tools() == ["Save Project", "Export…", "Copy Flattened JPEG",
                               "Blog Copy…", "HDR…", "External Edit…"]
    win._context_selectors["view"].trigger()
    assert visible_tools() == [
        "Fit", "100%", "−", "+", "Filmstrip", "Preferences", "Help"]

    # Normal mode keeps the chosen workspace but removes Advanced-only tools.
    win._context_selectors["looks"].trigger()
    win.apply_mode("normal")
    assert visible_tools() == ["SMACK IT UP", "LEWKS…", "LEWK AGAIN…"]


def test_autosave_recovery():
    win = _editor(_image("rec.jpg", (300, 200)))
    win._recovery_dir = tempfile.mkdtemp(dir=TMP)     # isolate from the real dir
    win.rows["contrast"]._on_slider(win.rows["contrast"]._to_step(30))
    win._on_commit("contrast")
    win._write_recovery()
    recpath = win._recovery_path()
    assert recpath and os.path.isfile(recpath)
    # the recovery reproduces the edit
    rec = editor_engine.EditorDocument.load_project(recpath)
    assert rec.adjustments["contrast"] == 30
    # Reopening the same photo resumes automatically—no fragile prompt path.
    recovered = win._maybe_recover(win.doc.source_path)
    assert recovered is not None and recovered.adjustments["contrast"] == 30
    win._clear_recovery()
    assert not os.path.isfile(recpath)


def test_raw_autosave_does_not_copy_the_live_editor_window():
    source = _image("raw-recovery-callback.jpg", (300, 200))
    win = _editor(source)
    win._recovery_dir = tempfile.mkdtemp(dir=TMP)
    # A real RAW document has this attribute and the adopted document has a
    # bound EditorWindow callback.  That combination used to make deepcopy()
    # try to pickle Qt and silently prevent every per-photo autosave.
    win.doc.raw_source_path = source
    win.doc.adjustments["raw_lens_distortion"] = -18.7
    win.doc.adjustments["raw_lensfun"] = True
    win.doc.record("RAW lens correction")

    win._write_recovery()

    recovery = win._recovery_path()
    assert recovery and os.path.isfile(recovery)
    value = editor_engine._read_project_document(recovery)
    assert value["adjustments"]["raw_lens_distortion"] == -18.7
    assert value["adjustments"]["raw_lensfun"] is True

    project = os.path.join(TMP, "raw-callback-save.slapper")
    win.doc.save_project(project)
    assert os.path.isfile(project)

    # TIFF/JPEG/PNG export and Blog Copy take a detached background snapshot.
    # It must contain the edits without following the callback back into Qt.
    detached = win.doc.detached_copy()
    assert detached.on_change is None
    detached.raw_source_path = ""  # use the test's already-developed image
    tif = os.path.join(TMP, "raw-callback-export.tif")
    detached.export(tif)
    assert os.path.isfile(tif) and Image.open(tif).size == (300, 200)


def test_normal_close_persists_and_reopen_automatically_restores_edits():
    recovery_dir = tempfile.mkdtemp(dir=TMP)
    source = _image("persistent-close.jpg", (300, 200))
    win = _editor(source)
    win._recovery_dir = recovery_dir
    win.rows["contrast"]._on_slider(win.rows["contrast"]._to_step(37))
    win._on_commit("contrast")
    win._save_window_state = lambda: None

    class Event:
        accepted = False
        def accept(self): self.accepted = True
        def ignore(self): self.accepted = False

    event = Event()
    win.closeEvent(event)
    recovery = win._recovery_path()
    assert event.accepted and os.path.isfile(recovery)
    restored = win._maybe_recover(source)
    assert restored.adjustments["contrast"] == 37


def test_help_dialog():
    from slapper_qt.help_dialog import HelpDialog, TOPICS
    dialog = HelpDialog()
    assert dialog.list.count() == len(TOPICS)
    dialog.list.setCurrentRow(0)
    assert TOPICS[0][0] in dialog.body.toPlainText()
    # search filters topics
    dialog.search.setText("mask")
    assert 0 < dialog.list.count() < len(TOPICS)
    dialog.search.setText("zzzznotopic")
    assert dialog.list.count() == 0


def test_lewk_apply_preserves_base():
    import built_in_lewks
    win = _editor(_image("lewk.jpg", (400, 300)))
    win.rows["exposure"]._on_slider(win.rows["exposure"]._to_step(1.0))
    win._on_commit("exposure")
    base_exp = win.doc.adjustments["exposure"]
    n0 = len(win.doc.layers)
    layer = win.apply_lewk("golden-hourglass", 80)
    # a LEWK must NOT flatten the photographer's base edits
    assert win.doc.adjustments["exposure"] == base_exp
    assert len(win.doc.layers) == n0 + 1
    assert abs(layer["opacity"] - 0.8) < 1e-6
    assert layer["lewk"]["id"] == "golden-hourglass"
    # stacking a second LEWK keeps unique ids (no Windows time collision)
    win.apply_lewk("frost-warning", 100)
    ids = [lyr["id"] for lyr in win.doc.layers]
    assert len(set(ids)) == len(ids)
    assert win.doc.render((200, 200))


def test_long_lewk_name_cannot_push_right_rail_controls_out_of_frame():
    win = _editor(_image("long-layer-name-layout.jpg", (400, 300)))
    layer = win.doc.add_adjustment_layer(
        "LEWK · NOIR MEANS NOIR · Adjustment layer with a deliberately long name")
    win.doc.record("Add long-named LEWK")
    win.active_target = layer["id"]
    win.layers_panel.rebuild()
    win.resize(1920, 1080)
    win.show()
    APP.processEvents()

    inner = win.rail_scroll.widget()
    viewport = win.rail_scroll.viewport()
    assert inner.width() <= viewport.width()
    assert win.rail_scroll.horizontalScrollBar().maximum() == 0


def test_lewks_dialog_previews():
    import built_in_lewks
    from slapper_qt.lewks_dialog import LewksDialog
    win = _editor(_image("lewkprev.jpg", (300, 200)))
    dialog = LewksDialog(win)
    assert dialog.grid.count() == len(built_in_lewks.all_lewks())
    # previews render on the photo (at least one icon populated)
    populated = sum(1 for r in range(dialog.grid.count())
                    if not dialog.grid.item(r).icon().isNull())
    assert populated == dialog.grid.count()


def test_teach_me_uses_real_lewk_steps_and_makes_editable_copy():
    import built_in_lewks
    from slapper_qt.teach_me_dialog import TeachMeDialog, actions_for
    win = _editor(_image("teachme.jpg", (360, 240)))
    lewk = built_in_lewks.get("golden-hourglass")
    actions = actions_for(lewk)
    taught_values = {}
    for action in actions:
        taught_values.update(action["values"])
    assert taught_values == lewk["adjustments"]
    dialog = TeachMeDialog(win, lewk, 80)
    assert dialog.steps.count() == len(actions)
    # Selecting a lesson walks the preview cumulatively through the real stack.
    dialog.steps.setCurrentRow(0)
    assert dialog._enabled_values() == actions[0]["values"]
    assert dialog._enabled_values(before_selected=True) == {}
    first_render = dialog._render().tobytes()
    dialog.steps.setCurrentRow(dialog.steps.count() - 1)
    assert dialog._enabled_values() == taught_values
    assert dialog._render().tobytes() != first_render
    assert dialog.values.text()
    assert dialog.values.isHidden()              # lesson first, numbers on request
    assert "Why:" in dialog.why.text() and "Contrast:" not in dialog.why.text()
    dialog.show_settings.setChecked(True)
    assert not dialog.values.isHidden()
    original_count = len(win.doc.layers)
    dialog._make_editable()
    assert len(win.doc.layers) == original_count + 1
    assert win.doc.layers[-1]["lewk"]["id"] == "golden-hourglass"


def test_texture_layer():
    old_home = os.environ.get("SNAPSMACK_HOME")
    asset_home = tempfile.mkdtemp(prefix="slapper_assets_", dir=TMP)
    os.environ["SNAPSMACK_HOME"] = asset_home
    win = _editor(_image("tphoto.jpg", (400, 300)))
    tex = _image("texture.png", (120, 60), (200, 120, 60))
    prov = {"texture_id": 7, "title": "Rust",
            "source_url": "https://foundtextures.ca/uploads/x/rust.jpg",
            "source_page_url": "https://foundtextures.ca/rust",
            "highres_download_url": "https://drive.google.com/file/d/rust123/view",
            "source_site": "https://foundtextures.ca",
            "licence": "Free for commercial use", "rights_status": "clear",
            "retrieved_at": "2026-08-27"}
    layer = win.add_texture_layer(tex, prov, fit="cover", blend="overlay", opacity=0.8)
    assert layer["fit"] == "cover" and layer["blend"] == "overlay"
    assert layer["texture"]["texture_id"] == 7
    assert layer["asset_ref"]["key"] == "foundtextures:7"
    assert layer["asset_ref"]["origin"] == "first-party"
    assert win.doc.render((300, 300))
    # provenance + fit survive a .slapper round-trip
    pp = os.path.join(TMP, "tex.slapper")
    win.doc.save_project(pp)
    project_json = editor_engine._read_project_document(pp)
    saved_texture = project_json["layers"][-1]["texture"]
    assert saved_texture["title"] == "Rust"
    assert saved_texture["source_page_url"] == "https://foundtextures.ca/rust"
    assert saved_texture["highres_download_url"].endswith("/rust123/view")
    assert saved_texture["rights_status"] == "clear"
    loaded = editor_engine.EditorDocument.load_project(pp)
    assert loaded.layers[-1]["texture"]["texture_id"] == 7
    assert loaded.layers[-1]["fit"] == "cover"
    # Recipes/LEWKS retain the recoverable reference, never local paths or bytes.
    recipe_layer = win.doc.recipe()["layers"][-1]
    assert recipe_layer["asset_ref"]["source_url"] == "https://foundtextures.ca/rust"
    assert "path" not in recipe_layer
    import texture_assets
    assert texture_assets.resolve(recipe_layer["asset_ref"]) == os.path.abspath(tex)
    # A missing third-party asset fails loudly with its name and stack position.
    missing = editor_engine.EditorDocument(win.doc.source_path)
    bad = missing.add_image_layer(os.path.join(TMP, "gone.png"), "Borrowed paper")
    bad["asset_ref"] = {"key": "external:nope", "name": "Borrowed paper",
                        "origin": "third-party", "source_url": "https://example.test/paper"}
    try:
        missing.render((100, 100))
        assert False, "missing texture must not silently render"
    except FileNotFoundError as error:
        assert "Borrowed paper" in str(error) and "layer 1" in str(error)
    if old_home is None:
        os.environ.pop("SNAPSMACK_HOME", None)
    else:
        os.environ["SNAPSMACK_HOME"] = old_home


def test_found_textures_rights_metadata_and_filter():
    import found_textures
    url = found_textures.search_url(
        "https://foundtextures.ca", "rust", rights="clear")
    assert "rights=clear" in url
    textures, total = found_textures.parse_response({"photos": [{
        "id": 9, "title": "Rust", "thumb_url": "/thumbs/a_rust.jpg",
        "licence": "Free for commercial use", "rights_status": "clear",
        "source_page_url": "https://foundtextures.ca/rust",
        "highres_download_url": "https://drive.google.com/file/d/abc_123/view",
    }]}, "https://foundtextures.ca")
    assert total == 1
    assert textures[0]["rights_status"] == "clear"
    prov = found_textures.provenance(textures[0])
    assert prov["rights_status"] == "clear"
    assert prov["source_page_url"].endswith("/rust")
    assert found_textures.highres_fetch_url(
        textures[0]["highres_download_url"]).endswith("id=abc_123")


def test_found_textures_keyword_search_is_local_to_slapper(monkeypatch):
    import found_textures
    catalogue = [
        {"title": "Rust wall", "description": "orange metal", "filename": "r.jpg",
         "category": "Metal"},
        {"title": "Paper grain", "description": "warm fibre", "filename": "p.jpg",
         "category": "Paper"},
    ]

    def fake_search(_site, _key, **kwargs):
        assert kwargs.get("query", "") == ""
        return (catalogue if kwargs["page"] == 1 else []), len(catalogue)

    monkeypatch.setattr(found_textures, "search", fake_search)
    matches, total = found_textures.search_catalog(
        "https://foundtextures.ca", "key", query="#orange, #metal")
    assert total == 1 and matches[0]["title"] == "Rust wall"


def test_found_textures_rights_hashtags_drive_rights_filter(monkeypatch):
    import found_textures
    seen = []

    def fake_search(_site, _key, **kwargs):
        seen.append(kwargs["rights"])
        return ([{"title": "Licensed paper", "description": "", "filename": "p.jpg",
                  "category": "Paper"}], 1)

    monkeypatch.setattr(found_textures, "search", fake_search)
    matches, total = found_textures.search_catalog(
        "https://foundtextures.ca", "key", query="#unclearrights")
    assert seen == ["unclear"]
    assert total == 1 and matches[0]["title"] == "Licensed paper"


def test_texture_fit_modes():
    win = _editor(_image("fitphoto.jpg", (400, 300)))
    tex = _image("smalltex.png", (80, 40), (60, 200, 90))
    prov = {"texture_id": 1, "title": "T", "source_url": "", "source_site": "",
            "licence": "unknown", "retrieved_at": "x"}
    layer = win.add_texture_layer(tex, prov, fit="cover")
    for mode in ("cover", "contain", "stretch", "tile", "original"):
        layer["fit"] = mode
        assert win.doc.render((300, 300)).size == (300, 225)


def test_layer_masks():
    win = _editor(_image("mask.jpg", (400, 300)))
    lp = win.layers_panel
    lp._add_adjustment()
    layer = lp._selected_layer()
    assert not win.mask_section.isHidden()   # visible for a selected layer
    # give the layer a strong edit so the mask visibly limits it
    win.rows["exposure"]._on_slider(win.rows["exposure"]._to_step(3.0))
    win._on_commit("exposure")
    # radial mask
    win.mask_size.slider.setValue(30)
    win._apply_radial_mask()
    assert layer.get("mask") and layer.get("mask_enabled") is True
    assert win.doc.render((300, 300))
    # A drawn gradient can refine the existing radial mask.
    win._select_mask_type("linear")
    win._apply_drawn_gradient(0.5, 0.0, 0.5, 0.4)
    assert layer.get("mask")
    # clear
    win._clear_mask()
    assert layer.get("mask") == ""
    # base selected hides the mask panel
    win.set_target(BASE)
    assert win.mask_section.isHidden()


def test_mask_adjustment_reuses_visible_preview_instead_of_rendering_on_ui_thread(monkeypatch):
    win = _editor(_image("mask-ui-thread.jpg", (400, 300)))
    win.layers_panel._add_adjustment()

    def forbidden_render(*_args, **_kwargs):
        raise AssertionError("mask sizing must not synchronously render the document")

    monkeypatch.setattr(win.doc, "render", forbidden_render)
    assert win._mask_target_size() == (1600, 1200)
    win._select_mask_type("linear")
    win._apply_drawn_gradient(0.5, 0.0, 0.5, 0.4)
    assert win.layers_panel._selected_layer().get("mask")


def test_mask_edits_show_the_photo_without_a_colour_overlay():
    win = _editor(_image("mask-no-overlay.jpg", (400, 300)))
    win.layers_panel._add_adjustment()
    win._select_mask_type("linear")
    win._apply_drawn_gradient(0.5, 0.0, 0.5, 0.4)
    layer = win.layers_panel._selected_layer()
    assert layer.get("mask")
    assert not hasattr(win, "mask_preview")
    assert not hasattr(win.view, "_mask_overlay")
    assert not hasattr(win.layers_panel, "mask_overlay")
    win.view.set_mask_paint_mode(True)
    assert layer.get("visible", True) and layer.get("mask_enabled", True)
    assert layer.get("mask")

    win.layers_panel.mask_enabled.setChecked(False)
    assert layer["mask_enabled"] is False
    assert layer.get("visible", True)


def test_colour_range_mask_selects_hue_and_survives_editor_render():
    from PIL import ImageOps
    from slapper_qt import masks

    sample = Image.new("RGB", (100, 40), (255, 0, 0))
    sample.paste((0, 0, 255), (50, 0, 100, 40))
    selected = masks.colour_range_mask(sample, 0, 24, 10, 0, 100, 8)
    assert selected.getpixel((20, 20)) > selected.getpixel((80, 20))
    inverted = masks.colour_range_mask(sample, 0, 24, 10, 0, 100, 8,
                                       invert=True)
    assert ImageOps.invert(selected).tobytes() == inverted.tobytes()

    win = _editor(_image("colour-mask.jpg", (400, 300), (220, 40, 40)))
    win.layers_panel._add_adjustment()
    layer = win.layers_panel._selected_layer()
    win._select_mask_type("colour")
    win.mask_hue.slider.setValue(0)
    win.mask_hue_range.slider.setValue(35)
    win._apply_colour_mask()
    assert layer.get("mask") and layer.get("mask_kind") == "colour"


def test_colour_range_eyedropper_seeds_mask_from_canvas_sample():
    win = _editor(_image("colour-eyedropper.jpg", (400, 300), (230, 35, 30)))
    layer = win.doc.add_adjustment_layer("Sampled red")
    win.set_target(layer["id"])
    win._select_mask_type("colour")
    win.mask_eyedropper.setChecked(True)
    assert win.view._colour_range_mode is True
    win._apply_colour_sample(.5, .5, show_dialog=False)
    assert win.mask_hue.slider.value() <= 10 or win.mask_hue.slider.value() >= 350
    assert layer.get("mask_kind") == "colour" and layer.get("mask")
    assert win.view._colour_range_mode is False
    assert win.doc.render((300, 300))


def test_text_layer_editing():
    win = _editor(_image("txt.jpg", (400, 300)))
    win.layers_panel._add_text()
    assert win._text_layer() is not None
    assert not win.text_section.isHidden()
    # edit content, size, colour
    win._on_text_changed("Hello"); win._commit_text("Edit text")
    win._on_text_size("font_size", 120); win._commit_text("Text size")
    layer = win._text_layer()
    layer["fill"] = [255, 0, 0, 255]  # simulate colour pick result
    assert layer["text"] == "Hello" and layer["font_size"] == 120
    assert win.doc.render((300, 300))  # renders text layer
    # selecting base hides the text panel
    win.set_target(BASE)
    assert win.text_section.isHidden()


def test_selected_text_layer_moves_directly_on_canvas():
    win = _editor(_image("move-layer.jpg", (400, 300)))
    win.layers_panel._add_text()
    layer = win._text_layer()
    before = dict(layer["transform"])
    assert win.view._layer_move_mode
    win._move_active_layer(.10, -.05, False)
    win._move_active_layer(0, 0, True)
    assert layer["transform"]["x"] == before["x"] + .10
    assert layer["transform"]["y"] == before["y"] - .05
    assert win.doc.history[-1]["label"] == "Move layer"
    assert win.doc.render((300, 300))
    win.set_target(BASE)
    assert not win.view._layer_move_mode


def test_contact_sheet_and_slideshow_outputs():
    first = _image("sheet-one.jpg", (400, 260), (180, 30, 30))
    second = _image("sheet-two.jpg", (260, 400), (30, 90, 190))
    output = os.path.join(TMP, "contact.jpg")
    assert create_contact_sheet([first, second], output, columns=2) == output
    with Image.open(output) as result:
        assert result.width > result.height and result.mode == "RGB"
    show = SlideshowDialog([first, second], interval_ms=60000)
    assert show.index == 0 and show.timer.isActive()
    show.next_photo()
    assert show.index == 1
    show.previous_photo()
    assert show.index == 0
    show.close()


def test_raw_handoff_uses_safe_process_arguments():
    from unittest.mock import patch
    from slapper_qt import raw_handoff
    from slapper_qt.library_window import IMAGE_EXTENSIONS

    assert editor_engine.photo_manager.RAW_EXTENSIONS <= IMAGE_EXTENSIONS
    with patch("slapper_qt.raw_handoff.subprocess.Popen") as popen:
        raw_handoff.launch("C:/Apps/RawTherapee/rawtherapee.exe",
                           "C:/Photos/a photo.nef")
    args, kwargs = popen.call_args
    assert args[0] == [os.path.abspath("C:/Apps/RawTherapee/rawtherapee.exe"),
                       os.path.abspath("C:/Photos/a photo.nef")]
    assert kwargs["shell"] is False


def test_raw_open_develops_in_rawtherapee_and_enters_editor():
    from unittest.mock import patch
    raw = os.path.join(TMP, "editable.nef")
    with open(raw, "wb") as handle:
        handle.write(b"untouched raw")
    developed = _image("editable-developed.tif", (80, 60), (70, 90, 110))
    win = EditorWindow()
    artifacts = {"original": os.path.abspath(raw),
                 "profile": os.path.join(TMP, "editable.pp3"),
                 "master": os.path.abspath(developed),
                 "producer": "RawTherapee-test"}
    with open(artifacts["profile"], "w", encoding="utf-8") as handle:
        handle.write("[Version]\n")
    with patch("raw_preview.development_artifacts", return_value=artifacts) as develop_artifacts:
        assert win.open_path(raw)
        assert _wait_for(lambda: win.doc is not None and win._last_rendered is not None)
    assert develop_artifacts.call_args_list[0].args == (os.path.abspath(raw),)
    assert any(call.args[0] == os.path.abspath(raw) and len(call.args) == 2
               for call in develop_artifacts.call_args_list)
    assert win.doc.source_path == os.path.abspath(developed)
    assert win.doc.recorded_source_path == os.path.abspath(raw)
    assert win.doc.browse_source_path == os.path.abspath(raw)
    assert "RAW via RawTherapee" in win.target_label.text()
    assert "[RAW · RawTherapee]" in win.windowTitle()
    assert "RAW: 16-bit RawTherapee development" in win.colour_status.text()
    assert "Working: float32 compositor" in win.colour_status.text()


def test_neutral_picker_changes_white_balance_and_records_edit():
    path = _image("neutral-picker.jpg", (240, 160), (150, 120, 90))
    win = _editor(path)
    before = (win.doc.adjustments["temperature"], win.doc.adjustments["tint"])
    history_count = len(win.doc.history)
    win.neutral_picker.setChecked(True)
    win._apply_neutral_sample(.5, .5)
    after = (win.doc.adjustments["temperature"], win.doc.adjustments["tint"])
    assert after != before
    assert len(win.doc.history) == history_count + 1
    assert win.doc.history[-1]["label"] == "Neutral white balance"
    assert not win.neutral_picker.isChecked()


def test_local_blog_copy_contract_is_safe_and_auditable():
    import json
    from slapper_qt import publishing_contract

    source = _image("blog-master.jpg", (1200, 800), (70, 120, 170))
    source_hash = editor_engine.photo_manager.content_hash(source)
    staging = os.path.join(TMP, "blog-stage")
    os.makedirs(staging)
    profile = {
        "name": "Example Blog", "site_url": "https://example.test",
        "extras": {"local_uploads_dir": staging,
                   "capabilities": {"contract_version": 1,
                                    "max_image_width": 640,
                                    "max_image_height": 480,
                                    "preferred_extension": ".jpg",
                                    "preferred_quality": 88,
                                    "strip_gps": True}},
    }
    report = {"image": {"resize": True, "max_width": 640, "max_height": 480,
                        "max_pixels": 16000000, "jpeg_quality": 88}}
    target, manifest_path, manifest = publishing_contract.prepare(
        editor_engine.EditorDocument(source), profile, report=report)
    assert os.path.isfile(target) and os.path.isfile(manifest_path)
    assert editor_engine.photo_manager.content_hash(source) == source_hash
    with Image.open(target) as output:
        assert output.width <= 640 and output.height <= 480
    with open(manifest_path, encoding="utf-8") as handle:
        stored = json.load(handle)
    assert stored == manifest and stored["status"] == "prepared"
    assert stored["source_sha256"] == source_hash
    # Repeating is collision-safe and cannot silently overwrite the first copy.
    second, _, _ = publishing_contract.prepare(
        editor_engine.EditorDocument(source), profile)
    assert second != target and os.path.isfile(target)

    named = editor_engine.EditorDocument(source)
    named.project_path = os.path.join(
        TMP, "House on the corner, Thomas Drive, Strathmore, AB, 2026-09-16.slapper")
    named_target, _, _ = publishing_contract.prepare(named, profile)
    assert os.path.basename(named_target).startswith(
        "House on the corner, Thomas Drive, Strathmore, AB, 2026-09-16_blog")
    titled_target, _, _ = publishing_contract.prepare(
        named, profile, filename_stem="It's a twofer, Brentwood Drive")
    assert os.path.basename(titled_target) == \
        "It's a twofer, Brentwood Drive.jpg"
    named.project_path = os.path.join(TMP, "A title from TIFF.tif.slapper")
    assert publishing_contract.suggested_stem(named) == "A title from TIFF"
    assert publishing_contract.safe_filename_stem("House: corner?") == \
        "House_ corner_"
    named.output_title = "Remember this title"
    assert publishing_contract.suggested_stem(named) == "Remember this title"
    assert named.detached_copy().output_title == "Remember this title"

    # Old profile settings cannot override the site's report.
    mirrored = {
        "name": "Curb Appeal", "site_url": "https://example.test",
        "portable": {"max_width_landscape": 2500,
                     "max_height_portrait": 1850,
                     "jpeg_quality": 85},
    }
    policy = publishing_contract.profile_policy(mirrored)
    assert not policy["size_policy"]["image_resize_enabled"]
    policy = publishing_contract.profile_policy(mirrored, report)
    assert policy["size_policy"] == {
        "max_width_landscape": 640, "max_height_portrait": 480,
        "image_resize_enabled": True}
    assert policy["quality"] == 88


def test_blog_copy_uses_the_same_shared_handoff_folders_as_sybu(monkeypatch):
    from slapper_qt import publishing_contract

    shared = os.path.join(TMP, "shared-handoff")
    upload = os.path.join(shared, "upload")
    completed = os.path.join(shared, "completed")
    monkeypatch.setattr(
        publishing_contract.snap_site_settings, "handoff_paths",
        lambda site_url, create=False: {
            "handoff_dir": shared, "upload": upload, "completed": completed})
    policy = publishing_contract.profile_policy({
        "name": "Curb Appeal",
        "site_url": "https://curbappeal.photoblogs.fyi",
        "extras": {"local_uploads_dir": os.path.join(TMP, "obsolete")},
    })
    assert policy["staging_dir"] == os.path.abspath(upload)
    assert policy["completed_dir"] == os.path.abspath(completed)
    summary = publishing_contract.describe({
        "name": "Curb Appeal",
        "site_url": "https://curbappeal.photoblogs.fyi",
    })
    assert f"Upload folder: {os.path.abspath(upload)}" in summary
    assert f"Completed folder: {os.path.abspath(completed)}" in summary


def test_isolated_blog_copy_worker_restores_current_edit_and_named_project():
    import json
    import blog_copy_worker

    source = _image("isolated-blog-master.jpg", (900, 600), (60, 100, 140))
    staging = os.path.join(TMP, "isolated-blog-stage")
    os.makedirs(staging)
    document = editor_engine.EditorDocument(source)
    document.adjustments["exposure"] = 0.5
    document.project_path = os.path.join(TMP, "House on Thomas Drive.slapper")
    project_path = os.path.join(TMP, "isolated-working-project.json")
    result_path = os.path.join(TMP, "isolated-result.json")
    job_path = os.path.join(TMP, "isolated-job.json")
    editor_engine.photo_manager.atomic_json(
        project_path, document.project_value(recovery=True))
    editor_engine.photo_manager.atomic_json(job_path, {
        "project_path": project_path,
        "result_path": result_path,
        "profile": {
            "name": "Test blog", "site_url": "https://example.test",
            "extras": {"capabilities": {
                "contract_version": 1, "max_image_width": 500,
                "max_image_height": 500, "preferred_extension": ".jpg",
                "preferred_quality": 85}},
        },
        "destination": staging,
    })

    assert blog_copy_worker.main(["blog_copy_worker", job_path]) == 0
    with open(result_path, encoding="utf-8") as handle:
        result = json.load(handle)
    assert result["ok"] is True
    assert os.path.isfile(result["target"])
    assert os.path.basename(result["target"]).startswith(
        "House on Thomas Drive_blog")


def test_layered_psd_export_is_parseable_and_preserves_composite():
    from PIL import ImageChops
    from psd_tools import PSDImage
    from slapper_qt.psd_export import export_layered_psd

    source = _image("psd-source.jpg", (220, 150), (80, 115, 155))
    source_hash = editor_engine.photo_manager.content_hash(source)
    doc = editor_engine.EditorDocument(source)
    adjustment = doc.add_adjustment_layer("Brighter")
    adjustment["adjustments"]["brightness"] = 25
    text = doc.add_text_layer("PSD", name="Title", font_size=28)
    text["transform"]["x"] = .65
    target = os.path.join(TMP, "layered-output.psd")
    assert export_layered_psd(doc, target) == target
    assert editor_engine.photo_manager.content_hash(source) == source_hash

    parsed = PSDImage.open(target)
    assert parsed.size == (220, 150)
    assert len(parsed) == len(doc.layers) + 2
    names = [layer.name for layer in parsed]
    assert names[0].startswith("00 Base image")
    assert names[-1].startswith("SNAP SLAPPER Composite")
    assert all(name.isascii() for name in names)
    assert sum(1 for layer in parsed if layer.visible) == 1
    expected = doc.render().convert("RGB")
    actual = parsed.composite(force=True).convert("RGB")
    assert ImageChops.difference(expected, actual).getbbox() is None


def test_openraster_export_is_portable_and_preserves_composite():
    import io
    import zipfile
    import xml.etree.ElementTree as ET
    from slapper_qt.ora_export import export_openraster

    source = _image("ora-source.jpg", (220, 150), (80, 115, 155))
    source_hash = editor_engine.photo_manager.content_hash(source)
    doc = editor_engine.EditorDocument(source)
    adjustment = doc.add_adjustment_layer("Brighter")
    adjustment["adjustments"]["brightness"] = 25
    doc.add_text_layer("ORA", name="Title", font_size=28)
    target = os.path.join(TMP, "layered-output.ora")
    assert export_openraster(doc, target) == target
    assert editor_engine.photo_manager.content_hash(source) == source_hash

    with zipfile.ZipFile(target) as archive:
        members = archive.infolist()
        assert members[0].filename == "mimetype"
        assert members[0].compress_type == zipfile.ZIP_STORED
        assert archive.read("mimetype") == b"image/openraster"
        root = ET.fromstring(archive.read("stack.xml"))
        layers = root.findall("./stack/layer")
        assert len(layers) == len(doc.layers) + 2
        assert layers[0].get("visibility") == "visible"
        assert all(layer.get("name", "").isascii() for layer in layers)
        with Image.open(io.BytesIO(archive.read("mergedimage.png"))) as merged:
            actual = merged.convert("RGBA")
    expected = doc.render().convert("RGBA")
    assert ImageChops.difference(expected, actual).getbbox() is None


def test_retouch():
    win = _editor(_image("ret.jpg", (300, 200)))
    win.act_heal.setChecked(True)
    assert win.view._retouch_mode and win._retouch_type == "heal"
    win._add_retouch(0.5, 0.5)
    assert len(win.doc.retouched) == 1 and win.doc.retouched[0]["type"] == "heal"
    # switching to red-eye is mutually exclusive with heal
    win.act_redeye.setChecked(True)
    assert not win.act_heal.isChecked() and win._retouch_type == "red_eye"
    win._add_retouch(0.3, 0.3)
    assert win.doc.retouched[1]["type"] == "red_eye"
    assert win.doc.render((200, 200))  # renders with retouch points
    win._clear_retouch()
    assert win.doc.retouched == []
    win.undo()
    assert len(win.doc.retouched) == 2


def test_crop():
    win = _editor(_image("crop.jpg", (400, 300)))
    # crop to the centre half
    win._apply_crop(0.25, 0.25, 0.75, 0.75)
    assert win.doc.geometry["crop"] == [0.25, 0.25, 0.75, 0.75]
    out = win.doc.render()
    assert out.size == (200, 150)
    # cancel path: enter crop mode (clears crop for display) then toggle off
    win.act_crop.setChecked(True)
    assert win.doc.geometry["crop"] is None
    win.act_crop.setChecked(False)
    assert win.doc.geometry["crop"] == [0.25, 0.25, 0.75, 0.75]


def test_interactive_crop_overlay_and_explicit_apply():
    win = _editor(_image("crop-overlay.jpg", (400, 300)))
    win._context_selectors["edit"].trigger()
    win.act_crop.setChecked(True)
    assert win.doc.geometry["crop"] is None
    assert win.view._crop_rect_item is not None
    assert len(win.view._crop_handles) == 8
    assert len(win.view._crop_grid) == 4
    assert len(win.view._crop_shades) == 1
    assert win._crop_controls_action in win.context_toolbar.actions()
    free_rect = win.view._crop_rect_item.rect()
    scene = win.view._scene.sceneRect()
    assert free_rect == scene

    win.crop_aspect.setCurrentIndex(win.crop_aspect.findData(1.0))
    rect = win.view._crop_rect_item.rect()
    assert abs(rect.width() - rect.height()) < 1
    assert abs(rect.height() - scene.height()) < 1
    win.crop_aspect.setCurrentIndex(win.crop_aspect.findData(16 / 9))
    rect = win.view._crop_rect_item.rect()
    assert abs(rect.width() - scene.width()) < 1
    assert abs(rect.width() / rect.height() - 16 / 9) < .01
    old_top = rect.top()
    QTest.keyClick(win.view, Qt.Key_Down)
    assert win.view._crop_rect_item.rect().top() == old_top + 1
    QTest.keyClick(win.view, Qt.Key_Down, Qt.ShiftModifier)
    assert win.view._crop_rect_item.rect().top() == old_top + 11
    win._commit_crop()
    assert win.doc.geometry["crop"] is not None
    assert not win.act_crop.isChecked()
    assert win.view._crop_rect_item is None


def test_apply_crop_button_removes_all_crop_furniture_immediately():
    win = _editor(_image("crop-apply-clears-overlay.jpg", (400, 300)))
    win.act_crop.setChecked(True)
    assert win.view._crop_rect_item is not None
    assert win.view._crop_handles and win.view._crop_grid and win.view._crop_shades

    QTest.mouseClick(win.crop_apply_btn, Qt.LeftButton)

    assert win.doc.geometry["crop"] is not None
    assert not win.act_crop.isChecked()
    assert not win.view._crop_mode
    assert win.view._crop_rect_item is None
    assert not win.view._crop_handles
    assert not win.view._crop_grid
    assert not win.view._crop_shades


def test_raw_crop_records_before_one_authoritative_render(monkeypatch):
    win = _editor(_image("raw-crop-commit-order.jpg", (400, 300)))
    win.doc.raw_source_path = "camera.ORF"
    dispatched = []

    def capture_dispatch():
        dispatched.append((win.doc.history[-1]["label"],
                           list(win.doc.geometry["crop"]),
                           win.doc.revision))

    monkeypatch.setattr(win, "_dispatch_raw_quality_render", capture_dispatch)
    win.act_crop.setChecked(True)
    dispatched.clear()  # entering crop displays the uncropped RAW frame
    win._apply_crop(.25, .25, .75, .75)

    assert dispatched == [("Crop", [.25, .25, .75, .75], win.doc.revision)]
    assert win._last_rendered.size == (200, 150)
    assert not win.act_crop.isChecked()
    assert not win.view._crop_mode


def test_crop_repeated_activation_keeps_one_session():
    win = _editor(_image("crop-single-session.jpg", (400, 300)))
    win.act_crop.setChecked(True)
    crop_item = win.view._crop_rect_item
    handles = list(win.view._crop_handles)
    grid = list(win.view._crop_grid)
    shades = list(win.view._crop_shades)

    # Protect against a second action/signal path invoking crop while it is
    # already active.  The existing session and every overlay item survive.
    win._toggle_crop(True)

    assert win.view._crop_rect_item is crop_item
    assert win.view._crop_handles == handles and len(handles) == 8
    assert win.view._crop_grid == grid and len(grid) == 4
    assert win.view._crop_shades == shades and len(shades) == 1
    assert win.act_crop.isChecked()


def test_crop_session_cannot_be_stranded_by_changing_workspace():
    win = _editor(_image("crop-modal-workspace.jpg", (400, 300)))
    win.act_crop.setChecked(True)
    crop_item = win.view._crop_rect_item

    win._context_selectors["looks"].trigger()

    assert win._toolbar_context == "edit"
    assert win._context_selectors["edit"].isChecked()
    assert win.act_crop.isChecked() and win.view._crop_mode
    assert win.view._crop_rect_item is crop_item
    assert win._crop_controls_action in win.context_toolbar.actions()


def test_leaving_photo_cancels_unapplied_crop_before_recovery():
    win = _editor(_image("crop-document-switch.jpg", (400, 300)))
    win._apply_crop(.1, .1, .9, .9)
    prior = list(win.doc.geometry["crop"])
    win.act_crop.setChecked(True)
    assert win.doc.geometry["crop"] is None

    assert win._confirm_discard()

    assert not win.act_crop.isChecked()
    assert not win.view._crop_mode
    assert win.doc.geometry["crop"] == prior


def test_trackpad_scroll_does_not_change_slider_and_undo_is_one_action():
    win = _editor(_image("slider-undo-after-crop.jpg", (400, 300)))
    win._apply_crop(.0, .1, 1.0, .9)
    crop = list(win.doc.geometry["crop"])
    after_crop = win.doc.history_index

    row = win.rows["exposure"]

    class WheelEvent:
        ignored = False
        def ignore(self): self.ignored = True

    wheel = WheelEvent()
    old_step = row.slider.value()
    row.slider.wheelEvent(wheel)
    assert wheel.ignored and row.slider.value() == old_step

    # A keyboard adjustment receives a deferred checkpoint of its own.
    row.slider.setFocus()
    QTest.keyClick(row.slider, Qt.Key_Right)
    QTest.qWait(350)
    assert win.doc.history_index == after_crop + 1
    assert win.doc.adjustments["exposure"] != 0
    win.undo()
    assert win.doc.adjustments["exposure"] == 0
    assert win.doc.geometry["crop"] == crop


def test_crop_and_perspective_overlays_are_mutually_exclusive():
    win = _editor(_image("crop-perspective-exclusive.jpg", (400, 300)))
    win.free_perspective_btn.setChecked(True)
    assert win.view._perspective_mode and len(win.view._perspective_grid) == 38

    win.act_crop.setChecked(True)
    assert win.view._crop_mode and win.view._crop_rect_item is not None
    assert not win.free_perspective_btn.isChecked()
    assert not win.view._perspective_mode
    assert not win.view._perspective_grid

    win.free_perspective_btn.setChecked(True)
    assert win.view._perspective_mode
    assert not win.act_crop.isChecked()
    assert not win.view._crop_mode
    assert win.view._crop_rect_item is None


def test_free_perspective_enter_commits_from_canvas_and_grid_stays_fixed():
    win = _editor(_image("perspective-enter.jpg", (400, 300)))
    win.free_perspective_btn.setChecked(True)
    before = [line.line() for line in win.view._perspective_grid]

    win._move_perspective_corner(0, .12, .08, False)
    after = [line.line() for line in win.view._perspective_grid]
    assert after == before

    win.view.setFocus()
    QTest.keyClick(win.view, Qt.Key_Return)
    assert not win.free_perspective_btn.isChecked()
    assert not win.view._perspective_mode
    assert not win.view._perspective_grid


def test_preview_reuses_canvas_render_for_histogram():
    win = _editor(_image("single-preview-render.jpg", (400, 300)))
    before = win._preview_generation
    win._render_preview()
    assert win._preview_generation == before + 1
    assert _wait_for(lambda: not win._preview_jobs)
    assert win.histogram._data is not None


def test_slider_drag_uses_light_proxy_then_resolves_crisp_preview():
    win = _editor(_image("interactive-tones.jpg", (2400, 1600)))
    win._on_adjust("highlights", -50)
    win._render_timer.stop()
    win._dispatch_render()
    interactive_jobs = [job for job in win._preview_jobs
                        if hasattr(job, "max_size")]
    assert interactive_jobs
    drag_target = interactive_jobs[-1].max_size
    assert win._interactive_render is True
    assert max(drag_target) <= 1100

    quality = []
    win._dispatch_quality_render = lambda *args, **kwargs: quality.append(True)
    win._on_commit("highlights")
    assert win._interactive_render is False
    assert quality == [True]


def test_vignette_controls_allow_extended_size_and_feather():
    win = _editor(_image("extended-vignette.jpg", (640, 480)))
    assert win.rows["vignette_size"].slider.maximum() == 200
    assert win.rows["vignette_feather"].slider.maximum() == 200


def test_smack_it_up_stays_visible_in_normal_improve_context():
    win = _editor(_image("normal-smack.jpg", (640, 480)))
    win.apply_mode("normal")
    win._show_toolbar_context("retouch")
    assert win.act_auto in win.context_toolbar.actions()


def test_authoritative_redraw_rejects_preview_started_before_layer_delete():
    win = _editor(_image("stale-layer-preview.jpg", (640, 480)))
    layer = win.doc.add_adjustment_layer("Vignette")
    layer["adjustments"]["vignette"] = -80
    stale_generation = win._preview_generation
    win.doc.layers.remove(layer)
    win._render_preview()
    accepted = []
    win._show_rendered = lambda *_args, **_kwargs: accepted.append(True)
    dummy_job = object()
    win._preview_jobs.add(dummy_job)
    win._accept_quality_proxy(
        stale_generation, Image.new("RGB", (8, 8), "black"), dummy_job)
    assert accepted == []


def test_highlight_midtone_shadow_controls_are_tonally_isolated():
    neutral = editor_engine._tonal_lut({})
    highlights = editor_engine._tonal_lut({"highlights": -100})
    midtones = editor_engine._tonal_lut({"midtones": -100})
    shadows = editor_engine._tonal_lut({"shadows": 100})

    # Highlights leave shadows and middle grey alone, but pull down brights.
    assert highlights[64] == neutral[64]
    assert highlights[128] == neutral[128]
    assert neutral[230] - highlights[230] >= 45

    # Midtones centre on middle grey and leave both ends alone.
    assert midtones[25] == neutral[25]
    assert neutral[128] - midtones[128] >= 50
    assert midtones[230] == neutral[230]

    # Shadows leave middle grey nearly stable and do not touch highlights.
    assert shadows[25] - neutral[25] >= 45
    assert abs(neutral[128] - shadows[128]) <= 3
    assert shadows[230] == neutral[230]

    win = _editor(_image("three-band-tones.jpg", (400, 300)))
    assert "midtones" in win.rows


def test_light_endpoint_controls_do_not_reach_into_midtones():
    neutral = editor_engine._tonal_lut({})
    whites = editor_engine._tonal_lut({"whites": -100})
    blacks = editor_engine._tonal_lut({"blacks": 100})

    assert whites[192] == neutral[192]
    assert whites[230] < neutral[230]
    assert blacks[64] == neutral[64]
    assert blacks[25] > neutral[25]
    for key in ("highlights", "midtones", "shadows", "whites", "blacks"):
        for amount in (-100, 100):
            lut = editor_engine._tonal_lut({key: amount})
            assert all(right >= left for left, right in zip(lut, lut[1:]))


def test_slider_value_can_be_typed_and_zeroed():
    win = _editor(_image("typed-slider.jpg", (400, 300)))
    row = win.rows["highlights"]
    row.set_value(-77)
    row.value_label.setValue(0)
    row.value_label.editingFinished.emit()
    assert row.slider.value() == 0
    assert win.active_adjustments()["highlights"] == 0


def test_slider_keyboard_text_is_interpreted_before_commit():
    win = _editor(_image("typed-slider-keyboard.jpg", (400, 300)))
    row = win.rows["highlights"]
    row.value_label.setFocus()
    row.value_label.lineEdit().selectAll()
    QTest.keyClicks(row.value_label.lineEdit(), "-42")
    QTest.keyClick(row.value_label.lineEdit(), Qt.Key_Return)
    assert row.slider.value() == -42
    assert win.active_adjustments()["highlights"] == -42


def test_bw_colour_mix():
    from PIL import ImageOps, ImageChops
    bands = Image.new("RGB", (300, 60))
    px = bands.load()
    for y in range(60):
        for x in range(300):
            px[x, y] = [(220, 40, 40), (40, 200, 40), (40, 60, 220)][x // 100]
    path = os.path.join(TMP, "bw.png"); bands.save(path)
    win = _editor(path)
    win.bw_check.setChecked(True)
    # The checkbox starts with a photographic colour mix, not flat desaturation.
    assert win.doc.adjustments["bw_orange"] > 0
    assert win.doc.adjustments["bw_blue"] < 0
    for key, _degree in editor_engine.BW_BANDS:
        win.doc.adjustments[key] = 0
        win.rows[key].set_value(0)
    # Explicitly neutral bands remain a predictable plain grayscale.
    neutral = win.doc.render()
    grey = ImageOps.grayscale(bands.resize(neutral.size))
    assert ImageChops.difference(neutral, Image.merge("RGB", (grey,) * 3)).getbbox() is None
    # brighten red, darken blue via the sliders
    win.rows["bw_red"]._on_slider(100); win._on_commit("bw_red")
    win.rows["bw_blue"]._on_slider(-100); win._on_commit("bw_blue")
    mixed = win.doc.render()
    assert mixed.getpixel((50, 30))[0] > neutral.getpixel((50, 30))[0]
    assert mixed.getpixel((250, 30))[0] < neutral.getpixel((250, 30))[0]


def test_geometry():
    win = _editor(_image("e.jpg", (400, 300)))
    win._on_geometry("rotation", 90.0); win._commit_geometry("Rotate")
    assert win.doc.render((400, 400)).size == (300, 400)
    win._flip("flip_x")
    assert win.doc.geometry["flip_x"] and win.flip_h_btn.isChecked()
    win._reset_geometry()
    assert win.doc.geometry["rotation"] == 0.0 and not win.doc.geometry["flip_x"]


def test_perspective_geometry_and_project_round_trip():
    path = _image("perspective.jpg", (320, 240))
    source_hash = editor_engine.photo_manager.content_hash(path)
    doc = editor_engine.EditorDocument(path)
    neutral = doc.render()

    doc.geometry["perspective_vertical"] = 45.0
    doc.geometry["perspective_horizontal"] = -25.0
    corrected = doc.render()
    assert corrected.size != neutral.size

    doc.geometry["perspective_edges"] = "transparent"
    doc.geometry["perspective_corners"] = [
        [0.08, 0.04], [0.96, 0.0], [0.90, 0.94], [0.02, 1.0]]
    transparent = doc.render()
    assert transparent.mode == "RGBA" and transparent.size == (320, 240)
    assert transparent.getchannel("A").getextrema()[0] == 0

    project = os.path.join(TMP, "perspective.slapper")
    doc.save_project(project)
    loaded = editor_engine.EditorDocument.load_project(project)
    assert loaded.geometry["perspective_vertical"] == 45.0
    assert loaded.geometry["perspective_horizontal"] == -25.0
    assert loaded.geometry["perspective_corners"] == doc.geometry["perspective_corners"]
    assert ImageChops.difference(doc.render(), loaded.render()).getbbox() is None
    recipe_target = editor_engine.EditorDocument(path)
    recipe_target.apply_recipe(doc.recipe())
    assert recipe_target.geometry["perspective_vertical"] == 45.0
    assert recipe_target.geometry["perspective_corners"] == doc.geometry["perspective_corners"]
    assert editor_engine.photo_manager.content_hash(path) == source_hash

    opened = EditorWindow()
    assert opened.open_project_path(project)
    assert _wait_for(lambda: opened.doc is not None and opened._last_rendered is not None)
    assert opened.doc.geometry["perspective_vertical"] == 45.0

    win = _editor(path)
    win._on_perspective("perspective_vertical", 30)
    assert win._interactive_render
    state = win.doc.snapshot()
    if win._geometry_preview_mode == "perspective":
        state["geometry"]["perspective_edges"] = "transparent"
    assert state["geometry"]["perspective_edges"] == "transparent"
    win._commit_geometry("Vertical perspective")
    assert not win._interactive_render and win._geometry_preview_mode is None
    win._on_perspective("perspective_horizontal", -10)
    win._move_perspective_corner(0, .12, .08, True)
    assert win.doc.geometry["perspective_vertical"] == 30
    assert win.doc.geometry["perspective_horizontal"] == -10
    assert win.doc.geometry["perspective_corners"][0] == [.12, .08]
    win.free_perspective_btn.setChecked(True)
    assert win.view._perspective_mode and len(win.view._perspective_handles) == 4
    # Fine 20×20 geometry guide: nineteen interior lines in each direction.
    assert len(win.view._perspective_grid) == 38
    win._reset_geometry()
    assert win.doc.geometry["perspective_vertical"] == 0.0
    assert win.doc.geometry["perspective_corners"][0] == [0.0, 0.0]


def test_lens_distortion_controls_render_and_round_trip():
    path = _image("lens-distortion.jpg", (320, 240))
    doc = editor_engine.EditorDocument(path)
    neutral = doc.render()
    doc.geometry.update({
        "lens_distortion": 45.0, "lens_spherical": -20.0,
        "lens_center_x": 8.0, "lens_center_y": -6.0,
        "lens_scale": 112.0, "lens_edges": "auto_fill",
    })
    changed = doc.render()
    assert ImageChops.difference(neutral.convert("RGB"), changed.convert("RGB")).getbbox()
    assert changed.size == neutral.size

    crop_geometry = dict(doc.geometry)
    crop_geometry.update({"lens_spherical": 55.0, "lens_scale": 100.0,
                          "lens_edges": "auto_crop"})
    cropped = editor_engine.apply_lens_distortion(neutral, crop_geometry)
    assert cropped.width < neutral.width or cropped.height < neutral.height
    assert cropped.getchannel("A").getextrema() == (255, 255)

    project = os.path.join(TMP, "lens-distortion.slapper")
    doc.save_project(project)
    loaded = editor_engine.EditorDocument.load_project(project)
    for key in ("lens_distortion", "lens_spherical", "lens_center_x",
                "lens_center_y", "lens_scale", "lens_edges"):
        assert loaded.geometry[key] == doc.geometry[key]

    win = _editor(path)
    win.lens_distortion_row.set_value(30)
    win._on_lens_geometry("lens_distortion", 30)
    assert win.doc.geometry["lens_distortion"] == 30
    assert win.lens_edges.findData("auto_fill") >= 0
    assert win.lens_edges.findData("auto_crop") >= 0


def test_library_scan_and_open():
    folder = tempfile.mkdtemp(prefix="slaplib_", dir=TMP)
    sub = os.path.join(folder, "sub"); os.makedirs(sub)
    for i in range(3):
        Image.new("RGB", (200, 150), (i * 60, 100, 120)).save(
            os.path.join(folder, f"p{i}.jpg"))
    Image.new("RGB", (100, 100), (10, 10, 10)).save(os.path.join(sub, "deep.png"))
    lib = LibraryWindow()
    assert lib._restore_maximized is True
    lib.act_subfolders.setChecked(False)
    lib.load_folder(folder)
    assert _wait_for(lambda: lib.list.count() == 3)
    assert lib.act_subfolders.text() == "Subfolders: OFF"
    lib.act_subfolders.setChecked(True)
    assert _wait_for(lambda: lib.list.count() == 4)
    assert lib.act_subfolders.text() == "Subfolders: ON"
    QThreadPool.globalInstance().waitForDone(5000)
    for _ in range(20):
        APP.processEvents(); time.sleep(0.01)
    lib._open_item(lib.list.item(0))
    assert lib._editors
    assert _wait_for(lambda: lib._editors[0].doc is not None and
                     lib._editors[0]._last_rendered is not None)
    opened = len(lib._editors)
    lib._open_item(lib.list.item(0))
    assert len(lib._editors) == opened, "the same activation must not open a duplicate editor"


def test_library_serializes_raw_thumbnails_and_retries_once(monkeypatch):
    lib = LibraryWindow()
    assert lib._raw_pool.maxThreadCount() == 1
    assert lib._tiff_pool.maxThreadCount() == 1

    raw = os.path.join(TMP, "retry.ORF")
    item = QListWidgetItem()
    lib._items[raw] = item
    started = []
    monkeypatch.setattr(lib, "_start_thumbnail",
                        lambda path, attempt=0: started.append((path, attempt)))
    lib._on_thumb_failed(raw, True, 0, "temporary failure")
    assert _wait_for(lambda: started == [(raw, 1)])

    lib._on_thumb_failed(raw, True, 1, "permanent failure")
    QTest.qWait(300)
    assert started.count((raw, 1)) == 1
    assert (raw, 2) not in started


def test_library_can_navigate_above_selected_root():
    parent = tempfile.mkdtemp(prefix="slaplib_parent_", dir=TMP)
    selected = os.path.join(parent, "Everything")
    os.makedirs(selected)
    lib = LibraryWindow()
    lib.load_folder(selected)
    assert os.path.normcase(lib.tree_model.rootPath()) == os.path.normcase(parent)
    assert os.path.normcase(lib.tree_model.filePath(lib.tree.currentIndex())) == \
        os.path.normcase(selected)
    lib._go_up_folder()
    assert os.path.normcase(lib._folder) == os.path.normcase(parent)
    assert lib.tree_model.filePath(lib.tree.currentIndex())
    assert QKeySequence("Alt+Up") == lib.act_folder_up.shortcut()


def test_zoom_actual_shows_native_pixels():
    # "100%" must show the photograph's real pixels (a true focus check), not
    # an upscaled window-sized proxy. Fit stays a smaller, fast proxy.
    big = _image("big_zoom.jpg", size=(2400, 1600))
    win = _editor(big)
    win.zoom_fit()
    APP.processEvents()
    fit_w = win.view._item.pixmap().width()
    win.zoom_actual()
    assert _wait_for(lambda: win.view._item.pixmap().width() == 2400)
    actual_w = win.view._item.pixmap().width()
    assert actual_w == 2400, f"100% should be native width 2400, got {actual_w}"
    assert fit_w < 2400, f"Fit should be a smaller proxy, got {fit_w}"
    assert win._zoom_actual is True
    win.zoom_fit()
    assert win._zoom_actual is False
    # opening a fresh photo resets to fitted, never stuck at 100%
    win.zoom_actual()
    win.open_path(big)
    assert _wait_for(lambda: win.doc is not None and not win._zoom_actual)
    assert win._zoom_actual is False


def test_visible_incremental_zoom_controls_and_shortcuts():
    win = _editor(_image("zoom-controls.jpg", (800, 600)))
    win._show_toolbar_context("view")
    actions = win.context_toolbar.actions()
    assert win.act_zoom_out in actions and win.act_zoom_in in actions
    assert win.act_zoom_out.text() == "−" and win.act_zoom_in.text() == "+"
    assert QKeySequence("Ctrl+-") in win.act_zoom_out.shortcuts()
    assert QKeySequence("Ctrl++") in win.act_zoom_in.shortcuts()
    assert QKeySequence("Ctrl+=") in win.act_zoom_in.shortcuts()

    before = win.view.transform().m11()
    win.zoom_in()
    enlarged = win.view.transform().m11()
    win.zoom_out()
    restored = win.view.transform().m11()
    assert enlarged > before
    assert abs(restored - before) < .0001

    class CanvasWheelEvent:
        accepted = False
        def accept(self): self.accepted = True

    wheel = CanvasWheelEvent()
    before_wheel = win.view.transform().m11()
    win.view.wheelEvent(wheel)
    assert wheel.accepted
    assert win.view.transform().m11() == before_wheel


def test_fit_preview_refreshes_after_window_layout():
    # A file opened before show() initially sees a tiny provisional viewport.
    # Once layout settles, Fit must re-render rather than stretch that proxy.
    path = _image("layout_fit.jpg", size=(2400, 1600))
    win = EditorWindow()
    win.resize(480, 320)
    assert win.open_path(path)
    assert _wait_for(lambda: win.doc is not None and win._last_rendered is not None)
    first_width = win.view._item.pixmap().width()
    win.resize(1600, 1000)
    win.show()
    assert _wait_for(lambda: win.view._item.pixmap().width() > first_width)
    refreshed_width = win.view._item.pixmap().width()
    assert refreshed_width > first_width
    assert not win._zoom_actual and win.view._fitting
    win.close()


def test_window_state_colour_chrome_and_library_captions():
    from slapper_qt import prefs
    original_load, original_save = prefs.load, prefs.save
    stored = dict(prefs.DEFAULTS)
    stored.update({"editor_maximized": True, "library_maximized": True})
    prefs.load = lambda: dict(stored)
    prefs.save = lambda values: stored.update(values) or dict(values)
    try:
        win = EditorWindow()
        assert win._restore_maximized is True
        assert win.split_shadow_btn.objectName() == "ColourWell"
        assert win.split_mid_btn.objectName() == "ColourWell"
        assert win.split_hi_btn.objectName() == "ColourWell"
        css = theme.stylesheet()
        assert "QPushButton#ColourWell" in css
        assert f"background: {theme.CANVAS}" in css
        assert f"color: {theme.ACCENT}" in css
        assert f"border: 1px solid {theme.ACCENT}" in css

        lib = LibraryWindow()
        icon = lib.list.iconSize()
        cell = lib.list.gridSize()
        assert cell.height() >= icon.height() + 60
        assert cell.width() > icon.width()
        lib._set_thumbnail_size(220)
        assert lib.list.gridSize().height() >= 280
        lib.close()
        win.close()
    finally:
        prefs.load, prefs.save = original_load, original_save


def test_directory_preferences_survive_save_defaults():
    from slapper_qt import prefs
    for key in ("library_folder", "projects_folder", "exports_folder"):
        assert key in prefs.DEFAULTS


def test_filmstrip_lists_folder_and_opens():
    # the filmstrip shows the current folder and clicking a frame opens it
    folder = tempfile.mkdtemp(prefix="slapper_strip_", dir=TMP)
    first = os.path.join(folder, "a.jpg")
    Image.new("RGB", (120, 90), (200, 60, 60)).save(first)
    second = os.path.join(folder, "b.jpg")
    Image.new("RGB", (120, 90), (60, 200, 60)).save(second)

    win = _editor(first)
    win.act_filmstrip.setChecked(True)
    win.filmstrip.show_for(first)
    assert win.filmstrip.count() == 2
    assert win.filmstrip.isVisibleTo(win) or win._filmstrip_visible
    win.filmstrip_handle.click()
    assert not win._filmstrip_visible and "Show" in win.filmstrip_handle.text()
    win.filmstrip_handle.click()
    assert win._filmstrip_visible and "Hide" in win.filmstrip_handle.text()
    # Filmstrip owns a deliberately small private pool so a huge shoot cannot
    # starve unrelated application work. Do not wait on the global pool here.
    win.filmstrip._pool.waitForDone(5000)
    for _ in range(20):
        APP.processEvents(); time.sleep(0.01)
    # activating the other frame opens it (clean doc → no discard dialog)
    win.filmstrip._activate(win.filmstrip._items[os.path.abspath(second)])
    assert _wait_for(lambda: win.doc is not None and
                     os.path.abspath(win.doc.source_path) == os.path.abspath(second))
    assert os.path.abspath(win.doc.source_path) == os.path.abspath(second)


def test_filmstrip_queues_thumbnails_when_scrolled():
    folder = tempfile.mkdtemp(prefix="slapper_strip_scroll_", dir=TMP)
    paths = []
    for index in range(60):
        path = os.path.join(folder, f"{index:03d}.jpg")
        Image.new("RGB", (40, 30), (index, 80, 120)).save(path)
        paths.append(os.path.abspath(path))
    win = _editor(paths[0])
    strip = win.filmstrip
    strip.show_for(paths[0])
    assert paths[-1] not in strip._queued
    strip.horizontalScrollBar().setValue(strip.horizontalScrollBar().maximum())
    QTest.qWait(100)
    APP.processEvents()
    assert paths[-1] in strip._queued
    strip._pool.waitForDone(5000)


def test_mask_brush_and_type_switch():
    from PySide6.QtCore import QPoint
    win = _editor(_image("brushmask.jpg", (400, 300)))
    lp = win.layers_panel
    lp._add_adjustment()
    layer = lp._selected_layer()
    # Brush type seeds a paintable canvas from the photo
    win._select_mask_type("brush")
    assert win.mask_stack.currentIndex() == 2
    assert win.mask_brush.has_mask()
    # paint a Hide stroke and store it on the layer
    win.mask_brush.set_paint_white(False)
    win.mask_brush._paint_at(QPoint(20, 20))
    win._store_brush_mask()
    assert layer.get("mask")
    assert win.doc.render((200, 200))     # still renders with a brush mask
    # switching type swaps to only that type's controls
    win._select_mask_type("radial")
    assert win.mask_stack.currentIndex() == 0
    win._select_mask_type("linear")
    assert win.mask_stack.currentIndex() == 1


def test_brush_palette_bucket_and_shortcuts():
    win = _editor(_image("brush-palette.jpg", (400, 300)))
    layer = win.doc.add_adjustment_layer("Masked")
    win.set_target(layer["id"])
    win._select_mask_type("brush")
    win._set_brush_preset(16, 95)
    assert win.brush_size.slider.value() == 16
    assert win.brush_hardness.slider.value() == 95
    win.brush_opacity.slider.setValue(45)
    win.brush_flow.slider.setValue(35)
    assert win.mask_brush._opacity == 45 and win.mask_brush._flow == 35
    win.mask_brush.fill(False)
    assert max(win.mask_brush.mask_pil((80, 60)).getextrema()) == 0
    win.mask_brush.fill(True)
    assert min(win.mask_brush.mask_pil((80, 60)).getextrema()) == 255
    old_size = win.brush_size.slider.value()
    win._mask_key("larger")
    assert win.brush_size.slider.value() > old_size
    win._mask_key("invert")
    assert win.mask_invert.isChecked()


def test_mask_can_be_painted_on_full_photo_canvas():
    win = _editor(_image("canvas-mask.jpg", (600, 400)))
    layer = win.doc.add_adjustment_layer("Canvas mask")
    win.set_target(layer["id"])
    win._select_mask_type("brush")
    win.paint_on_photo.setChecked(True)
    assert win.view._mask_paint_mode
    # The photograph shows the real layer composite; mask state lives in the
    # layer thumbnail rather than as a detached red overlay.
    assert layer.get("mask")
    assert layer["id"] in win.layers_panel._mask_thumbnails
    win._paint_canvas_mask(.5, .5, False)
    win._paint_canvas_mask(.55, .5, True)
    stored = editor_engine._mask_from_text(layer["mask"])
    assert stored.getpixel((stored.width // 2, stored.height // 2)) < 255
    assert layer["mask_kind"] == "brush"


def test_slider_drag_never_blocks_on_document_render():
    win = _editor(_image("smooth-slider.jpg", (1800, 1200)))
    win._render_timer.stop()
    row = win.rows["highlights"]
    calls = []
    original_render = win.doc.render
    win.doc.render = lambda *a, **k: (calls.append((a, k)) or original_render(*a, **k))
    row.slider.setSliderDown(True)
    win._on_adjust("highlights", -42)
    assert win._render_timer.isActive()
    win._render_timer.stop()
    win._dispatch_render()
    # Dispatch snapshots the document and returns; the live UI document is not
    # rendered synchronously by the pointer event path.
    assert calls == []
    row.slider.setSliderDown(False)


def test_before_after_divider():
    img = _image("compare.jpg", size=(600, 400))
    win = _editor(img)
    win.act_compare.setChecked(True)     # enter Before/After
    assert _wait_for(lambda: win.view._compare is True)
    assert win.view._compare is True
    width = win.view._item.pixmap().width()
    assert width > 0
    # moving the split recomposites the same frame (no engine re-render needed)
    win.view._divider = 0.25
    win.view._compose_compare()
    APP.processEvents()
    assert win.view._item.pixmap().width() == width
    win.act_compare.setChecked(False)    # leave Before/After
    assert win.view._compare is False


def test_library_sort_search_info_and_folders():
    from slapper_qt.library_window import LibraryWindow
    folder = tempfile.mkdtemp(prefix="slapper_lib_", dir=TMP)
    for name, colour in (("apple.jpg", (200, 30, 30)),
                         ("banana.jpg", (220, 200, 40)),
                         ("cherry.jpg", (150, 20, 40))):
        Image.new("RGB", (300, 200), colour).save(os.path.join(folder, name))

    lib = LibraryWindow()
    # The tree must never enumerate the Windows drive root. Disconnected mapped
    # drives and cloud providers can block the shell and freeze the whole app.
    assert lib.tree_model.rootPath() not in ("", QDir.rootPath())
    lib.load_folder(folder)
    assert _wait_for(lambda: lib.list.count() == 3)
    QThreadPool.globalInstance().waitForDone(5000)
    for _ in range(20):
        APP.processEvents(); time.sleep(0.01)

    # search filters the grid by filename
    lib.search.setText("ban")
    visible = [p for p, it in lib._items.items() if not it.isHidden()]
    assert len(visible) == 1 and os.path.basename(visible[0]) == "banana.jpg"
    lib.search.setText("")

    # sort by date re-orders without re-decoding (icons cached)
    lib._icons_before = dict(lib._icons)
    lib.sort_combo.setCurrentIndex(lib.sort_combo.findData("date_new"))
    assert lib._sort == "date_new"
    assert lib.list.count() == 3   # still all present, just reordered

    # clicking an item reports its dimensions + size in the status bar
    first = lib.list.item(0)
    lib._show_info(first)
    message = lib.status.currentMessage()
    assert "×" in message and ("KB" in message or "MB" in message or "B" in message)

    # the folder tree slides out (hidden) and back (isHidden reflects the
    # explicit toggle even when the window itself isn't shown, as offscreen)
    lib.act_folders.setChecked(False)
    assert lib.tree.isHidden() is True
    lib.act_folders.setChecked(True)
    assert lib.tree.isHidden() is False


def test_library_file_organizer_and_resizable_folders():
    source = tempfile.mkdtemp(prefix="slapper_organize_src_", dir=TMP)
    destination = tempfile.mkdtemp(prefix="slapper_organize_dst_", dir=TMP)
    first = os.path.join(source, "first.jpg")
    second = os.path.join(source, "second.jpg")
    Image.new("RGB", (80, 60), (200, 10, 20)).save(first)
    Image.new("RGB", (80, 60), (20, 200, 10)).save(second)

    copied, errors = _transfer_photo_files([first], destination, copy_files=True)
    assert len(copied) == 1 and not errors
    assert os.path.exists(first) and os.path.exists(copied[0])
    # Existing files are protected; organization never silently overwrites.
    copied_again, errors = _transfer_photo_files([first], destination, copy_files=True)
    assert not copied_again and errors and os.path.exists(copied[0])

    moved, errors = _transfer_photo_files([second], destination, copy_files=False)
    assert len(moved) == 1 and not errors
    assert not os.path.exists(second) and os.path.exists(moved[0])

    lib = LibraryWindow()
    assert lib.list.dragEnabled()
    assert lib.tree.acceptDrops()
    lib.folder_size_slider.setValue(15)
    assert lib.tree.font().pointSize() == 15
    lib.split.setSizes([340, 840])
    assert lib.split.sizes()[0] >= 300


def test_qt_catalog_ratings_tags_favorites_and_albums():
    from slapper_qt.catalog import Catalog
    directory = tempfile.mkdtemp(prefix="slapper_catalog_", dir=TMP)
    first = os.path.join(directory, "cat.jpg")
    second = os.path.join(directory, "dog.jpg")
    Image.new("RGB", (60, 40), "orange").save(first)
    Image.new("RGB", (60, 40), "brown").save(second)
    catalog = Catalog(directory)
    catalog.set_details(
        [first], favorite=True, rating=5, add_tags="cats, home")
    assert catalog.details(first) == {
        "favorite": True, "rating": 5, "tags": "cats, home"}
    catalog.set_details([first, second], add_tags="family")
    assert "family" in catalog.details(first)["tags"]
    assert catalog.details(second)["tags"] == "family"
    catalog.add_to_album("Pets", [first, second, first])
    assert catalog.albums["Pets"] == [first, second]
    catalog.register_folder(directory)
    catalog.update_index([first, second])
    assert set(catalog.all_paths()) == {first, second}
    renamed = os.path.join(directory, "renamed.jpg")
    os.rename(first, renamed)
    catalog.move_path(first, renamed)
    assert catalog.details(renamed)["rating"] == 5
    assert renamed in catalog.albums["Pets"] and first not in catalog.albums["Pets"]
    catalog.record_operation("rename", [(first, renamed)])
    undone = catalog.undo_last_move()
    assert undone and os.path.isfile(first) and not os.path.exists(renamed)

    lib = LibraryWindow()
    for action in (lib.act_import, lib.act_restore_trash,
                   lib.act_rotate_left, lib.act_find_duplicates):
        assert action is not None
    assert lib.catalog_dock.windowTitle() == "PHOTO INFO"


def test_main_window_titles_do_not_repeat_the_application_name():
    path = _image("one-clean-title.jpg", (200, 120))
    win = _editor(path)
    assert win.windowTitle() == "one-clean-title.jpg"
    assert "SNAP SLAPPER" not in win.windowTitle()
    from slapper_qt.library_window import LibraryWindow
    library = LibraryWindow()
    assert not library.windowTitle().startswith("SNAP SLAPPER")


def test_safe_import_and_transactional_batch_rename():
    from slapper_qt.organizer_ops import import_photos, batch_rename
    source = tempfile.mkdtemp(prefix="slapper_import_src_", dir=TMP)
    destination = tempfile.mkdtemp(prefix="slapper_import_dst_", dir=TMP)
    paths = []
    for number, colour in enumerate(("red", "blue"), 1):
        path = os.path.join(source, f"camera_{number}.jpg")
        Image.new("RGB", (70, 50), colour).save(path)
        paths.append(path)
    outputs, skipped = import_photos(paths, destination, date_folders=False)
    assert len(outputs) == 2 and not skipped
    outputs_again, skipped = import_photos(paths, destination, date_folders=False)
    assert not outputs_again and len(skipped) == 2
    changes = batch_rename(outputs, "holiday_{n}")
    assert [os.path.basename(target) for _source, target in changes] == [
        "holiday_1.jpg", "holiday_2.jpg"]
    assert all(os.path.isfile(target) for _source, target in changes)
    try:
        batch_rename([target for _source, target in changes], "same")
        assert False, "duplicate batch targets must be rejected"
    except FileExistsError:
        pass


def test_vignette_feather_and_grain_darken():
    base = Image.new("RGB", (120, 90), (128, 128, 128))
    # feather changes the vignette edge softness → a different result
    soft = editor_engine.apply_adjustments(base, {"vignette": -60, "vignette_feather": 95})
    hard = editor_engine.apply_adjustments(base, {"vignette": -60, "vignette_feather": 3})
    assert list(soft.getdata()) != list(hard.getdata())
    default = editor_engine.apply_adjustments(base, {"vignette": -60})
    assert default.getpixel((60, 45)) == (128, 128, 128)
    assert default.getpixel((0, 0))[0] < 70
    tight = editor_engine.apply_adjustments(
        base, {"vignette": -60, "vignette_size": 15, "vignette_feather": 50})
    wide = editor_engine.apply_adjustments(
        base, {"vignette": -60, "vignette_size": 95, "vignette_feather": 50})
    assert tight.getpixel((20, 45))[0] < wide.getpixel((20, 45))[0]
    # darken-only grain never brightens the photo (soft-light grain can)
    darkened = editor_engine.apply_adjustments(base, {"grain": 80, "grain_darken": True})
    mean = sum(sum(p) for p in darkened.getdata()) / (120 * 90 * 3)
    assert mean <= 129, f"darken-only grain should not brighten, mean={mean}"


def test_split_tone():
    base = Image.new("RGB", (80, 60), (128, 128, 128))
    off = editor_engine.apply_adjustments(base, {})
    warm = editor_engine.apply_adjustments(
        base, {"split_highlight": [255, 180, 80], "split_highlight_amount": 80})
    assert list(off.getdata()) != list(warm.getdata())    # a tone shifts colour
    zero = editor_engine.apply_adjustments(
        base, {"split_shadow": [0, 0, 255], "split_shadow_amount": 0})
    assert list(zero.getdata()) == list(off.getdata())     # amount 0 == off
    # the UI wires the amount slider + colour swatch without error
    win = _editor(_image("split.jpg", (200, 150)))
    assert "split_shadow_amount" in win.rows and "split_highlight_amount" in win.rows
    win.active_adjustments()["split_highlight"] = [255, 0, 0]
    win._update_split_swatches()


def test_photo_filter():
    from PIL import ImageStat
    base = Image.new("RGB", (80, 60), (128, 128, 128))
    off = editor_engine.apply_adjustments(base, {})
    # amount 0 == off (backward compatible)
    zero = editor_engine.apply_adjustments(
        base, {"photo_filter_color": [236, 138, 0], "photo_filter_density": 0})
    assert list(zero.getdata()) == list(off.getdata())
    # a warming filter shifts colour
    warm = editor_engine.apply_adjustments(
        base, {"photo_filter_color": [236, 138, 0], "photo_filter_density": 40})
    assert list(warm.getdata()) != list(off.getdata())
    # preserve-brightness keeps luma ~unchanged; without it, luma drifts
    keep = editor_engine.apply_adjustments(
        base, {"photo_filter_color": [0, 0, 255], "photo_filter_density": 60,
               "photo_filter_preserve_lum": True})
    drop = editor_engine.apply_adjustments(
        base, {"photo_filter_color": [0, 0, 255], "photo_filter_density": 60,
               "photo_filter_preserve_lum": False})
    base_luma = ImageStat.Stat(off.convert("L")).mean[0]
    assert abs(ImageStat.Stat(keep.convert("L")).mean[0] - base_luma) < 6
    assert ImageStat.Stat(drop.convert("L")).mean[0] < base_luma - 6
    # the preset table carries the standard set + faux infrared
    labels = [p[0] for p in editor_engine.PHOTO_FILTER_PRESETS]
    for want in ("Warming Filter (85)", "Cooling Filter (80)", "Sepia",
                 "Underwater", "Faux IR — R72 Deep Red"):
        assert want in labels, want
    # UI: choosing a preset writes colour + density onto the active target
    win = _editor(_image("filter.jpg", (200, 150)))
    assert "photo_filter_density" in win.rows
    idx = [win.photo_filter_combo.itemText(i)
           for i in range(win.photo_filter_combo.count())].index("Sepia")
    win.photo_filter_combo.setCurrentIndex(idx)
    win._on_photo_filter_preset(idx)
    tgt = win.active_adjustments()
    assert tgt["photo_filter_color"] == [172, 122, 51]
    assert tgt["photo_filter_density"] == 25.0
    win._update_photo_filter_swatch()          # no error
    win._sync_photo_filter_combo(tgt)          # round-trips back to a named preset
    assert win.photo_filter_combo.currentText() == "Sepia"


def test_colour_engine_additions():
    base = Image.new("RGB", (60, 48), (120, 150, 90))
    ref = list(editor_engine.apply_adjustments(base, {}).getdata())
    for adj in ({"curve_blue": [[0, 40], [255, 255]]},      # per-channel curve
                {"col_sat_green": -100},                     # HSL saturation
                {"col_lum_red": 80},                         # HSL luminance
                {"split_midtone": [255, 0, 0], "split_midtone_amount": 80},
                {"glow_amount": 80}):                        # placed glow
        assert list(editor_engine.apply_adjustments(base, adj).getdata()) != ref
    # every new control is wired into the rail
    win = _editor(_image("colour.jpg", (200, 150)))
    for key in ("col_sat_red", "col_lum_blue", "glow_amount", "glow_x",
                "split_midtone_amount"):
        assert key in win.rows, key
    # the curve editor stores a per-channel curve onto the target
    win._on_curve_changed("curve_red", [[0, 0], [128, 180], [255, 255]])
    assert win.active_adjustments()["curve_red"] == [[0, 0], [128, 180], [255, 255]]
    win.curve_editor.set_curves(win.active_adjustments())   # loads back with no error


def test_deconvolve_pure_pil():
    from PIL import ImageDraw, ImageFilter, ImageChops, ImageStat
    def edge(im):
        hp = ImageChops.difference(im, im.filter(ImageFilter.GaussianBlur(1.2)))
        return ImageStat.Stat(hp).stddev[0]
    img = Image.new("RGB", (120, 90), (40, 44, 54))
    d = ImageDraw.Draw(img)
    d.rectangle([15, 15, 55, 75], fill=(210, 210, 215))
    d.line([80, 8, 80, 82], fill=(235, 235, 240), width=1)
    blur = img.filter(ImageFilter.GaussianBlur(2.0))
    # lens deconvolution recovers edge detail (Richardson-Lucy, no numpy/scipy)
    rec = editor_engine.deconvolve(blur, kind="lens", radius=2.0, iterations=10)
    assert rec.mode == "RGB" and rec.size == img.size
    assert edge(rec) > edge(blur) * 1.3
    # motion deconvolution runs and changes the image
    mo = editor_engine.deconvolve(blur, kind="motion", length=9, angle=0, iterations=8)
    assert list(mo.getdata()) != list(blur.getdata())
    # iterations are bounded (0 -> at least 1 pass, no crash)
    editor_engine.deconvolve(blur, kind="lens", radius=1.5, iterations=0)


def test_smart_sharpen():
    from PIL import ImageDraw
    img = Image.new("RGB", (120, 90), (128, 128, 128))
    d = ImageDraw.Draw(img)
    d.rectangle([10, 10, 60, 80], fill=(60, 60, 60))
    d.line([70, 5, 70, 85], fill=(230, 230, 230), width=1)
    base = list(editor_engine.apply_adjustments(img, {}).getdata())
    g = list(editor_engine.apply_adjustments(
        img, {"sharpen": 60, "sharpen_mode": "gaussian"}).getdata())
    l = list(editor_engine.apply_adjustments(
        img, {"sharpen": 60, "sharpen_mode": "lens"}).getdata())
    assert g != base and l != base            # both sharpen
    assert l != g                             # the two edge models differ
    # reduce noise and radius each change the result
    assert list(editor_engine.apply_adjustments(
        img, {"sharpen": 60, "sharpen_mode": "gaussian",
              "sharpen_reduce_noise": 80}).getdata()) != g
    assert list(editor_engine.apply_adjustments(
        img, {"sharpen": 60, "sharpen_radius": 3.0}).getdata()) != l
    # amount 0 stays neutral (backward compatible)
    assert list(editor_engine.apply_adjustments(img, {"sharpen": 0}).getdata()) == base
    # UI: the detail controls are wired onto the active target
    win = _editor(_image("sharp.jpg", (200, 150)))
    assert "sharpen_radius" in win.rows and "sharpen_reduce_noise" in win.rows
    idx = [win.sharpen_mode_combo.itemData(i)
           for i in range(win.sharpen_mode_combo.count())].index("gaussian")
    win.sharpen_mode_combo.setCurrentIndex(idx)
    win._on_sharpen_mode(idx)
    assert win.active_adjustments()["sharpen_mode"] == "gaussian"


def test_editable_filter_layers_and_project_roundtrip():
    from PIL import ImageChops
    import slapper_filters
    path = _image("filter_layers.jpg", (180, 120), (90, 125, 165))
    for kind in slapper_filters.FILTER_DEFAULTS:
        doc = editor_engine.EditorDocument(path)
        original = doc.render()
        layer = doc.add_filter_layer(kind)
        filtered = doc.render()
        if kind not in {"gaussian_blur", "motion_blur", "radial_blur"}:
            # A perfectly flat test image correctly remains flat when blurred.
            assert ImageChops.difference(original, filtered).getbbox(), kind
        # Amount zero is an exact visual identity.
        layer["settings"]["amount"] = 0
        assert ImageChops.difference(original, doc.render()).getbbox() is None
        layer["settings"]["amount"] = 50
        first = doc.render(); second = doc.render()
        assert ImageChops.difference(first, second).getbbox() is None, kind

    doc = editor_engine.EditorDocument(path)
    layer = doc.add_filter_layer("orton")
    layer["settings"]["radius"] = 23
    project = os.path.join(TMP, "filters.slapper")
    doc.save_project(project)
    loaded = editor_engine.EditorDocument.load_project(project)
    assert loaded.layers[0]["type"] == "filter"
    assert loaded.layers[0]["settings"]["radius"] == 23
    assert ImageChops.difference(doc.render(), loaded.render()).getbbox() is None
    recipe = doc.recipe()
    target = editor_engine.EditorDocument(path)
    target.apply_recipe(recipe)
    assert target.layers[0]["type"] == "filter"

    # Light leak exposes its colour/seed controls and moves directly on canvas.
    win = _editor(path)
    leak = win.doc.add_filter_layer("light_leak")
    win.set_target(leak["id"])
    assert win.view._layer_move_mode
    old_position = leak["settings"]["position"]
    win._move_active_layer(0, .1, False)
    win._move_active_layer(0, 0, True)
    assert leak["settings"]["position"] == old_position + 10
    warm = slapper_filters.apply_filter(original, "light_leak", {"warmth": 100})
    cool = slapper_filters.apply_filter(original, "light_leak", {"warmth": -100})
    assert ImageChops.difference(warm, cool).getbbox()

    source_hash = editor_engine.photo_manager.content_hash(path)
    batch_dir = os.path.join(TMP, "filter-batch")
    outputs = editor_engine.batch_apply([path], recipe, batch_dir)
    assert len(outputs) == 1 and os.path.isfile(outputs[0])
    assert editor_engine.photo_manager.content_hash(path) == source_hash


def test_blur_filter_layers():
    from PIL import ImageChops, ImageDraw
    import slapper_filters
    image = Image.new("RGB", (180, 120), (18, 22, 28))
    draw = ImageDraw.Draw(image)
    draw.rectangle((24, 25, 72, 94), fill=(245, 220, 40))
    draw.line((90, 8, 160, 108), fill=(30, 220, 245), width=5)
    gaussian = slapper_filters.apply_filter(
        image, "gaussian_blur", {"amount": 100, "radius": 10})
    motion = slapper_filters.apply_filter(
        image, "motion_blur", {"amount": 100, "length": 30, "angle": 35})
    spin = slapper_filters.apply_filter(
        image, "radial_blur", {"amount": 100, "strength": 24, "mode": "spin"})
    zoom = slapper_filters.apply_filter(
        image, "radial_blur", {"amount": 100, "strength": 24, "mode": "zoom"})
    for result in (gaussian, motion, spin, zoom):
        assert ImageChops.difference(image, result).getbbox()
        assert result.size == image.size
    assert ImageChops.difference(spin, zoom).getbbox()
    # Amount zero is a non-destructive identity for every blur.
    for kind in ("gaussian_blur", "motion_blur", "radial_blur"):
        off = slapper_filters.apply_filter(image, kind, {"amount": 0})
        assert ImageChops.difference(image, off).getbbox() is None
    from slapper_qt.filters_dialog import RANGES
    assert all(kind in slapper_filters.FILTER_NAMES for kind in
               ("gaussian_blur", "motion_blur", "radial_blur"))
    assert "angle" in RANGES and "center_x" in RANGES and "center_y" in RANGES
    from slapper_qt.filters_dialog import FiltersDialog
    win = _editor(_image("filter-cleanup.jpg", (220, 160)))
    gallery = FiltersDialog(win)
    buttons = [button.text() for button in gallery.findChildren(QPushButton)]
    for label in ("Gaussian Blur", "Motion Blur", "Radial Blur"):
        assert label in buttons


def test_svg_watermark_is_refused_before_qt_parses_it():
    base = _image("svg-base.png", (320, 200), (20, 30, 40))
    svg = os.path.join(TMP, "watermark.svg")
    with open(svg, "w", encoding="utf-8") as handle:
        handle.write('''<svg xmlns="http://www.w3.org/2000/svg" width="240" height="80" viewBox="0 0 240 80">
        <rect width="240" height="80" fill="none"/><text x="12" y="55" font-size="42"
        font-family="sans-serif" fill="white" fill-opacity="0.75">SNAPSMACK</text></svg>''')
    with pytest.raises(ValueError, match="disabled for security"):
        editor_engine._open_layer_image(svg, (640, 240))


def test_keyboard_shortcuts_and_help_topics():
    from slapper_qt.help_dialog import TOPICS
    win = _editor(_image("keys.jpg", (160, 120)))
    # every mapped action carries its shortcut, and none of them collide
    seqs = []
    for action, _seq in win._shortcuts:
        s = action.shortcut().toString()
        assert s, f"missing shortcut on {action.text()}"
        seqs.append(s)
    assert len(seqs) == len(set(seqs)), "duplicate shortcuts: " + str(seqs)
    assert win.act_fit.shortcut().toString().lower().endswith("0")
    assert win.act_full.shortcut().toString().lower().endswith("1")
    assert win.act_lewks.shortcut().toString().lower().endswith("k")
    # tooltips now advertise the shortcut
    assert "Ctrl" in win.act_lewks.toolTip()
    # help gained the new topics
    titles = [t for t, _ in TOPICS]
    for want in ("Photo Filter", "Keyboard",
                 "Tone curve, split tone, colour mix, and glow"):
        assert want in titles, want
    assert "glass-box" in dict(TOPICS)["LEWKS"].lower()


def test_panomerge_command_and_library_action():
    from slapper_qt.panomerge import XpanoEngine, build_command
    one = _image("pano-01.jpg", (160, 120), (90, 110, 140))
    two = _image("pano-02.jpg", (160, 120), (100, 120, 150))
    output = os.path.join(TMP, "merged panorama.tif")
    fake = os.path.join(TMP, "Xpano.exe")
    with open(fake, "wb") as handle:
        handle.write(b"fake")
    engine = XpanoEngine("XPANO", (fake,))
    command = build_command(engine, [one, two], output)
    assert command == [fake, os.path.abspath(one), os.path.abspath(two),
                       f"--output={os.path.abspath(output)}"]
    try:
        build_command(engine, [one], output)
        assert False, "one photograph must not be accepted"
    except ValueError:
        pass
    library = LibraryWindow()
    assert library.act_panomerge.text() == "PANOMERGE…"
    assert "XPANO" in library.act_panomerge.toolTip()


def test_lewk_again_is_integrated_and_rejects_unsafe_recipe_content():
    import json
    import lewk_again
    win = _editor(_image("lewk-again.jpg", (160, 120)))
    assert win.act_lewk_again.text() == "LEWK AGAIN…"
    assert win.act_lewk_again in win._toolbar_contexts["looks"]
    safe = lewk_again.validate_response(json.dumps({
        "name": "WINTER DOCUMENTARY",
        "description": "Cool and restrained.",
        "adjustments": {"temperature": -12, "vibrance": -8, "shadows": 18},
        "filters": [{"type": "film_grain", "settings": {"amount": 12}}],
        "explanation": ["Cools colour without flattening skin."],
    }), "TEST", "test-model", "cool winter")
    assert len(safe["layers"]) == 2
    assert safe["layers"][0]["adjustments"]["temperature"] == -12
    win.apply_generated_lewk(safe)
    assert win.doc.layers[-1]["filter_type"] == "film_grain"
    for payload in (
        {"adjustments": {"run_script": "oops"}},
        {"adjustments": {}, "filters": [{"type": "shell", "settings": {}}]},
    ):
        try:
            lewk_again.validate_response(json.dumps(payload))
            assert False, "unsafe LEWK content must be rejected"
        except ValueError:
            pass


def main():
    tests = [v for k, v in sorted(globals().items()) if k.startswith("test_")]
    for test in tests:
        test()
        print(f"  ok  {test.__name__}")
    print(f"\nSNAP SLAPPER Qt: {len(tests)} tests passed")


if __name__ == "__main__":
    main()

# ===== SNAPSMACK EOF =====
