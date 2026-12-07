# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT THE PACKAGE (PTP) — Core Release Packager (SS-1523).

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
)

# Exact runtime PNG exceptions from smack-central/sc-release-paths.php
SC_RELEASE_RUNTIME_PNGS: frozenset[str] = frozenset()

_EVIDENCE_PATH_RE = re.compile(
    r"(?:^|/)(?:_review|_continuity|tests|evidence|captures|[^/]+-captures)/",
    re.IGNORECASE,
)
_SCREENSHOT_EXT_RE = re.compile(r"\.(png|jpe?g|gif|webp|bmp|avif)$")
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


def stamp_package_version(zip_path: str, version: str, version_full: str) -> tuple[bool, str]:
    """
    Port of sc_stamp_package_version() from smack-central/sc-release.php.

    Updates core/constants.php SNAPSMACK_VERSION / SNAPSMACK_VERSION_SHORT and
    synchronizes smackback-manifest.json with the exact modified bytes.
    """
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
        f"define('SNAPSMACK_VERSION', '{_addslashes_php(version_full)}')",
        constants_text,
    )
    stamped_text = _VERSION_SHORT_RE.sub(
        f"define('SNAPSMACK_VERSION_SHORT', '{_addslashes_php(version)}')",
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
            zout.writestr(info, data)
        zout.writestr("core/constants.php", stamped_bytes)
        zout.writestr("smackback-manifest.json", json.dumps(manifest, indent=4))
    os.replace(tmp_path, zip_path)
    return True, f"Package stamped {version}"


def build_release_from_git(
    repo_path: str,
    git_ref: str,
    zip_dest: str,
    *,
    distribution: str = "blog",
    include_files: Optional[Iterable[str]] = None,
    stamp_version: Optional[tuple[str, str]] = None,
) -> BuildResult:
    """Resolve git_ref to its exact commit SHA, export it, and run sc-release packaging."""
    commit_sha = resolve_git_commit(repo_path, git_ref)
    with tempfile.TemporaryDirectory(prefix="ptp_src_") as tmp_dir:
        src_zip = os.path.join(tmp_dir, "src.zip")
        export_git_archive_zip(repo_path, commit_sha, src_zip)
        res = package_release_from_source_zip(
            src_zip,
            zip_dest,
            git_ref,
            distribution=distribution,
            include_files=include_files,
        )
        if not res.ok:
            return res
        if stamp_version is not None:
            ok, msg = stamp_package_version(zip_dest, stamp_version[0], stamp_version[1])
            if not ok:
                if os.path.exists(zip_dest):
                    os.unlink(zip_dest)
                return BuildResult(ok=False, message=msg)
            res.checksum_sha256 = sha256_file(zip_dest)
            res.size_bytes = os.path.getsize(zip_dest)
        return res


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
    Reserved extension point for skin packaging in PROTECT THE PACKAGE.
    Left unimplemented until Sean decides whether skin packaging moves into PTP.
    """
    raise NotImplementedError("Skin packaging in PROTECT THE PACKAGE is pending scope approval.")
# ===== SNAPSMACK EOF =====
