// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// PM 16682 / Muse 16654: the archive calendar's first month must be reachable
// by scrolling when the months (and SS-1912's recent posts) overflow the
// panel, and must stay centred when they fit. Plain `justify-content: center`
// on .smack-cal-months put the top month above the scroll box where no
// scrolling reaches it: measured on the live archive, 163-403px hidden at 6
// months on every window size, up to 719px with 20 recent posts.
//
// Measured, not read: the REAL assets/js/ss-engine-calendar.js and
// assets/css/ss-engine-calendar.css run in Chromium, the panel opened the way a
// strict skin opens it (the C button pressed), and the API answered locally.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const js = fs.readFileSync(path.join(root, 'assets/js/ss-engine-calendar.js'), 'utf8');
const css = fs.readFileSync(path.join(root, 'assets/css/ss-engine-calendar.css'), 'utf8');

function apiAnswer(months, posts) {
  const names = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  const out = { months: [], recent_posts: [] };
  for (let i = 0; i < months; i++) {
    const m = 12 - i;
    out.months.push({ name: names[m - 1], year: 2026, month: m, days: { [`2026-${String(m).padStart(2, '0')}-03`]: 1 } });
  }
  for (let i = 0; i < posts; i++) out.recent_posts.push({ title: `Photograph ${i + 1}`, url: `/photograph-${i + 1}`, date: '2026-12-01' });
  return out;
}

async function measure(browser, viewport, months, posts) {
  const page = await browser.newPage({ viewport });
  try {
    await page.route('http://calendar.test/api-calendar.php**', (r) => r.fulfill({ contentType: 'application/json', body: JSON.stringify(apiAnswer(months, posts)) }));
    await page.route('http://calendar.test/', (r) => r.fulfill({ contentType: 'text/html', body:
      `<!doctype html><html><head><style>${css}</style></head><body>`
      + `<button type="button" data-calendar-toggle aria-pressed="true">C</button>`
      + `<script>window.SMACK_CONFIG={calendar:{months:${months},postCount:${posts || 10},endpoint:'/api-calendar.php'}};</script>`
      + `<script>${js}</script></body></html>` }));
    await page.goto('http://calendar.test/', { waitUntil: 'load' });
    await page.waitForFunction((n) => document.querySelectorAll('.smack-cal-months table, .smack-cal-month').length >= n, months, { timeout: 5000 });
    return await page.evaluate(() => {
      const box = document.querySelector('.smack-cal-months');
      box.scrollTop = 0;
      const b = box.getBoundingClientRect(); const first = box.firstElementChild.getBoundingClientRect();
      const kids = [...box.children].map((c) => c.getBoundingClientRect());
      const contentH = Math.max(...kids.map((k) => k.bottom)) - Math.min(...kids.map((k) => k.top));
      return { overflows: box.scrollHeight > box.clientHeight, topGap: first.top - b.top,
        bottomGap: b.bottom - Math.max(...kids.map((k) => k.bottom)), contentH, boxH: b.height };
    });
  } finally {
    await page.close();
  }
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  let checks = 0;
  try {
    // Overflowing: the first month must start inside the box at scrollTop 0.
    for (const [w, h, months, posts] of [[1024, 600, 6, 20], [1440, 720, 6, 20], [1920, 1080, 6, 20], [1024, 600, 6, 0]]) {
      const r = await measure(browser, { width: w, height: h }, months, posts);
      assert.ok(r.overflows, `${w}x${h}, ${months} months, ${posts} posts: expected the months to overflow (content ${r.contentH}px, box ${r.boxH}px)`);
      assert.ok(r.topGap >= 0, `${w}x${h}, ${months} months, ${posts} posts: the first month starts ${-r.topGap}px above the scroll box and cannot be reached`);
      checks++;
    }
    // Fitting: still centred, as it always was.
    const fit = await measure(browser, { width: 1920, height: 1080 }, 1, 0);
    assert.ok(!fit.overflows, '1920x1080, 1 month: expected it to fit');
    assert.ok(Math.abs(fit.topGap - fit.bottomGap) <= 20, `1920x1080, 1 month: not centred (top ${fit.topGap}px, bottom ${fit.bottomGap}px)`);
    assert.ok(fit.topGap > 100, `1920x1080, 1 month: expected a centred month well below the top, got ${fit.topGap}px`);
    checks++;
  } finally {
    await browser.close();
  }
  console.log(`calendar top reachable: PASS (${checks} layouts)`);
})().catch((e) => { console.error('calendar top reachable: FAIL\n' + (e && e.message ? e.message : e)); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
