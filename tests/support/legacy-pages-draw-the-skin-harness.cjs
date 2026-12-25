// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-2144. Driven by tests/legacy-pages-draw-the-skin-real-install-
// regression.php, which builds a throwaway site and hands this file the pages
// to open.
//
// Opens each page in Chromium and reports, per skin whose stylesheet the page
// links, how many CSS rules that stylesheet actually delivered to the page.
// A <link> that is present but empty or blocked counts zero. When a shots
// folder is given, a full-page screenshot of each page is saved there.
//
//   node legacy-pages-draw-the-skin-harness.cjs <cases.json>
//   cases.json: { shots: "<folder or empty>", cases: [{ id, url, width, height, mobile, ua }] }
//   prints one JSON object { id: { status, url, skinRules, scrollWidth, innerWidth, errors } }
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

(async () => {
  const input = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  const out = {};
  const browser = await chromium.launch({ headless: true });
  try {
    for (const c of input.cases) {
      const context = await browser.newContext({
        viewport: { width: c.width, height: c.height || 900 },
        userAgent: c.ua,
        isMobile: !!c.mobile,
        hasTouch: !!c.mobile,
      });
      try {
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
        const response = await page.goto(c.url, { waitUntil: 'load', timeout: 30000 });
        await page.waitForTimeout(500);
        const seen = await page.evaluate(() => {
          const skinRules = {};
          for (const sheet of [...document.styleSheets]) {
            const m = (sheet.href || '').match(/\/skins\/([a-z0-9-]+)\/[^?#]*\.css/);
            if (!m) continue;
            let n = 0;
            try { n = sheet.cssRules.length; } catch (e) { n = 0; }
            skinRules[m[1]] = (skinRules[m[1]] || 0) + n;
          }
          return { url: location.href, skinRules, scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth };
        });
        if (input.shots) {
          fs.mkdirSync(input.shots, { recursive: true });
          await page.screenshot({ path: path.join(input.shots, `${c.id}-${c.width}.png`), fullPage: true });
        }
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
