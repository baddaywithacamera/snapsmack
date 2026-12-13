# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""Build a PROTECT YOUR PACKAGE rehearsal on Mint from a bundle and an IronKey."""

from __future__ import annotations

import argparse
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


def import_bundle(bundle: Path, repository: Path, tag: str, expected_commit: str) -> None:
    """Import Git data into a scratch repository without checking out any code."""
    env = dict(os.environ, GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL=os.devnull)
    run("git", "init", "--bare", "--template=", str(repository), env=env)
    ref = f"refs/tags/{tag}"
    run("git", "-C", str(repository), "-c", f"core.hooksPath={os.devnull}",
        "-c", "protocol.allow=never", "-c", "protocol.file.allow=always",
        "fetch", "--no-tags", "--", str(bundle), f"{ref}:{ref}", env=env)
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
        archive = payload / f"snapsmack-{args.distribution}-{version}.zip"
        build = build_release_from_git(
            str(repository), args.tag, str(archive), distribution=args.distribution,
            stamp_version=(version, version_full),
        )
        if not build.ok or build.source_commit != args.commit:
            raise ValueError("The reviewed source did not build a matching draft: " + build.message)

        secret = read_hex(key_dir / "release-ed25519.hex", (32, 64))
        public = bytes(SigningKey(secret[:32]).verify_key)
        if not re.fullmatch(r"[0-9a-fA-F]{64}", args.public_key) or public.hex() != args.public_key.lower():
            raise ValueError("The IronKey does not match the expected Ed25519 public key.")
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
        write_dual_manifests(str(archive), legacy, envelope)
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
    parser.add_argument("--sequence", type=int, required=True)
    parser.add_argument("--version-full")
    args = parser.parse_args(argv)

    if sys.platform != "linux":
        parser.exit(2, "This rehearsal launcher requires Linux.\n")
    try:
        import resource

        resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
        if len(Path("/proc/swaps").read_text(encoding="ascii").splitlines()) != 1:
            raise ValueError("Disable swap before opening private keys.")
        folder = build_draft(args)
    except (ValueError, OSError, subprocess.SubprocessError, KeyError, IndexError) as error:
        parser.exit(2, f"Draft stopped: {error}\n")
    print(f"Test draft only. Output: {folder}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
# ===== SNAPSMACK EOF =====
