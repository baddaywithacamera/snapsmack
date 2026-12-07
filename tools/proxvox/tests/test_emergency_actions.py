"""Verify owner-pinned recovery actions without running privileged commands.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from hashlib import sha256
import json
from pathlib import Path
import sys
from unittest.mock import Mock

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "server"))
import proxvox_emergency_actions as actions


@pytest.fixture
def installed(tmp_path, monkeypatch):
    folder = tmp_path / "recovery"
    folder.mkdir()
    action = folder / "service-status"
    action.write_bytes(b"fixture owner action")
    registry = tmp_path / "registry.json"
    registry.write_text(json.dumps({"service-status": {
        "sha256": sha256(action.read_bytes()).hexdigest(), "timeout_seconds": 15,
    }}), encoding="utf-8")
    monkeypatch.setattr(actions, "ACTION_DIR", folder)
    monkeypatch.setattr(actions, "ACTION_REGISTRY", registry)
    monkeypatch.setattr(actions, "_check_owner_path", Mock())
    return action


def test_runner_uses_exact_file_and_rechecks_authority_before_invoking(installed, monkeypatch):
    action = actions.read_action("service-status")
    events = []

    def execute(argv, **kwargs):
        assert events == ["rechecked"]
        assert argv == [str(installed)]
        assert kwargs["timeout"] == 15
        assert "shell" not in kwargs
        return Mock(returncode=0)

    monkeypatch.setattr(actions.subprocess, "run", execute)
    assert actions.run_authorized_action(action, lambda: events.append("rechecked")) == 0


def test_unknown_or_changed_action_is_refused(installed, monkeypatch):
    for name in ("../service-status", "missing"):
        with pytest.raises(actions.EmergencyRefused):
            actions.read_action(name)
    action = actions.read_action("service-status")
    installed.write_bytes(b"different contents")
    process = Mock()
    monkeypatch.setattr(actions.subprocess, "run", process)
    with pytest.raises(actions.EmergencyRefused, match="owner-pinned"):
        actions.run_authorized_action(action, Mock())
    process.assert_not_called()

# ===== SNAPSMACK EOF =====
