"""
SS-1422. The desktop thumbnailer must make what the site makes itself.

The site's sizes are read from core/constants.php, not copied here, so this
test follows the site if those numbers ever change. Its rule, from
core/thumb-generator.php: the square is SNAPSMACK_THUMB_SQUARE on each side;
the aspect thumbnail is at most SNAPSMACK_THUMB_ASPECT_LONG on its longest
side, and a photo already within that keeps its own size (never enlarged).

Before this fix the helper defaulted to 300/600 and enlarged small photos.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import os
import re
import sys

import pytest
from PIL import Image

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", "..", ".."))
sys.path.insert(0, os.path.abspath(os.path.join(HERE, "..")))

import snap_thumbs  # noqa: E402


def _site_constant(name: str) -> int:
    with open(os.path.join(REPO, "core", "constants.php"), encoding="utf-8") as fh:
        text = fh.read()
    m = re.search(r"define\(\s*'" + name + r"'\s*,\s*(\d+)\s*\)", text)
    assert m, f"{name} not found in core/constants.php"
    return int(m.group(1))


SQUARE = _site_constant("SNAPSMACK_THUMB_SQUARE")
ASPECT = _site_constant("SNAPSMACK_THUMB_ASPECT_LONG")


def _site_aspect(w: int, h: int) -> tuple:
    if w <= ASPECT and h <= ASPECT:
        return (w, h)
    if w >= h:
        return (ASPECT, int(round(h * (ASPECT / w))))
    return (int(round(w * (ASPECT / h))), ASPECT)


@pytest.mark.parametrize("w,h", [
    (4000, 2667),   # wide
    (2667, 4000),   # tall
    (3000, 3000),   # square
    (640, 427),     # smaller than the limit: must not be enlarged
    (900, 600),     # exactly at the limit
    (901, 300),     # one pixel over
])
def test_default_sizes_are_the_sites(tmp_path, w, h):
    src = tmp_path / "photo.jpg"
    Image.new("RGB", (w, h), (120, 90, 60)).save(src, "JPEG")
    res = snap_thumbs.generate_thumbs(str(src))
    assert res is not None
    with Image.open(res["sq_path"]) as sq:
        assert sq.size == (SQUARE, SQUARE)
    with Image.open(res["asp_path"]) as asp:
        assert asp.size == _site_aspect(w, h)
    assert (res["width"], res["height"]) == (w, h)


def test_a_small_photo_is_never_enlarged_at_any_limit(tmp_path):
    src = tmp_path / "small.jpg"
    Image.new("RGB", (320, 200), (10, 20, 30)).save(src, "JPEG")
    res = snap_thumbs.generate_thumbs(str(src), asp_max=400)
    with Image.open(res["asp_path"]) as asp:
        assert asp.size == (320, 200)
# ===== SNAPSMACK EOF =====
