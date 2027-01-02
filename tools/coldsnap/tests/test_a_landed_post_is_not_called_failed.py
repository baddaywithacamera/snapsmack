# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""A post the site took is reported as sent, so nobody sends it twice."""

import os
import re
import sys
from types import SimpleNamespace

import pytest

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
if TOOL not in sys.path:
    sys.path.insert(0, TOOL)

import sumna_post

# One row exactly as smack-audit.php?action=list answers.
ROWS = [{'snap_id': 41, 'img_title': 'Grain Elevator', 'img_file': 'img_uploads/a.jpg', 'img_date': '2026-12-15 10:00:00',
         'download_url': '', 'allow_download': 0}]


def conn(rows, status=200):
    answer = SimpleNamespace(status_code=status, json=lambda: {'ok': True, 'posts': rows})
    return SimpleNamespace(base_url='https://one.test', session=SimpleNamespace(get=lambda *a, **k: answer))


def solo(rows, title, sent, status=200):
    return sumna_post.SoloPoster(conn(rows, status)).verify(SimpleNamespace(title=title, remote_post_id=sent))


def test_the_row_is_what_the_site_really_sends():
    page = open(os.path.join(TOOL, '..', '..', 'smack-audit.php'), encoding='utf-8').read()
    listed = page[page.index("case 'list'"):][:900]
    for name in ('snap_id', 'img_title'):
        assert re.search(r'\b%s\b' % name, listed), name


@pytest.mark.parametrize('title,sent,there', [
    ('Grain Elevator', 41, True), ('', 41, True), ('Renamed by the site', 41, True), ('Grain Elevator', 99, False),
    ('grain elevator ', None, True), ('Something else', None, False), ('', None, True)])
def test_solo(title, sent, there):
    assert solo(ROWS, title, sent) is there


@pytest.mark.parametrize('sent', [99, None])
def test_a_photo_sent_as_a_draft_is_not_called_failed(sent):
    """SS-2004: the list holds published photos only, so a draft is never on it."""
    poster = sumna_post.SoloPoster(conn(ROWS))
    sent_as = lambda status: SimpleNamespace(title='Not on the list', remote_post_id=sent, img_status=status)
    assert poster.verify(sent_as('draft')) is True
    assert poster.verify(sent_as('published')) is False


def test_no_list_means_the_sites_own_success_stands():
    assert solo([], 'x', 5, status=403) is True


def test_a_list_of_photographs_cannot_fail_a_gram():
    assert sumna_post._verify_by_post_id(conn(ROWS), 7) is None
    assert sumna_post._verify_by_post_id(conn([{'id': 7}]), 7) is True
    assert sumna_post._verify_by_post_id(conn([{'id': 8}]), 7) is False
# ===== SNAPSMACK EOF =====
