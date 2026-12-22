// SNAPSMACK_EOF_HEADER
// The meter ring on BEATBOX's photo pop-up (Sean, 17 Dec 2026: every photograph wears the ring).
// The real meter engine runs against the real stylesheet: its level reaches the pop-up, which the
// layout marks with data-music-ring, and the pop-up's border lights; an unmarked box gets nothing.
// Read from the values the engine writes and the pixels the stylesheet draws, not from their text.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');
const css = fs.readFileSync(path.join(__dirname, '../skins/beatbox/style.css'), 'utf8');
const engine = fs.readFileSync(path.join(__dirname, '../assets/js/ss-engine-music-lights.js'), 'utf8');
const layout = fs.readFileSync(path.join(__dirname, '../skins/beatbox/layout.php'), 'utf8');

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };

  const overlayTag = (layout.match(/<div id="bb-modal-overlay"[^>]*>/) || [''])[0];
  check('the BEATBOX layout marks its photo pop-up for the meter', / data-music-ring[ >]/.test(overlayTag), overlayTag);
  const pageTag = (layout.match(/<article class="bb-static-page[^"]*"[^>]*>/) || [''])[0];
  check('the BEATBOX layout marks its static page for the meter', / data-music-ring[ >]/.test(pageTag), pageTag);

  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 900, height: 700 }, deviceScaleFactor: 1 });
  await page.setContent(`<!doctype html><style>${css}</style>
    <style>body{margin:0;background:#000} .bb-modal-frame{position:absolute;left:100px;top:50px;width:500px;height:500px}
      .bb-post-ig{height:100%} .shot{display:block;width:100%;height:40%}</style>
    <div data-music data-bb-tracks="[]"></div>
    <div data-music-bar><button type="button" data-bb="lights"></button></div>
    <div id="browse-grid"><div class="bb-tile"></div></div>
    <div id="unmarked"></div>
    <div id="bb-modal-overlay" class="bb-modal-overlay" data-music-ring><div class="bb-modal-frame">
      <article class="bb-post-ig"><div class="bb-post-ig-image"><div class="shot"></div></div></article></div></div>
    <script>${engine}</script>`);

  // A visitor turns the lights on, then the music reaches full level through the engine's own call.
  await page.click('[data-bb="lights"]');
  const read = () => page.evaluate(() => ['#browse-grid', '#bb-modal-overlay', '#unmarked']
    .map((s) => document.querySelector(s).style.getPropertyValue('--bb-bdr-len')));
  await page.evaluate(() => window.SmackMusic.level(1));
  let got = await read();
  check('at full level the engine writes the same ring length on the grid and the pop-up', got[0] !== '' && got[0] !== '0%' && got[1] === got[0], got);
  check('a box the skin did not mark gets nothing', got[2] === '', got);

  const panel = await page.evaluate(() => { const r = document.querySelector('.bb-post-ig-image').getBoundingClientRect(); return { x: r.left, y: r.top, w: r.width, h: r.height }; });
  const reader = await browser.newPage();
  const pixels = async (y, parts) => {
    const shot = await page.screenshot({ clip: { x: panel.x, y, width: panel.w, height: 1 } });
    return reader.evaluate(async ({ data, parts }) => {
      const img = new Image(); img.src = 'data:image/png;base64,' + data; await img.decode();
      const c = document.createElement('canvas'); c.width = img.width; c.height = img.height;
      const g = c.getContext('2d'); g.drawImage(img, 0, 0);
      return parts.map((f) => Array.from(g.getImageData(Math.floor(img.width * f), 0, 1, 1).data.slice(0, 3)));
    }, { data: shot.toString('base64'), parts });
  };
  const colour = (hex) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
  const green = colour(await page.evaluate(() => getComputedStyle(document.querySelector('.bb-tile')).getPropertyValue('--bb-meter-low').trim()));
  const grey = [0x6a, 0x6d, 0x75];
  const near = (a, b) => a.every((v, i) => Math.abs(v - b[i]) <= 6);
  got = await pixels(panel.y + 2, [0.2, 0.3]);
  check('the pop-up border lights green along its top at full level', near(got[0], green) && near(got[1], green), got);
  got = await pixels(panel.y + panel.h / 2, [0.5]);
  check('inside the border the panel keeps its own dark background, not the border grey', near(got[0], [0, 0, 0]), got);

  // Lights off: the engine puts the ring out everywhere it lit it, the pop-up included.
  await page.click('[data-bb="lights"]');
  got = await read();
  check('lights off puts the pop-up ring out', got[1] === '0%' && got[0] === '0%', got);
  got = await pixels(panel.y + 2, [0.2, 0.5, 0.9]);
  check('with the lights off the pop-up border is plain grey', got.every((c) => near(c, grey)), got);

  // A static page: its hero photograph and a photograph in the text both wear the ring.
  const sp = await browser.newPage({ viewport: { width: 900, height: 900 }, deviceScaleFactor: 1 });
  await sp.setContent(`<!doctype html><style>${css}</style><style>body{margin:0;background:#000} img{display:block;width:400px;height:200px;background:#000}</style>
    <div data-music data-bb-tracks="[]"></div><div data-music-bar><button type="button" data-bb="lights"></button></div>
    <article class="bb-static-page bb-static-content" data-music-ring><div class="page-hero"><img alt="" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7"></div>
      <div class="bb-static-body description"><p><img alt="" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7"></p></div></article>
    <script>${engine}</script>`);
  await sp.click('[data-bb="lights"]');
  await sp.evaluate(() => window.SmackMusic.level(1));
  const pageLen = await sp.evaluate(() => document.querySelector('article.bb-static-page').style.getPropertyValue('--bb-bdr-len'));
  check('at full level the engine writes the ring length on the static page', pageLen !== '' && pageLen !== '0%', pageLen);
  for (const [name, sel] of [['hero photograph', '.page-hero img'], ['photograph in the text', '.bb-static-body img']]) {
    const box = await sp.evaluate((sel) => { const r = document.querySelector(sel).getBoundingClientRect(); return { x: r.left, y: r.top, w: r.width }; }, sel);
    const shot = await sp.screenshot({ clip: { x: box.x, y: box.y + 1, width: box.w, height: 1 } });
    const row = await reader.evaluate(async ({ data }) => {
      const img = new Image(); img.src = 'data:image/png;base64,' + data; await img.decode();
      const c = document.createElement('canvas'); c.width = img.width; c.height = img.height;
      const g = c.getContext('2d'); g.drawImage(img, 0, 0);
      return Array.from(g.getImageData(Math.floor(img.width * 0.2), 0, 1, 1).data.slice(0, 3));
    }, { data: shot.toString('base64') });
    check(`the static page's ${name} lights green along its top at full level`, near(row, green), row);
  }

  await browser.close();
  if (failures.length) { console.error(`FAILED: ${failures.length}`); process.exit(1); }
  console.log('PASS: the photo pop-up wears the meter ring.');
})();
// ===== SNAPSMACK EOF =====
