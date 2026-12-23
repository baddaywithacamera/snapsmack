"""SS-2094: KEYS PLEASE suggests word-word-NN from the same words as the hub."""

import os
import pathlib
import re
import sys

sys.path.insert(0, os.path.abspath(os.path.join(os.path.dirname(__file__), "..")))

from keysplease_core.fleet_login import SUGGESTION_WORDS, generate_fleet_login_slug

REPO = pathlib.Path(__file__).resolve().parents[3]


def _php_words():
    src = (REPO / "core" / "login-address.php").read_text(encoding="utf-8")
    body = re.search(r"function snapsmack_login_suggestion_words\(\): array\s*\{\s*return \[(.*?)\];", src, re.S)
    assert body, "snapsmack_login_suggestion_words() not found in core/login-address.php"
    return re.findall(r"'([a-z]+)'", body.group(1))


def test_same_words_as_the_hub_in_the_same_order():
    assert list(SUGGESTION_WORDS) == _php_words()
    assert len(SUGGESTION_WORDS) >= 200


def test_suggestions_are_two_different_words_and_two_digits():
    shape = re.compile(r"^[a-z]{3,6}-[a-z]{3,6}-[0-9]{2}$")
    seen = set()
    for _ in range(2000):
        slug = generate_fleet_login_slug()
        first, second, _digits = slug.split("-")
        assert shape.match(slug), slug
        assert first in SUGGESTION_WORDS and second in SUGGESTION_WORDS and first != second, slug
        # The hub's shape rule: 6 to 64 characters, single hyphens inside.
        assert re.match(r"^[a-z0-9](?:[a-z0-9]|-(?!-)){4,62}[a-z0-9]$", slug), slug
        seen.add(slug)
    assert len(seen) >= 1900


# ===== SNAPSMACK EOF =====
