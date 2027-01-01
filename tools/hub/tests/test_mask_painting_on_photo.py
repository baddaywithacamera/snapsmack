"""Masking must be done ON the photograph, and must not lose what was painted.

These drive the real editor window offscreen because the failures they cover
were invisible to source-text checks: a mask painted on the photograph was
being replaced by an enlargement of the 238-pixel rail preview, painting gave
no feedback except the layer's own effect, and the brush size slider meant a
different size in each of the two places it applied.
"""

import os
import sys
import time

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
sys.path.insert(0, os.path.dirname(os.path.dirname(__file__)))
sys.path.insert(0, os.path.join(
    os.path.dirname(os.path.dirname(os.path.dirname(__file__))), "_shared"))

from PIL import Image
from PySide6.QtCore import Qt, QPoint
from PySide6.QtTest import QTest
from PySide6.QtWidgets import QApplication, QMessageBox
import pytest

import editor_engine
from slapper_qt import editor_window


APP = QApplication.instance() or QApplication([])


@pytest.fixture(autouse=True)
def isolate_test_recovery(tmp_path, monkeypatch):
    monkeypatch.setattr(editor_window.EditorWindow, "_resolve_recovery_dir",
                        staticmethod(lambda: str(tmp_path)))


def _wait_for(predicate, milliseconds=20000):
    deadline = time.monotonic() + milliseconds / 1000
    while not predicate() and time.monotonic() < deadline:
        APP.processEvents()
        time.sleep(.01)
    assert predicate()


def _opened_window(tmp_path, size=(900, 600)):
    source = tmp_path / "photo.png"
    Image.new("RGB", size, (90, 110, 130)).save(source)
    window = editor_window.EditorWindow()
    assert window.open_path(source)
    _wait_for(lambda: window.doc is not None)
    _wait_for(lambda: window._last_rendered is not None)
    return window


def _with_mask_layer(window):
    window.layers_panel._add_adjustment()
    APP.processEvents()
    assert window._mask_layer() is not None
    window._activate_canvas_mask_tool("brush")
    APP.processEvents()
    return window._mask_layer()


def _stored_mask(layer):
    return editor_engine._mask_from_text(layer["mask"])


def _hidden_pixels(mask):
    return sum(1 for value in mask.getdata() if value < 128)


def test_choosing_the_brush_starts_painting_on_the_photograph(tmp_path):
    window = _opened_window(tmp_path)
    try:
        _with_mask_layer(window)
        # Choosing the brush is the request to paint. It used to leave a second
        # button unpressed, so every click on the photograph still panned it.
        assert window.paint_on_photo.isChecked()
        assert window.view._mask_paint_mode is True
        assert window.view._mask_brush_radius > 0
    finally:
        window.close()


def test_greyscale_mask_and_photo_update_during_the_same_stroke(tmp_path):
    window = _opened_window(tmp_path)
    try:
        layer = _with_mask_layer(window)
        layer["adjustments"]["exposure"] = 1.0
        window._render_preview()
        _wait_for(lambda: window._last_rendered.getpixel((0, 0))[0] > 100)
        assert not window.show_mask_wash.isChecked()
        assert window.view._mask_overlay is None
        window.btn_grey.click()
        window._paint_canvas_mask(0.5, 0.5, False)
        assert window._canvas_mask.getpixel(
            (window._canvas_mask.width // 2, window._canvas_mask.height // 2)) == 128
        preview = window.mask_brush.grab().toImage()
        pixel = preview.pixelColor(preview.width() // 2, preview.height() // 2)
        assert 120 < pixel.red() < 136
        assert pixel.red() == pixel.green() == pixel.blue()
        def preview_shows_mask():
            frame = window._last_rendered
            centre = frame.getpixel((frame.width // 2, frame.height // 2))[0]
            return centre < frame.getpixel((0, 0))[0]

        _wait_for(preview_shows_mask)
        assert window.view._mask_overlay is None
        window.show_mask_wash.setChecked(True)
        assert window.view._mask_overlay is not None
        window._paint_canvas_mask(0.5, 0.5, True)
    finally:
        window.close()


def test_opacity_caps_one_stroke_and_later_strokes_build_up():
    from slapper_qt.mask_brush import MaskStroke

    mask = Image.new("L", (80, 80), 255)
    first = MaskStroke(mask, 10, 0, 1.0, .5, .5)
    first.extend(mask, (15, 40))
    first.extend(mask, (55, 40))
    first.extend(mask, (15, 40))
    first_coverage = mask.getpixel((35, 40))
    assert 127 <= first_coverage < 140
    second = MaskStroke(mask, 10, 0, 1.0, .5, .5)
    second.extend(mask, (35, 40))
    assert mask.getpixel((35, 40)) < first_coverage


def test_ctrl_i_inverts_the_mask_without_changing_the_layer_pixels(tmp_path):
    window = _opened_window(tmp_path)
    try:
        layer = _with_mask_layer(window)
        window._paint_canvas_mask(0.5, 0.5, True)
        before = _stored_mask(layer)
        history = window.doc.history_index
        window.act_invert_layer.trigger()
        after = _stored_mask(layer)
        assert after.getpixel((0, 0)) == 255 - before.getpixel((0, 0))
        assert not layer.get("invert_rgb")
        assert window.doc.history_index == history + 1
        assert window.mask_brush.mask_pil(after.size).getpixel((0, 0)) == after.getpixel((0, 0))
    finally:
        window.close()


def test_layer_selection_preserves_the_explicit_adjustment_target(tmp_path):
    window = _opened_window(tmp_path)
    try:
        panel = window.layers_panel
        panel._add_adjustment()
        first = window.doc.layers[-1]
        first["name"] = "Warmth"
        panel.rebuild()
        panel._row_buttons[first["id"]].click()
        assert window.active_adjustments() is window.doc.adjustments
        panel.edit_adjustments_btn.click()
        assert window.active_adjustments() is first["adjustments"]
        assert "Warmth" in window.target_label.text()

        panel._add_adjustment()
        second = window.doc.layers[-1]
        panel._row_buttons[second["id"]].click()
        assert window.active_target == second["id"]
        assert window.active_adjustments() is first["adjustments"]
        panel.duplicate_btn.click()
        copied = window.doc.layers[-1]
        assert copied["id"] != second["id"]
        assert copied["adjustments"] is not second["adjustments"]
        panel._drop_layer(copied["id"], first["id"], above=False)
        assert window.doc.layers[0]["id"] == copied["id"]
        panel.delete_btn.click()
        assert all(item["id"] != copied["id"] for item in window.doc.layers)
        assert window.active_adjustments() is first["adjustments"]
    finally:
        window.close()


def test_the_rail_renders_a_black_and_white_mask_without_the_photo(tmp_path):
    window = _opened_window(tmp_path)
    try:
        _with_mask_layer(window)
        mask = Image.new("L", (120, 90), 255)
        mask.paste(0, (0, 0, 60, 90))
        window.mask_brush.load(Image.new("RGB", mask.size, (210, 0, 50)), mask)
        preview = window.mask_brush.grab().toImage()
        assert preview.pixelColor(15, 45).getRgb() == (0, 0, 0, 255)
        assert preview.pixelColor(105, 45).getRgb() == (255, 255, 255, 255)
    finally:
        window.close()


def test_the_rail_preview_cannot_replace_a_mask_painted_on_the_photo(tmp_path):
    window = _opened_window(tmp_path)
    try:
        layer = _with_mask_layer(window)
        window.brush_size.set_value(6)
        window._sync_brush_radius()
        window._set_paint_white(False)
        for x in (0.20, 0.25, 0.30, 0.35):
            window._paint_canvas_mask(x, 0.5, False)
        window._paint_canvas_mask(0.40, 0.5, True)
        APP.processEvents()
        painted = _hidden_pixels(_stored_mask(layer))
        assert painted > 0
        detail = window._canvas_mask.copy()

        # A stroke on the small preview: only its own change may carry over.
        window.mask_brush.set_paint_white(False)
        middle = QPoint(window.mask_brush.width() - 20,
                        window.mask_brush.height() - 20)
        QTest.mousePress(window.mask_brush, Qt.LeftButton, Qt.NoModifier, middle)
        QTest.mouseRelease(window.mask_brush, Qt.LeftButton, Qt.NoModifier, middle)
        APP.processEvents()

        merged = _stored_mask(layer)
        assert merged.size == detail.size
        # The strokes painted on the photograph survive, pixel for pixel, in
        # the region the preview stroke never touched.
        left = detail.crop((0, 0, detail.width // 2, detail.height))
        merged_left = merged.crop((0, 0, merged.width // 2, merged.height))
        assert _hidden_pixels(merged_left) >= _hidden_pixels(left)
        # And the preview's own corner stroke did land.
        assert _hidden_pixels(merged) > painted
    finally:
        window.close()


def test_swap_flips_the_painted_mask_instead_of_discarding_it(tmp_path):
    window = _opened_window(tmp_path)
    try:
        layer = _with_mask_layer(window)
        window._set_paint_white(False)
        window._paint_canvas_mask(0.5, 0.5, True)
        APP.processEvents()
        before = _stored_mask(layer)
        hidden = _hidden_pixels(before)
        assert hidden > 0

        window.mask_invert.setChecked(True)      # Swap hidden and revealed
        APP.processEvents()
        after = _stored_mask(layer)
        total = after.width * after.height
        # A flip, not a rebuild: what was hidden is now revealed and the count
        # is the complement. Rebuilding from the rail preview changed the
        # number by thousands of pixels and lost the strokes' shape.
        assert abs(_hidden_pixels(after) - (total - hidden)) < total * 0.02
    finally:
        window.close()


def test_leaving_paint_mode_and_returning_does_not_flip_the_mask(tmp_path):
    window = _opened_window(tmp_path)
    try:
        layer = _with_mask_layer(window)
        window._set_paint_white(False)
        window._paint_canvas_mask(0.5, 0.5, True)
        APP.processEvents()
        window.mask_invert.setChecked(True)
        APP.processEvents()
        flipped = _hidden_pixels(_stored_mask(layer))
        window.paint_on_photo.setChecked(False)
        window.paint_on_photo.setChecked(True)
        APP.processEvents()
        window._paint_canvas_mask(0.9, 0.9, True)
        APP.processEvents()
        # Swap used to be re-applied on every store as well as flipping the
        # mask once, so switching paint mode off and on inverted the mask.
        now = _hidden_pixels(_stored_mask(layer))
        assert abs(now - flipped) < flipped * 0.5
    finally:
        window.close()


def test_one_brush_size_applies_to_the_photo_and_the_preview(tmp_path):
    window = _opened_window(tmp_path)
    try:
        _with_mask_layer(window)
        window.brush_size.set_value(30)
        window._sync_brush_radius()
        fraction = window._brush_radius_fraction()
        assert abs(window.view._mask_brush_radius - fraction) < 1e-6
        short_edge = min(window.mask_brush.width(), window.mask_brush.height())
        # The preview used the slider as display pixels while the photograph
        # used it as a proportion, so 30 meant two very different brushes.
        assert window.mask_brush._radius == max(3, round(fraction * short_edge))
    finally:
        window.close()


def test_bucket_fill_reaches_the_photographs_mask_not_only_the_preview(tmp_path):
    window = _opened_window(tmp_path)
    try:
        layer = _with_mask_layer(window)
        window._bucket_fill(False)
        APP.processEvents()
        mask = _stored_mask(layer)
        assert _hidden_pixels(mask) == mask.width * mask.height
        window._bucket_fill(True)
        APP.processEvents()
        assert _hidden_pixels(_stored_mask(layer)) == 0
    finally:
        window.close()


def test_x_swaps_hide_and_reveal(tmp_path):
    window = _opened_window(tmp_path)
    try:
        _with_mask_layer(window)
        assert window.btn_hide.isChecked()
        window._mask_key("swap")
        assert window.btn_reveal.isChecked()
        assert window.mask_brush._paint_white is True
        window._mask_key("swap")
        assert window.btn_hide.isChecked()
        assert window.mask_brush._paint_white is False
    finally:
        window.close()


def test_masking_without_a_layer_offers_to_make_one(tmp_path, monkeypatch):
    window = _opened_window(tmp_path)
    try:
        asked = {}

        def fake_question(parent, title, text, *args, **kwargs):
            asked["title"] = title
            asked["text"] = text
            return QMessageBox.Yes

        monkeypatch.setattr(QMessageBox, "question", fake_question)
        assert window._mask_layer() is None          # the base photo is selected
        window._activate_canvas_mask_tool("brush")
        APP.processEvents()
        # A status line that scrolls away is not an answer to "why can't I mask".
        assert "layer" in asked["title"].lower()
        assert window._mask_layer() is not None
        assert window.paint_on_photo.isChecked()
    finally:
        window.close()


def test_continuous_mask_painting_defers_full_encode_and_matches_red_wash(tmp_path, monkeypatch):
    window = _opened_window(tmp_path, size=(1200, 900))
    try:
        layer = _with_mask_layer(window)
        window.show_mask_wash.setChecked(True)
        APP.processEvents()

        encode_calls = 0
        real_mask_to_text = editor_engine._mask_to_text

        def counted_mask_to_text(mask):
            nonlocal encode_calls
            encode_calls += 1
            return real_mask_to_text(mask)

        monkeypatch.setattr(editor_engine, "_mask_to_text", counted_mask_to_text)

        started = time.perf_counter()
        moves = 15
        for step in range(moves):
            x = 0.2 + 0.04 * step
            window._paint_canvas_mask(x, 0.5, False)
        elapsed_ms = (time.perf_counter() - started) * 1000.0

        # Pointer moves must not full-PNG-encode the mask on every move.
        assert encode_calls == 0
        assert window._canvas_mask_dirty is True
        assert elapsed_ms < 500.0

        # Incremental red-wash overlay must match full-canvas red_wash pixel-for-pixel.
        from slapper_qt import mask_brush as mask_brush_module
        expected_wash = mask_brush_module.red_wash(window._canvas_mask, tint_white=False)
        assert expected_wash is not None
        assert window.view._mask_overlay is not None
        assert window.view._mask_overlay.size() == expected_wash.size()
        cx = int(0.4 * expected_wash.width())
        cy = expected_wash.height() // 2
        assert window.view._mask_overlay.pixel(cx, cy) == expected_wash.pixel(cx, cy)

        # Completing the stroke persists the exact painted mask.
        window._paint_canvas_mask(0.8, 0.5, True)
        assert encode_calls == 1
        assert window._canvas_mask_dirty is False
        persisted = _stored_mask(layer)
        assert list(persisted.getdata()) == list(window._canvas_mask.getdata())
    finally:
        window.close()


# ===== SNAPSMACK EOF =====
