import base64
import io
import re
import sys
from pathlib import Path

from PIL import Image, ImageChops, ImageDraw


HUB = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(HUB))

import gemini_image_edit


def _encoded_png(colour):
    stream = io.BytesIO()
    Image.new("RGB", (32, 24), colour).save(stream, "PNG")
    return base64.b64encode(stream.getvalue()).decode("ascii")


def test_heal_sends_photo_marked_target_mask_and_extracts_image(monkeypatch):
    seen = {}

    class Response:
        ok = True
        status_code = 200

        def json(self):
            return {"candidates": [{"content": {"parts": [
                {"inlineData": {"mimeType": "image/png", "data": _encoded_png("blue")}}
            ]}}]}

    def fake_post(url, **kwargs):
        seen["url"] = url
        seen.update(kwargs)
        return Response()

    monkeypatch.setattr(gemini_image_edit.requests, "post", fake_post)
    photo = Image.new("RGB", (32, 24), "red")
    mask = Image.new("L", (32, 24), 0); mask.putpixel((10, 10), 255)
    result = gemini_image_edit.heal(photo, mask, "remove dust", "secret")
    assert result.size == photo.size
    assert result.getpixel((0, 0)) == (0, 0, 255)
    parts = seen["json"]["contents"][0]["parts"]
    images = [part for part in parts if "inlineData" in part]
    assert len(images) == 3
    assert "remove dust" in parts[0]["text"]
    assert "marks the repair target in RED" in parts[0]["text"]
    assert "secret" not in str(seen["json"])
    assert seen["params"] == {"key": "secret"}
    assert seen["stream"] is True
    assert seen["url"].endswith("/gemini-nano-banana-3:generateContent")


def test_response_body_ceiling_is_enforced_while_streaming():
    class Response:
        headers = {}

        def iter_content(self, _size):
            yield b"x" * (gemini_image_edit.MAX_RESPONSE_BYTES + 1)

    try:
        gemini_image_edit._response_json(Response())
    except RuntimeError as error:
        assert "too large" in str(error)
    else:
        raise AssertionError("oversized Gemini response was accepted")


def test_generated_image_rejects_unsafe_dimensions(monkeypatch):
    encoded = _encoded_png("blue")
    monkeypatch.setattr(gemini_image_edit, "MAX_GENERATED_PIXELS", 10)
    try:
        gemini_image_edit._generated_image(encoded, "image/png")
    except RuntimeError as error:
        assert "unsafe image dimensions" in str(error)
    else:
        raise AssertionError("oversized generated image was accepted")


def test_marked_selection_only_tints_the_masked_area():
    photo = Image.new("RGB", (20, 20), (40, 50, 60))
    mask = Image.new("L", photo.size, 0)
    mask.putpixel((10, 10), 255)
    marked = gemini_image_edit.marked_selection(photo, mask)
    assert marked.getpixel((0, 0)) == photo.getpixel((0, 0))
    assert marked.getpixel((10, 10))[0] > photo.getpixel((10, 10))[0]


def test_small_defect_is_enlarged_with_surrounding_context():
    photo = Image.new("RGB", (2400, 1600), "gray")
    mask = Image.new("L", photo.size, 0)
    for y in range(50, 90):
        for x in range(1100, 1120):
            mask.putpixel((x, y), 255)
    box, working_photo, working_mask = gemini_image_edit.focus_region(photo, mask)
    assert box[0] < 1100 and box[2] > 1120
    assert box[1] == 0  # clipped safely at the top edge
    assert max(working_photo.size) > max(box[2] - box[0], box[3] - box[1])
    assert working_photo.size == working_mask.size


def test_heal_refuses_empty_selection():
    photo = Image.new("RGB", (20, 20), "white")
    mask = Image.new("L", photo.size, 0)
    try:
        gemini_image_edit.heal(photo, mask, "", "secret")
    except ValueError as error:
        assert "Paint over the defect" in str(error)
    else:
        raise AssertionError("empty selection was sent")


def test_editor_wires_ai_heal_as_a_masked_layer():
    source = (HUB / "slapper_qt" / "editor_window.py").read_text(encoding="utf-8")
    assert 'QAction("AI Heal…"' in source
    assert 'QAction("Spot Heal", self)' in source
    assert 'self.act_ai_fill = QAction("Generative Fill…", self)' in source
    assert 'def apply_ai_generation(' in source
    assert 'layer["ai_heal_source_mask"] = editor_engine._mask_to_text(mask)' in source
    assert '"kind": "generative-fill" if is_fill else "generative-repair"' in source
    assert '"retouch": (self.act_heal, self.act_redeye, self.act_clone, self.act_patch,' in source
    assert 'self.setWindowTitle(f"{name}{raw}{dirty}")' in source
    assert 'QTimer.singleShot(0, self._scroll_rail_to_layers)' in source
    panel = (HUB / "slapper_qt" / "layers_panel.py").read_text(encoding="utf-8")
    assert 'self.feather.setRange(0, 200)' in panel
    assert 'self._feather_timer.setInterval(300)' in panel
    assert 'self._apply_pending_ai_heal_feather()' in panel
    assert 'self.doc.record("AI Heal feather")' in panel
    assert 'legacy_mask.point(lambda pixel: 255 if pixel >= 128 else 0)' in panel


def test_generative_fill_can_infer_content_without_a_description(monkeypatch):
    seen = {}

    class Response:
        ok = True
        status_code = 200

        def json(self):
            return {"candidates": [{"content": {"parts": [
                {"inlineData": {"mimeType": "image/png", "data": _encoded_png("blue")}}
            ]}}]}

    def fake_post(_url, **kwargs):
        seen.update(kwargs)
        return Response()

    monkeypatch.setattr(gemini_image_edit.requests, "post", fake_post)
    photo = Image.new("RGB", (20, 20), "white")
    mask = Image.new("L", photo.size, 255)
    gemini_image_edit.fill(photo, mask, "", "secret")
    instruction = seen["json"]["contents"][0]["parts"][0]["text"]
    parts = seen["json"]["contents"][0]["parts"]
    assert "natural matching content inferred" in instruction


def test_ai_heal_blend_mask_expands_and_feathers_without_leaking_across_frame():
    mask = Image.new("L", (1200, 800), 0)
    for y in range(390, 410):
        for x in range(590, 610):
            mask.putpixel((x, y), 255)
    blended = gemini_image_edit.blend_mask(mask)
    assert blended.getpixel((600, 400)) > 240
    assert 0 < blended.getpixel((560, 400)) < 255
    assert blended.getpixel((0, 0)) == 0
    assert gemini_image_edit.blend_mask(mask, 0).tobytes() == mask.tobytes()


def test_editor_does_not_expose_withdrawn_generative_expand():
    """Generative Expand stays withdrawn, including under a split label.

    A later build put the command back as ``"Generative " + "Expand…"``
    specifically so this check would not see it, and wired its button to a host
    method that does not exist -- so pressing it did nothing, every time. The
    assertions below read the source with its string concatenations folded, and
    name the dialog and the dead host hooks as well as the label.
    """
    source = (HUB / "slapper_qt" / "editor_window.py").read_text(encoding="utf-8")
    folded = re.sub(r'"\s*\+\s*"', "", source)
    assert "Generative Expand" not in folded
    assert "open_ai_expand" not in source
    assert "act_ai_expand" not in source
    assert "ai_expand_dialog" not in source
    assert "generative_expand_budget" not in source
    assert not (HUB / "slapper_qt" / "ai_expand_dialog.py").exists()
    assert not (HUB / "slapper_qt" / "expand_canvas.py").exists()


def test_first_run_notice_is_tracked_source_and_gates_all_generative_tools():
    notice = (HUB / "slapper_qt" / "generative_consent.py").read_text(encoding="utf-8")
    source = (HUB / "slapper_qt" / "editor_window.py").read_text(encoding="utf-8")
    assert "SNAP SLAPPER collects no identity, telemetry, or per-user edit log" in notice
    assert '"generative_notice_acknowledged": False' in (
        HUB / "slapper_qt" / "prefs.py").read_text(encoding="utf-8")
    # Two generative tools remain -- AI Heal and Generative Fill -- and each
    # passes the first-run notice before it opens. Generative Expand was the
    # third gate; it is withdrawn, so these counts are one, not two.
    assert source.count("from .generative_consent import confirm") == 1
    assert source.count("if not confirm(self):") == 1
    assert "if not generative_consent.confirm(self):" in source


def test_provider_send_warnings_can_be_dismissed_per_tool():
    notice = (HUB / "slapper_qt" / "generative_consent.py").read_text(encoding="utf-8")
    prefs_source = (HUB / "slapper_qt" / "prefs.py").read_text(encoding="utf-8")
    heal = (HUB / "slapper_qt" / "ai_heal_dialog.py").read_text(encoding="utf-8")
    assert 'QCheckBox("Do not display again")' in notice
    for key in ("ai_heal_send_warning_hidden", "ai_fill_send_warning_hidden"):
        assert f'"{key}": False' in prefs_source
        assert key in heal


# --- Native-resolution tiles -----------------------------------------------
# Generative Fill used to be computed on a 2048-pixel preview and then added as
# a layer with fit="stretch", so on a RAW-sized document every generated pixel
# was enlarged about threefold at export. On a 2048-pixel web JPEG that same
# code was 1:1, which is why the tool appeared to get worse without changing.


def test_tile_box_is_square_stays_in_frame_and_keeps_the_selection():
    for size, bounds in (((6000, 4000), (2980, 1980, 3020, 2020)),   # centre
                         ((6000, 4000), (0, 0, 40, 40)),             # corner
                         ((6000, 4000), (5960, 3960, 6000, 4000)),   # far corner
                         ((800, 3000), (100, 2900, 200, 2990))):     # tall frame
        box = gemini_image_edit.square_tile_box(size, bounds)
        left, top, right, bottom = box
        assert right - left == bottom - top, (size, bounds, box)
        assert 0 <= left and 0 <= top and right <= size[0] and bottom <= size[1]
        assert left <= bounds[0] and top <= bounds[1]
        assert right >= bounds[2] and bottom >= bounds[3]
        assert right - left > bounds[2] - bounds[0]   # real context, not a hug


def test_square_return_is_not_squashed_into_a_rectangular_request():
    # A circle drawn in the model's square answer must still be a circle after
    # correction. A plain resize -- what the code did before -- flattens it.
    square = Image.new("RGB", (1024, 1024), "black")
    ImageDraw.Draw(square).ellipse((412, 412, 612, 612), fill="white")
    corrected = gemini_image_edit.aspect_corrected(square, (1500, 1000))
    assert corrected.size == (1500, 1000)
    white = corrected.convert("L").point(lambda pixel: 255 if pixel > 128 else 0)
    left, top, right, bottom = white.getbbox()
    width, height = right - left, bottom - top
    assert abs(width - height) / max(width, height) < 0.05, (width, height)
    stretched = square.resize((1500, 1000), Image.Resampling.LANCZOS)
    s_left, s_top, s_right, s_bottom = stretched.convert("L").point(
        lambda pixel: 255 if pixel > 128 else 0).getbbox()
    assert (s_right - s_left) > (s_bottom - s_top) * 1.3   # the old behaviour


def test_matching_aspect_ratios_are_resized_not_cropped():
    source = Image.new("RGB", (1024, 1024), "black")
    ImageDraw.Draw(source).ellipse((0, 0, 1023, 1023), fill="white")
    corrected = gemini_image_edit.aspect_corrected(source, (512, 512))
    assert corrected.size == (512, 512)
    assert corrected.getpixel((256, 256)) == (255, 255, 255)


def test_alignment_error_sees_a_shifted_return_but_not_an_honest_one():
    tile = Image.new("RGB", (400, 400), "black")
    ImageDraw.Draw(tile).rectangle((0, 0, 399, 199), fill=(200, 60, 60))
    mask = Image.new("L", (400, 400), 0)
    ImageDraw.Draw(mask).rectangle((150, 150, 250, 250), fill=255)
    honest = tile.copy()
    ImageDraw.Draw(honest).rectangle((150, 150, 250, 250), fill="white")
    assert gemini_image_edit.alignment_error(tile, honest, mask) == 0.0
    shifted = ImageChops.offset(tile, 0, 60)
    assert gemini_image_edit.alignment_error(tile, shifted, mask) > 20


def test_heal_tile_sends_a_bounded_copy_and_answers_at_the_tiles_own_size(monkeypatch):
    sent = {}

    class Response:
        ok = True
        status_code = 200

        def __init__(self, body):
            self._body = body

        def json(self):
            return self._body

    def fake_post(url, params=None, json=None, timeout=None, stream=None):
        sent["parts"] = json["contents"][0]["parts"]
        work = Image.open(io.BytesIO(base64.b64decode(
            sent["parts"][1]["inlineData"]["data"])))
        sent["work_size"] = work.size
        buffer = io.BytesIO()
        Image.new("RGB", (1024, 1024), "green").save(buffer, "PNG")
        return Response({"candidates": [{"content": {"parts": [
            {"inlineData": {"mimeType": "image/png",
                            "data": base64.b64encode(buffer.getvalue()).decode()}}]}}]})

    monkeypatch.setattr(gemini_image_edit.requests, "post", fake_post)
    tile = Image.new("RGB", (2400, 2400), "red")
    mask = Image.new("L", tile.size, 0)
    ImageDraw.Draw(mask).rectangle((1000, 1000, 1400, 1400), fill=255)
    patch, instruction, drift = gemini_image_edit.heal_tile(
        tile, mask, "", "key", operation="fill")
    assert max(sent["work_size"]) <= 1536          # bounded on the wire
    assert patch.size == tile.size                 # native where it lands
    assert instruction and isinstance(drift, float)


def test_generated_layer_is_document_sized_and_transparent_outside_the_tile():
    document_size = (6000, 4000)
    box = (2000, 1200, 2800, 2000)
    patch = Image.new("RGB", (800, 800), "white")
    tile_mask = Image.new("L", (800, 800), 0)
    ImageDraw.Draw(tile_mask).rectangle((300, 300, 500, 500), fill=255)
    layer = gemini_image_edit.tile_layer_image(document_size, patch, tile_mask, box)
    assert layer.size == document_size             # fit="stretch" is now 1:1
    assert layer.getpixel((10, 10))[3] == 0        # nothing outside the tile
    assert layer.getpixel((2400, 1600))[3] == 255  # solid inside the selection
    # Scaled to the old preview-sized layer, the selection would have been
    # rebuilt from roughly a ninth of these pixels.
    assert layer.size[0] / 2048 > 2.9


def test_dialog_remembers_gemini_model_across_heal_and_fill(monkeypatch):
    import pytest

    monkeypatch.setenv("QT_QPA_PLATFORM", "offscreen")
    widgets = pytest.importorskip("PySide6.QtWidgets")
    shared = HUB.parent / "_shared"
    monkeypatch.syspath_prepend(str(shared))
    from slapper_qt import ai_heal_dialog

    app = widgets.QApplication.instance() or widgets.QApplication()
    settings = {}

    class Host(widgets.QWidget):
        def render_preview_image(self, _size):
            return Image.new("RGB", (32, 24), "red")

    monkeypatch.setattr(ai_heal_dialog.snap_creds, "get", settings.get)
    monkeypatch.setattr(ai_heal_dialog.snap_creds, "set", settings.__setitem__)
    monkeypatch.setattr(ai_heal_dialog.local_fill, "installed", lambda: True)

    host = Host()
    heal = ai_heal_dialog.AIHealDialog(host)
    # Out of the box: Nano Banana 3, and nothing is written until the owner picks.
    assert heal.model.currentData() == "gemini-nano-banana-3"
    assert heal.model.currentText() == "Nano Banana 3"
    assert settings == {}
    assert [heal.model.itemData(i) for i in range(heal.model.count())] == [
        "gemini-nano-banana-3", "gemini-nano-banana-2.1",
        "gemini-3-pro-image", "gemini-3.1-flash-image"]
    heal.model.setCurrentIndex(heal.model.findData("gemini-3-pro-image"))
    assert settings == {"gemini_image_model": "gemini-3-pro-image"}
    heal.close()

    fill = ai_heal_dialog.AIHealDialog(host, operation="fill")
    assert fill.model_controls.isHidden()
    fill.provider.setCurrentIndex(fill.provider.findData("gemini"))
    assert not fill.model_controls.isHidden()
    assert fill.model.currentData() == "gemini-3-pro-image"
    fill.model.setCurrentIndex(fill.model.findData("gemini-3.1-flash-image"))
    assert settings == {"gemini_image_model": "gemini-3.1-flash-image"}
    fill.close()
    app.processEvents()


# ===== SNAPSMACK EOF =====


def test_a_saved_model_choice_survives_the_new_default(monkeypatch):
    """An owner who chose Nano Banana 2.1 before 0.7.65 keeps it (room 15527)."""
    import pytest

    monkeypatch.setenv("QT_QPA_PLATFORM", "offscreen")
    widgets = pytest.importorskip("PySide6.QtWidgets")
    shared = HUB.parent / "_shared"
    monkeypatch.syspath_prepend(str(shared))
    from slapper_qt import ai_heal_dialog

    app = widgets.QApplication.instance() or widgets.QApplication()
    settings = {"gemini_image_model": "gemini-nano-banana-2.1"}

    class Host(widgets.QWidget):
        def render_preview_image(self, _size):
            return Image.new("RGB", (32, 24), "red")

    monkeypatch.setattr(ai_heal_dialog.snap_creds, "get", settings.get)
    monkeypatch.setattr(ai_heal_dialog.snap_creds, "set", settings.__setitem__)
    monkeypatch.setattr(ai_heal_dialog.local_fill, "installed", lambda: True)

    heal = ai_heal_dialog.AIHealDialog(Host())
    assert heal.model.currentData() == "gemini-nano-banana-2.1"
    assert heal.model.currentText() == "Nano Banana 2.1"
    assert settings == {"gemini_image_model": "gemini-nano-banana-2.1"}
    heal.close()
    app.processEvents()



def _genfill_dialog(monkeypatch, settings):
    import pytest

    monkeypatch.setenv("QT_QPA_PLATFORM", "offscreen")
    widgets = pytest.importorskip("PySide6.QtWidgets")
    shared = HUB.parent / "_shared"
    monkeypatch.syspath_prepend(str(shared))
    from slapper_qt import ai_heal_dialog

    app = widgets.QApplication.instance() or widgets.QApplication()

    class Host(widgets.QWidget):
        def render_preview_image(self, _size):
            return Image.new("RGB", (32, 24), "red")

        def render_document_image(self):
            return Image.new("RGB", (32, 24), "red")

    monkeypatch.setattr(ai_heal_dialog.snap_creds, "get", lambda k, d="": settings.get(k, d))
    monkeypatch.setattr(ai_heal_dialog.snap_creds, "set", settings.__setitem__)
    monkeypatch.setattr(ai_heal_dialog.local_fill, "installed", lambda: True)
    dialog = ai_heal_dialog.AIHealDialog(Host(), operation="fill")
    dialog.provider.setCurrentIndex(dialog.provider.findData("gemini"))
    dialog.canvas.fill(True)
    return app, ai_heal_dialog, dialog


def test_generative_fill_refuses_an_empty_genfill_key_and_never_borrows_the_other_key(monkeypatch):
    """Sean, 9 Dec (room 15658): a separate key for generative fill, no silent fallback."""
    settings = {"gemini_api_key": "OTHER-FEATURES-KEY"}
    app, ai_heal_dialog, dialog = _genfill_dialog(monkeypatch, settings)
    told, asked = [], []
    monkeypatch.setattr(ai_heal_dialog.AIHealDialog, "_ask_for_genfill_key",
                        lambda self: told.append("Generative fill key needed"))
    monkeypatch.setattr(ai_heal_dialog, "confirm_send", lambda *a, **k: asked.append(a) or False)

    assert dialog.genfill_key.isVisibleTo(dialog)
    assert dialog.genfill_key.text() == ""
    dialog._start()
    assert told == ["Generative fill key needed"]
    assert asked == []            # nothing was offered for sending
    assert "gemini_genfill_api_key" not in settings
    dialog.close()
    app.processEvents()


def test_generative_fill_sends_only_the_genfill_key(monkeypatch):
    settings = {"gemini_api_key": "OTHER-FEATURES-KEY"}
    app, ai_heal_dialog, dialog = _genfill_dialog(monkeypatch, settings)
    monkeypatch.setattr(ai_heal_dialog, "confirm_send", lambda *a, **k: True)
    warned = []
    monkeypatch.setattr(ai_heal_dialog.QMessageBox, "warning",
                        lambda _p, title, _text: warned.append(title))
    sent = []

    def fake_heal_tile(tile, mask, prompt, key, **kwargs):
        sent.append(key)
        raise RuntimeError("stop after the key is seen")

    monkeypatch.setattr(ai_heal_dialog.gemini_image_edit, "heal_tile", fake_heal_tile)

    class NowThread:
        def __init__(self, target=None, daemon=None, **_):
            self.target = target

        def start(self):
            self.target()

    monkeypatch.setattr(ai_heal_dialog.threading, "Thread", NowThread)
    dialog.genfill_key.setText("  PREPAID-NANO-BANANA-KEY  ")
    dialog._start()
    app.processEvents()
    assert sent == ["PREPAID-NANO-BANANA-KEY"]
    assert warned == ["Generative Fill could not finish"]   # the stub's stop, reported
    assert settings["gemini_genfill_api_key"] == "PREPAID-NANO-BANANA-KEY"
    assert settings["gemini_api_key"] == "OTHER-FEATURES-KEY"
    dialog.close()
    app.processEvents()


def test_local_fill_hides_the_genfill_key(monkeypatch):
    app, _module, dialog = _genfill_dialog(monkeypatch, {})
    dialog.provider.setCurrentIndex(dialog.provider.findData("local"))
    assert dialog.model_controls.isHidden() and not dialog.genfill_key.isVisibleTo(dialog)
    dialog.close()
    app.processEvents()


def test_missing_key_message_points_to_preferences_and_opens_it(monkeypatch):
    """Sean, 9 Dec (room 15695): say where to set the key, with a button there."""
    app, ai_heal_dialog, dialog = _genfill_dialog(monkeypatch, {})
    shown, opened = [], []

    def fake_exec(box):
        shown.append(box.text())
        box._clicked = [b for b in box.buttons() if b.text() == "Open Preferences"][0]
        return 0

    monkeypatch.setattr(ai_heal_dialog.QMessageBox, "exec", fake_exec)
    monkeypatch.setattr(ai_heal_dialog.QMessageBox, "clickedButton", lambda box: box._clicked)
    monkeypatch.setattr(ai_heal_dialog.AIHealDialog, "_open_preferences",
                        lambda self: opened.append(True))
    dialog._ask_for_genfill_key()
    assert shown and "Preferences → Generative fill key" in shown[0]
    assert opened == [True]
    dialog.close()
    app.processEvents()


def test_preferences_holds_the_genfill_key_and_model_without_a_photo(monkeypatch):
    import pytest

    monkeypatch.setenv("QT_QPA_PLATFORM", "offscreen")
    widgets = pytest.importorskip("PySide6.QtWidgets")
    monkeypatch.syspath_prepend(str(HUB.parent / "_shared"))
    from slapper_qt import prefs_dialog

    app = widgets.QApplication.instance() or widgets.QApplication()
    settings = {"gemini_api_key": "OTHER-FEATURES-KEY", "gemini_genfill_api_key": "OLD"}
    monkeypatch.setattr(prefs_dialog.snap_creds, "get", lambda k, d="": settings.get(k, d))
    monkeypatch.setattr(prefs_dialog.snap_creds, "set", settings.__setitem__)
    monkeypatch.setattr(prefs_dialog.prefs, "save", lambda values: None)

    dialog = prefs_dialog.PreferencesDialog(None, focus_genfill=True)   # no editor, no photo
    assert dialog.genfill_key.text() == "OLD"
    assert dialog.genfill_key.echoMode() == widgets.QLineEdit.Password
    assert [dialog.genfill_model.itemData(i) for i in range(dialog.genfill_model.count())] == [
        "gemini-nano-banana-3", "gemini-nano-banana-2.1",
        "gemini-3-pro-image", "gemini-3.1-flash-image"]
    assert dialog.genfill_model.currentData() == "gemini-nano-banana-3"
    dialog.genfill_key.setText("  PREPAID-NANO-BANANA-KEY ")
    dialog.genfill_model.setCurrentIndex(dialog.genfill_model.findData("gemini-3-pro-image"))
    dialog._save()
    assert settings["gemini_genfill_api_key"] == "PREPAID-NANO-BANANA-KEY"
    assert settings["gemini_image_model"] == "gemini-3-pro-image"
    assert settings["gemini_api_key"] == "OTHER-FEATURES-KEY"
    app.processEvents()


def test_heal_window_picks_up_what_preferences_saved(monkeypatch):
    settings = {}
    app, ai_heal_dialog, dialog = _genfill_dialog(monkeypatch, settings)
    from slapper_qt import prefs_dialog

    class FakePrefs:
        def __init__(self, parent, focus_genfill=False):
            assert focus_genfill is True

        def exec(self):
            settings["gemini_genfill_api_key"] = "SAVED-IN-PREFERENCES"
            settings["gemini_image_model"] = "gemini-nano-banana-2.1"

    monkeypatch.setattr(prefs_dialog, "PreferencesDialog", FakePrefs)
    dialog._open_preferences()
    assert dialog.genfill_key.text() == "SAVED-IN-PREFERENCES"
    assert dialog.model.currentData() == "gemini-nano-banana-2.1"
    dialog.close()
    app.processEvents()

# ===== SNAPSMACK EOF =====
