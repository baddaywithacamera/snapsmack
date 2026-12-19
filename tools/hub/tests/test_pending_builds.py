"""SNAP HQ pending-build tests using disposable executables and receipts.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import hashlib
from pathlib import Path
import sys

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from pending_builds import PendingBuilds


COMMIT = '1' * 40


def prepare(tmp_path):
    shared = tmp_path / 'shared'
    target = shared / 'sybu' / 'sybu.exe'
    target.parent.mkdir(parents=True)
    target.write_bytes(b'previous build')
    candidate = tmp_path / 'reviewed.exe'
    candidate.write_bytes(b'reviewed build')
    digest = hashlib.sha256(candidate.read_bytes()).hexdigest()
    builds = PendingBuilds(tmp_path / 'protected', {
        'sybu': target,
        'suyb': shared / 'suyb' / 'suyb.exe',
    })
    return builds, target, candidate, digest


def test_stage_leaves_launch_file_untouched_and_apply_records_version(tmp_path):
    builds, target, candidate, digest = prepare(tmp_path)
    builds.stage('sybu', candidate, '0.7.79', COMMIT, digest)
    assert target.read_bytes() == b'previous build'
    assert builds.pending('suyb') is None
    assert builds.apply('sybu') == {'tool': 'sybu', 'version': '0.7.79', 'commit': COMMIT, 'sha256': digest}
    assert target.read_bytes() == candidate.read_bytes()
    assert builds.pending('sybu') is None
    assert builds.installed('sybu')['commit'] == COMMIT
    assert builds.apply('sybu') is None


def test_modified_pending_payload_never_replaces_live_executable(tmp_path):
    builds, target, candidate, digest = prepare(tmp_path)
    payload = builds.stage('sybu', candidate, '0.7.79', COMMIT, digest)
    payload.write_bytes(b'unreviewed build')
    with pytest.raises(ValueError, match='reviewed hash'):
        builds.apply('sybu')
    assert target.read_bytes() == b'previous build'
    assert builds.pending('sybu')['sha256'] == digest


def test_busy_file_holds_pending_until_the_next_launch(tmp_path, monkeypatch):
    import pending_builds

    builds, target, candidate, digest = prepare(tmp_path)
    builds.stage('sybu', candidate, '0.7.79', COMMIT, digest)
    replace = pending_builds.os.replace

    def busy(source, destination):
        if destination == target:
            raise PermissionError('open Windows executable')
        return replace(source, destination)

    with monkeypatch.context() as patch:
        patch.setattr(pending_builds.os, 'replace', busy)
        with pytest.raises(ValueError, match='still staged'):
            builds.apply('sybu')
    assert target.read_bytes() == b'previous build'
    assert builds.apply('sybu')['version'] == '0.7.79'
    target.write_bytes(b'changed elsewhere')
    assert builds.installed('sybu') is None


def test_staging_refuses_unreviewed_digest_and_runtime_bundle(tmp_path):
    builds, target, candidate, digest = prepare(tmp_path)
    with pytest.raises(ValueError, match='reviewed value'):
        builds.stage('sybu', candidate, '0.7.79', COMMIT, '0' * 64)
    assert builds.pending('sybu') is None
    (target.parent / '_internal').mkdir()
    with pytest.raises(ValueError, match='complete runtime bundle'):
        builds.stage('sybu', candidate, '0.7.79', COMMIT, digest)

def test_matching_runtime_bundle_can_be_reused_until_it_changes(tmp_path):
    builds, target, candidate, digest = prepare(tmp_path)
    for executable in (target, candidate):
        runtime = executable.parent / '_internal'
        runtime.mkdir()
        (runtime / 'library.dll').write_bytes(b'reviewed dependency')
    builds.stage('sybu', candidate, '0.7.79', COMMIT, digest)
    library = target.parent / '_internal' / 'library.dll'
    library.write_bytes(b'different dependency')
    with pytest.raises(ValueError, match='complete runtime bundle'):
        builds.apply('sybu')
    assert target.read_bytes() == b'previous build'
    library.write_bytes(b'reviewed dependency')
    assert builds.apply('sybu')['version'] == '0.7.79'
    assert library.read_bytes() == b'reviewed dependency'


def test_record_installed_writes_valid_receipt(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    assert builds.installed('sybu') is None
    builds.record_installed('sybu', '0.7.79', COMMIT)
    rec = builds.installed('sybu')
    assert rec is not None
    assert rec['version'] == '0.7.79'
    assert rec['commit'] == COMMIT


def test_record_installed_refuses_same_version_with_different_sha(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT)
    target.write_bytes(b'rebuilt without bumping version')
    with pytest.raises(ValueError, match='bump the version first'):
        builds.record_installed('sybu', '0.7.79', COMMIT)


# ── SS-1891: known-build catalog and fingerprint identification ─────────────

def test_catalog_seeds_from_existing_receipts_and_learns_each_record(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT)
    first = hashlib.sha256(target.read_bytes()).hexdigest()
    assert [(b['tool'], b['version'], b['sha256']) for b in builds.catalog()] == [('sybu', '0.7.79', first)]
    # A fresh PendingBuilds over a state folder with receipts but no catalog seeds itself.
    (tmp_path / 'protected' / 'catalog.json').unlink()
    reopened = PendingBuilds(tmp_path / 'protected', builds.targets)
    assert [b['sha256'] for b in reopened.catalog()] == [first]


def test_identify_names_a_build_whose_record_was_overwritten(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT)
    assert builds.identify('sybu')[0] == 'recorded'
    old_bytes = target.read_bytes()
    target.write_bytes(b'the next build')
    builds.record_installed('sybu', '0.7.80', '2' * 40)
    target.write_bytes(old_bytes)          # rolled back by hand; installed.json still says 0.7.80
    state, record = builds.identify('sybu')
    assert state == 'matched'
    assert (record['version'], record['commit']) == ('0.7.79', COMMIT)


def test_identify_reports_an_unknown_build_without_inventing_a_commit(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT)
    target.write_bytes(b'built and installed with the record step skipped')
    state, record = builds.identify('sybu')
    assert state == 'unknown'
    assert set(record) == {'sha256'}
    assert builds.identify('suyb') == ('missing', None)


def test_catalog_ignores_malformed_entries(tmp_path):
    builds, _target, _candidate, _digest = prepare(tmp_path)
    (tmp_path / 'protected').mkdir(exist_ok=True)
    (tmp_path / 'protected' / 'catalog.json').write_text(
        '{"builds": [{"tool": "sybu", "version": "0.7.1", "commit": "short", "sha256": "x"}]}', encoding='utf-8')
    assert builds.catalog() == []


def test_trust_installed_exe_refuses_without_version_and_commit(tmp_path):
    import importlib.util
    spec = importlib.util.spec_from_file_location(
        'trust_installed_exe', Path(__file__).resolve().parents[1] / 'trust-installed-exe.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    exe = tmp_path / 'tool.exe'
    exe.write_bytes(b'x')
    for argv in ([str(exe)], [str(exe), '--version', '0.1.0'], [str(exe), '--commit', COMMIT]):
        with pytest.raises(SystemExit) as stopped:
            module.main(argv)
        assert stopped.value.code == 2


# ===== SNAPSMACK EOF =====
