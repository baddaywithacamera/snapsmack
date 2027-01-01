"""
snap_site_scope — name the site a request is meant for (mutual-auth A1, SECAUDIT 054).

The fleet shares one key across sites, so a write a tool meant for site A would
be accepted by site B. The server can now refuse that — IF the tool says which
site it is talking to. This is the one line every tool adds:

    headers.update(snap_site_scope.header(site_url))
    # → {"X-Snap-Site": "example.com/alice"}   the site in that folder
    # → {"X-Snap-Site": "example.com/"}        the site at the top

Server side: core/api-site-scope.php. Off by default per site; ENFORCE refuses
a write that names a different site; REQUIRE also refuses writes that don't
name one — so every tool must send this before any site goes to REQUIRE.

A site on an older version reads only the domain and ignores the rest.

No network, no state. Safe to call with '' (returns {}).
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import re
from urllib.parse import quote, urlsplit

HEADER = "X-Snap-Site"


def host_of(site_url) -> str:
    """Lower-case host with no port from a site URL or bare host. '' if none."""
    u = str(site_url or "").strip()
    if not u:
        return ""
    if "://" not in u:
        u = "https://" + u
    try:
        host = (urlsplit(u).hostname or "").strip(".").lower()
    except ValueError:
        return ""
    return host


def _unreserved(match) -> str:
    char = chr(int(match[0][1:], 16))
    return char if re.fullmatch(r"[a-zA-Z0-9._~-]", char) else match[0].upper()


def site_of(site_url) -> str:
    """One exact site: domain, unusual port and folder. The top of a domain ends in
    a slash. '' if none. The address rule is the one snap_home.site_key uses for
    saved profiles; tests/fixtures/site-addresses.json holds both to it."""
    host = host_of(site_url)
    if not host:
        return ""
    u = str(site_url).strip()
    parts = urlsplit(u if "://" in u else "https://" + u)
    try:
        port = parts.port
    except ValueError:
        port = None
    usual = 80 if parts.scheme.lower() == "http" else 443
    path = quote(parts.path, safe="/%:@!$&'()*+,;=-._~")
    path = re.sub(r"%[0-9a-fA-F]{2}", _unreserved, path).rstrip("/")
    if path.rsplit("/", 1)[-1].lower().endswith(".php"):   # a saved address can end in a page
        path = path.rpartition("/")[0]
    return ((f"[{host}]" if ":" in host else host)
            + (f":{port}" if port not in (None, usual) else "") + (path or "/"))


def header(site_url) -> dict:
    """The header dict to merge into a request aimed at `site_url`."""
    h = site_of(site_url)
    return {HEADER: h} if h else {}

# ===== SNAPSMACK EOF =====
