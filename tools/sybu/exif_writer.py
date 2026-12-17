"""
ft-batch-poster — exif_writer.py
Embeds copyright and metadata into a JPEG using piexif (pure Python).
No external binaries required — bundles cleanly with PyInstaller.

Fields written (EXIF IFD0):
  Owner supplied Copyright, ImageDescription, UserComment (keywords)
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.


import os
import re
import shutil
import tempfile

import piexif
import piexif.helper


def _tags_to_keywords(tags_str: str) -> str:
    """Convert '#rust #concrete #peeling' → 'rust, concrete, peeling'"""
    tokens = tags_str.split()
    keywords = [t.lstrip('#') for t in tokens if t.startswith('#')]
    # Filter out hex colour codes (e.g. #4b4144) — not useful as keywords
    keywords = [k for k in keywords if not re.fullmatch(r'[0-9a-fA-F]{6}', k)]
    return ', '.join(keywords)


# What a camera writes in the first EXIF block. A TIFF keeps its own file layout
# (strips, bits per sample) in the same block, and that must not go into a JPEG.
_CAMERA_TAGS = (
    piexif.ImageIFD.Make, piexif.ImageIFD.Model, piexif.ImageIFD.Software,
    piexif.ImageIFD.DateTime, piexif.ImageIFD.Artist, piexif.ImageIFD.Copyright,
)


def _camera_data(source, keep_location: bool = False) -> dict:
    """The photograph's own camera, lens, date and exposure, or an empty set.

    `source` is the original file. Its preview picture and the maker's private
    block are left out; a JPEG has room for only 64 KB of this. Its place goes
    along only when the owner ticked that for this site."""
    empty = {'0th': {}, 'Exif': {}, 'GPS': {}}
    if not source:
        return empty
    try:
        from PIL import Image
        with Image.open(source) as photo:
            raw = photo.getexif().tobytes()
        if not raw:
            return empty
        found = piexif.load(raw if raw.startswith(b'Exif') else b'Exif\x00\x00' + raw)
    except Exception:
        return empty
    exif = {k: v for k, v in (found.get('Exif') or {}).items()
            if k not in (piexif.ExifIFD.MakerNote, piexif.ExifIFD.InteroperabilityTag,
                         piexif.ExifIFD.PixelXDimension, piexif.ExifIFD.PixelYDimension)}
    return {'0th': {k: v for k, v in (found.get('0th') or {}).items() if k in _CAMERA_TAGS}, 'Exif': exif,
            'GPS': dict(found.get('GPS') or {}) if keep_location else {}}


def build_exif_bytes(title: str, tags: str, copyright_text: str, source: str = '',
                     keep_location: bool = False) -> bytes:
    """Build a piexif-compatible EXIF bytes blob. Call this to get bytes for Pillow's exif= kwarg.

    Starts from `source`'s own camera data and adds the title, keywords and
    copyright. It used to write those three alone, which threw away the camera,
    lens, date and exposure of every photograph posted (SS-1998)."""
    keywords = _tags_to_keywords(tags)
    kept     = _camera_data(source, keep_location)

    def enc(s: str) -> bytes:
        return s.encode('utf-8')

    written = {piexif.ImageIFD.ImageDescription: enc(title)}
    if copyright_text or piexif.ImageIFD.Copyright not in kept['0th']:
        written[piexif.ImageIFD.Copyright] = enc(copyright_text or '')
    comment = {piexif.ExifIFD.UserComment: piexif.helper.UserComment.dump(keywords, encoding='unicode')}

    # A camera can write a value piexif will not write back. One bad value must
    # not cost the rest, so it is found and left out.
    for _ in range(40):
        try:
            return piexif.dump({'0th': {**kept['0th'], **written}, 'Exif': {**kept['Exif'], **comment},
                                'GPS': kept['GPS']})
        except Exception:
            bad = next(((block, tag) for block in ('GPS', 'Exif', '0th') for tag in list(kept[block])
                        if not _writable(block, tag, kept[block][tag])), None)
            if bad is None:
                break
            del kept[bad[0]][bad[1]]
    return piexif.dump({'0th': written, 'Exif': comment})


def _writable(block: str, tag: int, value) -> bool:
    try:
        piexif.dump({block: {tag: value}})
        return True
    except Exception:
        return False


def embed_inplace(path: str, title: str, tags: str, copyright_text: str = '',
                  keep_location: bool = False) -> None:
    """
    Embed EXIF metadata directly into an existing JPEG.
    Raises RuntimeError on failure.
    """
    try:
        exif_bytes = build_exif_bytes(title, tags, copyright_text, source=path,
                                      keep_location=keep_location)
        piexif.insert(exif_bytes, path)
    except Exception as e:
        raise RuntimeError(f"piexif error: {e}")


def embed(src_path: str, title: str, tags: str, copyright_text: str = '',
          keep_location: bool = False) -> str:
    """
    Copy src_path to a temp file, embed EXIF metadata, return the temp path.
    Caller is responsible for deleting the temp file after use.
    Raises RuntimeError on failure.
    """
    ext = os.path.splitext(src_path)[1] or '.jpg'
    tmp_fd, tmp_path = tempfile.mkstemp(prefix='ft_', suffix=ext)
    os.close(tmp_fd)
    shutil.copy2(src_path, tmp_path)
    try:
        embed_inplace(tmp_path, title, tags, copyright_text, keep_location)
    except Exception:
        os.unlink(tmp_path)
        raise
    return tmp_path
# ===== SNAPSMACK EOF =====
