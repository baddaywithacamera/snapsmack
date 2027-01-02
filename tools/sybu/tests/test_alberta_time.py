# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""The Alberta time beside a scheduled post is right in winter and summer (SS-1973)."""

import os
import sys

import pytest

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
if TOOL not in sys.path:
    sys.path.insert(0, TOOL)

from PySide6.QtCore import QDate, QDateTime, QTime, QTimeZone

import sybu_qt


@pytest.mark.parametrize('month,day,hour,minute,expected', [
    (1, 15, 5, 25, '14 23:25'), (7, 15, 5, 25, '14 23:25'), (11, 2, 18, 0, '2 12:00')])
def test_alberta_is_six_hours_behind_utc_all_year(month, day, hour, minute, expected):
    moment = QDateTime(QDate(2027, month, day), QTime(hour, minute), QTimeZone.utc())
    text = sybu_qt._alberta(moment)
    assert text.split()[1] + ' ' + text.split()[3] == expected, text
# ===== SNAPSMACK EOF =====
