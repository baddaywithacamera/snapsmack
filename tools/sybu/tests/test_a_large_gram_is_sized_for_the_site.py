# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""A gram is stored exactly as it is sent, so the tool sizes it for the site first (SS-1974)."""

import os
import sys
from types import SimpleNamespace

import piexif
import pytest
from PIL import Image, ImageCms

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
if TOOL not in sys.path:
    sys.path.insert(0, TOOL)

import poster

SITE = {'max_width_landscape': 3840, 'max_height_portrait': 3840, 'image_resize_enabled': True,
        'max_pixels': 16_000_000, 'jpeg_quality': 88}
ICC = ImageCms.ImageCmsProfile(ImageCms.createProfile('sRGB')).tobytes()


def photo(folder, size, turn=1):
    exif = piexif.dump({'0th': {272: b'Canon EOS R5', 274: turn}, 'Exif': {36867: b'2025:07:05 10:11:12', 37500: b'private' * 20},
                        'GPS': {1: b'N', 2: ((51, 1), (2, 1), (0, 1)), 3: b'W', 4: ((113, 1), (24, 1), (0, 1))}})
    Image.new('RGB', size, (120, 90, 60)).save(folder / 'a.jpg', quality=90, exif=exif, icc_profile=ICC)
    return str(folder / 'a.jpg')


def send(folder, monkeypatch, size=SITE, keep=False, stored=None):
    got = {}
    def look(path):
        with Image.open(path) as p:
            e = p.getexif()
            return dict(size=p.size, model=e.get(272), turn=e.get(274), taken=e.get_ifd(0x8769).get(36867),
                        place=bool(e.get_ifd(0x8825)), icc=bool(p.info.get('icc_profile')), path=path)
    def upload(conn, path, name=''):
        got['site'] = dict(look(path), name=name or os.path.basename(path)); w, h = stored or got['site']['size']
        return {'path': 'p.jpg', 'width': w, 'height': h}
    import drive
    monkeypatch.setattr(drive, 'upload', lambda **k: got.update(drive=look(k['file_path'])) or 'https://drive/x')
    monkeypatch.setattr(poster, '_gram_upload', upload)
    answer = SimpleNamespace(status_code=200, json=lambda: {'status': 'ok', 'post_id': 4})
    conn = SimpleNamespace(base_url='https://x.test', _api=lambda p: p, session=SimpleNamespace(post=lambda *a, **k: answer))
    entry = SimpleNamespace(file='a.jpg', title='T', tags='', caption='', alt='', color_mode='', publish_at='')
    return poster.post_gram(conn, entry, str(folder), drive_service=object(), keep_location=keep, image_size=size), got


@pytest.mark.parametrize('shape,turn,sent', [((5000, 3400), 1, (3840, 2611)), ((3400, 5000), 1, (2611, 3840)),
                                             ((5000, 3400), 6, (3840, 2611)), ((2000, 1500), 1, (2000, 1500))])
@pytest.mark.parametrize('keep', [False, True])
def test_the_site_gets_its_own_size_and_drive_the_whole_photograph(tmp_path, monkeypatch, shape, turn, sent, keep):
    source = photo(tmp_path, shape, turn)
    result, got = send(tmp_path, monkeypatch, keep=keep)
    assert result.success and result.size_ok and result.sent_size == result.stored_size == sent
    site = got['site']
    assert (site['size'], site['model'], site['turn'], site['taken'], site['icc'], site['place'], site['name']) == (
        sent, 'Canon EOS R5', turn, '2025:07:05 10:11:12', True, keep, 'a.jpg')
    assert got['drive']['size'] == shape and got['drive']['place'] is keep
    for copy in {site['path'], got['drive']['path']} - {source}:
        assert not os.path.exists(copy)
    assert os.path.exists(source)


def test_the_hidden_size_and_preview_match_the_file_sent(tmp_path):
    source = photo(tmp_path, (5000, 3400), 6)
    exif = piexif.load(source)
    exif['Exif'].update({40962: 5000, 40963: 3400})
    exif['1st'], exif['thumbnail'] = {259: 6}, _small()
    piexif.insert(piexif.dump(exif), source)
    copy = poster._gram_file(source, SITE)
    try:
        sent = piexif.load(copy)
        with Image.open(copy) as p:
            assert (sent['Exif'][40962], sent['Exif'][40963]) == p.size == (3840, 2611)
        assert sent['thumbnail'] is None and sent['0th'][272] == b'Canon EOS R5' and sent['0th'][274] == 6
        assert sent['GPS'] and sent['Exif'][37500] == b'private' * 20
    finally:
        os.unlink(copy)


def _small():
    import io
    out = io.BytesIO()
    Image.new('RGB', (160, 109), 'red').save(out, 'JPEG')
    return out.getvalue()


@pytest.mark.parametrize('name,mode,kind', [
    ('a.png', 'RGBA', 'PNG'), ('a.png', 'P', 'PNG'), ('a.png', 'RGB', 'JPEG'), ('a.png', 'L', 'JPEG'),
    ('a.webp', 'RGBA', 'WEBP'), ('a.webp', 'RGB', 'WEBP')])
def test_see_through_areas_and_webp_survive_being_made_smaller(tmp_path, name, mode, kind):
    path = str(tmp_path / name)
    picture = Image.new('RGBA' if mode == 'P' else mode, (4400, 2200), {'RGBA': (200, 40, 40, 255), 'P': (200, 40, 40, 255), 'L': 90}.get(mode, (200, 40, 40)))
    if mode in ('RGBA', 'P'):
        picture.paste((0, 0, 0, 0), (0, 0, 2200, 2200))
    if mode == 'P':
        picture = picture.quantize(8)
        assert picture.mode == 'P'
    picture.save(path, icc_profile=ICC)
    copy = poster._gram_file(path, SITE)
    try:
        with Image.open(copy) as sent:
            assert (sent.format, sent.size, bool(sent.info.get('icc_profile'))) == (kind, (3840, 1920), True)
            assert copy.endswith({'PNG': '.png', 'JPEG': '.jpg', 'WEBP': '.webp'}[kind])
            if mode in ('RGBA', 'P'):
                clear = sent.convert('RGBA').getchannel('A')
                assert clear.getpixel((5, 5)) == 0 and clear.getpixel((3800, 5)) == 255
    finally:
        os.unlink(copy)


def test_the_queue_says_jpeg_and_shows_both_sizes_one_way_round(tmp_path):
    import sybu_core
    photo(tmp_path, (5000, 3400), 6)
    Image.new('RGB', (5000, 3400)).save(tmp_path / 'plain.png')
    Image.new('RGBA', (5000, 3400)).save(tmp_path / 'clear.png')
    engine = sybu_core.Engine()
    engine.image_folder, engine.client = str(tmp_path), SimpleNamespace(base_url='https://x.test')
    report = {'resize': True, 'max_width': 3840, 'max_height': 3840, 'jpeg_quality': 88}
    said = lambda name, state=None, mode='carousel': (
        setattr(engine, 'site_data', SimpleNamespace(site_mode=mode, image=report)),
        engine._size_text(SimpleNamespace(file=name), {} if state is None else state))[1]
    assert said('plain.png') == '5000x3400\nposts at 3840x2611 as a JPEG'
    assert said('clear.png') == '5000x3400\nposts at 3840x2611'
    assert said('plain.png', mode='photoblog') == '5000x3400\nposts at 3840x2611'
    assert said('a.jpg') == '3400x5000\nposts at 2611x3840, quality 88'
    assert said('a.jpg', {'stored_size': (3840, 2611)}) == '3400x5000\nstored 2611x3840'


def test_a_site_with_resizing_off_still_hears_about_its_limit(tmp_path, monkeypatch):
    photo(tmp_path, (5000, 3400))
    result, got = send(tmp_path, monkeypatch, size={**SITE, 'image_resize_enabled': False})
    assert not result.success and result.message.startswith('NOT SENT. 5000x3400 is 17.0 megapixels') and 'site' not in got


def test_a_different_stored_size_is_said(tmp_path, monkeypatch):
    photo(tmp_path, (2000, 1500))
    result, _ = send(tmp_path, monkeypatch, stored=(1900, 1425))
    assert result.success and not result.size_ok and 'STORED IT AT 1900x1425' in result.message


@pytest.mark.parametrize('desktop_fails', [False, True])
def test_gram_upload_attaches_desktop_thumbnails_when_available(tmp_path, monkeypatch, desktop_fails):
    import snap_thumbs

    path = photo(tmp_path, (1200, 800))
    if desktop_fails:
        def fail(*_args, **_kwargs):
            raise OSError('fixture scratch volume unavailable')
        monkeypatch.setattr(snap_thumbs, 'generate_thumbs', fail)

    paths = []
    def post(route, files, timeout):
        assert route == 'threeacross/gram/upload'
        assert timeout == 120
        with open(path, 'rb') as original:
            assert files['image'][1].read() == original.read()
        expected = {'thumb_square': (400, 400), 'thumb_medium': (600, 400), 'thumb_aspect': (900, 600)}
        assert set(files) == ({'image'} if desktop_fails else {'image', *expected})
        if not desktop_fails:
            for field, size in expected.items():
                filename, handle, mime = files[field]
                assert mime == 'image/jpeg' and filename.endswith('.jpg')
                paths.append(handle.name)
                with Image.open(handle) as derivative:
                    assert derivative.size == size
        return SimpleNamespace(status_code=200, raise_for_status=lambda: None,
                               json=lambda: {'status': 'ok', 'path': 'kept.jpg'})

    conn = SimpleNamespace(_api=lambda route: route, session=SimpleNamespace(post=post))
    assert poster._gram_upload(conn, path)['path'] == 'kept.jpg'
    assert all(not os.path.exists(path) for path in paths)


def test_the_queue_says_the_size_a_gram_posts_at():
    import sybu_core
    source = open(sybu_core.__file__, encoding='utf-8').read()
    assert 'the site sizes grams' not in source and 'keep_location=keep_location, image_size=image_size)' in source
# ===== SNAPSMACK EOF =====
