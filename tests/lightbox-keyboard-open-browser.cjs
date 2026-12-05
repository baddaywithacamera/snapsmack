/**
 * SS-1143 — a photograph the shared lightbox binds can be opened from the
 * keyboard, and focus comes back to it when the viewer closes.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * Codex measured TILEZ's long-form post (12979): 51 bound photographs, no Tab
 * stop on any of them, Enter and Space opened nothing; the engine only handled
 * keys once the viewer was already open.
 *
 * EXECUTED: the real assets/js/ss-engine-lightbox.js in Chromium, real key
 * presses and focus.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const ENGINE = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'ss-engine-lightbox.js'), 'utf8');
const PIXEL = 'data:image/gif;base64,R0lGODlhAQABAAAAACw=';
const FIXTURE = `<main>
  <p>Words.</p>
  <img id="a" src="${PIXEL}" data-lightbox-src="${PIXEL}#a" alt="Pier at dawn" width="200" height="120">
  <img id="b" src="${PIXEL}" data-lightbox-src="${PIXEL}#b" alt="" width="200" height="120">
  <a id="link" href="#solo"><img id="c" src="${PIXEL}" data-lightbox-src="${PIXEL}#c" alt="Linked" width="200" height="120"></a>
</main>`;

let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    await page.setContent(`<body>${FIXTURE}</body>`);
    await page.addScriptTag({ content: ENGINE });
    const attr = (id, a) => page.getAttribute('#' + id, a);
    const open = () => page.evaluate(() => {
      const o = document.querySelector('[id*="lightbox"], .ss-lightbox, #ss-lightbox-overlay');
      return !!(o && o.style.display === 'flex');
    });
    const active = () => page.evaluate(() => document.activeElement && document.activeElement.id);

    ok((await attr('a', 'tabindex')) === '0' && (await attr('a', 'role')) === 'button',
      'a bare bound photograph becomes a keyboard stop (tabindex 0, role button)');
    ok((await attr('a', 'aria-label')) === 'Open photograph: Pier at dawn' && (await attr('b', 'aria-label')) === 'Open photograph',
      'it is announced by its alt text, or plainly when it has none');
    ok((await attr('c', 'tabindex')) === null, 'a photograph inside a link is left alone: the link is already the stop');

    await page.keyboard.press('Tab');
    ok((await active()) === 'a', 'Tab reaches the first photograph');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(60);
    ok(await open(), 'Enter opens the viewer');
    await page.keyboard.press('Escape');
    await page.waitForTimeout(260);
    ok(!(await open()) && (await active()) === 'a', 'Escape closes it and focus returns to the photograph');

    await page.keyboard.press('Tab');
    ok((await active()) === 'b', 'Tab moves on to the next photograph');
    await page.keyboard.press(' ');
    await page.waitForTimeout(60);
    ok(await open(), 'Space opens the viewer too');
    await page.keyboard.press('Escape');
    await page.waitForTimeout(260);
    ok((await active()) === 'b', 'and focus comes back again');
  } finally {
    await browser.close();
  }
  console.log(`SS-1143: lightbox photographs open from the keyboard (${checks} checks)`);
})().catch((error) => { console.error(error); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
