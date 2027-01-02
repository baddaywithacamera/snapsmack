"""An imported photo carries only the copyright its owner typed.

SNAPSMACK_EOF_HEADER
    # ===== SNAPSMACK EOF =====
"""
import sys
from pathlib import Path

import piexif
import pytest
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import poster


@pytest.mark.parametrize("kind", ["jpg", "png"])
@pytest.mark.parametrize("typed,written", [
    ("", None),
    ("   ", None),
    ("© Cordwainer Bird", "© Cordwainer Bird".encode("utf-8")),
])
def test_the_photo_names_nobody_else(tmp_path, kind, typed, written):
    source = tmp_path / ("photo." + kind)
    Image.new("RGB", (40, 30), "red").save(source)
    path, _, _, _, exif_ok = poster.prepare_image(
        str(source), str(tmp_path), 1, 1, copyright_text=typed, title="A title", tags="#rust")
    assert exif_ok
    first = piexif.load(path)["0th"]
    assert first.get(piexif.ImageIFD.Copyright) == written
    assert piexif.ImageIFD.Artist not in first
    assert first[piexif.ImageIFD.ImageDescription] == b"A title"


# ===== SNAPSMACK EOF =====
