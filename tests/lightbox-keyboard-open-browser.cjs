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

    // Muse 13403: Enter on a focused LINK fires click on the <a>, which the
    // image's own click listener never sees, so Enter used to navigate.
    await page.focus('#link');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(60);
    ok(await open(), 'Enter on a link around a photograph opens the viewer');
    ok((await page.evaluate(() => location.hash)) !== '#solo', 'and does not follow the link');
    await page.keyboard.press('Escape');
    await page.waitForTimeout(260);
    ok((await active()) === 'link', 'focus returns to the link');
    await page.close();

    // Muse 13403: on a SOLO photo page Space is "previous photograph" in the
    // document handlers (this engine's and the comms engine's). The key that
    // opens the viewer must not also reach them. Real comms engine, real
    // rel="prev" link, as a photoblog solo page renders it.
    const COMMS = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'ss-engine-comms.js'), 'utf8');
    const solo = await browser.newPage();
    await solo.route('https://solo.test/**', r => r.fulfill({ contentType: 'text/html', body:
      `<body><div id="infobox"><div class="nav-links"><a rel="prev" href="https://solo.test/prev">Prev</a></div></div>
       <img id="s" src="${PIXEL}" data-lightbox-src="${PIXEL}#s" alt="Solo" width="200" height="120"></body>` }));
    await solo.goto('https://solo.test/photo');
    await solo.addScriptTag({ content: COMMS });
    await solo.addScriptTag({ content: ENGINE });
    ok(await solo.evaluate(() => typeof ssSoloPhoto === 'function' && ssSoloPhoto()), 'the fixture is a solo photo page with a previous link');
    await solo.focus('#s');
    await solo.keyboard.press(' ');
    await solo.waitForTimeout(400);
    ok(solo.url() === 'https://solo.test/photo', 'THE FIX: Space opens the photograph without navigating to the previous one (saw ' + solo.url() + ')');
    ok(await solo.evaluate(() => { const o = document.getElementById('ss-lightbox-overlay') || document.querySelector('[id*="lightbox"]'); return !!(o && o.style.display === 'flex'); }),
      'and the viewer is open');
    await solo.keyboard.press(' ');
    await solo.waitForTimeout(400);
    ok(solo.url() === 'https://solo.test/prev', 'once open, Space still moves to the previous photograph, as before (saw ' + solo.url() + ')');
  } finally {
    await browser.close();
  }
  console.log(`SS-1143: lightbox photographs open from the keyboard (${checks} checks)`);
})().catch((error) => { console.error(error); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
