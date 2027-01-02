// SHOTS FIRED's move box: CANCEL cancels, one press moves once, and a late
// answer does not close another post's box.
// Run: node tools/_shared/tests/test_linux_shots_fired_page.cjs
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const APP = process.env.SHOTS_APP_JS
  || path.join(__dirname, '..', '..', 'linux', 'shots-fired', 'web', 'app.js');

function page() {
  const nodes = {}, keys = [], calls = [];
  const node = (name) => nodes[name] = nodes[name] || {
    name, hidden: true, value: '', textContent: '', innerHTML: '', disabled: false, style: {},
    tagName: /date|time/.test(name) ? 'INPUT' : 'BUTTON', on: {},
    addEventListener(kind, fn) { this.on[kind] = fn; }, focus() {}, appendChild() {},
  };
  const box = {
    console, setTimeout, clearTimeout, window: { alert() {} }, parseInt, String,
    document: {
      querySelector: node,
      createElement: () => node('made' + Object.keys(nodes).length),
      addEventListener(kind, fn) { if (kind === 'keydown') keys.push(fn); else box.start = fn; },
    },
    blink: { call(name, ...args) {
      if (name === 'load_state') return Promise.resolve({ lookahead_choices: [60], lookahead_days: 60 });
      if (name === 'refresh') return Promise.resolve({ posts: [], notes: [], site_count: 0, lookahead_days: 60 });
      return new Promise((answer) => calls.push({ args, answer }));
    } },
  };
  vm.createContext(box);
  vm.runInContext(fs.readFileSync(APP, 'utf8'), box);
  const enter = (name) => {
    let pressed = true;
    keys.forEach((fn) => fn({ key: 'Enter', target: node(name), preventDefault() { pressed = false; } }));
    if (pressed && node(name).tagName === 'BUTTON') node(name).on.click();
  };
  return { box, node, calls, enter };
}
const post = (id) => ({ title: 'P' + id, site_name: 's', site_url: 'https://s.invalid', snap_id: id, date: '2027-01-02', time: '10:00' });
const settle = () => new Promise((r) => setTimeout(r, 5));

(async () => {
  let p = page();
  await p.box.start(); await settle();
  p.box.openMoveDialog(post(1));
  p.enter('#move-cancel');
  assert.strictEqual(p.calls.length, 0, 'Enter on CANCEL moved the post');
  assert.strictEqual(p.node('#move-backdrop').hidden, true);

  p.box.openMoveDialog(post(1));
  p.enter('#move-time'); p.enter('#move-time');
  assert.strictEqual(p.calls.length, 1, 'a second Enter sent the move again');

  p.enter('#move-cancel');
  p.box.openMoveDialog(post(2));
  p.calls[0].answer({ ok: true, new_when: 'later' });
  await settle();
  assert.strictEqual(p.node('#move-backdrop').hidden, false, "the first post's answer closed the second post's box");
  p.enter('#move-confirm');
  assert.strictEqual(p.calls.length, 2);
  assert.strictEqual(p.calls[1].args[1], 2);
  console.log('PASS: CANCEL cancels, one move per press, late answers stay with their post');
})().catch((e) => { console.error('FAIL:', e.message); process.exit(1); });

// ===== SNAPSMACK EOF =====
