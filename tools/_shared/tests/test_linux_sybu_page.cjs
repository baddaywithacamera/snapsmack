// SNAPSMACK_EOF_HEADER
// Linux SMACK YOUR BATCH UP: nothing is posted or changed on a site not shown.
// The real app.js runs against a stand-in page; only the page and server are fake.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = process.env.SYBU_APP_JS ||
  path.join(__dirname, '..', '..', 'linux', 'sybu', 'web', 'app.js');

function page() {
  const elements = {};
  const element = () => ({
    value: '', textContent: '', className: '', children: [], style: {}, dataset: {}, handlers: {},
    html: '', get innerHTML() { return this.html; },
    set innerHTML(value) { this.html = value; this.children = []; },
    appendChild(child) { this.children.push(child); }, prepend() {}, remove() {},
    addEventListener(name, run) { (this.handlers[name] ||= []).push(run); },
    parts: {}, querySelector(name) { return (this.parts[name] ||= element()); },
    querySelectorAll() { return []; },
    classList: { add() {}, remove() {}, toggle() {}, contains() { return true; } },
  });
  const find = (name) => (elements[name] ||= element());
  const waiting = [], calls = [], timers = [];
  const context = vm.createContext({
    console,
    document: { querySelector: find, getElementById: (id) => find('#' + id),
      querySelectorAll: () => [], createElement: element, addEventListener() {} },
    setTimeout: (run) => { timers.push(run); return timers.length; }, clearTimeout() {},
    blink: { call: (name, ...args) => new Promise((resolve, reject) => {
      calls.push([name, ...args]); waiting.push({ name, args, resolve, reject });
    }) },
  });
  vm.runInContext(fs.readFileSync(file, 'utf8') + '\nwireConfig(); wirePost(); wireSettings();', context);
  const settle = () => new Promise((resolve) => setImmediate(resolve));
  return {
    calls, timers, get: find, settle, run: (code) => vm.runInContext(code, context),
    async answer(name, value, which = () => true) {
      const at = waiting.findIndex((w) => w.name === name && which(w.args));
      assert.notEqual(at, -1, `nothing is waiting for ${name}`);
      waiting.splice(at, 1)[0].resolve(value);
      await settle();
    },
  };
}
const site = (name) => ({ base_url: `https://${name}.test`, categories: [name], albums: [],
  site_mode: '', mode_tab: '' });
const profile = (name) => ({ url: `https://${name}.test`, api_key: 'k', google_credentials: '',
  drive_folder_id: '', gemini_api_key: '', copyright_text: '', default_category: '',
  default_album: '', default_orientation: 'auto', drive_enabled: false });
const isFor = (name) => (args) => args[0] === `https://${name}.test`;

async function main() {
  // Picking a site connects to it, and a slower answer about another is ignored.
  let p = page();
  p.get('#postProfile').value = 'one';
  p.run('applyPostProfile()');
  await p.answer('profile_apply_to_post', profile('one'));
  p.get('#postProfile').value = 'two';
  p.run('applyPostProfile()');
  await p.answer('profile_apply_to_post', profile('two'));
  await p.answer('connect', site('two'), isFor('two'));
  await p.answer('connect', site('one'), isFor('one'));
  assert.equal(p.run('S.site'), 'https://two.test');
  assert.deepEqual([...p.run('S.cats')], ['two']);

  // Two quick picks: the slower first profile does not fill the page.
  p = page();
  p.get('#postProfile').value = 'one'; p.run('applyPostProfile()');
  p.get('#postProfile').value = 'two'; p.run('applyPostProfile()');
  await p.answer('profile_apply_to_post', profile('two'), (args) => args[0] === 'two');
  await p.answer('profile_apply_to_post', profile('one'), (args) => args[0] === 'one');
  assert.equal(p.get('#url').value, 'https://two.test');

  // The Connect button itself never says yes to a question nobody was asked.
  p = page();
  p.get('#url').value = 'https://one.test';
  p.get('#connectBtn').onclick({ type: 'click' });
  assert.equal(p.calls.at(-1)[0], 'connect');
  assert.equal(p.calls.at(-1)[4], false);
  await p.answer('connect', site('one'));

  // One site's list of posts, and searches still waiting, end when the site changes.
  p.run('backfillLoad()');
  await p.answer('backfill_list', { drive_ready: true, site: 'https://one.test',
    rows: [{ snap_id: 7, img_title: 'x', img_date: '' }] });
  const row = p.get('#backfillRows').children[0];
  row.querySelector('.bf-save').onclick();
  assert.deepEqual(p.calls.at(-1), ['backfill_save', 7, '', 'https://one.test']);
  p.get('#url').value = 'https://two.test';
  p.get('#url').handlers.change.forEach((run) => run());
  assert.ok(p.calls.some(([name, url]) => name === 'leave_site' && url === 'https://two.test'));
  assert.equal(p.get('#siteLbl').textContent, 'NOT CONNECTED');
  assert.equal(p.get('#backfillRows').children.length, 0);
  p.timers.forEach((run) => run());
  assert.ok(!p.calls.some(([name]) => name === 'backfill_auto'));
  console.log('PASS: Linux batch posting stays with the site shown');
}

main().catch((error) => { console.error(error); process.exit(1); });
// ===== SNAPSMACK EOF =====
