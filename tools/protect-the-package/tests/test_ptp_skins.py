# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
"""
PTP offline skin packaging (SS-1523 item c), against a throwaway git repository
built from this checkout's real core files, real sc-skins.php and a real skin.

Every check runs the actual packager: git archive of both trees, the
authority's own sc-skins.php build block in PHP, then the Python signature.
Throwaway keys only; nothing touches a keyring, a network or SMACK CENTRAL.
"""

from __future__ import annotations

import hashlib
import json
import shutil
import subprocess
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
PTP = HERE.parent
REPO = PTP.parent.parent
sys.path.insert(0, str(PTP))

from nacl.signing import SigningKey, VerifyKey  # noqa: E402

from ptp_skins import package_skins  # noqa: E402

SKIN = "tilez"


def run(cmd, cwd):
    proc = subprocess.run(cmd, cwd=cwd, capture_output=True, text=True)
    if proc.returncode != 0:
        raise RuntimeError(f"{cmd}: {proc.stdout}{proc.stderr}")
    return proc.stdout.strip()


class SkinFixture:
    """A git repo holding core/, sc-skins.php, the asset inventory and one skin."""

    def __init__(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="ptp-skins-test-"))
        self.repo = self.tmp / "repo"
        self.repo.mkdir()
        shutil.copytree(REPO / "core", self.repo / "core")
        (self.repo / "smack-central").mkdir()
        shutil.copy2(REPO / "smack-central" / "sc-skins.php", self.repo / "smack-central" / "sc-skins.php")
        (self.repo / "assets").mkdir()
        shutil.copy2(REPO / "assets" / "ASSET-INVENTORY.json", self.repo / "assets" / "ASSET-INVENTORY.json")
        (self.repo / "tools" / "_build").mkdir(parents=True)
        shutil.copy2(REPO / "tools" / "_build" / "generate-skin-version-baseline.php",
                     self.repo / "tools" / "_build" / "generate-skin-version-baseline.php")
        shutil.copytree(REPO / "skins" / SKIN, self.repo / "skins" / SKIN)
        (self.repo / "tests" / "fixtures").mkdir(parents=True)
        run(["git", "init", "-q"], self.repo)
        run(["git", "config", "user.email", "t@example.invalid"], self.repo)
        run(["git", "config", "user.name", "t"], self.repo)
        run(["git", "config", "core.autocrlf", "false"], self.repo)
        self.commit("authority release")
        run(["git", "tag", "v0.7.1000D"], self.repo)
        self.registry = self.tmp / "registry.json"

    @property
    def manifest_path(self) -> Path:
        return self.repo / "skins" / SKIN / "manifest.json"

    def version(self) -> str:
        return json.loads(self.manifest_path.read_text(encoding="utf-8"))["version"]

    def set_manifest(self, **fields):
        data = json.loads(self.manifest_path.read_text(encoding="utf-8"))
        data.update(fields)
        self.manifest_path.write_text(json.dumps(data, indent=4) + "\n", encoding="utf-8")

    def commit(self, message: str) -> str:
        run(["php", "tools/_build/generate-skin-version-baseline.php",
             "tests/fixtures/skin-version-content-baseline.json"], self.repo)
        run(["git", "add", "-A"], self.repo)
        run(["git", "commit", "-q", "-m", message], self.repo)
        return run(["git", "rev-parse", "HEAD"], self.repo)

    def publish_registry(self, version: str, epoch: int = 0):
        entry = {"version": version}
        if epoch:
            entry["version_epoch"] = epoch
        self.registry.write_text(json.dumps({"schema_version": 1, "skins": {SKIN: entry}}), encoding="utf-8")

    def previous(self, version: str, back: int = 1) -> str:
        major, minor, patch = version.split(".")
        return f"{major}.{minor}.{int(patch) - back}"

    def package(self, candidate: str, key: SigningKey, public: bytes = b"", out_name: str = "out"):
        return package_skins(repo=str(self.repo), candidate=candidate, slugs=[SKIN],
                             registry_path=str(self.registry), out_dir=str(self.tmp / out_name),
                             secret_key=bytes(key), public_key=public or bytes(key.verify_key),
                             authority_tag="v0.7.1000D", releases_url="https://releases.invalid")

    def close(self):
        shutil.rmtree(self.tmp, ignore_errors=True)


class PtpSkinsTests(unittest.TestCase):
    def setUp(self):
        self.fx = SkinFixture()
        self.key = SigningKey.generate()

    def tearDown(self):
        self.fx.close()

    def test_a_valid_next_version_is_built_signed_and_matches_the_skin(self):
        version = self.fx.version()
        self.fx.publish_registry(self.fx.previous(version))
        head = run(["git", "rev-parse", "HEAD"], self.fx.repo)
        result = self.fx.package("HEAD", self.key)
        (row,) = result.results
        self.assertTrue(row.ok, row.message)
        self.assertEqual(result.authority_tag, "v0.7.1000D")
        data = Path(row.zip_path).read_bytes()
        # The signature is Ed25519 over the ZIP bytes, as core/skin-registry.php checks.
        VerifyKey(bytes(self.key.verify_key)).verify(data, bytes.fromhex(row.entry["signature"]))
        self.assertEqual(row.entry["download_size"], len(data))
        self.assertEqual(row.entry["version"], version)
        self.assertEqual(row.entry["source_commit"], head)
        # Every committed skin file is in the ZIP, byte for byte.
        with zipfile.ZipFile(row.zip_path) as z:
            names = set(z.namelist())
            for path in (self.fx.repo / "skins" / SKIN).rglob("*"):
                if path.is_file():
                    rel = f"{SKIN}/{path.relative_to(self.fx.repo / 'skins' / SKIN).as_posix()}"
                    self.assertIn(rel, names)
                    committed = subprocess.run(["git", "show", f"HEAD:skins/{rel}"], cwd=self.fx.repo,
                                               capture_output=True).stdout
                    self.assertEqual(hashlib.sha256(z.read(rel)).hexdigest(),
                                     hashlib.sha256(committed).hexdigest(), rel)
            manifest = json.loads(z.read("smackback-manifest.json"))
        self.assertEqual(manifest["source_commit"], head)
        self.assertEqual(manifest["skin_id"], SKIN)
        fragment = json.loads(Path(result.fragment_path).read_text(encoding="utf-8"))
        self.assertEqual(fragment["skins"][SKIN]["signature"], row.entry["signature"])

    def test_a_version_at_one_or_above_is_refused(self):
        self.fx.set_manifest(version="1.0.0")
        self.fx.commit("1.0")
        self.fx.publish_registry(self.fx.previous(self.fx.version()))
        (row,) = self.fx.package("HEAD", self.key).results
        self.assertFalse(row.ok)
        # The wording is the AUTHORITY release's own: "1.0 or above" from
        # 1033D, "0.8 or above" before it. Either way it is the series rule.
        self.assertRegex(row.message, r"is at (1\.0|0\.8) or above")
        self.assertEqual(list((self.fx.tmp / "out" / "skins").glob("*.zip")), [])

    def test_a_skipped_version_is_refused(self):
        self.fx.publish_registry(self.fx.previous(self.fx.version(), back=2))
        (row,) = self.fx.package("HEAD", self.key).results
        self.assertFalse(row.ok)
        self.assertIn("not the next version", row.message)

    def test_a_reset_without_its_epoch_is_refused_as_not_newer(self):
        self.fx.publish_registry("0.9.5")
        (row,) = self.fx.package("HEAD", self.key).results
        self.assertFalse(row.ok)
        self.assertIn("not newer", row.message)

    def test_a_reset_with_its_epoch_is_accepted(self):
        self.fx.set_manifest(version="0.2.0", version_epoch=1, rebaselined_from="1.4.9")
        self.fx.commit("reset")
        self.fx.publish_registry("1.4.9")
        (row,) = self.fx.package("HEAD", self.key).results
        self.assertTrue(row.ok, row.message)
        self.assertEqual(row.entry["version_epoch"], 1)

    def test_executable_code_in_the_layout_is_blocked_by_the_authority_gate(self):
        layout = self.fx.repo / "skins" / SKIN / "layout.php"
        layout.write_text(layout.read_text(encoding="utf-8") + "\n<?php echo strtoupper('x'); ?>\n",
                          encoding="utf-8")
        version = self.fx.version()
        self.fx.commit("layout with a call")
        self.fx.publish_registry(self.fx.previous(version))
        (row,) = self.fx.package("HEAD", self.key).results
        self.assertFalse(row.ok)
        self.assertIn("violates skin authority policy", row.message)

    def test_the_candidate_cannot_relax_the_rules_that_judge_it(self):
        policy = self.fx.repo / "core" / "skin-security-policy.php"
        text = policy.read_text(encoding="utf-8")
        marker = "function snapsmack_skin_security_gate(string $skin_dir, ?string $authority_root=null): array {"
        self.assertIn(marker, text)
        policy.write_text(text.replace(marker, marker + " return [];"), encoding="utf-8")
        layout = self.fx.repo / "skins" / SKIN / "layout.php"
        layout.write_text(layout.read_text(encoding="utf-8") + "\n<?php echo strtoupper('x'); ?>\n",
                          encoding="utf-8")
        version = self.fx.version()
        self.fx.commit("candidate weakens the policy")
        self.fx.publish_registry(self.fx.previous(version))
        result = self.fx.package("HEAD", self.key)
        (row,) = result.results
        self.assertFalse(row.ok, "the candidate's own relaxed policy must not be used")
        self.assertIn("violates skin authority policy", row.message)
        self.assertIn("core/skin-security-policy.php", result.authority_drift)

    def test_a_key_that_does_not_match_the_public_key_builds_nothing(self):
        self.fx.publish_registry(self.fx.previous(self.fx.version()))
        other = bytes(SigningKey.generate().verify_key)
        with self.assertRaisesRegex(RuntimeError, "does not match the public key"):
            self.fx.package("HEAD", self.key, public=other)
        self.assertFalse((self.fx.tmp / "out" / "skins").exists()
                         and list((self.fx.tmp / "out" / "skins").glob("*.zip")))


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
