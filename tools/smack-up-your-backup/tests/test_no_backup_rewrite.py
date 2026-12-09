"""SUYB never rewrites an existing backup (Sean, 7 Dec 2026, SS-1758 gap 3).

"when i do a new full backup i want a new full backup. i dont tamper with old
backups. that's buying trouble."

CLEAN UP DUPES (DedupeEngine) rewrote older backup ZIPs in place to strip files
also held in newer ones. It was removed. This test reads every SUYB module and
holds the line:
  - no ZIP is ever opened to append ("a") or in any mode but read or write;
  - a ZIP is opened for writing only where a NEW backup file is created,
    and those places are named here with the reason;
  - nothing called Dedupe* exists anywhere in SUYB;
  - the coverage engine only reads;
  - the old core entry point refuses with a plain message.
"""

# SNAPSMACK_EOF_HEADER

import ast
import os
import sys

import pytest

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if HERE not in sys.path:
    sys.path.insert(0, HERE)

SKIP_DIRS = {"tests", "dist", "build", "__pycache__", "assets"}

# Every place SUYB may open a ZIP for writing, and why each is a NEW file.
NEW_BACKUP_WRITERS = {
    "backup_engine.py": "writes a new timestamped <site>_backup_<ts>.zip",
    "slap_happy.py": "writes a new SLAP-HAPPY-<mode>-<stamp>.zip via a temp file",
}


def _modules():
    for base, dirs, names in os.walk(HERE):
        dirs[:] = [d for d in dirs if d not in SKIP_DIRS and not d.startswith(".")]
        for name in names:
            if name.endswith(".py"):
                path = os.path.join(base, name)
                yield os.path.relpath(path, HERE).replace(os.sep, "/"), path


def _zip_opens(tree):
    """(mode, lineno) for every zipfile.ZipFile(...) call."""
    for node in ast.walk(tree):
        if not isinstance(node, ast.Call):
            continue
        func = node.func
        name = func.attr if isinstance(func, ast.Attribute) else getattr(func, "id", "")
        if name != "ZipFile":
            continue
        mode = "r"
        if len(node.args) >= 2:
            mode = node.args[1].value if isinstance(node.args[1], ast.Constant) else "?"
        for kw in node.keywords:
            if kw.arg == "mode":
                mode = kw.value.value if isinstance(kw.value, ast.Constant) else "?"
        yield mode, node.lineno


def test_no_zip_is_opened_to_append_or_in_an_unknown_mode():
    bad = []
    for rel, path in _modules():
        tree = ast.parse(open(path, encoding="utf-8").read())
        for mode, line in _zip_opens(tree):
            if mode not in ("r", "w"):
                bad.append(f"{rel}:{line} mode={mode!r}")
    assert bad == [], bad


def test_zip_writes_only_where_a_new_backup_is_created():
    writers = set()
    for rel, path in _modules():
        tree = ast.parse(open(path, encoding="utf-8").read())
        if any(mode == "w" for mode, _ in _zip_opens(tree)):
            writers.add(rel)
    assert writers <= set(NEW_BACKUP_WRITERS), sorted(writers - set(NEW_BACKUP_WRITERS))


def test_nothing_called_dedupe_exists():
    found = []
    for rel, path in _modules():
        tree = ast.parse(open(path, encoding="utf-8").read())
        for node in ast.walk(tree):
            names = []
            if isinstance(node, (ast.ClassDef, ast.FunctionDef)):
                names = [node.name]
            elif isinstance(node, ast.ImportFrom):
                names = [a.name for a in node.names]
            for n in names:
                if "dedupe" in n.lower() and n != "start_dedupe":
                    found.append(f"{rel}: {n}")
    assert found == [], found


def test_coverage_engine_only_reads():
    path = os.path.join(HERE, "coverage_engine.py")
    tree = ast.parse(open(path, encoding="utf-8").read())
    assert all(mode == "r" for mode, _ in _zip_opens(tree))
    # File-system calls only (os.replace, shutil.move, tempfile.mkstemp …);
    # str.replace on a filename is not a write.
    fs_calls = {f"{n.func.value.id}.{n.func.attr}" for n in ast.walk(tree)
                if isinstance(n, ast.Call) and isinstance(n.func, ast.Attribute)
                and isinstance(n.func.value, ast.Name)
                and n.func.value.id in ("os", "shutil", "tempfile")}
    for forbidden in ("os.replace", "os.rename", "os.remove", "os.unlink",
                      "shutil.move", "shutil.copy2", "shutil.copyfile", "tempfile.mkstemp"):
        assert forbidden not in fs_calls, forbidden


def test_old_core_entry_point_refuses():
    pytest.importorskip("suyb_core")
    import suyb_core
    with pytest.raises(ValueError, match="no longer rewrites backups"):
        suyb_core.start_dedupe("any-site")

# ===== SNAPSMACK EOF =====
