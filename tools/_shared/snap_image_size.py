"""
snap_image_size.py - the size and quality a site stores photographs at (SS-1974).

The site being posted to decides. Since 0.7.1042D it reports its own settings in
sybu-data.php, under publishing_policy.image, by the same rule its upload pages
use. Every desktop tool reads that report here and works the size out here, so
what a tool shows, what it sends and what the site keeps cannot drift apart.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""


def posting_size(width, height, *, max_width_landscape, max_height_portrait,
                 image_resize_enabled=True):
    """The size a photograph is posted at.

    Landscape and square photographs follow the width limit, portraits the height
    limit, as the site does. A smaller photograph is never enlarged.
    """
    if not image_resize_enabled:
        return width, height
    limit = int(max_width_landscape) if width >= height else int(max_height_portrait)
    if limit <= 0 or max(width, height) <= limit:
        return width, height
    ratio = limit / float(max(width, height))
    return max(1, round(width * ratio)), max(1, round(height * ratio))


def from_site(image):
    """What the site reported, checked, or None when it is too old to say.

    `size` goes straight into posting_size(). A report with any part missing or
    impossible counts as no report: half a size is how photographs got shrunk.
    """
    try:
        size = {"max_width_landscape": int(image["max_width"]),
                "max_height_portrait": int(image["max_height"]),
                "image_resize_enabled": bool(image["resize"])}
        quality = int(image.get("jpeg_quality") or 0)
        pixels = int(image.get("max_pixels") or 0)
    except (KeyError, TypeError, ValueError, AttributeError):
        return None
    if size["image_resize_enabled"] and min(size["max_width_landscape"], size["max_height_portrait"]) < 1:
        return None
    return {"size": size, "quality": quality if 1 <= quality <= 100 else None,
            "max_pixels": max(0, pixels)}


def too_big(size, max_pixels):
    """True when the site will refuse a photograph of this size."""
    return bool(max_pixels) and size[0] * size[1] > max_pixels
# ===== SNAPSMACK EOF =====
