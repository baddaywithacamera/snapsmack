# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""Regression checks for the offline PTP carry and key handoff."""

from argparse import Namespace
import hashlib
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

from nacl.signing import SigningKey, VerifyKey

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import ptp_offline


class OfflinePackagerTests(unittest.TestCase):
    def test_usb_partition_resolves_to_physical_disk(self):
        mounts = {"filesystems": [{"source": "/dev/sdb1", "options": "ro,noexec"}]}
        devices = {"blockdevices": [
            {"name": "/dev/sdb1", "pkname": "/dev/sdb", "type": "part", "tran": None},
            {"name": "/dev/sdb", "pkname": None, "type": "disk", "tran": "usb"},
        ]}
        with patch.object(ptp_offline, "run", side_effect=(json.dumps(mounts), json.dumps(devices))):
            self.assertEqual(ptp_offline.usb_mount(Path("/media/key")), ("/dev/sdb", {"ro", "noexec"}))

    def test_refuses_key_on_same_disk_or_writable(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            bundle = root / "source.bundle"
            bundle.touch()
            args = Namespace(
                tag="v0.7.1040D", commit="1"*40, sequence=1,
                bundle=bundle, output=root, key_dir=root,
            )
            for disk, flags in [("carry", {"ro"}), ("key", {"rw"})]:
                mounts = [("carry", {"rw"}), ("carry", {"rw"}), (disk, flags)]
                with self.subTest(disk=disk), patch.object(ptp_offline, "usb_mount", side_effect=mounts):
                    with self.assertRaisesRegex(ValueError, "separate read-only key stick"):
                        ptp_offline.build_draft(args)

    def test_reviewed_bundle_packaged_and_signed_without_key_copy(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            source = root / "source"
            carry = root / "carry"
            key = root / "key"
            for path in (source, carry, key):
                path.mkdir()
            files = {
                "index.php": "<?php\n// ===== SNAPSMACK EOF =====\n",
                "core/constants.php": "<?php\ndefine('SNAPSMACK_VERSION', 'Alpha 0.7.1040D');\ndefine('SNAPSMACK_VERSION_SHORT', '0.7.1040D');\n// ===== SNAPSMACK EOF =====\n",
                "database/schema/snapsmack_canonical.sql": "CREATE TABLE snap_settings (id INT);\n",
                "pixelfed-api.php": "<?php\n",
                "core/gram-client-authoring.php": "<?php\n",
                "core/htaccess-template": "pixelfed-api.php?route=api/v$1/$2\npixelfed-api.php?route=oauth/$1\n",
            }
            for relative, content in files.items():
                target = source / relative
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_text(content, encoding="utf-8")
            git = ("git", "-C", str(source))
            ptp_offline.run(*git, "init", "--template=")
            ptp_offline.run(*git, "add", ".")
            ptp_offline.run(*git, "-c", "user.name=PTP Fixture", "-c", "user.email=ptp@example.test", "commit", "-m", "Fixture")
            commit = ptp_offline.run(*git, "rev-parse", "HEAD").strip()
            tag = "v0.7.1040D"
            ptp_offline.run(*git, "tag", tag)
            bundle = carry / "fixture.bundle"
            ptp_offline.run(*git, "bundle", "create", str(bundle), f"refs/tags/{tag}")

            signer = SigningKey(bytes(range(32)))
            key_file = key / "release-ed25519.hex"
            secret_hex = bytes(signer).hex()
            key_file.write_text(secret_hex, encoding="ascii")
            args = Namespace(
                tag=tag, commit=commit, sequence=1, bundle=bundle, output=carry, key_dir=key,
                track="dev", version_full=None, distribution="blog", public_key=bytes(signer.verify_key).hex(),
                key_id="test-only", pq_public_key=None, pq_key_id="unused",
            )
            mounts = [("carry", {"rw"}), ("carry", {"rw"}), ("key", {"ro"})]
            with patch.object(ptp_offline, "usb_mount", side_effect=mounts):
                result = ptp_offline.build_draft(args)
            archive = next(result.glob("*.zip"))
            digest = hashlib.sha256(archive.read_bytes()).hexdigest()
            legacy = json.loads(archive.with_suffix(".zip.release.json").read_text(encoding="utf-8"))
            envelope = json.loads(archive.with_suffix(".zip.release-v2.json").read_text(encoding="utf-8"))
            VerifyKey(bytes(signer.verify_key)).verify(digest.encode("ascii"), bytes.fromhex(legacy["signature"]))
            self.assertTrue(legacy["test_draft"])
            self.assertTrue(envelope["test_draft"])
            self.assertEqual(legacy["source_commit"], commit)
            self.assertEqual(legacy["checksum_sha256"], digest)
            self.assertEqual(key_file.read_text(encoding="ascii"), secret_hex)
            self.assertFalse(any(secret_hex.encode("ascii") in item.read_bytes()
                                 for item in result.rglob("*") if item.is_file()))
            self.assertFalse(any(carry.glob(".ptp-stage-*")))


if __name__ == "__main__":
    unittest.main()
# ===== SNAPSMACK EOF =====
