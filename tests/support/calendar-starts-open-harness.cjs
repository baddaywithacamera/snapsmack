// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-1911. Driven by tests/calendar-starts-open-real-install-regression.php,
// which builds a throwaway site and hands this file the pages to open.
//
// Opens each archive page in Chromium the way a visitor would -- with no
// calendar cookie, or with the "open" / "closed" cookie the calendar itself
// writes -- and reports what the visitor SEES: whether the C button is
// pressed, whether the sliding panel carries its open class, and where the
// panel actually sits once its slide-in has finished. The panel is built by
// assets/js/ss-engine-calendar.js and parked off-screen when shut, so "open"
// here means its box is inside the window, not that a class name exists.
//
//   node calendar-starts-open-harness.cjs <cases.json>
//   cases.json: [{ id, url, cookie: ''|'open'|'closed', layoutCookie?: ''|'thumbs'|'masonry', width }]
//   prints one JSON object { id: { button, pressed, panel, classOpen, inView, left, right, configOpen,
//     layoutAttr, layoutActive, thumbsShown, wallShown, cache, error } }
//   SS-2141: layoutCookie sets smack_archive_layout, and the layout fields say
//   which archive grid the visitor sees (#browse-grid / #justified-grid).
//   Cases run in the order given, which the page-cache checks rely on.
const fs = require('node:fs');
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

(async () => {
  const cases = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  const out = {};
  const browser = await chromium.launch({ headless: true });
  try {
    for (const c of cases) {
      const context = await browser.newContext({ viewport: { width: c.width, height: 900 } });
      try {
        const u = new URL(c.url);
        if (c.cookie) await context.addCookies([{ name: 'smack_archive_calendar', value: c.cookie, domain: u.hostname, path: '/' }]);
        if (c.layoutCookie) await context.addCookies([{ name: 'smack_archive_layout', value: c.layoutCookie, domain: u.hostname, path: '/' }]);
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
        const response = await page.goto(c.url, { waitUntil: 'load', timeout: 30000 });
        // The slide-in is a CSS transition; give it time to land.
        await page.waitForTimeout(700);
        const seen = await page.evaluate(() => {
          const btn = document.querySelector('[data-calendar-toggle]');
          const panel = document.getElementById('smack-cal-panel');
          let inView = false; let left = null; let right = null; let visible = false;
          if (panel) {
            const r = panel.getBoundingClientRect();
            const cs = getComputedStyle(panel);
            left = Math.round(r.left); right = Math.round(r.right);
            visible = cs.display !== 'none' && cs.visibility !== 'hidden' && parseFloat(cs.opacity || '1') > 0.05;
            inView = visible && r.width > 50 && r.height > 50 && r.left >= -1 && r.right <= window.innerWidth + 1;
          }
          const all = [...document.querySelectorAll('[data-calendar-toggle]')];
          // The button the server marked: the shared archive controls print
          // aria-pressed with the resolved state. A skin may draw a second
          // calendar button of its own (SLICKR's tab bar), which carries none.
          const marked = all.find((b) => b.hasAttribute('aria-pressed')) || btn;
          return {
            button: !!btn,
            buttons: all.length,
            pressed: marked ? marked.getAttribute('aria-pressed') : null,
            pressedAll: all.map((b) => b.getAttribute('aria-pressed')),
            panel: !!panel,
            classOpen: !!(panel && panel.classList.contains('smack-cal-panel--open')),
            inView, left, right,
            htmlAttr: document.documentElement.getAttribute('data-archive-calendar'),
            engine: !!document.querySelector('script[src*="ss-engine-calendar"]'),
            // The server's resolved state as the engine reads it (SS-1911).
            configOpen: (window.SMACK_CONFIG && window.SMACK_CONFIG.calendar
              && typeof window.SMACK_CONFIG.calendar.open === 'boolean') ? window.SMACK_CONFIG.calendar.open : null,
            // SS-2141: the archive layout the page was drawn in, and which
            // grid is actually on screen (a box with height, not hidden).
            layoutAttr: document.documentElement.getAttribute('data-archive-layout'),
            layoutActive: (document.querySelector('.archive-layout-toggle .alt-btn--active[data-layout]') || { dataset: {} }).dataset.layout || null,
            thumbsShown: shown(document.getElementById('browse-grid')),
            wallShown: shown(document.getElementById('justified-grid')),
          };
          function shown(el) {
            if (!el) return null;
            const cs = getComputedStyle(el);
            return cs.display !== 'none' && cs.visibility !== 'hidden' && el.getBoundingClientRect().height > 20;
          }
        });
        seen.status = response ? response.status() : 0;
        // HIT / MISS from the site's own page cache; absent when bypassed.
        seen.cache = response ? (response.headers()['x-snapsmack-cache'] || null) : null;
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
