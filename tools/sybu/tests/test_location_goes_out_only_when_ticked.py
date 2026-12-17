# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""Where a photograph was taken goes out only when its owner ticked that for the site (SS-1998)."""

import hashlib
import os
import sys
from types import SimpleNamespace

import piexif
import pytest
from PIL import Image

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
for folder in (TOOL, os.path.join(TOOL, '..', '_shared')):
    if folder not in sys.path:
        sys.path.insert(0, folder)

import exif_writer
import poster
import profile_manager
import snap_location

I, E, G = piexif.ImageIFD, piexif.ExifIFD, piexif.GPSIFD
GPS = {G.GPSLatitudeRef: b'N', G.GPSLatitude: ((51, 1), (2, 1), (345, 10)),
       G.GPSLongitudeRef: b'W', G.GPSLongitude: ((113, 1), (24, 1), (67, 10)), G.GPSAltitude: (9730, 10)}
XMP = (b'http://ns.adobe.com/xap/1.0/\x00<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:Description '
       b'exif:GPSLatitude="51,2.575N" exif:GPSLongitude="113,24.11W" dc:title="kept"/>'
       b'<exif:GPSAltitude>973/1</exif:GPSAltitude></x:xmpmeta>')


def photo(path, order='big'):
    picture = Image.effect_noise((90, 60), 60).convert('RGB')
    data = {'0th': {I.Make: b'Canon', I.Model: b'Canon EOS R5'},
            'Exif': {E.DateTimeOriginal: b'2025:07:05 10:11:12', E.MakerNote: b'private' * 20}, 'GPS': GPS}
    raw = piexif.dump(data)
    kind = os.path.splitext(str(path))[1]
    if kind in ('.tif', '.png') or order == 'little':
        held = Image.Exif(); held.load(raw)
        if order == 'little':
            held.endian = '<'
        raw = held.tobytes()
    picture.save(path, exif=raw, **({'lossless': True} if kind == '.webp' else {}))
    if kind == '.jpg':
        held = open(path, 'rb').read(); size = len(XMP) + 2
        open(path, 'wb').write(held[:2] + b'\xff\xe1' + size.to_bytes(2, 'big') + XMP + held[2:])
    return str(path)


def seen(path):
    with Image.open(path) as p:
        e = p.getexif()
        return dict(e.get_ifd(0x8825)), e.get(272), e.get_ifd(0x8769).get(0x9003), p.convert('RGB').tobytes()


@pytest.mark.parametrize('name,order', [('a.jpg', 'big'), ('a.jpg', 'little'), ('a.webp', 'big'), ('a.png', 'big'), ('a.tif', 'big')])
def test_the_place_is_taken_out_and_nothing_else_changes(tmp_path, name, order):
    source = photo(tmp_path / name, order)
    before = hashlib.sha256(open(source, 'rb').read()).hexdigest()
    place, model, taken, pixels = seen(source)
    assert place and model == 'Canon EOS R5'
    copy = snap_location.without_location(source)
    assert copy != source
    assert seen(copy) == ({}, model, taken, pixels)
    raw = open(copy, 'rb').read()
    assert b'113,24.11W' not in raw and b'973/1' not in raw
    if name == 'a.jpg':
        assert b'dc:title="kept"' in raw and b'private' * 20 in raw
        assert len(raw) == os.path.getsize(source)
    assert hashlib.sha256(open(source, 'rb').read()).hexdigest() == before
    os.unlink(copy)


def test_a_photograph_without_a_place_is_sent_as_it_is(tmp_path):
    Image.new('RGB', (20, 20)).save(tmp_path / 'a.jpg')
    assert snap_location.without_location(str(tmp_path / 'a.jpg')) == str(tmp_path / 'a.jpg')


def test_a_place_that_cannot_be_taken_out_stops_the_post(tmp_path, monkeypatch):
    source = photo(tmp_path / 'a.png')
    monkeypatch.setattr(snap_location, '_rewrite_without', lambda path: None)
    with pytest.raises(RuntimeError, match='was not sent'):
        snap_location.without_location(source)


def test_a_damaged_photograph_is_held_back(tmp_path):
    (tmp_path / 'a.jpg').write_bytes(b'\xff\xd8\xff\xe0broken')
    with pytest.raises(RuntimeError, match='was not sent'):
        snap_location.without_location(str(tmp_path / 'a.jpg'))


@pytest.mark.parametrize('name', ['a.png', 'a.tif'])
def test_a_place_kept_only_as_xmp_is_taken_out(tmp_path, name):
    from PIL import PngImagePlugin, TiffImagePlugin
    xmp = XMP.split(b'\0', 1)[1]
    if name == 'a.png':
        extra = PngImagePlugin.PngInfo(); extra.add_itxt('XML:com.adobe.xmp', xmp.decode()); kept = {'pnginfo': extra}
    else:
        tags = TiffImagePlugin.ImageFileDirectory_v2(); tags[700] = xmp; tags.tagtype[700] = 1; kept = {'tiffinfo': tags}
    picture = Image.effect_noise((90, 60), 60).convert('RGB'); picture.save(tmp_path / name, **kept)
    copy = snap_location.without_location(str(tmp_path / name))
    assert copy != str(tmp_path / name) and b'GPSLatitude' not in open(copy, 'rb').read()
    assert seen(copy)[3] == picture.tobytes()
    os.unlink(copy)


@pytest.mark.parametrize('keep', [False, True])
def test_the_solo_drive_copy_follows_the_choice_when_our_text_cannot_be_written(tmp_path, monkeypatch, keep):
    import drive
    source = photo(tmp_path / 'a.jpg'); sent = []
    monkeypatch.setattr(drive, 'upload', lambda **k: sent.append(bool(seen(k['file_path'])[0])) or 'https://drive/x')
    monkeypatch.setattr(exif_writer, 'embed', lambda *a, **k: (_ for _ in ()).throw(RuntimeError('no')))
    client = poster.SnapSmackClient('https://x.test', 'k')
    monkeypatch.setattr(client.session, 'post', lambda *a, **k: (_ for _ in ()).throw(RuntimeError('stop here')))
    entry = poster.ManifestEntry(file='a.jpg', title='T', tags='', colors='')
    client.post_image(entry, str(tmp_path), poster.SiteData(), drive_service=object(), keep_location=keep,
                      max_width_landscape=3840, max_height_portrait=3840)
    assert sent == [keep] and os.path.exists(source)


def test_solo_leaves_the_place_out_unless_asked(tmp_path):
    source = photo(tmp_path / 'a.jpg')
    assert piexif.load(exif_writer.build_exif_bytes('T', '', '', source=source))['GPS'] == {}
    made = piexif.load(exif_writer.build_exif_bytes('T', '', '', source=source, keep_location=True))
    assert [a / b for a, b in made['GPS'][G.GPSLatitude]] == [51, 2, 34.5] and made['GPS'][G.GPSLongitudeRef] == b'W'
    assert made['0th'][I.Model] == b'Canon EOS R5'


@pytest.mark.parametrize('keep', [False, True])
def test_a_gram_and_its_drive_copy_follow_the_choice(tmp_path, monkeypatch, keep):
    source = photo(tmp_path / 'a.jpg')
    sent = []
    import drive
    monkeypatch.setattr(drive, 'upload', lambda **k: sent.append(('drive', seen(k['file_path'])[0], k['filename'])) or 'https://drive/x')
    monkeypatch.setattr(poster, '_gram_upload', lambda conn, path, name='': sent.append(('site', seen(path)[0], name or os.path.basename(path))) or {'path': 'p.jpg'})
    answer = SimpleNamespace(status_code=200, json=lambda: {'status': 'ok', 'post_id': 4})
    conn = SimpleNamespace(base_url='https://x.test', _api=lambda p: p, session=SimpleNamespace(post=lambda *a, **k: answer))
    entry = SimpleNamespace(file='a.jpg', title='T', tags='', caption='', alt='', color_mode='', publish_at='')
    result = poster.post_gram(conn, entry, str(tmp_path), drive_service=object(), keep_location=keep)
    assert result.success, result.message
    assert [(where, bool(place), name) for where, place, name in sent] == [('drive', keep, 'a.jpg'), ('site', keep, 'a.jpg')]
    assert os.path.exists(source)


def test_posting_is_off_unless_the_caller_says_so():
    import inspect
    for call in (poster.post_gram, poster.run_gram_batch, poster.run_batch, poster.SnapSmackClient.post_image
                 if hasattr(poster, 'SnapSmackClient') else poster.run_batch, exif_writer.build_exif_bytes, exif_writer.embed):
        assert inspect.signature(call).parameters['keep_location'].default is False


@pytest.fixture
def store(tmp_path, monkeypatch):
    import snap_profiles
    kept = {}
    key = lambda url: str(url).split('://')[-1].strip('/').lower()
    monkeypatch.setattr(snap_profiles, 'load_by_site', lambda url: kept.get(key(url)))
    monkeypatch.setattr(snap_profiles, 'load_by_name', lambda name: next((p for p in kept.values() if p['name'] == name), None))
    monkeypatch.setattr(snap_profiles, 'save', lambda p: kept.__setitem__(key(p['site_url']), p) or 'saved')
    monkeypatch.setattr(profile_manager, '_shared', lambda: snap_profiles)
    monkeypatch.setattr(profile_manager, '_migrate_once', lambda sp: None)
    return kept


def test_the_choice_is_per_site_and_survives_other_saves(store):
    for name in ('one', 'two'):
        profile_manager.save_profile({'name': name, 'url': f'https://{name}.test', 'api_key': 'k'})
    assert not snap_location.keeps_location('https://one.test')
    chosen = profile_manager.load_profile('one'); chosen['keep_location'] = True
    profile_manager.save_profile(chosen)
    assert snap_location.keeps_location('https://one.test') and not snap_location.keeps_location('https://two.test')
    # A form that has never heard of the setting saves the same site again.
    profile_manager.save_profile({'name': 'one', 'url': 'https://one.test', 'api_key': 'new'})
    assert snap_location.keeps_location('https://one.test')
    chosen = profile_manager.load_profile('one'); chosen['keep_location'] = False
    profile_manager.save_profile(chosen)
    assert not snap_location.keeps_location('https://one.test')


@pytest.mark.parametrize('value', ['true', 'yes', 1, None, 'false'])
def test_only_a_real_yes_counts(store, value):
    store['one.test'] = {'name': 'one', 'site_url': 'https://one.test', 'extras': {'keep_location': value}}
    assert not snap_location.keeps_location('https://one.test')
    assert not snap_location.keeps_location('https://unknown.test') and not snap_location.keeps_location('')


def test_ticking_the_box_saves_it_however_it_is_ticked(monkeypatch):
    """A mouse, the keyboard and assistive software (which never clicks) all count."""
    from PySide6.QtGui import QAccessible
    from PySide6.QtWidgets import QApplication, QCheckBox
    import sybu_qt
    app = QApplication.instance() or QApplication([])
    stored = {'one': False, 'two': False}
    class Engine:
        def profile_keep_location(self, name, keep=None):
            if keep is not None:
                stored[name] = keep
            return stored[name]
    said = []
    window = SimpleNamespace(engine=Engine(), keep_location=QCheckBox('x'), profile=SimpleNamespace(currentText=lambda: 'one'), _say=said.append)
    for name in ('_show_keep_location', '_set_keep_location', '_keep_location_changed'):
        setattr(window, name, getattr(sybu_qt.Window, name).__get__(window))
    window.keep_location.toggled.connect(window._keep_location_changed)
    QAccessible.queryAccessibleInterface(window.keep_location).actionInterface().doAction('Toggle')
    assert window.keep_location.isChecked() and stored == {'one': True, 'two': False}
    window._show_keep_location('two')
    assert not window.keep_location.isChecked() and stored == {'one': True, 'two': False}
    window._show_keep_location('one'); window.keep_location.click()
    assert stored == {'one': False, 'two': False} and len(said) == 2
    source = open(sybu_qt.__file__, encoding='utf-8').read()
    assert 'self.keep_location.toggled.connect(self._keep_location_changed)' in source
# ===== SNAPSMACK EOF =====
