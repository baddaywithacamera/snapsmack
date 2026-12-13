// SNAPSMACK_EOF_HEADER
// Hub push page (smack-fleet-settings.php): CHOOSE BLOGS has a select-all / none box in
// its Send header (Sean, PM 13730: "need select all on right"). About 28 blogs
// had to be ticked one by one.
//
// Runs the page's REAL script, assets/js/smack-push-it-select-all.js, in Chromium over
// a table with the page's own ids and field names (checked against the page
// source below). Real clicks and a real Space key press.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const root = path.resolve(__dirname, '..');
const PAGE = fs.readFileSync(path.join(root, 'smack-fleet-settings.php'), 'utf8');
const SCRIPT = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-push-it-select-all.js'), 'utf8');
assert.ok(/<script src="assets\/js\/smack-push-it-select-all\.js[^"]*"/.test(PAGE), 'smack-fleet-settings.php loads the select-all script');
// Its inventory entry declares no security signals; hold it to that.
assert.ok(SCRIPT.match(/fetch\(|XMLHttpRequest|innerHTML|eval\(/) === null, 'the script makes no request and writes no markup');
const m = ['<script>' + SCRIPT + '</script>'];
assert.ok(PAGE.includes('id="push-spokes-all"') && PAGE.includes('name="spoke_ids[]"'),
  'the page has the header box and the per-blog Send boxes this fixture copies');
const BEFORE = require('node:child_process').execFileSync('git', ['show', 'v0.7.1018D:smack-push-it.php'], { cwd: root, encoding: 'utf8' });

const rows = (n, checked) => Array.from({ length: n }, (_, i) =>
  `<tr><th scope="row">Blog ${i + 1}</th><td><input type="checkbox" name="spoke_ids[]" value="${i + 1}"${checked.includes(i) ? ' checked' : ''}></td></tr>`).join('');
const html = (checked) => `<!doctype html><html><body><p id="fleet-selected-count"></p><table><thead><tr><th>Blog</th><th><label class="fleet-select-all">Send
  <input type="checkbox" id="push-spokes-all" aria-label="Send to every blog in this list"></label></th></tr></thead>
  <tbody>${rows(28, checked)}</tbody></table>${m[0]}</body></html>`;

let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    ok(!BEFORE.includes('push-spokes-all'), 'CONTROL: the page at v0.7.1018D had no select-all');
    const p = await browser.newPage();
    await p.setContent(html([]));
    const state = () => p.evaluate(() => ({
      ticked: document.querySelectorAll('input[name="spoke_ids[]"]:checked').length,
      all: document.getElementById('push-spokes-all').checked,
      part: document.getElementById('push-spokes-all').indeterminate,
      count: document.getElementById('fleet-selected-count').textContent,
    }));
    await p.click('#push-spokes-all');
    let s = await state();
    ok(s.ticked === 28 && s.all && !s.part && s.count === '28 selected', 'one tick on the header selects all 28 blogs');
    await p.click('input[name="spoke_ids[]"][value="5"]');
    s = await state();
    ok(s.ticked === 27 && !s.all && s.part && s.count === '27 selected', 'unticking one blog updates the count and part-ticks the header');
    await p.click('input[name="spoke_ids[]"][value="5"]');
    s = await state();
    ok(s.ticked === 28 && s.all && !s.part, 'ticking it again shows the header fully ticked');
    await p.click('#push-spokes-all');
    s = await state();
    ok(s.ticked === 0 && !s.all && !s.part && s.count === '0 selected', 'a second tick on the header clears every blog');
    await p.focus('#push-spokes-all');
    await p.keyboard.press('Space');
    s = await state();
    ok(s.ticked === 28, 'Space on the header selects all, so it works from the keyboard');

    // A page reloaded after Preview keeps the owner's earlier choices: the
    // header must start in the state those rows are in.
    await p.setContent(html([0, 1, 2]));
    s = await state();
    ok(!s.all && s.part && s.ticked === 3, 'a page that opens with some blogs chosen shows the header part-ticked');
    await p.setContent(html(Array.from({ length: 28 }, (_, i) => i)));
    s = await state();
    ok(s.all && !s.part, 'a page that opens with every blog chosen shows the header ticked');
    await p.close();
  } finally {
    await browser.close();
  }
  console.log(`Push It select-all (${checks} checks)`);
})().catch(e => { console.error(e); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
