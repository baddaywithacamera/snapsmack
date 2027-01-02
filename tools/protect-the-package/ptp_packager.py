# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT YOUR PACKAGE (PTP) — Core Release Packager (SS-1523).

Direct Python port of the packaging, exclusion, SMACKBACK manifest,
tripwire, version-stamping, and SHA-256 checksum logic from
smack-central/sc-release.php and smack-central/sc-release-paths.php.
"""

from __future__ import annotations

import hashlib
import json
import os
import re
import subprocess
import tempfile
import zipfile
from dataclasses import dataclass, field
from datetime import datetime, timezone
from pathlib import Path
from typing import Iterable, Optional


# Exact safety exclusions from smack-central/sc-release.php ($always_exclude)
ALWAYS_EXCLUDE: tuple[str, ...] = (
    "assets/fonts/",
    "skins/",
    "tools/",
    "projects/",
    "smack-central/",
    "tests/",
    "_review/",
    "_continuity/",
    "wip/",
    "core/tests/",
    "_spec/",
    "docs/",
    "screenshots/",
    "media_assets/",
    "secaudits/",
    "claude/",
    "opaudits/",
    "migrations/",
    "database/",
    "data/",
    "logs/",
    "outputs/",
    "reference/",
    "CLAUDE.md",
    "CHANGELOG.md",
    "README.md",
    ".gitignore",
    "backfill-checksums.php",
    "backfill-thumbs.php",
    "smack-central-current.zip",
    ".well-known/",
)

# Exact force-includes from smack-central/sc-release.php ($always_include)
ALWAYS_INCLUDE: frozenset[str] = frozenset({
    "database/schema/snapsmack_canonical.sql",
    "assets/ASSET-INVENTORY.json",
    "protected_paths.json",
    "core/htaccess-template",
})

# Exact runtime extension allowlist from smack-central/sc-release.php
ALLOW_EXTENSIONS: frozenset[str] = frozenset({
    "php", "css", "js", "txt", "png", "jpg", "jpeg", "gif", "svg", "ico", "webp",
})

# Exact dev-dir tripwire from smack-central/sc-release.php ($dev_dir_tripwire)
DEV_DIR_TRIPWIRE: tuple[str, ...] = (
    "tests/",
    "wip/",
    "core/tests/",
    "smack-central/",
    "_spec/",
    "opaudits/",
    "secaudits/",
    "claude/",
)

# Exact runtime PNG exceptions from smack-central/sc-release-paths.php
SC_RELEASE_RUNTIME_PNGS: frozenset[str] = frozenset()

_EVIDENCE_PATH_RE = re.compile(
    r"(?:^|/)(?:_review|_continuity|tests|evidence|captures|[^/]+-captures)/",
    re.IGNORECASE,
)
_SCREENSHOT_EXT_RE = re.compile(r"\.(png|jpe?g|gif|webp|bmp|avif)$")
_CANONICAL_SCHEMA = "database/schema/snapsmack_canonical.sql"
_PIXELIX_FILES = ("pixelfed-api.php", "core/gram-client-authoring.php", "core/htaccess-template")
_PIXELIX_ROUTES = (b"pixelfed-api.php?route=api/v$1/$2", b"pixelfed-api.php?route=oauth/$1")
_SCHEMA_TABLE_RE = re.compile(
    rb'CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[\x60"]?(snap_[a-z_]+)', re.I
)
_TABLE_REFERENCE_RE = re.compile(
    rb'\b(?:DELETE\s+FROM|FROM|JOIN|INTO|UPDATE|ALTER\s+TABLE|TRUNCATE(?:\s+TABLE)?|'
    rb'CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?)'
    rb'\s+[\x60"]?(snap_[a-z_]+)', re.I
)
# Central reads table names only from PHP strings, never from comments or page
# text, and does not expect these two tables: the directory site creates its own
# (smack-central/sc-release.php). Same rules here, or a stable build is refused. (SS-2232)
_DIRECTORY_ROLE_TABLES = frozenset({b"snap_directory_listings", b"snap_directory_feed_items"})
_PHP_PIECE_RE = re.compile(
    rb"""\?>.*?(?:<\?(?:php\b|=)|\Z)
    | /\*.*?\*/
    | (?://|\#(?!\[))(?:(?!\?>)[^\r\n])*
    | <<<[ \t]*(?P<quote>['"]?)(?P<label>\w+)(?P=quote)\r?\n(?P<heredoc>.*?)^[ \t]*(?P=label)\b
    | (?P<string>'(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*")""",
    re.S | re.M | re.X,
)


def _referenced_tables(source: bytes) -> set[bytes]:
    """Table names used in the SQL strings of one PHP file."""
    found: set[bytes] = set()
    for piece in _PHP_PIECE_RE.finditer(b"?>" + source):
        text = piece.group("string") or piece.group("heredoc")
        if text:
            found.update(name.lower() for name in _TABLE_REFERENCE_RE.findall(text))
    return found


_SETUP_KEY_RE = re.compile(
    rb"define\s*\(\s*'SETUP_RELEASE_PUBKEY'\s*,\s*'[0-9a-fA-F]{64}'\s*\)"
)
_VERSION_RE = re.compile(r"define\('SNAPSMACK_VERSION',\s*'[^']+'\)")
_VERSION_SHORT_RE = re.compile(r"define\('SNAPSMACK_VERSION_SHORT',\s*'[^']+'\)")


def sc_is_release_evidence_path(path: str) -> bool:
    """Exact port of sc_is_release_evidence_path() in sc-release-paths.php."""
    return _EVIDENCE_PATH_RE.search(path) is not None


def sc_release_zip_path_is_evidence(zrel: str) -> bool:
    """Exact port of sc_release_zip_path_is_evidence() in sc-release-paths.php."""
    if sc_is_release_evidence_path(zrel):
        return True
    ext = os.path.splitext(zrel)[1].lstrip(".").lower()
    if ext != "png":
        return False
    if zrel.startswith("assets/") or zrel.startswith("skins/"):
        return False
    return zrel not in SC_RELEASE_RUNTIME_PNGS


def _compute_eof_signature(content: bytes) -> Optional[str]:
    """Exact port of SMACKBACK EOF signature extraction in sc-release.php."""
    if content == b"":
        return None
    if b"\x00" in content:
        return "NULL_BYTES"
    tail = content[-1024:].decode("utf-8", errors="replace")
    for line in reversed(tail.split("\n")):
        stripped = line.rstrip()
        if stripped != "":
            return stripped[:512]
    return None


def _addslashes_php(value: str) -> str:
    return value.replace("\\", "\\\\").replace("'", "\\'").replace('"', '\\"').replace("\x00", "\\0")


@dataclass
class BuildResult:
    ok: bool
    message: str
    zip_path: Optional[str] = None
    checksum_sha256: str = ""
    size_bytes: int = 0
    included_count: int = 0
    skipped_count: int = 0
    monitored_count: int = 0
    source_commit: str = ""
    publication_dir: Optional[str] = None
    fedup_path: Optional[str] = None


def export_git_archive_zip(repo_path: str, git_ref: str, dest_zip: str, prefix: str = "snapsmack/") -> None:
    """Create a raw Git archive ZIP for a named tag or commit from the repo root."""
    if not git_ref or any(c.isspace() for c in git_ref):
        raise ValueError("Invalid Git tag or commit reference.")
    top = subprocess.run(
        ["git", "-C", repo_path, "rev-parse", "--show-toplevel"],
        capture_output=True, text=True, check=False,
    )
    root = top.stdout.strip() if top.returncode == 0 and top.stdout.strip() else repo_path
    cmd = [
        "git", "-C", root, "archive",
        "--format=zip",
        f"--prefix={prefix}",
        "-o", dest_zip,
        git_ref,
    ]
    proc = subprocess.run(cmd, capture_output=True, text=True, check=False)
    if proc.returncode != 0:
        raise RuntimeError(f"git archive failed for '{git_ref}': {proc.stderr.strip() or proc.stdout.strip()}")


def resolve_git_commit(repo_path: str, git_ref: str) -> str:
    """Resolve a tag, branch, or commitish to its full 40-char SHA."""
    proc = subprocess.run(
        ["git", "-C", repo_path, "rev-parse", "--verify", f"{git_ref}^{{commit}}"],
        capture_output=True, text=True, check=False,
    )
    if proc.returncode != 0:
        raise RuntimeError(f"Could not resolve Git ref '{git_ref}': {proc.stderr.strip()}")
    return proc.stdout.strip()


def list_git_tags(repo_path: str, limit: int = 40) -> list[str]:
    """List recent Git tags (newest first) for UI selection."""
    proc = subprocess.run(
        ["git", "-C", repo_path, "tag", "--sort=-creatordate"],
        capture_output=True, text=True, check=False,
    )
    if proc.returncode != 0:
        return []
    return [line.strip() for line in proc.stdout.splitlines() if line.strip()][:limit]


def package_release_from_source_zip(
    src_zip_path: str,
    zip_dest: str,
    tag: str,
    *,
    prefix: str = "snapsmack/",
    include_files: Optional[Iterable[str]] = None,
    distribution: str = "blog",
    generated_at: Optional[str] = None,
) -> BuildResult:
    """
    Port of sc_build_release_zip() from smack-central/sc-release.php.

    Filters a Git archive ZIP using ALWAYS_EXCLUDE, ALWAYS_INCLUDE,
    sc_is_release_evidence_path(), key/screenshot filters, ALLOW_EXTENSIONS,
    builds smackback-manifest.json, and enforces the dev-dir/evidence/screenshot
    tripwires before finalizing the package.
    """
    if distribution not in ("blog", "fedistructure"):
        return BuildResult(ok=False, message=f"Unsupported distribution '{distribution}'.")

    include_set = set(include_files) if include_files else set()
    differential = len(include_set) > 0

    count = 0
    skipped = 0
    smackback_files: dict[str, dict] = {}
    written_entries: list[str] = []

    os.makedirs(os.path.dirname(os.path.abspath(zip_dest)), exist_ok=True)
    if os.path.exists(zip_dest):
        os.unlink(zip_dest)

    try:
        with zipfile.ZipFile(src_zip_path, "r") as src, zipfile.ZipFile(
            zip_dest, "w", compression=zipfile.ZIP_DEFLATED
        ) as dst:
            if distribution == "blog":
                names = set(src.namelist())
                for path in _PIXELIX_FILES:
                    if prefix + path not in names:
                        raise ValueError(f"Tagged source is missing required Pixelix runtime file: {path}")
                routes = src.read(prefix + "core/htaccess-template")
                if any(route not in routes for route in _PIXELIX_ROUTES):
                    raise ValueError("Tagged htaccess template is missing required Pixelix API/OAuth routes.")

            for info in src.infolist():
                name = info.filename
                rel = name[len(prefix):] if (prefix and name.startswith(prefix)) else name
                if rel == "" or rel.endswith("/"):
                    continue
                if ".." in rel or rel.startswith("/"):
                    continue

                # Distribution bootstrap selector
                if distribution == "blog" and rel == "fedup.php":
                    skipped += 1
                    continue
                if distribution == "fedistructure" and rel == "setup.php":
                    skipped += 1
                    continue

                if differential and rel not in include_set:
                    skipped += 1
                    continue

                if sc_is_release_evidence_path(rel):
                    skipped += 1
                    continue

                force_include = rel in ALWAYS_INCLUDE

                if not force_include and any(rel.startswith(excl) for excl in ALWAYS_EXCLUDE):
                    skipped += 1
                    continue

                basename = os.path.basename(rel)
                if basename.endswith(".json") and "key" in basename:
                    skipped += 1
                    continue

                screenshotish = ("screenshot" in basename) or ("screencapture" in basename)
                if screenshotish and _SCREENSHOT_EXT_RE.search(basename) is not None:
                    skipped += 1
                    continue

                if not force_include:
                    rel_ext = os.path.splitext(rel)[1].lstrip(".").lower()
                    if rel_ext not in ALLOW_EXTENSIONS:
                        skipped += 1
                        continue

                content = src.read(info)
                dst.writestr(rel, content)
                written_entries.append(rel)
                count += 1

                ext = os.path.splitext(rel)[1].lstrip(".").lower()
                if (
                    ext in ("php", "css", "js")
                    and not basename.endswith(".min.js")
                    and not basename.endswith(".min.css")
                    and "fjGallery" not in rel
                    and basename not in ("install.php", "setup.php", "fedup.php")
                    and not rel.startswith("skins/")
                ):
                    smackback_files[rel] = {
                        "hash": hashlib.sha256(content).hexdigest(),
                        "size": len(content),
                        "eof_signature": _compute_eof_signature(content),
                    }

            # Tripwires (SECAUDIT 055 / SS-1784)
            for zrel in written_entries:
                for ddt in DEV_DIR_TRIPWIRE:
                    if zrel.startswith(ddt):
                        raise RuntimeError(
                            f"BUILD REFUSED — dev path '{zrel}' reached the release zip. "
                            "Fix the exclude list; never ship dev directories (SECAUDIT 055)."
                        )
                if sc_release_zip_path_is_evidence(zrel):
                    raise RuntimeError(
                        f"BUILD REFUSED — evidence path '{zrel}' reached the release zip."
                    )
                zbase = os.path.basename(zrel).lower()
                if (("screenshot" in zbase) or ("screencapture" in zbase)) and _SCREENSHOT_EXT_RE.search(zbase):
                    raise RuntimeError(
                        f"BUILD REFUSED — screenshot '{zrel}' reached the release zip. "
                        "The SnapSmack release contains no screenshots."
                    )

            stamp_time = generated_at or datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
            manifest_payload = {
                "smackback_version": 1,
                "package_version": tag,
                "generated_at": stamp_time,
                "files": smackback_files,
            }
            dst.writestr(
                "smackback-manifest.json",
                json.dumps(manifest_payload, indent=4),
            )
    except Exception as exc:
        if os.path.exists(zip_dest):
            os.unlink(zip_dest)
        return BuildResult(ok=False, message=str(exc))

    checksum = sha256_file(zip_dest)
    size_bytes = os.path.getsize(zip_dest)
    mode = f"differential ({count} changed files)" if differential else f"full ({count} files)"
    return BuildResult(
        ok=True,
        message=f"Packaged {mode}, skipped {skipped}",
        zip_path=zip_dest,
        checksum_sha256=checksum,
        size_bytes=size_bytes,
        included_count=count,
        skipped_count=skipped,
        monitored_count=len(smackback_files),
    )


def stamp_package_version(
    zip_path: str,
    version: str,
    version_full: str,
    *,
    codename: Optional[str] = None,  # kept for callers; nothing is written from it
    setup_public_key: Optional[str] = None,
) -> tuple[bool, str]:
    """
    Port of sc_stamp_package_version() from smack-central/sc-release.php.

    Updates core/constants.php SNAPSMACK_VERSION / SNAPSMACK_VERSION_SHORT and
    synchronizes smackback-manifest.json with the exact modified bytes.
    """
    if setup_public_key is not None and re.fullmatch(r"[0-9a-fA-F]{64}", setup_public_key) is None:
        return False, "Setup public key must contain 64 hexadecimal characters."
    if not os.path.isfile(zip_path):
        return False, "Package zip not found for version stamping."

    with zipfile.ZipFile(zip_path, "r") as zin:
        try:
            constants_bytes = zin.read("core/constants.php")
            manifest_bytes = zin.read("smackback-manifest.json")
        except KeyError:
            return False, "Package version inputs or SMACKBACK manifest are missing."
        entries = [(info, zin.read(info)) for info in zin.infolist()
                   if info.filename not in ("core/constants.php", "smackback-manifest.json")]

    constants_text = constants_bytes.decode("utf-8")
    manifest = json.loads(manifest_bytes.decode("utf-8"))
    if not isinstance(manifest, dict) or not isinstance(manifest.get("files"), dict):
        return False, "SMACKBACK manifest is malformed."

    stamped_text = _VERSION_RE.sub(
        lambda _: f"define('SNAPSMACK_VERSION', '{_addslashes_php(version_full)}')",
        constants_text,
    )
    stamped_text = _VERSION_SHORT_RE.sub(
        lambda _: f"define('SNAPSMACK_VERSION_SHORT', '{_addslashes_php(version)}')",
        stamped_text,
    )
    stamped_bytes = stamped_text.encode("utf-8")

    manifest["files"]["core/constants.php"] = {
        "hash": hashlib.sha256(stamped_bytes).hexdigest(),
        "size": len(stamped_bytes),
        "eof_signature": _compute_eof_signature(stamped_bytes),
    }

    tmp_path = zip_path + ".stamp.tmp"
    with zipfile.ZipFile(tmp_path, "w", compression=zipfile.ZIP_DEFLATED) as zout:
        for info, data in entries:
            if info.filename == "setup.php" and setup_public_key is not None:
                public_key = setup_public_key.lower()
                data = _SETUP_KEY_RE.sub(f"define('SETUP_RELEASE_PUBKEY', '{public_key}')".encode("ascii"), data)
            zout.writestr(info, data)
        zout.writestr("core/constants.php", stamped_bytes)
        zout.writestr("smackback-manifest.json", json.dumps(manifest, indent=4))
    os.replace(tmp_path, zip_path)
    return True, f"Package stamped {version}"


def _publication_files(zip_path: Path, tag: str, version: str, result: BuildResult) -> tuple[bytes, dict]:
    """Prepare unsigned publication inputs from the final core ZIP."""
    with zipfile.ZipFile(zip_path) as archive:
        try:
            schema = archive.read(_CANONICAL_SCHEMA)
        except KeyError as exc:
            raise ValueError("Canonical schema is missing from the core ZIP.") from exc
        schema_tables = {name.lower() for name in _SCHEMA_TABLE_RE.findall(schema)}
        if not schema_tables:
            raise ValueError("Canonical schema contains no SnapSmack table definitions.")
        referenced_tables = set()
        for entry in archive.namelist():
            if entry.endswith(".php") and not any(
                directory in entry for directory in ("smack-central/", "vendor/", "node_modules/")
            ):
                referenced_tables |= _referenced_tables(archive.read(entry))

    track = "dev" if version.upper().endswith("D") else "stable"
    missing = [name.decode("ascii") for name in sorted(referenced_tables - schema_tables - _DIRECTORY_ROLE_TABLES)]
    # Central blocks stable builds on this audit and permits dev builds.
    if missing and track == "stable":
        raise ValueError(f"Canonical schema is missing referenced tables: {', '.join(missing)}")

    return schema, {
        "status": "unsigned-draft",
        "release_identifier": {
            version: {
                "track": track,
                "tag": tag,
                "source_commit": result.source_commit,
                "checksum_sha256": result.checksum_sha256,
            },
        },
        "download_size": result.size_bytes,
        "canonical_schema": {
            "filename": "snapsmack_canonical.sql",
            "checksum_sha256": hashlib.sha256(schema).hexdigest(),
            "schema_count": len(schema_tables),
            "ref_count": len(referenced_tables),
            "missing": missing,
        },
    }


# SS-1524: exactly what smack-central/sc-release.php sc_build_fedistructure_release()
# adds to a FEDISTRUCTURE package before it is checksummed and signed.
FEDISTRUCTURE_MARKER = (
    "<?php\n/** SNAPSMACK FEDISTRUCTURE package marker. */\n"
    "define('SNAPSMACK_DISTRIBUTION', 'fedistructure');\n"
    "// ===== SNAPSMACK EOF =====\n"
).encode("ascii")
_FEDUP_KEY_RE = re.compile(rb"define\s*\(\s*'FEDUP_RELEASE_PUBKEY'\s*,\s*'[0-9a-fA-F]{64}'\s*\)")


def finalize_fedistructure(zip_path: str, public_key: Optional[str]) -> bytes:
    """Add the distribution marker and its SMACKBACK row, take fedup.php out of
    the package, and return it with the trusted key written in, as Central does."""
    with zipfile.ZipFile(zip_path) as zin:
        entries = [(info, zin.read(info.filename)) for info in zin.infolist()]
    names = {info.filename for info, _ in entries}
    if "fedup.php" not in names:
        raise ValueError("fedup.php is absent from the FEDISTRUCTURE artifact.")
    if "smackback-manifest.json" not in names:
        raise ValueError("Could not extend the SMACKBACK manifest for FEDISTRUCTURE.")
    fedup = next(data for info, data in entries if info.filename == "fedup.php")
    if public_key is not None:
        if not re.fullmatch(r"[0-9a-fA-F]{64}", public_key) or not _FEDUP_KEY_RE.search(fedup):
            raise ValueError("Could not locate the signing key in fedup.php.")
        fedup = _FEDUP_KEY_RE.sub(f"define('FEDUP_RELEASE_PUBKEY', '{public_key.lower()}')".encode("ascii"), fedup, count=1)
    manifest = json.loads(next(data for info, data in entries if info.filename == "smackback-manifest.json"))
    manifest["files"]["core/fedistructure-package.php"] = {
        "hash": hashlib.sha256(FEDISTRUCTURE_MARKER).hexdigest(),
        "size": len(FEDISTRUCTURE_MARKER),
        "eof_signature": "// ===== SNAPSMACK EOF =====",
    }
    tmp_path = zip_path + ".fed.tmp"
    with zipfile.ZipFile(tmp_path, "w", compression=zipfile.ZIP_DEFLATED) as zout:
        for info, data in entries:
            if info.filename in ("fedup.php", "smackback-manifest.json", "core/fedistructure-package.php"):
                continue
            zout.writestr(info, data)
        zout.writestr("core/fedistructure-package.php", FEDISTRUCTURE_MARKER)
        zout.writestr("smackback-manifest.json", json.dumps(manifest, indent=4))
    os.replace(tmp_path, zip_path)
    return fedup


def _replace_together(moves: list[tuple[Path, Path]], stale: list[Path]) -> None:
    """Put every new file in place and take the stale ones away, or change nothing."""
    aside, placed = [], []
    try:
        for path in [target for _, target in moves] + stale:
            if path.exists():
                # One left by an interrupted build may be the only good copy.
                old, n = path.with_name(path.name + ".ptp-old"), 2
                while old.exists():
                    old, n = path.with_name(f"{path.name}.ptp-old{n}"), n + 1
                os.replace(path, old)
                aside.append((old, path))
        for source, target in moves:
            os.replace(source, target)
            placed.append(target)
    except OSError:
        for target in placed:
            target.unlink(missing_ok=True)
        for old, path in aside:
            os.replace(old, path)
        raise
    for old, _ in aside:
        try:
            old.unlink()
        except OSError:
            pass  # the new set is complete; only a leftover copy stays behind


def build_release_from_git(
    repo_path: str,
    git_ref: str,
    zip_dest: str,
    *,
    distribution: str = "blog",
    include_files: Optional[Iterable[str]] = None,
    stamp_version: Optional[tuple[str, str]] = None,
    codename: str = "",
    setup_public_key: Optional[str] = None,
) -> BuildResult:
    """Build from one resolved commit and stage publication inputs before exposing the ZIP."""
    output = Path(zip_dest).absolute()
    try:
        files = tuple(include_files) if include_files is not None else ()
        commit_sha = resolve_git_commit(repo_path, git_ref)
        output.parent.mkdir(parents=True, exist_ok=True)
        with tempfile.TemporaryDirectory(prefix="ptp_build_", dir=output.parent) as tmp_dir:
            staged = Path(tmp_dir)
            src_zip = staged / "source.zip"
            package = staged / "release.zip"
            export_git_archive_zip(repo_path, commit_sha, str(src_zip))
            result = package_release_from_source_zip(
                str(src_zip), str(package), git_ref,
                distribution=distribution, include_files=files,
            )
            if not result.ok:
                return result
            result.source_commit = commit_sha

            if stamp_version is not None:
                version, version_full = stamp_version
                ok, message = stamp_package_version(
                    str(package), version, version_full,
                    codename=codename if distribution == "blog" else None,
                    setup_public_key=setup_public_key if distribution == "blog" else None,
                )
                if not ok:
                    return BuildResult(ok=False, message=message)
            if distribution == "fedistructure":
                staged_fedup = staged / "fedup.php"
                staged_fedup.write_bytes(finalize_fedistructure(str(package), setup_public_key))
            if stamp_version is not None or distribution == "fedistructure":
                result.checksum_sha256 = sha256_file(str(package))
                result.size_bytes = package.stat().st_size

            if stamp_version is not None:
                if distribution == "blog" and not files:
                    schema, metadata = _publication_files(package, git_ref, version, result)
                    publication = staged / "publication"
                    publication.mkdir()
                    (publication / "snapsmack_canonical.sql").write_bytes(schema)
                    (publication / "release-publication-draft.json").write_text(
                        json.dumps(metadata, indent=4) + "\n", encoding="utf-8"
                    )
                    # A prior build's sidecars must never be mistaken for this ZIP's.
                    destination = output.with_name(f"{output.name}.{result.checksum_sha256}.publication")
                    try:
                        publication.rename(destination)
                    except OSError:
                        for artifact in publication.iterdir():
                            if artifact.read_bytes() != (destination / artifact.name).read_bytes():
                                raise ValueError(f"Publication draft is inconsistent: {destination}") from None
                    result.publication_dir = str(destination)

            moves = [(package, output)]
            if distribution == "fedistructure":
                fedup_out = output.with_name(f"{output.name}.fedup.php")
                moves.append((staged_fedup, fedup_out))
                result.fedup_path = str(fedup_out)
            # Signed manifests beside the ZIP describe the one being replaced.
            stale = []
            if output.is_file() and sha256_file(str(output)) != sha256_file(str(package)):
                stale = [output.with_name(output.name + end) for end in (".release.json", ".release-v2.json")]
            _replace_together(moves, stale)
            result.zip_path = zip_dest
            return result
    except (OSError, ValueError, RuntimeError, subprocess.SubprocessError, zipfile.BadZipFile) as exc:
        return BuildResult(ok=False, message=str(exc))


def sha256_file(path: str) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        while True:
            chunk = fh.read(65536)
            if not chunk:
                break
            h.update(chunk)
    return h.hexdigest()


def build_skin_package_stub(*_args, **_kwargs) -> None:
    """
    Reserved extension point for skin packaging in PROTECT YOUR PACKAGE.
    Left unimplemented until Sean decides whether skin packaging moves into PTP.
    """
    raise NotImplementedError("Skin packaging in PROTECT YOUR PACKAGE is pending scope approval.")
# ===== SNAPSMACK EOF =====
