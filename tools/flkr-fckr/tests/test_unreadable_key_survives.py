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
# ===== SNAPSMACK EOF =====
