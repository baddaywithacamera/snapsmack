# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
"""
PTP offline skin packaging (SS-1523 item c), against a throwaway git repository
built from this checkout's real core files, real sc-skins.php and a real skin.

The packaging tests use git archive of both trees, the authority's own
sc-skins.php build block in PHP, then the Python signature. The extraction
tests supply the archive bytes directly. Throwaway keys only; nothing
touches a keyring, a network or SMACK CENTRAL.
"""

from __future__ import annotations

import hashlib
import io
import json
import shutil
import subprocess
import sys
import tarfile
import tempfile
import unittest
import zipfile
from argparse import Namespace
from unittest.mock import patch
from pathlib import Path

HERE = Path(__file__).resolve().parent
PTP = HERE.parent
REPO = PTP.parent.parent
sys.path.insert(0, str(PTP))

from nacl.signing import SigningKey, VerifyKey  # noqa: E402

import ptp_offline  # noqa: E402
import ptp_skins  # noqa: E402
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
        # Use a fixed version so the two preceding versions always exist.
        self.set_manifest(version="0.2.96")
        (self.repo / "tests" / "fixtures").mkdir(parents=True)
        # The authority release declares the version its tag names, as a real
        # release commit does (verify_authority checks it).
        constants = self.repo / "core" / "constants.php"
        text = constants.read_text(encoding="utf-8")
        import re
        constants.write_text(re.sub(r"(define\(\s*'SNAPSMACK_VERSION_SHORT'\s*,\s*')[^']*'",
                                    r"\g<1>0.7.1000D'", text, count=1), encoding="utf-8")
        run(["git", "init", "-q", "-b", "dev"], self.repo)
        run(["git", "config", "user.email", "t@example.invalid"], self.repo)
        run(["git", "config", "user.name", "t"], self.repo)
        run(["git", "config", "core.autocrlf", "false"], self.repo)
        self.authority_commit = self.commit("authority release")
        run(["git", "tag", "v0.7.1000D"], self.repo)
        self.approval = {
            "commit": self.authority_commit, "security": "pass", "authority_review": "approved",
            "tests": "pass", "code_review": "pass", "reviewer": "Fixture reviewer",
            "review_reference": "Fixture independent review record",
        }
        self.write_gate_note(json.dumps({"dev_gate": self.approval}))
        self.registry = self.tmp / "registry.json"

    def write_gate_note(self, text: str) -> None:
        run(["git", "notes", "--ref=release-gates", "add", "-f", "-m", text, self.authority_commit],
            self.repo)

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

    def package(self, candidate: str, key: SigningKey, public: bytes = b"", out_name: str = "out",
                authority: str = "v0.7.1000D"):
        return package_skins(repo=str(self.repo), candidate=candidate, slugs=[SKIN],
                             registry_path=str(self.registry), out_dir=str(self.tmp / out_name),
                             secret_key=bytes(key), public_key=public or bytes(key.verify_key),
                             authority_tag=authority, releases_url="https://releases.invalid")

    def close(self):
        shutil.rmtree(self.tmp, ignore_errors=True)


class TarExportTests(unittest.TestCase):
    def export_fixture(self, destination: Path, linked_entry: bytes | None = None) -> None:
        archive_bytes = io.BytesIO()
        with tarfile.open(fileobj=archive_bytes, mode="w") as archive:
            folder = tarfile.TarInfo("skin")
            folder.type = tarfile.DIRTYPE
            archive.addfile(folder)
            css = b"body { color: #222; }"
            source = tarfile.TarInfo("skin/style.css")
            source.size = len(css)
            archive.addfile(source, io.BytesIO(css))
            if linked_entry is not None:
                link = tarfile.TarInfo("skin/copy.css")
                link.type = linked_entry
                link.linkname = "style.css" if linked_entry == tarfile.SYMTYPE else "skin/style.css"
                archive.addfile(link)
        result = subprocess.CompletedProcess(["git", "archive"], 0, archive_bytes.getvalue(), b"")
        with patch("ptp_skins.subprocess.run", return_value=result):
            ptp_skins._export("fixture-repo", "fixture-ref", destination, ["skin"])

    def test_export_accepts_regular_files_and_directories(self):
        with tempfile.TemporaryDirectory() as scratch:
            destination = Path(scratch)
            self.export_fixture(destination)
            self.assertEqual((destination / "skin/style.css").read_bytes(), b"body { color: #222; }")

    def test_export_refuses_links_before_extracting_regular_members(self):
        for link_type in (tarfile.SYMTYPE, tarfile.LNKTYPE):
            with self.subTest(link_type=link_type), tempfile.TemporaryDirectory() as scratch:
                destination = Path(scratch)
                with patch.object(tarfile.TarFile, "extractall") as extract:
                    with self.assertRaisesRegex(RuntimeError, r"linked or special archive entry: skin/copy\.css"):
                        self.export_fixture(destination, link_type)
                    extract.assert_not_called()
                self.assertEqual(list(destination.iterdir()), [])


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

    def test_mint_draft_passes_installer_and_rejects_tampering(self):
        version = self.fx.version()
        self.fx.publish_registry(self.fx.previous(version))
        authority = run(["git", "rev-parse", "v0.7.1000D"], self.fx.repo)
        run(["git", "commit", "--allow-empty", "-m", "reviewed skin candidate"], self.fx.repo)
        commit = run(["git", "rev-parse", "HEAD"], self.fx.repo)
        run(["git", "tag", "v0.7.1001D"], self.fx.repo)
        bundle = self.fx.tmp / "test.bundle"
        run(["git", "bundle", "create", str(bundle), "refs/tags/v0.7.1000D",
             "refs/tags/v0.7.1001D", "refs/heads/dev", "refs/notes/release-gates"], self.fx.repo)
        key_dir = self.fx.tmp / "test-key"
        key_dir.mkdir()
        (key_dir / "release-ed25519.hex").write_text(bytes(self.key).hex(), encoding="ascii")
        public = bytes(self.key.verify_key).hex()
        args = Namespace(
            skin=SKIN, authority_tag="v0.7.1000D", authority_commit=authority,
            skin_registry=self.fx.registry, registry_sha256=hashlib.sha256(self.fx.registry.read_bytes()).hexdigest(),
            tag="v0.7.1001D", commit=commit, bundle=bundle, output=self.fx.tmp,
            key_dir=key_dir, public_key=public, pq_public_key=None, sequence=1,
        )
        mounts = [("carry", {"rw"}), ("carry", {"rw"}), ("test", {"ro"}), ("carry", {"rw"})]
        with patch.object(ptp_offline, "usb_mount", side_effect=mounts):
            result = ptp_offline.build_draft(args)
        self.assertTrue((result / "TEST-DRAFT.txt").exists())
        entry = json.loads((result / "registry-fragment.json").read_text(encoding="utf-8"))["skins"][SKIN]
        self.assertEqual(entry["version"], version)
        package, = (result / "skins" / "tracks").glob("*.zip")
        self.assertTrue(entry["download_url"].endswith(f"/skins/tracks/{package.name}"))
        install_root = self.fx.tmp / "install"
        skins = install_root / "skins"
        skins.mkdir(parents=True)
        tampered = self.fx.tmp / "tampered.zip"
        data = package.read_bytes()
        tampered.write_bytes(data[:-1] + bytes([data[-1] ^ 1]))
        probe = """foreach (array_intersect(['http', 'https', 'ftp', 'ftps'], stream_get_wrappers()) as $wrapper) {
    stream_wrapper_unregister($wrapper);
}
define('SNAPSMACK_ROOT', $argv[1]);
define('SKINS_DIR', $argv[1] . '/skins');
require $argv[2];
$pdo = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(explode('ON DUPLICATE KEY UPDATE', $query, 2)[0], $options);
    }
};
$pdo->exec('CREATE TABLE snap_file_manifest (file_path TEXT PRIMARY KEY, expected_hash TEXT,
    file_size INTEGER, eof_signature TEXT, skin_id TEXT, baseline_set TEXT,
    last_status TEXT, baseline_origin TEXT)');
echo json_encode(skin_registry_install($argv[3], $argv[4], $argv[5], $argv[6], (int)$argv[7]));"""
        def verify(archive):
            result = run(["php", "-d", "disable_functions=curl_init,fsockopen,stream_socket_client",
                          "-d", "allow_url_fopen=1", "-d", f"sys_temp_dir={self.fx.tmp}",
                          "-r", probe, "--", str(install_root), str(REPO / "core" / "skin-registry.php"),
                          SKIN, str(archive), entry["signature"], public, str(entry["download_size"])], self.fx.repo)
            return json.loads(result)

        good = verify(package)
        self.assertTrue(good["success"], good["message"])
        bad = verify(tampered)
        self.assertFalse(bad["success"])
        self.assertIn("Signature verification FAILED", bad["message"])
        self.assertEqual(json.loads((skins / SKIN / "manifest.json").read_text(encoding="utf-8"))["version"], version)

    def test_a_version_at_one_or_above_is_refused(self):
        self.fx.set_manifest(version="1.0.0")
        self.fx.commit("1.0")
        self.fx.publish_registry(self.fx.previous(self.fx.version()))
        (row,) = self.fx.package("HEAD", self.key).results
        self.assertFalse(row.ok)
        # The wording is the AUTHORITY release's own: "1.0 or above" from
        # 1033D, "0.8 or above" before it. Either way it is the series rule.
        self.assertRegex(row.message, r"is at (1\.0|0\.8) or above")
        self.assertEqual(list((self.fx.tmp / "out" / "skins").rglob("*.zip")), [])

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
                         and list((self.fx.tmp / "out" / "skins").rglob("*.zip")))


class AuthorityVerificationTests(unittest.TestCase):
    """PM room 15236: no PHP runs from an authority that fails checks 3 and 5."""

    def setUp(self):
        self.fx = SkinFixture()
        self.key = SigningKey.generate()
        self.fx.publish_registry(self.fx.previous(self.fx.version()))
        self.gate_calls = 0
        self._real_gate = ptp_skins._run_gate

        def spy(*args, **kwargs):
            self.gate_calls += 1
            return self._real_gate(*args, **kwargs)

        ptp_skins._run_gate = spy

    def tearDown(self):
        ptp_skins._run_gate = self._real_gate
        self.fx.close()

    def refused(self, authority: str, why: str):
        with self.assertRaisesRegex(RuntimeError, "authority release is not verified.*" + why):
            self.fx.package("HEAD", self.key, authority=authority)
        self.assertEqual(self.gate_calls, 0, "no authority PHP may run before it is verified")

    def test_the_verified_authority_runs_the_gate(self):
        with patch("ptp_skins._export", wraps=ptp_skins._export) as export:
            (row,) = self.fx.package("HEAD", self.key).results
        self.assertEqual(export.call_args_list[0].args[1], self.fx.authority_commit)
        self.assertTrue(row.ok, row.message)
        self.assertEqual(self.gate_calls, 1)

    def test_a_flat_historical_note_binds_approval_to_the_authority(self):
        record = {
            "commit": self.fx.authority_commit, "security": "pass",
            "authority_review": "approved", "authority": "Fixture historical approval reference",
        }
        self.fx.write_gate_note(json.dumps(record))
        self.assertEqual(ptp_skins.verify_authority(str(self.fx.repo), "v0.7.1000D"), "")

    def test_an_invalid_note_never_runs_the_gate(self):
        valid = self.fx.approval
        for label, note, reason in (
            ("malformed", "not-json", "malformed release-gate note"),
            ("non-object", "[]", "must be an object"),
            ("missing approval", json.dumps({"dev_gate": {**valid, "authority_review": None}}),
             "approved authority review"),
            ("wrong commit", json.dumps({"dev_gate": {**valid, "commit": "0" * 40}}),
             "does not name the selected commit"),
            ("failed review", json.dumps({"dev_gate": {**valid, "code_review": "fail"}}),
             "passing code review and tests"),
            ("missing review reference", json.dumps({"dev_gate": {**valid, "review_reference": " "}}),
             "cite review_reference"),
            ("invalid current record", json.dumps({**valid, "authority": "Fixture note", "dev_gate": []}),
             "dev_gate must be an object"),
            ("flat note with no source", json.dumps(valid), "cite authority"),
        ):
            with self.subTest(label=label):
                self.fx.write_gate_note(note)
                with patch("ptp_skins._run_gate", side_effect=AssertionError("unapproved authority reached PHP")):
                    self.refused("v0.7.1000D", reason)

    def test_a_branch_name_is_not_an_authority(self):
        self.refused("dev", "is not a tag")

    def test_a_tag_not_on_dev_is_refused(self):
        run(["git", "checkout", "-q", "-b", "side"], self.fx.repo)
        (self.fx.repo / "side.txt").write_text("x", encoding="utf-8")
        run(["git", "add", "-A"], self.fx.repo)
        run(["git", "commit", "-q", "-m", "side"], self.fx.repo)
        run(["git", "tag", "v0.7.1000D", "-f"], self.fx.repo)
        run(["git", "notes", "--ref=release-gates", "add", "-f", "-m", "{}", "HEAD"], self.fx.repo)
        run(["git", "checkout", "-q", "dev"], self.fx.repo)
        self.refused("v0.7.1000D", "is not on")

    def test_a_tag_without_a_release_gate_note_is_refused(self):
        run(["git", "notes", "--ref=release-gates", "remove", "v0.7.1000D"], self.fx.repo)
        self.refused("v0.7.1000D", "no release-gate note")

    def test_a_tag_on_some_other_release_commit_is_refused(self):
        run(["git", "tag", "v0.7.1001D", "v0.7.1000D"], self.fx.repo)
        self.refused("v0.7.1001D", "not that release's commit")

    def test_candidate_php_is_never_executed(self):
        marker = (self.fx.tmp / "EXECUTED").as_posix()
        layout = self.fx.repo / "skins" / SKIN / "layout.php"
        layout.write_text(layout.read_text(encoding="utf-8")
                          + f"\n<?php file_put_contents('{marker}', 'layout ran'); ?>\n", encoding="utf-8")
        constants = self.fx.repo / "core" / "constants.php"
        constants.write_text(constants.read_text(encoding="utf-8").replace(
            "<?php", f"<?php file_put_contents('{marker}', 'constants ran');", 1), encoding="utf-8")
        version = self.fx.version()
        self.fx.commit("candidate with side effects")
        self.fx.publish_registry(self.fx.previous(version))
        (row,) = self.fx.package("HEAD", self.key).results
        self.assertFalse(row.ok)                       # the layout call is blocked, as it should be
        self.assertFalse(Path(marker).exists(), "candidate PHP was executed")
        self.assertEqual(self.gate_calls, 1)


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
