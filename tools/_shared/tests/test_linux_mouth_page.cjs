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
  const elements = {}, calls = [], saved = { a: '', b: '' }, drawn = [], during = {}, into = [];
  const element = () => ({ value: '', children: [], style: {}, dataset: {}, classList: {
    add() {}, remove() {} }, appendChild(child) { this.children.push(child); }, focus() {} });
  const find = (name) => (elements[name] ||= element());
  const item = (id) => ({ item_id: id, status: 'pulled', action: 'none', reply_text: saved[id] });
  const state = () => ({ engine_ok: true, config: {}, sessions: [], current_session: 's1', fleet: [],
    queue: { counts: {}, items: [item('a'), item('b')] } });
  const context = vm.createContext({ console,
    document: { querySelector: find, getElementById: find, createElement: (tag) => {
      const made = element(); if (tag === 'textarea') drawn.push(made); return made; }, addEventListener() {} },
    blink: { async call(name, ...args) {
      calls.push(name);
      if (name === 'flush_replies') into.push(args[1]);
      if (name === 'flush_replies') for (const [id, text] of args[0]) saved[id] = text;
      if (name === 'load_queue') {
        const queue = state().queue;
        if (during.load_queue) during.load_queue();       // the owner types while it loads
        return queue;
      }
      if (during[name]) during[name]();
      if (name === 'sync_preview') return { count: 1, deletes: 0, sites: ['https://one.test'] };
      if (name === 'sync_run') return { ok: 1, fail: 0, note: '' };
      if (name === 'pull_all') return { note: '', errors: [] };
      return state();
    } } });
  vm.runInContext(fs.readFileSync(file, 'utf8'), context);
  return { get: find, calls, saved, drawn, during, into, run: (code) => vm.runInContext(code, context) };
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

  // Typing that arrives while the queue is loading stays, on screen and to be saved.
  {
    const p = page();
    await p.run('boot()');
    const box = p.drawn[0];
    box.value = 'first'; box.oninput();
    p.during.load_queue = () => { p.during.load_queue = null; box.value = 'first, second'; box.oninput(); };
    await p.run('onDecision("b", "approve")');
    assert.equal(p.saved.a, 'first');
    assert.equal(p.drawn.at(-2).value, 'first, second', 'the redraw lost later typing');
    await p.run('reloadQueue()');
    assert.equal(p.saved.a, 'first, second', 'later typing was never saved');
  }

  // Typing goes on while another batch is opened, and is saved in the batch it was typed in.
  for (const fails of [false, true]) {
    const p = page();
    await p.run('boot()');
    const box = p.drawn[0];
    p.during.select_session = () => {
      assert.ok(!box.readOnly, 'the box was locked');
      box.value = 'last words'; box.oninput();
      if (fails) throw new Error('no');
    };
    await p.get('#session-select').onchange({ target: { value: 's2' } });
    if (fails) await p.run('reloadQueue()');
    assert.equal(p.saved.a, 'last words');
    assert.deepEqual(p.into, ['s1']);
  }

  // Comments cannot be changed while they are being sent, whether or not it works.
  for (const fails of [false, true]) {
    const p = page();
    await p.run('boot()');
    p.run('askConfirm = async () => true');
    let locked;
    p.during.sync_run = () => { locked = p.get('#queue').inert; if (fails) throw new Error('no'); };
    await p.run('onSync()');
    assert.equal(locked, true, 'a decision could be changed while it was sent');
    assert.ok(!p.get('#queue').inert, 'the queue stayed locked');
  }

  // No name chosen means the site's own reply name, as on Windows.
  const p = page();
  await p.run('boot()');
  assert.equal(p.get('#author').value, '');
  console.log('PASS: Linux SMACK YOUR MOUTH page');
}
main().catch((error) => { console.error(error); process.exit(1); });
// ===== SNAPSMACK EOF =====
