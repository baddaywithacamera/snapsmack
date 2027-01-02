// SNAPSMACK_EOF_HEADER
// Linux SMACK UP YOUR BACKUP: a job stays with the site it was started for.
// The real app.js runs against a small stand-in page; only the server is fake.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = process.env.SUYB_APP_JS ||
  path.join(__dirname, '..', '..', 'linux', 'smack-up-your-backup', 'web', 'app.js');

class Node {
  constructor(tag) {
    Object.assign(this, { tag, children: [], attrs: {}, style: {}, text: '', value: '',
      disabled: false, checked: false, handlers: {} });
    this.classList = { toggle() {}, add() {}, remove() {} };
  }
  setAttribute(name, value) {
    this.attrs[name] = value;
    if (name === 'value') this.value = value;
    if (name === 'disabled' || name === 'checked') this[name] = true;
  }
  addEventListener(name, run) { this.handlers[name] = run; }
  appendChild(child) { this.children.push(child); return child; }
  prepend(child) { this.children.unshift(child); }
  set innerHTML(_value) { this.children = []; this.text = ''; }
  set textContent(value) { this.children = []; this.text = String(value); }
  get textContent() { return this.text + this.children.map((c) => c.textContent).join(' '); }
  all() { return [this, ...this.children.flatMap((c) => c.all ? c.all() : [])]; }
  querySelectorAll(what) {
    const nodes = this.all();
    if (what[0] === '#') return nodes.filter((n) => n.attrs && n.attrs.id === what.slice(1));
    if (what === 'input[name=bkmode]:checked') return nodes.filter((n) => n.attrs.name === 'bkmode' && n.checked);
    return nodes.filter((n) => n.tag === what);
  }
  querySelector(what) { return this.querySelectorAll(what)[0] || null; }
}

function start() {
  const root = new Node('body');
  ['app', 'log', 'modal-root', 'profile-select', 'profile-warning'].forEach((id) => {
    const node = new Node('div'); node.attrs.id = id; root.appendChild(node);
  });
  root.createElement = (tag) => new Node(tag);
  root.createTextNode = (text) => { const n = new Node('#text'); n.text = text; return n; };
  root.addEventListener = () => {};
  const waiting = [];
  const calls = [];
  const alerts = [];
  const context = vm.createContext({
    console, document: root, confirm: () => false, alert: (text) => alerts.push(text),
    setTimeout: (run) => { context.tick = run; },
    blink: { call: (name, ...args) => new Promise((resolve, reject) => {
      calls.push([name, ...args]); waiting.push({ name, resolve, reject });
    }) },
  });
  vm.runInContext(fs.readFileSync(file, 'utf8') +
    "\nSTATE = { profiles: ['one', 'two'] }; ACTIVE_PROFILE = 'one'; renderBackup();", context);
  const settle = () => new Promise((resolve) => setImmediate(resolve));
  return {
    context, calls, alerts, root,
    run: (code) => vm.runInContext(code, context),
    get: (id) => root.querySelector('#' + id),
    async answer(name, value) {
      const at = waiting.findIndex((w) => w.name === name);
      assert.notEqual(at, -1, `nothing is waiting for ${name}`);
      waiting.splice(at, 1)[0].resolve(value);
      await settle();
    },
    choose(name) { this.run(`ACTIVE_PROFILE = '${name}'; renderActiveTab();`); },
  };
}
const status = (more) => ({ log: [], log_next: 0, pct: 0, stage: '', done: false, ...more });

async function main() {
  // The checks before a backup take time. Its site must not change under them.
  let p = start();
  p.run('onStartBackup()');
  p.choose('two');
  await p.answer('precheck_backup', { ok: true });
  await p.answer('check_resume', { found: true });
  await p.answer('clear_resume', {});
  await p.answer('start_backup', { job_id: 'job' });
  assert.deepEqual(p.calls.filter(([name]) => /precheck|resume|start_backup/.test(name))
    .map(([name, site]) => `${name} ${site}`),
  ['precheck_backup one', 'check_resume one', 'clear_resume one', 'start_backup one']);

  // The page is drawn again for the other site: still busy, and Cancel works.
  assert.equal(p.get('bk-start').disabled, true);
  p.choose('two');
  assert.equal(p.get('bk-start').disabled, true);
  assert.equal(p.get('bk-cancel').disabled, false);
  assert.match(p.get('bk-stage').textContent, /one/);
  p.get('bk-cancel').handlers.click();
  assert.deepEqual(p.calls.at(-1), ['cancel_job', 'job']);

  // A failure question cannot be closed without an answer, which hung the job.
  await p.answer('job_status', status({ ask: 'A file failed. Continue?' }));
  const buttons = p.get('modal-root').querySelectorAll('button').map((b) => b.textContent);
  assert.deepEqual(buttons, ['Abort', 'Continue anyway']);

  // The result names its own site.
  p.context.tick();
  await p.answer('job_status', status({ done: true, result: { success: true, files_downloaded: 1,
    files_skipped: 0, files_failed: 0 } }));
  assert.match(p.get('bk-log').textContent, /one: 1 downloaded/);
  assert.equal(p.get('bk-start').disabled, false);

  // One site's cloud list must not open while another is the one to restore.
  p = start();
  p.run("switchTab('restore'); $('#rs-source').value = 'cloud'; renderRestoreFields();");
  p.run('onBrowseCloud()');
  p.choose('two');
  await p.answer('list_cloud_backups', [{ id: '1', name: 'one.zip' }]);
  assert.equal(p.get('modal-root').children.length, 0);

  // A restore finishing on another tab still reports, and a sync can run beside it.
  p = start();
  p.run("switchTab('restore'); $('#rs-source').value = 'cloud'; renderRestoreFields(); restoreCloudId = '7';");
  p.run('onStartRestore()');
  await p.answer('start_restore', { job_id: 'restore' });
  p.run("switchTab('backup')");
  assert.equal(p.get('bk-start').disabled, true);
  p.run("syncSelected = 'copy'; switchTab('cloud_sync')");
  await p.answer('list_sync_jobs', ['copy']);
  assert.equal(p.get('cs-start').disabled, false);
  await p.answer('job_status', status({ done: true, result: { success: true, uploaded: 2,
    skipped: 0, failed: 0 } }));
  assert.match(p.get('log').textContent, /one: 2 uploaded/);
  assert.deepEqual(p.alerts, []);
  console.log('PASS: Linux backup jobs stay with their site');
}

main().catch((error) => { console.error(error); process.exit(1); });
// ===== SNAPSMACK EOF =====
