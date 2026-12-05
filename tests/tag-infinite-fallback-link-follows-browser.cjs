// SNAPSMACK_EOF_HEADER
// SS-1300 (Codex 13121): after endless scroll fetched pages three and four, the
// visible "More photographs" link and data-next-url still pointed at page two.
// Runs the real ss-engine-tag-infinite.js in Chromium against routed pages that
// carry a core-prepared data-next-url and a fallback link, and checks after
// every fetch that both point at the page the engine will fetch next. The
// engine as it was on dev (git HEAD~ for this file) must reproduce the fault.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fixed = fs.readFileSync('assets/js/ss-engine-tag-infinite.js', 'utf8');
let old = '';
try { old = execFileSync('git', ['show', 'Github/dev:assets/js/ss-engine-tag-infinite.js'], { encoding: 'utf8' }); } catch (e) { old = ''; }

const pages = 5, per = 24;
const nextUrl = n => `https://paging.test/archive/page/${n}`;
function markup(n) {
  let tiles = '';
  for (let id = (n - 1) * per + 1; id <= n * per; id++) tiles += `<article class="tg-tile" data-id="${id}">Photo ${id}</article>`;
  const sentinel = n < pages
    ? `<div id="tg-sentinel" class="ss-feed-sentinel" data-feed data-next="${n + 1}" data-base="https://paging.test/archive" data-next-url="${nextUrl(n + 1)}"><a href="${nextUrl(n + 1)}">More photographs</a></div>`
    : '';
  return `<section id="browse-grid" class="tg-grid">${tiles}</section>${sentinel}`;
}

async function run(browser, engine) {
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const fetched = [];
  await page.route('https://paging.test/**', async route => {
    const m = new URL(route.request().url()).pathname.match(/\/page\/(\d+)$/);
    const n = m ? Number(m[1]) : 1;
    if (m) fetched.push(n);
    await route.fulfill({ contentType: 'text/html', body: `<!doctype html><style>.tg-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:10px}.tg-tile{height:180px}</style><body>${markup(n)}</body>` });
  });
  await page.goto('https://paging.test/archive');
  await page.addScriptTag({ content: engine });
  const states = [];
  for (let step = 0; step < 120 && fetched.length < 3; step++) {
    const before = fetched.length;
    await page.evaluate(() => { document.scrollingElement.scrollTop += 400; });
    await page.waitForTimeout(40);
    if (fetched.length > before) {
      await page.waitForFunction(n => document.querySelectorAll('[data-id]').length >= n, (fetched.length + 1) * per);
      states.push(await page.evaluate(() => {
        const s = document.getElementById('tg-sentinel');
        return s ? { href: s.querySelector('a[href]')?.getAttribute('href') ?? null, url: s.dataset.nextUrl ?? null, next: s.dataset.next } : null;
      }));
    }
  }
  await page.close();
  return { fetched, states };
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const good = await run(browser, fixed);
    assert.deepEqual(good.fetched, [2, 3, 4], 'the engine fetched pages 2, 3 and 4 in order');
    good.states.forEach((s, i) => {
      const expect = nextUrl(good.fetched[i] + 1);
      assert.ok(s, 'the sentinel is still on the page after fetch ' + good.fetched[i]);
      assert.equal(s.href, expect, `after fetching page ${good.fetched[i]} the visible link points at ${expect}`);
      assert.equal(s.url, expect, `and data-next-url does too`);
      assert.equal(s.next, String(good.fetched[i] + 1), 'and data-next');
    });
    console.log('PASS fixed engine: link and data-next-url follow pages ' + good.fetched.join(', '));
    if (old) {
      const bad = await run(browser, old);
      assert.ok(bad.states.some(s => s && s.href === nextUrl(2) && bad.fetched.includes(3)),
        'the engine on dev reproduces the fault: the link stays on page 2 after page 3 was fetched');
      console.log('PASS dev engine reproduces the stale link (' + bad.states.map(s => s && s.href).join(' | ') + ')');
    } else {
      console.log('NOTE dev engine not available from git; fault reproduction skipped');
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
