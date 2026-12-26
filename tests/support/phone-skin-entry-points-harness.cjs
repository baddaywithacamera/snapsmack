// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-1090. Driven by tests/phone-skin-every-entry-point-real-install-
// regression.php, which builds a throwaway site and hands this file the pages
// to open.
//
// Opens each page in Chromium as the named device -- a phone at 390 px with a
// phone user agent and touch, or a desktop -- and reports what the visitor
// lands on: the final address, which skins' stylesheets the page loaded,
// whether the wall engine script is on the page, and how wide the document is
// against the window (a desktop layout on a phone scrolls sideways).
//
//   node phone-skin-entry-points-harness.cjs <cases.json>
//   cases.json: [{ id, url, width, height, mobile, ua }]
//   prints one JSON object { id: { status, url, skins, wallEngine, scrollWidth, innerWidth, errors } }
const fs = require('node:fs');
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

(async () => {
  const cases = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  const out = {};
  const browser = await chromium.launch({ headless: true });
  try {
    for (const c of cases) {
      const context = await browser.newContext({
        viewport: { width: c.width, height: c.height || 900 },
        userAgent: c.ua,
        isMobile: !!c.mobile,
        hasTouch: !!c.mobile,
        extraHTTPHeaders: { 'Sec-CH-UA-Mobile': c.mobile ? '?1' : '?0' },
      });
      try {
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
        const response = await page.goto(c.url, { waitUntil: 'load', timeout: 30000 });
        await page.waitForTimeout(500);
        const seen = await page.evaluate(() => {
          const skins = [...new Set([...document.querySelectorAll('link[rel~="stylesheet"][href]')]
            .map((l) => (l.getAttribute('href').match(/\/skins\/([a-z0-9-]+)\//) || [])[1])
            .filter(Boolean))];
          return {
            url: location.href,
            skins,
            wallEngine: !!document.querySelector('script[src*="ss-engine-wall"]'),
            scrollWidth: document.documentElement.scrollWidth,
            innerWidth: window.innerWidth,
          };
        });
        out[c.id] = { status: response ? response.status() : null, ...seen, errors };
      } catch (e) {
        out[c.id] = { error: String(e && e.message ? e.message : e) };
      } finally {
        await context.close();
      }
    }
  } catch (e) {
    out.__harness_error = String(e && e.message ? e.message : e);
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(out));
})();
// ===== SNAPSMACK EOF =====
