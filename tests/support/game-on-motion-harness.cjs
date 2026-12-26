// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-2169. Driven by tests/game-on-motion-real-install-regression.php, which
// builds a throwaway GAME ON site on a real MariaDB and hands this file the
// pages to open.
//
// Opens each page in Chromium the way a visitor would and reports what the
// visitor gets from assets/js/ss-engine-game-on.js: any page error, whether
// the engine finished starting (it marks the field .is-game-ready as its last
// start-up step), and whether a background puzzle piece actually SLID -- a
// piece's transform changing on screen, not a timer existing.
//
//   node game-on-motion-harness.cjs <cases.json>
//   cases.json: [{ id, url, width }]
//   prints one JSON object { id: { errors, field, ready, activity, speed,
//     mode, boardsShown, moved, msToMove, error } }
const fs = require('node:fs');
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

(async () => {
  const cases = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  const out = {};
  const browser = await chromium.launch({ headless: true });
  try {
    for (const c of cases) {
      const context = await browser.newContext({ viewport: { width: c.width, height: 900 }, reducedMotion: 'no-preference' });
      try {
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
        await page.goto(c.url, { waitUntil: 'load', timeout: 30000 });
        await page.waitForTimeout(400);
        const pieces = () => page.evaluate(() => [...document.querySelectorAll('.go-puzzle-field .go-puzzle')]
          .filter((b) => getComputedStyle(b).display !== 'none')
          .map((b) => [...b.querySelectorAll('.go-puzzle-piece')].map((p) => p.style.transform).join('|')).join('#'));
        const before = await pieces();
        // The slowest legitimate pause is ACTIVITY 1 (4.2-7 s), which the engine
        // also falls back to on its own LITE mode; allow for it.
        const started = Date.now();
        let moved = false; let msToMove = null;
        while (Date.now() - started < 12000) {
          await page.waitForTimeout(250);
          if ((await pieces()) !== before) { moved = true; msToMove = Date.now() - started; break; }
        }
        const seen = await page.evaluate(() => {
          const field = document.querySelector('[data-game-on]');
          return {
            field: !!field,
            ready: !!(field && field.classList.contains('is-game-ready')),
            activity: field ? field.getAttribute('data-activity') : null,
            speed: field ? field.getAttribute('data-speed') : null,
            mode: field ? field.getAttribute('data-mode') : null,
            lite: field ? field.classList.contains('is-lite') : null,
            boardsShown: [...document.querySelectorAll('.go-puzzle-field .go-puzzle')].filter((b) => getComputedStyle(b).display !== 'none').length,
          };
        });
        out[c.id] = { errors, ...seen, moved, msToMove, error: null };
      } catch (e) {
        out[c.id] = { error: String(e && e.message ? e.message : e) };
      } finally {
        await context.close();
      }
    }
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(out));
})().catch((e) => { console.error(e); process.exit(2); });
// ===== SNAPSMACK EOF =====
