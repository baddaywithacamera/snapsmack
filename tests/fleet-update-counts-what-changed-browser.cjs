// SNAPSMACK_EOF_HEADER
// The hub said "28 updated" when 27 had. The last site answered that nothing newer existed on
// its track, and any good answer was counted as an update. Every site must end in one count.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const ENGINE = fs.readFileSync(path.join(__dirname, '../assets/js/smack-fleet-update.js'), 'utf8');

const updated = { ok: true, status: 'updated', from: '0.7.1043D', to: '0.7.1044D' };
const current = { ok: true, status: 'already_current' };
const warned = { ok: true, status: 'updated', to: '0.7.1044D', warn: true, warn_detail: 'baseline not refreshed' };
const failed = { ok: false, detail: 'HTTP 500' };

(async () => {
  const browser = await chromium.launch({ headless: true });
  const failures = [];
  const run = async (name, answers, want, cls) => {
    const page = await browser.newPage();
    const ids = answers.map((_, i) => i + 1);
    const html = `<!doctype html><form id="update-all-form" data-behind-ids="${JSON.stringify(ids)}"><button type="submit">GO</button></form>
      <div id="update-progress-live"></div><table>${ids.map((i) => `<tr id="spoke-row-${i}"><td>Site ${i}</td><td id="spoke-ver-${i}">0.7.1043</td></tr>`).join('')}</table>
      <script src="/engine.js"></script>`;
    let at = 0;
    await page.route('http://hub.test/**', async (route) => {
      if (route.request().url().endsWith('/engine.js')) return route.fulfill({ contentType: 'text/javascript', body: ENGINE });
      if (route.request().method() !== 'POST') return route.fulfill({ contentType: 'text/html', body: html });
      return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ results: [answers[at++]] }) });
    });
    try {
      await page.goto('http://hub.test/');
      await page.click('button');
      await page.waitForFunction(() => /^Finished/.test(document.querySelector('#update-progress-live').textContent.trim()));
      const text = (await page.textContent('#update-progress-live')).replace(/\s+/g, ' ').trim();
      assert.ok(text.startsWith(want), `said "${text}"`);
      assert.equal((text.split('failed.')[0].match(/\d+/g) || []).reduce((a, n) => a + Number(n), 0), answers.length, 'the counts add up to the sites');
      assert.ok(await page.locator(`#update-progress-live .${cls}`).count(), `shown as ${cls}`);
      const versions = await page.locator('[id^=spoke-ver-]').allTextContents();
      answers.forEach((a, i) => assert.equal(versions[i], a.to ? a.to : '0.7.1043', `site ${i + 1} shows the version it really has`));
      console.log('PASS', name);
    } catch (e) { failures.push(`${name}: ${e.message}`); console.log('FAIL', failures.at(-1)); }
    await page.close();
  };
  await run('27 update and one has nothing newer', [...Array(27).fill(updated), current], 'Finished — 27 updated, 1 with nothing to update, 0 with warnings, 0 failed.', 'alert-success');
  await run('nothing newer anywhere', [current, current], 'Finished — 0 updated, 2 with nothing to update, 0 with warnings, 0 failed.', 'alert-success');
  await run('one of each', [updated, current, warned, failed], 'Finished — 1 updated, 1 with nothing to update, 1 with warnings, 1 failed.', 'alert-error');
  await browser.close();

  // The hub itself: such a site is not finished off, and an answer it doesn't know is not a success.
  const hub = fs.readFileSync(path.join(__dirname, '../smack-multisite.php'), 'utf8');
  const cur = hub.indexOf("$result['status'] === 'already_current'");
  const odd = hub.indexOf("$result['status'] !== 'updated'");
  const fin = hub.indexOf('route=multisite/updates/finalize');
  try { assert.ok(cur > 0 && odd > cur && fin > odd); console.log('PASS only a site that updated is finished off'); }
  catch (e) { failures.push('the hub finishes off a site that did not update'); console.log('FAIL', failures.at(-1)); }
  if (failures.length) process.exitCode = 1;
})().catch((e) => { console.error(e); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
