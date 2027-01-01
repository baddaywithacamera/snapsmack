"""Does the finished program open, and does it draw a mosaic post?

    SmackPress.exe --self-check FOLDER

Writes result.json and two pictures of the window to FOLDER. It uses a folder of
its own for profiles and posts, reads no saved site and talks to nothing. A test
that only reads the source cannot see a module or file the package left out.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import json
import os
import sys
import time
import traceback
from pathlib import Path

SIZES = ((1480, 900), (1180, 700))
PHOTOS = ((900, 600), (600, 900), (800, 800), (1200, 800))


def _check(out: Path, result: dict) -> None:
    home = out / "home"
    home.mkdir(parents=True, exist_ok=True)
    os.environ["SNAPSMACK_HOME"] = str(home)
    from PySide6.QtCore import QBuffer, QIODevice
    from PySide6.QtGui import QColor, QImage
    from PySide6.QtWidgets import QApplication
    import smackpress_qt  # noqa: F401 — puts coldsnap + _shared on sys.path
    from smackpress import config as sp_config, wp_source
    sp_config._app_dir = lambda: home
    import sumna_offline
    sumna_offline.SESSIONS_ROOT = str(home / "sessions")
    from coldsnap_qt import theme
    from coldsnap_qt.mode_take import MosaicPreview
    from .main_window import MainWindow

    app = QApplication.instance() or QApplication(sys.argv[:1])
    app.setStyleSheet(theme.stylesheet())

    def wait(ready, seconds=20):
        until = time.monotonic() + seconds
        while not ready() and time.monotonic() < until:
            app.processEvents()
            time.sleep(0.01)
        return ready()

    def photo(number):
        image = QImage(*PHOTOS[number], QImage.Format.Format_RGB32)
        image.fill(QColor.fromHsv(number * 80, 160, 200))
        buffer = QBuffer()
        buffer.open(QIODevice.OpenModeFlag.WriteOnly)
        image.save(buffer, "PNG")
        return bytes(buffer.data())

    base = "https://wordpress.example/wp-content/uploads/"
    photos = [{"id": n + 1, "url": f"{base}{n}.png", "filename": f"{n}.png", "alt": ""} for n in range(4)]
    post = {"id": 1, "title": "Self check", "slug": "self-check", "date": "2027-01-01T00:00:00",
            "images": photos, "content_expanded": "<p>Four photos.</p><p>"
            + "".join(f'<img src="{p["url"]}">' for p in photos) + "</p>"}
    window = MainWindow()
    window.take.rail.store = sumna_offline.SessionStore(str(home / "sessions"))
    window.take.rail.session = None
    draft = wp_source.draft_from_wp(post, str(home / "import"),
                                    fetch=lambda url, timeout=60: photo(int(url.rsplit("/", 1)[1][0])))
    window.show()
    window._hand_to_editor(draft, 1, "Self check")
    result["post"] = window.take.body.toPlainText()
    for width, height in SIZES:
        window.resize(width, height)
        end = time.monotonic() + 2
        wait(lambda: time.monotonic() > end, 3)
        window.grab().save(str(out / f"window-{width}x{height}.png"))
        result["windows"].append([window.width(), window.height()])

    tiles = []
    for number in range(4):
        path = home / f"tile-{number}.png"
        path.write_bytes(photo(number))
        tiles.append((number, str(path)))
    preview = MosaicPreview(content_width=760)
    preview.show()
    for layout in ("asymmetric", "columns", "rows", "square"):
        preview.set_mosaic(tiles, layout)
        wait(lambda: len(preview.computed_cells()["items"]) == len(tiles))
        result["mosaics"][layout] = [[round(c[k]) for k in ("x", "y", "width", "height")]
                                     for c in preview.computed_cells()["items"]]


def run(folder: str) -> int:
    out = Path(folder).resolve()
    out.mkdir(parents=True, exist_ok=True)
    result = {"packaged": bool(getattr(sys, "frozen", False)), "post": "", "windows": [], "mosaics": {}, "errors": []}
    # Qt only prints an error raised inside one of its own callbacks.
    sys.excepthook = lambda *error: result["errors"].append("".join(traceback.format_exception(*error)))
    try:
        _check(out, result)
    except BaseException:  # noqa: BLE001 — the report is the point
        result["errors"].append(traceback.format_exc())
    good = (not result["errors"] and "[mosaic=" in result["post"] and len(result["windows"]) == len(SIZES)
            and len(result["mosaics"]) == 4 and all(len(m) == 4 for m in result["mosaics"].values()))
    result["pass"] = good
    (out / "result.json").write_text(json.dumps(result, indent=1), encoding="utf-8")
    os._exit(0 if good else 1)   # the web engine can hang on the way out

# ===== SNAPSMACK EOF =====
