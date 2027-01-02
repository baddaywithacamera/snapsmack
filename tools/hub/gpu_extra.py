"""The separate NVIDIA parts for SNAP SLAPPER (SS-2259).

The small SNAP SLAPPER has no graphics-card code in it. Someone with an NVIDIA
card can add it from Preferences. This module downloads four exact packages
from PyPI's file server, checks each against a SHA-256 written here, unpacks
them, and proves that they work on the card. Only then does it write
installed.json. Without that record SNAP SLAPPER never looks in the folder.

It needs no Python on the computer. It never replaces the parts inside a full
NVIDIA build: that build does not offer the extra.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import ctypes
import hashlib
import importlib
import importlib.util
import json
import os
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.parse
import urllib.request
import zipfile

import snap_home

_HOST = "files.pythonhosted.org"
# (file, bytes, SHA-256, address). The program opens nothing that differs.
PACKAGES = (
    ("cupy_cuda12x-13.6.0-cp312-cp312-win_amd64.whl", 89785108,
     "ca06fede7b8b83ca9ad80062544ef2e5bb8d4762d1c4fc3ac8349376de9c8a5e",
     "https://files.pythonhosted.org/packages/ae/8c/14555b63fd78cfac7b88af0094cea0a3cb845d243661ec7da69f7b3ea0de/"),
    ("fastrlock-0.8.4-cp312-cp312-win_amd64.whl", 32794,
     "c9ca7fa617a7df0108753a80fd5b7af9c018b59eb0efb4dfefec4f712e23d660",
     "https://files.pythonhosted.org/packages/d1/b8/0b24da8520eeea54aa0a8fa6cf93efaee1ad2fdcba8733dbdda43c7ed456/"),
    ("nvidia_cuda_nvrtc_cu12-12.9.86-py3-none-win_amd64.whl", 76408187,
     "72972ebdcf504d69462d3bcd67e7b81edd25d0fb85a2c46d3ea3517666636349",
     "https://files.pythonhosted.org/packages/52/de/823919be3b9d0ccbf1f784035423c5f18f4267fb0123558d58b813c6ec86/"),
    ("nvidia_cuda_runtime_cu12-12.9.79-py3-none-win_amd64.whl", 3591604,
     "8e018af8fa02363876860388bd10ccb89eb9ab8fb0aa749aaf58430a9f7c4891",
     "https://files.pythonhosted.org/packages/59/df/e7c3a360be4f7b93cee39271b792669baeb3846c58a4df6dfcf187a7ffab/"),
)
DOWNLOAD_BYTES = sum(package[1] for package in PACKAGES)
LICENCE_FILE = "NVIDIA-CUDA-Toolkit-EULA.txt"
# The first CUDA version these parts are written for. An older driver gets a
# warning in the window and may still be tried: the check on the card decides.
DRIVER_CUDA = 12000
CHECK_SECONDS = 15 * 60
_IDENTITY = hashlib.sha256(
    "".join(package[2] for package in PACKAGES).encode("ascii")).hexdigest()
_REMOVE = "remove-at-next-start"


class ExtraError(RuntimeError):
    """A failure with a sentence that can be shown as it is."""


class Cancelled(ExtraError):
    def __init__(self):
        super().__init__("Cancelled. Nothing was installed.")


def _parent():
    return os.path.join(snap_home.home(), "local_ai")


def root():
    return os.path.join(_parent(), "gpu")


def _parts(folder):
    return os.path.join(folder, "parts")


def installed():
    try:
        with open(os.path.join(root(), "installed.json"), encoding="utf-8") as handle:
            record = json.load(handle)
        return (record.get("identity") == _IDENTITY and
                os.path.isdir(os.path.join(_parts(root()), "cupy")))
    except (OSError, ValueError, AttributeError):
        return False


def _inside(path, folder):
    try:
        return os.path.commonpath([os.path.normcase(os.path.abspath(path)),
                                   os.path.normcase(os.path.abspath(folder))]
                                  ) == os.path.normcase(os.path.abspath(folder))
    except ValueError:                       # another drive
        return False


def bundled():
    """Whether this copy of SNAP SLAPPER already has its own NVIDIA parts."""
    try:
        spec = importlib.util.find_spec("cupy")
    except (ImportError, ValueError):
        return False
    return bool(spec and spec.origin) and not _inside(spec.origin, root())


def fits_this_program():
    """The packages are for Windows and for the Python inside our builds."""
    return (os.name == "nt" and sys.version_info[:2] == (3, 12) and
            sys.maxsize > 2 ** 32)


def card():
    """The first NVIDIA card as {"name", "cuda"}, or None. Asks the driver."""
    if os.name != "nt":
        return None
    try:
        driver = ctypes.WinDLL("nvcuda.dll")
        count, device, version = ctypes.c_int(), ctypes.c_int(), ctypes.c_int()
        name = ctypes.create_string_buffer(128)
        if (driver.cuInit(0) or driver.cuDeviceGetCount(ctypes.byref(count)) or
                count.value < 1 or driver.cuDeviceGet(ctypes.byref(device), 0) or
                driver.cuDeviceGetName(name, len(name), device)):
            return None
        driver.cuDriverGetVersion(ctypes.byref(version))
        return {"name": name.value.decode("utf-8", "replace"),
                "cuda": version.value}
    except (OSError, AttributeError):        # no driver, or one without CUDA
        return None


def licence_text():
    """NVIDIA's licence exactly as it comes inside NVIDIA's two packages."""
    here = os.path.dirname(os.path.abspath(__file__))
    for base in (getattr(sys, "_MEIPASS", ""),
                 os.path.dirname(os.path.dirname(here))):
        path = os.path.join(base, "licenses", LICENCE_FILE)
        if base and os.path.isfile(path):
            with open(path, encoding="utf-8", errors="replace") as handle:
                return handle.read()
    raise ExtraError("NVIDIA's licence is missing from this copy of "
                     "SNAP SLAPPER, so the parts cannot be added.")


def _use(folder):
    parts = _parts(folder)
    if parts not in sys.path:
        sys.path.append(parts)               # never ahead of the program's own
        importlib.invalidate_caches()
    # The prepared work lives with the parts, so REMOVE takes it too.
    os.environ["CUPY_CACHE_DIR"] = os.path.join(folder, "prepared")


def activate():
    """Called before CuPy is looked for. True when the extra will be used."""
    try:
        if os.path.isfile(os.path.join(root(), _REMOVE)):
            _delete()
        if not fits_this_program() or not installed() or bundled():
            return False
        _use(root())
        return True
    except Exception:  # noqa: BLE001 - photographs open with or without a card
        return False


def _stop_if(cancelled):
    if cancelled is not None and cancelled():
        raise Cancelled()


class _SameHostRedirects(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        _require_host(newurl)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def _require_host(address):
    parts = urllib.parse.urlsplit(address)
    if parts.scheme != "https" or parts.hostname != _HOST:
        raise ExtraError("The download was sent to a different server, so it "
                         "was stopped. Nothing was installed.")


def _open(address):
    _require_host(address)
    request = urllib.request.Request(
        address, headers={"User-Agent": "SNAP-SLAPPER", "Accept-Encoding": "identity"})
    return urllib.request.build_opener(_SameHostRedirects()).open(request, timeout=30)


def _download(package, folder, done, progress, cancelled):
    name, size, expected, base = package
    path = os.path.join(folder, name)
    digest, received = hashlib.sha256(), 0
    try:
        with _open(base + name) as reply, open(path, "wb") as handle:
            while True:
                _stop_if(cancelled)
                block = reply.read(256 * 1024)
                if not block:
                    break
                received += len(block)
                if received > size:
                    break
                digest.update(block)
                handle.write(block)
                progress("download", done + received, DOWNLOAD_BYTES)
    except ExtraError:
        raise
    except OSError as exc:
        if getattr(exc, "errno", None) == 28:
            raise
        raise ExtraError("The download stopped before it finished. Check the "
                         "internet connection and try again. Nothing was "
                         "installed.") from exc
    if received != size or digest.hexdigest() != expected:
        os.remove(path)
        raise ExtraError("A downloaded file was not the exact file expected, "
                         "so it was deleted without being opened. Nothing was "
                         "installed.")
    return path


def _member_target(info, folder):
    """Where one zipped file goes, or an error for a path that leaves folder."""
    name = info.filename
    pieces = name.rstrip("/").split("/")
    linked = (info.external_attr >> 16) & 0o170000 == 0o120000
    if (not name or linked or "\\" in name or ":" in name or "\0" in name or
            any(piece in ("", ".", "..") or piece != piece.rstrip(" .")
                for piece in pieces)):
        raise ExtraError("A downloaded file held an unsafe path, so it was not "
                         "unpacked. Nothing was installed.")
    target = os.path.join(folder, *pieces)
    if not _inside(target, folder):
        raise ExtraError("A downloaded file held an unsafe path, so it was not "
                         "unpacked. Nothing was installed.")
    return target


def _unpack(paths, folder, progress, cancelled):
    opened = [zipfile.ZipFile(path) for path in paths]
    try:
        # Every path in every package is checked before one file is written.
        work = [(archive, info, _member_target(info, folder))
                for archive in opened for info in archive.infolist()]
        total = sum(info.file_size for _a, info, _t in work)
        done = 0
        for archive, info, target in work:
            _stop_if(cancelled)
            if info.is_dir():
                os.makedirs(target, exist_ok=True)
                continue
            os.makedirs(os.path.dirname(target), exist_ok=True)
            with archive.open(info) as source, open(target, "wb") as handle:
                shutil.copyfileobj(source, handle, 1024 * 1024)
            done += info.file_size
            progress("unpack", done, total)
    except zipfile.BadZipFile as exc:
        raise ExtraError("A downloaded file could not be unpacked. Nothing was "
                         "installed.") from exc
    finally:
        for archive in opened:
            archive.close()


def _check_command(folder):
    if getattr(sys, "frozen", False):
        return [sys.executable, "--gpu-extra-check", folder]
    return [sys.executable, os.path.join(
        os.path.dirname(os.path.abspath(__file__)), "run_slapper_qt.py"),
        "--gpu-extra-check", folder]


def _check(folder, progress, cancelled):
    """Real picture work on the card, in a separate process, so that parts
    which fail are never loaded into SNAP SLAPPER itself."""
    progress("prepare", 0, 0)
    report = os.path.join(folder, "check.json")
    process = subprocess.Popen(
        _check_command(folder), stdin=subprocess.DEVNULL,
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    deadline = time.monotonic() + CHECK_SECONDS
    try:
        while process.poll() is None:
            _stop_if(cancelled)
            if time.monotonic() > deadline:
                raise ExtraError("The card did not finish the test, so nothing "
                                 "was installed.")
            time.sleep(0.1)
    finally:
        if process.poll() is None:
            process.kill()
            process.wait(10)
    try:
        with open(report, encoding="utf-8") as handle:
            result = json.load(handle)
        os.remove(report)
    except (OSError, ValueError):
        result = {}
    if process.returncode != 0 or result.get("ok") is not True:
        reason = str(result.get("reason") or "the test stopped without an answer")
        raise ExtraError("The NVIDIA parts did not work on this card, so "
                         "nothing was installed. SNAP SLAPPER works as before."
                         "\n\nReason: " + reason[:600])


def _clear_leftovers():
    """Folders of ours that a closed or crashed SNAP SLAPPER left a day ago."""
    try:
        entries = list(os.scandir(_parent()))
    except OSError:
        return
    for entry in entries:
        try:
            if (entry.name.startswith(("gpu-new-", "gpu-old-")) and
                    entry.is_dir(follow_symlinks=False) and
                    time.time() - entry.stat().st_mtime > 24 * 3600):
                shutil.rmtree(entry.path, ignore_errors=True)
        except OSError:
            pass


def install(progress=lambda stage, done, total: None, cancelled=None):
    """Download, check, unpack, prove, and only then write the record."""
    if bundled() or not fits_this_program():
        raise ExtraError("This copy of SNAP SLAPPER cannot use the separate "
                         "NVIDIA parts.")
    os.makedirs(_parent(), exist_ok=True)
    _clear_leftovers()
    work = tempfile.mkdtemp(prefix="gpu-new-", dir=_parent())
    placed = False
    try:
        downloads = os.path.join(work, "downloads")
        os.makedirs(downloads)
        paths, done = [], 0
        for package in PACKAGES:
            paths.append(_download(package, downloads, done, progress, cancelled))
            done += package[1]
        _unpack(paths, _parts(work), progress, cancelled)
        shutil.rmtree(downloads)
        # The prepared work remembers where the parts are, so they go to their
        # final folder before the test. Moved afterwards, the first edit would
        # wait half a minute for the same preparation again.
        if os.path.lexists(root()):
            _delete()
        _move(work, root())
        placed = True
        _check(root(), progress, cancelled)
        _stop_if(cancelled)
        record = os.path.join(root(), "installed.json")
        with open(record + ".tmp", "w", encoding="utf-8") as handle:
            json.dump({"identity": _IDENTITY,
                       "files": [package[0] for package in PACKAGES]}, handle, indent=2)
        os.replace(record + ".tmp", record)
        placed = False
    except ExtraError:
        raise
    except OSError as exc:
        if exc.errno == 28:
            raise ExtraError("The disk is full. Nothing was installed.") from exc
        raise ExtraError("The NVIDIA parts could not be saved. Nothing was "
                         "installed.\n\nReason: " + str(exc)[:600]) from exc
    finally:
        shutil.rmtree(work, ignore_errors=True)
        if placed:                           # the test failed or was cancelled
            # Windows needs a moment to let go of the stopped test's files. If
            # it never does, there is no record, so the folder is never used.
            for _attempt in range(20):
                try:
                    _delete()
                    break
                except FileNotFoundError:
                    break
                except (OSError, ExtraError):
                    time.sleep(0.25)


def _move(source, target):
    # A virus scanner can hold a new file open for a moment.
    for attempt in range(20):
        try:
            os.rename(source, target)
            return
        except PermissionError:
            if attempt == 19:
                raise
            time.sleep(0.25)


def _refuse_if_in_use(folder):
    """Windows lets a folder move while a program is using the files in it, but
    does not let those files be deleted. Ask first, so it is all or nothing."""
    for base, _folders, names in os.walk(_parts(folder)):
        for name in names:
            if name.lower().endswith((".dll", ".pyd")):
                with open(os.path.join(base, name), "r+b"):
                    pass


def _delete():
    """Remove our folder and nothing else. A folder that is in use stays whole."""
    folder = root()
    if os.path.islink(folder) or os.path.normcase(os.path.realpath(folder)) != \
            os.path.normcase(os.path.join(os.path.realpath(_parent()), "gpu")):
        raise ExtraError("The NVIDIA folder is a link to another place, so it "
                         "was left alone.")
    _refuse_if_in_use(folder)
    aside = tempfile.mkdtemp(prefix="gpu-old-", dir=_parent())
    try:
        os.rename(folder, os.path.join(aside, "gpu"))
    except OSError:
        os.rmdir(aside)
        raise
    for _attempt in range(20):               # a virus scanner can hold a file
        shutil.rmtree(aside, ignore_errors=True)
        if not os.path.exists(aside):
            break
        time.sleep(0.25)


def remove():
    """True when it is gone, False when it goes at the next start."""
    try:
        _delete()
        return True
    except FileNotFoundError:
        return True
    except PermissionError:
        # Windows keeps loaded files in place until every window using them
        # has closed.
        with open(os.path.join(root(), _REMOVE), "w", encoding="utf-8"):
            pass
        return False


def waiting_to_be_removed():
    return os.path.isfile(os.path.join(root(), _REMOVE))


def _prove():
    """One of everything the card does in SNAP SLAPPER, checked against the
    processor. It also prepares the card, so the first edit is not slow."""
    import numpy as np
    import editor_engine
    import gpu_acceleration
    import highbit_image
    gpu_acceleration.configure("gpu")
    status = gpu_acceleration.status()
    if not status["available"]:
        raise RuntimeError(status["label"])
    rgb = np.random.default_rng(5).random((900, 1200, 3)).astype(np.float32)
    frame = highbit_image.FloatImage(rgb, ("R", "G", "B"))
    limit = 0.5 / 65535.0                    # half of one 16-bit step

    def both(name, work, loose=False):
        gpu_acceleration.configure("cpu")
        plain = work()
        gpu_acceleration.configure("gpu")
        fast = work()
        if plain is None or fast is None:
            raise RuntimeError(f"the card could not do the {name} test")
        off = np.abs(np.asarray(plain, np.float64) - np.asarray(fast, np.float64)) > limit
        # A sharpening threshold can fall either way for a few samples.
        if off.sum() > (8 if loose else 0):
            raise RuntimeError(f"the card gave a different picture in the {name} test")

    edits = (
        ("light and colour", False, {
            "exposure": .5, "contrast": 18, "shadows": 25, "highlights": -20,
            "whites": 10, "blacks": -12, "brightness": 8, "saturation": 20,
            "vibrance": 20, "temperature": 12, "tint": -10, "col_sat_red": 25,
            "col_lum_blue": -25, "clarity": 25, "dehaze": 30, "vignette": -35,
            "vignette_feather": 180, "glow_amount": 15, "glow_size": 55,
            "grain": 12, "split_shadow_amount": 20, "split_highlight_amount": 20,
            "photo_filter_density": 20, "noise_luminance": 20, "noise_colour": 20,
            "curve": [[0, 0], [115, 140], [255, 255]],
            "curve_red": [[0, 8], [255, 248]],
            "level_black": 12, "level_white": 240, "level_gamma": 1.2}),
        ("black and white", False, {
            "black_white": True, "bw_red": 30, "bw_aqua": -20, "texture": -40,
            "grain": 30, "grain_darken": True}),
        ("sharpening", True, {"sharpen": 55, "sharpen_radius": 2.0,
                              "sharpen_reduce_noise": 20, "texture": 20}),
    )
    for name, loose, settings in edits:
        both(name, lambda: highbit_image.apply_adjustments(
            frame, settings, editor_engine.DEFAULT_ADJUSTMENTS).pixels, loose)

    # These two answer None when the card cannot do the work, and SNAP SLAPPER
    # then uses the processor. Here that means the card does not work.
    yy, xx = np.mgrid[:900, :1200].astype(np.float32)
    if gpu_acceleration.resample(rgb, xx + .25, yy + .25) is None:
        raise RuntimeError("the card could not do the resize test")
    both("resize", lambda: highbit_image.resample_coordinates(
        frame, xx + .25, yy + .25).pixels)
    top = highbit_image.FloatImage(rgb[::-1].copy(), ("R", "G", "B"))
    for mode in ("normal", "multiply", "screen", "overlay", "hard_light",
                 "soft_light", "darken", "lighten", "difference", "color",
                 "luminosity"):
        if gpu_acceleration.blend(rgb, top.pixels, None, mode, .6, None) is None:
            raise RuntimeError("the card could not do the layers test")
        both("layers", lambda: highbit_image.blend(frame, top, mode, .6).pixels)


def check_main(folder):
    """The separate process: try the parts in folder and write what happened."""
    result = {"ok": False}
    try:
        _use(folder)
        import gpu_acceleration
        gpu_acceleration.look_again()
        import cupy
        if not _inside(cupy.__file__, folder):
            raise RuntimeError("other NVIDIA parts were found first")
        _prove()
        result["ok"] = True
    except Exception as exc:  # noqa: BLE001 - the reason goes to the window
        result["reason"] = str(exc) or type(exc).__name__
    with open(os.path.join(folder, "check.json"), "w", encoding="utf-8") as handle:
        json.dump(result, handle)
    return 0 if result["ok"] else 3

# ===== SNAPSMACK EOF =====
