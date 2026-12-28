"""SS-1440: tools/check-eof.py must check only specified paths when given CLI targets."""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import importlib.util
import io
import os
import tempfile
from contextlib import redirect_stdout
from pathlib import Path


def _load_check_eof():
    script = Path(__file__).resolve().parents[1] / "check-eof.py"
    spec = importlib.util.spec_from_file_location("check_eof", str(script))
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def _write_php(path: Path, with_eof: bool = True) -> Path:
    body = "<?php\n// SNAPSMACK_EOF_HEADER\n//     // ===== SNAPSMACK EOF =====\n$x = 1;\n"
    if with_eof:
        body += "// ===== SNAPSMACK EOF =====\n"
    path.write_text(body, encoding="utf-8")
    return path


def _run_main(mod, argv: list[str]) -> tuple[int, str]:
    buf = io.StringIO()
    with redirect_stdout(buf):
        rc = mod.main(argv)
    return rc, buf.getvalue()


def test_explicit_clean_files_check_only_those_files():
    mod = _load_check_eof()
    with tempfile.TemporaryDirectory() as tmp:
        p1 = _write_php(Path(tmp) / "a.php", with_eof=True)
        p2 = _write_php(Path(tmp) / "b.php", with_eof=True)
        rc, out = _run_main(mod, [str(p1), str(p2)])
        assert rc == 0
        assert "Scanning 2 specified file(s)" in out
        assert "Checked 2 files" in out
        assert "0 failed." in out


def test_explicit_broken_file_fails_without_sweeping_repo():
    mod = _load_check_eof()
    with tempfile.TemporaryDirectory() as tmp:
        good = _write_php(Path(tmp) / "good.php", with_eof=True)
        bad = _write_php(Path(tmp) / "bad.php", with_eof=False)
        rc, out = _run_main(mod, [str(good), str(bad)])
        assert rc == 1
        assert "Checked 2 files" in out
        assert "1 failed." in out
        assert "bad.php" in out


def test_markers_mode_respects_explicit_paths():
    mod = _load_check_eof()
    with tempfile.TemporaryDirectory() as tmp:
        good = _write_php(Path(tmp) / "good.php", with_eof=True)
        bad = _write_php(Path(tmp) / "bad.php", with_eof=False)
        rc_good, out_good = _run_main(mod, ["--markers", str(good)])
        assert rc_good == 0
        assert out_good == ""
        rc_bad, out_bad = _run_main(mod, ["--markers", str(good), str(bad)])
        assert rc_bad == 1
        assert "1 file(s) missing the EOF marker" in out_bad


def test_missing_explicit_file_fails_loudly():
    mod = _load_check_eof()
    with tempfile.TemporaryDirectory() as tmp:
        missing = os.path.join(tmp, "does-not-exist.php")
        rc, out = _run_main(mod, [missing])
        assert rc == 1
        assert "MISSING: file not found" in out


def test_directory_argument_scans_only_that_directory():
    mod = _load_check_eof()
    with tempfile.TemporaryDirectory() as tmp:
        _write_php(Path(tmp) / "one.php", with_eof=True)
        _write_php(Path(tmp) / "two.php", with_eof=False)
        rc, out = _run_main(mod, [tmp])
        assert rc == 1
        assert "Checked 2 files" in out
        assert "1 failed." in out


def test_no_arguments_uses_repo_wide_tracked_files(monkeypatch):
    mod = _load_check_eof()
    with tempfile.TemporaryDirectory() as tmp:
        good = _write_php(Path(tmp) / "tracked.php", with_eof=True)
        called = []
        monkeypatch.setattr(mod, "get_tracked_files", lambda: (called.append(True), [str(good)])[1])
        rc, out = _run_main(mod, [])
        assert called == [True]
        assert rc == 0
        assert "Scanning 1 tracked files" in out

# ===== SNAPSMACK EOF =====
