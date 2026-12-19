// SNAPSMACK_EOF_HEADER
// Sean, 18 Dec 2026, on BEATBOX: "the wall stops floating behind the img tiles after a minute".
// The frame-time watchdog stepped down to tier 3 after enough slow frames and turned the sway
// off for the rest of the visit. The ambient backdrop now keeps its sway at every tier (PM room
// 18910); the owner's "no drift" and a visitor who asks for less motion still stop it.
// The real Organized Mayhem engine, ambient mode, with 50 ms frames forced until tier 3.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');
const engine = fs.readFileSync(path.join(__dirname, '../assets/js/ss-engine-organized-mayhem.js'), 'utf8');
const ORIGIN = 'http://om.test';
const svg = (i) => `<svg xmlns="http://www.w3.org/2000/svg" width="40" height="30"><rect width="40" height="30" fill="hsl(${i * 7 % 360},60%,50%)"/></svg>`;

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };
  const browser = await chromium.launch({ headless: true });

  const run = async (attrs, reduced) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, reducedMotion: reduced ? 'reduce' : 'no-preference' });
    await context.route(ORIGIN + '/**', (route) => {
      const url = new URL(route.request().url());
      if (url.pathname.startsWith('/p/')) return route.fulfill({ contentType: 'image/svg+xml', body: svg(parseInt(url.pathname.slice(3), 10)) });
      if (url.searchParams.get('ajax') === 'mayhem') {
        const n = Math.min(300, parseInt(url.searchParams.get('count'), 10) || 120);
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ images: Array.from({ length: n }, (_, i) => ({ id: i, title: 'p' + i, src: ORIGIN + '/p/' + i, url: '#' + i, aspect: 1.33 })) }) });
      }
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html><body>
        <div data-mayhem data-api-url="?ajax=mayhem" data-pan="0" data-ambient="1" data-initial-count="90"
          data-card-scale="0.6" data-drift-ms="2770" ${attrs}></div>
        <script>${engine}</script></body>` });
    });
    const page = await context.newPage();
    const tiers = [];
    page.on('console', (m) => { const k = (m.text().match(/watchdog: scaled to tier (\d)/) || [])[1]; if (k) tiers.push(+k); });
    await page.goto(ORIGIN + '/');
    await page.waitForFunction(() => document.querySelectorAll('.om-card').length > 0, null, { timeout: 15000 });
    // A slow machine: 50 ms frames until the watchdog reaches tier 3 (at most 20 s), then normal.
    await page.evaluate(() => {
      window.__slow = true;
      const burn = () => { const t = performance.now() + 50; while (performance.now() < t) { /* busy */ } if (window.__slow) requestAnimationFrame(burn); };
      requestAnimationFrame(burn);
    });
    const deadline = Date.now() + 20000;
    while (Math.max(0, ...tiers) < 3 && Date.now() < deadline) await page.waitForTimeout(250);
    await page.evaluate(() => { window.__slow = false; });
    await page.waitForTimeout(300);
    // After tier 3: sample the wall's transform for four seconds.
    const seen = new Set();
    for (let i = 0; i < 8; i++) {
      seen.add(await page.evaluate(() => {
        let el = document.querySelector('.om-card'); while (el && !(el.style && el.style.transform && el.querySelector('.om-card'))) el = el.parentElement;
        return el ? el.style.transform : '';
      }));
      await page.waitForTimeout(500);
    }
    await context.close();
    return { topTier: Math.max(0, ...tiers), positions: seen.size };
  };

  let got = await run('data-drift="1"', false);
  check('the slow frames take the watchdog to tier 3', got.topTier === 3, got);
  check('after tier 3 the backdrop is still floating', got.positions >= 4, got);
  got = await run('data-drift="0"', false);
  check('with the owner\'s drift switched off the backdrop stays still', got.positions <= 1, got);
  got = await run('data-drift="1"', true);
  check('a visitor who asks for less motion gets a still backdrop', got.positions <= 1, got);

  await browser.close();
  if (failures.length) { console.log(`FAIL ${failures.length}`); process.exit(1); }
  console.log('PASS: the Organized Mayhem backdrop keeps floating on a slow machine');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
