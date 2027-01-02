"""COLD TAKE non-destructive selected-photo edit checks.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""

import hashlib
import os
import sys
import tempfile
from pathlib import Path
from unittest.mock import patch

from PIL import Image, ImageCms
from PIL.TiffImagePlugin import IFDRational

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import sumna_offline as O  # noqa: E402
import sumna_resize  # noqa: E402
from sumna_post import _upload_ready  # noqa: E402
import snap_location  # noqa: E402
from coldsnap_qt.photo_edits import render_non_destructive  # noqa: E402


def digest(path):
    return hashlib.sha256(Path(path).read_bytes()).hexdigest()


def check_transparent_exports(folder, profile):
    exif = Image.Exif()
    exif[0x010F] = "Fixture camera"
    exif[0x8825] = {
        1: "N", 2: tuple(IFDRational(n, 1) for n in (45, 30, 0)),
        3: "W", 4: tuple(IFDRational(n, 1) for n in (115, 30, 0)),
    }
    rgba = Image.new("RGBA", (80, 40), (255, 0, 0, 0))
    rgba.paste((0, 0, 255, 255), (40, 0, 80, 40))
    for name, fixture, save_options in (
        ("rgba", rgba, {}),
        ("indexed", rgba.convert("P", colors=2), {"transparency": 0}),
    ):
        source = folder / f"{name}.png"
        if name == "indexed":
            top_left = fixture.getpixel((0, 0))
            assert top_left != fixture.getpixel((79, 0))
            save_options["transparency"] = top_left
        fixture.save(source, icc_profile=profile, exif=exif, **save_options)
        before = digest(source)
        draft = O.DraftImage(local_path=str(source), filename=source.name, edit_flip_h=True)
        derived = render_non_destructive(draft)
        with Image.open(derived) as result:
            assert result.format == "PNG" and result.mode == "RGBA"
            assert result.getchannel("A").getextrema() == (0, 255)
            assert result.getpixel((0, 0))[3] == 255 and result.getpixel((79, 0))[3] == 0
            assert not result.getexif(), "edit derivatives still omit EXIF"
            assert result.info["icc_profile"] == profile
        assert render_non_destructive(draft) == derived
        assert digest(source) == before

    # The upload resize/Remove GPS path also accepts PNG files with existing
    # metadata, independently of the edit derivative's EXIF policy.
    gps_source = folder / "rgba.png"
    assert snap_location._pillow_sees_location(gps_source)
    upload_policy = {"max_long_edge": 40, "jpeg_quality": 85, "sharpen": True}
    with patch.object(sumna_resize, "_cache_root", return_value=str(folder)):
        with patch.object(snap_location, "keeps_location", return_value=False):
            ready = _upload_ready(str(gps_source), upload_policy, "https://fixture.invalid")
        assert not snap_location._pillow_sees_location(ready)
        with Image.open(ready) as photo:
            assert photo.format == "PNG" and photo.size == (40, 20)
            assert photo.getchannel("A").getextrema() == (0, 255)
            assert photo.getexif()[0x010F] == "Fixture camera"
        with patch.object(snap_location, "keeps_location", return_value=True):
            kept = _upload_ready(str(gps_source), upload_policy, "https://fixture.invalid")
        assert snap_location._pillow_sees_location(kept)
        with Image.open(kept) as photo:
            assert photo.getchannel("A").getextrema() == (0, 255)

    webp = folder / "transparent.webp"
    rgba.save(webp, lossless=True)
    gif = folder / "transparent.gif"
    second_frame = Image.new("RGBA", rgba.size, (0, 255, 0, 255))
    rgba.save(gif, save_all=True, append_images=[second_frame], duration=100)
    with Image.open(gif) as animated:
        assert animated.n_frames == 2
    for source in (webp, gif):
        original = digest(source)
        assert sumna_resize.export_path(str(source), 80, cache_dir=str(folder)) == str(source)
        ready = sumna_resize.export_path(str(source), 40, cache_dir=str(folder))
        with Image.open(ready) as resized:
            assert resized.format == "PNG" and resized.size == (40, 20)
            assert resized.n_frames == 1
            assert resized.getpixel((0, 10))[3] == 0
            assert resized.getpixel((39, 10)) == (0, 0, 255, 255)
        assert digest(source) == original

    jpeg_source = folder / "normal.jpg"
    rgba.convert("RGB").save(jpeg_source, exif=exif, icc_profile=profile)
    draft = O.DraftImage(local_path=str(jpeg_source), filename=jpeg_source.name, edit_flip_v=True)
    with Image.open(render_non_destructive(draft)) as jpeg:
        assert jpeg.format == "JPEG"
        assert not jpeg.getexif()
        assert jpeg.info["icc_profile"] == profile


def main():
    with tempfile.TemporaryDirectory() as folder:
        source = os.path.join(folder, "source.png")
        # Red left half, blue right half: a horizontal flip is measurable.
        image = Image.new("RGB", (100, 80), "red")
        for x in range(50, 100):
            for y in range(80):
                image.putpixel((x, y), (0, 0, 255))
        profile = ImageCms.ImageCmsProfile(ImageCms.createProfile("sRGB")).tobytes()
        image.save(source, icc_profile=profile)
        before = digest(source)

        draft_image = O.DraftImage(
            local_path=source, original_path=source, filename="source.png",
            edit_flip_h=True, edit_crop_left=10, edit_crop_right=20,
            edit_crop_top=25, edit_crop_bottom=0)
        derived = render_non_destructive(draft_image)
        assert derived != source
        assert os.path.isfile(derived)
        assert digest(source) == before, "source photograph changed"
        with Image.open(derived) as result:
            assert result.format == "JPEG"
            assert result.size == (70, 60), result.size
            assert result.info.get("icc_profile") == profile
            # After mirroring, the left side is blue (allow JPEG tolerance).
            r, _g, b = result.getpixel((2, 2))
            assert b > r, (r, b)

        store = O.SessionStore(os.path.join(folder, "sessions"))
        session = store.create("edit proof", O.MODE_SMACKTALK)
        draft = O.Draft(
            draft_id=O._new_id(), kind=O.KIND_SMACKTALK,
            mode=O.MODE_SMACKTALK, title="Proof", images=[draft_image])
        session.add_draft(draft)
        assert Path(draft_image.local_path).parent == Path(session.images_dir)
        assert Path(draft_image.original_path).parent.name == "originals"
        assert digest(draft_image.original_path) == before

        draft_image.edit_flip_h = False
        draft_image.edit_crop_left = 0
        draft_image.edit_crop_right = 0
        draft_image.edit_crop_top = 0
        reset = render_non_destructive(draft_image)
        assert reset == os.path.abspath(draft_image.original_path)
        assert draft_image.local_path == os.path.abspath(draft_image.original_path)
        assert digest(source) == before

        moved = O.DraftImage(
            local_path=source, original_path=os.path.join(folder, "old-machine", "gone.jpg"),
            filename="source.png", edit_flip_v=True)
        moved_result = render_non_destructive(moved)
        assert os.path.isfile(moved_result)
        assert digest(source) == before
        check_transparent_exports(Path(folder), profile)
    print("OK - crop, flip, reset, alpha, ICC and Remove GPS passed")


def test_every_check_here():
    main()


if __name__ == "__main__":
    main()

# ===== SNAPSMACK EOF =====
