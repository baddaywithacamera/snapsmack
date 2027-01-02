"""
SNAPSMACK — snap_thumbs.py  (shared client-side thumbnail generator)

Canonical, build-once thumbnailer for the SnapSmack desktop tool family
(FLKR FCKR, Unzucker, Get Your Shit Sorted, Smack Some Shit Up, OH SNAP, …).
It is a faithful Python/Pillow port of core/thumb-generator.php so that thumbs
built on the CLIENT are dimensionally + naming-identical to what the server
would have produced — letting the upload endpoint save them and SKIP the
server-side GD pass entirely. The point is to move the thumbnail-generation
load OFF the shared host during big imports.

Output (mirrors the PHP helper exactly):
  t_<basename>.jpg  — sq_size x sq_size square centre-crop (focal + zoom)
  a_<basename>.jpg  — max asp_max px longest edge, aspect-preserving; a photo
                      already within asp_max keeps its own size (never enlarged)
  m_<basename>.jpg  — max 600px longest edge when requested, same aspect rule
By default the files are JPEG quality 85 in /thumbs/ beside the source.
Solo posting can preserve JPEG, PNG or WebP and the embedded colour profile.

Defaults are the site's own sizes, core/constants.php SNAPSMACK_THUMB_SQUARE
(400) and SNAPSMACK_THUMB_ASPECT_LONG (900). SS-1422: they were still 300/600
from before the site unified its sizes on 30 July 2026, so photos sent by a
desktop tool carried smaller thumbnails than the site makes itself.

Parity notes (honest):
  - Dimensions, file naming, JPEG quality and the focal/zoom crop MATH are an
    exact port of the GD code.
  - Pixels are NOT byte-identical: Pillow's resampler (LANCZOS) differs from
    GD's imagecopyresampled, and libjpeg quantisation differs slightly. The
    result is visually equivalent (in practice a touch sharper) and a valid
    drop-in. The server accepts the files and skips its own generation.
  - Like GD's imagecreatefromjpeg, this does NOT apply EXIF orientation before
    cropping — it works on the raw stored pixels, so the thumb matches exactly
    what the server path produces today. (Flickr originals are already upright.)
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.


import os
from typing import Optional

from PIL import Image as PILImage

_NATIVE_THUMB_OPTIONS = {
    'JPEG': ('.jpg', {'quality': 82}),
    'PNG': ('.png', {'compress_level': 8}),
    'WEBP': ('.webp', {'quality': 78}),
}


def _without_gaps(im) -> PILImage.Image:
    """The photo as RGB, its see-through parts white (SS-2132).

    A JPEG has no see-through parts. Dropping them showed whatever colour the
    file happened to hold underneath, mostly black. White is what the site's
    own framed tiles and slicer use.
    """
    palette = getattr(im, 'palette', None)
    if not (im.mode in ('LA', 'La', 'PA', 'RGBA', 'RGBa') or 'transparency' in im.info
            or im.mode == 'P' and palette is not None and palette.mode.endswith('A')):
        return im.convert('RGB')
    seen = im.convert('RGBA')
    flat = PILImage.new('RGB', seen.size, (255, 255, 255))
    flat.paste(seen, mask=seen.getchannel('A'))
    return flat


def generate_thumbs(
    src_path: str,
    *,
    sq_size: int = 400,
    asp_max: int = 900,
    focus_x: int = 50,
    focus_y: int = 50,
    zoom: int = 100,
    thumb_dir: Optional[str] = None,
    quality: int = 85,
    include_medium: bool = False,
    preserve_format: bool = False,
) -> Optional[dict]:
    """
    Generate square (t_), aspect (a_) and medium (m_) thumbnails for src_path.

    Args:
        src_path:  absolute path to a JPEG/PNG/WebP source image.
        sq_size:   square thumbnail dimension (default 400 — SNAPSMACK_THUMB_SQUARE).
        asp_max:   aspect thumbnail longest-edge limit (default 900 — SNAPSMACK_THUMB_ASPECT_LONG).
        focus_x:   square-crop focal point X, 0-100 (% across the spare axis). 50 = centre.
        focus_y:   square-crop focal point Y, 0-100. 50 = centre.
        zoom:      100-300. Crop window = min(w,h)/(zoom/100). 200 = 2x tighter.
        thumb_dir: where to write the files. Default: <src_dir>/thumbs.
        quality:   JPEG quality (default 85 — matches the server helper).
        include_medium: build the medium derivative alongside square and aspect.
        preserve_format: match Solo ingest's format, alpha and embedded colour profile.

    Returns:
        {'sq_path', 'asp_path', 'width', 'height'}, with 'med_path' when requested.
        Paths are absolute. Returns None on an unreadable or unsupported source.
    """
    if not os.path.isfile(src_path):
        return None

    output_format = 'JPEG'
    save_options = {'quality': quality}
    try:
        with PILImage.open(src_path) as im:
            im.load()
            if preserve_format:
                output_format = im.format
                if output_format not in _NATIVE_THUMB_OPTIONS:
                    return None
                extension, options = _NATIVE_THUMB_OPTIONS[output_format]
                save_options = options.copy()
                profile = im.info.get('icc_profile') or b''
                if profile[16:20] == b'RGB ':
                    save_options['icc_profile'] = profile
            # Match GD: operate on raw stored pixels (no EXIF transpose).
            src = _without_gaps(im) if output_format == 'JPEG' else im.convert('RGBA')
            if preserve_format:
                src.info.clear()  # Only the explicitly selected colour profile goes out.
    except Exception:
        return None

    w, h = src.size
    if w < 1 or h < 1:
        return None

    base = os.path.basename(src_path)
    if preserve_format:
        base = os.path.splitext(base)[0] + extension
    elif include_medium:
        base = os.path.splitext(base)[0] + '.jpg'
    if thumb_dir is None:
        thumb_dir = os.path.join(os.path.dirname(src_path), 'thumbs')
    os.makedirs(thumb_dir, exist_ok=True)

    # ── Square thumbnail (t_) — focal-point + zoom crop ──────────────────────
    z = max(100, min(300, int(zoom)))
    crop_dim = int(min(w, h) / (z / 100.0) + 0.5)
    if crop_dim < 1:
        crop_dim = 1
    fx = max(0, min(100, int(focus_x)))
    fy = max(0, min(100, int(focus_y)))
    crop_x = int((w - crop_dim) * (fx / 100.0) + 0.5)
    crop_y = int((h - crop_dim) * (fy / 100.0) + 0.5)
    crop_x = max(0, min(w - crop_dim, crop_x))
    crop_y = max(0, min(h - crop_dim, crop_y))

    sq_path = os.path.join(thumb_dir, 't_' + base)
    sq = src.crop((crop_x, crop_y, crop_x + crop_dim, crop_y + crop_dim))
    sq = sq.resize((sq_size, sq_size), PILImage.LANCZOS)
    sq.save(sq_path, output_format, **save_options)

    # Match the PHP box and its rounding. A smaller source stays native size.
    paths = {}
    targets = [('asp_path', 'a_', asp_max)]
    if include_medium:
        targets.append(('med_path', 'm_', 600))
    for key, prefix, longest in targets:
        scale = min(1.0, longest / max(w, h))
        size = (max(1, int(w * scale + 0.5)), max(1, int(h * scale + 0.5)))
        path = os.path.join(thumb_dir, prefix + base)
        src.resize(size, PILImage.LANCZOS).save(path, output_format, **save_options)
        paths[key] = path

    return {
        'sq_path': sq_path,
        **paths,
        'width': w,
        'height': h,
    }
# ===== SNAPSMACK EOF =====
