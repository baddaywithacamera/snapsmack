"""SS-2132. A draft saved before see-through parts became white still holds the
black thumbnails, and COLD SNAP kept them because nothing about the photo had
changed. They are made once more. An ordinary JPEG photo is not.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
import sys

from PIL import Image

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import sumna_offline as O                            # noqa: E402


def saved_earlier(path):
    """A draft image as the earlier program left it."""
    im = O.DraftImage(local_path=str(path), filename=os.path.basename(str(path)))
    assert O.generate_image_thumbs(im)
    st = os.stat(im.local_path)
    im.thumb_params = "|".join(str(v) for v in (
        os.path.abspath(im.local_path), st.st_mtime_ns, st.st_size,
        im.focus_x, im.focus_y, im.zoom, 400, 900))
    Image.new("RGB", (400, 400), (0, 0, 0)).save(im.thumb_square)
    return im


def draft(im):
    return O.Draft(draft_id="d", kind=O.KIND_GRAM_TRIGRAM, mode=O.MODE_GRAM, images=[im])


def test_a_see_through_photo_is_done_again_once(tmp_path):
    path = tmp_path / "logo.png"
    Image.new("RGBA", (500, 500), (0, 0, 0, 0)).save(path)
    im = saved_earlier(path)
    assert not O.image_thumbs_current(im)
    O.generate_draft_thumbs(draft(im))
    with Image.open(im.thumb_square) as thumb:
        assert min(thumb.convert("RGB").getpixel((200, 200))) > 249
    assert O.image_thumbs_current(im), "it would be made again every time"


def test_an_ordinary_photo_is_left_alone(tmp_path):
    path = tmp_path / "photo.JPG"
    Image.new("RGB", (500, 500), (90, 120, 30)).save(path)
    assert O.image_thumbs_current(saved_earlier(path))


# ===== SNAPSMACK EOF =====
