"""Layers panel for the Qt editor (Phase 3).

Drives ``document.layers`` — the engine already composites them. The panel adds
adjustment / image / text layers, toggles visibility, sets opacity and blend
mode, reorders and deletes, and chooses the *edit target*: the base photograph
or a selected layer. When a layer is the target, the light/colour rail edits
that layer's own adjustments.
"""

import os
import copy

from PIL import Image, ImageFilter

from PySide6.QtCore import Qt, QMimeData, QSize, QTimer
from PySide6.QtGui import QColor, QDrag, QIcon, QImageReader, QPixmap
from PySide6.QtWidgets import (
    QWidget, QVBoxLayout, QHBoxLayout, QLabel, QPushButton, QCheckBox,
    QComboBox, QFileDialog, QSlider, QGridLayout, QInputDialog, QColorDialog,
    QApplication, QDialog, QDialogButtonBox, QDoubleSpinBox, QGroupBox, QSizePolicy,
)

import editor_engine
import gemini_image_edit
from .engine_bridge import pil_to_qpixmap

from . import theme

BLEND_MODES = [
    "normal", "multiply", "screen", "overlay", "soft_light", "hard_light",
    "darken", "lighten", "difference", "color", "luminosity",
]
BASE = "base"


class LayerRow(QWidget):
    """A drop target for another row from the same layer stack."""

    MIME_TYPE = "application/x-snap-slapper-layer"

    def __init__(self, panel, target):
        super().__init__()
        self.panel = panel
        self.target = target
        self.setAcceptDrops(True)

    def dragEnterEvent(self, event):
        source = event.source()
        if isinstance(source, LayerNameButton) and source.row.panel is self.panel:
            if source.row.target != self.target and event.mimeData().hasFormat(self.MIME_TYPE):
                event.acceptProposedAction()

    def dropEvent(self, event):
        source = event.source()
        if isinstance(source, LayerNameButton) and source.row.panel is self.panel:
            above = event.position().y() < self.height() / 2
            event.acceptProposedAction()
            source_id, target_id = source.row.target, self.target
            QTimer.singleShot(0, lambda: self.panel._drop_layer(
                source_id, target_id, above))


class LayerNameButton(QPushButton):
    def __init__(self, row, label):
        super().__init__(label)
        self.row = row
        self._press_position = None

    def mousePressEvent(self, event):
        if event.button() == Qt.LeftButton:
            self._press_position = event.position().toPoint()
        super().mousePressEvent(event)

    def mouseMoveEvent(self, event):
        if (self.row.target != BASE and self._press_position is not None
                and event.buttons() & Qt.LeftButton):
            distance = (event.position().toPoint() - self._press_position).manhattanLength()
            if distance >= QApplication.startDragDistance():
                self._press_position = None
                self.setDown(False)
                drag = QDrag(self)
                mime = QMimeData()
                mime.setData(LayerRow.MIME_TYPE, self.row.target.encode("utf-8"))
                drag.setMimeData(mime)
                drag.exec(Qt.MoveAction)
                return
        super().mouseMoveEvent(event)

    def mouseReleaseEvent(self, event):
        self._press_position = None
        super().mouseReleaseEvent(event)


class LayerTransformDialog(QDialog):
    """Live, undoable affine and four-corner warp editor."""
    def __init__(self, panel, layer):
        super().__init__(panel)
        self.panel = panel
        self.layer = layer
        self.before = copy.deepcopy(layer.get("transform", {}))
        self.transform = layer.setdefault("transform", editor_engine.EditorDocument.default_transform())
        self.setWindowTitle("Free Transform and Warp")
        layout = QVBoxLayout(self)
        grid = QGridLayout()
        self.controls = {}
        fields = (("x", "Position X", -100, 200, 100),
                  ("y", "Position Y", -100, 200, 100),
                  ("scale_x", "Scale X", 1, 2000, 100),
                  ("scale_y", "Scale Y", 1, 2000, 100),
                  ("rotation", "Rotation", -360, 360, 1))
        for row, (key, label, low, high, factor) in enumerate(fields):
            grid.addWidget(QLabel(label), row, 0)
            box = QDoubleSpinBox(); box.setRange(low, high); box.setDecimals(2)
            box.setValue(float(self.transform.get(key, .5 if key in {"x", "y"} else 1)) * factor)
            box.valueChanged.connect(lambda value, k=key, f=factor: self._change(k, value / f))
            grid.addWidget(box, row, 1); self.controls[key] = box
        layout.addLayout(grid)
        flip_row = QHBoxLayout()
        self.flip_x = QCheckBox("Flip horizontal"); self.flip_y = QCheckBox("Flip vertical")
        self.flip_x.setChecked(bool(self.transform.get("flip_x")))
        self.flip_y.setChecked(bool(self.transform.get("flip_y")))
        self.flip_x.toggled.connect(lambda value: self._change("flip_x", value))
        self.flip_y.toggled.connect(lambda value: self._change("flip_y", value))
        flip_row.addWidget(self.flip_x); flip_row.addWidget(self.flip_y); layout.addLayout(flip_row)
        warp = QGroupBox("Corner warp — offsets in % of layer size")
        warp_grid = QGridLayout(warp)
        corners = self.transform.get("warp_corners") or [[0, 0] for _ in range(4)]
        self.warp_controls = []
        for row, label in enumerate(("Top left", "Top right", "Bottom right", "Bottom left")):
            warp_grid.addWidget(QLabel(label), row, 0)
            pair = []
            for axis in range(2):
                box = QDoubleSpinBox(); box.setRange(-75, 75); box.setSuffix("%")
                box.setValue(float(corners[row][axis]) * 100)
                box.valueChanged.connect(lambda value, c=row, a=axis: self._warp(c, a, value / 100))
                warp_grid.addWidget(box, row, axis + 1); pair.append(box)
            self.warp_controls.append(pair)
        layout.addWidget(warp)
        reset = QPushButton("Reset transform and warp"); reset.clicked.connect(self._reset)
        layout.addWidget(reset)
        buttons = QDialogButtonBox(QDialogButtonBox.Ok | QDialogButtonBox.Cancel)
        buttons.accepted.connect(self.accept); buttons.rejected.connect(self.reject)
        layout.addWidget(buttons)

    def _change(self, key, value):
        self.transform[key] = value; self.panel.host.request_render(interactive=True)

    def _warp(self, corner, axis, value):
        points = self.transform.setdefault("warp_corners", [[0., 0.] for _ in range(4)])
        points[corner][axis] = value; self.panel.host.request_render(interactive=True)

    def _reset(self):
        self.transform.clear(); self.transform.update(editor_engine.EditorDocument.default_transform())
        self.panel.host.request_render(interactive=True)
        self.accept()

    def accept(self):
        if self.before != self.transform:
            self.panel.doc.record("Free transform and warp")
        self.panel.host.finish_interactive_render(); super().accept()

    def reject(self):
        self.layer["transform"] = self.before
        self.panel.host.request_render(); self.panel.host.finish_interactive_render()
        super().reject()


class LayersPanel(QWidget):
    """The layers list plus its add / order / blend controls.

    ``host`` must provide:
        host.doc                      -> the EditorDocument (or None)
        host.set_target(target)       -> "base" or a layer id
        host.active_target            -> current target
        host.request_render()         -> re-render preview + histogram
        host.after_structure_change() -> rebuild + sync controls + render + title
    """

    def __init__(self, host, parent=None):
        super().__init__(parent)
        self.host = host
        self._mask_thumbnails = {}
        self._row_buttons = {}
        self._copied_mask = None
        self._thumbnail_doc = None
        self._cached_masks = {}
        self._cached_content = {}

        outer = QVBoxLayout(self)
        outer.setContentsMargins(12, 8, 12, 10)
        outer.setSpacing(8)

        add_label = QLabel("ADD A LAYER")
        add_label.setObjectName("LayerSectionLabel")
        outer.addWidget(add_label)

        # Two calm rows are easier to scan than four abbreviated buttons.
        add_grid = QGridLayout()
        add_grid.setSpacing(4)
        for index, (text, tip, handler) in enumerate((
                ("Adjustment", "Edit light and colour without changing the base photo", self._add_adjustment),
                ("Blank", "Add a transparent layer to fill, blend and mask", self._add_paint),
                ("Image", "Place another image over the photo", self._add_image),
                ("Text", "Add editable text", self._add_text),
                ("Creative filter", "Add a filter as a separate layer", self._add_filter),
                ("Texture", "Search FoundTextures.ca and add a texture layer", self._add_texture))):
            btn = QPushButton(text)
            btn.setObjectName("LayerAddBtn")
            btn.setToolTip(tip)
            btn.setCursor(Qt.PointingHandCursor)
            btn.clicked.connect(handler)
            add_grid.addWidget(btn, index // 2, index % 2)
        outer.addLayout(add_grid)

        stack_label = QLabel("LAYER STACK  ·  TOP LAYER FIRST")
        stack_label.setObjectName("LayerSectionLabel")
        stack_label.setMinimumWidth(0)
        stack_label.setSizePolicy(QSizePolicy.Ignored, QSizePolicy.Preferred)
        outer.addWidget(stack_label)

        # The list of layers (rebuilt on change)
        self.list_container = QVBoxLayout()
        self.list_container.setSpacing(2)
        outer.addLayout(self.list_container)

        self.edit_adjustments_btn = QPushButton("Edit base photo")
        self.edit_adjustments_btn.setObjectName("LayerAddBtn")
        self.edit_adjustments_btn.clicked.connect(
            lambda: self.host.open_adjustment_controls(self.host.active_target))
        outer.addWidget(self.edit_adjustments_btn)

        # Selected-layer detail: opacity, blend, order, delete
        self.detail = QWidget()
        detail_layout = QVBoxLayout(self.detail)
        detail_layout.setContentsMargins(0, 4, 0, 0)
        detail_layout.setSpacing(6)

        op_row = QHBoxLayout()
        op_row.setSpacing(8)
        op_label = QLabel("Opacity")
        op_label.setObjectName("ControlName")
        op_label.setFixedWidth(52)
        op_row.addWidget(op_label)
        self.opacity = QSlider(Qt.Horizontal)
        self.opacity.setRange(0, 100)
        self.opacity.setValue(100)
        self.opacity.valueChanged.connect(self._on_opacity)
        self.opacity.sliderPressed.connect(self.host.begin_interactive_render)
        self.opacity.sliderReleased.connect(self._commit_opacity)
        op_row.addWidget(self.opacity, 1)
        self.opacity_value = QLabel("100")
        self.opacity_value.setObjectName("ControlValue")
        self.opacity_value.setFixedWidth(30)
        self.opacity_value.setAlignment(Qt.AlignRight | Qt.AlignVCenter)
        op_row.addWidget(self.opacity_value)
        detail_layout.addLayout(op_row)

        blend_row = QHBoxLayout()
        blend_row.setSpacing(8)
        blend_label = QLabel("Blend")
        blend_label.setObjectName("ControlName")
        blend_label.setFixedWidth(52)
        blend_row.addWidget(blend_label)
        self.blend = QComboBox()
        self.blend.addItems([m.replace("_", " ").title() for m in BLEND_MODES])
        self.blend.currentIndexChanged.connect(self._on_blend)
        blend_row.addWidget(self.blend, 1)
        detail_layout.addLayout(blend_row)

        self.feather_row = QWidget()
        feather_layout = QHBoxLayout(self.feather_row)
        feather_layout.setContentsMargins(0, 0, 0, 0)
        feather_layout.setSpacing(8)
        feather_label = QLabel("Feather")
        feather_label.setObjectName("ControlName")
        feather_label.setFixedWidth(52)
        feather_layout.addWidget(feather_label)
        self.feather = QSlider(Qt.Horizontal)
        self.feather.setRange(0, 200)
        self.feather.setValue(100)
        self.feather.setToolTip(
            "Soften the AI repair boundary. The preview updates when you pause or "
            "release the slider; this does not contact Gemini again.")
        self.feather.valueChanged.connect(self._on_ai_heal_feather)
        self.feather.sliderReleased.connect(self._commit_ai_heal_feather)
        self._pending_feather = None
        self._feather_changed = False
        self._feather_timer = QTimer(self)
        self._feather_timer.setSingleShot(True)
        self._feather_timer.setInterval(300)
        self._feather_timer.timeout.connect(self._apply_pending_ai_heal_feather)
        feather_layout.addWidget(self.feather, 1)
        self.feather_value = QLabel("100")
        self.feather_value.setObjectName("ControlValue")
        self.feather_value.setFixedWidth(30)
        self.feather_value.setAlignment(Qt.AlignRight | Qt.AlignVCenter)
        feather_layout.addWidget(self.feather_value)
        detail_layout.addWidget(self.feather_row)

        self.fill_colour_btn = QPushButton("Fill blank layer…")
        self.fill_colour_btn.setObjectName("LayerAddBtn")
        self.fill_colour_btn.clicked.connect(self._choose_fill_colour)
        detail_layout.addWidget(self.fill_colour_btn)

        mask_row = QGridLayout()
        mask_row.setSpacing(4)
        self.mask_enabled = QCheckBox("Use layer mask")
        self.mask_enabled.setToolTip("Temporarily enable or disable this layer's mask")
        self.mask_enabled.toggled.connect(self._toggle_mask_enabled)
        mask_row.addWidget(self.mask_enabled, 0, 0)
        self.mask_linked = QCheckBox("Linked")
        self.mask_linked.setToolTip("Move/transform this mask with its layer")
        self.mask_linked.toggled.connect(self._toggle_mask_linked)
        mask_row.addWidget(self.mask_linked, 0, 1)
        self.edit_mask_btn = QPushButton("Edit mask")
        self.edit_mask_btn.setObjectName("LayerOrderBtn")
        self.edit_mask_btn.clicked.connect(self._edit_mask)
        mask_row.addWidget(self.edit_mask_btn, 1, 0)
        self.rename_btn = QPushButton("Rename layer")
        self.rename_btn.setObjectName("LayerOrderBtn")
        self.rename_btn.clicked.connect(self._rename)
        mask_row.addWidget(self.rename_btn, 1, 1)
        detail_layout.addLayout(mask_row)

        mask_copy_row = QHBoxLayout()
        mask_copy_row.setSpacing(4)
        self.copy_mask_btn = QPushButton("Copy mask")
        self.copy_mask_btn.setObjectName("LayerOrderBtn")
        self.copy_mask_btn.clicked.connect(self._copy_mask)
        mask_copy_row.addWidget(self.copy_mask_btn)
        self.paste_mask_btn = QPushButton("Paste mask")
        self.paste_mask_btn.setObjectName("LayerOrderBtn")
        self.paste_mask_btn.clicked.connect(self._paste_mask)
        mask_copy_row.addWidget(self.paste_mask_btn)
        detail_layout.addLayout(mask_copy_row)

        refine = QGroupBox("REFINE SELECTION")
        refine_grid = QGridLayout(refine)
        self.refine_controls = {}
        for row, (key, label, low, high) in enumerate((
                ("selection_grow", "Grow / shrink", -50, 50),
                ("selection_smooth", "Smooth", 0, 50),
                ("selection_feather", "Feather", 0, 100))):
            refine_grid.addWidget(QLabel(label), row, 0)
            slider = QSlider(Qt.Horizontal); slider.setRange(low, high)
            slider.valueChanged.connect(lambda value, k=key: self._refine_selection(k, value))
            slider.sliderReleased.connect(self._commit_refinement)
            refine_grid.addWidget(slider, row, 1); self.refine_controls[key] = slider
        save_selection = QPushButton("Save selection…"); save_selection.clicked.connect(self._save_selection)
        load_selection = QPushButton("Load selection…"); load_selection.clicked.connect(self._load_selection)
        refine_grid.addWidget(save_selection, 3, 0); refine_grid.addWidget(load_selection, 3, 1)
        detail_layout.addWidget(refine); self.refine_group = refine

        self.transform_btn = QPushButton("Free Transform / Warp…")
        self.transform_btn.clicked.connect(self._open_transform)
        detail_layout.addWidget(self.transform_btn)

        order_row = QHBoxLayout()
        order_row.setSpacing(4)
        for text, tip, handler in (("Move up", "Move toward the top of the stack", self._move_up),
                                   ("Move down", "Move toward the base photo", self._move_down)):
            btn = QPushButton(text)
            btn.setObjectName("LayerOrderBtn")
            btn.setToolTip(tip)
            btn.setCursor(Qt.PointingHandCursor)
            btn.clicked.connect(handler)
            order_row.addWidget(btn)
        order_row.addStretch(1)
        self.duplicate_btn = QPushButton("Duplicate")
        self.duplicate_btn.setObjectName("LayerOrderBtn")
        self.duplicate_btn.clicked.connect(self._duplicate)
        order_row.addWidget(self.duplicate_btn)
        self.delete_btn = QPushButton("Delete")
        self.delete_btn.setObjectName("LayerDeleteBtn")
        self.delete_btn.setCursor(Qt.PointingHandCursor)
        self.delete_btn.clicked.connect(self._delete)
        order_row.addWidget(self.delete_btn)
        detail_layout.addLayout(order_row)

        outer.addWidget(self.detail)
        self.rebuild()

    # --- Helpers ------------------------------------------------------------
    @property
    def doc(self):
        return self.host.doc

    def _selected_layer(self):
        if not self.doc or self.host.active_target == BASE:
            return None
        for layer in self.doc.layers:
            if layer.get("id") == self.host.active_target:
                return layer
        return None

    def _selected_index(self):
        if not self.doc:
            return -1
        for i, layer in enumerate(self.doc.layers):
            if layer.get("id") == self.host.active_target:
                return i
        return -1

    # --- Build the list -----------------------------------------------------
    def rebuild(self):
        if self.doc is not self._thumbnail_doc:
            self._thumbnail_doc = self.doc
            self._cached_masks.clear()
            self._cached_content.clear()
        self._mask_thumbnails = {}
        self._row_buttons = {}
        while self.list_container.count():
            item = self.list_container.takeAt(0)
            widget = item.widget()
            if widget:
                widget.deleteLater()

        # Layers shown top-of-stack first
        if self.doc:
            for layer in reversed(self.doc.layers):
                lid = layer.get("id")
                self.list_container.addWidget(
                    self._make_row(lid, self._label_for(layer),
                                   layer.get("visible", True),
                                   self.host.active_target == lid))

        # The base belongs at the bottom of the visual stack.
        self.list_container.addWidget(
            self._make_row(BASE, "Base photo", None, self.host.active_target == BASE))

        self._sync_detail()

    def _label_for(self, layer):
        kind = {"adjustment": "Adjustment", "paint": "Blank", "image": "Image", "text": "Text",
                "filter": "Filter"}.get(
                    layer.get("type"), "Layer")
        name = layer.get("name", "Layer")
        return name if name.lower() == kind.lower() else f"{name}  ·  {kind}"

    def _make_row(self, target, label, visible, active):
        row = LayerRow(self, target)
        row.setObjectName("LayerRowActive" if active else "LayerRow")
        layout = QHBoxLayout(row)
        layout.setContentsMargins(6, 3, 6, 3)
        layout.setSpacing(6)

        if visible is not None:
            check = QPushButton()
            check.setCheckable(True)
            check.setFixedWidth(26)
            check.setChecked(bool(visible))
            self._set_visibility_icon(check, label, visible)
            check.toggled.connect(lambda state, t=target: self._toggle_visible(t, state))
            check.toggled.connect(lambda state: self._set_visibility_icon(check, label, state))
            layout.addWidget(check)
        else:
            spacer = QLabel()
            spacer.setFixedWidth(15)
            layout.addWidget(spacer)

        layer = next((item for item in self.doc.layers
                      if item.get("id") == target), None) if self.doc else None
        content = QLabel()
        content.setFixedSize(30, 30)
        content.setAlignment(Qt.AlignCenter)
        image = self._content_thumbnail(target, layer)
        if image is not None:
            content.setPixmap(image)
        elif layer is not None:
            content.setText({"adjustment": "◐", "filter": "✦"}.get(layer.get("type"), "·"))
        content.setToolTip("Layer content")
        layout.addWidget(content)

        name = LayerNameButton(row, label)
        name.setObjectName("LayerName")
        # Layer names are user content and can be arbitrarily long.  Their
        # size hint must never widen the entire scroll-area widget beyond the
        # fixed right rail (which clips every two-column control to its right).
        name.setMinimumWidth(0)
        name.setSizePolicy(QSizePolicy.Ignored, QSizePolicy.Preferred)
        name.setCursor(Qt.PointingHandCursor)
        name.setToolTip("Select base photo" if target == BASE else "Select this layer")
        name.clicked.connect(lambda _c, t=target: self._select(t))
        layout.addWidget(name, 1)
        self._row_buttons[target] = name
        if target != BASE:
            if layer and layer.get("mask"):
                thumbnail = QPushButton()
                thumbnail.setFixedSize(30, 30)
                thumbnail.setIconSize(QSize(28, 28))
                thumbnail.setAccessibleName(f"Edit mask for {layer.get('name', 'layer')}")
                thumbnail.setToolTip("Select this mask and paint on the photograph")
                thumbnail.clicked.connect(lambda _c, lid=target: self._select_mask(lid))
                layout.addWidget(thumbnail)
                self._mask_thumbnails[target] = thumbnail
                encoded = layer["mask"]
                cached = self._cached_masks.get(target)
                if cached and cached[0] == encoded:
                    thumbnail.setIcon(QIcon(cached[1]))
                else:
                    QTimer.singleShot(0, lambda: self.update_mask_thumbnail(layer))
            if layer and layer.get("type") == "adjustment":
                changed = sum(1 for key, value in layer.get("adjustments", {}).items()
                              if value != editor_engine.DEFAULT_ADJUSTMENTS.get(key))
                if changed:
                    summary = QLabel(f"{changed} edits")
                    summary.setObjectName("LayerSectionLabel")
                    summary.setToolTip("Number of non-default adjustments on this layer")
                    layout.addWidget(summary)
        return row

    def _select_mask(self, target):
        self._select(target)
        self._edit_mask()

    def _content_thumbnail(self, target, layer):
        if not self.doc:
            return None
        kind = layer.get("type") if layer else "base"
        if kind in {"base", "image"}:
            path = self.doc.source_path if layer is None else layer.get("path", "")
            key = (kind, path)
        elif kind == "text":
            key = (kind, layer.get("text"), layer.get("font_path"),
                   layer.get("font_size"), tuple(layer.get("fill", ())))
        elif kind == "paint":
            key = (kind, tuple(layer.get("fill", (0, 0, 0, 0))))
        else:
            return None
        if self._cached_content.get(target, (None,))[0] != key:
            preview = None
            if kind in {"base", "image"}:
                reader = QImageReader(path)
                reader.setAutoTransform(True)
                geometry = reader.size()
                if geometry.isValid():
                    reader.setScaledSize(geometry.scaled(28, 28, Qt.KeepAspectRatio))
                    image = reader.read()
                    if not image.isNull():
                        preview = QPixmap.fromImage(image)
            elif kind == "text":
                display = self.doc._text_layer_image(layer)
                display.thumbnail((28, 28))
                preview = pil_to_qpixmap(display)
            else:
                preview = pil_to_qpixmap(Image.new("RGBA", (28, 28), key[1]))
            self._cached_content[target] = (key, preview)
        return self._cached_content[target][1]

    def update_mask_thumbnail(self, layer, mask=None):
        """Cache the small preview and update the existing row."""
        target = layer.get("id")
        thumbnail = self._mask_thumbnails.get(target)
        encoded = layer.get("mask")
        if thumbnail is None or not encoded or not self.doc or not any(
                item is layer for item in self.doc.layers):
            return
        cached = self._cached_masks.get(target)
        if not cached or cached[0] != encoded:
            if mask is None:
                mask = editor_engine._mask_from_text(encoded)
            preview = mask.copy()
            preview.thumbnail((28, 28))
            cached = (encoded, pil_to_qpixmap(preview.convert("RGB")))
            self._cached_masks[target] = cached
        thumbnail.setIcon(QIcon(cached[1]))

    def _sync_detail(self):
        layer = self._selected_layer()
        self.edit_adjustments_btn.setVisible(bool(self.doc) and (
            layer is None or layer.get("type") == "adjustment"))
        self.edit_adjustments_btn.setText(
            "Edit base photo" if layer is None else f"Edit adjustments for {layer.get('name', 'layer')}")
        self.detail.setVisible(layer is not None)
        if not layer:
            return
        self.opacity.blockSignals(True)
        self.opacity.setValue(int(round(float(layer.get("opacity", 1.0)) * 100)))
        source_bound = bool(layer.get("source_adjustment_for"))
        self.opacity.setEnabled(not source_bound)
        self.opacity.blockSignals(False)
        self.opacity_value.setText(str(self.opacity.value()))
        mode = layer.get("blend", "normal")
        if mode in BLEND_MODES:
            self.blend.blockSignals(True)
            self.blend.setCurrentIndex(BLEND_MODES.index(mode))
            self.blend.blockSignals(False)
        self.blend.setEnabled(not source_bound)
        has_mask = bool(layer.get("mask"))
        self.mask_enabled.blockSignals(True)
        self.mask_enabled.setChecked(bool(layer.get("mask_enabled", True)))
        self.mask_enabled.setEnabled(has_mask)
        self.mask_enabled.blockSignals(False)
        self.mask_linked.blockSignals(True)
        self.mask_linked.setChecked(bool(layer.get("mask_linked", True)))
        self.mask_linked.setEnabled(has_mask and layer.get("type") in {"image", "text"})
        self.mask_linked.blockSignals(False)
        self.edit_mask_btn.setEnabled(not source_bound)
        self.fill_colour_btn.setVisible(layer.get("type") == "paint")
        adjustable_feather = bool(
            layer.get("mask_kind") in {"ai-heal-selection", "ai-fill-selection"} and
            (layer.get("ai_heal_source_mask") or layer.get("mask")))
        self.feather_row.setVisible(adjustable_feather)
        if adjustable_feather:
            self.feather.blockSignals(True)
            self.feather.setValue(int(layer.get("ai_heal_feather", 100)))
            self.feather.blockSignals(False)
            self.feather_value.setText(str(self.feather.value()))
        if layer.get("type") == "paint":
            fill = list(layer.get("fill", [0, 0, 0, 0]))
            colour = QColor(*((fill + [0, 0, 0])[:3]))
            self.fill_colour_btn.setStyleSheet(
                f"background:{colour.name()};color:{'#000' if colour.lightness() > 140 else '#fff'}")
        self.copy_mask_btn.setEnabled(has_mask)
        self.paste_mask_btn.setEnabled(not source_bound and self._copied_mask is not None)
        self.refine_group.setVisible(has_mask)
        for key, slider in self.refine_controls.items():
            slider.blockSignals(True); slider.setValue(int(layer.get(key, 0))); slider.blockSignals(False)
        self.transform_btn.setVisible(layer.get("type") in {"image", "text"})

    # --- Actions ------------------------------------------------------------
    def _select(self, target):
        self.host.set_target(target)
        # Selection changes controls, not layer structure. Rebuilding every row
        # here recreated widgets and decoded every mask thumbnail, which made a
        # simple layer click stall for seconds. Update the two row styles and
        # selected detail in place instead.
        for row_target, button in self._row_buttons.items():
            row = button.parentWidget()
            row.setObjectName("LayerRowActive" if row_target == target else "LayerRow")
            row.style().unpolish(row)
            row.style().polish(row)
            row.update()
        self._sync_detail()

    def _set_visibility_icon(self, button, label, visible):
        button.setText("◉" if visible else "⊘")
        action = f"{'Hide' if visible else 'Show'} {label}"
        button.setAccessibleName(action)
        button.setToolTip(action)

    def _toggle_visible(self, target, state):
        layer = None
        for candidate in (self.doc.layers if self.doc else []):
            if candidate.get("id") == target:
                layer = candidate
                break
        if layer is None:
            return
        layer["visible"] = bool(state)
        self.doc.record("Toggle layer visibility")
        self.host.request_render()

    def _add_adjustment(self):
        if not self.doc:
            return
        layer = self.doc.add_adjustment_layer()
        self.host.set_target(layer["id"])
        self.host.after_structure_change()

    def _add_image(self):
        if not self.doc:
            return
        path, _ = QFileDialog.getOpenFileName(
            self, "Add image layer", "",
            "Images (*.jpg *.jpeg *.png *.tif *.tiff *.webp *.bmp)")
        if not path:
            return
        layer = self.doc.add_image_layer(path)
        self.host.set_target(layer["id"])
        self.host.after_structure_change()

    def _add_paint(self):
        if not self.doc:
            return
        layer = self.doc.add_paint_layer()
        self.host.set_target(layer["id"])
        self.host.after_structure_change()

    def _choose_fill_colour(self):
        layer = self._selected_layer()
        if layer is None or layer.get("type") != "paint":
            return
        current = list(layer.get("fill", [0, 0, 0, 0]))
        colour = QColorDialog.getColor(QColor(*((current + [0, 0, 0])[:3])), self,
                                       "Fill blank layer")
        if not colour.isValid():
            return
        layer["fill"] = [colour.red(), colour.green(), colour.blue(), 255]
        self.doc.record("Fill blank layer")
        self.host.after_structure_change()

    def _copy_mask(self):
        layer = self._selected_layer()
        if layer is None or not layer.get("mask"):
            return
        self._copied_mask = {
            "mask": str(layer["mask"]),
            "mask_kind": str(layer.get("mask_kind", "copied")),
        }
        self.paste_mask_btn.setEnabled(True)
        self.host.status.showMessage("Layer mask copied.")

    def _paste_mask(self):
        layer = self._selected_layer()
        if layer is None or self._copied_mask is None:
            return
        layer["mask"] = self._copied_mask["mask"]
        layer["mask_kind"] = self._copied_mask["mask_kind"]
        layer["mask_enabled"] = True
        self.doc.record("Paste layer mask")
        self.host.after_structure_change()
        self.host.status.showMessage("Copied mask pasted as an independent mask.")

    def _refined_mask(self, layer):
        source_text = layer.get("selection_source_mask") or layer.get("mask")
        mask = editor_engine._mask_from_text(source_text)
        grow = int(layer.get("selection_grow", 0))
        smooth = int(layer.get("selection_smooth", 0))
        if grow:
            operation = ImageFilter.MaxFilter if grow > 0 else ImageFilter.MinFilter
            remaining = abs(grow)
            while remaining:
                radius = min(remaining, 25); mask = mask.filter(operation(radius * 2 + 1)); remaining -= radius
        if smooth:
            mask = mask.filter(ImageFilter.MedianFilter(min(49, smooth // 2 * 2 + 1)))
        feather = int(layer.get("selection_feather", 0))
        if feather:
            mask = mask.filter(ImageFilter.GaussianBlur(feather))
        return mask

    def _refine_selection(self, key, value):
        layer = self._selected_layer()
        if not layer or not layer.get("mask"): return
        if not layer.get("selection_source_mask"):
            layer["selection_source_mask"] = layer["mask"]
        layer[key] = int(value)
        layer["mask"] = editor_engine._mask_to_text(self._refined_mask(layer))
        self.update_mask_thumbnail(layer); self.host.request_render(interactive=True)

    def _commit_refinement(self):
        if self._selected_layer() is not None:
            self.doc.record("Refine selection"); self.host.finish_interactive_render()

    def _save_selection(self):
        layer = self._selected_layer()
        if not layer or not layer.get("mask"): return
        name, accepted = QInputDialog.getText(self, "Save selection", "Selection name:")
        if accepted and name.strip():
            self.doc.saved_selections[name.strip()[:100]] = layer["mask"]
            self.doc.record("Save selection"); self.host.status.showMessage(f"Selection saved: {name.strip()}")

    def _load_selection(self):
        layer = self._selected_layer()
        if not layer or not self.doc.saved_selections:
            self.host.status.showMessage("There are no saved selections in this project."); return
        name, accepted = QInputDialog.getItem(self, "Load selection", "Selection:",
                                              sorted(self.doc.saved_selections), 0, False)
        if accepted:
            layer["mask"] = self.doc.saved_selections[name]; layer["mask_enabled"] = True
            layer.pop("selection_source_mask", None)
            for key in ("selection_grow", "selection_smooth", "selection_feather"): layer[key] = 0
            self.doc.record("Load selection"); self.host.after_structure_change()

    def _open_transform(self):
        layer = self._selected_layer()
        if layer and layer.get("type") in {"image", "text"}:
            LayerTransformDialog(self, layer).exec(); self.host.update_title()

    def _add_text(self):
        if not self.doc:
            return
        layer = self.doc.add_text_layer()
        self.host.set_target(layer["id"])
        self.host.after_structure_change()

    def _add_filter(self):
        if self.doc:
            self.host.open_filters()

    def _add_texture(self):
        if self.doc:
            self.host.open_textures()

    def _delete(self):
        index = self._selected_index()
        if index < 0:
            return
        target = self.doc.layers[index]["id"]
        self.doc.layers[:] = [
            layer for layer in self.doc.layers if layer["id"] != target
            and layer.get("source_adjustment_for") != target]
        self.doc.record("Delete layer")
        self.host.after_structure_change()

    def _duplicate(self):
        index = self._selected_index()
        if index < 0:
            return
        selected = self.doc.layers[index]
        source_id = selected.get("source_adjustment_for", selected["id"])
        group = [layer for layer in self.doc.layers
                 if layer["id"] == source_id or layer.get("source_adjustment_for") == source_id]
        if not group or group[0]["id"] != source_id:
            return
        copies = copy.deepcopy(group)
        copy_id = editor_engine._new_layer_id()
        for layer in copies:
            if layer.get("source_adjustment_for"):
                layer["source_adjustment_for"] = copy_id
                layer["id"] = editor_engine._new_layer_id()
            else:
                layer["id"] = copy_id
            layer["name"] = f"{layer.get('name', 'Layer')} copy"
        insertion = self.doc.layers.index(group[-1]) + 1
        self.doc.layers[insertion:insertion] = copies
        self.doc.record("Duplicate layer")
        self.host.set_target(copies[group.index(selected)]["id"])
        self.host.after_structure_change()

    def _layer_groups(self):
        """Keep legacy source adjustments attached to the pixels they edit."""
        groups = {}
        for layer in self.doc.layers:
            group_id = layer.get("source_adjustment_for", layer["id"])
            groups.setdefault(group_id, []).append(layer)
        return groups

    def _drop_layer(self, source, target, above):
        if not self.doc:
            return
        group_for = {layer["id"]: layer.get("source_adjustment_for", layer["id"])
                     for layer in self.doc.layers}
        source = group_for.get(source)
        target = BASE if target == BASE else group_for.get(target)
        if source is None or target is None or source == target:
            return
        groups = self._layer_groups()
        order = list(groups)
        order.remove(source)
        new_index = 0 if target == BASE else order.index(target) + int(above)
        order.insert(new_index, source)
        if order == list(groups):
            return
        self.doc.layers[:] = [layer for group_id in order for layer in groups[group_id]]
        self.doc.record("Reorder layer")
        self.host.after_structure_change()

    def _move_relative(self, direction):
        layer = self._selected_layer()
        if layer is None:
            return
        groups = list(self._layer_groups())
        source = layer.get("source_adjustment_for", layer["id"])
        destination = groups.index(source) + direction
        if 0 <= destination < len(groups):
            self._drop_layer(source, groups[destination], above=direction > 0)

    def _move_up(self):
        self._move_relative(1)

    def _move_down(self):
        self._move_relative(-1)

    def _on_opacity(self, value):
        self.opacity_value.setText(str(value))
        layer = self._selected_layer()
        if layer is not None:
            layer["opacity"] = value / 100.0
            self.host.request_render(interactive=self.opacity.isSliderDown())

    def _commit_opacity(self):
        if self._selected_layer() is not None:
            self.doc.record("Layer opacity")
            self.host.update_title()
            self.host.finish_interactive_render()

    def _on_ai_heal_feather(self, value):
        self.feather_value.setText(str(value))
        layer = self._selected_layer()
        if not layer or not (layer.get("ai_heal_source_mask") or layer.get("mask")):
            return
        if not layer.get("ai_heal_source_mask"):
            # Old repair layers stored only the final mask. Recover the source
            # lazily when Feather is edited, never during simple navigation.
            legacy_mask = editor_engine._mask_from_text(layer["mask"])
            recovered = legacy_mask.point(lambda pixel: 255 if pixel >= 128 else 0)
            layer["ai_heal_source_mask"] = editor_engine._mask_to_text(recovered)
            layer["ai_heal_feather"] = 100
        self._pending_feather = (layer.get("id"), int(value))
        self._feather_changed = True
        self._feather_timer.start()

    def _apply_pending_ai_heal_feather(self):
        pending = self._pending_feather
        self._pending_feather = None
        if not pending or not self.doc:
            return
        layer_id, value = pending
        layer = next((candidate for candidate in self.doc.layers
                      if candidate.get("id") == layer_id), None)
        if not layer or not layer.get("ai_heal_source_mask"):
            return
        source = editor_engine._mask_from_text(layer["ai_heal_source_mask"])
        layer["ai_heal_feather"] = int(value)
        layer["mask"] = editor_engine._mask_to_text(
            gemini_image_edit.blend_mask(source, value / 100.0))
        if self.host.active_target == layer_id:
            self.update_mask_thumbnail(layer)
        self.host.request_render()

    def _commit_ai_heal_feather(self):
        self._feather_timer.stop()
        self._apply_pending_ai_heal_feather()
        layer = self._selected_layer()
        if layer and layer.get("ai_heal_source_mask") and self._feather_changed:
            self._feather_changed = False
            self.doc.record("AI Heal feather")
            self.host.update_title()

    def _on_blend(self, index):
        layer = self._selected_layer()
        if layer is not None and 0 <= index < len(BLEND_MODES):
            layer["blend"] = BLEND_MODES[index]
            self.doc.record("Layer blend mode")
            self.host.request_render()
            self.host.update_title()

    def _toggle_mask_enabled(self, enabled):
        layer = self._selected_layer()
        if layer is None or not layer.get("mask"):
            return
        layer["mask_enabled"] = bool(enabled)
        self.doc.record("Toggle layer mask")
        self.host.request_render()
        self.rebuild()

    def _toggle_mask_linked(self, linked):
        layer = self._selected_layer()
        if layer is None or not layer.get("mask"):
            return
        layer["mask_linked"] = bool(linked)
        self.doc.record("Link layer mask" if linked else "Unlink layer mask")
        self.host.request_render()

    def _edit_mask(self):
        if self._selected_layer() is None:
            return
        self.host._activate_canvas_mask_tool("brush")

    def _rename(self):
        layer = self._selected_layer()
        if layer is None:
            return
        name, accepted = QInputDialog.getText(
            self, "Rename layer", "Layer name:", text=str(layer.get("name") or "Layer"))
        if not accepted or not name.strip():
            return
        layer["name"] = name.strip()
        self.doc.record("Rename layer")
        self.rebuild()
        self.host.target_label.setText(f"Editing: {layer['name']}")
        self.host.update_title()

# ===== SNAPSMACK EOF =====
