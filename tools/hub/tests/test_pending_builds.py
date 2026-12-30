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

def _trust_module_with_fakes(tmp_path, monkeypatch, refuse=None):
    """trust-installed-exe.py with SNAP HQ's paths, the pin and the record
    replaced, so nothing under C:\\snapsmack is read or written."""
    import importlib.util
    import types
    calls = {}
    hub = types.ModuleType('main')
    hub._R = str(tmp_path)
    hub._tool_slot = lambda exe: 'suyb'
    hub._read_pe_version = lambda exe: ''
    hub._tool_launch_paths = lambda: {'suyb': str(tmp_path / 'suyb.exe')}
    hub._pending_builds = lambda: types.SimpleNamespace(state_dir=tmp_path / 'state')
    monkeypatch.setitem(sys.modules, 'main', hub)

    class FakeBuilds:
        def __init__(self, state_dir, targets):
            pass

        def record_installed(self, slot, version, commit, sha256=None, dirty=False,
                             replace_same_version=False):
            calls['record'] = (slot, version, commit, sha256, dirty, replace_same_version)
            if refuse:
                raise ValueError(refuse)
            return tmp_path / 'state' / slot / 'installed.json'

    fake_pb = types.ModuleType('pending_builds')
    fake_pb.PendingBuilds = FakeBuilds
    monkeypatch.setitem(sys.modules, 'pending_builds', fake_pb)
    spec = importlib.util.spec_from_file_location(
        'trust_installed_exe_fakes', Path(__file__).resolve().parents[1] / 'trust-installed-exe.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    monkeypatch.setattr(module, 'trust', lambda exe: calls.setdefault('pinned', 'd' * 64))
    exe = tmp_path / 'suyb.exe'
    exe.write_bytes(b'x')
    return module, exe, calls


def test_trust_passes_dirty_and_replace_to_the_record(tmp_path, monkeypatch, capsys):
    module, exe, calls = _trust_module_with_fakes(tmp_path, monkeypatch)
    module.main([str(exe), '--version', '0.7.61', '--commit', COMMIT,
                 '--dirty', '--replace-same-version'])
    assert calls['record'] == ('suyb', '0.7.61', COMMIT, 'd' * 64, True, True)
    assert capsys.readouterr().out.splitlines()[0] == 'd' * 64


def test_trust_without_the_flags_records_exactly_as_before(tmp_path, monkeypatch):
    module, exe, calls = _trust_module_with_fakes(tmp_path, monkeypatch)
    module.main([str(exe), '--version', '0.7.61', '--commit', COMMIT])
    assert calls['record'] == ('suyb', '0.7.61', COMMIT, 'd' * 64, False, False)


def test_a_refused_record_after_the_pin_exits_3_and_still_prints_the_digest(
        tmp_path, monkeypatch, capsys):
    module, exe, calls = _trust_module_with_fakes(tmp_path, monkeypatch, refuse='same version')
    with pytest.raises(SystemExit) as stopped:
        module.main([str(exe), '--version', '0.7.61', '--commit', COMMIT])
    assert stopped.value.code == 3
    assert calls['pinned'] == 'd' * 64
    out = capsys.readouterr()
    assert out.out.splitlines()[0] == 'd' * 64
    assert 'trusted, but the build record was not written: same version' in out.err


def test_a_failure_before_the_pin_still_exits_1_and_prints_no_digest(tmp_path, monkeypatch, capsys):
    module, exe, calls = _trust_module_with_fakes(tmp_path, monkeypatch)
    monkeypatch.setattr(module, 'trust', lambda exe: (_ for _ in ()).throw(OSError('locked')))
    with pytest.raises(SystemExit) as stopped:
        module.main([str(exe), '--version', '0.7.61', '--commit', COMMIT])
    assert stopped.value.code == 1
    assert 'record' not in calls and capsys.readouterr().out == ''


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
