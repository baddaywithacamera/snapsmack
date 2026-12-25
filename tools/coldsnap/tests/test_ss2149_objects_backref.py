"""SS-2149: the inline-object painter must not hold its canvas in a cycle.

BiggieCanvas creates ``_Objects(self)``, a Qt child the canvas keeps alive, and
``_Objects`` used to keep ``self.canvas = canvas``. That made
canvas -> _Objects -> canvas a reference cycle, so a dropped parentless canvas
waited for Python's cycle collector. The collector can run on a worker thread
(the Drafts worker), which then deleted a QWidget off the GUI thread.

These tests check, with the collector switched off, that a dropped canvas is
freed by reference counting alone; that a DEBUG_SAVEALL collection finds no
canvas or painter left in a cycle; and that painting and sizing are unchanged,
by rendering the same documents through the current painter and through a
verbatim copy of the old strong back-reference and comparing every pixel.
"""

import gc
import os
import sys
import time
import weakref

import pytest
from PIL import Image
from PySide6.QtCore import QObject, QSize, QTimer, Signal
from PySide6.QtGui import QPixmap, QPyTextObject, QTextCursor, QTextFormat
from PySide6.QtWidgets import QApplication

sys.path.insert(0, os.path.dirname(os.path.dirname(__file__)))

from coldsnap_qt import canvas as canvas_mod
from coldsnap_qt.canvas import OBJ_TYPE, BiggieCanvas, _Objects


def _app():
    return QApplication.instance() or QApplication([])


class _OldObjects(_Objects):
    """The painter as it was before SS-2149: a strong back-reference.

    ``canvas = None`` shadows the new read-only property so the verbatim old
    assignment below lands in the instance dictionary, as it used to.
    """

    canvas = None

    def __init__(self, canvas):
        # verbatim from bbebdafd1 canvas.py _Objects.__init__
        QPyTextObject.__init__(self, canvas)
        self.canvas = canvas


class _gc_off:
    def __enter__(self):
        self.was = gc.isenabled()
        gc.disable()
        return self

    def __exit__(self, *exc):
        if self.was:
            gc.enable()
        return False


def _shown_canvas(blocks=None):
    app = _app()
    cv = BiggieCanvas()
    cv.resize(800, 600)
    cv.show()
    app.processEvents()
    if blocks is not None:
        cv.from_blocks(blocks)
        app.processEvents()
    return cv


_BLOCKS_PLAIN = [
    {"type": "para", "text": "Before the objects."},
    {"type": "hr"},
    {"type": "spacer", "px": 30},
    {"type": "para", "text": "After the objects."},
]


# ── (a) guard: freed by reference counting ───────────────────────────────────
def test_dropped_parentless_canvas_is_freed_by_refcount_without_gc():
    app = _app()
    gc.collect()
    with _gc_off():
        cv = _shown_canvas(_BLOCKS_PLAIN)
        assert cv.parent() is None
        canvas_ref = weakref.ref(cv)
        objects_ref = weakref.ref(cv._objects)
        assert cv._objects.canvas is cv
        cv.hide()
        app.processEvents()
        del cv
        alive = canvas_ref()
        holders = []
        if alive is not None:
            holders = [type(h).__name__ for h in gc.get_referrers(alive)]
            del alive
        assert canvas_ref() is None, (
            "a dropped parentless BiggieCanvas must be freed by reference "
            f"counting, without gc.collect(); still referenced by {holders}")
        assert objects_ref() is None


def test_objects_holds_no_strong_reference_to_its_canvas():
    cv = _shown_canvas()
    try:
        objs = cv._objects
        assert "canvas" not in vars(objs)
        assert not any(v is cv for v in vars(objs).values())
        assert objs.canvas is cv
        assert objs.parent() is cv
    finally:
        cv.hide()


# ── (b) no cycle left for the collector ──────────────────────────────────────
def test_dropping_a_canvas_leaves_no_canvas_or_painter_for_the_collector():
    app = _app()
    gc.collect()
    old_flags = gc.get_debug()
    with _gc_off():
        cv = _shown_canvas(_BLOCKS_PLAIN)
        cv.hide()
        app.processEvents()
        del cv
        gc.set_debug(gc.DEBUG_SAVEALL)
        try:
            gc.collect()
            found = [type(o).__name__ for o in gc.garbage
                     if isinstance(o, (BiggieCanvas, _Objects))]
        finally:
            gc.set_debug(old_flags)
            gc.garbage.clear()
    assert found == []


# ── behaviour with a dead canvas: the pixmap callback still returns quietly ─
def test_late_pixmap_callback_after_canvas_is_gone_returns_quietly(tmp_path):
    app = _app()
    photo = tmp_path / "late.png"
    Image.new("RGB", (64, 48), (10, 120, 200)).save(photo)

    captured = []

    class _HoldingLoader:
        def request(self, path, bucket, cb):
            captured.append(cb)
            return True

    cv = _shown_canvas()
    cv._mosaic_loader = _HoldingLoader()
    objs = cv._objects
    assert objs._cached_cell_pixmap(str(photo), QSize(40, 40)) is None
    assert len(captured) == 1
    cv.hide()
    app.processEvents()
    canvas_ref = weakref.ref(cv)
    del cv
    assert canvas_ref() is None
    assert objs.canvas is None
    # A decode finishing after the editor closed must not raise.
    captured[0](QPixmap(str(photo)))


def test_live_pixmap_callback_still_schedules_one_repaint(tmp_path):
    app = _app()
    photo = tmp_path / "live.png"
    Image.new("RGB", (64, 48), (200, 120, 10)).save(photo)
    captured = []

    class _HoldingLoader:
        def request(self, path, bucket, cb):
            captured.append(cb)
            return True

    cv = _shown_canvas()
    try:
        cv._mosaic_loader = _HoldingLoader()
        assert cv._objects._cached_cell_pixmap(str(photo), QSize(40, 40)) is None
        captured[0](QPixmap(str(photo)))
        assert cv._mosaic_repaint_pending is True
        deadline = time.monotonic() + 2
        while cv._mosaic_repaint_pending and time.monotonic() < deadline:
            app.processEvents()
        assert cv._mosaic_repaint_pending is False
    finally:
        cv.hide()


# ── (c) equivalence: same pixels and sizes as the old strong reference ──────
def _documents(tmp_path):
    paths = {}
    for name, rgb, size in (
        ("a", (200, 40, 40), (1200, 800)),
        ("b", (40, 200, 40), (800, 1200)),
        ("c", (40, 40, 200), (1000, 1000)),
        ("sig", (20, 20, 20), (480, 160)),
    ):
        p = tmp_path / f"{name}.png"
        Image.new("RGB", size, rgb).save(p)
        paths[name] = str(p)
    assets = {"ua": paths["a"], "ub": paths["b"], "uc": paths["c"]}
    docs = {
        "text-and-rules": _BLOCKS_PLAIN,
        "mosaic": [
            {"type": "para", "text": "Mosaic follows."},
            {"type": "mosaic", "order": ["ua", "ub", "uc"], "layout": "asymmetric"},
            {"type": "para", "text": "Mosaic above."},
        ],
        "images": [
            {"type": "image", "asset_uuid": "ua", "width_ratio": 1.0},
            {"type": "image", "asset_uuid": "ub", "size": "wall", "align": "left"},
            {"type": "image", "asset_uuid": "u-missing", "width_ratio": 0.5},
        ],
        "signature-spacer-hr": [
            {"type": "para", "text": "Signed."},
            {"type": "signature"},
            {"type": "spacer", "px": 64},
            {"type": "hr"},
        ],
        "missing-mosaic": [
            {"type": "mosaic", "order": ["u-gone"], "layout": "asymmetric"},
        ],
    }
    return paths, assets, docs


class _RowMosaicBrowser(QObject):
    """Stands in for the QtWebEngine mosaic measurer (no browser in this test):
    lays the photographs out in one row and answers asynchronously, as the real
    one does, so the canvas's own cache-and-repaint path runs unchanged."""

    geometry_ready = Signal(dict)
    failed = Signal(str)

    def __init__(self, parent=None, measure_only=False):
        super().__init__(parent)

    def set_mosaic(self, images, layout, gap, weights, width, mirrors=(), emphasis="natural"):
        n = max(1, len(images))
        w = (width - gap * (n - 1)) / n
        items = [{"id": i, "x": (i - 1) * (w + gap), "y": 0.0, "width": w, "height": 180.0}
                 for i in range(1, len(images) + 1)]
        geometry = {"items": items, "height": 180.0}
        QTimer.singleShot(0, lambda: self.geometry_ready.emit(geometry))


def _prepare(cv, paths, assets, blocks):
    cv.set_assets(assets)
    cv.signature_default = lambda: 7
    cv.signature_preview_path = lambda _image_id: paths["sig"]
    cv.from_blocks(blocks)


def _object_sizes(cv):
    doc = cv.document()
    layout = doc.documentLayout()
    sizes = []
    block = doc.begin()
    while block.isValid():
        it = block.begin()
        while not it.atEnd():
            frag = it.fragment()
            fmt = frag.charFormat()
            if fmt.objectType() == OBJ_TYPE:
                pos = frag.position()
                handler = cv._objects
                s = handler.intrinsicSize(doc, pos, fmt)
                sizes.append((pos, fmt.property(canvas_mod.PROP_KIND), s.width(), s.height()))
            it += 1
        block = block.next()
    return sizes, layout.documentSize()


def _settle(app, cvs, seconds=3.0):
    """Paint until the off-thread photo decodes have all landed."""
    deadline = time.monotonic() + seconds
    last = None
    stable = 0
    while time.monotonic() < deadline:
        for cv in cvs:
            cv.viewport().repaint()
        app.processEvents()
        now = tuple(cv.viewport().grab().toImage() for cv in cvs)
        stable = stable + 1 if now == last else 0
        last = now
        if stable >= 5:
            return
        time.sleep(0.02)


@pytest.mark.parametrize("doc_name", ["text-and-rules", "mosaic", "images",
                                      "signature-spacer-hr", "missing-mosaic"])
def test_painting_and_sizing_match_the_old_strong_reference(tmp_path, monkeypatch, doc_name):
    app = _app()
    monkeypatch.setattr(canvas_mod, "MosaicBrowser", _RowMosaicBrowser)
    paths, assets, docs = _documents(tmp_path)
    blocks = docs[doc_name]

    new_cv = _shown_canvas()
    old_cv = _shown_canvas()
    old = _OldObjects(old_cv)
    try:
        assert vars(old)["canvas"] is old_cv  # really the old strong reference
        old_cv._objects = old
        old_cv.document().documentLayout().registerHandler(OBJ_TYPE, old)
        for cv in (new_cv, old_cv):
            _prepare(cv, paths, assets, blocks)
        app.processEvents()
        _settle(app, (new_cv, old_cv))

        new_sizes, new_doc_size = _object_sizes(new_cv)
        old_sizes, old_doc_size = _object_sizes(old_cv)
        assert new_sizes, f"{doc_name}: the document must contain inline objects"
        assert new_sizes == old_sizes
        assert new_doc_size == old_doc_size
        assert new_cv._objects._width(new_cv.document()) == old._width(old_cv.document())

        new_img = new_cv.viewport().grab().toImage()
        old_img = old_cv.viewport().grab().toImage()
        assert new_img.size() == old_img.size()
        assert new_img == old_img, f"{doc_name}: pixels differ from the old painter"
        if doc_name in ("mosaic", "images"):
            # The photographs really painted (not two identical placeholders).
            seen = {new_img.pixelColor(x, y).getRgb()[:3]
                    for x in range(0, new_img.width(), 8)
                    for y in range(0, new_img.height(), 8)}
            assert (200, 40, 40) in seen, f"{doc_name}: photograph a did not paint"
        if doc_name == "mosaic":
            assert new_cv._inline_mosaic_hits.keys() == old_cv._inline_mosaic_hits.keys()
            assert new_cv._inline_mosaic_hits, "the mosaic must have painted its hit map"
    finally:
        # Break the verbatim old cycle by hand so this test leaves nothing for
        # the collector to free on another thread.
        vars(old).pop("canvas", None)
        for cv in (new_cv, old_cv):
            cv.hide()
        app.processEvents()

# ===== SNAPSMACK EOF =====
