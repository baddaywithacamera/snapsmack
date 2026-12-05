// SNAPSMACK_EOF_HEADER
// SS-1290 (Codex 13436/13447/13449): on a skin that prints BOTH an archive
// thumbnail grid and a scroll wall (50 SHADES, NEW HORIZON) and shows one, the
// columns engine must page the VISIBLE one. It used to take the first match in
// page order -- the hidden #browse-grid -- and give up, so Columns and Square
// stopped at 24. Real assets/js/ss-engine-columns.js in Chromium.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const ENGINE = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'ss-engine-columns.js'), 'utf8');
// THE NEGATIVE CONTROL (Muse 13474): the same engine with its resolver put back
// to the pre-fix line -- the first match in page order -- must reproduce the
// fault on this page, or the fixture is not testing what it claims to.
const RESOLVER = /var grid = null, grids = document\.querySelectorAll\(('[^']+')\), g;[\s\S]*?if \(!grid\) grid = grids\[0\] \|\| null;/;
assert.ok(RESOLVER.test(ENGINE), 'the visible-pane resolver is present in the engine (if this fails, the control below cannot be built)');
const OLD_ENGINE = ENGINE.replace(RESOLVER, (_, sel) => `var grid = document.querySelector(${sel});`);

// layout: 'square' | 'columns' -> the wall is visible; 'thumbs' -> the grid is.
const page = (n, layout, wallClass) => `<!doctype html><html data-archive-layout="${layout}"><style>
body{margin:0}.tile{height:400px;width:200px}
html[data-archive-layout="thumbs"] #justified-grid{display:none}
html:not([data-archive-layout="thumbs"]) #browse-grid{display:none}
</style>
<main id="browse-grid" class="archive-grid"><div class="tile thumb" data-page="${n}">T${n}a</div><div class="tile thumb" data-page="${n}">T${n}b</div></main>
<section id="justified-grid" class="${wallClass}"><div class="tile ss-masonry-item" data-page="${n}"><img alt="" width="200" height="300"></div><div class="tile ss-masonry-item" data-page="${n}"><img alt="" width="200" height="300"></div></section>
${n < 3 ? `<div class="scroll-wall-sentinel" data-next="${n + 1}" data-has-more="1"></div>` : ''}
<script src="/engine.js"></script></html>`;

let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const run = async (layout, wallClass, engine = ENGINE) => {
      const p = await browser.newPage({ viewport: { width: 1440, height: 700 } });
      await p.route('http://wall.test/**', r => {
        const u = new URL(r.request().url());
        if (u.pathname === '/engine.js') return r.fulfill({ contentType: 'text/javascript', body: engine });
        return r.fulfill({ contentType: 'text/html', body: page(Number(u.searchParams.get('page') || 1), layout, wallClass) });
      });
      await p.goto('http://wall.test/archive', { waitUntil: 'networkidle' });
      for (let i = 0; i < 6; i++) {
        await p.evaluate(() => window.scrollTo(0, document.scrollingElement.scrollHeight));
        await p.waitForTimeout(250);
      }
      const counts = await p.evaluate(() => ({
        wall: document.querySelectorAll('#justified-grid > *').length,
        grid: document.querySelectorAll('#browse-grid > *').length,
      }));
      await p.close();
      return counts;
    };

    let c = await run('square', 'ss-square-wall', OLD_ENGINE);
    ok(c.wall === 2 && c.grid === 2, `CONTROL: with the old first-match resolver, Square stops at the first page (2 tiles; saw wall ${c.wall}, grid ${c.grid})`);
    c = await run('columns', 'ss-masonry', OLD_ENGINE);
    ok(c.wall === 2, `CONTROL: and so does Columns (2 tiles; saw ${c.wall})`);

    c = await run('square', 'ss-square-wall');
    ok(c.wall === 6, `SQUARE: the visible wall continues through pages 2 and 3 (6 tiles; saw ${c.wall})`);
    ok(c.grid === 2, `and nothing is appended into the hidden thumbnail grid (saw ${c.grid})`);

    c = await run('columns', 'ss-masonry');
    ok(c.wall === 6, `COLUMNS: the visible wall continues through pages 2 and 3 (6 tiles; saw ${c.wall})`);
    ok(c.grid === 2, `and the hidden thumbnail grid is left alone (saw ${c.grid})`);

    c = await run('thumbs', 'ss-square-wall');
    ok(c.grid === 6, `THUMBS (unchanged): with the grid visible, the grid is the one that pages (6; saw ${c.grid})`);
    ok(c.wall === 2, `and the hidden wall is left alone (saw ${c.wall})`);
  } finally {
    await browser.close();
  }
  console.log(`SS-1290: the columns engine pages the visible pane (${checks} checks)`);
})().catch(e => { console.error(e); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
