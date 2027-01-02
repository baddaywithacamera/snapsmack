"""SS-2132. A thumbnail is a JPEG, which has no see-through parts. A photo that
has some showed black there, or a colour hidden in the file. They are white now.
The photo that is sent is never touched.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import hashlib
import os
import sys

import pytest
from PIL import Image

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import snap_thumbs                                   # noqa: E402


def made(tmp_path, im, name="photo.png", **save):
    path = str(tmp_path / name)
    im.save(path, **save)
    with open(path, "rb") as f:
        before = hashlib.sha256(f.read()).hexdigest()
    got = snap_thumbs.generate_thumbs(path, include_medium=True)
    with open(path, "rb") as f:
        assert hashlib.sha256(f.read()).hexdigest() == before, "the photo itself changed"
    return [Image.open(got[k]).convert("RGB") for k in ("sq_path", "asp_path", "med_path")]


def near(pixel, want):
    return all(abs(a - b) <= 6 for a, b in zip(pixel, want))


def half_clear(mode):
    """Left half clear over a hidden colour, right half solid blue."""
    im = Image.new("RGBA", (400, 400), (200, 0, 120, 0))
    im.paste((20, 40, 200, 255), (200, 0, 400, 400))
    return im if mode == "RGBA" else im.convert(mode)


@pytest.mark.parametrize("name", ["photo.png", "photo.webp"])
def test_clear_parts_are_white_and_solid_parts_keep_their_colour(tmp_path, name):
    for thumb in made(tmp_path, half_clear("RGBA"), name, **({"lossless": True} if name.endswith("webp") else {})):
        w, h = thumb.size
        assert near(thumb.getpixel((w // 4, h // 2)), (255, 255, 255))
        assert near(thumb.getpixel((w * 3 // 4, h // 2)), (20, 40, 200))


def test_half_see_through_is_half_way_to_white(tmp_path):
    for thumb in made(tmp_path, Image.new("RGBA", (400, 400), (0, 0, 0, 128))):
        assert near(thumb.getpixel((100, 100)), (127, 127, 127))


def test_grey_and_indexed_pictures_too(tmp_path):
    for thumb in made(tmp_path, Image.new("LA", (400, 400), (0, 0))):
        assert near(thumb.getpixel((100, 100)), (255, 255, 255))
    indexed = Image.new("P", (400, 400), 0)
    indexed.putpalette([0, 0, 0, 20, 40, 200])
    for thumb in made(tmp_path, indexed, transparency=0):
        assert near(thumb.getpixel((100, 100)), (255, 255, 255))


def test_an_ordinary_black_photo_stays_black(tmp_path):
    for thumb in made(tmp_path, Image.new("RGB", (400, 400), (0, 0, 0)), "photo.jpg"):
        assert near(thumb.getpixel((100, 100)), (0, 0, 0))


def test_a_thumbnail_that_can_be_see_through_still_is(tmp_path):
    """The single-photo composer keeps the photo's own format."""
    path = str(tmp_path / "photo.png")
    half_clear("RGBA").save(path)
    got = snap_thumbs.generate_thumbs(path, preserve_format=True)
    with Image.open(got["sq_path"]) as thumb:
        assert thumb.mode == "RGBA" and thumb.getpixel((100, 200))[3] == 0


# ===== SNAPSMACK EOF =====
