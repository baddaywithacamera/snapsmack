"""The packaged SMACKPRESS carries what COLD SNAP's editor needs to start and preview."""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import re
from pathlib import Path
from types import SimpleNamespace

TOOL = Path(__file__).resolve().parents[1]
COLDSNAP = TOOL.parent / "coldsnap"


def _recipe():
    """Run the real recipe with stand-ins for PyInstaller's own steps."""
    seen = {}

    def step(name):
        def run(*args, **kwargs):
            seen[name] = kwargs
            return SimpleNamespace(pure=[], scripts=[], binaries=[], datas=[], name=kwargs.get("name", ""))
        return run
    source = (TOOL / "SmackPress.spec").read_text(encoding="utf-8")
    # The last step writes a version file beside the finished program, and there is none.
    source, count = re.subn(r"(?m)^_desktop_metadata\['write_sidecar'\].*$", "", source)
    assert count == 1
    source = source.replace("_desktop_metadata['windows_resource'](_desktop_version, 'SMACKPRESS')", "None")
    exec(compile(source, "SmackPress.spec", "exec"),
         {"SPECPATH": str(TOOL), **{n: step(n) for n in ("Analysis", "PYZ", "EXE", "COLLECT")}})
    return seen


def test_nothing_the_editor_imports_is_left_out():
    analysis = _recipe()["Analysis"]
    imported = set()
    for path in [*(COLDSNAP / "coldsnap_qt").glob("*.py"), *(TOOL / "smackpress_qt").glob("*.py")]:
        imported |= set(re.findall(r"(?m)^\s*from (PySide6\.\w+) import", path.read_text(encoding="utf-8")))
    assert "PySide6.QtWebEngineWidgets" in imported
    assert imported & set(analysis["excludes"]) == set()
    assert "unittest" in analysis["excludes"]   # or the program takes itself for a test run


def test_the_mosaic_preview_finds_every_file_it_names():
    packed = {f"{folder}/{Path(source).name}" for source, folder in _recipe()["Analysis"]["datas"]}
    assert all(Path(source).is_file() for source, _ in _recipe()["Analysis"]["datas"])
    browser = (COLDSNAP / "coldsnap_qt" / "mosaic_browser.py").read_text(encoding="utf-8")
    named = re.findall(r'(?:src|href)="((?:js|css)/[^"]+)"', browser)
    assert len(named) == 5
    assert {f"preview_engines/{name}" for name in named} <= packed
    assert "assets/coldsnap-mosaic-preview.js" in packed


def test_it_is_a_folder_like_cold_snap():
    seen = _recipe()
    assert seen["EXE"]["exclude_binaries"] is True
    assert seen["COLLECT"]["name"] == seen["EXE"]["name"] == "SmackPress"


# ===== SNAPSMACK EOF =====
