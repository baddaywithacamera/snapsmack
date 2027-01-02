// SNAPSMACK_EOF_HEADER
// The Linux SNAP HQ prompt page: an answer that arrives late stays with its site.
// The real app.js runs against a stand-in page; only the page and server are fake.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(
  path.join(__dirname, '..', '..', 'linux', 'hub', 'web', 'app.js'), 'utf8');
const FOLDER_KEY = 'b.test--' + 'f'.repeat(64);

function page() {
  const elements = {};
  const element = () => ({
    value: '', textContent: '', className: '', innerHTML: '',
    children: [], appendChild(child) { this.children.push(child); },
    prepend() {}, addEventListener() {}, setAttribute(name, value) { this[name] = value; },
    getAttribute(name) { return this[name]; },
    classList: { add() {}, remove() {} },
  });
  const waiting = [];
  const context = vm.createContext({
    console,
    document: {
      querySelector: (name) => (elements[name] ||= element()),
      querySelectorAll: () => [], createElement: element, addEventListener() {},
    },
    window: { confirm: (text) => { context.question = text; return true; } },
    blink: { call: (name, ...args) => new Promise((resolve, reject) =>
      waiting.push({ name, args, resolve, reject })) },
  });
  vm.runInContext(source + `
    STATE.prompt_sites = ['a.test', '${FOLDER_KEY}'];
    STATE.prompt_names = { 'a.test': 'a.test', '${FOLDER_KEY}': 'b.test/blog' };`, context);
  const get = (name) => context.document.querySelector(name);
  return { context, waiting, get, run: (code) => vm.runInContext(code, context) };
}

async function main() {
  // A live prompt fetched for one site must not appear under another.
  let p = page();
  p.get('#psite').value = 'a.test';
  let fetching = p.run('onPullOne()');
  p.get('#psite').value = FOLDER_KEY;
  let choosing = p.run('onSiteSelected()');
  p.waiting[1].resolve({ prompt: 'prompt B' }); await choosing;
  p.waiting[0].resolve({ prompt: 'prompt A' }); await fetching;
  assert.equal(p.get('#ptext').value, 'prompt B');

  // Two quick site changes: the slower first answer loses.
  p = page();
  p.get('#psite').value = 'a.test';
  const first = p.run('onSiteSelected()');
  p.get('#psite').value = FOLDER_KEY;
  const second = p.run('onSiteSelected()');
  p.waiting[1].resolve({ prompt: 'prompt B' }); await second;
  p.waiting[0].resolve({ prompt: 'prompt A' }); await first;
  assert.equal(p.get('#ptext').value, 'prompt B');

  // The last site's prompt is not left beside the new site's name while loading.
  p = page();
  p.get('#ptext').value = 'prompt A';
  p.get('#psite').value = FOLDER_KEY;
  p.run('onSiteSelected()');
  assert.equal(p.get('#ptext').value, '');

  // A failure for the old site is not shown as the new site's.
  p = page();
  p.get('#psite').value = 'a.test';
  fetching = p.run('onPullOne()');
  p.get('#psite').value = FOLDER_KEY;
  choosing = p.run('onSiteSelected()');
  p.waiting[1].resolve({ prompt: 'prompt B' }); await choosing;
  p.waiting[0].reject(new Error('unreachable')); await fetching;
  assert.equal(p.get('#psync_status').textContent, '');

  // The ordinary case still works, and the question names the folder.
  p = page();
  p.get('#psite').value = FOLDER_KEY;
  fetching = p.run('onPullOne()');
  p.waiting[0].resolve({ prompt: 'live B' }); await fetching;
  assert.equal(p.get('#ptext').value, 'live B');
  const pushing = p.run('onPushOne()');
  assert.match(p.context.question, /Send this prompt to b\.test\/blog\?/);
  assert.deepEqual([...p.waiting[1].args], [FOLDER_KEY, 'live B']);
  p.waiting[1].resolve({ pushed: true }); await pushing;
  assert.match(p.get('#psync_status').textContent, /b\.test\/blog/);
  console.log('PASS: Linux SNAP HQ prompts stay with their site');
}

main().catch((error) => { console.error(error); process.exit(1); });
// ===== SNAPSMACK EOF =====
