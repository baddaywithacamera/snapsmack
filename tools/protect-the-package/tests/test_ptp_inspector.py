# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT YOUR PACKAGE release inspector (ptp_inspector.py), EXECUTED.

A throwaway "GitHub" (a bare repository) is built per class with its own pinned
test keys, release tags, dev branch and release-gate note, and the inspector is
pointed at a clone of it exactly as it is pointed at the real one. Signatures
are real Ed25519 and real SLH-DSA-SHA2-192s, made here with throwaway keys; the
inspector itself never signs. The provenance rebuild is injected (the real one
needs the whole repository); ptp_rebuild_core.php is exercised separately by
the E2E run against the real 1030D tag.

Every tampering case must make the inspector REFUSE, and name what it found.
"""
from __future__ import annotations

import copy
import hashlib
import io
import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
import zipfile

_TOOL_DIR = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
if _TOOL_DIR not in sys.path:
    sys.path.insert(0, _TOOL_DIR)

from nacl.signing import SigningKey  # noqa: E402

import ptp_inspector as pi  # noqa: E402
from ptp_signing import Ed25519Backend, MultiAlgorithmSigner, SignerSlot, SlhDsaSha2192sBackend  # noqa: E402
from ptp_slh_dsa import keygen_from_seeds  # noqa: E402

PACKAGE = {
    "index.php": b"<?php echo 'hello';\n",
    "core/release-pubkey.php": b"",           # filled with the pinned key per fixture
    "core/feature.php": b"<?php function feature() { return 1; }\n",
    "assets/js/app.js": b"console.log('app');\n",
}


def git(repo, *args):
    out = subprocess.run(["git", "-C", repo, *args], capture_output=True, text=True)
    if out.returncode != 0:
        raise RuntimeError(f"git {' '.join(args)}: {out.stderr}")
    return out.stdout.strip()


def make_zip(path, entries, generated_at="2026-12-08T15:00:00Z"):
    manifest = {"version": "0.7.1031D", "generated_at": generated_at,
                "files": {n: hashlib.sha256(b).hexdigest() for n, b in sorted(entries.items())}}
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as z:
        for name, blob in entries.items():
            z.writestr(name, blob)
        z.writestr("smackback-manifest.json", json.dumps(manifest, sort_keys=True))
    return path


class InspectorFixture(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.mkdtemp(prefix="ptp-insp-test-")
        cls.release_key = SigningKey.generate()
        cls.release_pub = bytes(cls.release_key.verify_key).hex()
        cls.root_key = SigningKey.generate()
        cls.root_pub = bytes(cls.root_key.verify_key).hex()
        slh_sk, slh_pk = keygen_from_seeds(os.urandom(24), os.urandom(24), os.urandom(24))
        cls.slh_sk, cls.slh_pk = slh_sk, slh_pk

        remote = os.path.join(cls.tmp, "github.git")
        work = os.path.join(cls.tmp, "work")
        subprocess.run(["git", "init", "--bare", "-q", remote], check=True)
        subprocess.run(["git", "init", "-q", "-b", "dev", work], check=True)
        git(work, "config", "user.email", "t@example.test")
        git(work, "config", "user.name", "Test")
        os.makedirs(os.path.join(work, "core"))

        def write_keys(release_pub):
            with open(os.path.join(work, "core/release-pubkey.php"), "w") as fh:
                fh.write(f"<?php\ndefine('SNAPSMACK_RELEASE_PUBKEY', '{release_pub}');\n")
            with open(os.path.join(work, "core/updater.php"), "w") as fh:
                fh.write(f"<?php\ndefine('SNAPSMACK_ROOT_PUBKEY', '{cls.root_pub}');\n")
            with open(os.path.join(work, pi.PINNED_V2_KEYS_PATH), "w") as fh:
                json.dump({"ed-test": {"alg": "ed25519", "public_key": release_pub},
                           "slh-test": {"alg": "slh-dsa-sha2-192s", "public_key": cls.slh_pk.hex()}}, fh)

        write_keys(cls.release_pub)
        git(work, "add", "-A")
        git(work, "commit", "-q", "-m", "previous release")
        cls.prev_commit = git(work, "rev-parse", "HEAD")
        git(work, "tag", "v0.7.1030D")
        with open(os.path.join(work, "core/feature.php"), "w") as fh:
            fh.write("<?php function feature() { return 1; }\n")
        git(work, "add", "-A")
        git(work, "commit", "-q", "-m", "this release")
        cls.commit = git(work, "rev-parse", "HEAD")
        git(work, "tag", "v0.7.1031D")
        git(work, "notes", "--ref=release-gates", "add", "-m", '{"dev_gate":{"commit":"x"}}', cls.commit)
        # An unreviewed commit that never reached dev.
        git(work, "checkout", "-q", "-b", "side")
        with open(os.path.join(work, "core/feature.php"), "a") as fh:
            fh.write("// side\n")
        git(work, "commit", "-q", "-am", "side")
        cls.side_commit = git(work, "rev-parse", "HEAD")
        git(work, "tag", "v0.7.1031D-side")
        # A later commit with a different pinned key and no rotation.
        write_keys(bytes(SigningKey.generate().verify_key).hex())
        git(work, "commit", "-q", "-am", "swapped key")
        cls.swapped_key_commit = git(work, "rev-parse", "HEAD")
        git(work, "checkout", "-q", "dev")
        git(work, "remote", "add", "Github", remote)
        git(work, "push", "-q", "Github", "dev", "side", "--tags")
        git(work, "push", "-q", "Github", "refs/notes/release-gates")

        cls.clone = os.path.join(cls.tmp, "clone")
        subprocess.run(["git", "clone", "-q", "-o", "Github", remote, cls.clone], check=True)

        entries = dict(PACKAGE)
        entries["core/release-pubkey.php"] = f"<?php\ndefine('SNAPSMACK_RELEASE_PUBKEY', '{cls.release_pub}');\n".encode()
        cls.entries = entries
        cls.zip_path = make_zip(os.path.join(cls.tmp, "snapsmack-0.7.1031D.zip"), entries)
        cls.legacy = cls.sign_legacy(cls.zip_path, cls.commit)
        cls.v2 = cls.sign_v2(cls.legacy)
        cls.published = {"version": "0.7.1030D", "source_commit": cls.prev_commit}

    @classmethod
    def tearDownClass(cls):
        shutil.rmtree(cls.tmp, ignore_errors=True)

    @classmethod
    def sign_legacy(cls, zip_path, commit, version="0.7.1031D"):
        checksum = hashlib.sha256(open(zip_path, "rb").read()).hexdigest()
        return {"version": version, "version_full": "Alpha " + version, "checksum_sha256": checksum,
                "signature": cls.release_key.sign(checksum.encode("ascii")).signature.hex(),
                "signing_pubkey": cls.release_pub, "download_size": os.path.getsize(zip_path),
                "source_commit": commit, "track": "dev"}

    @classmethod
    def sign_v2(cls, legacy):
        payload = {"artifact_type": "core", "version": legacy["version"], "commit": legacy["source_commit"],
                   "checksum_sha256": legacy["checksum_sha256"], "size_bytes": legacy["download_size"],
                   "track": "dev", "sequence": 1, "min_policy": "hybrid"}
        signer = MultiAlgorithmSigner()
        slots = [SignerSlot(key_id="ed-test", backend=Ed25519Backend(), secret_key=bytes(cls.release_key)),
                 SignerSlot(key_id="slh-test", backend=SlhDsaSha2192sBackend(), secret_key=cls.slh_sk)]
        return signer.sign_v2_manifest(payload, slots)

    def rebuild_from(self, entries):
        def rebuild(commit, tag, version, version_full, out):
            make_zip(out, entries, generated_at="2026-12-08T16:30:00Z")   # only generated_at differs
            return out
        return rebuild

    def run_inspector(self, zip_path=None, legacy=None, v2="default", published=None, rebuild_entries=None,
                      previous_zip=None, rotation=None):
        rel = pi.Release(zip_path or self.zip_path, legacy or self.legacy,
                         self.v2 if v2 == "default" else v2, "dev")
        insp = pi.Inspector(self.clone, published_latest=published or self.published, previous_zip=previous_zip,
                            key_rotation=rotation, rebuild=self.rebuild_from(rebuild_entries or self.entries))
        results = insp.inspect(rel)
        return results, {r.number: r for r in results}


class CleanRelease(InspectorFixture):
    def test_a_clean_release_is_allowed(self):
        results, by = self.run_inspector()
        for n in (1, 2, 3, 4, 5):
            self.assertEqual(by[n].status, pi.PASS, f"check {n}: {by[n].details}")
        self.assertTrue(pi.allowed(results), pi.report(pi.Release(self.zip_path, self.legacy, self.v2), results))

    def test_missing_v2_is_not_checked_and_refuses(self):
        results, by = self.run_inspector(v2=None)
        self.assertEqual(by[1].status, pi.NOT_CHECKED)
        self.assertFalse(pi.allowed(results))

    def test_publish_calls_the_uploader_only_when_allowed(self):
        calls = []
        results, _ = self.run_inspector()
        self.assertTrue(pi.publish(pi.Release(self.zip_path, self.legacy, self.v2), results, calls.append))
        results, _ = self.run_inspector(v2=None)
        self.assertFalse(pi.publish(pi.Release(self.zip_path, self.legacy, None), results, calls.append))
        self.assertEqual(len(calls), 1)

    def test_report_is_plain_and_names_the_result(self):
        results, _ = self.run_inspector(v2=None)
        text = pi.report(pi.Release(self.zip_path, self.legacy, None), results)
        self.assertIn("PUBLISH REFUSED", text)
        self.assertIn("1. Signatures: NOT CHECKED", text)


class SignatureTampering(InspectorFixture):
    def test_a_signature_by_another_key_fails(self):
        legacy = copy.deepcopy(self.legacy)
        legacy["signature"] = SigningKey.generate().sign(legacy["checksum_sha256"].encode()).signature.hex()
        _, by = self.run_inspector(legacy=legacy)
        self.assertEqual(by[1].status, pi.FAIL)

    def test_the_manifest_cannot_choose_its_own_key(self):
        imposter = SigningKey.generate()
        legacy = copy.deepcopy(self.legacy)
        legacy["signing_pubkey"] = bytes(imposter.verify_key).hex()
        legacy["signature"] = imposter.sign(legacy["checksum_sha256"].encode()).signature.hex()
        results, by = self.run_inspector(legacy=legacy)
        self.assertEqual(by[1].status, pi.FAIL)
        self.assertTrue(any("pins" in d for d in by[1].details), by[1].details)
        self.assertFalse(pi.allowed(results))

    def test_a_changed_v2_payload_fails(self):
        v2 = copy.deepcopy(self.v2)
        v2["payload"]["version"] = "0.7.1099D"
        _, by = self.run_inspector(v2=v2)
        self.assertEqual(by[1].status, pi.FAIL)

    def test_v2_without_the_post_quantum_signature_fails(self):
        v2 = copy.deepcopy(self.v2)
        v2["signatures"] = [s for s in v2["signatures"] if s.get("alg") == "ed25519"]
        _, by = self.run_inspector(v2=v2)
        self.assertEqual(by[1].status, pi.FAIL)
        self.assertTrue(any("slh-dsa" in d for d in by[1].details), by[1].details)

    def test_a_swapped_pinned_key_without_rotation_fails(self):
        legacy = copy.deepcopy(self.legacy)
        legacy["source_commit"] = self.swapped_key_commit
        _, by = self.run_inspector(legacy=legacy, v2=None)
        self.assertEqual(by[1].status, pi.FAIL)
        self.assertTrue(any("CHANGED since the last release" in d for d in by[1].details), by[1].details)


class HashVersionProvenanceTrail(InspectorFixture):
    def test_a_wrong_checksum_fails(self):
        legacy = copy.deepcopy(self.legacy)
        legacy["checksum_sha256"] = "0" * 64
        legacy["signature"] = self.release_key.sign(legacy["checksum_sha256"].encode()).signature.hex()
        _, by = self.run_inspector(legacy=legacy, v2=None)
        self.assertEqual(by[2].status, pi.FAIL)

    def test_a_version_skip_fails(self):
        _, by = self.run_inspector(published={"version": "0.7.1029D", "source_commit": self.prev_commit})
        self.assertEqual(by[3].status, pi.FAIL)

    def test_a_tag_on_another_commit_fails(self):
        legacy = copy.deepcopy(self.legacy)
        legacy["source_commit"] = self.side_commit
        _, by = self.run_inspector(legacy=legacy, v2=None)
        self.assertEqual(by[3].status, pi.FAIL)

    def _tampered(self, mutate):
        entries = dict(self.entries)
        mutate(entries)
        path = make_zip(os.path.join(self.tmp, f"tampered-{len(entries)}-{id(mutate)}.zip"), entries)
        legacy = self.sign_legacy(path, self.commit)
        return path, legacy

    def test_a_slipped_in_file_fails_and_is_named(self):
        path, legacy = self._tampered(lambda e: e.__setitem__("core/backdoor.php", b"<?php eval($_GET['x']);"))
        results, by = self.run_inspector(zip_path=path, legacy=legacy, v2=None)
        self.assertEqual(by[4].status, pi.FAIL)
        self.assertTrue(any("core/backdoor.php" in d for d in by[4].details), by[4].details)
        self.assertFalse(pi.allowed(results))

    def test_a_changed_file_fails_and_is_named(self):
        path, legacy = self._tampered(lambda e: e.__setitem__("core/feature.php", b"<?php function feature() { return 2; }\n"))
        _, by = self.run_inspector(zip_path=path, legacy=legacy, v2=None)
        self.assertEqual(by[4].status, pi.FAIL)
        self.assertTrue(any("CHANGED file" in d and "core/feature.php" in d for d in by[4].details), by[4].details)

    def test_a_removed_file_fails_and_is_named(self):
        path, legacy = self._tampered(lambda e: e.pop("assets/js/app.js"))
        _, by = self.run_inspector(zip_path=path, legacy=legacy, v2=None)
        self.assertEqual(by[4].status, pi.FAIL)
        self.assertTrue(any("MISSING" in d and "assets/js/app.js" in d for d in by[4].details), by[4].details)

    def test_manifest_fields_other_than_generated_at_must_match(self):
        signed = {"smackback-manifest.json": json.dumps({"generated_at": "a", "version": "1"}).encode()}
        rebuilt = {"smackback-manifest.json": json.dumps({"generated_at": "b", "version": "1"}).encode()}
        self.assertEqual(pi.compare_packages(signed, rebuilt), [])
        rebuilt2 = {"smackback-manifest.json": json.dumps({"generated_at": "b", "version": "2"}).encode()}
        self.assertTrue(pi.compare_packages(signed, rebuilt2))

    def test_a_failed_rebuild_is_not_checked_and_refuses(self):
        rel = pi.Release(self.zip_path, self.legacy, self.v2)

        def broken(*_):
            raise RuntimeError("builder refused the tag")
        insp = pi.Inspector(self.clone, published_latest=self.published, rebuild=broken)
        results = insp.inspect(rel)
        by = {r.number: r for r in results}
        self.assertEqual(by[4].status, pi.NOT_CHECKED)
        self.assertFalse(pi.allowed(results))

    def test_an_unreviewed_commit_is_never_rebuilt(self):
        # The rebuild runs the commit's own builder code (Muse 15059): it must not run for a commit
        # that is not proven reviewed, and provenance then blocks as NOT CHECKED.
        ran = []

        def spy(*args):
            ran.append(args)
            raise AssertionError("the builder of an unreviewed commit was executed")
        legacy = copy.deepcopy(self.legacy)
        legacy["source_commit"] = self.side_commit
        insp = pi.Inspector(self.clone, published_latest=self.published, rebuild=spy)
        results = insp.inspect(pi.Release(self.zip_path, legacy, None))
        by = {r.number: r for r in results}
        self.assertEqual(ran, [])
        self.assertEqual(by[4].status, pi.NOT_CHECKED)
        self.assertFalse(pi.allowed(results))
        self.assertEqual([r.number for r in results], [1, 2, 3, 4, 5, 6])

    def test_a_commit_off_dev_without_a_gate_note_fails_review(self):
        legacy = copy.deepcopy(self.legacy)
        legacy["source_commit"] = self.side_commit
        _, by = self.run_inspector(legacy=legacy, v2=None)
        self.assertEqual(by[5].status, pi.FAIL)
        self.assertTrue(any("NOT reachable" in d for d in by[5].details))
        self.assertTrue(any("NO release-gate note" in d for d in by[5].details))


class Tripwires(unittest.TestCase):
    def test_flags_added_risky_calls_new_hosts_blobs_and_upload_php(self):
        prev = {"core/a.php": b"<?php $u = 'https://snapsmack.ca/x';\n"}
        new = {"core/a.php": b"<?php $u = 'https://snapsmack.ca/x';\n$x = base64_decode($y);\neval($z);\n"
                             b"$h = 'https://evil.example.com/p';\n$b = '" + b"A" * 260 + b"';\n",
               "img_uploads/2026/shell.php": b"<?php system($_GET['c']);"}
        found = "\n".join(pi.tripwires(new, prev))
        for needle in ("base64_decode(", "eval(", "evil.example.com", "long encoded string", "PHP inside an upload directory"):
            self.assertIn(needle, found)
        self.assertNotIn("snapsmack.ca", found)

    def test_unchanged_code_raises_nothing(self):
        same = {"core/a.php": b"<?php eval('1');\n"}
        self.assertEqual(pi.tripwires(same, dict(same)), [])

    def test_tripwires_never_block(self):
        r = pi.CheckResult(6, "Tripwires", pi.INFO, ["something"], blocking=False)
        ok = [pi.CheckResult(n, "x", pi.PASS) for n in range(1, 6)] + [r]
        self.assertTrue(pi.allowed(ok))


class Helpers(unittest.TestCase):
    def test_next_version(self):
        self.assertEqual(pi.next_version("0.7.1030D"), "0.7.1031D")
        self.assertEqual(pi.next_version("0.7.670"), "0.7.671")
        self.assertIsNone(pi.next_version("garbage"))

    def test_the_live_1030D_signature_verifies_against_the_pinned_key(self):
        # Published manifest values for 0.7.1030D (snapsmack.ca/releases/latest-dev.json, 8 Dec 2026) and
        # SNAPSMACK_RELEASE_PUBKEY at bc6d1c09. Proves the inspector checks the bytes the updater checks.
        checksum = "55ece4f866adb10ebdbcbdc42637ce6a0576ccdbb9e02d90eb8fcf80a313cf97"
        sig = ("1114e3e083b04bc9c7cba72fcd29eb6457a87f25b8ff75cc7e7ebb3d95730a35"
               "dd324f394a3ff36981e251dcd7266b2fa432072bbe9b21623c17ff265cbbed0b")
        pinned = "c72e35ffd5a6bcf7225f749b2a4320f21bde6f4c253023290710792d7bd5c33e"
        self.assertTrue(pi.ed25519_verify(checksum.encode("ascii"), sig, pinned))
        self.assertFalse(pi.ed25519_verify(("0" + checksum[1:]).encode("ascii"), sig, pinned))

    def test_the_inspector_cannot_sign(self):
        src = open(os.path.join(_TOOL_DIR, "ptp_inspector.py"), encoding="utf-8").read()
        for needle in ("SigningKey", "slh_sign", ".sign(", "keyring", "set_secret", "secret_key"):
            self.assertNotIn(needle, src, f"ptp_inspector.py must hold public keys only: found {needle}")


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
