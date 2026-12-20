"""TICKET WICKET — tickets carry nobody's name.

Sean, 2026-10-17: "tickets never contain info that identifies the user who
submitted it."

This is the rule that makes public-by-default safe, and it is absolute — not a
default, not a preference. Every ticket goes in the tracking forum whatever
channel it arrived on, so getting this wrong publishes a person. It is the
highest-stakes routine action in the tool.

Two things worth being explicit about:

  * The ticket is written ABOUT THE PROBLEM, never as a reprint of what
    arrived. The reporter's words may inform it; they are not quoted.
  * The store keeps the original verbatim and private. The forum gets the
    anonymised ticket. These are two different artefacts and confusing them
    publishes somebody.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import re

_IPV4 = re.compile(r"\b\d{1,3}(?:\.\d{1,3}){3}\b")
_IPV6 = re.compile(r"\b(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}\b", re.IGNORECASE)
_EMAIL = re.compile(r"\b[\w.+-]+@[\w-]+\.[\w.-]+\b")
_URL = re.compile(r"https?://[^\s'\"<>)]+", re.IGNORECASE)
_DOMAIN = re.compile(
    r"\b(?:[a-z0-9][a-z0-9-]*\.)+(?:ca|com|net|org|fyi|day|ing|io|dev|photography)\b",
    re.IGNORECASE)
_WINPATH = re.compile(r"[A-Za-z]:\\[^\s'\"]+")
_NIXPATH = re.compile(r"(?:/home|/Users|/var/www)/[\w./-]+")
_HANDLE = re.compile(r"@[A-Za-z0-9_][A-Za-z0-9_.-]{2,}")
_KEYISH = re.compile(r"\b[0-9a-f]{24,}\b", re.IGNORECASE)
_QUERY = re.compile(r"\?[^\s'\"]+")

# Phrases that name a person even with the address stripped.
_SELF = re.compile(
    r"\b(my name is|i am|i'm|this is)\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?", re.IGNORECASE)

# @-tokens that look like a handle but name no one. A real fediverse handle is
# "@user" or "@user@host"; these CSS at-rules and doc/decorator tags never are.
# Matched as the WHOLE token after '@' (at-rules/tags are followed by a space or
# brace, so the regex token is exactly the keyword), so "@media_person" — a real
# handle — is NOT excluded.
_AT_NONHANDLE = frozenset({
    # CSS at-rules (this is what blocked the bug sync: "@font-face" read as a handle)
    "charset", "import", "namespace", "media", "supports", "document",
    "page", "font-face", "font-feature-values", "keyframes", "viewport",
    "counter-style", "property", "layer", "container", "scope",
    "starting-style", "-webkit-keyframes", "-moz-keyframes",
    # PHPDoc / JSDoc / docblock tags
    "param", "return", "returns", "var", "type", "throws", "deprecated",
    "see", "link", "since", "author", "method", "example", "package",
    "todo", "api", "internal", "inheritdoc", "override", "template",
    "extends", "implements", "uses", "global", "const",
    # Python / JS decorators
    "staticmethod", "classmethod", "abstractmethod", "dataclass",
    "cached_property", "patch", "fixture", "mark", "pytest", "app",
})


# Hosts that belong to nobody whose privacy this guard exists to protect: the
# vendor's own public website, and the reserved names a ticket uses when it
# needs to SHOW a hostname rather than report one.
#
# Why this list exists. On 20 November 2026 the backlog went to the board and
# 24 tickets were refused for naming "someone" they did not name. Eleven said
# snapsmack.ca -- the vendor site, the one a prospective user reads, discussed
# as the subject of the ticket. One cited schema.org for JSON-LD. One used
# example.com the way every RFC does. Blocking those protects no reporter and
# costs a published ticket, and the refusal reads as though the body leaked a
# person, which sends whoever is posting looking for something that is not
# there.
#
# The list is EXACT hostnames, not suffixes, and that is the whole safety of
# it: a customer site at anything.snapsmack.ca is still caught, because a
# wildcard here would publish exactly the sites this guard is for.
_PUBLIC_HOSTS = frozenset({
    "snapsmack.ca", "www.snapsmack.ca",            # the vendor's own site
    "schema.org", "www.schema.org", "w3.org", "www.w3.org",   # specs
    "example.com", "example.org", "example.net",   # RFC 2606 documentation
})

# A product name spelled like a domain, written the way the product writes
# it. Only that exact text is let through as a bare word (SS-2073: "Paint.NET"
# held a ticket back as if it were a site). A paint.net LINK, or the name in
# any other spelling, is still caught (Codex review, room 19113).
# Only the bare word: followed by / ? # : or another word character it is a
# link or an address, and is still caught (Muse review, room 19115).
_PRODUCT_BARE = re.compile(r"(?<![\w.])Paint\.NET(?![\w/?#:]|\.\w)")

# "%@3840" is a width (a percentage at 3840 px), not a fediverse handle
# (SS-2073 false alarm). Only that exact percent-at-digits form is set aside
# before handles are looked for; "@3840" on its own is still caught (Codex
# review, room 19113).
# Only as a whole token followed by a layout separator (space, comma,
# semicolon, closing bracket, table bar or end of text): "%@3840-x" or
# "%@3840.site" is a handle with a suffix and is still caught (Codex review,
# room 19121).
_PERCENT_AT_WIDTH = re.compile(r"%@\d+(?=[\s,;)|\]]|$)")

# Reporter values that name nobody. The store records WHO reported a ticket so
# that the gate can refuse a body that still says it; a role word recorded in
# that field carries no identity, and treating it as one blocks the ordinary
# English the ticket needs. Twelve tickets had the reporter recorded as the
# literal word "owner", so every sentence containing "the owner" -- the phrase
# the product itself uses -- was read as naming the reporter.
#
# A real name stays a real name. Only these exact role words are ignored.
_GENERIC_REPORTERS = frozenset({
    "owner", "admin", "administrator", "agent", "agents", "anon", "anonymous",
    "customer", "guest", "internal", "member", "none", "reporter", "staff",
    "support", "team", "unknown", "user", "users", "visitor",
    # Where a ticket came from, not who: the Brain Trust room, an audit
    # (SS-2073; PM ruling, room 19106).
    "room", "audit",
})


def _url_is_public(url: str) -> bool:
    """True if a URL points at a host on the public list.

    The host is taken as the text between the scheme and the first '/', '?' or
    '#', with any userinfo and port removed. A URL anywhere else is still
    replaced whole, because its path carries album slugs and its query carries
    search terms.
    """
    rest = re.sub(r"(?i)^https?://", "", url)
    host = re.split(r"[/?#]", rest, 1)[0]
    host = host.rsplit("@", 1)[-1].split(":", 1)[0]
    return bool(host) and host.lower() in _PUBLIC_HOSTS


def _is_identifying_domain(token: str) -> bool:
    """True if a hostname belongs to someone this guard protects.

    Matched EXACTLY against _PUBLIC_HOSTS, so a subdomain of the vendor's site
    -- which is how the fleet's own sites are addressed -- is still caught.
    """
    return token.lower() not in _PUBLIC_HOSTS


def _identifying_terms(extra) -> list:
    """The reporter identifiers worth looking for: real ones, not role words."""
    return [t for t in (extra or [])
            if t and len(t) > 3 and t.strip().lower() not in _GENERIC_REPORTERS]


def _is_handle(token: str) -> bool:
    """True if an @token is a real fediverse handle, not a CSS at-rule or a
    docblock/decorator tag (@font-face, @media, @param, @staticmethod…)."""
    return token[1:].lower() not in _AT_NONHANDLE  # drop the leading '@'


def _is_keyish(token: str) -> bool:
    """True if a hex run is key-shaped, EXCLUDING a 40-char git SHA-1. Real
    secrets here are 64 hex (public key) or 128 hex (private key); commit SHAs
    are 40 hex and are safe to keep in a ticket body."""
    return len(token) != 40


def scrub(text: str, extra=None) -> str:
    """Strip anything that identifies the reporter, their site or their visitors.

    Order matters. URLs and paths first because they carry the domain and album
    slugs; addresses next; secrets last.
    """
    out = text or ""
    for term in sorted(set(_identifying_terms(extra)), key=len, reverse=True):
        out = re.sub(re.escape(term), "[removed]", out, flags=re.IGNORECASE)
    out = _URL.sub(lambda m: m.group(0) if _url_is_public(m.group(0)) else "[a site]", out)
    out = _WINPATH.sub("[a path]", out)
    out = _NIXPATH.sub("[a path]", out)
    out = _QUERY.sub("", out)
    out = _EMAIL.sub("[an address]", out)
    out = _IPV4.sub("[an address]", out)
    out = _IPV6.sub("[an address]", out)
    out = _DOMAIN.sub(
        lambda m: "[a site]" if _is_identifying_domain(m.group(0)) else m.group(0), out)
    out = _HANDLE.sub(lambda m: "[a handle]" if _is_handle(m.group(0)) else m.group(0), out)
    out = _KEYISH.sub(lambda m: "[a key]" if _is_keyish(m.group(0)) else m.group(0), out)
    out = _SELF.sub("someone", out)
    return out


def people_path(store_path: str) -> str:
    """Where the owner keeps the names of people who must never be posted.

    Beside the ticket store, on the owner's machine, and never in the
    repository: the repository is public, so a list of private names checked
    into it would publish the very names it exists to protect.
    """
    import os
    return os.path.join(os.path.dirname(os.path.abspath(store_path)), "people.txt")


def load_people(path: str) -> list:
    """One name per line; blank lines and lines starting with # are skipped.
    A missing file is an empty list (and the old behaviour)."""
    try:
        with open(path, encoding="utf-8") as handle:
            lines = handle.read().splitlines()
    except OSError:
        return []
    return [ln.strip() for ln in lines if ln.strip() and not ln.strip().startswith("#")]


def check(text: str, extra=None, people=None) -> list:
    """What is still identifying in a finished ticket body.

    Belt and braces: a scrubber nobody checks is a scrubber trusted for no
    reason. The CLI refuses to post when this returns anything.

    `people` are names that must never appear, whoever reported the ticket
    (SS-2073). Before it existed only the ticket's OWN reporter was searched
    for, so a ticket with an empty or different reporter that said "Sean was
    adding a new site" passed, and 17 such tickets nearly went to the board on
    20 December 2026. Matched as whole words, ignoring case, so a short name
    does not fire inside another word.
    """
    problems = []
    body = text or ""
    for term in _identifying_terms(extra):
        if re.search(re.escape(term), body, re.IGNORECASE):
            problems.append(f"the reporter's own identifier: {term}")
    for name in people or []:
        if name and re.search(r"(?<![\w])" + re.escape(name) + r"(?![\w])", body, re.IGNORECASE):
            problems.append(f"a person's name: {name}")
    for label, pattern, keep in (
        ("an email address", _EMAIL, None),
        ("an IP address", _IPV4, None),
        ("a URL", _URL, lambda u: not _url_is_public(u)),
        ("a domain", _DOMAIN, _is_identifying_domain),
        ("a filesystem path", _WINPATH, None),
        ("a filesystem path", _NIXPATH, None),
        ("a fediverse handle", _HANDLE, _is_handle),
        ("something key-shaped", _KEYISH, _is_keyish),
    ):
        # Report the first REAL hit per pattern; a filtered-out match (a CSS
        # at-rule, a git SHA) must not be the thing that blocks a post.
        if pattern is _HANDLE:
            scanned = _PERCENT_AT_WIDTH.sub("%", body)
        elif pattern is _DOMAIN:
            scanned = _PRODUCT_BARE.sub("", body)
        else:
            scanned = body
        for hit in pattern.finditer(scanned):
            if keep is None or keep(hit.group(0)):
                problems.append(f"{label}: {hit.group(0)[:60]}")
                break
    return problems


def post_title(ticket) -> str:
    """The thread title a post gets. Published too, so it is checked too."""
    return f"{ticket.id} · {ticket.title}"


def allowed_path(store_path: str) -> str:
    """The owner's allow-list, beside people.txt: reporter identifiers that
    may appear in a post (SS-2073; PM ruling, room 19106 -- Sean waived his
    own name, and agent names are AI authorship stated plainly). Never in the
    repository."""
    import os
    return os.path.join(os.path.dirname(os.path.abspath(store_path)), "allowed.txt")


def post_problems(ticket, store_path: str) -> list:
    """Everything that would identify someone in what a post PUBLISHES: the
    thread title and the post body together, against the ticket's own
    reporter and the owner's list of names (SS-2073).

    The one check every posting path uses. Before it, the command line
    checked the body only and the TICKET WICKET window checked the body
    without the names list, so a name in a title, or any listed name posted
    from the window, still went out (Muse's review of 8174b3052).
    """
    allowed = {x.lower() for x in load_people(allowed_path(store_path))}
    secrets = [x for x in (ticket.reporter, ticket.reporter_channel)
               if x and x.strip().lower() not in allowed]
    people = load_people(people_path(store_path))
    return check(post_title(ticket) + "\n" + forum_post(ticket), secrets, people)


def forum_post(ticket) -> str:
    """The public ticket, as it appears in the tracking forum.

    Written about the problem. The reporter, their channel and the original
    message are in the store and are not here.
    """
    # NO MARKDOWN. The forum renderer escapes the body and honours newlines
    # and [img:N]; it has never read markdown, so "**SS-1067**" put the
    # asterisks on the page. This template is why all 49 ticket threads on the
    # board show them, not just the two whose bodies happened to contain any.
    # The id is distinctive enough on its own; emphasis goes in CAPITALS.
    lines = [
        f"{ticket.id} · {ticket.band} · {ticket.state}",
        "",
        ticket.body or ticket.title,
        "",
    ]
    if ticket.affected > 1:
        lines.append(f"Affected installs: {ticket.affected}")
    if ticket.links:
        for k, v in sorted(ticket.links.items()):
            lines.append(f"{k}: {v}")
        lines.append("")
    lines.append(
        "Press AFFECTED if this is happening to you as well, and follow the "
        "thread for updates. Nothing on this ticket identifies who reported it.")
    return "\n".join(lines)

# ===== SNAPSMACK EOF =====
