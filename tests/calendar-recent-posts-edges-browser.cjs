// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-1916 (Muse 16654): the archive calendar's RECENT POSTS list.
// 1. Links that are not a post link are dropped BEFORE the owner's count is
//    applied, so they cannot take a slot from a real post.
// 2. When no post survives, no bare "Recent" heading is drawn.
// 3. A protocol-relative "//host/..." link is refused: it is another site.
// Measured, not read: the REAL assets/js/ss-engine-calendar.js runs in
// Chromium with the panel opened by a pressed C button and the API answered
// locally.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const js = fs.readFileSync(path.join(root, 'assets/js/ss-engine-calendar.js'), 'utf8');
const css = fs.readFileSync(path.join(root, 'assets/css/ss-engine-calendar.css'), 'utf8');

async function draw(browser, posts, count) {
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  try {
    const api = { months: [{ name: 'December', year: 2026, month: 12, days: { '2026-12-03': 1 } }], recent_posts: posts };
    await page.route('http://calendar.test/api-calendar.php**', (r) => r.fulfill({ contentType: 'application/json', body: JSON.stringify(api) }));
    await page.route('http://calendar.test/', (r) => r.fulfill({ contentType: 'text/html', body:
      `<!doctype html><html><head><style>${css}</style></head><body>`
      + `<button type="button" data-calendar-toggle aria-pressed="true">C</button>`
      + `<script>window.SMACK_CONFIG={calendar:{months:1,postCount:${count},endpoint:'/api-calendar.php'}};</script>`
      + `<script>${js}</script></body></html>` }));
    await page.goto('http://calendar.test/', { waitUntil: 'load' });
    await page.waitForFunction(() => document.querySelectorAll('.smack-cal-months table, .smack-cal-month').length >= 1, null, { timeout: 5000 });
    return await page.evaluate(() => ({
      blocks: document.querySelectorAll('.smack-cal-recent').length,
      links: [...document.querySelectorAll('.smack-cal-recent-list a')].map((a) => a.getAttribute('href')),
    }));
  } finally {
    await page.close();
  }
}

const post = (url, i) => ({ title: `Photograph ${i}`, url, date: '2026-12-01' });

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    // Owner asks for 5; the first three entries are not post links.
    const mixed = [post('javascript:alert(1)', 0), post('//evil.example/p', 1), post('', 2)]
      .concat([1, 2, 3, 4, 5, 6].map((n) => post(`/photograph-${n}`, n)));
    let r = await draw(browser, mixed, 5);
    assert.deepEqual(r.links, ['/photograph-1', '/photograph-2', '/photograph-3', '/photograph-4', '/photograph-5'],
      `invalid links must not take slots; got ${JSON.stringify(r.links)}`);
    r = await draw(browser, [post('https://example.test/a', 1), post('//evil.example/b', 2), post('/c', 3)], 5);
    assert.deepEqual(r.links, ['https://example.test/a', '/c'], `"//host" must be refused; got ${JSON.stringify(r.links)}`);
    // Muse 16784: "/\\host" is the same trap (browsers treat the backslash as a slash).
    r = await draw(browser, [post('/\\evil.example/b', 1), post('/d', 2)], 5);
    assert.deepEqual(r.links, ['/d'], `"/\\host" must be refused; got ${JSON.stringify(r.links)}`);
    r = await draw(browser, [post('javascript:alert(1)', 1), post('//evil.example/x', 2)], 5);
    assert.equal(r.blocks, 0, 'no post survived, so no "Recent" block may be drawn');
    r = await draw(browser, [post('/one', 1)], 5);
    assert.equal(r.blocks, 1, 'one good post still draws the block');
  } finally {
    await browser.close();
  }
  console.log('calendar recent posts edges: PASS (5 cases)');
})().catch((e) => { console.error('calendar recent posts edges: FAIL\n' + (e && e.message ? e.message : e)); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
