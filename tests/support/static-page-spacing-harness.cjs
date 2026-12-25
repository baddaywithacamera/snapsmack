// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-1121 / SS-2088. Driven by tests/static-page-spacing-real-install-regression.php,
// which builds a throwaway site and hands this file the static pages to open.
//
// Opens each page in Chromium and reports what a visitor SEES, as laid-out
// boxes, not class names:
//   - the computed --static-content-width / --static-content-gutter on <html>;
//   - the page title, the hero image and the first body paragraph;
//   - the lowest visible menu or header box that ends above the title, so
//     "title jammed under the menu" is a number of pixels;
//   - horizontal overflow.
// The title, paragraph and hero are found by the fixture's own text, so the
// harness does not depend on any one skin's class names.
//
//   node static-page-spacing-harness.cjs <cases.json>
//   cases.json: [{ id, url, width }]
//   prints one JSON object { id: { status, rootW, rootG, title, hero, para, nav, overflow, error } }
const fs = require('node:fs');
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

(async () => {
  const cases = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  const out = {};
  const browser = await chromium.launch({ headless: true });
  try {
    for (const c of cases) {
      const context = await browser.newContext({ viewport: { width: c.width, height: 1000 } });
      try {
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
        const response = await page.goto(c.url, { waitUntil: 'load', timeout: 30000 });
        await page.waitForTimeout(400);
        const seen = await page.evaluate(() => {
          const box = (e) => {
            if (!e) return null;
            const r = e.getBoundingClientRect();
            const sy = window.scrollY;
            return { left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top + sy), bottom: Math.round(r.bottom + sy), width: Math.round(r.width), height: Math.round(r.height) };
          };
          const shown = (e) => { const cs = getComputedStyle(e); const r = e.getBoundingClientRect(); return cs.display !== 'none' && cs.visibility !== 'hidden' && r.width > 0 && r.height > 0; };
          const root = getComputedStyle(document.documentElement);
          const title = [...document.querySelectorAll('h1, h2')].find((e) => e.textContent.trim().toUpperCase() === 'FIXTURE ABOUT PAGE' && shown(e)) || null;
          const para = [...document.querySelectorAll('p')].find((e) => e.textContent.includes('Fixture first paragraph') && shown(e)) || null;
          // The hero is the page image the fixture saved (img_uploads/seed/hero.jpg).
          // A skin may also carry other images in the page (CHAPLIN prints a
          // hidden one), so the first one actually laid out is taken.
          const heroes = [...document.querySelectorAll('img')].filter((e) => (e.getAttribute('src') || '').includes('seed/hero.jpg'));
          const heroImg = heroes.find((e) => shown(e)) || heroes[0] || null;
          // The title's own letters, not its box: a box that carries padding
          // can touch the menu while the words sit well clear of it.
          let tb = null;
          if (title) {
            const range = document.createRange();
            range.selectNodeContents(title);
            const ink = range.getBoundingClientRect();
            const sy = window.scrollY;
            tb = { left: Math.round(ink.left), right: Math.round(ink.right), top: Math.round(ink.top + sy), bottom: Math.round(ink.bottom + sy), width: Math.round(ink.width), height: Math.round(ink.height), box: box(title) };
          }
          let nav = null;
          if (tb) {
            for (const e of document.querySelectorAll('nav, header, [class*="sticky-nav"], [class*="nav-bar"], [class*="navbar"], [class*="masthead"]')) {
              if (!shown(e) || e.contains(title)) continue;
              const b = box(e);
              if (b.bottom <= tb.box.top + 2 && (!nav || b.bottom > nav.bottom)) nav = b;
            }
          }
          return {
            rootW: root.getPropertyValue('--static-content-width').trim(),
            rootG: root.getPropertyValue('--static-content-gutter').trim(),
            title: tb, para: box(para), hero: heroImg && shown(heroImg) ? box(heroImg) : null,
            heroLoaded: !!(heroImg && heroImg.naturalWidth),
            heroCount: heroes.length,
            nav,
            overflow: document.documentElement.scrollWidth - window.innerWidth,
          };
        });
        seen.status = response ? response.status() : 0;
        if (errors.length) seen.error = errors.join(' | ').slice(0, 300);
        out[c.id] = seen;
      } catch (e) {
        out[c.id] = { error: String(e && e.message ? e.message : e).slice(0, 300) };
      } finally {
        await context.close();
      }
    }
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(out));
})().catch((e) => { process.stdout.write(JSON.stringify({ __harness_error: String(e && e.stack ? e.stack : e) })); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
