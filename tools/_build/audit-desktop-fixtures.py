"""Inventory test providers in the Python bundles launched by SNAP HQ."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

import argparse
import ast
import json
import marshal
from pathlib import Path
import re
from types import CodeType

from PyInstaller.archive.readers import CArchiveReader
from PyInstaller.loader.pyimod01_archive import ArchiveReadError


FIXTURE_CLASS = re.compile(r"^(Fake|Demo|Sample)([A-Z_]|$)")


def roster(repo):
    source = ast.parse((repo / "tools/hub/main.py").read_text(encoding="utf-8"))
    paths = {}
    for statement in source.body:
        if not isinstance(statement, ast.Assign):
            continue
        if not any(isinstance(target, ast.Name) and target.id in {"LAUNCH_SECTIONS", "MIGRATION_ROSTER"}
                   for target in statement.targets):
            continue
        for call in ast.walk(statement.value):
            if (isinstance(call, ast.Call) and isinstance(call.func, ast.Attribute)
                    and call.func.attr == "join" and len(call.args) == 3
                    and isinstance(call.args[0], ast.Name) and call.args[0].id == "_R"):
                tool, exe = (ast.literal_eval(argument) for argument in call.args[1:])
                paths[tool] = Path(tool) / exe
    if not paths:
        raise ValueError("No desktop launch paths could be read from SNAP HQ.")
    return paths


def fixture_classes(code):
    found = []
    for inner in code.co_consts:
        if not isinstance(inner, CodeType):
            continue
        if FIXTURE_CLASS.match(inner.co_name) and "__module__" in inner.co_names and "__qualname__" in inner.co_names:
            found.append(inner.co_name)
        found.extend(fixture_classes(inner))
    return found


def first_party_roots(repo, tool):
    roots = set()
    for directory in (repo / "tools" / tool, repo / "tools/_shared"):
        for entry in directory.glob("*"):
            if entry.is_dir() and (entry / "__init__.py").is_file():
                roots.add(entry.name)
            elif entry.suffix == ".py":
                roots.add(entry.stem)
    return roots


def inspect(executable, roots):
    result = {"executable": str(executable), "status": "NOT CHECKED", "classes": []}
    if not executable.is_file():
        return {**result, "reason": "Executable missing at the launcher path."}
    try:
        archive = CArchiveReader(str(executable))
        pyz = archive.open_embedded_archive("PYZ.pyz")
        selected = [name for name in pyz.toc if name.split(".")[0] in roots]
        for name in selected:
            code = pyz.extract(name)
            if isinstance(code, CodeType):
                result["classes"].extend(f"{name}.{cls}" for cls in fixture_classes(code))
        scripts = [(name, toc) for name, toc in archive.toc.items()
                   if toc[-1] == "s" and not name.startswith(("pyi_", "pyiboot"))]
        for name, _ in scripts:
            code = marshal.loads(archive.extract(name))
            result["classes"].extend(f"{name}.{cls}" for cls in fixture_classes(code))
        result["inspected_modules"] = len(selected) + len(scripts)
    except (ArchiveReadError, EOFError, OSError, ValueError) as exc:
        return {**result, "reason": f"Python bundle could not be inspected: {exc}"}
    if not result["inspected_modules"]:
        return {**result, "reason": "No first-party Python modules matched."}
    result["status"] = "LABEL REVIEW" if result["classes"] else "PASS"
    result["classes"] = sorted(set(result["classes"]))
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", required=True, type=Path, help="SNAP HQ's executable root")
    parser.add_argument("--tool", help="Inspect one launcher slot")
    parser.add_argument("--candidate", type=Path, help="Inspect a scratch build for --tool")
    parser.add_argument("--strict", action="store_true", help="Require every selected bundle to pass")
    args = parser.parse_args()
    repo = Path(__file__).resolve().parents[2]
    paths = roster(repo)
    if args.tool and args.tool not in paths:
        parser.error(f"unknown tool: {args.tool}")
    if args.candidate and not args.tool:
        parser.error("--candidate requires --tool")
    tools = [args.tool] if args.tool else paths
    results = {
        tool: inspect(args.candidate or args.root / paths[tool], first_party_roots(repo, tool))
        for tool in tools
    }
    print(json.dumps(results, indent=2))
    return int(args.strict and any(row["status"] != "PASS" for row in results.values()))


if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
