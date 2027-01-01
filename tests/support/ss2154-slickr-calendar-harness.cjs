// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-2154. Driven by tests/ss2154-slickr-calendar-toggle-real-install-regression.php.
// Opens SLICKR landing and archive pages in Chromium at 1920, 1440 and 1024,
// checking that archive_calendar_enabled=0 hides both the C button and the
// calendar panel, and archive_calendar_enabled=1 shows the C button and opens
// the calendar panel when clicked.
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
        if (c.cookie) {
          await context.addCookies([{ name: 'smack_archive_calendar', value: c.cookie, domain: u.hostname, path: '/' }]);
        }
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
        await page.goto(c.url, { waitUntil: 'load', timeout: 30000 });
        await page.waitForTimeout(350);

        const initial = await page.evaluate(() => {
          const btn = document.querySelector('[data-calendar-toggle]');
          const panel = document.getElementById('smack-cal-panel');
          let btnVisible = false;
          if (btn) {
            const r = btn.getBoundingClientRect();
            const cs = getComputedStyle(btn);
            btnVisible = cs.display !== 'none' && cs.visibility !== 'hidden' && r.width > 0 && r.height > 0;
          }
          return {
            buttons: document.querySelectorAll('[data-calendar-toggle]').length,
            btnVisible,
            panel: !!panel,
            hasApi: typeof window.smackCalendar !== 'undefined',
          };
        });

        let afterClick = null;
        if (c.click && initial.buttons > 0) {
          await page.click('[data-calendar-toggle]');
          await page.waitForTimeout(500);
          afterClick = await page.evaluate(() => {
            const panel = document.getElementById('smack-cal-panel');
            let inView = false;
            if (panel) {
              const r = panel.getBoundingClientRect();
              const cs = getComputedStyle(panel);
              const visible = cs.display !== 'none' && cs.visibility !== 'hidden' && parseFloat(cs.opacity || '1') > 0.05;
              inView = visible && r.width > 50 && r.height > 50 && r.left >= -1 && r.right <= window.innerWidth + 1;
            }
            return {
              panel: !!panel,
              classOpen: !!(panel && panel.classList.contains('smack-cal-panel--open')),
              inView,
            };
          });
        }

        out[c.id] = { initial, afterClick, errors };
      } finally {
        await context.close();
      }
    }
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(out));
})();

// ===== SNAPSMACK EOF =====
