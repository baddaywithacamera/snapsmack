// SNAPSMACK_EOF_HEADER
// Linux SMACK YOUR MOUTH: a typed reply is never lost when the queue is redrawn.
// The real app.js runs against a stand-in page; only the page and server are fake.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = process.env.MOUTH_APP_JS ||
  path.join(__dirname, '..', '..', 'linux', 'smack-your-mouth', 'web', 'app.js');

function page() {
  const elements = {}, calls = [], saved = { a: '', b: '' };
  const element = () => ({ value: '', children: [], style: {}, dataset: {}, classList: {
    add() {}, remove() {} }, appendChild(child) { this.children.push(child); }, focus() {} });
  const find = (name) => (elements[name] ||= element());
  const item = (id) => ({ item_id: id, status: 'pulled', action: 'none', reply_text: saved[id] });
  const state = () => ({ engine_ok: true, config: {}, sessions: [], fleet: [],
    queue: { counts: {}, items: [item('a'), item('b')] } });
  const context = vm.createContext({ console,
    document: { querySelector: find, getElementById: find, createElement: element, addEventListener() {} },
    blink: { async call(name, ...args) {
      calls.push(name);
      if (name === 'flush_replies') for (const [id, text] of args[0]) saved[id] = text;
      if (name === 'load_queue') return state().queue;
      if (name === 'pull_all') return { note: '', errors: [] };
      return state();
    } } });
  vm.runInContext(fs.readFileSync(file, 'utf8'), context);
  return { get: find, calls, saved, run: (code) => vm.runInContext(code, context) };
}

async function main() {
  for (const [what, act] of [
    ['a decision on another comment', (p) => p.run('onDecision("b", "approve")')],
    ['a pull', (p) => p.get('#btn-pull-all').onclick()],
    ['another batch', (p) => p.get('#session-select').onchange({ target: { value: 's2' } })],
    ['a new batch', (p) => p.get('#btn-new-session').onclick()],
  ]) {
    const p = page();
    await p.run('boot()');
    p.run('REPLY_EDITS.a = "typed, not saved"');
    await act(p);
    assert.equal(p.saved.a, 'typed, not saved', `${what} lost a typed reply`);
    const leave = p.calls.findIndex((c) => c === 'select_session' || c === 'new_session');
    if (leave >= 0) assert.ok(p.calls.indexOf('flush_replies') < leave, `${what}: saved too late`);
  }

  // No name chosen means the site's own reply name, as on Windows.
  const p = page();
  await p.run('boot()');
  assert.equal(p.get('#author').value, '');
  console.log('PASS: Linux SMACK YOUR MOUTH page');
}
main().catch((error) => { console.error(error); process.exit(1); });
// ===== SNAPSMACK EOF =====
