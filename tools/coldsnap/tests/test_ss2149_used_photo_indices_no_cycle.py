"""SS-2149: _used_photo_indices leaves no reference cycle behind.

TakeMode._used_photo_indices defines a nested walk() that calls itself. Until
SS-2149 that made a cycle on every call: walk -> its closure cell -> walk. The
cycle also held _claim, and _claim's closure holds the TakeMode itself, so a
TakeMode that had ever counted its placed photos could only be freed by
Python's cycle collector, which may run on any thread, including a worker
thread. That crashed COLD SNAP's test run during SS-2145.

The fix empties walk's cell when the method finishes. These tests show:

* with the cycle collector switched off, a call adds no closure cell pointing
  at the TakeMode and leaves nothing for gc.collect() to find (control: both fail on
  4600315ca, where each call leaves 12 objects in a cycle, including a cell
  holding the TakeMode);
* the return value is the same as the pre-fix implementation, copied below
  verbatim, for a spread of inputs.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
"""

import gc
import os
import sys
import types

import pytest
from PySide6.QtCore import QSettings
from PySide6.QtWidgets import QApplication

_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if _ROOT not in sys.path:
    sys.path.insert(0, _ROOT)

import sumna_offline as O  # noqa: E402
from coldsnap_qt.mode_take import TakeMode  # noqa: E402


def _app():
    return QApplication.instance() or QApplication([])


@pytest.fixture
def mode(tmp_path):
    """A real TakeMode whose QSettings live in tmp_path, not the registry."""
    _app()
    old_format = QSettings.defaultFormat()
    QSettings.setPath(QSettings.IniFormat, QSettings.UserScope, str(tmp_path / "qsettings"))
    QSettings.setDefaultFormat(QSettings.IniFormat)
    take = TakeMode(lambda: {"url": "https://example.test"})
    try:
        take._bucket = [
            O.DraftImage(local_path="C:/photos/one.jpg", filename="one.jpg",
                         asset_uuid="asset-one"),
            O.DraftImage(local_path="C:/photos/two.jpg", filename="two.jpg",
                         asset_uuid="asset-two"),
            O.DraftImage(local_path="", filename="three.jpg",
                         asset_uuid="asset-three", remote_image_id=4242),
            O.DraftImage(local_path="C:/photos/four.jpg", filename="four.jpg",
                         asset_uuid="asset-four"),
            O.DraftImage(local_path="C:/photos/five.jpg", filename="five.jpg",
                         asset_uuid="asset-five"),
        ]
        yield take
    finally:
        take.close()
        QSettings.setDefaultFormat(old_format)


_NESTED = [
    {"type": "image", "img_id": "asset:asset-one", "asset_uuid": "asset-one",
     "size": "full", "align": "center"},
    {"type": "columns", "ratio": "equal", "cols": [[
        {"type": "mosaic", "order": ["asset-two", "bucket:4"], "layout": "asymmetric"},
    ], [
        {"type": "image", "img_id": "g4242", "size": "full", "align": "center"},
    ]]},
]


def _old_used_photo_indices(self, *, include_images: bool = True, keep=None):
    """The implementation at 4600315ca, copied verbatim as the reference."""
    uuid_to_index = {str(image.asset_uuid): index
                     for index, image in enumerate(self._bucket)}
    remote_to_index = {str(image.remote_image_id): index
                       for index, image in enumerate(self._bucket)
                       if getattr(image, "remote_image_id", 0)}
    used = set()

    def _claim(identity):
        key = str(identity or "").strip()
        if key in uuid_to_index:
            used.add(uuid_to_index[key])
        elif key.startswith("asset:") and key[6:] in uuid_to_index:
            used.add(uuid_to_index[key[6:]])
        elif key.startswith("bucket:") and key[7:].isdigit():
            pos = int(key[7:])
            if 1 <= pos <= len(self._bucket):
                used.add(pos - 1)
        elif key.isdigit() and 1 <= int(key) <= len(self._bucket):
            used.add(int(key) - 1)

    def walk(node):
        """Mosaics and images can sit inside a columns block, so recurse."""
        if isinstance(node, dict):
            kind = node.get("type")
            if kind == "mosaic":
                order = node.get("order") or []
                if not order:
                    return
                for identity in order:
                    _claim(identity)
            elif include_images and kind == "image":
                if node.get("asset_uuid"):
                    _claim(node.get("asset_uuid"))
                elif node.get("img_id"):
                    key = str(node["img_id"]).removeprefix("g")
                    if key in remote_to_index:
                        used.add(remote_to_index[key])
                    elif not key.isdigit():
                        _claim(key)
            for value in node.values():
                walk(value)
        elif isinstance(node, (list, tuple)):
            for value in node:
                walk(value)

    try:
        walk(self.body.authoring_blocks())
    except Exception:
        return set()

    return used - set(keep or [])


# Raw structures handed straight to the walker, so nothing normalises them
# away first: tuples, deep nesting, every identity spelling _claim accepts,
# out-of-range positions, an empty mosaic whose children must be skipped.
_RAW_INPUTS = [
    [],
    _NESTED,
    [{"type": "mosaic", "order": [1, "2", " 3 ", "bucket:5", "bucket:9", "0", "asset:asset-four",
                                  "nope", None, ""]}],
    ({"type": "columns", "cols": ([{"type": "mosaic", "order": ("asset-five",)}],
                                  [{"type": "image", "img_id": "g4242"}])},),
    [{"type": "mosaic", "order": [], "inner": {"type": "mosaic", "order": ["asset-one"]}}],
    [{"type": "image", "img_id": "17"}, {"type": "image", "img_id": "bucket:2"},
     {"type": "image", "img_id": "asset:asset-three"}, {"type": "image"}],
    [{"type": "text", "html": "x", "nested": [{"wrap": {"type": "mosaic", "order": ["asset-two"]}}]}],
]
_OPTIONS = [
    {},
    {"include_images": False},
    {"keep": [0]},
    {"keep": {1, 3}, "include_images": True},
    {"keep": None, "include_images": False},
]


def _orphans_from_the_method():
    """Objects only gc.collect() can free that the method left behind."""
    gc.set_debug(gc.DEBUG_SAVEALL)
    try:
        gc.collect()
        found = [obj for obj in gc.garbage
                 if isinstance(obj, types.FunctionType)
                 and "_used_photo_indices" in obj.__qualname__]
        count = len(gc.garbage)
        gc.garbage.clear()
    finally:
        gc.set_debug(0)
    return count, found


def _cells_holding(obj):
    """Closure cells currently pointing at obj, keyed by id.

    TakeMode's own constructor already wires closures that capture it, so the
    measure is the cells a call ADDS, not an absolute zero.
    """
    return {id(ref): ref for ref in gc.get_referrers(obj) if type(ref).__name__ == "cell"}


def _new_cells(before, obj):
    return [cell for key, cell in _cells_holding(obj).items() if key not in before]


def test_a_call_leaves_no_cycle_holding_the_take_mode(mode):
    mode.body.biggie.from_blocks(_NESTED)
    gc.collect()
    was_enabled = gc.isenabled()
    gc.disable()
    try:
        before = _cells_holding(mode)
        result = mode._used_photo_indices()
        assert result == {0, 1, 2, 3}
        mode._used_photo_indices(include_images=False)

        # Before gc.collect() runs: no closure cell still points at the mode.
        assert _new_cells(before, mode) == [], (
            "a closure cell from _used_photo_indices still holds the TakeMode; "
            "only the cycle collector could free it"
        )
        # And the collector has nothing of the method's to clean up.
        count, functions = _orphans_from_the_method()
        assert functions == [], [f.__qualname__ for f in functions]
        assert count == 0
    finally:
        if was_enabled:
            gc.enable()


def test_the_error_path_leaves_no_cycle_either(mode, monkeypatch):
    def broken():
        raise RuntimeError("authoring_blocks failed")

    monkeypatch.setattr(mode.body, "authoring_blocks", broken)
    gc.collect()
    was_enabled = gc.isenabled()
    gc.disable()
    try:
        before = _cells_holding(mode)
        assert mode._used_photo_indices() == set()
        assert _new_cells(before, mode) == []
        count, functions = _orphans_from_the_method()
        assert functions == [] and count == 0
    finally:
        if was_enabled:
            gc.enable()


@pytest.mark.parametrize("blocks", _RAW_INPUTS)
@pytest.mark.parametrize("options", _OPTIONS)
def test_return_value_matches_the_old_implementation(mode, monkeypatch, blocks, options):
    monkeypatch.setattr(mode.body, "authoring_blocks", lambda: blocks)
    expected = _old_used_photo_indices(mode, **options)
    assert mode._used_photo_indices(**options) == expected


def test_return_value_matches_through_the_real_editor(mode):
    mode.body.biggie.from_blocks(_NESTED)
    for options in _OPTIONS:
        assert mode._used_photo_indices(**options) == _old_used_photo_indices(mode, **options)
    assert mode._used_photo_indices() == {0, 1, 2, 3}


def test_a_failing_editor_still_returns_an_empty_set(mode, monkeypatch):
    def broken():
        raise ValueError("no blocks")

    monkeypatch.setattr(mode.body, "authoring_blocks", broken)
    assert mode._used_photo_indices() == set() == _old_used_photo_indices(mode)


# ===== SNAPSMACK EOF =====
