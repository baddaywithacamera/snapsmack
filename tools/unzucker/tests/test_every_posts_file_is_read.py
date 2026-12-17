"""SS-2036: an export split over posts_1.json, posts_2.json and on is read whole, and a
file that cannot be read is named."""

import json
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

import ig_parser


def export(tmp_path, files):
    media = tmp_path / "your_instagram_activity" / "media"
    media.mkdir(parents=True)
    for name, stamps in files.items():
        if isinstance(stamps, str):
            (media / name).write_text(stamps, encoding="utf-8")
            continue
        posts = []
        for stamp in stamps:
            picture = f"media/posts/{stamp}.jpg"
            (tmp_path / "media" / "posts").mkdir(parents=True, exist_ok=True)
            (tmp_path / picture).write_bytes(b"jpg")
            posts.append({"creation_timestamp": stamp, "title": "x", "media": [{"uri": picture}]})
        (media / name).write_text(json.dumps(posts), encoding="utf-8")
    return ig_parser.parse(str(tmp_path))


def test_every_numbered_file_is_read_oldest_first(tmp_path):
    result = export(tmp_path, {"posts_1.json": [500, 400], "posts_2.json": [300], "posts_10.json": [100, 50]})
    assert [p.ig_timestamp for p in result.posts] == [50, 100, 300, 400, 500]
    assert result.source_files == ["posts_1.json (2 posts)", "posts_2.json (1 posts)", "posts_10.json (2 posts)"]
    assert result.unread_files == [] and result.errors == []


def test_a_file_that_cannot_be_read_is_named_and_the_rest_still_load(tmp_path):
    result = export(tmp_path, {"posts_1.json": [500], "posts_2.json": "{broken"})
    assert [p.ig_timestamp for p in result.posts] == [500]
    assert result.unread_files == ["posts_2.json"]
    assert any("posts_2.json" in e for e in result.errors)


def test_posts_json_in_the_other_layout_is_left_alone(tmp_path):
    result = export(tmp_path, {"posts_1.json": [500], "posts.json": "[{\"timestamp\": 500}]"})
    assert len(result.posts) == 1 and result.errors == []
# ===== SNAPSMACK EOF =====
