// SNAPSMACK_EOF_HEADER
// Linux COLD SNAP: the address and key boxes always come from one profile.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = process.env.COLDSNAP_APP_JS ||
  path.join(__dirname, '..', '..', 'linux', 'coldsnap', 'web', 'app.js');
const elements = {};
const element = () => ({
  value: '', textContent: '', hidden: true, children: [], style: {},
  classList: { add() {}, remove() {}, toggle() {}, contains: () => false },
  appendChild(child) { this.children.push(child); }, addEventListener() {},
});
let answer;
const context = vm.createContext({
  console,
  document: {
    querySelector: (name) => (elements[name] ||= element()),
    querySelectorAll: () => [], createElement: element, addEventListener() {},
  },
  window: { addEventListener() {} },
  blink: { call: async () => answer },
});
vm.runInContext(fs.readFileSync(file, 'utf8'), context);

(async () => {
  vm.runInContext(`wireConnection({ post_available: true, profiles: ['one', 'two'],
    config: { url: 'https://one.test', api_key: 'key-one' } })`, context);
  const picker = Object.values(elements).find((item) => item.onchange);
  const box = (name) => context.document.querySelector(name).value;
  assert.deepEqual([box('#url'), box('#api_key')], ['https://one.test', 'key-one']);

  picker.value = 'two';
  answer = { ok: true, url: 'https://two.test', api_key: '', message: '' };
  await picker.onchange();
  assert.deepEqual([box('#url'), box('#api_key')], ['https://two.test', ''],
    "one site's key stayed beside another site's address");

  answer = { ok: true, url: 'https://two.test', api_key: 'key-two', message: '' };
  await picker.onchange();
  assert.deepEqual([box('#url'), box('#api_key')], ['https://two.test', 'key-two']);
  console.log('PASS: Linux COLD SNAP keeps an address with its own key');
})().catch((error) => { console.error(error); process.exit(1); });
// ===== SNAPSMACK EOF =====
