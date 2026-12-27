// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-2188. Driven by tests/admin-buttons-are-styled-real-install-regression.php,
// which builds a throwaway site on a real MariaDB and signs the owner in.
//
// Opens every admin page it is given, at each width it is given, waits for the
// page's own scripts to finish (so buttons built by JavaScript are there too),
// and reports every VISIBLE button that the admin stylesheets left unstyled.
//
// "Unstyled" is measured, not guessed from class names: a browser's own
// default <button>, drawn in an empty document, is the reference. The admin
// base rule (`button { ... }` in admin-theme-geometry-master.css) sets font and
// shape only, and the admin colour themes give every button a colour, so
// colour proves nothing: "+ NEW MOSAIC" was measured grey with white text and
// still drawn 18px tall. What no sizing class touched is the PADDING. A button
// whose four paddings all still equal the browser's default had no button
// class, id or descendant rule size it, and is reported.
//
//   node admin-unstyled-buttons-harness.cjs <base-url> <widths,csv> <pages,csv>
//   prints one JSON object.
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

const [base, widthsArg, pagesArg] = process.argv.slice(2);
const widths = widthsArg.split(',').map(Number);
const pages = pagesArg.split(',').filter(Boolean);

(async () => {
  const browser = await chromium.launch({ headless: true });
  const out = { reference: null, results: [], errors: [] };
  try {
    const context = await browser.newContext({ viewport: { width: widths[0], height: 1000 } });
    const page = await context.newPage();

    // The browser's own default button, in a document with no stylesheet.
    await page.setContent('<!doctype html><button id="ref">x</button>');
    out.reference = await page.evaluate(() => {
      const s = getComputedStyle(document.getElementById('ref'));
      return { bg: s.backgroundColor, padL: s.paddingLeft, padT: s.paddingTop, padR: s.paddingRight, padB: s.paddingBottom,
               h: document.getElementById('ref').getBoundingClientRect().height };
    });

    await page.goto(base + 'fixture-sign-in.php');
    for (const width of widths) {
      await page.setViewportSize({ width, height: 1000 });
      for (const name of pages) {
        const entry = { page: name, width, status: 0, buttons: 0, unstyled: [] };
        try {
          const res = await page.goto(base + name, { waitUntil: 'load', timeout: 30000 });
          entry.status = res ? res.status() : 0;
          await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => {});
          await page.waitForTimeout(150);
          const found = await page.evaluate((ref) => {
            const sel = 'button, input[type=submit], input[type=button], input[type=reset]';
            const all = [...document.querySelectorAll(sel)];
            const visible = all.filter((el) => {
              const r = el.getBoundingClientRect();
              const s = getComputedStyle(el);
              return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none';
            });
            const bad = visible.filter((el) => {
              const s = getComputedStyle(el);
              // A button sized by its own width and height (the round 34px theme toggle on
              // smack-pixelfed.php) keeps the default padding on purpose, so the default
              // padding only counts when the button is also drawn no taller than the
              // browser's own default button.
              return s.paddingLeft === ref.padL && s.paddingTop === ref.padT && s.paddingRight === ref.padR && s.paddingBottom === ref.padB
                && el.getBoundingClientRect().height <= ref.h + 2;
            }).map((el) => ({
              text: (el.textContent || el.value || '').trim().replace(/\s+/g, ' ').slice(0, 60),
              tag: el.tagName.toLowerCase(),
              cls: el.getAttribute('class') || '',
              id: el.id || '',
              bg: getComputedStyle(el).backgroundColor,
            }));
            const classless = visible.filter((el) => !(el.getAttribute('class') || '').trim()).map((el) => {
              const s = getComputedStyle(el);
              return { text: (el.textContent || el.value || '').trim().slice(0, 40), bg: s.backgroundColor, color: s.color,
                       pad: s.padding, border: s.border, h: el.getBoundingClientRect().height, w: el.getBoundingClientRect().width };
            });
            return { count: visible.length, bad, classless };
          }, out.reference);
          entry.buttons = found.count;
          entry.unstyled = found.bad;
          entry.classless = found.classless;
          // Optional evidence: SS2188_SHOT_DIR=<dir> keeps a full-page picture of each page at each width.
          // Optional evidence: SS2188_OPEN_UPDATER=1 opens the update dialog first, so
          // the picture shows its open state (it is hidden until opened).
          if (process.env.SS2188_OPEN_UPDATER) {
            await page.evaluate(() => window.SnapUpdater && window.SnapUpdater.open());
            await page.waitForTimeout(1500);
          }
          if (process.env.SS2188_SHOT_DIR) {
            await page.screenshot({ fullPage: true, path: require('node:path').join(process.env.SS2188_SHOT_DIR, `${name.replace(/\.php$/, '')}-${width}.png`) });
          }
        } catch (e) {
          entry.error = String(e && e.message ? e.message : e).slice(0, 200);
        }
        out.results.push(entry);
      }
    }
  } catch (e) {
    out.errors.push(String(e && e.stack ? e.stack : e));
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(out));
})();
// ===== SNAPSMACK EOF =====
