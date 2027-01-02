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


@pytest.mark.parametrize('year,month,day,hour,minute,expected', [
    (2027, 1, 15, 5, 25, '14 23:25'), (2027, 7, 15, 5, 25, '14 23:25'), (2027, 11, 2, 18, 0, '2 12:00'),
    # The last change to summer time was March 2026; winter before that was UTC-7.
    (2026, 1, 15, 5, 25, '14 22:25'), (2026, 7, 15, 5, 25, '14 23:25'), (2025, 12, 1, 18, 0, '1 11:00'),
    (2026, 10, 31, 23, 59, '31 17:59'), (2026, 11, 1, 7, 59, '1 01:59'), (2026, 11, 1, 8, 0, '1 02:00'),
    (2026, 11, 1, 9, 0, '1 03:00')])
def test_alberta_time(year, month, day, hour, minute, expected):
    moment = QDateTime(QDate(year, month, day), QTime(hour, minute), QTimeZone.utc())
    text = sybu_qt._alberta(moment)
    assert text.split()[1] + ' ' + text.split()[3] == expected, text
# ===== SNAPSMACK EOF =====
