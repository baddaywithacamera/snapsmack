"""SYBU scheduling (PM 16191): start + gap gives each selected post its slot,
hand-set rows keep theirs without moving the rest, and the slot reaches the
site in the field each site mode reads (img_date for SOLO, post_date for GRAM).

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
import datetime as dt
import os
import sys
from pathlib import Path
from types import SimpleNamespace

import pytest

os.environ.setdefault('QT_QPA_PLATFORM', 'offscreen')
TOOL = Path(__file__).resolve().parents[1]
for p in (TOOL, TOOL.parent / '_shared'):
    sys.path.insert(0, str(p))

import poster
import schedule_plan
import sybu_core
from manifest_parser import ManifestEntry
from PIL import Image

START = dt.datetime(2026, 12, 20, 9, 0)


def test_plan_spaces_selected_rows_and_skips_unselected():
    rows = [(True, ''), (False, ''), (True, ''), (True, '')]
    assert schedule_plan.plan(rows, START, 3 * 3600) == [
        '2026-12-20 09:00:00', '', '2026-12-20 12:00:00', '2026-12-20 15:00:00']


def test_hand_set_row_keeps_its_time_and_later_rows_do_not_move():
    rows = [(True, ''), (True, '2026-12-25 08:30:00'), (True, '')]
    assert schedule_plan.plan(rows, START, 86400) == [
        '2026-12-20 09:00:00', '2026-12-25 08:30:00', '2026-12-22 09:00:00']


def test_slot_validation_and_summary():
    assert schedule_plan.valid_slot('')
    assert schedule_plan.valid_slot('2026-12-20 09:00:00')
    for bad in ('2026-12-20T09:00:00', '2026-13-01 00:00:00', 'tomorrow', '2026-12-20 9:00'):
        assert not schedule_plan.valid_slot(bad)
    line = schedule_plan.summary(['2026-12-20 09:00:00', '', '2026-12-21 22:00:00'], now=dt.datetime(2026, 12, 11))
    assert line == '2 posts: first Sun 20 Dec 09:00, last Mon 21 Dec 22:00 (site time, UTC)'
    assert 'already past' in schedule_plan.summary(['2026-12-01 09:00:00'], now=dt.datetime(2026, 12, 11))
    assert schedule_plan.summary(['', '']) == 'Nothing scheduled: selected posts go up now.'


def _engine(n=3):
    e = sybu_core.Engine.__new__(sybu_core.Engine)
    e.entries = [ManifestEntry(file=f'img{i}.jpg') for i in range(n)]
    e.rowstate = [{'selected': True, 'status': 'pending', 'message': ''} for _ in range(n)]
    e.image_folder = ''
    e.enrichment_warnings = {}
    return e


def test_engine_schedule_now_clears_everything_and_manual_rows_survive_rescheduling():
    e = _engine()
    e.update_entry(1, {'publish_at': '2026-12-31 23:00:00', 'publish_manual': True})
    assert e.apply_schedule(START, 3600) == ['2026-12-20 09:00:00', '2026-12-31 23:00:00', '2026-12-20 11:00:00']
    assert e.apply_schedule(START + dt.timedelta(days=1), 3600)[1] == '2026-12-31 23:00:00'
    e.clear_manual_times()
    assert e.apply_schedule(START, 3600)[1] == '2026-12-20 10:00:00'
    assert e.apply_schedule(None, 3600) == ['', '', '']
    assert [x.publish_at for x in e.entries] == ['', '', '']
    with pytest.raises(RuntimeError, match='YYYY-MM-DD HH:MM:SS'):
        e.update_entry(0, {'publish_at': '20 Dec 9am'})


def _solo_send(tmp_path, publish_at):
    Image.new('RGB', (40, 30), 'blue').save(tmp_path / 'image.jpg')
    entry = SimpleNamespace(file='image.jpg', title='A photograph', tags='#test', caption='', category='', album='',
                            orientation='auto', colors='', alt='', color_mode='', publish_at=publish_at)
    sent = {}

    class Session:
        def post(self, url, **kw):
            sent.update(kw['data'])
            return SimpleNamespace(status_code=200, text='success', url=url, raise_for_status=lambda: None)
    client = poster.SnapSmackClient.__new__(poster.SnapSmackClient)
    client.base_url = 'https://example.invalid'
    client.session = Session()
    result = client.post_image(entry, str(tmp_path), poster.SiteData(), export_sharpen='none', max_width_landscape=3840, max_height_portrait=3840)
    assert result.success, result.message
    return sent


def test_solo_post_sends_img_date_only_when_scheduled(tmp_path):
    assert _solo_send(tmp_path, '2026-12-20 09:00:00')['img_date'] == '2026-12-20 09:00:00'
    assert 'img_date' not in _solo_send(tmp_path, '')


@pytest.mark.parametrize('publish_at,expected', [('2026-12-20 09:00:00', '2026-12-20 09:00:00'), ('', None)])
def test_gram_post_sends_post_date(monkeypatch, tmp_path, publish_at, expected):
    Image.new('RGB', (30, 20)).save(tmp_path / 'image.jpg')
    entry = SimpleNamespace(file='image.jpg', title='T', tags='', caption='', alt='', color_mode='', publish_at=publish_at)
    monkeypatch.setattr(poster, '_gram_upload', lambda conn, path: {'path': 'fixture.jpg'})
    sent = {}

    class Session:
        def post(self, url, **kw):
            sent.update(kw['json'])
            return SimpleNamespace(status_code=200, json=lambda: {'status': 'ok', 'post_id': 1, 'split_post_ids': [1]})
    poster.post_gram(SimpleNamespace(session=Session(), _api=lambda r: r), entry, str(tmp_path))
    assert sent['post_date'] == expected


def test_qt_window_schedules_the_queue(monkeypatch, tmp_path):
    monkeypatch.setenv('SNAPSMACK_HOME', str(tmp_path))
    from PySide6.QtWidgets import QApplication
    import sybu_qt
    app = QApplication.instance() or QApplication([])
    w = sybu_qt.Window()
    monkeypatch.setattr(w, 'engine', _engine(4))
    monkeypatch.setattr(w, '_say', lambda *_: None)
    w.table.setRowCount(4)
    from PySide6.QtWidgets import QTableWidgetItem
    from PySide6.QtCore import Qt
    for r in range(4):
        use = QTableWidgetItem(); use.setFlags(Qt.ItemIsEnabled | Qt.ItemIsUserCheckable); use.setCheckState(Qt.Checked)
        w.table.setItem(r, 0, use)
    w._reschedule(sync=False)
    assert [w.table.item(r, 12).text() for r in range(4)] == ['now'] * 4
    w.sched_start.setDateTime(sybu_qt._qt_utc('2026-12-20 09:00:00'))
    w.sched_gap.setValue(2); w.sched_unit.setCurrentText('hours')
    w.when.setCurrentText('Schedule')
    w._reschedule(sync=False)
    assert [x.publish_at for x in w.engine.entries] == [
        '2026-12-20 09:00:00', '2026-12-20 11:00:00', '2026-12-20 13:00:00', '2026-12-20 15:00:00']
    assert w.table.item(1, 12).text() == 'Sun 20 Dec 11:00'
    assert 'Site time (UTC)' in w.sched_clock.text() and 'Alberta' in w.sched_clock.text()
    assert w.sched_summary.text().startswith('4 posts: first Sun 20 Dec 09:00')


# SS-1895: a hand-set time that the schedule throws away is reported, not lost
# without a word. Both cases failed silently on 0.7.80.

def test_switching_to_now_reports_the_hand_set_times_it_clears():
    e = _engine()
    e.update_entry(1, {'publish_at': '2026-12-31 23:00:00', 'publish_manual': True})
    e.apply_schedule(START, 3600)
    assert e.last_schedule_dropped == []
    assert e.apply_schedule(None, 3600) == ['', '', '']
    assert e.last_schedule_dropped == [('img1.jpg', '2026-12-31 23:00:00', 'now')]
    note = e.schedule_drop_notice(e.last_schedule_dropped)
    assert 'img1.jpg (2026-12-31 23:00)' in note and 'Now' in note and 'will not bring it back' in note
    # Said once: the time is gone, so switching again reports nothing new.
    e.apply_schedule(None, 3600)
    assert e.last_schedule_dropped == []


def test_unticked_row_reports_the_hand_set_time_it_loses():
    e = _engine()
    e.update_entry(2, {'publish_at': '2026-12-24 18:00:00', 'publish_manual': True})
    e.set_selected(2, False)
    times = e.apply_schedule(START, 3600)
    assert times[2] == ''
    assert e.last_schedule_dropped == [('img2.jpg', '2026-12-24 18:00:00', 'unticked')]
    note = e.schedule_drop_notice(e.last_schedule_dropped)
    assert 'img2.jpg (2026-12-24 18:00)' in note and 'not ticked' in note
    assert e.schedule_drop_notice([]) == ''


def test_qt_window_says_so_when_now_clears_hand_set_times(monkeypatch, tmp_path):
    monkeypatch.setenv('SNAPSMACK_HOME', str(tmp_path))
    from PySide6.QtWidgets import QApplication, QTableWidgetItem
    from PySide6.QtCore import Qt
    import sybu_qt
    app = QApplication.instance() or QApplication([])
    w = sybu_qt.Window()
    monkeypatch.setattr(w, 'engine', _engine(3))
    said = []
    monkeypatch.setattr(w, '_say', lambda text: said.append(str(text)))
    w.table.setRowCount(3)
    for r in range(3):
        use = QTableWidgetItem(); use.setFlags(Qt.ItemIsEnabled | Qt.ItemIsUserCheckable); use.setCheckState(Qt.Checked)
        w.table.setItem(r, 0, use)
    w.when.setCurrentText('Schedule')
    w._reschedule(sync=False)
    w.engine.update_entry(0, {'publish_at': '2026-12-30 10:00:00', 'publish_manual': True})
    said.clear()
    w.when.setCurrentText('Now')
    w._reschedule(sync=False)
    assert any('img0.jpg (2026-12-30 10:00)' in line and 'Now' in line for line in said), said

# ===== SNAPSMACK EOF =====
