"""Move static admin style="" attributes into assets/css/admin-quota.css.

Borrowed pattern (22addfff6, 1037D-1039D): each static attribute becomes a
`.main .<prefix>-sNN` class whose rule repeats the declarations with
!important. Skipped: values with PHP or variables, attributes inside <script>,
and tags a script restyles (EXCLUDE). Writes the edited pages in place and
prints the CSS block to append.

usage: python quota-move.py <repo-root>
"""
import re
import sys
from pathlib import Path

root = Path(sys.argv[1])
PAGES = [  # file, class prefix, first number
    ("smack-multisite-settings.php", "mssettings", 1),
    ("smack-multisite-blogroll.php", "multisite-blogroll", 23),
    ("smack-masthead.php", "masthead", 1),
    ("smack-2fa.php", "twofa", 1),
    ("smack-multisite-stats.php", "multisite-stats", 26),
]
EXCLUDE = [r'id="mh-cover-img"', r'id="copy-confirm"', r'onmouseover="this\.style']
# Not drawn on any fixture capture (stats data rows blocked locally, 2FA-on
# view, save messages), so their move cannot be proven; they stay inline.
# Keyed by page and 0-based order among the movable attributes.
KEEP_INLINE = {
    "smack-multisite-settings.php": {6, 7},
    "smack-multisite-blogroll.php": {0, 7, 8, 9},
    "smack-2fa.php": {0, 6, 7, 8},
    "smack-multisite-stats.php": set(range(0, 14)),
}
STYLE = re.compile(r'(?<![$\w-])style\s*=\s*"([^"]*)"', re.I)
DYNAMIC = re.compile(r'<\?|\$|\'\s*\.|\.\s*\'|"\s*\.|\.\s*"')


def script_ranges(src):
    return [(m.start(), m.end()) for m in re.finditer(r'<script\b.*?</script>', src, re.S | re.I)]


def tag_bounds(src, pos):
    """Start and end of the HTML tag containing pos, stepping over <?php ?>."""
    i = pos
    while i > 0:
        i -= 1
        if src[i] == '<' and src[i + 1] != '?':
            # make sure this '<' is not inside a PHP block
            php_open = src.rfind('<?', 0, i)
            php_close = src.rfind('?>', 0, i)
            if php_open == -1 or php_close > php_open:
                break
    start = i
    j = pos
    in_php = False
    while j < len(src):
        if src.startswith('<?', j):
            in_php = True; j += 2; continue
        if in_php and src.startswith('?>', j):
            in_php = False; j += 2; continue
        if not in_php and src[j] == '>':
            return start, j + 1
        j += 1
    raise RuntimeError('unterminated tag at %d' % pos)


css_blocks = []
total = 0
for name, prefix, first in PAGES:
    path = root / name
    src = open(path, encoding='utf-8', newline='').read()
    scripts = script_ranges(src)
    edits = []  # (start, end, replacement) on the tag text
    n = first
    ordinal_next = 0
    rules = []
    for m in STYLE.finditer(src):
        value = m.group(1)
        if value == '' or DYNAMIC.search(value):
            continue
        if any(a <= m.start() < b for a, b in scripts):
            continue
        t0, t1 = tag_bounds(src, m.start())
        tag = src[t0:t1]
        if any(re.search(x, tag) for x in EXCLUDE):
            continue
        ordinal = ordinal_next; ordinal_next += 1
        if ordinal in KEEP_INLINE.get(name, set()):
            continue
        cls = '%s-s%02d' % (prefix, n)
        n += 1
        decls = [d.strip() for d in ' '.join(value.split()).split(';') if d.strip()]
        rules.append('.main .%s { %s }' % (cls, ' '.join(d + ' !important;' for d in decls)))
        new_tag = tag[:m.start() - t0] + tag[m.end() - t0:]
        cm = re.search(r'(?<![\w-])class\s*=\s*"', new_tag)
        if cm:
            new_tag = new_tag[:cm.end()] + cls + ' ' + new_tag[cm.end():]
        else:
            new_tag = tag[:m.start() - t0] + 'class="%s"' % cls + tag[m.end() - t0:]
        edits.append((t0, t1, new_tag))
    for t0, t1, new_tag in sorted(edits, reverse=True):
        src = src[:t0] + new_tag + src[t1:]
    open(path, 'w', encoding='utf-8', newline='').write(src)
    total += len(rules)
    css_blocks.append('/* %s (%d) */\n%s' % (name, len(rules), '\n'.join(rules)))
    print('%-32s moved %d' % (name, len(rules)), file=sys.stderr)

print('\n\n'.join(css_blocks))
print('TOTAL %d' % total, file=sys.stderr)
