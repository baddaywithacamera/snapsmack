# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT THE PACKAGE (PTP) -- offline skin packaging (SS-1523 item c).

Sean, 8 Dec 2026: skins move into PTP. Every package, core and skin, is built
and signed on the offline signing laptop, and SMACK CENTRAL only receives the
signed result. This module is the skin half.

HOW IT STAYS IDENTICAL TO SMACK CENTRAL. It does not re-implement the Skin
Packager. Two trees are exported from the laptop's local clone with
``git archive`` (no network):

  - the CANDIDATE: the commit whose skins are packaged;
  - the AUTHORITY: a published core release tag whose rules judge them.
    sc-skins.php: "The candidate ref must never supply the rules used to judge
    itself." By default this is the newest v*D tag that is an ancestor of the
    candidate.

ptp_skin_gate.php then runs the AUTHORITY's own sc-skins.php build block
against the candidate's skins: the authority gate, the package baseline, the
series rule, not-newer, the existing-zip check, the +1 step, the screenshot
aliases and the SMACKBACK manifest. The ZIP that comes out is the one SMACK
CENTRAL would have built.

WHAT PYTHON DOES. Only the signature. The PHP side never sees a key: the
block's signing call is replaced by a marker, and this module signs the
finished ZIP bytes with Ed25519 -- exactly what sc-skins.php signs and what
core/skin-registry.php verifies on every site -- then checks the signature
against the public key before writing anything out.

NO UPLOAD. Output is a folder: skins/<slug>-<version>.zip, screenshots, and
registry-fragment.json holding the entries SMACK CENTRAL will accept (item f).
"""

from __future__ import annotations

import io
import json
import os
import re
import shutil
import subprocess
import tarfile
import tempfile
from dataclasses import dataclass, field
from pathlib import Path
from typing import Callable, Optional

from ptp_signing import Ed25519Backend

GATE = Path(__file__).resolve().with_name("ptp_skin_gate.php")
UNSIGNED = "__PTP_UNSIGNED__"

#: The authority files the gate reads. A candidate whose own copies differ from
#: the authority's is reported, never used.
AUTHORITY_FILES = (
    "core/skin-security-policy.php",
    "core/manifest-inventory.php",
    "core/version-series.php",
    "core/skin-version-digest.php",
    "core/skin-screenshots.php",
    "assets/ASSET-INVENTORY.json",
)


@dataclass
class SkinResult:
    slug: str
    ok: bool
    message: str = ""
    zip_path: str = ""
    entry: dict = field(default_factory=dict)


@dataclass
class SkinRun:
    candidate_commit: str
    authority_tag: str
    authority_release: str
    candidate_release: str
    results: list
    authority_drift: list
    fragment_path: str = ""


def _git(repo: str, *args: str) -> str:
    proc = subprocess.run(["git", "-C", repo, *args], capture_output=True, text=True)
    if proc.returncode != 0:
        raise RuntimeError(f"git {' '.join(args)} failed: {proc.stderr.strip() or proc.stdout.strip()}")
    return proc.stdout.strip()


def _export(repo: str, ref: str, dest: Path, paths: list[str]) -> None:
    """Write the committed bytes of `paths` at `ref` into `dest`, via git archive."""
    proc = subprocess.run(["git", "-C", repo, "archive", "--format=tar", ref, "--", *paths],
                          capture_output=True)
    if proc.returncode != 0:
        raise RuntimeError(f"git archive {ref} failed: {proc.stderr.decode('utf-8', 'replace').strip()}")
    with tarfile.open(fileobj=io.BytesIO(proc.stdout)) as tar:
        for member in tar.getmembers():
            name = member.name.replace("\\", "/")
            if name.startswith("/") or ".." in name.split("/"):
                raise RuntimeError(f"refusing an archive path outside the tree: {member.name}")
            if not (member.isfile() or member.isdir()):
                raise RuntimeError(f"refusing a linked or special archive entry: {member.name}")
        tar.extractall(dest)


#: Where a release's gate note lives, and the dev refs tried in order.
RELEASE_GATES_REF = "release-gates"
DEV_REFS = ("refs/remotes/Github/dev", "refs/remotes/origin/dev", "refs/heads/dev")


def verify_authority(repo: str, tag: str, dev_ref: Optional[str] = None,
                     notes_ref: str = RELEASE_GATES_REF) -> str:
    """Why `tag` may not serve as the authority, or '' if it may.

    PM room 15228/15236: PHP runs only from a tree that passes the release
    inspector's checks 3 and 5. Here, from the laptop's local clone (no
    network), that means: the name is a real TAG (not a branch or a bare
    commit); it is a version tag whose own core/constants.php declares that
    version, so the tag points at its release commit; that commit is on dev;
    and its release-gate note records passing approval for that commit.
    """
    _, problem = _check_authority(repo, tag, dev_ref, notes_ref)
    return problem


def _check_authority(repo: str, tag: str, dev_ref: Optional[str], notes_ref: str) -> tuple[str, str]:
    """Return the approved commit and an empty error, or an empty commit and a refusal."""
    tagged = subprocess.run(["git", "-C", repo, "rev-parse", "--verify", "--quiet", f"refs/tags/{tag}^{{commit}}"],
                            capture_output=True, text=True)
    if tagged.returncode != 0:
        return "", f"'{tag}' is not a tag in this clone"
    commit = tagged.stdout.strip()
    if not (tag.startswith("v") and tag.endswith("D")):
        return "", f"'{tag}' is not a development release tag (v<version>D)"
    constants = subprocess.run(["git", "-C", repo, "show", f"{commit}:core/constants.php"],
                               capture_output=True, text=True).stdout
    declared = re.search(r"define\(\s*'SNAPSMACK_VERSION_SHORT'\s*,\s*'([0-9][0-9A-Za-z.]*)'", constants)
    if not declared or "v" + declared.group(1) != tag:
        return "", (f"tag {tag} points at {commit[:12]}, whose core/constants.php declares "
                    f"{declared.group(1) if declared else 'no version'}: it is not that release's commit")
    dev = dev_ref
    if dev is None:
        for ref in DEV_REFS:
            if subprocess.run(["git", "-C", repo, "rev-parse", "--verify", "--quiet", ref],
                              capture_output=True).returncode == 0:
                dev = ref
                break
    if dev is None:
        return "", "no dev branch in this clone to check the release against"
    if subprocess.run(["git", "-C", repo, "merge-base", "--is-ancestor", commit, dev],
                      capture_output=True).returncode != 0:
        return "", f"tag {tag} ({commit[:12]}) is not on {dev}"
    note = subprocess.run(["git", "-C", repo, "notes", f"--ref={notes_ref}", "show", commit],
                          capture_output=True, text=True)
    if note.returncode != 0 or not note.stdout.strip():
        return "", f"tag {tag} ({commit[:12]}) has no release-gate note in refs/notes/{notes_ref}"
    try:
        gate = json.loads(note.stdout)
    except json.JSONDecodeError:
        return "", f"tag {tag} ({commit[:12]}) has a malformed release-gate note"
    if not isinstance(gate, dict):
        return "", "release-gate note must be an object"

    # A dev_gate record takes precedence when present. Older release notes
    # recorded the checked commit and cited the approver at the top level.
    modern = "dev_gate" in gate
    approval = gate["dev_gate"] if modern else gate
    if not isinstance(approval, dict):
        return "", "release-gate dev_gate must be an object"
    if approval.get("commit") != commit:
        return "", f"release-gate approval does not name the selected commit {commit}"
    if approval.get("security") != "pass" or approval.get("authority_review") != "approved":
        return "", "release-gate note must record passing security and approved authority review"
    if modern and (approval.get("code_review") != "pass" or approval.get("tests") != "pass"):
        return "", "release-gate dev_gate must record passing code review and tests"
    for field in ("reviewer", "review_reference") if modern else ("authority",):
        value = approval.get(field)
        if not isinstance(value, str) or not value.strip():
            return "", f"release-gate note must cite {field}"
    return commit, ""


def _run_gate(php: str, config: Path) -> dict:
    """Run the authority's PHP. The only place PHP is executed; tests spy on it.

    Only AUTHORITY code runs: ptp_skin_gate.php loads the authority tree's core
    and its sc-skins.php block. The candidate's skin files are read as text and
    token-scanned by the authority's policy, never included, and its
    core/constants.php is matched with a regular expression, never executed.
    """
    proc = subprocess.run([php, str(GATE), str(config)], capture_output=True, text=True)
    try:
        report = json.loads(proc.stdout)
    except json.JSONDecodeError:
        raise RuntimeError("the skin gate did not answer: "
                           + (proc.stdout + proc.stderr).strip()[:800]) from None
    if not report.get("ok"):
        raise RuntimeError("the skin gate refused to run: " + str(report.get("error")))
    return report


def default_authority_tag(repo: str, candidate: str) -> str:
    """The newest development release tag that is an ancestor of the candidate."""
    tags = _git(repo, "tag", "--merged", candidate, "--list", "v*D", "--sort=-v:refname")
    for tag in tags.splitlines():
        tag = tag.strip()
        if tag.startswith("v") and tag.endswith("D"):
            return tag
    raise RuntimeError("no development release tag is an ancestor of the candidate; name an authority tag")


def package_skins(*, repo: str, candidate: str, slugs: list[str], registry_path: str,
                  out_dir: str, secret_key: bytes, public_key: bytes,
                  authority_tag: Optional[str] = None,
                  releases_url: str = "https://snapsmack.ca/releases",
                  php: str = "php", log: Callable[[str], None] = lambda _m: None,
                  dev_ref: Optional[str] = None, notes_ref: str = RELEASE_GATES_REF) -> SkinRun:
    """Build, check and sign the named skins. Raises on a setup fault; a skin
    that fails a rule is a result with ok=False, never an exception."""
    commit = _git(repo, "rev-parse", f"{candidate}^{{commit}}")
    tag = authority_tag or default_authority_tag(repo, commit)
    authority_commit, problem = _check_authority(repo, tag, dev_ref, notes_ref)
    if problem:
        # BEFORE anything is exported or executed: an unverified authority
        # never gets to run its PHP.
        raise RuntimeError(f"the authority release is not verified, nothing was built: {problem}")
    ed = Ed25519Backend()
    probe = b"PTP skin key probe"
    if not ed.verify(probe, ed.sign(probe, secret_key), public_key):
        raise RuntimeError("the signing key does not match the public key given; nothing was built")

    out = Path(out_dir)
    (out / "skins").mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix="ptp-skins-") as tmp:
        authority = Path(tmp) / "authority"
        cand = Path(tmp) / "candidate"
        authority.mkdir()
        cand.mkdir()
        log(f"Authority (rules): {tag}. Candidate (skins): {commit}.")
        _export(repo, authority_commit, authority, ["core", "smack-central/sc-skins.php", "assets/ASSET-INVENTORY.json"])
        _export(repo, commit, cand, ["skins", "core/constants.php",
                                     "tests/fixtures/skin-version-content-baseline.json"])

        drift = []
        for rel in AUTHORITY_FILES:
            try:
                theirs = subprocess.run(["git", "-C", repo, "show", f"{commit}:{rel}"],
                                        capture_output=True).stdout
                ours = (authority / rel).read_bytes() if (authority / rel).is_file() else b""
                if theirs and theirs != ours:
                    drift.append(rel)
            except OSError:
                drift.append(rel)
        if drift:
            log("The candidate's own copies of these authority files differ from " + tag
                + " and were NOT used: " + ", ".join(drift))

        config = Path(tmp) / "gate.json"
        config.write_text(json.dumps({
            "authority": str(authority), "candidate": str(cand), "candidate_commit": commit,
            "registry": str(Path(registry_path).resolve()), "out_dir": str(out.resolve()),
            "releases_url": releases_url, "slugs": list(slugs),
        }), encoding="utf-8")
        report = _run_gate(php, config)

    results = []
    fragment = {}
    for row in report["results"]:
        slug = row.get("slug", "")
        if not row.get("ok"):
            results.append(SkinResult(slug, False, str(row.get("msg", ""))))
            log(f"BLOCK {slug}: {row.get('msg', '')}")
            continue
        zip_path = Path(row["zip_path"])
        data = zip_path.read_bytes()
        signature = ed.sign(data, secret_key)
        if not ed.verify(data, signature, public_key):
            zip_path.unlink(missing_ok=True)
            results.append(SkinResult(slug, False, "the signature did not verify; the ZIP was removed"))
            continue
        entry = dict(row["registry_entry"])
        if entry.get("signature") != UNSIGNED:
            zip_path.unlink(missing_ok=True)
            results.append(SkinResult(slug, False, "the gate's entry was not left unsigned; refusing it"))
            continue
        entry["signature"] = signature.hex()
        if int(entry.get("download_size", -1)) != len(data):
            zip_path.unlink(missing_ok=True)
            results.append(SkinResult(slug, False, "the ZIP size does not match its registry entry"))
            continue
        fragment[slug] = entry
        results.append(SkinResult(slug, True, "", str(zip_path), entry))
        log(f"PACK  {slug} {entry.get('version')}"
            + (f" epoch {entry['version_epoch']}" if entry.get("version_epoch") else "")
            + f" ({len(data)} bytes, signed)")

    fragment_path = ""
    if fragment:
        fragment_path = str(out / "registry-fragment.json")
        Path(fragment_path).write_text(json.dumps({
            "schema_version": 1,
            "source_commit": commit,
            "authority_tag": tag,
            "authority_release": report.get("authority_release", ""),
            "skins": fragment,
        }, indent=4, ensure_ascii=False) + "\n", encoding="utf-8")
    return SkinRun(commit, tag, report.get("authority_release", ""), report.get("candidate_release", ""),
                   results, drift, fragment_path)


# ===== SNAPSMACK EOF =====
