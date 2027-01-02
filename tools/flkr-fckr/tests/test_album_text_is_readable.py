"""SS-1606. An album's description is shown as plain text on the site, so the
web page codes in Flickr's export are taken out when it is read.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import json
import os
import sys

import pytest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import flickr_parser                                 # noqa: E402


def album(tmp_path, **fields):
    (tmp_path / "albums.json").write_text(json.dumps(
        {"albums": [{"id": "7", "title": "Rust", "photos": [], **fields}]}), encoding="utf-8")
    result = flickr_parser.parse(str(tmp_path))
    assert not [e for e in result.errors if "albums.json" in e]
    return result.albums[0]


@pytest.mark.parametrize("written, read", [
    ("Bob &quot;Red&quot; Smith &amp; sons", 'Bob "Red" Smith & sons'),
    ('More at <a href="https://example.test/?a=1&amp;b=2">my page</a>.', "More at my page."),
    ("Shot at 1/60, & it's \"fine\"", "Shot at 1/60, & it's \"fine\""),
    ("", ""),
    (None, ""),
])
def test_the_description_is_words(tmp_path, written, read):
    assert album(tmp_path, description=written).description == read


def test_the_name_is_left_as_it_was_written(tmp_path):
    """A repeat import finds the album by name: a changed one makes a second."""
    assert album(tmp_path, title="Cars &amp; Trucks").title == "Cars &amp; Trucks"


# ===== SNAPSMACK EOF =====
