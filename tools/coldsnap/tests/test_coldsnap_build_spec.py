"""COLD SNAP frozen-build boundary checks.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
"""

import ast
from pathlib import Path

import pytest

from parity_capture import check_private_self_check_home


def test_production_bundle_excludes_unittest_so_real_home_is_not_refused():
    spec = Path(__file__).resolve().parents[1] / "coldsnap-qt.spec"
    tree = ast.parse(spec.read_text(encoding="utf-8"))
    analysis = next(
        node for node in ast.walk(tree)
        if isinstance(node, ast.Call) and getattr(node.func, "id", "") == "Analysis"
    )
    excludes = next(
        keyword.value for keyword in analysis.keywords if keyword.arg == "excludes"
    )
    values = ast.literal_eval(excludes)
    assert "unittest" in values


def test_self_check_requires_an_explicit_private_home(monkeypatch, tmp_path):
    output = tmp_path / "proof"
    monkeypatch.delenv("SNAPSMACK_HOME", raising=False)
    with pytest.raises(ValueError, match="explicit private"):
        check_private_self_check_home(str(output))

    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "other-profile"))
    with pytest.raises(ValueError, match="home subfolder"):
        check_private_self_check_home(str(output))

    monkeypatch.setenv("SNAPSMACK_HOME", str(output / "home"))
    check_private_self_check_home(str(output))
    assert not output.exists()

    output.mkdir()
    (output / "parity.json").write_text("{}", encoding="utf-8")
    with pytest.raises(ValueError, match="must be empty"):
        check_private_self_check_home(str(output))


# ===== SNAPSMACK EOF =====
