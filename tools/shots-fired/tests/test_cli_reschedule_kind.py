"""SS-1855: SHOTS FIRED's command-line reschedule sends the post's kind.

A SMACKTALK site refuses a reschedule that does not say it is for a long-form
post (HTTP 409). The window sends kind=post.kind; the command line sent no
kind, so every SMACKTALK reschedule from it was refused. The real
schedule_client builds each request here; only the HTTP calls, the profile
lookup and the step-up are stubbed.

NOT CHECKED here: snap_cli.run's scope gate. On dev it refuses every SHOTS
FIRED command because app_cli.py declares no command_scopes, so these tests
call execute() directly. SNAPSMACK_EOF_HEADER
"""
import argparse
import importlib.util
import sys
from pathlib import Path
from unittest.mock import patch

import pytest

TOOL = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(TOOL), str(TOOL.parent / "_shared")]
import schedule_client  # noqa: E402

_spec = importlib.util.spec_from_file_location("shots_fired_app_cli", TOOL / "app_cli.py")
app_cli = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(app_cli)

PROFILE = {"name": "Fixture", "site_url": "https://fixture.invalid", "api_key": "test"}


class _Reply:
    def __init__(self, status, body):
        self.status_code, self._body = status, body

    def json(self):
        return self._body


def _site(site_kind, listed_id=5):
    """Answers shaped like smack-schedule.php: the list carries each post's
    kind, and a set_date whose kind does not match the site is refused 409."""
    sent = []

    def get(url, params=None, headers=None, timeout=None):
        return _Reply(200, {"ok": True, "posts": [
            {"snap_id": listed_id, "img_title": "Due later", "img_date": "2027-01-10 09:00:00", "kind": site_kind}]})

    def post(url, data=None, headers=None, timeout=None):
        sent.append(dict(data or {}))
        if (data or {}).get("kind", "image") != site_kind:
            return _Reply(409, {"ok": False, "error": "This post type no longer matches the site. "
                                                      "Refresh the schedule and try again."})
        return _Reply(200, {"ok": True, "snap_id": int(data["snap_id"]), "img_date": data["img_date"], "kind": site_kind})
    return get, post, sent


def _args(**over):
    base = dict(command="reschedule", site=PROFILE["site_url"], days=60, id=5,
                date="2027-01-20 09:00:00", apply=True, kind=None, stepup_user="")
    base.update(over)
    return argparse.Namespace(**base)


def _run(site_kind, args, listed_id=5):
    get, post, sent = _site(site_kind, listed_id)
    with patch.object(app_cli.C, "profile", return_value=PROFILE), \
         patch.object(app_cli.C, "require_stepup", return_value=None), \
         patch.object(schedule_client.requests, "get", side_effect=get), \
         patch.object(schedule_client.requests, "post", side_effect=post):
        try:
            return app_cli.execute(args), sent
        except ValueError as exc:
            return exc, sent


@pytest.mark.parametrize("site_kind", ["longform", "image"])
def test_reschedule_sends_the_kind_the_schedule_gives(site_kind):
    result, sent = _run(site_kind, _args())
    assert result == {"status": "rescheduled", "id": 5, "date": "2027-01-20T09:00:00"}
    assert [s.get("kind") for s in sent] == [site_kind]
    assert sent[0]["snap_id"] == "5" and sent[0]["img_date"] == "2027-01-20 09:00:00"


def test_explicit_kind_is_sent_as_given_and_a_refusal_is_explained():
    result, sent = _run("longform", _args(kind="image"))
    assert isinstance(result, ValueError)
    assert "rejected this post type" in str(result)
    assert [s.get("kind") for s in sent] == ["image"]


def test_a_post_not_in_the_schedule_keeps_the_old_image_default():
    result, sent = _run("image", _args(id=9), listed_id=5)
    assert result["status"] == "rescheduled"
    assert [s.get("kind") for s in sent] == ["image"]


def test_without_apply_nothing_is_sent():
    result, sent = _run("longform", _args(apply=False))
    assert result["status"] == "planned" and sent == []
# ===== SNAPSMACK EOF =====
