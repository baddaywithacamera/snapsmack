# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT YOUR PACKAGE -- release inspector (PM room 15045, Sean 11:05 MT 8 Dec).

Inspects a signed core release BEFORE it is published, and refuses unless every
check passes. Runs on Sean's ordinary PC, never on the signing laptop. Holds
PUBLIC keys only: nothing here can sign, and nothing writes a key.

    1. SIGNATURES  release.json (Ed25519 over the checksum hex, the bytes
                   core/updater.php verifies) and release-v2.json (Ed25519 +
                   SLH-DSA over SNAPSMACK-RELEASE-V2\\n + JCS) verify against
                   keys PINNED in the tagged commit -- never against a key the
                   manifest offers about itself.
    2. HASH        the ZIP's SHA-256 and size equal both manifests.
    3. VERSION     exactly the next number after the channel's published one,
                   and tag v<version> on GitHub points at source_commit.
    4. PROVENANCE  the ZIP is byte-identical to a rebuild of that commit made
                   by the commit's own sc_build_release_zip (ptp_rebuild_core.php).
                   The only tolerated difference is the manifest's generated_at.
                   The rebuild executes that commit's builder code, so it runs
                   only after checks 3 and 5 prove the commit is the reviewed one.
    5. REVIEW      source_commit is reachable from GitHub dev and has a
                   refs/notes/release-gates note on GitHub.
    6. TRIPWIRES   reported, not blocking: new outbound hosts, newly added
                   eval/assert/base64_decode/gzinflate and friends, long encoded
                   blobs, PHP under an upload directory.

A check that could not be carried out is NOT CHECKED, and NOT CHECKED blocks
exactly as FAIL does. The inspector never guesses a pass.

Network: it READS GitHub (fetch, ls-remote) and, unless --published is given,
the channel's public manifest at snapsmack.ca/releases/. It uploads nothing.
"""
from __future__ import annotations

import argparse
import difflib
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
import urllib.request
import zipfile
from dataclasses import dataclass, field
from typing import Callable, Dict, List, Optional, Tuple

_TOOL_DIR = os.path.dirname(os.path.abspath(__file__))
if _TOOL_DIR not in sys.path:
    sys.path.insert(0, _TOOL_DIR)

PASS, FAIL, NOT_CHECKED, INFO = "PASS", "FAIL", "NOT CHECKED", "REPORTED"
CHANNEL_MANIFEST = {"dev": "latest-dev.json", "stable": "latest.json"}
RELEASES_BASE = "https://snapsmack.ca/releases/"
PINNED_V2_KEYS_PATH = "core/release-pubkeys-v2.json"   # added when PTP goes live
TOLERATED_MANIFEST_FIELDS = {"generated_at"}


@dataclass
class CheckResult:
    number: int
    name: str
    status: str
    details: List[str] = field(default_factory=list)
    blocking: bool = True

    @property
    def blocks(self) -> bool:
        return self.blocking and self.status != PASS


@dataclass
class Release:
    """What is about to be published."""
    zip_path: str
    legacy: dict                      # release.json
    v2: Optional[dict]                # release-v2.json, or None
    channel: str = "dev"


# --------------------------------------------------------------------------
# Small, separately testable helpers
# --------------------------------------------------------------------------

def sha256_file(path: str) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def ed25519_verify(message: bytes, signature_hex: str, pubkey_hex: str) -> bool:
    from nacl.exceptions import BadSignatureError
    from nacl.signing import VerifyKey
    try:
        VerifyKey(bytes.fromhex(pubkey_hex)).verify(message, bytes.fromhex(signature_hex))
        return True
    except (BadSignatureError, ValueError, TypeError):
        return False


def php_define(source: str, name: str) -> Optional[str]:
    m = re.search(r"define\(\s*['\"]" + re.escape(name) + r"['\"]\s*,\s*['\"]([0-9a-f]{64})['\"]", source)
    return m.group(1) if m else None


def next_version(published: str) -> Optional[str]:
    """0.7.1030D -> 0.7.1031D; 0.7.670 -> 0.7.671."""
    m = re.fullmatch(r"(\d+)\.(\d+)\.(\d+)(D?)", published or "")
    if not m:
        return None
    return f"{m.group(1)}.{m.group(2)}.{int(m.group(3)) + 1}{m.group(4)}"


def zip_entries(path: str) -> Dict[str, bytes]:
    with zipfile.ZipFile(path) as z:
        return {info.filename: z.read(info) for info in z.infolist() if not info.is_dir()}


def compare_packages(signed: Dict[str, bytes], rebuilt: Dict[str, bytes]) -> List[str]:
    """Every difference between the signed ZIP and the rebuild, by file name.
    smackback-manifest.json may differ ONLY in its generated_at timestamp."""
    problems: List[str] = []
    for name in sorted(set(signed) - set(rebuilt)):
        problems.append(f"EXTRA file in the signed package, not in the rebuild: {name}")
    for name in sorted(set(rebuilt) - set(signed)):
        problems.append(f"MISSING from the signed package (the rebuild has it): {name}")
    for name in sorted(set(signed) & set(rebuilt)):
        if signed[name] == rebuilt[name]:
            continue
        if name == "smackback-manifest.json":
            try:
                a, b = json.loads(signed[name]), json.loads(rebuilt[name])
            except ValueError:
                problems.append("CHANGED smackback-manifest.json (not valid JSON)")
                continue
            if isinstance(a, dict) and isinstance(b, dict):
                keys = (set(a) | set(b)) - TOLERATED_MANIFEST_FIELDS
                bad = sorted(k for k in keys if a.get(k) != b.get(k))
                if bad:
                    problems.append("CHANGED smackback-manifest.json fields: " + ", ".join(bad))
                continue
        problems.append(f"CHANGED file (bytes differ from the rebuild): {name}")
    return problems


_URL = re.compile(r"""https?://([A-Za-z0-9.-]+\.[A-Za-z]{2,})""")
_RISKY_CALLS = re.compile(r"\b(eval|assert|base64_decode|gzinflate|gzuncompress|str_rot13|create_function)\s*\(")
_PREG_E = re.compile(r"preg_replace\s*\(\s*(['\"])(.).*?\2[a-zA-Z]*e[a-zA-Z]*\1")
_BLOB = re.compile(r"[A-Za-z0-9+/=]{200,}|(?:\\x[0-9a-fA-F]{2}){40,}|[0-9a-fA-F]{400,}")
_UPLOAD_DIRS = ("img_uploads/", "uploads/", "media/", "user_uploads/")
_TEXT_SUFFIXES = (".php", ".js", ".html", ".htm", ".inc", ".phtml", ".htaccess", ".json", ".css")


def _text(blob: bytes) -> str:
    return blob.decode("utf-8", errors="replace")


def tripwires(new: Dict[str, bytes], previous: Optional[Dict[str, bytes]]) -> List[str]:
    """Report-only findings; Sean or the PM looks before publishing."""
    findings: List[str] = []
    for name in sorted(new):
        lower = name.lower()
        if lower.endswith((".php", ".phtml", ".phar")) and any(d in lower for d in _UPLOAD_DIRS):
            findings.append(f"PHP inside an upload directory: {name}")
    if previous is None:
        findings.append("No previous release supplied: the added-code tripwires were NOT CHECKED.")
        return findings
    old_hosts = set()
    for blob in previous.values():
        old_hosts.update(h.lower() for h in _URL.findall(_text(blob)))
    new_hosts: Dict[str, str] = {}
    for name in sorted(new):
        if not name.lower().endswith(_TEXT_SUFFIXES):
            continue
        old_lines = _text(previous[name]).splitlines() if name in previous else []
        added = [l[1:] for l in difflib.unified_diff(old_lines, _text(new[name]).splitlines(), lineterm="", n=0)
                 if l.startswith("+") and not l.startswith("+++")]
        for line in added:
            for host in _URL.findall(line):
                if host.lower() not in old_hosts:
                    new_hosts.setdefault(host.lower(), name)
            if name.lower().endswith((".php", ".phtml", ".inc")):
                for call in _RISKY_CALLS.findall(line):
                    findings.append(f"Added {call}( in {name}: {line.strip()[:120]}")
                if _PREG_E.search(line):
                    findings.append(f"Added preg_replace with the /e modifier in {name}")
            if _BLOB.search(line):
                findings.append(f"Added a long encoded string in {name} (possible obfuscation)")
    for host, where in sorted(new_hosts.items()):
        findings.append(f"New outbound host {host} (first seen in {where})")
    return findings


# --------------------------------------------------------------------------
# The inspector
# --------------------------------------------------------------------------

class Inspector:
    def __init__(self, repo: str, *, remote: str = "Github", php: str = "php",
                 published_latest: Optional[dict] = None,
                 previous_zip: Optional[str] = None,
                 key_rotation: Optional[Tuple[bytes, str]] = None,
                 fetch: bool = True,
                 rebuild: Optional[Callable[[str, str, str, str, str], str]] = None):
        self.repo = repo
        self.remote = remote
        self.php = php
        self.published_latest = published_latest
        self.previous_zip = previous_zip
        self.key_rotation = key_rotation      # (key-rotation.json bytes, .sig hex)
        self.fetch = fetch
        self._rebuild = rebuild or self._rebuild_with_php

    # -- git ----------------------------------------------------------------
    def _git(self, *args: str, check: bool = True) -> str:
        proc = subprocess.run(["git", "-C", self.repo, *args], capture_output=True, text=True)
        if check and proc.returncode != 0:
            raise RuntimeError(f"git {' '.join(args)}: {proc.stderr.strip()}")
        return proc.stdout.strip()

    def _show(self, commit: str, path: str) -> Optional[str]:
        proc = subprocess.run(["git", "-C", self.repo, "show", f"{commit}:{path}"],
                              capture_output=True, text=True, encoding="utf-8", errors="replace")
        return proc.stdout if proc.returncode == 0 else None

    def _prepare(self, commit: str) -> None:
        if self.fetch:
            self._git("fetch", "--quiet", self.remote, "+refs/heads/dev:refs/ptp-inspector/dev",
                      "+refs/notes/release-gates:refs/notes/ptp-inspector-release-gates", "--tags", check=False)
            self._git("fetch", "--quiet", self.remote, commit, check=False)

    # -- 1. signatures --------------------------------------------------------
    def check_signatures(self, rel: Release) -> CheckResult:
        r = CheckResult(1, "Signatures", PASS)
        commit = str(rel.legacy.get("source_commit", ""))
        code = self._show(commit, "core/release-pubkey.php") if commit else None
        pinned = php_define(code or "", "SNAPSMACK_RELEASE_PUBKEY")
        if not pinned:
            return CheckResult(1, "Signatures", NOT_CHECKED,
                               [f"Could not read the pinned release key from core/release-pubkey.php at {commit or '(no source_commit)'}."])
        offered = str(rel.legacy.get("signing_pubkey", "")).lower()
        if offered and offered != pinned:
            r.status = FAIL
            r.details.append(f"release.json names signing key {offered[:16]}... but the code pins {pinned[:16]}...")
        checksum = str(rel.legacy.get("checksum_sha256", "")).lower()
        if ed25519_verify(checksum.encode("ascii"), str(rel.legacy.get("signature", "")), pinned):
            r.details.append("release.json: Ed25519 signature verifies against the pinned release key.")
        else:
            r.status = FAIL
            r.details.append("release.json: Ed25519 signature does NOT verify against the pinned release key.")
        # The pinned key must not have changed under us without a root-signed rotation.
        prev_commit = str((self.published_latest or {}).get("source_commit", ""))
        prev_code = self._show(prev_commit, "core/release-pubkey.php") if prev_commit else None
        prev_pinned = php_define(prev_code or "", "SNAPSMACK_RELEASE_PUBKEY")
        if prev_pinned is None:
            r.status = FAIL if r.status == FAIL else NOT_CHECKED
            r.details.append("Could not read the previous release's pinned key, so a key swap could not be ruled out.")
        elif prev_pinned != pinned:
            if self._rotation_ok(commit, prev_pinned, pinned):
                r.details.append("The release key changed since the last release, and a root-signed rotation authorises it.")
            else:
                r.status = FAIL
                r.details.append(f"The pinned release key CHANGED since the last release ({prev_pinned[:16]}... -> "
                                 f"{pinned[:16]}...) with no valid root-signed rotation.")
        # Hybrid V2.
        v2_status, v2_details = self._check_v2(rel, commit)
        r.details.extend(v2_details)
        if v2_status != PASS and r.status == PASS:
            r.status = v2_status
        elif v2_status == FAIL:
            r.status = FAIL
        return r

    def _rotation_ok(self, commit: str, old: str, new: str) -> bool:
        if not self.key_rotation:
            return False
        body, sig_hex = self.key_rotation
        updater = self._show(commit, "core/updater.php") or ""
        root = php_define(updater, "SNAPSMACK_ROOT_PUBKEY")
        if not root or not ed25519_verify(body, sig_hex.strip(), root):
            return False
        try:
            data = json.loads(body)
        except ValueError:
            return False
        return data.get("new_pubkey") == new and data.get("old_pubkey") in ("", old)

    def _check_v2(self, rel: Release, commit: str) -> Tuple[str, List[str]]:
        if rel.v2 is None:
            return NOT_CHECKED, ["release-v2.json was not supplied, so the hybrid signature was NOT CHECKED."]
        raw_keys = self._show(commit, PINNED_V2_KEYS_PATH)
        if raw_keys is None:
            return NOT_CHECKED, [f"No pinned V2 public keys at {PINNED_V2_KEYS_PATH} in the tagged commit, "
                                 "so the hybrid signature was NOT CHECKED."]
        try:
            from ptp_signing import MultiAlgorithmSigner, parse_json_no_dups
            keys = parse_json_no_dups(raw_keys)
            pubkeys = {kid: (entry["alg"], bytes.fromhex(entry["public_key"])) for kid, entry in keys.items()}
        except Exception as exc:   # malformed key file is not a pass
            return NOT_CHECKED, [f"The pinned V2 key file could not be read: {exc}"]
        algs = {str(s.get("alg", "")) for s in (rel.v2.get("signatures") or []) if isinstance(s, dict)}
        out: List[str] = []
        status = PASS
        for needed in ("ed25519", "slh-dsa-sha2-192s"):
            if needed not in algs:
                status = FAIL
                out.append(f"release-v2.json carries no {needed} signature.")
        ok, why = MultiAlgorithmSigner().verify_v2_manifest(rel.v2, pubkeys)
        if not ok:
            status = FAIL
            out.append(f"release-v2.json does NOT verify: {why}")
        else:
            out.append("release-v2.json: Ed25519 and SLH-DSA signatures verify against the pinned V2 keys.")
        payload = rel.v2.get("payload") or {}
        pairs = (("version", "version"), ("commit", "source_commit"),
                 ("checksum_sha256", "checksum_sha256"), ("size_bytes", "download_size"))
        for v2_key, legacy_key in pairs:
            if str(payload.get(v2_key, "")).lower() != str(rel.legacy.get(legacy_key, "")).lower():
                status = FAIL
                out.append(f"release-v2.json {v2_key} does not match release.json {legacy_key}.")
        return status, out

    # -- 2. hash ------------------------------------------------------------
    def check_hash(self, rel: Release) -> CheckResult:
        r = CheckResult(2, "Hash", PASS)
        actual = sha256_file(rel.zip_path)
        size = os.path.getsize(rel.zip_path)
        if actual != str(rel.legacy.get("checksum_sha256", "")).lower():
            r.status = FAIL
            r.details.append(f"The ZIP's SHA-256 is {actual}, but release.json says {rel.legacy.get('checksum_sha256')}.")
        if int(rel.legacy.get("download_size") or -1) != size:
            r.status = FAIL
            r.details.append(f"The ZIP is {size} bytes, but release.json says {rel.legacy.get('download_size')}.")
        if rel.v2 is not None:
            payload = rel.v2.get("payload") or {}
            if str(payload.get("checksum_sha256", "")).lower() != actual:
                r.status = FAIL
                r.details.append("release-v2.json's checksum does not match the ZIP.")
            if int(payload.get("size_bytes") or -1) != size:
                r.status = FAIL
                r.details.append("release-v2.json's size does not match the ZIP.")
        if r.status == PASS:
            r.details.append(f"SHA-256 {actual} and size {size} match the manifest(s).")
        return r

    # -- 3. version ---------------------------------------------------------
    def check_version(self, rel: Release) -> CheckResult:
        r = CheckResult(3, "Version", PASS)
        version = str(rel.legacy.get("version", ""))
        latest = self.published_latest
        if not latest:
            return CheckResult(3, "Version", NOT_CHECKED, ["The channel's published manifest was not available."])
        expected = next_version(str(latest.get("version", "")))
        if expected is None or version != expected:
            r.status = FAIL
            r.details.append(f"This release is {version}; the next after the published {latest.get('version')} is {expected}.")
        else:
            r.details.append(f"{version} is exactly the next after the published {latest.get('version')}.")
        commit = str(rel.legacy.get("source_commit", ""))
        tag = f"v{version}"
        listing = self._git("ls-remote", self.remote, f"refs/tags/{tag}", f"refs/tags/{tag}^{{}}", check=False)
        targets = {line.split()[1]: line.split()[0] for line in listing.splitlines() if len(line.split()) == 2}
        points_at = targets.get(f"refs/tags/{tag}^{{}}") or targets.get(f"refs/tags/{tag}")
        if not points_at:
            r.status = FAIL
            r.details.append(f"Tag {tag} does not exist on {self.remote}.")
        elif points_at != commit:
            r.status = FAIL
            r.details.append(f"Tag {tag} on {self.remote} points at {points_at}, not source_commit {commit}.")
        else:
            r.details.append(f"Tag {tag} on {self.remote} points at source_commit {commit[:12]}.")
        return r

    # -- 4. provenance ------------------------------------------------------
    def _rebuild_with_php(self, commit: str, tag: str, version: str, version_full: str, out: str) -> str:
        helper = os.path.join(_TOOL_DIR, "ptp_rebuild_core.php")
        proc = subprocess.run([self.php, "-d", "memory_limit=1G", helper, self.repo, commit, tag,
                               version, version_full, out], capture_output=True, text=True)
        if proc.returncode != 0:
            raise RuntimeError((proc.stderr or proc.stdout).strip())
        return out

    def check_provenance(self, rel: Release) -> CheckResult:
        commit = str(rel.legacy.get("source_commit", ""))
        version = str(rel.legacy.get("version", ""))
        if not re.fullmatch(r"[0-9a-f]{40}", commit):
            return CheckResult(4, "Provenance", NOT_CHECKED, ["release.json has no full source_commit to rebuild from."])
        with tempfile.TemporaryDirectory(prefix="ptp-inspect-") as tmp:
            out = os.path.join(tmp, "rebuilt.zip")
            try:
                self._rebuild(commit, f"v{version}", version, str(rel.legacy.get("version_full", version)), out)
            except Exception as exc:
                return CheckResult(4, "Provenance", NOT_CHECKED, [f"The rebuild from {commit[:12]} failed: {exc}"])
            problems = compare_packages(zip_entries(rel.zip_path), zip_entries(out))
        if problems:
            return CheckResult(4, "Provenance", FAIL,
                               [f"The signed package differs from a rebuild of {commit[:12]} ({len(problems)} difference(s)):"]
                               + problems)
        return CheckResult(4, "Provenance", PASS,
                           [f"Every file is byte-identical to a rebuild of {commit[:12]} by that commit's own builder "
                            "(smackback-manifest.json differs only in generated_at)."])

    # -- 5. review trail ----------------------------------------------------
    def check_review_trail(self, rel: Release) -> CheckResult:
        r = CheckResult(5, "Review trail", PASS)
        commit = str(rel.legacy.get("source_commit", ""))
        dev_ref = "refs/ptp-inspector/dev" if self.fetch else f"{self.remote}/dev"
        ancestor = subprocess.run(["git", "-C", self.repo, "merge-base", "--is-ancestor", commit, dev_ref],
                                  capture_output=True)
        if ancestor.returncode == 0:
            r.details.append(f"{commit[:12]} is reachable from {self.remote} dev.")
        else:
            r.status = FAIL
            r.details.append(f"{commit[:12]} is NOT reachable from {self.remote} dev.")
        notes_ref = "refs/notes/ptp-inspector-release-gates" if self.fetch else "refs/notes/release-gates"
        note = subprocess.run(["git", "-C", self.repo, "notes", f"--ref={notes_ref}", "show", commit],
                              capture_output=True, text=True)
        if note.returncode == 0 and note.stdout.strip():
            r.details.append("A release-gate note exists for it.")
        else:
            r.status = FAIL
            r.details.append("There is NO release-gate note for it on " + self.remote + ".")
        return r

    # -- 6. tripwires -------------------------------------------------------
    def check_tripwires(self, rel: Release) -> CheckResult:
        previous = zip_entries(self.previous_zip) if self.previous_zip else None
        found = tripwires(zip_entries(rel.zip_path), previous)
        return CheckResult(6, "Tripwires", INFO if found else PASS,
                           found or ["Nothing flagged against the previous release."], blocking=False)

    # -- all ------------------------------------------------------------------
    def inspect(self, rel: Release) -> List[CheckResult]:
        commit = str(rel.legacy.get("source_commit", ""))
        if re.fullmatch(r"[0-9a-f]{40}", commit):
            self._prepare(commit)
        numbered = ((1, "Signatures", self.check_signatures), (2, "Hash", self.check_hash),
                    (3, "Version", self.check_version), (5, "Review trail", self.check_review_trail),
                    (6, "Tripwires", self.check_tripwires))
        by_number: Dict[int, CheckResult] = {}
        for n, name, check in numbered:
            try:
                by_number[n] = check(rel)
            except Exception as exc:   # an inspector error is never a pass
                by_number[n] = CheckResult(n, name, NOT_CHECKED, [f"The check could not run: {exc}"], blocking=n != 6)
        # The provenance rebuild RUNS the inspected commit's own builder code
        # (Muse 15059). Only run it once that commit is proven to be the
        # reviewed one: on GitHub dev with its release-gate note, and the
        # release tag pointing at it. Otherwise nothing from it is executed.
        if by_number[3].status == PASS and by_number[5].status == PASS:
            try:
                by_number[4] = self.check_provenance(rel)
            except Exception as exc:
                by_number[4] = CheckResult(4, "Provenance", NOT_CHECKED, [f"The check could not run: {exc}"])
        else:
            by_number[4] = CheckResult(4, "Provenance", NOT_CHECKED, [
                "Not rebuilt: the rebuild runs the commit's own builder code, so it only runs once the commit "
                "is proven reviewed (check 3 tag and check 5 review trail must PASS first)."])
        return [by_number[n] for n in sorted(by_number)]


def allowed(results: List[CheckResult]) -> bool:
    return bool(results) and not any(r.blocks for r in results)


def report(rel: Release, results: List[CheckResult]) -> str:
    lines = [f"PROTECT YOUR PACKAGE release inspection: {rel.legacy.get('version', '?')} "
             f"({rel.channel} channel), source {str(rel.legacy.get('source_commit', ''))[:12]}", ""]
    for r in results:
        tag = r.status if r.blocking else f"{r.status} (does not block; Sean or the PM looks)"
        lines.append(f"{r.number}. {r.name}: {tag}")
        lines.extend(f"   - {d}" for d in r.details)
    lines.append("")
    lines.append("RESULT: PUBLISH ALLOWED." if allowed(results)
                 else "RESULT: PUBLISH REFUSED. Every blocking check must PASS; NOT CHECKED counts as a refusal.")
    return "\n".join(lines) + "\n"


def publish(rel: Release, results: List[CheckResult], uploader: Callable[[Release], None]) -> bool:
    """Call the caller's uploader only when every blocking check passed."""
    if not allowed(results):
        return False
    uploader(rel)
    return True


def _load_json_url(url: str) -> dict:
    req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0 PTP-inspector"})
    with urllib.request.urlopen(req, timeout=30) as resp:
        return json.loads(resp.read().decode("utf-8"))


def main(argv: Optional[List[str]] = None) -> int:
    ap = argparse.ArgumentParser(description="PROTECT YOUR PACKAGE release inspector (public keys only).")
    ap.add_argument("--zip", required=True)
    ap.add_argument("--manifest", required=True, help="release.json")
    ap.add_argument("--v2", help="release-v2.json")
    ap.add_argument("--channel", choices=sorted(CHANNEL_MANIFEST), default="dev")
    ap.add_argument("--repo", required=True, help="a clone that can fetch from the GitHub remote")
    ap.add_argument("--remote", default="Github")
    ap.add_argument("--published", help="the channel's published manifest (file); default: fetch it")
    ap.add_argument("--previous-zip", help="the previous release ZIP, for the tripwires")
    ap.add_argument("--rotation", nargs=2, metavar=("JSON", "SIG"), help="key-rotation.json and .sig")
    ap.add_argument("--report", help="write the plain-language report here as well")
    ap.add_argument("--json", help="write the machine-readable results here")
    ap.add_argument("--php", default="php")
    args = ap.parse_args(argv)
    with open(args.manifest, encoding="utf-8") as fh:
        legacy = json.load(fh)
    v2 = None
    if args.v2:
        with open(args.v2, encoding="utf-8") as fh:
            v2 = json.load(fh)
    if args.published:
        with open(args.published, encoding="utf-8") as fh:
            published = json.load(fh)
    else:
        published = _load_json_url(RELEASES_BASE + CHANNEL_MANIFEST[args.channel])
    rotation = None
    if args.rotation:
        with open(args.rotation[0], "rb") as fh:
            body = fh.read()
        with open(args.rotation[1], encoding="utf-8") as fh:
            rotation = (body, fh.read())
    rel = Release(args.zip, legacy, v2, args.channel)
    insp = Inspector(args.repo, remote=args.remote, php=args.php, published_latest=published,
                     previous_zip=args.previous_zip, key_rotation=rotation)
    results = insp.inspect(rel)
    text = report(rel, results)
    sys.stdout.write(text)
    if args.report:
        with open(args.report, "w", encoding="utf-8") as fh:
            fh.write(text)
    if args.json:
        with open(args.json, "w", encoding="utf-8") as fh:
            json.dump({"allowed": allowed(results), "checks": [r.__dict__ for r in results]}, fh, indent=2)
    return 0 if allowed(results) else 1


if __name__ == "__main__":
    raise SystemExit(main())

# ===== SNAPSMACK EOF =====
