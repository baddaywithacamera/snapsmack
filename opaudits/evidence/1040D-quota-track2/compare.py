import hashlib, json, re, sys
from pathlib import Path
cap = Path(sys.argv[1]); block = Path(sys.argv[2]).read_text(encoding='utf-8')
mine = re.findall(r'^\.main \.([a-z-]+-s\d\d) ', block, re.M)
present = set(); rows = []; comp_diffs = 0
for st in ('plain', 'populated'):
    b, a = cap / f'before-{st}', cap / f'after-{st}'
    names = json.loads((b / 'captures.json').read_text())['checked']
    assert names == json.loads((a / 'captures.json').read_text())['checked'], st
    present |= set(json.loads((a / 'captures.json').read_text())['present'])
    cb = json.loads((b / 'computed.json').read_text()); ca = json.loads((a / 'computed.json').read_text())
    for n in names:
        same = hashlib.sha256((b / n).read_bytes()).digest() == hashlib.sha256((a / n).read_bytes()).digest()
        d = [k for k in set(cb[n]) | set(ca[n]) if cb[n].get(k) != ca[n].get(k)]
        comp_diffs += len(d)
        rows.append((st, n, same, len(d), d[:2]))
ident = sum(1 for r in rows if r[2])
print(f'{ident}/{len(rows)} captures byte-identical; computed-style differences: {comp_diffs}')
for r in rows:
    if not r[2] or r[3]: print('  DIFF', r)
shown = [c for c in mine if c in present]; unseen = [c for c in mine if c not in present]
print(f'moved classes: {len(mine)}; drawn in some capture: {len(shown)}; never drawn: {len(unseen)}')
print('  never drawn:', ' '.join(unseen))
