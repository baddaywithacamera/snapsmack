# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""Build a PROTECT YOUR PACKAGE rehearsal on Mint from a bundle and an IronKey."""

from __future__ import annotations

import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

from nacl.signing import SigningKey

from ptp_dual_output import DualReleaseMetadata, build_dual_manifests, write_dual_manifests
from ptp_packager import build_release_from_git, resolve_git_commit
from ptp_skins import package_skins


def run(*command, env=None):
    return subprocess.run(
        command, env=env, capture_output=True, text=True, check=True,
    ).stdout


def usb_mount(path: Path) -> tuple[str, set[str]]:
    """Return the USB disk and the mount flags without relying on a volume label."""
    result = json.loads(run("findmnt", "--json", "--target", str(path),
                            "--output", "SOURCE,OPTIONS"))
    mount = result["filesystems"][0]
    devices = json.loads(run("lsblk", "--json", "--list", "--paths",
                             "--output", "NAME,PKNAME,TRAN,TYPE"))["blockdevices"]
    by_name = {device["name"]: device for device in devices}
    device = by_name.get(mount["source"])
    while device and device["pkname"]:
        parent = device["pkname"]
        device = by_name.get(parent if parent.startswith("/") else "/dev/" + parent)
    if not device or device["type"] != "disk" or device["tran"] != "usb":
        raise ValueError("The bundle, output and key paths must be on identifiable USB disks.")
    return device["name"], set(mount["options"].split(","))


def read_hex(path: Path, lengths: tuple[int, ...]) -> bytes:
    if path.is_symlink() or not path.is_file():
        raise ValueError(f"Expected a regular key file named {path.name}.")
    with path.open("rb") as source:
        raw = source.read(257)
    text = raw.strip()
    if len(raw) > 256 or len(text) not in tuple(length * 2 for length in lengths) or not re.fullmatch(rb"[0-9a-fA-F]+", text):
        raise ValueError(f"{path.name} is not the expected hex key format.")
    return bytes.fromhex(text.decode("ascii"))


def import_bundle(bundle: Path, repository: Path, tag: str, expected_commit: str,
                  *, authority_tag: str | None = None) -> None:
    """Import Git data into a scratch repository without checking out any code."""
    env = dict(os.environ, GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL=os.devnull)
    run("git", "init", "--bare", "--template=", str(repository), env=env)
    ref = f"refs/tags/{tag}"
    refs = [ref]
    if authority_tag is not None:
        refs = list(dict.fromkeys([ref, f"refs/tags/{authority_tag}", "refs/heads/dev",
                                   "refs/notes/release-gates"]))
    run("git", "-C", str(repository), "-c", f"core.hooksPath={os.devnull}",
        "-c", "protocol.allow=never", "-c", "protocol.file.allow=always",
        "fetch", "--no-tags", "--", str(bundle), *(f"{name}:{name}" for name in refs), env=env)
    if resolve_git_commit(str(repository), ref) != expected_commit:
        raise ValueError("The bundle tag does not resolve to the reviewed commit.")


def build_draft(args: argparse.Namespace) -> Path:
    if not re.fullmatch(r"v(\d+\.\d+\.\d+[A-Za-z]?)", args.tag):
        raise ValueError("Supply an exact release tag such as v0.7.1040D.")
    if not re.fullmatch(r"[0-9a-f]{40}", args.commit):
        raise ValueError("Supply the full, independently reviewed commit SHA.")
    if args.sequence < 1:
        raise ValueError("The draft sequence must be positive.")

    bundle = args.bundle.resolve(strict=True)
    output = args.output.resolve(strict=True)
    key_dir = args.key_dir.resolve(strict=True)
    carry, _ = usb_mount(bundle)
    destination, output_flags = usb_mount(output)
    key_disk, key_flags = usb_mount(key_dir)
    if carry != destination or key_disk == carry or "rw" not in output_flags or "ro" not in key_flags:
        raise ValueError("Use one writable carry stick and a separate read-only key stick.")
    if not bundle.is_file() or not output.is_dir() or not key_dir.is_dir():
        raise ValueError("Choose a bundle file, a carry output folder and a key folder.")
    print("Working key stick: USB transport confirmed (lsblk tran=usb).", flush=True)
    print("Working key stick: read-only mount confirmed (findmnt ro).", flush=True)

    skin = getattr(args, "skin", None)
    if skin:
        return build_skin_draft(args, bundle, output, key_dir, carry)

    version = args.tag[1:]
    if args.track != ("dev" if version.upper().endswith("D") else "stable"):
        raise ValueError("The selected track does not match the version tag.")
    version_full = args.version_full or f"Alpha {version}"
    result_folder = output / f"ptp-draft-{args.distribution}-{version}"
    if result_folder.exists() or result_folder.is_symlink():
        raise ValueError("That draft already exists. Choose another output folder.")

    # Stage everything on the carry stick. The key files are only read into the
    # signing process, after the reviewed source has packaged successfully.
    with tempfile.TemporaryDirectory(prefix=".ptp-stage-", dir=output) as scratch:
        staged = Path(scratch)
        repository = staged / "source.git"
        payload = staged / "draft"
        payload.mkdir()
        import_bundle(bundle, repository, args.tag, args.commit)
        if not re.fullmatch(r"[0-9a-fA-F]{64}", args.public_key):
            raise ValueError("Supply the expected Ed25519 public key as 64 hex characters.")
        archive = payload / f"snapsmack-{args.distribution}-{version}.zip"
        # setup.php carries the public key a fresh install trusts, exactly as
        # SMACK CENTRAL injects it before it checksums and signs (SS-1524).
        build = build_release_from_git(
            str(repository), args.tag, str(archive), distribution=args.distribution,
            stamp_version=(version, version_full), setup_public_key=args.public_key.lower(),
        )
        if not build.ok or build.source_commit != args.commit:
            raise ValueError("The reviewed source did not build a matching draft: " + build.message)

        secret = read_hex(key_dir / "release-ed25519.hex", (32, 64))
        public = bytes(SigningKey(secret[:32]).verify_key)
        if public.hex() != args.public_key.lower():
            raise ValueError("The IronKey does not match the expected Ed25519 public key.")
        # The canonical schema is published beside the ZIP and installs check
        # its detached signature (core/updater.php updater_canonical_diff): the
        # Ed25519 signature over the schema's lowercase SHA-256 hex, as Central
        # signs it. Sign the copy staged from this ZIP, nothing else.
        if args.distribution == "blog":
            if not build.publication_dir:
                raise ValueError("The build did not stage the canonical schema for signing.")
            schema_path = Path(build.publication_dir) / "snapsmack_canonical.sql"
            schema_hex = hashlib.sha256(schema_path.read_bytes()).hexdigest()
            (schema_path.parent / "snapsmack_canonical.sql.sig").write_text(
                SigningKey(secret[:32]).sign(schema_hex.encode("ascii")).signature.hex(), encoding="ascii")
        elif not build.fedup_path or not Path(build.fedup_path).is_file():
            # FEDISTRUCTURE: fedup.php leaves the package and is published on its
            # own with the trusted key written in, as SMACK CENTRAL does (SS-1524).
            raise ValueError("The FEDISTRUCTURE build did not produce its fedup.php.")
        pq_secret = None
        if args.pq_public_key is not None:
            pq_secret = read_hex(key_dir / "release-slh-dsa-192s.hex", (96,))
            if not re.fullmatch(r"[0-9a-fA-F]{96}", args.pq_public_key) or pq_secret[-48:].hex() != args.pq_public_key.lower():
                raise ValueError("The IronKey does not match the expected SLH-DSA public key.")

        metadata = DualReleaseMetadata(
            version=version, version_full=version_full, commit=build.source_commit,
            checksum_sha256=build.checksum_sha256, download_size=build.size_bytes,
            distribution=args.distribution, track=args.track, sequence=args.sequence,
        )
        legacy, envelope = build_dual_manifests(
            metadata, ed25519_key_id=args.key_id, ed25519_secret_key=secret,
            pq_secret_key=pq_secret, pq_key_id=args.pq_key_id if pq_secret is not None else None,
        )
        if getattr(args, "final", False):
            # SS-1524: a release for SMACK CENTRAL's "Publish a signed release",
            # which refuses any manifest still marked TEST DRAFT. The markers sit
            # outside every signed byte, so removing them changes no signature.
            for document in (legacy, envelope):
                document.pop("status", None)
                document.pop("test_draft", None)
        write_dual_manifests(str(archive), legacy, envelope)
        payload.rename(result_folder)
    return result_folder


def build_skin_draft(args: argparse.Namespace, bundle: Path, output: Path,
                     key_dir: Path, carry: str) -> Path:
    if not re.fullmatch(r"[a-z0-9][a-z0-9_-]*", args.skin):
        raise ValueError("Supply one skin slug.")
    if args.pq_public_key is not None:
        raise ValueError("The current skin installer verifies Ed25519. Choose --classical-draft.")
    if not args.authority_tag or not re.fullmatch(r"v\d+\.\d+\.\d+D", args.authority_tag):
        raise ValueError("Supply the reviewed development authority tag.")
    if not args.authority_commit or not re.fullmatch(r"[0-9a-f]{40}", args.authority_commit):
        raise ValueError("Supply the full reviewed authority commit SHA separately.")
    if not args.skin_registry or not args.registry_sha256 or not re.fullmatch(r"[0-9a-f]{64}", args.registry_sha256):
        raise ValueError("Supply the published skin registry snapshot and its separately verified SHA-256.")
    registry = args.skin_registry.resolve(strict=True)
    if not registry.is_file() or usb_mount(registry)[0] != carry:
        raise ValueError("Place the registry snapshot on the carry stick.")

    result_folder = output / f"ptp-draft-skin-{args.skin}-{args.tag[1:]}"
    if result_folder.exists() or result_folder.is_symlink():
        raise ValueError("That draft already exists. Choose another output folder.")
    with tempfile.TemporaryDirectory(prefix=".ptp-stage-", dir=output) as scratch:
        staged = Path(scratch)
        repository = staged / "source.git"
        import_bundle(bundle, repository, args.tag, args.commit, authority_tag=args.authority_tag)
        if resolve_git_commit(str(repository), f"refs/tags/{args.authority_tag}") != args.authority_commit:
            raise ValueError("The authority tag does not resolve to the separately reviewed commit.")
        registry_bytes = registry.read_bytes()
        if hashlib.sha256(registry_bytes).hexdigest() != args.registry_sha256:
            raise ValueError("The registry snapshot does not match the reviewed SHA-256.")
        snapshot = staged / "registry.json"
        snapshot.write_bytes(registry_bytes)

        secret = read_hex(key_dir / "release-ed25519.hex", (32, 64))
        public = bytes(SigningKey(secret[:32]).verify_key)
        if public.hex() != args.public_key.lower():
            raise ValueError("The IronKey does not match the expected Ed25519 public key.")
        payload = staged / "draft"
        result = package_skins(
            repo=str(repository), candidate=args.commit, slugs=[args.skin], registry_path=str(snapshot),
            out_dir=str(payload), secret_key=secret, public_key=public, authority_tag=args.authority_tag,
            log=lambda message: print(message, flush=True),
        )
        if not result.fragment_path or len(result.results) != 1 or not result.results[0].ok:
            raise ValueError("The authority did not produce a verified skin draft.")
        (payload / "TEST-DRAFT.txt").write_text(
            "TEST DRAFT. Disposable signing key. Do not publish.\n", encoding="utf-8",
        )
        payload.rename(result_folder)
    return result_folder


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--bundle", type=Path, required=True)
    parser.add_argument("--tag", required=True)
    parser.add_argument("--commit", required=True, help="Full reviewed SHA obtained separately from the bundle")
    parser.add_argument("--output", type=Path, required=True, help="Existing folder on the carry stick")
    parser.add_argument("--key-dir", type=Path, required=True, help="Folder on the separate read-only working IronKey")
    parser.add_argument("--public-key", required=True, help="Expected public Ed25519 key in hex")
    parser.add_argument("--key-id", default="release-ed25519")
    policy = parser.add_mutually_exclusive_group(required=True)
    policy.add_argument("--classical-draft", action="store_true")
    policy.add_argument("--pq-public-key", help="Expected SLH-DSA-SHA2-192s public key in hex for a hybrid draft")
    parser.add_argument("--pq-key-id", default="release-slh-dsa-192s")
    parser.add_argument("--distribution", choices=("blog", "fedistructure"), default="blog")
    parser.add_argument("--track", choices=("dev", "stable"), default="dev")
    parser.add_argument("--sequence", type=int)
    parser.add_argument("--skin", help="Build an offline skin draft using the current skin format")
    parser.add_argument("--authority-tag", help="Reviewed development authority tag for skin rules")
    parser.add_argument("--authority-commit", help="Full SHA of the reviewed skin authority release")
    parser.add_argument("--skin-registry", type=Path, help="Published skin registry snapshot on the carry stick")
    parser.add_argument("--registry-sha256", help="Separately verified SHA-256 of the registry snapshot")
    parser.add_argument("--version-full")
    parser.add_argument("--final", action="store_true",
                        help="Write a release SMACK CENTRAL can publish, not a TEST DRAFT (core dev releases, blog or fedistructure)")
    args = parser.parse_args(argv)
    if args.final and (args.skin or args.track != "dev"):
        parser.error("--final covers core development releases (blog or fedistructure) only")
    if args.sequence is None:
        if not args.skin:
            parser.error("--sequence is required for CMS drafts")
        args.sequence = 1

    if sys.platform != "linux":
        parser.exit(2, "This rehearsal launcher requires Linux.\n")
    try:
        import resource

        resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
        if len(Path("/proc/swaps").read_text(encoding="ascii").splitlines()) != 1:
            raise ValueError("Disable swap before opening private keys.")
        folder = build_draft(args)
    except (ValueError, OSError, RuntimeError, subprocess.SubprocessError, KeyError, IndexError) as error:
        parser.exit(2, f"Draft stopped: {error}\n")
    print(f"{'FINAL release for SMACK CENTRAL' if args.final else 'Test draft only'}. Output: {folder}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
# ===== SNAPSMACK EOF =====
