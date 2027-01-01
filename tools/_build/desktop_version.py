"""Build the Windows version metadata from the application version literal.

# SNAPSMACK_EOF_HEADER
"""

import argparse
import ast
import os
from pathlib import Path
import re
import tempfile


def read_python_version(source, symbol="BUILD_VERSION"):
    source = Path(source)
    tree = ast.parse(source.read_text(encoding="utf-8-sig"), filename=str(source))
    values = [
        node.value.value
        for node in tree.body
        if isinstance(node, ast.Assign)
        and isinstance(node.value, ast.Constant)
        and any(isinstance(target, ast.Name) and target.id == symbol for target in node.targets)
    ]
    if len(values) != 1:
        raise ValueError(f"Expected one {symbol} literal in {source}")
    version_parts(values[0])
    return values[0]


def version_parts(version):
    match = isinstance(version, str) and re.fullmatch(
        r"(\d{1,5})\.(\d{1,5})\.(\d{1,5})(?:[-+][0-9A-Za-z.-]+)?", version
    )
    if not match:
        raise ValueError(f"Invalid desktop version: {version!r}")
    parts = tuple(map(int, match.groups())) + (0,)
    if not any(parts) or any(part > 65535 for part in parts):
        raise ValueError(f"Desktop version is outside the Windows version range: {version}")
    return parts


def windows_resource(version, product, original=None):
    if os.name != "nt":
        return None  # only Windows programs carry a version resource
    from PyInstaller.utils.win32 import versioninfo

    parts = version_parts(version)
    if original is None:
        return versioninfo.VSVersionInfo(
            versioninfo.FixedFileInfo(filevers=parts, prodvers=parts),
            [
                versioninfo.StringFileInfo([
                    versioninfo.StringTable("040904b0", [
                        versioninfo.StringStruct("FileDescription", product),
                        versioninfo.StringStruct("ProductName", product),
                        versioninfo.StringStruct("FileVersion", version),
                        versioninfo.StringStruct("ProductVersion", version),
                    ])
                ]),
                versioninfo.VarFileInfo([versioninfo.VarStruct("Translation", [1033, 1200])]),
            ],
        )
    resource = (
        versioninfo.load_version_info_from_text_file(original)
        if isinstance(original, (str, os.PathLike)) else original
    )
    for prefix in ("file", "product"):
        setattr(resource.ffi, prefix + "VersionMS", (parts[0] << 16) | parts[1])
        setattr(resource.ffi, prefix + "VersionLS", (parts[2] << 16) | parts[3])
    for group in resource.kids:
        if isinstance(group, versioninfo.StringFileInfo):
            for table in group.kids:
                for value in table.kids:
                    if value.name in ("FileVersion", "ProductVersion"):
                        value.val = version
    return resource


def write_sidecar(executable, version):
    executable = Path(executable)
    if os.name != "nt":
        version_parts(version)
        executable.with_name("version.txt").write_text(version + "\n", encoding="ascii")
        return
    from PyInstaller.utils.win32 import versioninfo

    resource = versioninfo.read_version_info_from_executable(str(executable))
    actual = {
        value.val
        for group in resource.kids
        if isinstance(group, versioninfo.StringFileInfo)
        for table in group.kids
        for value in table.kids
        if value.name in ("FileVersion", "ProductVersion")
    }
    if actual != {version}:
        raise ValueError(f"{executable} has version {sorted(actual)}, expected {version}")
    with tempfile.NamedTemporaryFile(
        mode="w", encoding="ascii", newline="\n", dir=executable.parent, delete=False
    ) as stream:
        pending = Path(stream.name)
        stream.write(version + "\n")
    try:
        pending.replace(executable.with_name("version.txt"))
    finally:
        pending.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    resource = commands.add_parser("resource")
    resource.add_argument("source")
    resource.add_argument("product")
    resource.add_argument("output", type=Path)
    sidecar = commands.add_parser("sidecar")
    sidecar.add_argument("executable")
    sidecar.add_argument("version")
    arguments = parser.parse_args()
    if arguments.command == "resource":
        version = read_python_version(arguments.source)
        arguments.output.parent.mkdir(parents=True, exist_ok=True)
        arguments.output.write_text(str(windows_resource(version, arguments.product)), encoding="utf-8")
    else:
        write_sidecar(arguments.executable, arguments.version)


if __name__ == "__main__":
    main()


# ===== SNAPSMACK EOF =====
