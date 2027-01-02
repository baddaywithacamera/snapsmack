# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""Unit and parity tests for PROTECT THE PACKAGE (PTP) — SS-1523."""

from __future__ import annotations

import hashlib
import json
import os
import secrets
import subprocess
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path
from unittest.mock import patch

from nacl.signing import SigningKey

_TOOL_DIR = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
if _TOOL_DIR not in sys.path:
    sys.path.insert(0, _TOOL_DIR)

from ptp_dual_output import DualReleaseMetadata, build_dual_manifests, write_dual_manifests
from ptp_keyring import EphemeralTestKeyring, default_keyring
from ptp_packager import (
    BuildResult,
    _publication_files,
    build_release_from_git,
    build_skin_package_stub,
    package_release_from_source_zip,
    sc_is_release_evidence_path,
    sc_release_zip_path_is_evidence,
    stamp_package_version,
)
from ptp_signing import (
    Ed25519Backend,
    MultiAlgorithmSigner,
    SignerSlot,
    canonicalize_jcs,
    parse_json_no_dups,
)
from ptp_slh_dsa import PK_BYTES, SIG_BYTES, SK_BYTES, keygen_from_seeds, slh_sign, slh_verify

_PIXELIX_FIXTURE = {
    "pixelfed-api.php": b"<?php",
    "core/gram-client-authoring.php": b"<?php",
    "core/htaccess-template": b"pixelfed-api.php?route=api/v$1/$2\npixelfed-api.php?route=oauth/$1\n",
}

def _make_source_zip(path: str, files: dict[str, bytes], prefix: str = "snapsmack/") -> None:
    with zipfile.ZipFile(path, "w", compression=zipfile.ZIP_DEFLATED) as zf:
        for rel, data in files.items():
            zf.writestr(prefix + rel, data)


class TestProtectThePackage(unittest.TestCase):
    def test_exclusions_force_includes_and_smackback_manifest(self) -> None:
        sample_files = {
            **_PIXELIX_FIXTURE,
            "index.php": b"<?php\necho 'hi';\n// ===== SNAPSMACK EOF =====\n",
            "core/constants.php": (
                b"<?php\n"
                b"define('SNAPSMACK_VERSION', '0.7.1023D');\n"
                b"define('SNAPSMACK_VERSION_SHORT', '0.7.1023D');\n"
                b"// ===== SNAPSMACK EOF =====\n"
            ),
            "protected_paths.json": b'["core/db.php"]',
            "assets/ASSET-INVENTORY.json": b"{}",
            "database/schema/snapsmack_canonical.sql": b"CREATE TABLE t (id INT);",
            "setup.php": b"<?php // setup\n",
            "fedup.php": b"<?php // fedup\n",
            "assets/js/app.min.js": b"console.log(1);",
            # Must be excluded:
            "skins/50-shades/manifest.json": b"{}",
            "tools/hub/main.py": b"print(1)",
            "smack-central/sc-release.php": b"<?php",
            "tests/foo.php": b"<?php",
            "opaudits/report.pdf": b"%PDF",
            "assets/screenshot-demo.png": b"\x89PNG\r\n\x1a\n",
            "secret-key.json": b"{}",
            "README.md": b"# readme",
            "docs/note.md": b"doc",
        }

        with tempfile.TemporaryDirectory() as tmp:
            src_zip = os.path.join(tmp, "src.zip")
            out_zip = os.path.join(tmp, "out.zip")
            _make_source_zip(src_zip, sample_files)

            res = package_release_from_source_zip(
                src_zip, out_zip, "v0.7.1023D", distribution="blog"
            )
            self.assertTrue(res.ok, res.message)
            self.assertEqual(len(res.checksum_sha256), 64)

            with zipfile.ZipFile(out_zip, "r") as zf:
                names = set(zf.namelist())
                self.assertIn("index.php", names)
                self.assertIn("core/constants.php", names)
                self.assertIn("core/htaccess-template", names)
                self.assertIn("protected_paths.json", names)
                self.assertIn("assets/ASSET-INVENTORY.json", names)
                self.assertIn("database/schema/snapsmack_canonical.sql", names)
                self.assertIn("setup.php", names)
                self.assertIn("smackback-manifest.json", names)

                # Excluded items must not ship
                self.assertNotIn("fedup.php", names)
                self.assertNotIn("skins/50-shades/manifest.json", names)
                self.assertNotIn("tools/hub/main.py", names)
                self.assertNotIn("smack-central/sc-release.php", names)
                self.assertNotIn("tests/foo.php", names)
                self.assertNotIn("opaudits/report.pdf", names)
                self.assertNotIn("assets/screenshot-demo.png", names)
                self.assertNotIn("secret-key.json", names)
                self.assertNotIn("README.md", names)
                self.assertNotIn("docs/note.md", names)

                manifest = json.loads(zf.read("smackback-manifest.json").decode("utf-8"))
                self.assertEqual(manifest["smackback_version"], 1)
                self.assertEqual(manifest["package_version"], "v0.7.1023D")
                self.assertIn("index.php", manifest["files"])
                self.assertIn("core/constants.php", manifest["files"])
                self.assertNotIn("setup.php", manifest["files"])
                self.assertNotIn("assets/js/app.min.js", manifest["files"])
                self.assertEqual(
                    manifest["files"]["index.php"]["eof_signature"],
                    "// ===== SNAPSMACK EOF =====",
                )

            ok, msg = stamp_package_version(out_zip, "0.7.1024D", "0.7.1024D (abc1234)")
            self.assertTrue(ok, msg)
            with zipfile.ZipFile(out_zip, "r") as zf:
                const_bytes = zf.read("core/constants.php")
                self.assertIn(b"0.7.1024D (abc1234)", const_bytes)
                manifest = json.loads(zf.read("smackback-manifest.json").decode("utf-8"))
                self.assertEqual(
                    manifest["files"]["core/constants.php"]["hash"],
                    hashlib.sha256(const_bytes).hexdigest(),
                )

    def test_tripwire_refuses_evidence_png_outside_assets(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            src_zip = os.path.join(tmp, "src.zip")
            out_zip = os.path.join(tmp, "out.zip")
            _make_source_zip(src_zip, {**_PIXELIX_FIXTURE, "core/random-evidence.png": b"\x89PNG"})
            res = package_release_from_source_zip(src_zip, out_zip, "v0.7.1023D")
            self.assertFalse(res.ok)
            self.assertIn("BUILD REFUSED", res.message)
            self.assertFalse(os.path.exists(out_zip))

    def test_blog_preflight_requires_pixelix_files_and_routes(self) -> None:
        for name in _PIXELIX_FIXTURE:
            with self.subTest(missing=name), tempfile.TemporaryDirectory() as tmp:
                files = {path: data for path, data in _PIXELIX_FIXTURE.items() if path != name}
                source = os.path.join(tmp, "source.zip")
                destination = os.path.join(tmp, "release.zip")
                _make_source_zip(source, files)
                result = package_release_from_source_zip(source, destination, "v0.7.1032D")
                self.assertFalse(result.ok)
                self.assertIn(name, result.message)
                self.assertFalse(os.path.exists(destination))
        with tempfile.TemporaryDirectory() as tmp:
            source = os.path.join(tmp, "source.zip")
            destination = os.path.join(tmp, "release.zip")
            _make_source_zip(source, {**_PIXELIX_FIXTURE, "core/htaccess-template": b"wrong routes"})
            result = package_release_from_source_zip(source, destination, "v0.7.1032D")
            self.assertFalse(result.ok)
            self.assertIn("API/OAuth routes", result.message)
            self.assertTrue(package_release_from_source_zip(
                source, destination, "v0.7.1032D", distribution="fedistructure",
            ).ok)

    def test_core_publication_draft_binds_schema_and_ledger_to_final_zip(self) -> None:
        tag = "v0.7.1032D"
        commit = "a" * 40
        schema_path = "database/schema/snapsmack_canonical.sql"
        schema = b"CREATE TABLE snap_posts (id INT);\n"
        files = {
            **_PIXELIX_FIXTURE,
            "core/constants.php": (
                b"<?php\ndefine('SNAPSMACK_VERSION', 'Alpha 0.7.1031D');\n"
                b"define('SNAPSMACK_VERSION_SHORT', '0.7.1031D');\n"
            ),
            "index.php": b"<?php $db->prepare('DELETE FROM snap_posts WHERE id = ?');",
            "setup.php": b"<?php define('SETUP_RELEASE_PUBKEY', '" + b"a" * 64 + b"');",
            schema_path: schema,
        }
        with tempfile.TemporaryDirectory() as tmp, patch(
            "ptp_packager.resolve_git_commit", return_value=commit,
        ), patch(
            "ptp_packager.export_git_archive_zip",
            side_effect=lambda _repo, _commit, source: _make_source_zip(source, files),
        ):
            destination = Path(tmp) / "release.zip"

            def build(release_tag=tag):
                version = release_tag[1:]
                return build_release_from_git(
                    tmp, release_tag, str(destination), stamp_version=(version, f"Alpha {version}"),
                    codename="Sean's release", setup_public_key="B" * 64,
                )

            result = build()
            self.assertTrue(result.ok, result.message)
            zip_bytes = destination.read_bytes()
            checksum = hashlib.sha256(zip_bytes).hexdigest()
            with zipfile.ZipFile(destination) as archive:
                # SS-2043: nothing from Smack Central reaches a site.
                self.assertEqual([], [n for n in archive.namelist() if n.startswith(("smack-central/", "claude/"))])
                self.assertIn(b"b" * 64, archive.read("setup.php"))
                self.assertEqual(schema, archive.read(schema_path))
            publication = Path(result.publication_dir)
            self.assertEqual(schema, (publication / "snapsmack_canonical.sql").read_bytes())
            draft = json.loads((publication / "release-publication-draft.json").read_bytes())
            self.assertEqual(draft["release_identifier"]["0.7.1032D"], {
                "track": "dev", "tag": tag, "source_commit": commit, "checksum_sha256": checksum,
            })
            self.assertEqual(draft["canonical_schema"]["checksum_sha256"], hashlib.sha256(schema).hexdigest())
            files[schema_path] = b"CREATE TABLE snap_other (id INT);"
            result = build("v0.7.1032")
            self.assertFalse(result.ok)
            self.assertIn("missing referenced tables: snap_posts", result.message)
            self.assertEqual(zip_bytes, destination.read_bytes())
            result = build()
            self.assertTrue(result.ok, result.message)
            draft = json.loads((Path(result.publication_dir) / "release-publication-draft.json").read_bytes())
            self.assertEqual(draft["canonical_schema"]["missing"], ["snap_posts"])

    def _build(self, tmp, files, **kwargs):
        with patch("ptp_packager.resolve_git_commit", return_value="a" * 40), patch(
            "ptp_packager.export_git_archive_zip",
            side_effect=lambda _repo, _commit, source: _make_source_zip(source, files),
        ):
            return build_release_from_git(tmp, "HEAD", str(Path(tmp) / "release.zip"), **kwargs)

    def test_a_new_zip_never_keeps_the_old_ones_signed_manifests(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            files = {**_PIXELIX_FIXTURE, "index.php": b"<?php // one"}
            sidecars = [Path(tmp) / f"release.zip{end}" for end in (".release.json", ".release-v2.json")]
            self.assertTrue(self._build(tmp, files).ok)
            for sidecar in sidecars:
                sidecar.write_text("signed for the first ZIP", encoding="utf-8")
            # A build that fails leaves the old ZIP and its manifests together.
            self.assertFalse(self._build(tmp, {"index.php": b"<?php"}).ok)
            self.assertTrue(all(s.exists() for s in sidecars))
            self.assertTrue(self._build(tmp, {**files, "index.php": b"<?php // two"}).ok)
            self.assertFalse(any(s.exists() for s in sidecars))

    def test_a_failed_replacement_keeps_the_whole_old_set(self) -> None:
        real = os.replace
        for blocked in ("release.zip", "release.zip.fedup.php", "release.zip.release-v2.json"):
            for when in ("taken away", "put in place"):
                if when == "put in place" and blocked.endswith(".json"):
                    continue
                with self.subTest(blocked=blocked, when=when), tempfile.TemporaryDirectory() as tmp:
                    files = {"index.php": b"<?php // one", "fedup.php": b"<?php // one"}
                    self.assertTrue(self._build(tmp, files, distribution="fedistructure").ok)
                    for end in (".release.json", ".release-v2.json"):
                        (Path(tmp) / f"release.zip{end}").write_text("signed for the first ZIP", encoding="utf-8")
                    before = {p.name: p.read_bytes() for p in Path(tmp).iterdir()}
                    self.assertEqual(4, len(before))

                    def locked(source, target):
                        name = Path(source if when == "taken away" else target).name
                        from_build = Path(source).parent != Path(tmp)
                        if name == blocked and from_build is (when == "put in place"):
                            raise PermissionError(f"{name} is open in another program")
                        return real(source, target)

                    with patch("ptp_packager.os.replace", side_effect=locked):
                        result = self._build(tmp, {**files, "index.php": b"<?php // two"}, distribution="fedistructure")
                    self.assertFalse(result.ok)
                    self.assertIn("open in another program", result.message)
                    self.assertEqual(before, {p.name: p.read_bytes() for p in Path(tmp).iterdir()})

    def test_a_copy_left_by_an_interrupted_build_is_never_replaced(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            files = {**_PIXELIX_FIXTURE, "index.php": b"<?php // one"}
            self.assertTrue(self._build(tmp, files).ok)
            left = {"release.zip.ptp-old": b"the last good ZIP", "release.zip.ptp-old2": b"one before it",
                    "release.zip.release.json.ptp-old": b"its manifest"}
            for name, data in left.items():
                (Path(tmp) / name).write_bytes(data)
            (Path(tmp) / "release.zip.release.json").write_text("signed for the first ZIP", encoding="utf-8")
            self.assertTrue(self._build(tmp, {**files, "index.php": b"<?php // two"}).ok)
            self.assertEqual(left, {p.name: p.read_bytes() for p in Path(tmp).iterdir() if ".ptp-old" in p.name})

    @unittest.skipUnless(os.name == "nt", "only Windows refuses to move an open file")
    def test_a_zip_really_held_open_keeps_the_old_set(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            files = {**_PIXELIX_FIXTURE, "index.php": b"<?php // one"}
            self.assertTrue(self._build(tmp, files).ok)
            for end in (".release.json", ".release-v2.json"):
                (Path(tmp) / f"release.zip{end}").write_text("signed for the first ZIP", encoding="utf-8")
            before = {p.name: p.read_bytes() for p in Path(tmp).iterdir()}
            with open(Path(tmp) / "release.zip", "rb"):
                self.assertFalse(self._build(tmp, {**files, "index.php": b"<?php // two"}).ok)
            self.assertEqual(before, {p.name: p.read_bytes() for p in Path(tmp).iterdir()})

    def test_fedistructure_is_finished_without_a_version_stamp(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            result = self._build(tmp, {"index.php": b"<?php", "fedup.php": b"<?php // setup"}, distribution="fedistructure")
            self.assertTrue(result.ok, result.message)
            built = Path(tmp) / "release.zip"
            with zipfile.ZipFile(built) as archive:
                self.assertNotIn("fedup.php", archive.namelist())
                self.assertIn("core/fedistructure-package.php", archive.namelist())
            self.assertEqual(result.checksum_sha256, hashlib.sha256(built.read_bytes()).hexdigest())
            self.assertEqual(b"<?php // setup", Path(result.fedup_path).read_bytes())

    def test_schema_check_agrees_with_central(self) -> None:
        """SS-2232: a stable build was refused over a comment and the directory's own tables."""
        central = (Path(_TOOL_DIR).parents[1] / "smack-central" / "sc-release.php").read_text(encoding="utf-8")
        start = central.index("function sc_audit_schema_completeness(")
        audit = central[start:central.index("\n}\n", start) + 3]
        runner = "<?php\n" + audit + (
            "echo json_encode(sc_audit_schema_completeness(file_get_contents($argv[1]), $argv[2]));"
        )
        schema = b"CREATE TABLE snap_posts (id INT);\n"
        cases = {
            "comments and page text": (b"""<p>Don't read from snap_page</p>
<?php // Taken from snap_comment().
# from snap_hash
/* JOIN snap_block */
$a = 'SELECT * FROM snap_posts'; ?> it's from snap_between <?php $b = 1;""", []),
            "the directory's own tables": (
                b'<?php $q = "SELECT 1 FROM snap_directory_listings JOIN snap_directory_feed_items";', []),
            "a quoted table that is missing": (b"<?php $q = 'DELETE FROM snap_gone';", ["snap_gone"]),
            "a table after a variable in the string": (
                b'<?php $q = "SELECT {$row["id"]} FROM snap_late WHERE x = \\"y\\""; $z = \'it\\\'s\';', ["snap_late"]),
            "a heredoc": (b"<?php\n$q = <<<SQL\n  SELECT 'a' FROM snap_here\n  SQL;\n$r = <<<'X'\nJOIN snap_now\nX;\n",
                          ["snap_here", "snap_now"]),
            "every page this repository ships": (None, []),
        }
        repo = Path(_TOOL_DIR).parents[1]
        for name, (source, missing) in cases.items():
            with self.subTest(name), tempfile.TemporaryDirectory() as tmp:
                package = Path(tmp) / "p.zip"
                body = schema if source else (repo / "database/schema/snapsmack_canonical.sql").read_bytes()
                with zipfile.ZipFile(package, "w") as archive:
                    archive.writestr("database/schema/snapsmack_canonical.sql", body)
                    if source:
                        archive.writestr("index.php", source)
                    else:
                        for page in [*repo.glob("*.php"), *(repo / "core").glob("*.php")]:
                            archive.write(page, page.relative_to(repo).as_posix())
                result = BuildResult(ok=True, message="")
                if missing:
                    with self.assertRaisesRegex(ValueError, "tables: " + ", ".join(missing) + "$"):
                        _publication_files(package, "v0.7.9", "0.7.9", result)
                _, draft = _publication_files(package, "v0.7.9D", "0.7.9D", result)
                (Path(tmp) / "s.sql").write_bytes(body)
                (Path(tmp) / "run.php").write_text(runner, encoding="utf-8")
                theirs = json.loads(subprocess.run(
                    ["php", str(Path(tmp) / "run.php"), str(Path(tmp) / "s.sql"), str(package)],
                    check=True, capture_output=True, text=True,
                ).stdout)
                ours = draft["canonical_schema"]
                self.assertEqual(missing, ours["missing"])
                self.assertEqual(theirs, {k: ours[k] for k in ("missing", "schema_count", "ref_count")})

    def test_evidence_helpers(self) -> None:
        self.assertTrue(sc_is_release_evidence_path("foo/bar-captures/a.txt"))
        self.assertTrue(sc_release_zip_path_is_evidence("core/foo.png"))
        self.assertFalse(sc_release_zip_path_is_evidence("assets/img/logo.png"))

    def test_throwaway_ed25519_signing_and_pq_slot(self) -> None:
        # Throwaway key generated in temp context and discarded after test
        with tempfile.TemporaryDirectory() as tmp:
            sk = SigningKey.generate()
            sk_hex = bytes(sk).hex()
            pk_hex = bytes(sk.verify_key).hex()

            keyring = EphemeralTestKeyring()
            keyring.set_secret("throwaway-test", sk_hex)
            loaded = keyring.get_secret("throwaway-test")
            self.assertEqual(loaded, sk_hex)

            ed = Ed25519Backend()
            digest = hashlib.sha256(b"dummy-zip-bytes").hexdigest()
            sig_hex = ed.sign_legacy_checksum_hex(digest, loaded)
            self.assertTrue(ed.verify_legacy_checksum_hex(digest, sig_hex, pk_hex))
            self.assertFalse(ed.verify_legacy_checksum_hex("0" * 64, sig_hex, pk_hex))

            signer = MultiAlgorithmSigner()
            self.assertIn("ed25519", signer.registered_algorithms())
            self.assertIn("ml-dsa-65", signer.registered_algorithms())
            self.assertIn("slh-dsa-sha2-192s", signer.registered_algorithms())
            self.assertFalse(signer.get_backend("ml-dsa-65").available())
            with self.assertRaises(NotImplementedError):
                signer.get_backend("ml-dsa-65").sign(b"msg", b"key")

            payload = {"artifact_type": "core", "version": "0.7.1023D", "checksum_sha256": digest}
            env = signer.sign_v2_manifest(
                payload,
                [SignerSlot(key_id="throwaway-test", backend=ed, secret_key=bytes.fromhex(loaded))],
            )
            ok, msg = signer.verify_v2_manifest(env, {"throwaway-test": ("ed25519", bytes.fromhex(pk_hex))})
            self.assertFalse(ok)
            self.assertIn("requires both", msg)

            keyring.delete_secret("throwaway-test")
            self.assertIsNone(keyring.get_secret("throwaway-test"))
            self.assertTrue(os.path.isdir(tmp))

    def test_hybrid_slh_dsa_dual_output_and_php_verify(self) -> None:
        # Throwaway Ed25519 + SLH-DSA-SHA2-192s keys generated in temp context only
        ed_sk = SigningKey.generate()
        ed_sk_bytes = bytes(ed_sk)
        ed_pk_hex = bytes(ed_sk.verify_key).hex()

        slh_sk, slh_pk = keygen_from_seeds(
            secrets.token_bytes(24),
            secrets.token_bytes(24),
            secrets.token_bytes(24),
        )
        self.assertEqual(len(slh_sk), SK_BYTES)
        self.assertEqual(len(slh_pk), PK_BYTES)

        # Direct SLH-DSA round-trip + tamper rejection
        msg = b"snapsmack-test-payload"
        sig = slh_sign(msg, slh_sk)
        self.assertEqual(len(sig), SIG_BYTES)
        self.assertTrue(slh_verify(msg, sig, slh_pk))
        self.assertFalse(slh_verify(msg + b"!", sig, slh_pk))

        digest = hashlib.sha256(b"dummy-hybrid-zip").hexdigest()
        meta = DualReleaseMetadata(
            version="0.7.1025D",
            version_full="0.7.1025D (4027a71)",
            commit="4027a711a425b80de135a15a9e7d3fa5fb36d4f8",
            checksum_sha256=digest,
            download_size=123456,
            distribution="blog",
            track="dev",
            sequence=1025,
        )
        signer = MultiAlgorithmSigner()
        self.assertTrue(signer.get_backend("slh-dsa-sha2-192s").available())

        legacy_m, v2_env = build_dual_manifests(
            meta,
            ed25519_key_id="throwaway-ed",
            ed25519_secret_key=ed_sk_bytes,
            pq_key_id="throwaway-slh",
            pq_secret_key=slh_sk,
            signer=signer,
        )
        # Legacy updater.php compatibility + TEST DRAFT label
        self.assertTrue(legacy_m["test_draft"])
        self.assertIn("TEST DRAFT", legacy_m["status"])
        self.assertTrue(v2_env["test_draft"])
        self.assertIn("TEST DRAFT", v2_env["status"])
        self.assertEqual(legacy_m["checksum_sha256"], digest)
        self.assertTrue(
            Ed25519Backend().verify_legacy_checksum_hex(digest, legacy_m["signature"], ed_pk_hex)
        )
        # V2 Python verification
        pubkeys = {
            "throwaway-ed": ("ed25519", bytes.fromhex(ed_pk_hex)),
            "throwaway-slh": ("slh-dsa-sha2-192s", slh_pk),
        }
        ok, vmsg = signer.verify_v2_manifest(v2_env, pubkeys)
        self.assertTrue(ok, vmsg)

        # Cross-language PHP verification (pure PHP SHA-256/SHA-512 + ext-sodium)
        with tempfile.TemporaryDirectory() as tmp:
            zip_stub = os.path.join(tmp, "snapsmack-0.7.1025D.zip")
            _, v2_path = write_dual_manifests(zip_stub, legacy_m, v2_env)
            php_verifier = os.path.join(os.path.dirname(__file__), "verify_v2_slh_dsa.php")
            proc = subprocess.run(
                ["php", php_verifier, v2_path, ed_pk_hex, slh_pk.hex()],
                capture_output=True, text=True, check=False,
            )
            self.assertEqual(proc.returncode, 0, proc.stderr or proc.stdout)
            self.assertEqual(proc.stdout.strip(), "VERIFIED:ed25519+slh-dsa-sha2-192s")

            for signature in v2_env["signatures"]:
                with self.subTest(only_algorithm=signature["alg"]):
                    incomplete = {**v2_env, "signatures": [signature]}
                    ok, reason = signer.verify_v2_manifest(incomplete, pubkeys)
                    self.assertFalse(ok)
                    self.assertIn("requires both", reason)
                    _, partial_path = write_dual_manifests(zip_stub, legacy_m, incomplete)
                    proc = subprocess.run(
                        ["php", php_verifier, partial_path, ed_pk_hex, slh_pk.hex()],
                        capture_output=True, text=True, check=False,
                    )
                    self.assertEqual(proc.returncode, 1, proc.stdout or proc.stderr)
                    self.assertIn("requires both", proc.stderr)

    def test_nist_fips205_acvp_vectors_python_and_php(self) -> None:
        vec_path = os.path.join(
            os.path.dirname(__file__), "vectors", "fips205_slh_dsa_sha2_192s.json"
        )
        with open(vec_path, "r", encoding="utf-8") as fh:
            kat = json.load(fh)

        for c in kat["keyGen"]:
            p, e = c["prompt"], c["expected"]
            sk, pk = keygen_from_seeds(
                bytes.fromhex(p["skSeed"]),
                bytes.fromhex(p["skPrf"]),
                bytes.fromhex(p["pkSeed"]),
            )
            self.assertEqual(sk.hex().upper(), e["sk"].upper())
            self.assertEqual(pk.hex().upper(), e["pk"].upper())

        for c in kat["sigGen"]:
            p, e = c["prompt"], c["expected"]
            msg = bytes.fromhex(p["message"])
            ctx = bytes.fromhex(p.get("context", ""))
            sk = bytes.fromhex(p["sk"])
            pk = bytes.fromhex(e["pk"])
            add_rand = bytes.fromhex(p["additionalRandomness"]) if "additionalRandomness" in p else None
            sig = slh_sign(msg, sk, ctx=ctx, add_rand=add_rand)
            self.assertEqual(sig.hex().upper(), e["signature"].upper())
            self.assertTrue(slh_verify(msg, sig, pk, ctx=ctx))

            # Negative tests: 1-bit flip in message, signature, and public key all REJECT
            bad_msg = bytearray(msg)
            bad_msg[0] ^= 1
            self.assertFalse(slh_verify(bytes(bad_msg), sig, pk, ctx=ctx))

            bad_sig = bytearray(sig)
            bad_sig[100] ^= 1
            self.assertFalse(slh_verify(msg, bytes(bad_sig), pk, ctx=ctx))

            bad_pk = bytearray(pk)
            bad_pk[0] ^= 1
            self.assertFalse(slh_verify(msg, sig, bytes(bad_pk), ctx=ctx))

        for c in kat["sigVer"]:
            p, e = c["prompt"], c["expected"]
            msg = bytes.fromhex(p["message"])
            ctx = bytes.fromhex(p.get("context", ""))
            pk = bytes.fromhex(p["pk"])
            sig = bytes.fromhex(p["signature"])
            self.assertEqual(slh_verify(msg, sig, pk, ctx=ctx), bool(e["testPassed"]))

        # Verify all ACVP sigVer + sigGen + negative bit-flips in pure PHP
        php_verifier = os.path.join(os.path.dirname(__file__), "verify_v2_slh_dsa.php")
        proc = subprocess.run(
            ["php", php_verifier, "--kat", vec_path],
            capture_output=True, text=True, check=False,
        )
        self.assertEqual(proc.returncode, 0, proc.stderr or proc.stdout)
        self.assertEqual(proc.stdout.strip(), "KAT_PHP_PASS:8")

    def test_rfc8785_jcs_vectors_python_and_php(self) -> None:
        # RFC 8785 canonicalization vectors (UTF-16BE key sort, ES6 numbers, control escapes)
        vectors = [
            (
                {"\ufffd": 1, "\U0001f600": 2, "b": 3, "a": 4},
                '{"a":4,"b":3,"\U0001f600":2,"\ufffd":1}',
            ),
            (
                {"negzero": -0.0, "int": 42, "one": 1.0, "sci": 1e21, "small": 1e-7, "flag": True, "nil": None},
                '{"flag":true,"int":42,"negzero":0,"nil":null,"one":1,"sci":1e+21,"small":1e-7}',
            ),
            (
                {"ctrl": "\b\f\n\r\t\x01\"\\", "arr": [1, "x", {"z": 0, "a": 1}]},
                '{"arr":[1,"x",{"a":1,"z":0}],"ctrl":"\\b\\f\\n\\r\\t\\u0001\\"\\\\"}',
            ),
        ]
        php_verifier = os.path.join(os.path.dirname(__file__), "verify_v2_slh_dsa.php")
        for obj, expected in vectors:
            py_jcs = canonicalize_jcs(obj).decode("utf-8")
            self.assertEqual(py_jcs, expected)

            with tempfile.TemporaryDirectory() as tmp:
                jpath = os.path.join(tmp, "vec.json")
                with open(jpath, "w", encoding="utf-8") as fh:
                    json.dump(obj, fh, ensure_ascii=False)
                proc = subprocess.run(
                    ["php", php_verifier, "--jcs", jpath],
                    capture_output=True, text=True, encoding="utf-8", check=False,
                )
                self.assertEqual(proc.returncode, 0, proc.stderr or proc.stdout)
                self.assertEqual(proc.stdout, expected)

        with self.assertRaises(ValueError):
            parse_json_no_dups('{"a": 1, "a": 2}')

    def test_git_archive_build_from_tagged_release(self) -> None:
        repo_root = os.path.abspath(os.path.join(_TOOL_DIR, "..", ".."))
        with tempfile.TemporaryDirectory() as tmp:
            out_zip = os.path.join(tmp, "snapsmack-v0.7.1023D.zip")
            res = build_release_from_git(repo_root, "v0.7.1023D", out_zip, distribution="blog")
            self.assertTrue(res.ok, res.message)
            self.assertGreater(res.included_count, 500)
            self.assertGreater(res.monitored_count, 400)
            with zipfile.ZipFile(out_zip, "r") as zf:
                names = set(zf.namelist())
                self.assertIn("smackback-manifest.json", names)
                self.assertIn("core/updater.php", names)
                self.assertNotIn("fedup.php", names)
                self.assertNotIn("smack-central/sc-release.php", names)
                self.assertNotIn("tools/hub/main.py", names)

    def test_skin_stub_and_platform_keyring_surface(self) -> None:
        with self.assertRaises(NotImplementedError):
            build_skin_package_stub("50-shades-of-noah-grey")
        kr = default_keyring()
        self.assertEqual(kr.available(), os.name == "nt")


if __name__ == "__main__":
    unittest.main()
# ===== SNAPSMACK EOF =====
