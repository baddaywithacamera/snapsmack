"""Every request goes to the site in the profile, folder included, with its key.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
import os
import sys

import pytest

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
for folder in (HERE, os.path.join(os.path.dirname(HERE), "_shared")):
    if folder not in sys.path:
        sys.path.insert(0, folder)

import gyss_api  # noqa: E402


class Reply:
    def __init__(self, data, status=200):
        self.data, self.status_code, self.ok = data, status, status < 400

    def json(self):
        if self.data is None:
            raise ValueError("not JSON")
        return self.data


def api(site, *replies):
    client, sent, replies = gyss_api.API({"site_url": site, "api_key": "key"}), [], list(replies)
    client.s.request = lambda method, url, **kw: sent.append((method, url, kw)) or replies.pop(0)
    return client, sent


@pytest.mark.parametrize("site, address", [
    ("https://one.example", "https://one.example/api.php"),
    ("https://one.example/", "https://one.example/api.php"),
    ("https://shared.example/two/", "https://shared.example/two/api.php"),
    ("http://127.0.0.1:8080/two", "http://127.0.0.1:8080/two/api.php"),
])
def test_requests_go_to_the_profiles_own_address(site, address):
    client, sent = api(site, Reply({"ok": True}))
    client.batch([{"id": 1}])
    method, url, kw = sent[0]
    assert (method, url, kw["params"]["route"]) == ("POST", address, "gyss/batch-update")
    assert client.s.headers["Authorization"] == "Bearer key"


def test_two_sites_on_one_domain_are_told_apart():
    one, two = (api(f"https://shared.example/{name}")[0] for name in ("one", "two"))
    scope = lambda client: {k: v for k, v in client.s.headers.items() if k in gyss_api._site_scope(client.base)}
    assert one.base != two.base and scope(one) != scope(two)


@pytest.mark.parametrize("reply, said", [
    (Reply(None, 404), "HTTP 404, not a GYSS response"),
    (Reply({"ok": False, "error": "No such photo"}), "No such photo"),
])
def test_a_refusal_is_reported_not_swallowed(reply, said):
    client, _sent = api("https://one.example", reply)
    with pytest.raises(RuntimeError, match=said):
        client.meta()

# ===== SNAPSMACK EOF =====
