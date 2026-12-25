"""SNAP HQ opens at a useful size and recovers stale window geometry.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

import ast
import re
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
QT_SOURCE = ROOT / "qt_main.py"
MAIN_SOURCE = ROOT / "main.py"
SPEC_SOURCE = ROOT / "hub.spec"


def _function(name):
    tree = ast.parse(QT_SOURCE.read_text(encoding="utf-8"))
    return next(
        node for node in tree.body
        if isinstance(node, ast.FunctionDef) and node.name == name
    )


def _window_method(name):
    tree = ast.parse(QT_SOURCE.read_text(encoding="utf-8"))
    window = next(
        node for node in tree.body
        if isinstance(node, ast.ClassDef) and node.name == "Window"
    )
    return next(
        node for node in window.body
        if isinstance(node, ast.FunctionDef) and node.name == name
    )


def _source_segment(node):
    return ast.get_source_segment(QT_SOURCE.read_text(encoding="utf-8"), node)


def test_release_bumps_for_window_geometry_repair():
    # The geometry repair shipped in 0.7.54 (ec7b9f646). Later builds bump the
    # number on purpose (0.7.56-0.7.60, 9 Dec 2026), so pin the floor, not
    # the current value: a build older than the repair must never ship.
    source = MAIN_SOURCE.read_text(encoding="utf-8")
    match = re.search(r'^BUILD_VERSION = "(\d+)\.(\d+)\.(\d+)"$', source, re.M)
    assert match
    assert tuple(int(part) for part in match.groups()) >= (0, 7, 54)


def test_source_build_uses_repository_icons_before_letter_placeholders():
    source = MAIN_SOURCE.read_text(encoding="utf-8")
    assert 'os.path.dirname(os.path.abspath(__file__))' in source
    assert '"INSTANT REPLAY": "instantreplay-simple.ico"' in source
    assert '"GHOSTED": "ghosted-simple.ico"' in source
    assert '"KEYS PLEASE": "keysplease-simple.ico"' in source
    assert (ROOT / "icons" / "instantreplay-simple.png").is_file()
    assert (ROOT / "icons" / "ghosted-simple.png").is_file()
    assert (ROOT / "icons" / "keysplease-simple.png").is_file()


def test_fed_up_subtitle_uses_product_casing():
    # SS-1593 (1791e7416) moved the migration roster out of qt_main.py into
    # main.py; the Qt window now reuses core.MIGRATION_ROSTER.
    main_source = MAIN_SOURCE.read_text(encoding="utf-8")
    qt_source = QT_SOURCE.read_text(encoding="utf-8")
    assert "MIGRATION_ROSTER = core.MIGRATION_ROSTER" in qt_source
    assert '("FED UP", "Fediverse → SNAPSMACK"' in main_source
    assert 'Fediverse → SnapSmack' not in main_source
    assert 'Fediverse → SnapSmack' not in qt_source


def test_hq_build_embeds_the_authoritative_windows_version():
    source = SPEC_SOURCE.read_text(encoding="utf-8")
    assert "from PyInstaller.utils.win32.versioninfo import" in source
    assert "target.id == 'BUILD_VERSION'" in source
    assert "StringStruct('FileVersion', _build_version)" in source
    assert "StringStruct('ProductVersion', _build_version)" in source
    # Since b72d8d82c the shared desktop_version stamper wraps HQ's own
    # resource rather than replacing it: EXE(version=...) must still be
    # built from _windows_version.
    exe = next(
        node for node in ast.walk(ast.parse(source))
        if isinstance(node, ast.Call) and isinstance(node.func, ast.Name)
        and node.func.id == "EXE"
    )
    version = next(kw.value for kw in exe.keywords if kw.arg == "version")
    assert any(
        isinstance(node, ast.Name) and node.id == "_windows_version"
        for node in ast.walk(version)
    )


def test_first_launch_uses_full_taskbar_safe_height():
    source = _source_segment(_window_method("_fit_to_screen"))
    assert "available.height()" in source
    assert "available.height() * .88" not in source
    assert "self.content.sizeHint().height()" in source
    assert "self.move(available.center() - self.rect().center())" in source


def test_geometry_is_versioned_saved_and_restored():
    source = QT_SOURCE.read_text(encoding="utf-8")
    restore = _source_segment(_window_method("_restore_saved_geometry"))
    close = _source_segment(_window_method("closeEvent"))

    # Each bump discards saved sizes once: 2 was the 0.7.54 repair, 3 came with
    # the MAKE / PUBLISH & SORT / KEEP sections (8ece07750). It never goes
    # back below the repair, and restore and close both use the constant.
    schema = re.search(r"^WINDOW_GEOMETRY_SCHEMA = (\d+)$", source, re.M)
    assert schema and int(schema.group(1)) >= 2
    assert 'self.settings.value("window/normal_geometry")' in restore
    assert 'self.settings.value("window/geometry_schema", 0, type=int)' in restore
    assert "self.restoreGeometry(geometry)" in restore
    assert "_frame_intersects_any_screen" in restore
    assert "self._fit_to_screen()" in restore
    assert 'self.settings.setValue("window/normal_geometry", self.saveGeometry())' in close
    assert 'self.settings.setValue("window/geometry_schema", WINDOW_GEOMETRY_SCHEMA)' in close


def test_offscreen_detection_checks_every_available_screen():
    function = _function("_frame_intersects_any_screen")
    namespace = {}
    exec(compile(ast.Module(body=[function], type_ignores=[]), str(QT_SOURCE), "exec"), namespace)
    visible = namespace["_frame_intersects_any_screen"]

    class Rect:
        def __init__(self, token):
            self.token = token

        def intersects(self, frame):
            return self.token == frame.token

    class Screen:
        def __init__(self, token):
            self.rect = Rect(token)

        def availableGeometry(self):
            return self.rect

    assert visible(Rect("right"), [Screen("left"), Screen("right")]) is True
    assert visible(Rect("missing"), [Screen("left"), Screen("right")]) is False


# ===== SNAPSMACK EOF =====
