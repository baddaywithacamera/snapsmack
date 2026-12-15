"""Where a photograph was taken: kept or left out when it is posted (SS-1998).

One setting per site, in the profile every posting tool shares. It is OFF unless
the owner ticks "Keep the location saved in my photos" for that site, so nobody
publishes a place by accident. The photograph's pixels and the rest of its
camera data are never changed, and neither is the original file.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import os
import re
import struct
import tempfile

SETTING = 'keep_location'
LABEL = 'Keep the location saved in my photos'
EXPLAIN = ('When this is ticked, the place saved inside a photograph goes out with it, '
           'and anyone can read it. It is off unless you tick it, and it is remembered for each site.')
GPS_POINTER = 0x8825
# XMP keeps its own copy, either as an attribute or as an element.
_XMP = re.compile(rb'(?:\w+:)?GPS\w+\s*=\s*(?:"[^"]*"|\'[^\']*\')|<((?:\w+:)?GPS\w+)(?:\s[^>]*)?>.*?</\1\s*>', re.S)


def keeps_location(site_url: str) -> bool:
    """True only when this site's own profile says so."""
    try:
        import snap_profiles
        profile = snap_profiles.load_by_site(site_url or '') or {}
    except Exception:
        return False
    return (profile.get('extras') or {}).get(SETTING) is True


def remember(site_url: str, keep: bool) -> bool:
    """Store one site's choice and return what is now stored."""
    import snap_profiles
    profile = snap_profiles.load_by_site(site_url or '')
    if not profile:
        raise RuntimeError('Save this site first.')
    profile['extras'] = {**(profile.get('extras') or {}), SETTING: bool(keep)}
    snap_profiles.save(profile)
    return keeps_location(site_url)


def has_location(path: str) -> bool:
    with open(path, 'rb') as f:
        data = f.read()
    return _blank(data) != data


def without_location(path: str) -> str:
    """`path` itself when it holds no location, otherwise a temporary copy without it.

    The caller deletes the copy. Raises when a location is there and can't be
    taken out, so a tool stops instead of publishing it."""
    with open(path, 'rb') as f:
        data = f.read()
    if not _is_picture(data):
        return path
    clean = _blank(data)
    if clean == data and not _pillow_sees_location(path):
        return path
    handle, copy = tempfile.mkstemp(prefix='snap_', suffix=os.path.splitext(path)[1] or '.jpg')
    with os.fdopen(handle, 'wb') as f:
        f.write(clean)
    try:
        if _pillow_sees_location(copy):
            _rewrite_without(copy)
        if _pillow_sees_location(copy):
            raise RuntimeError('The location could not be taken out of ' + os.path.basename(path) + ', so it was not sent.')
    except Exception:
        os.unlink(copy)
        raise
    return copy


def _is_picture(data: bytes) -> bool:
    return (data[:2] == b'\xff\xd8' or data[:8] == b'\x89PNG\r\n\x1a\n' or data[:4] in (b'II*\0', b'MM\0*')
            or (data[:4] == b'RIFF' and data[8:12] == b'WEBP'))


def _pillow_sees_location(path: str) -> bool:
    from PIL import Image
    try:
        with Image.open(path) as photo:
            if photo.getexif().get_ifd(GPS_POINTER):
                return True
            # PNG and TIFF can also carry it as XMP text.
            for held in list(photo.info.values()) + [getattr(photo, 'tag_v2', {}).get(700)]:
                text = held.encode('utf-8', 'replace') if isinstance(held, str) else held
                if photo.format in ('PNG', 'TIFF') and isinstance(text, (bytes, bytearray)) and _XMP.search(text):
                    return True
            return False
    except Exception as e:
        raise RuntimeError(os.path.basename(path) + ' could not be checked for a location, so it was not sent.') from e


def _rewrite_without(path: str) -> None:
    """PNG and TIFF protect their blocks, so those are saved again, without loss."""
    from PIL import Image
    with Image.open(path) as photo:
        if photo.format not in ('PNG', 'TIFF'):
            return
        kind, exif, keep = photo.format, photo.getexif(), {}
        for tag in (GPS_POINTER, 700):     # 700 is a TIFF's XMP
            if tag in exif:
                del exif[tag]
        if photo.info.get('icc_profile'):
            keep['icc_profile'] = photo.info['icc_profile']
        photo.load()
        clean = photo.copy()
        clean.info = {}
        clean.save(path, kind, exif=exif.tobytes(), **keep)


def _blank(data: bytes) -> bytes:
    """The same bytes, same length, with any location in a JPEG or WebP blanked."""
    if data[:2] == b'\xff\xd8':
        blocks = _jpeg_blocks(data)
    elif data[:4] == b'RIFF' and data[8:12] == b'WEBP':
        blocks = _webp_blocks(data)
    else:
        return data
    out = bytearray(data)
    for start, end, kind in blocks:
        if kind == 'exif':
            _blank_exif(out, start, end)
        else:
            part = bytes(out[start:end])
            out[start:end] = _XMP.sub(lambda m: b' ' * len(m.group(0)), part)
    return bytes(out)


def _jpeg_blocks(data: bytes):
    at = 2
    while at + 4 <= len(data) and data[at] == 0xFF:
        marker = data[at + 1]
        if marker == 0xFF:
            at += 1
            continue
        if marker in (0xDA, 0xD9):
            return
        size = struct.unpack('>H', data[at + 2:at + 4])[0]
        start, end = at + 4, min(at + 2 + size, len(data))
        if marker == 0xE1:
            if data[start:start + 6] == b'Exif\0\0':
                yield start + 6, end, 'exif'
            elif data[start:start + 20].startswith(b'http://ns.adobe.com/'):
                yield start, end, 'xmp'
        at += 2 + size


def _webp_blocks(data: bytes):
    at = 12
    while at + 8 <= len(data):
        kind, size = data[at:at + 4], struct.unpack('<I', data[at + 4:at + 8])[0]
        start, end = at + 8, min(at + 8 + size, len(data))
        if kind == b'EXIF':
            yield (start + 6 if data[start:start + 6] == b'Exif\0\0' else start), end, 'exif'
        elif kind == b'XMP ':
            yield start, end, 'xmp'
        at += 8 + size + (size & 1)


def _blank_exif(out: bytearray, start: int, end: int) -> None:
    order = {b'II': '<', b'MM': '>'}.get(bytes(out[start:start + 2]))
    if not order:
        return
    sizes = {1: 1, 2: 1, 3: 2, 4: 4, 5: 8, 6: 1, 7: 1, 8: 2, 9: 4, 10: 8, 11: 4, 12: 8}

    def number(at, form):
        return struct.unpack(order + form, out[at:at + struct.calcsize(form)])[0]

    try:
        first = start + number(start + 4, 'I')
        for n in range(number(first, 'H')):
            entry = first + 2 + 12 * n
            if number(entry, 'H') != GPS_POINTER:
                continue
            block = start + number(entry + 8, 'I')
            if not start < block < end - 1:
                return
            count = number(block, 'H')
            for k in range(count):
                item = block + 2 + 12 * k
                if item + 12 > end:
                    break
                length = sizes.get(number(item + 2, 'H'), 0) * number(item + 4, 'I')
                if length > 4:
                    value = start + number(item + 8, 'I')
                    if start < value and value + length <= end:
                        out[value:value + length] = bytes(length)
                out[item:item + 12] = bytes(12)
            out[block:block + 2] = bytes(2)
            return
    except struct.error:
        return
# ===== SNAPSMACK EOF =====
