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
//   a case with frameProbe: true also gets { frame: { sheets, sheetRules, framedTiles, firstTileSize, probe } } (SS-2152)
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
        // SS-2152, only when a case asks: does the CMS frame-token stylesheet
        // reach this page and apply? Counts its delivered rules, the framed
        // tiles the page drew, and the custom properties the stylesheet sets
        // on a probe element carrying the same data-frame-* tokens a tile does.
        if (c.frameProbe) {
          seen.frame = await page.evaluate(() => {
            let sheetRules = 0;
            let sheets = 0;
            for (const sheet of [...document.styleSheets]) {
              if (!/\/assets\/css\/ss-frame-tokens\.css/.test(sheet.href || '')) continue;
              sheets++;
              try { sheetRules += sheet.cssRules.length; } catch (e) { /* counted as 0 */ }
            }
            const framed = [...document.querySelectorAll('[data-frame-size]')].filter((el) => el.getAttribute('data-frame-size') !== '');
            const probe = document.createElement('div');
            probe.setAttribute('data-frame-size', '80');
            probe.setAttribute('data-frame-border', '4');
            probe.setAttribute('data-frame-shadow', '2');
            document.body.appendChild(probe);
            const cs = getComputedStyle(probe);
            const probed = {
              size: cs.getPropertyValue('--tile-img-size').trim(),
              border: cs.getPropertyValue('--tile-border-w').trim(),
              shadow: cs.getPropertyValue('--tile-shadow').trim(),
            };
            probe.remove();
            const first = framed[0] ? getComputedStyle(framed[0]).getPropertyValue('--tile-img-size').trim() : null;
            return { sheets, sheetRules, framedTiles: framed.length, firstTileSize: first, probe: probed };
          });
        }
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
