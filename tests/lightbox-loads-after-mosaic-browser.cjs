// SNAPSMACK_EOF_HEADER
// SS-1803 (Codex 13116/13146): on TELEGRAM a tapped mosaic photo opened no
// lightbox. core/meta.php loaded ss-engine-lightbox.js BEFORE ss-engine-mosaic.js;
// both are defer, so the lightbox scanned for data-lightbox-src before the
// mosaic engine had built its tiles. Runs the REAL engines in Chromium at 390px
// with touch, in the old order and the new order, and taps a mosaic photo.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const lightbox = fs.readFileSync('assets/js/ss-engine-lightbox.js', 'utf8');
const mosaic = fs.readFileSync('assets/js/ss-engine-mosaic.js', 'utf8');
const mosaicCss = fs.readFileSync('assets/css/ss-engine-mosaic.css', 'utf8');
const meta = fs.readFileSync('core/meta.php', 'utf8');

const px = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="800"><rect width="1200" height="800" fill="steelblue"/></svg>');
const items = JSON.stringify(Array.from({ length: 5 }, (_, i) => ({ id: i + 1, width: 1200, height: 800, src: px, full: px })));

function html(order) {
  const tags = order.map(n => `<script src="/${n}.js" defer></script>`).join('');
  return `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>${mosaicCss}</style>${tags}</head>`
    + `<body><article><div class="snap-mosaic" data-mosaic='${items.replace(/'/g, '&#39;')}'></div></article></body></html>`;
}

async function tapOpens(browser, order) {
  const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
  const page = await ctx.newPage();
  await page.route('https://telegram.test/**', route => {
    const p = new URL(route.request().url()).pathname;
    if (p === '/lightbox.js') return route.fulfill({ contentType: 'application/javascript', body: lightbox });
    if (p === '/mosaic.js') return route.fulfill({ contentType: 'application/javascript', body: mosaic });
    return route.fulfill({ contentType: 'text/html', body: html(order) });
  });
  await page.goto('https://telegram.test/post/essay');
  await page.waitForSelector('.snap-mosaic img[data-lightbox-src]');
  const tiles = await page.locator('.snap-mosaic img[data-lightbox-src]').count();
  await page.tap('.snap-mosaic img[data-lightbox-src]');
  await page.waitForTimeout(250);
  const open = await page.evaluate(() => {
    const o = document.getElementById('ss-lightbox-overlay');
    return !!o && o.style.display !== 'none' && o.style.opacity !== '0';
  });
  let closed = null;
  if (open) {
    await page.keyboard.press('Escape');
    await page.waitForTimeout(250);
    closed = await page.evaluate(() => {
      const o = document.getElementById('ss-lightbox-overlay');
      return !o || o.style.display === 'none' || o.style.opacity === '0';
    });
  }
  await ctx.close();
  return { tiles, open, closed };
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const old = await tapOpens(browser, ['lightbox', 'mosaic']);
    assert.equal(old.tiles, 5, 'the mosaic built five tiles carrying data-lightbox-src');
    assert.equal(old.open, false, 'THE FAULT: lightbox loaded first, a tapped mosaic photo opens nothing');
    console.log('PASS old order (lightbox, mosaic) reproduces SS-1803: tap opens nothing');

    const fixed = await tapOpens(browser, ['mosaic', 'lightbox']);
    assert.equal(fixed.tiles, 5);
    assert.equal(fixed.open, true, 'mosaic first, a tapped mosaic photo opens the lightbox');
    assert.equal(fixed.closed, true, 'and Escape closes it');
    console.log('PASS new order (mosaic, lightbox): tap opens, Escape closes');

    const at = name => meta.indexOf(`assets/js/${name}.js`);
    assert.ok(at('ss-engine-mosaic') > -1 && at('ss-engine-lightbox') > at('ss-engine-mosaic')
      && at('ss-engine-lightbox') > at('ss-engine-rows'),
      'core/meta.php loads the lightbox after the mosaic, columns and rows engines');
    assert.equal(meta.split('assets/js/ss-engine-lightbox.js').length - 1, 1, 'and loads it once');
    console.log('PASS core/meta.php order');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
