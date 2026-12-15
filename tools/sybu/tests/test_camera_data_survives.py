# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""A photograph keeps its camera, lens, date and exposure when it is posted (SS-1998)."""

import os
import sys

import piexif
import piexif.helper
import pytest
from PIL import Image

TOOL = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
if TOOL not in sys.path:
    sys.path.insert(0, TOOL)

import exif_writer

I, E, G = piexif.ImageIFD, piexif.ExifIFD, piexif.GPSIFD


def camera():
    return {'0th': {I.Make: b'Canon', I.Model: b'Canon EOS R5', I.Orientation: 6, I.Copyright: b'(c) In The File'},
            'Exif': {E.DateTimeOriginal: b'2025:07:05 10:11:12', E.FNumber: (28, 10), E.ExposureTime: (1, 250),
                     E.ISOSpeedRatings: 200, E.FocalLength: (50, 1), E.LensModel: b'RF50mm F1.8 STM',
                     E.MakerNote: b'x' * 70000, E.UserComment: b'old'},
            'GPS': {G.GPSLatitudeRef: b'N', G.GPSLatitude: ((51, 1), (2, 1), (0, 1))}}


def photo(path, data):
    picture = Image.new('RGB', (60, 40), (90, 80, 70))
    if str(path).endswith('.tif'):
        held = Image.Exif()
        held.load(piexif.dump({**data, 'Exif': {k: v for k, v in data['Exif'].items() if k != E.MakerNote}}))
        picture.save(path, exif=held)
    else:
        picture.save(path, exif=piexif.dump({**data, 'Exif': {**data['Exif'], E.MakerNote: b'x' * 900}}))
    return str(path)


@pytest.mark.parametrize('name', ['a.jpg', 'a.tif'])
def test_the_camera_data_is_kept_and_ours_is_added(tmp_path, name):
    made = piexif.load(exif_writer.build_exif_bytes('Title', '#rust #cars', '(c) Sean', source=photo(tmp_path / name, camera())))
    assert (made['0th'][I.Make], made['0th'][I.Model]) == (b'Canon', b'Canon EOS R5')
    assert made['Exif'][E.DateTimeOriginal] == b'2025:07:05 10:11:12'
    assert made['Exif'][E.FNumber][0] / made['Exif'][E.FNumber][1] == 2.8
    assert made['Exif'][E.ExposureTime][1] / made['Exif'][E.ExposureTime][0] == 250
    assert made['Exif'][E.ISOSpeedRatings] == 200 and made['Exif'][E.LensModel] == b'RF50mm F1.8 STM'
    assert made['0th'][I.ImageDescription] == b'Title' and made['0th'][I.Copyright] == b'(c) Sean'
    assert 'rust' in piexif.helper.UserComment.load(made['Exif'][E.UserComment])


def test_the_place_the_turn_and_the_private_block_are_left_out(tmp_path):
    raw = exif_writer.build_exif_bytes('T', '', '', source=photo(tmp_path / 'a.jpg', camera()))
    made = piexif.load(raw)
    # The pixels are already turned upright, so the turn must not be applied twice.
    assert made['GPS'] == {} and I.Orientation not in made['0th'] and E.MakerNote not in made['Exif']
    assert len(raw) < 64000


def test_a_blank_copyright_box_keeps_the_one_in_the_file(tmp_path):
    made = piexif.load(exif_writer.build_exif_bytes('T', '', '', source=photo(tmp_path / 'a.jpg', camera())))
    assert made['0th'][I.Copyright] == b'(c) In The File'


def test_one_bad_value_does_not_cost_the_rest(tmp_path, monkeypatch):
    kept = {'0th': {I.Model: b'Canon EOS R5'}, 'Exif': {E.ISOSpeedRatings: 200, E.SceneType: 1, E.FNumber: 'bad'}}
    monkeypatch.setattr(exif_writer, '_camera_data', lambda *given: {**kept, 'GPS': {}})
    made = piexif.load(exif_writer.build_exif_bytes('T', '#a', '(c)', source='x'))
    assert made['0th'][I.Model] == b'Canon EOS R5' and made['Exif'][E.ISOSpeedRatings] == 200


@pytest.mark.parametrize('source', ['', 'gone.jpg'])
def test_a_photograph_with_none_still_gets_ours(source):
    made = piexif.load(exif_writer.build_exif_bytes('Title', '#a', '(c) Sean', source=source))
    assert made['0th'] == {I.ImageDescription: b'Title', I.Copyright: b'(c) Sean', I.ExifTag: made['0th'][I.ExifTag]}


def test_the_copy_for_drive_keeps_it_too(tmp_path):
    copy = exif_writer.embed(photo(tmp_path / 'a.jpg', camera()), 'Title', '#a', copyright_text='(c) Sean')
    try:
        assert piexif.load(copy)['0th'][I.Model] == b'Canon EOS R5'
    finally:
        os.unlink(copy)
# ===== SNAPSMACK EOF =====
