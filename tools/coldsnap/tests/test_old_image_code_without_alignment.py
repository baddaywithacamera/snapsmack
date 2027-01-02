# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""An old picture code with the alignment "none" opens as a picture (SS-1971)."""

import os
import sys

import pytest

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
if TOOL not in sys.path:
    sys.path.insert(0, TOOL)

from coldsnap_qt import biggie


@pytest.mark.parametrize('code', ['[img:g5|full|none]', '[img:5|none]', '[img:g5|wall|none|60|decorative]'])
def test_it_is_a_centred_picture_and_saves_as_it_was(code):
    body = 'Before.\n\n' + code + '\n\nAfter.'
    blocks = biggie.parse_body(body)
    assert [b['type'] for b in blocks] == ['para', 'image', 'para'], blocks
    assert blocks[1]['align'] == 'center'
    assert biggie.serialize_blocks(blocks) == body


def test_its_width_can_be_changed_without_touching_the_rest():
    assert biggie.resize_image_shortcode('[img:g5|full|none]', 50) == '[img:g5|full|none|50]'
# ===== SNAPSMACK EOF =====
