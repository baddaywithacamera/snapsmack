// SNAPSMACK_EOF_HEADER
// SS-2065 (Sean, 18 Dec 2026: "the background of photos that floats, it feels limited right
// now"). The real Organized Mayhem engine runs in ambient mode against a 300-photograph pool:
// - with data-recycle="1", prints fade to photographs that were not on screen, the number of
//   prints stays the same, no photograph shows twice at once, and a swapping print is marked;
// - without the attribute (INSTANT CAMERA, BEATBOX 0.1.19) nothing is swapped;
// - a visitor who asks for less motion gets no swaps even with the attribute.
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
    const context = await browser.newContext({ viewport: { width: 1200, height: 800 }, reducedMotion: reduced ? 'reduce' : 'no-preference' });
    await context.route(ORIGIN + '/**', (route) => {
      const url = new URL(route.request().url());
      if (url.pathname.startsWith('/p/')) return route.fulfill({ contentType: 'image/svg+xml', body: svg(parseInt(url.pathname.slice(3), 10)) });
      if (url.searchParams.get('ajax') === 'mayhem') {
        const n = Math.min(300, parseInt(url.searchParams.get('count'), 10) || 120);
        const ids = Array.from({ length: 300 }, (_, i) => i).sort(() => Math.random() - 0.5).slice(0, n);
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ images: ids.map((i) => ({ id: i, title: 'p' + i, src: ORIGIN + '/p/' + i, url: '#' + i, aspect: 1.33 })) }) });
      }
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html><body style="margin:0">
        <div style="position:fixed;inset:0"><div data-mayhem data-api-url="?ajax=mayhem" data-pan="0" data-ambient="1" data-initial-count="90"
          data-card-scale="0.53" data-drift="1" data-drift-ms="3600" ${attrs} style="position:absolute;inset:0"></div></div>
        <script>${engine}</script></body>` });
    });
    const page = await context.newPage();
    await page.goto(ORIGIN + '/');
    await page.waitForFunction(() => document.querySelectorAll('.om-card').length > 0, null, { timeout: 15000 });
    await page.waitForTimeout(600);
    const snap = () => page.evaluate(() => Array.from(document.querySelectorAll('.om-card img')).map((i) => i.getAttribute('src')));
    const before = await snap();
    let sawSwapping = false;
    const end = Date.now() + 7000;
    while (Date.now() < end) {
      if (await page.evaluate(() => !!document.querySelector('.om-card[data-swapping]'))) sawSwapping = true;
      await page.waitForTimeout(200);
    }
    await page.waitForTimeout(1600);                       // let a swap in progress finish
    const after = await snap();
    await context.close();
    const was = new Set(before);
    return { count: [before.length, after.length], changed: after.filter((s, i) => s !== before[i]).length,
      fresh: after.filter((s) => !was.has(s)).length, dupes: after.length - new Set(after).size, sawSwapping };
  };

  let got = await run('data-recycle="1" data-recycle-ms="1500"', false);
  check('with recycling on, prints change to photographs that were not on screen', got.changed >= 2 && got.fresh >= 2, got);
  check('the number of prints stays the same', got.count[0] > 0 && got.count[0] === got.count[1], got);
  check('no photograph is on screen twice', got.dupes === 0, got);
  check('a print being swapped is marked for the music lights', got.sawSwapping, got);
  got = await run('', false);
  check('without data-recycle nothing changes (INSTANT CAMERA, BEATBOX 0.1.19)', got.changed === 0 && !got.sawSwapping, got);
  got = await run('data-recycle="1" data-recycle-ms="1500"', true);
  check('a visitor who asks for less motion gets no swaps', got.changed === 0 && !got.sawSwapping, got);

  await browser.close();
  if (failures.length) { console.log(`FAIL ${failures.length}`); process.exit(1); }
  console.log('PASS: Organized Mayhem recycles slowly, only when asked');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
