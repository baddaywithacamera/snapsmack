"""SS-1088: isolated FLKR FCKR saves never erase an unreadable stored key."""
# SNAPSMACK_EOF_HEADER: retain the canonical EOF marker as the final line.
import configparser
import importlib.util
from pathlib import Path
import pytest

@pytest.fixture
def isolated(tmp_path, monkeypatch):
    monkeypatch.setenv('SNAPSMACK_HOME', str(tmp_path))
    spec = importlib.util.spec_from_file_location('flkr_survival_config', Path(__file__).parents[1] / 'config.py')
    cfg = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(cfg)
    path = tmp_path / 'flkrfckr.ini'
    monkeypatch.setattr(cfg, '_config_path', lambda: str(path))
    monkeypatch.setattr(cfg, 'snap_connections', None)
    monkeypatch.setattr(cfg, '_VAULT_OK', False)
    raw = configparser.ConfigParser()
    raw['site'] = {'url': 'https://example.test', 'api_key': 'enc1:unreadable-test-token'}
    with path.open('w') as stream:
        raw.write(stream)
    return cfg, path

def stored(path):
    parser = configparser.ConfigParser()
    parser.read(path)
    return parser.get('site', 'api_key')

@pytest.mark.parametrize('roundtrip', [True, False])
def test_unreachable_vault_unrelated_save_preserves_sealed_key(isolated, roundtrip):
    cfg, path = isolated
    before = stored(path)
    values = cfg.load() if roundtrip else {}
    if roundtrip:
        assert values['api_key'] == '' and values['api_key_unreadable'] is True
    values['throttle_delay'] = 2
    cfg.save(values)
    assert stored(path) == before

def test_explicit_forget_remains_possible(isolated):
    cfg, path = isolated
    cfg.save({}, clear_api_key=True)
    assert stored(path) == ''
    assert cfg.load()['api_key_unreadable'] is False

def test_sealing_failure_leaves_entire_file_unchanged(isolated, monkeypatch):
    cfg, path = isolated
    before = path.read_bytes()
    def refuse(value):
        raise RuntimeError('test vault unavailable')
    monkeypatch.setattr(cfg, '_encode_pw', refuse)
    with pytest.raises(RuntimeError):
        cfg.save({'api_key': 'replacement-test-key'})
    assert path.read_bytes() == before
def test_real_locked_vault_unrelated_save_keeps_the_sealed_key(tmp_path, monkeypatch):
    """SS-1088 as Codex 13217 reproduced it on 1015D: the REAL shared vault,
    encryption on, then locked; load, change the throttle, save."""
    import sys
    shared = str(Path(__file__).parents[2] / '_shared')
    if shared not in sys.path:
        sys.path.insert(0, shared)
    monkeypatch.setenv('SNAPSMACK_HOME', str(tmp_path))
    spec = importlib.util.spec_from_file_location('flkr_locked_config', Path(__file__).parents[1] / 'config.py')
    cfg = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(cfg)
    if not cfg._VAULT_OK:
        pytest.skip('cryptography is not installed in this interpreter')
    import snap_vault
    monkeypatch.setattr(snap_vault, 'keychain_available', lambda: False)
    (tmp_path / 'vault').mkdir()
    snap_vault.init('FlkrFckrSurvivalTest', str(tmp_path / 'vault'))
    monkeypatch.setattr(cfg, 'snap_connections', None)
    monkeypatch.setattr(cfg, 'init_vault', lambda: None)
    path = tmp_path / 'flkrfckr.ini'
    monkeypatch.setattr(cfg, '_config_path', lambda: str(path))
    cfg.save({'site_url': 'https://example.test', 'api_key': 'demo-import-key'})
    cfg.enable_encryption('test-only passphrase')
    assert cfg.is_key_sealed() and cfg.load()['api_key'] == 'demo-import-key'
    before = stored(path)
    snap_vault.lock()
    values = cfg.load()
    assert values['api_key'] == '' and values['secrets_unreadable'] == ['api_key']
    values['throttle_delay'] = 2
    cfg.save(values)
    assert stored(path) == before, 'the sealed key was overwritten by an unrelated save'
    assert snap_vault.unlock('test-only passphrase')
    assert cfg.load()['api_key'] == 'demo-import-key'
    assert cfg.load()['throttle_delay'] == 2

# ===== SNAPSMACK EOF =====
