// SNAPSMACK_EOF_HEADER
// Sean, 18 Dec 2026: the photo tabletop behind BEATBOX should be much larger (PM room 18910).
// data-table="2" lays the prints on a table twice the window each way and the view travels
// across it; without the attribute the September backdrop is exactly as it was (its builder is
// pinned by tests/organized-mayhem-restoration-regression.php). The real engine, 1440x900,
// card scale 0.6 (BEATBOX's own),
// a 700-photograph library. What is measured: the size of the one photograph request, how far
// the view travels, how many prints are in the page at once (the cost), that the window stays
// covered, and that new photographs come into view.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');
const engine = fs.readFileSync(path.join(__dirname, '../assets/js/ss-engine-organized-mayhem.js'), 'utf8');
const ORIGIN = 'http://om.test';
const W = 1440, H = 900;
const svg = (i) => `<svg xmlns="http://www.w3.org/2000/svg" width="40" height="30"><rect width="40" height="30" fill="hsl(${i * 7 % 360},60%,50%)"/></svg>`;

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };
  const browser = await chromium.launch({ headless: true });

  const run = async (attrs, watchMs, grow, start, reduced) => {
    const context = await browser.newContext({ viewport: { width: (start || [W, H])[0], height: (start || [W, H])[1] },
      reducedMotion: reduced ? 'reduce' : 'no-preference' });
    const counts = [];
    await context.route(ORIGIN + '/**', (route) => {
      const url = new URL(route.request().url());
      if (url.pathname.startsWith('/p/')) return route.fulfill({ contentType: 'image/svg+xml', body: svg(parseInt(url.pathname.slice(3), 10)) });
      if (url.searchParams.get('ajax') === 'mayhem') {
        const n = Math.min(700, parseInt(url.searchParams.get('count'), 10) || 120);
        counts.push(parseInt(url.searchParams.get('count'), 10));
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ images: Array.from({ length: n }, (_, i) => ({ id: i, title: 'p' + i, src: ORIGIN + '/p/' + i, url: '#' + i, aspect: 1.33 })) }) });
      }
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html><body style="margin:0">
        <div style="position:fixed;inset:0"><div data-mayhem data-api-url="?ajax=mayhem" data-pan="0" data-ambient="1" data-initial-count="90"
          data-card-scale="0.6" data-drift-ms="1500" ${attrs} style="position:absolute;inset:0"></div></div>
        <script>${engine}</script></body>` });
    });
    const page = await context.newPage();
    await page.goto(ORIGIN + '/');
    await page.waitForFunction(() => document.querySelectorAll('.om-card').length > 0, null, { timeout: 15000 });
    const sample = () => page.evaluate(() => {
      const w = innerWidth, h = innerHeight;
      let el = document.querySelector('.om-card'); while (el && !(el.style && el.style.transform && el.querySelector('.om-card'))) el = el.parentElement;
      const m = (el ? el.style.transform : '').match(/translate3d\((-?[\d.]+)px,\s*(-?[\d.]+)px/);
      // The prints ignore the pointer, so coverage is read from their boxes on screen.
      const boxes = Array.from(document.querySelectorAll('.om-card')).map((c) => c.getBoundingClientRect());
      let covered = 0, points = 0;
      for (let x = 40; x < w; x += 120) for (let y = 40; y < h; y += 120) {
        points++; if (boxes.some((b) => x >= b.left && x <= b.right && y >= b.top && y <= b.bottom)) covered++;
      }
      return { x: m ? -parseFloat(m[1]) : 0, y: m ? -parseFloat(m[2]) : 0, inPage: document.querySelectorAll('.om-card').length,
        srcs: Array.from(document.querySelectorAll('.om-card img')).map((i) => i.getAttribute('src')), covered: covered / points };
    });
    await page.waitForTimeout(1500);                       // the first photographs load
    if (grow) {                                            // the visitor maximises the window
      await page.setViewportSize({ width: grow[0], height: grow[1] });
      await page.waitForTimeout(1500);
    }
    const first = await sample();
    const seen = new Set(first.srcs);
    let maxX = 0, maxY = 0, maxInPage = first.inPage, minCovered = first.covered;
    let loX = first.x, hiX = first.x;
    const end = Date.now() + watchMs;
    while (Date.now() < end) {
      await page.waitForTimeout(500);
      const s = await sample();
      maxX = Math.max(maxX, Math.abs(s.x)); maxY = Math.max(maxY, Math.abs(s.y));
      loX = Math.min(loX, s.x); hiX = Math.max(hiX, s.x);
      maxInPage = Math.max(maxInPage, s.inPage); minCovered = Math.min(minCovered, s.covered);
      s.srcs.forEach((src) => seen.add(src));
    }
    await context.close();
    return { request: counts[0], travelX: Math.round(hiX - loX), firstInPage: first.inPage, maxInPage, maxX: Math.round(maxX), maxY: Math.round(maxY),
      minCovered: +minCovered.toFixed(2), photosAtStart: first.srcs.length, photosSeen: seen.size };
  };

  const big = await run('data-table="2"', 12000);
  console.log('large table:', JSON.stringify(big));
  // The September density over the larger area: 220 prints for a table 1.4 windows each way,
  // so 220 x (2.2 / 1.4)^2 = 543 for data-table="2". At most 600.
  check('the larger table asks once for the September density over its area (543)', big.request === 543, big);
  check('the view travels across the table: more than a third of the window sideways', big.maxX > W / 3, big);
  check('the page never holds more than 60% of the table at once (prints come and go with the view)', big.maxInPage <= 360, big);
  check('the window stays covered (at least 95% of sampled points on a print)', big.minCovered >= 0.95, big);
  check('photographs that were not on screen at the start come into view', big.photosSeen >= big.photosAtStart + 30, big);

  // Codex review of 3d703054: a window that grows after loading (1440x900 to 1920x1080, no
  // reload) carried the view past the table it had built, and coverage fell to 75%.
  const grown = await run('data-table="2"', 10000, [1920, 1080]);
  console.log('grown window:', JSON.stringify(grown));
  check('after the window grows to 1920x1080 the table still covers it (at least 95%)', grown.minCovered >= 0.95, grown);
  // The travel is centred on the built field, not on zero, so it is measured as a range.
  check('after the window grows the view still travels well past the September sway (over 240 px; that sway is 90)', grown.travelX > 240, grown);

  // Codex re-review of 1417020d: a STILL wall (the owner's "no drift", or a visitor who asks
  // for less motion) that grows from 1024x768 to 1920x1080 was left off-centre: 88% covered.
  for (const [label, attrs, reduced] of [['no drift', 'data-table="2" data-drift="0"', false], ['less motion', 'data-table="2"', true]]) {
    const still = await run(attrs, 4000, [1920, 1080], [1024, 768], reduced);
    console.log(label + ':', JSON.stringify(still));
    check(`${label}: after growing to 1920x1080 the still table covers the window (at least 95%)`, still.minCovered >= 0.95, still);
    check(`${label}: and it stays still`, still.travelX <= 1, still);
  }

  const today = await run('', 6000);
  console.log('no data-table:', JSON.stringify(today));
  check('without data-table the request is the September one (220)', today.request === 220, today);
  check('without data-table the sway stays within 5% of the window, as before', today.maxX <= Math.min(W, H) * 0.05 + 1 && today.maxY <= Math.min(W, H) * 0.05 + 1, today);

  await browser.close();
  if (failures.length) { console.log(`FAIL ${failures.length}`); process.exit(1); }
  console.log('PASS: the larger table, only when asked');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
