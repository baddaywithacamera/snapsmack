"""Safe, testable file and organizer operations for SNAP SLAPPER.

SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""

import hashlib
import errno
import json
import os
import shutil
import tempfile
import time
from xml.etree import ElementTree

from PIL import (Image, ImageFilter, ImageOps, ImageStat, PngImagePlugin,
                 TiffImagePlugin)

EXIF_COPYRIGHT = 33432
EXIF_GPS_INFO = 34853
RAW_EXTENSIONS = {".dng", ".nef", ".cr2", ".cr3", ".arw", ".orf", ".rw2", ".raf"}


def reject_json_constant(token):
    raise ValueError(f"Invalid JSON number: {token}")


def same_file(left, right):
    """Compare paths safely, including aliases to an existing file."""
    try:
        return os.path.samefile(left, right)
    except OSError:
        return os.path.normcase(os.path.realpath(left)) == \
            os.path.normcase(os.path.realpath(right))


def fsync_file(path):
    with open(path, "r+b") as handle:
        os.fsync(handle.fileno())


def _without_xmp_gps(xmp):
    """Keep the rest of the packet when possible. Never emit unfiltered GPS."""
    if not xmp:
        return None
    try:
        root = ElementTree.fromstring(xmp)
    except (ElementTree.ParseError, ValueError):
        return None

    def is_gps(name):
        local_name = name.rsplit("}", 1)[-1].lower()
        return local_name.startswith("gps") or local_name in {"latitude", "longitude", "altitude"}

    if is_gps(root.tag):
        return None
    for parent in list(root.iter()):
        for attr in list(parent.attrib):
            if is_gps(attr):
                del parent.attrib[attr]
        for child in list(parent):
            if is_gps(child.tag):
                parent.remove(child)
    return ElementTree.tostring(root, encoding="utf-8")


def save_with_metadata(output, target, source_path, copyright_text="", strip_gps=False,
                       provenance_records=None, **options):
    """Atomically save a derivative while retaining source metadata."""
    if same_file(target, source_path):
        raise ValueError("SNAP SLAPPER will not overwrite an original photograph.")
    with Image.open(source_path) as source:
        source_format = source.format
        xmp = source.info.get("xmp") or source.info.get("XML:com.adobe.xmp")
        if isinstance(xmp, str):
            xmp = xmp.encode("utf-8")
        oriented = ImageOps.exif_transpose(source)
        exif = oriented.getexif()
        if strip_gps and EXIF_GPS_INFO in exif:
            del exif[EXIF_GPS_INFO]
        if copyright_text and not str(exif.get(EXIF_COPYRIGHT, "")).strip():
            exif[EXIF_COPYRIGHT] = copyright_text.strip()
        if exif or strip_gps:
            options["exif"] = exif.tobytes()
        icc = source.info.get("icc_profile")
        if icc:
            options["icc_profile"] = icc
        dpi = source.info.get("dpi")
        if dpi:
            options["dpi"] = dpi
    image_format = options.pop("format", None)
    if not image_format:
        image_format = Image.registered_extensions().get(os.path.splitext(target)[1].lower())
    if not image_format:
        image_format = source_format
    if provenance_records:
        import slapper_provenance
        xmp = slapper_provenance.embed_xmp(xmp, provenance_records)
    if strip_gps:
        xmp = _without_xmp_gps(xmp)
    if xmp:
        if image_format in {"JPEG", "WEBP"}:
            options["xmp"] = xmp
        elif image_format == "TIFF":
            tiffinfo = options.get("tiffinfo") or TiffImagePlugin.ImageFileDirectory_v2()
            tiffinfo[700] = xmp
            options["tiffinfo"] = tiffinfo
        elif image_format == "PNG" and "pnginfo" not in options:
            pnginfo = PngImagePlugin.PngInfo()
            pnginfo.add_itxt("XML:com.adobe.xmp", xmp.decode("utf-8", errors="replace"))
            options["pnginfo"] = pnginfo
    # JPEG cannot carry an alpha channel, and a render has one whenever the
    # photograph had one or geometry left transparent edges behind. Every other
    # JPEG path in the editor converts first; publishing did not, and failed with
    # "cannot write mode RGBA as JPEG" at the point of sending a post. Converting
    # here covers every caller rather than the one that was noticed.
    if image_format == "JPEG" and output.mode not in {"RGB", "L", "CMYK"}:
        if "A" in output.mode or output.mode in {"P", "PA"}:
            # Dropping the channel would leave transparent pixels at whatever
            # sits underneath them, which the renderer sets to zero: a lens
            # correction's transparent wedge would arrive as a black wedge on a
            # published photograph. Compose onto white instead, as flattening
            # for a format without transparency normally does. An image whose
            # alpha is fully opaque, which is the common case, is unaffected.
            flattened = Image.new("RGB", output.size, (255, 255, 255))
            source_image = output.convert("RGBA")
            flattened.paste(source_image, mask=source_image.getchannel("A"))
            output = flattened
        else:
            output = output.convert("RGB")
    target_dir = os.path.dirname(os.path.abspath(target))
    os.makedirs(target_dir, exist_ok=True)
    descriptor, temporary = tempfile.mkstemp(prefix=".snap-writing-", suffix=".tmp",
                                             dir=target_dir)
    os.close(descriptor)
    try:
        output.save(temporary, format=image_format, **options)
        fsync_file(temporary)
        os.replace(temporary, target)
    except Exception:
        try:
            os.remove(temporary)
        except OSError:
            pass
        raise


def unique_path(path):
    if not os.path.exists(path):
        return path
    stem, ext = os.path.splitext(path)
    number = 2
    while os.path.exists(f"{stem}_{number}{ext}"):
        number += 1
    return f"{stem}_{number}{ext}"


def atomic_json(path, value):
    target = os.path.abspath(path)
    target_dir = os.path.dirname(target)
    os.makedirs(target_dir, exist_ok=True)
    descriptor, temporary = tempfile.mkstemp(prefix=".snap-json-", suffix=".tmp",
                                             dir=target_dir, text=True)
    try:
        with os.fdopen(descriptor, "w", encoding="utf-8") as handle:
            json.dump(value, handle, indent=2, sort_keys=True, allow_nan=False)
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary, target)
    except Exception:
        try:
            os.close(descriptor)
        except OSError:
            pass
        try:
            os.remove(temporary)
        except OSError:
            pass
        raise


def load_json(path, default):
    try:
        with open(path, "r", encoding="utf-8") as handle:
            value = json.load(handle, parse_constant=reject_json_constant)
        return value
    except (OSError, ValueError, TypeError):
        return default


def load_versioned(path, key, default):
    """Read a version-1 state envelope while accepting the legacy bare value."""
    value = load_json(path, default)
    expected_type = type(default)
    if isinstance(value, dict):
        if "version" in value:
            if value.get("version") != 1:
                return default
            payload = value.get(key)
            return payload if isinstance(payload, expected_type) else default
        if key in value and isinstance(value.get(key), expected_type):
            return value[key]
    return value if isinstance(value, expected_type) else default


def save_versioned(path, key, value):
    atomic_json(path, {"version": 1, key: value})


def atomic_copy(source, target, prefix=".snap-copy-"):
    """Copy to a sibling temporary file, then publish the complete copy atomically."""
    if same_file(source, target):
        raise ValueError("Source and destination refer to the same photograph.")
    target_dir = os.path.dirname(os.path.abspath(target))
    os.makedirs(target_dir, exist_ok=True)
    descriptor, temporary = tempfile.mkstemp(prefix=prefix, suffix=".tmp", dir=target_dir)
    os.close(descriptor)
    try:
        shutil.copy2(source, temporary)
        fsync_file(temporary)
        os.replace(temporary, target)
    except Exception:
        try:
            os.remove(temporary)
        except OSError:
            pass
        raise
    return target


def atomic_move(source, target, prefix=".snap-move-"):
    """Move atomically on one volume; safely copy-then-remove across volumes."""
    if same_file(source, target):
        raise ValueError("Source and destination refer to the same photograph.")
    try:
        os.replace(source, target)
        return target
    except OSError as error:
        if error.errno != errno.EXDEV and getattr(error, "winerror", None) != 17:
            raise
    atomic_copy(source, target, prefix=prefix)
    if os.path.getsize(source) != os.path.getsize(target) or \
            content_hash(source) != content_hash(target):
        try:
            os.remove(target)
        except OSError:
            pass
        raise OSError("Cross-volume move verification failed; the source was kept.")
    try:
        os.remove(source)
    except Exception:
        try:
            os.remove(target)
        except OSError:
            pass
        raise
    return target


def copy_files(paths, destination):
    os.makedirs(destination, exist_ok=True)
    outputs = []
    for source in paths:
        target = unique_path(os.path.join(destination, os.path.basename(source)))
        outputs.append(atomic_copy(source, target))
    return outputs


def copy_for_external_edit(source):
    """Create an atomic sibling working copy for a third-party editor."""
    stem, extension = os.path.splitext(source)
    target = unique_path(stem + "_edit" + extension)
    return atomic_copy(source, target, prefix=".snap-edit-")


def move_files(paths, destination):
    os.makedirs(destination, exist_ok=True)
    outputs = []
    for source in paths:
        target = unique_path(os.path.join(destination, os.path.basename(source)))
        outputs.append(atomic_move(source, target))
    return outputs


def trash_files(paths, trash_root, manifest_path):
    os.makedirs(trash_root, exist_ok=True)
    manifest = load_versioned(manifest_path, "entries", [])
    entries = []
    try:
        for source in paths:
            target = unique_path(os.path.join(trash_root, os.path.basename(source)))
            atomic_move(source, target, prefix=".snap-trash-")
            entry = {"original": source, "trashed": target, "time": int(time.time())}
            manifest.append(entry)
            entries.append(entry)
        save_versioned(manifest_path, "entries", manifest)
        return entries
    except Exception as error:
        rollback_failures = []
        for entry in reversed(entries):
            try:
                if os.path.exists(entry["original"]):
                    raise FileExistsError(entry["original"])
                atomic_move(entry["trashed"], entry["original"], prefix=".snap-rollback-")
            except Exception as rollback_error:
                rollback_failures.append(str(rollback_error))
        if rollback_failures:
            raise OSError("Trash operation failed and some photographs could not be "
                          "returned: " + "; ".join(rollback_failures)) from error
        raise


def restore_last_trash(manifest_path):
    manifest = load_versioned(manifest_path, "entries", [])
    restored = []
    restored_entry = None
    while manifest:
        entry = manifest.pop()
        source = entry.get("trashed", "")
        original = entry.get("original", "")
        if os.path.isfile(source) and original:
            os.makedirs(os.path.dirname(original), exist_ok=True)
            target = unique_path(original)
            atomic_move(source, target, prefix=".snap-restore-")
            restored.append(target)
            restored_entry = entry
            break
    try:
        save_versioned(manifest_path, "entries", manifest)
    except Exception as error:
        if restored and restored_entry:
            try:
                atomic_move(restored[0], restored_entry["trashed"], prefix=".snap-restore-rollback-")
            except Exception as rollback_error:
                raise OSError("Restore manifest failed and the photograph could not be returned "
                              "to Trash: " + str(rollback_error)) from error
        raise
    return restored


def export_files(paths, destination, max_size=2048, quality=90, sharpen=False,
                 copyright_text="", strip_gps=False):
    os.makedirs(destination, exist_ok=True)
    outputs = []
    for source in paths:
        if os.path.splitext(source)[1].lower() in RAW_EXTENSIONS:
            raise ValueError("SNAP SLAPPER does not process RAW photographs. Open this file "
                             "with RawTherapee or darktable.")
        stem = os.path.splitext(os.path.basename(source))[0]
        target = unique_path(os.path.join(destination, stem + ".jpg"))
        with Image.open(source) as image:
            output = ImageOps.exif_transpose(image).convert("RGB")
            if max_size:
                output.thumbnail((max_size, max_size), Image.Resampling.LANCZOS)
            if sharpen:
                output = output.filter(ImageFilter.UnsharpMask(radius=1.2, percent=100, threshold=3))
            save_with_metadata(output, target, source, copyright_text,
                               strip_gps=strip_gps,
                               format="JPEG", quality=quality, optimize=True)
        outputs.append(target)
    return outputs


def rotate_files(paths, degrees):
    """Create rotated derivatives without ever rewriting the source photographs."""
    numeric_degrees = float(degrees)
    if not numeric_degrees.is_integer():
        raise ValueError("Rotation must be 90, 180, or 270 degrees.")
    normalized = int(numeric_degrees) % 360
    if normalized not in {90, 180, 270}:
        raise ValueError("Rotation must be 90, 180, or 270 degrees.")
    labels = {90: "left", 180: "180", 270: "right"}
    outputs = []
    for path in paths:
        if os.path.splitext(path)[1].lower() in RAW_EXTENSIONS:
            raise ValueError("SNAP SLAPPER does not rotate RAW photographs. Open this file "
                             "with RawTherapee or darktable.")
        with Image.open(path) as image:
            output = ImageOps.exif_transpose(image)
            output = output.rotate(degrees, expand=True)
            image_format = image.format
        save_args = {"quality": 95, "optimize": True} if image_format in {"JPEG", "WEBP"} else {}
        stem, extension = os.path.splitext(path)
        target = unique_path(f"{stem}_rotated_{labels[normalized]}{extension}")
        save_with_metadata(output, target, path, format=image_format, **save_args)
        outputs.append(target)
    return outputs


def content_hash(path, chunk_size=1024 * 1024):
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        while True:
            chunk = handle.read(chunk_size)
            if not chunk:
                return digest.hexdigest()
            digest.update(chunk)


def recovery_path(recovery_dir, source_path):
    """Return a stable, non-identifying recovery filename for a source path."""
    identity = os.path.normcase(os.path.realpath(source_path)).encode("utf-8")
    return os.path.join(recovery_dir, hashlib.sha256(identity).hexdigest() + ".slapper-recovery")


def duplicate_groups(paths):
    by_size = {}
    for path in paths:
        try:
            by_size.setdefault(os.path.getsize(path), []).append(path)
        except OSError:
            pass
    groups = []
    for same_size in by_size.values():
        if len(same_size) < 2:
            continue
        by_hash = {}
        for path in same_size:
            by_hash.setdefault(content_hash(path), []).append(path)
        groups.extend(group for group in by_hash.values() if len(group) > 1)
    return groups


# A 3x3 Laplacian. The variance of this filter's output is the standard
# sharpness measure; the offset keeps negative responses inside 8-bit range.
_LAPLACIAN = ImageFilter.Kernel((3, 3), (0, 1, 0, 1, -4, 1, 0, 1, 0),
                                scale=1, offset=128)

# Measured on a real photograph (projects/snapsmack-ca/img/sean-paddleboard.jpg,
# 1950x1300): sharp 422, blurred by 2px 107, by 3px 36, by 5px 7. Synthetic
# cases: hard lines 5419, flat grey 0, random noise 13550. 30 therefore sits
# below anything acceptably sharp and above anything visibly soft.
SOFT_SHARPNESS = 30.0
# Measured on the same real photograph: its mean brightness is 28.3, so the
# inherited floor of 28 would have called a correctly exposed, moody frame
# "very dark" by a third of a point. A near-black frame measures 5.7. Flagging
# a good photograph is the worse mistake, so the floor sits well below any
# frame that is actually usable.
DARK_BRIGHTNESS = 12.0


def sharpness(photo):
    """Variance of the Laplacian over the interior -- higher is sharper.

    The previous measure was the variance of FIND_EDGES over the WHOLE frame,
    compared against 18. Measured, that scored a 14-pixel blur at 119 and a
    completely flat grey rectangle at 189 -- because FIND_EDGES draws a bright
    border around the image, and that artifact dominated the number. So the
    blur flag could not fire on a real photograph, and the ranking was
    meaningless. The border is cropped off and a Laplacian is used instead.
    """
    grey = ImageOps.grayscale(ImageOps.exif_transpose(photo))
    grey.thumbnail((640, 640), Image.Resampling.BILINEAR)
    width, height = grey.size
    if width < 16 or height < 16:
        return 0.0
    inset = (int(width * .03), int(height * .03),
             int(width * .97), int(height * .97))
    response = grey.filter(_LAPLACIAN).crop(inset)
    return round(ImageStat.Stat(response).var[0], 1)


def quality_measures(paths):
    """Sharpness and brightness for every readable path, in order."""
    measures = []
    for path in paths:
        try:
            with Image.open(path) as image:
                image.load()
                score = sharpness(image)
                sample = ImageOps.grayscale(ImageOps.exif_transpose(image))
                sample.thumbnail((512, 512), Image.Resampling.BILINEAR)
                brightness = ImageStat.Stat(sample).mean[0]
        except Exception:
            continue
        measures.append({"path": path, "sharpness": score,
                         "brightness": round(brightness, 1)})
    return measures


def quality_flags(paths, blur_threshold=SOFT_SHARPNESS,
                  dark_threshold=DARK_BRIGHTNESS, relative=0.30):
    """Flag the soft and the very dark. Reads only; changes nothing.

    Two tests, because one is not enough. The absolute threshold catches a
    frame that is soft by any standard. The relative one catches a frame that
    is soft FOR THIS FOLDER -- the misfocused shot in a set where everything
    else is crisp, which is the one worth finding when choosing between frames
    of the same subject.
    """
    measures = quality_measures(paths)
    scores = sorted(item["sharpness"] for item in measures)
    median = scores[len(scores) // 2] if scores else 0.0
    results = []
    for item in measures:
        reasons = []
        if item["sharpness"] < blur_threshold or (
                median > 0 and item["sharpness"] < median * relative):
            reasons.append("possibly blurry")
        if item["brightness"] < dark_threshold:
            reasons.append("very dark")
        if reasons:
            results.append(dict(item, reasons=reasons))
    return results


# ===== SNAPSMACK EOF =====
