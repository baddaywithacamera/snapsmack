"""Verify the complete staged Windows SUYB build before installation.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

from ast import literal_eval
from pathlib import Path
import argparse
import subprocess
import sys


def verify_runtime(bundle: Path, collect_manifest: Path) -> int:
    """Check every runtime file declared by this PyInstaller build."""
    runtime = (bundle / "_internal").resolve()
    if not runtime.is_dir():
        raise ValueError("The staged _internal runtime directory is missing.")
    if not collect_manifest.is_file():
        raise ValueError("The PyInstaller COLLECT file list is missing.")
    (entries,) = literal_eval(collect_manifest.read_text(encoding="utf-8"))
    if not isinstance(entries, list) or not entries:
        raise ValueError("The PyInstaller COLLECT file list is empty or invalid.")

    seen = set()
    for destination, source, kind in entries:
        if kind == "EXECUTABLE":
            continue
        relative = Path(destination)
        candidate = (runtime / relative).resolve()
        if relative.is_absolute() or not candidate.is_relative_to(runtime):
            raise ValueError(f"Invalid staged runtime path: {destination}")
        if not candidate.is_file():
            raise ValueError(f"Missing staged runtime file: {destination}")
        if kind == "DATA" and candidate.stat().st_size != Path(source).stat().st_size:
            raise ValueError(f"Incomplete staged runtime file: {destination}")
        seen.add(relative)
    if not seen:
        raise ValueError("The PyInstaller COLLECT file list contains no runtime files.")
    return len(seen)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("bundle", type=Path)
    parser.add_argument("collect_manifest", type=Path)
    parser.add_argument("version")
    args = parser.parse_args()

    exe = args.bundle / "suyb.exe"
    verifier = Path(__file__).resolve().parents[1] / "_build" / "verify_exe.py"
    if subprocess.run(
        [sys.executable, str(verifier), str(exe), "--entry", "suyb_launcher", "--version", args.version],
        check=False,
    ).returncode:
        return 1

    try:
        sidecar = args.bundle / "version.txt"
        if sidecar.read_text(encoding="utf-8").strip() != args.version:
            raise ValueError(f"The staged version.txt does not match {args.version}.")
        count = verify_runtime(args.bundle, args.collect_manifest)
    except (OSError, SyntaxError, TypeError, ValueError) as exc:
        print(f"SUYB verification failed: {exc}", file=sys.stderr)
        return 1
    print(f"SUYB staged runtime verified: {count} files.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
