"""SNAP HQ pending-build tests using disposable executables and receipts.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import hashlib
import json
import os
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


# ── SS-1419: optional "dirty" mark (PM ruling, room 20908) ───────────────────
# The receipt exactly as record_installed wrote it before the flag existed
# (fe0a10858): json.dump with default separators, these five keys, this order.
# prepare() leaves no _internal folder, so runtime_sha256 is null.
def _old_receipt_text(target):
    digest = hashlib.sha256(target.read_bytes()).hexdigest()
    return ('{"tool": "sybu", "version": "0.7.79", "commit": "' + COMMIT + '", '
            '"sha256": "' + digest + '", "runtime_sha256": null}')


def _receipt_path(builds):
    return builds.state_dir / 'sybu' / 'installed.json'


def test_record_without_dirty_writes_the_receipt_byte_for_byte_as_before(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT)
    assert _receipt_path(builds).read_bytes() == _old_receipt_text(target).encode('utf-8')
    builds.record_installed('sybu', '0.7.79', COMMIT, dirty=False)
    assert _receipt_path(builds).read_bytes() == _old_receipt_text(target).encode('utf-8')
    assert 'dirty' not in builds.installed('sybu')


def test_record_with_dirty_marks_the_receipt_and_changes_nothing_else(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT, dirty=True)
    stored = json.loads(_receipt_path(builds).read_text(encoding='utf-8'))
    old = json.loads(_old_receipt_text(target))
    assert stored == {**old, 'dirty': True}
    assert builds.installed('sybu') == {**old, 'dirty': True}


def test_an_old_receipt_without_dirty_still_reads(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    path = _receipt_path(builds)
    path.parent.mkdir(parents=True)
    path.write_text(_old_receipt_text(target), encoding='utf-8')
    assert builds.installed('sybu') == json.loads(_old_receipt_text(target))


@pytest.mark.parametrize('value', ['true', 'yes', 1, 0, None, [], {}])
def test_a_dirty_value_that_is_not_a_bool_is_refused(tmp_path, value):
    builds, target, _candidate, _digest = prepare(tmp_path)
    path = _receipt_path(builds)
    path.parent.mkdir(parents=True)
    path.write_text(json.dumps({**json.loads(_old_receipt_text(target)), 'dirty': value}),
                    encoding='utf-8')
    with pytest.raises(ValueError, match='Invalid installed build record'):
        builds.installed('sybu')


def test_dirty_false_is_a_valid_bool(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    path = _receipt_path(builds)
    path.parent.mkdir(parents=True)
    path.write_text(json.dumps({**json.loads(_old_receipt_text(target)), 'dirty': False}),
                    encoding='utf-8')
    assert builds.installed('sybu')['dirty'] is False


def test_dirty_does_not_change_the_same_version_rule(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT, dirty=True)
    # Same version, same executable: re-recording is allowed, clean or dirty.
    builds.record_installed('sybu', '0.7.79', COMMIT)
    builds.record_installed('sybu', '0.7.79', COMMIT, dirty=True)
    target.write_bytes(b'rebuilt without bumping version')
    for dirty in (True, False):
        with pytest.raises(ValueError, match='bump the version first'):
            builds.record_installed('sybu', '0.7.79', COMMIT, dirty=dirty)
    assert json.loads(_receipt_path(builds).read_text(encoding='utf-8'))['dirty'] is True


def test_snap_hq_tool_list_shows_the_same_line_for_clean_and_dirty(tmp_path, monkeypatch):
    """qt_main.ToolCard._refresh_build is the only screen that reads installed.json."""
    pytest.importorskip('PySide6')
    os.environ.setdefault('QT_QPA_PLATFORM', 'offscreen')
    shared = str(Path(__file__).resolve().parents[2] / '_shared')
    if shared not in sys.path:
        sys.path.insert(0, shared)
    import main as core
    import qt_main
    from PySide6.QtWidgets import QApplication

    app = QApplication.instance() or QApplication([])
    builds, target, _candidate, _digest = prepare(tmp_path)
    monkeypatch.setattr(core, '_pending_builds', lambda: builds)
    monkeypatch.setattr(core, '_tool_slot', lambda path: 'sybu' if path else None)
    monkeypatch.setattr(core, '_find_exe', lambda paths: str(target))

    def line():
        card = qt_main.ToolCard('SMACK YOUR BATCH UP', 'batch poster', [str(target)])
        try:
            return card.sub.text()
        finally:
            card.deleteLater()

    builds.record_installed('sybu', '0.7.79', COMMIT)
    clean = line()
    builds.record_installed('sybu', '0.7.79', COMMIT, dirty=True)
    assert line() == clean == f'batch poster · 0.7.79 · {COMMIT[:8]}'
    assert app is not None


# ── SS-1419: --replace-same-version, opt-in for SUYB's build.bat only ────────
# Codex's review case: a clean receipt exists, the same version is rebuilt into
# a different executable. Without the opt-in the write is refused, the old
# receipt stays, and installed() returns None because the SHA no longer matches.
def test_same_version_new_exe_is_refused_without_the_opt_in_exactly_as_before(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT)
    before = _receipt_path(builds).read_bytes()
    target.write_bytes(b'rebuilt, same version')
    for kwargs in ({}, {'replace_same_version': False}):
        with pytest.raises(ValueError) as refused:
            builds.record_installed('sybu', '0.7.79', '2' * 40, dirty=True, **kwargs)
        assert str(refused.value) == (
            'sybu 0.7.79 is already recorded with a different executable SHA-256; bump the version first.')
    assert _receipt_path(builds).read_bytes() == before
    assert builds.installed('sybu') is None


def test_same_version_new_exe_replaces_the_receipt_with_the_opt_in(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT)
    target.write_bytes(b'rebuilt, same version')
    new_sha = hashlib.sha256(b'rebuilt, same version').hexdigest()
    builds.record_installed('sybu', '0.7.79', '2' * 40, dirty=True, replace_same_version=True)
    expected = {'tool': 'sybu', 'version': '0.7.79', 'commit': '2' * 40, 'sha256': new_sha,
                'runtime_sha256': None, 'dirty': True}
    assert json.loads(_receipt_path(builds).read_text(encoding='utf-8')) == expected
    assert builds.installed('sybu') == expected


def test_opt_in_still_checks_the_supplied_sha_and_commit(tmp_path):
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.79', COMMIT)
    target.write_bytes(b'rebuilt, same version')
    with pytest.raises(ValueError, match='does not match the supplied SHA-256'):
        builds.record_installed('sybu', '0.7.79', COMMIT, sha256='0' * 64, replace_same_version=True)
    with pytest.raises(ValueError, match='full 40-char git commit SHA'):
        builds.record_installed('sybu', '0.7.79', COMMIT + '-dirty', replace_same_version=True)
    assert builds.installed('sybu') is None


@pytest.mark.parametrize('replace', [False, True])
def test_an_older_version_over_a_newer_receipt_is_recorded_with_or_without_the_opt_in(tmp_path, replace):
    """The record only ever compared the SAME version, so a downgrade was never refused."""
    builds, target, _candidate, _digest = prepare(tmp_path)
    builds.record_installed('sybu', '0.7.80', COMMIT)
    target.write_bytes(b'older build')
    builds.record_installed('sybu', '0.7.79', '2' * 40, dirty=True, replace_same_version=replace)
    got = builds.installed('sybu')
    assert (got['version'], got['commit'], got['sha256'], got['dirty']) == (
        '0.7.79', '2' * 40, hashlib.sha256(b'older build').hexdigest(), True)


# ===== SNAPSMACK EOF =====
