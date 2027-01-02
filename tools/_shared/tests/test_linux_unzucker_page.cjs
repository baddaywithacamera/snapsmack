// SNAPSMACK_EOF_HEADER
// Linux UNZUCKER: the connection shown is the one posts go to.
// The real app.js runs against a stand-in page; only the page and server are fake.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = process.env.UNZUCKER_APP_JS ||
  path.join(__dirname, '..', '..', 'linux', 'unzucker', 'web', 'app.js');

function page() {
  const elements = {};
  const element = () => ({
    value: '', textContent: '', className: '', children: [], style: {}, dataset: {}, parts: {},
    html: '', get innerHTML() { return this.html; },
    set innerHTML(value) { this.html = value; this.children = []; },
    appendChild(child) { this.children.push(child); }, insertBefore() {}, prepend() {}, focus() {},
    addEventListener(name, run) { this['on' + name] = run; },
    querySelector(name) { return (this.parts[name] ||= element()); },
    marks: new Set(),
    get classList() { const m = this.marks; return { add: (c) => m.add(c),
      remove: (...c) => c.forEach((x) => m.delete(x)),
      toggle: (c, on) => (on ? m.add(c) : m.delete(c)) }; },
  });
  const find = (name) => (elements[name] ||= element());
  const waiting = [];
  const context = vm.createContext({
    console,
    document: { querySelector: find, querySelectorAll: () => [], createElement: element,
      createTextNode: element, addEventListener() {} },
    IntersectionObserver: class { observe() {} disconnect() {} unobserve() {} },
    setInterval: () => 1, clearInterval() {}, setTimeout: () => 1, clearTimeout() {},
    blink: { call: (name, ...args) => new Promise((resolve) => {
      waiting.push({ name, args, resolve });
    }) },
  });
  vm.runInContext(fs.readFileSync(file, 'utf8'), context);
  const settle = () => new Promise((resolve) => setImmediate(resolve));
  return {
    get: find, settle, run: (code) => vm.runInContext(code, context),
    async answer(name, value, which = () => true) {
      const at = waiting.findIndex((w) => w.name === name && which(w.args));
      assert.notEqual(at, -1, `nothing is waiting for ${name}`);
      waiting.splice(at, 1)[0].resolve(value);
      await settle();
    },
  };
}
const cell = (index, status) => ({ index, status, excluded: false, image_count: 1,
  first_image: '', tg_group: 0, tg_slot: 0 });

async function main() {
  // A slower earlier Connect does not change what the window says.
  let p = page();
  p.get('#api-key').value = 'k';
  p.get('#url').value = 'https://one.test'; p.run('onConnect()');
  p.get('#url').value = 'https://two.test'; p.run('onConnect()');
  await p.answer('connect', { cats: 2, albums: 2 }, (args) => args[0] === 'https://two.test');
  await p.answer('connect', { stale: true }, (args) => args[0] === 'https://one.test');
  assert.equal(p.get('#conn-label').textContent, 'Connected — 2 cats, 2 albums');

  // The resume question names the site the saved progress is for.
  p = page();
  p.run('asked = []; modalConfirm = async (title, text) => { asked.push(text); return true; };');
  p.get('#export').value = 'folder';
  p.run('onParse()');
  await p.answer('parse_export', { errors: [], suggested_job_name: 'j',
    existing_job: { job_name: 'j', upload_count: 3, site: 'one.test' } });
  assert.match(p.run('asked[0]'), /3 post\(s\) already uploaded to one\.test\./);

  // Ticks belonging to another site are gone once the run starts.
  p = page();
  p.run('modalConfirm = async () => true; showGrid = () => {};');
  p.run(`renderGrid([${JSON.stringify(cell(0, 'ok'))}])`);
  const shown = p.get('.cell[data-index="0"]');
  shown.classList.add('st-ok');
  p.run('onPost()');
  await p.answer('migration_preview', { count: 1, dest: 'two.test', trigram_count: 0 });
  await p.answer('start_migration', { total: 1, posts: [cell(0, 'pending')] });
  assert.equal(shown.marks.has('st-ok'), false);
  assert.equal(p.run('S.cells[0].status'), 'pending');
  console.log('PASS: Linux UNZUCKER posts to the site shown');
}

main().catch((error) => { console.error(error); process.exit(1); });
// ===== SNAPSMACK EOF =====
