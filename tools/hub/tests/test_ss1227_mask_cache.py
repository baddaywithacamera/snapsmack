"""Regression tests for SS-1227: cached mask identity digest and brush wash overlay."""

import base64
from pathlib import Path
import sys

from PIL import Image
from PySide6.QtCore import QPoint
from PySide6.QtWidgets import QApplication

HUB_DIR = Path(__file__).resolve().parents[1]
SHARED_DIR = HUB_DIR.parent / "_shared"
for _d in (SHARED_DIR, HUB_DIR):
    if str(_d) not in sys.path:
        sys.path.insert(0, str(_d))

import editor_engine  # noqa: E402
import render_graph  # noqa: E402
from slapper_qt import mask_brush  # noqa: E402


def test_mask_digest_caches_and_preserves_layer_identity(monkeypatch):
    render_graph._MASK_DIGEST_CACHE.clear()
    render_graph._mask_digest_bytes = 0
    calls = 0
    real_sha256 = render_graph.hashlib.sha256

    def counted_sha256(*args, **kwargs):
        nonlocal calls
        calls += 1
        return real_sha256(*args, **kwargs)

    monkeypatch.setattr(render_graph.hashlib, "sha256", counted_sha256)

    mask_a = base64.b64encode(b"mask-a" * 1000).decode("ascii")
    mask_b = base64.b64encode(b"mask-b" * 1000).decode("ascii")
    layer_a = {"name": "Exposure", "kind": "adjust", "enabled": True, "mask": mask_a}
    layer_b = {"name": "Exposure", "kind": "adjust", "enabled": True, "mask": mask_b}

    id_a1 = render_graph.stable_identity(editor_engine.EditorDocument._graph_layer_identity(layer_a))
    # First call hashes mask_a once plus stable_identity's small JSON digest.
    calls_after_first = calls
    id_a2 = render_graph.stable_identity(editor_engine.EditorDocument._graph_layer_identity(layer_a))
    # Second call hits mask_digest cache (only stable_identity hashes the small JSON).
    assert id_a1 == id_a2
    assert calls - calls_after_first == 1

    id_b = render_graph.stable_identity(editor_engine.EditorDocument._graph_layer_identity(layer_b))
    assert id_b != id_a1


def test_mask_brush_overlay_cached_until_mask_mutates(monkeypatch):
    app = QApplication.instance() or QApplication([])
    canvas = mask_brush.MaskBrushCanvas()
    canvas.load(Image.new("RGB", (120, 90), (120, 120, 120)))

    rebuilds = 0
    real_red_wash = mask_brush.red_wash

    def counted_red_wash(mask_pil, tint_white):
        nonlocal rebuilds
        rebuilds += 1
        return real_red_wash(mask_pil, tint_white)

    monkeypatch.setattr(mask_brush, "red_wash", counted_red_wash)

    canvas.fill(False)
    first = canvas._tint_overlay()
    second = canvas._tint_overlay()
    assert first is not None
    assert second is first
    assert rebuilds == 1

    canvas._paint_at(QPoint(30, 30))
    third = canvas._tint_overlay()
    assert third is not first
    assert rebuilds == 2

    canvas.fill(False)
    fourth = canvas._tint_overlay()
    assert fourth is not third
    assert rebuilds == 3

    canvas.sync_mask(Image.new("L", (120, 90), 128))
    fifth = canvas._tint_overlay()
    assert fifth is not fourth
    assert rebuilds == 4
# ===== SNAPSMACK EOF =====
