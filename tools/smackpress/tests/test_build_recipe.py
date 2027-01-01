"""The packaged SMACKPRESS carries what COLD SNAP's editor needs to start and preview."""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import json
import os
import re
import subprocess
import sys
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


def test_the_mosaic_preview_finds_every_file_it_names():
    packed = {f"{folder}/{Path(source).name}" for source, folder in _recipe()["Analysis"]["datas"]}
    assert all((TOOL / source).is_file() for source, _ in _recipe()["Analysis"]["datas"])
    browser = (COLDSNAP / "coldsnap_qt" / "mosaic_browser.py").read_text(encoding="utf-8")
    named = re.findall(r'(?:src|href)="((?:js|css)/[^"]+)"', browser)
    assert len(named) == 5
    assert {f"preview_engines/{name}" for name in named} <= packed
    assert "assets/coldsnap-mosaic-preview.js" in packed


def test_the_program_opens_and_draws_a_mosaic_post(tmp_path):
    """From source here. build.bat runs the same check on the finished program."""
    env = dict(os.environ, SNAPSMACK_HOME=str(tmp_path / "home"), QT_QPA_PLATFORM="offscreen",
               QT_QPA_FONTDIR=os.path.join(os.environ.get("WINDIR", ""), "Fonts"))
    done = subprocess.run([sys.executable, str(TOOL / "smackpress_qt_launcher.py"), "--self-check", str(tmp_path)],
                          env=env, capture_output=True, text=True, timeout=120)
    result = json.loads((tmp_path / "result.json").read_text(encoding="utf-8"))
    assert result["errors"] == []
    assert result["cut_off"] == []   # every button in the editor's bottom row shows its words
    assert done.returncode == 0 and result["pass"] is True
    assert result["windows"] == [[1480, 900], [1180, 700]]


def test_the_program_sets_up_graphics_before_anything_else_from_qt():
    source = (TOOL / "smackpress_qt" / "app.py").read_text(encoding="utf-8")
    assert source.index("    configure_windows_graphics()") < source.index("from PySide6")


def test_the_build_starts_the_finished_program_before_installing_it():
    script = (TOOL / "build.bat").read_text(encoding="ascii")
    build, check = script.index("--clean SmackPress.spec"), script.index('/wait "dist\\SmackPress.exe" --self-check')
    private, refuse = script.index('set "SNAPSMACK_HOME='), script.index('"%CHECK_RESULT%"=="0" goto fail')
    assert build < private < check < refuse < script.index('copy /y "dist\\SmackPress.exe"')


# ===== SNAPSMACK EOF =====
