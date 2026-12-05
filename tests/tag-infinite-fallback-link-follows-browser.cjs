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

// DETERMINISTIC SAMPLING. The engine fetches 1200px ahead, so page N+1 can be
// requested before a test polling "after page N" gets to look. Instead, the
// request for page N+1 is HELD while the live sentinel is read: at that moment
// the engine has finished page N and cannot advance further, so the sentinel
// must already point at page N+1 -- the very page it is asking for.
async function run(browser, engine) {
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const fetched = [];
  const states = [];
  const read = () => page.evaluate(() => {
    const s = document.getElementById('tg-sentinel');
    return s ? { href: s.querySelector('a[href]')?.getAttribute('href') ?? null, url: s.dataset.nextUrl ?? null, next: s.dataset.next } : null;
  });
  await page.route('https://paging.test/**', async route => {
    const m = new URL(route.request().url()).pathname.match(/\/page\/(\d+)$/);
    const n = m ? Number(m[1]) : 1;
    if (m) {
      fetched.push(n);
      // Page n is being requested, so the fetch of page n-1 is complete (or
      // this is the first fetch, made from the server-rendered sentinel).
      if (n > 2) states.push({ after: n - 1, state: await read() });
    }
    await route.fulfill({ contentType: 'text/html', body: `<!doctype html><style>.tg-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:10px}.tg-tile{height:180px}</style><body>${markup(n)}</body>` });
  });
  await page.goto('https://paging.test/archive');
  await page.addScriptTag({ content: engine });
  for (let step = 0; step < 200 && fetched.length < pages - 1; step++) {
    await page.evaluate(() => { document.scrollingElement.scrollTop += 400; });
    await page.waitForTimeout(30);
  }
  await page.close();
  return { fetched, states };
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const good = await run(browser, fixed);
    assert.deepEqual(good.fetched, [2, 3, 4, 5], 'the engine fetched pages 2 to 5 in order');
    assert.deepEqual(good.states.map(s => s.after), [2, 3, 4], 'the live sentinel was read after pages 2, 3 and 4');
    good.states.forEach(({ after, state }) => {
      const expect = nextUrl(after + 1);
      assert.ok(state, 'the sentinel is still on the page after fetch ' + after);
      assert.equal(state.href, expect, `after fetching page ${after} the visible link points at ${expect}`);
      assert.equal(state.url, expect, `and data-next-url does too`);
      assert.equal(state.next, String(after + 1), 'and data-next');
    });
    console.log('PASS fixed engine: link and data-next-url follow pages ' + good.states.map(s => s.after + 1).join(', '));
    if (old) {
      const bad = await run(browser, old);
      assert.ok(bad.states.some(({ after, state }) => state && after >= 3 && state.href === nextUrl(2)),
        'the engine on dev reproduces the fault: the link still says page 2 after page 3 was fetched');
      console.log('PASS dev engine reproduces the stale link (' + bad.states.map(s => s.state && s.state.href).join(' | ') + ')');
    } else {
      console.log('NOTE dev engine not available from git; fault reproduction skipped');
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
