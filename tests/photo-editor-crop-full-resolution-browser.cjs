#!/usr/bin/env node
'use strict';
/**
 * SS-2125: Edit Image crops at the photograph's full resolution, not the preview's.
 *
 * On 0.7.1051 a square crop of a 3840-pixel photograph saved at 398 x 398: the
 * crop was copied out of the preview canvas, which is scaled down to fit the
 * window. This drives the real editor (assets/js/ss-engine-photo-editor.js) in
 * Chromium, crops a 3840 x 2560 photograph 1:1 through its own buttons, and
 * decodes the JPEG that Save would upload.
 *
 * The test photograph encodes position in colour: red rises left to right and
 * green rises top to bottom. Reading the corners of the saved crop gives the
 * source rectangle it came from, so the check is on the pixels, not on a number
 * the code reports about itself.
 *
 * Run at two window sizes, so the preview scale differs and a crop that still
 * depended on it would differ too. Also run after a 90-degree turn.
 *
 * NOT covered: the server side of the save (core/photo-editor-save.php), the
 * thumbnails it makes, a real photograph, and a freeform-drawn box.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const editor = fs.readFileSync(process.env.SS2125_EDITOR || path.join(root, 'assets/js/ss-engine-photo-editor.js'), 'utf8');
const ORIGIN = 'http://editor.test';
const W = 3840, H = 2560;

const failures = [];
let checks = 0;
const check = (what, ok, saw) => {
  checks++;
  console.log(`${ok ? 'PASS' : 'FAIL'} ${what}${ok ? '' : '  saw: ' + JSON.stringify(saw)}`);
  if (!ok) failures.push(what);
};

async function cropAndSave(browser, viewport, rotate) {
  const context = await browser.newContext({ viewport });
  const page = await context.newPage();
  page.on('dialog', (d) => { console.log('dialog: ' + d.message()); d.dismiss(); });
  page.on('pageerror', (e) => console.log('pageerror: ' + e.message));
  await context.route(ORIGIN + '/', (r) => r.fulfill({ contentType: 'text/html',
    body: '<!doctype html><html><head></head><body><script src="/editor.js"></script></body></html>' }));
  await context.route(ORIGIN + '/editor.js', (r) => r.fulfill({ contentType: 'text/javascript', body: editor }));
  await page.goto(ORIGIN + '/');
  // Capture what Save posts, instead of sending it.
  await page.evaluate(({ W, H }) => {
    const orig = FormData.prototype.append;
    FormData.prototype.append = function (k, v) { if (k === 'image') window.__saved = v; return orig.apply(this, arguments); };
    XMLHttpRequest.prototype.send = function () { window.__sent = true; };
    const c = document.createElement('canvas');
    c.width = W; c.height = H;
    const g = c.getContext('2d');
    const img = g.createImageData(W, H);
    for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) {
      const i = (y * W + x) * 4;
      img.data[i] = Math.round(x / (W - 1) * 255);
      img.data[i + 1] = Math.round(y / (H - 1) * 255);
      img.data[i + 2] = 128; img.data[i + 3] = 255;
    }
    g.putImageData(img, 0, 0);
    window.__src = c.toDataURL('image/png');
    SnapPhotoEditor.open(window.__src, 7);
  }, { W, H });
  await page.waitForFunction(() => document.getElementById('pe-canvas') && document.getElementById('pe-canvas').width > 0);
  if (rotate) {
    await page.click('[data-action="rotate-cw"]');
  }
  const preview = await page.evaluate(() => { const c = document.getElementById('pe-canvas'); return [c.width, c.height]; });
  await page.click('[data-action="crop"]');
  await page.click('[data-ratio="1:1"]');
  await page.click('[data-action="apply-crop"]');
  await page.waitForFunction(() => document.getElementById('pe-crop-overlay').style.display === 'none');
  await page.click('[data-action="save"]');
  await page.waitForFunction(() => window.__saved instanceof Blob, null, { timeout: 30000 });
  const out = await page.evaluate(async () => {
    const bmp = await createImageBitmap(window.__saved);
    const c = document.createElement('canvas');
    c.width = bmp.width; c.height = bmp.height;
    const g = c.getContext('2d');
    g.drawImage(bmp, 0, 0);
    // Average a 9x9 patch, in from each corner, to ride out JPEG noise.
    const at = (x, y) => {
      const d = g.getImageData(x, y, 9, 9).data;
      let r = 0, gg = 0;
      for (let i = 0; i < d.length; i += 4) { r += d[i]; gg += d[i + 1]; }
      return [r / 81, gg / 81];
    };
    return { w: bmp.width, h: bmp.height, type: window.__saved.type,
      tl: at(4, 4), br: at(bmp.width - 13, bmp.height - 13) };
  });
  await context.close();
  return { preview, out };
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    for (const vp of [{ width: 1920, height: 1080 }, { width: 1024, height: 768 }]) {
      const label = `${vp.width}x${vp.height}`;
      const { preview, out } = await cropAndSave(browser, vp, false);
      // The preview is far smaller than the photograph at both sizes, so a crop
      // still taken from it cannot pass the size checks below.
      check(`${label}: the preview is scaled down (${preview.join('x')})`, preview[0] < W / 2, preview);
      check(`${label}: the saved crop is square`, Math.abs(out.w - out.h) <= 1, out);
      check(`${label}: the saved crop is full resolution, not the preview's (${out.w}px; preview ${preview[1]}px tall)`,
        out.w > preview[1] * 2 && out.w >= 1500, out);
      check(`${label}: it is no larger than the photograph's short side`, out.h <= H, out);
      // Which source pixels the crop's corners came from, from the colour code.
      const x0 = out.tl[0] / 255 * (W - 1), y0 = out.tl[1] / 255 * (H - 1);
      const x1 = out.br[0] / 255 * (W - 1), y1 = out.br[1] / 255 * (H - 1);
      const tol = 2 * W / 255;   // two colour steps, about 30 source pixels
      check(`${label}: the crop is centred, as the 1:1 box was`,
        Math.abs((x0 + x1) / 2 - W / 2) <= tol && Math.abs((y0 + y1) / 2 - H / 2) <= tol, { x0, y0, x1, y1 });
      check(`${label}: the saved pixels are the source pixels one for one, not stretched`,
        Math.abs((x1 - x0) - (out.w - 18)) <= tol && Math.abs((y1 - y0) - (out.h - 18)) <= tol, { x0, y0, x1, y1, w: out.w });
      check(`${label}: Save posts a JPEG`, out.type === 'image/jpeg', out.type);
    }
    const { preview, out } = await cropAndSave(browser, { width: 1440, height: 900 }, true);
    check(`after a 90-degree turn the preview is portrait (${preview.join('x')})`, preview[1] > preview[0], preview);
    check('after a 90-degree turn the saved crop is square and full resolution',
      Math.abs(out.w - out.h) <= 1 && out.w >= 1500 && out.w > preview[0] * 2, out);
    // Turned clockwise, source x runs down the saved image and source y runs right to left.
    check('after a 90-degree turn the crop comes from the turned photograph',
      out.br[0] > out.tl[0] + 20 && out.tl[1] > out.br[1] + 20, out);
  } finally {
    await browser.close();
  }
  if (failures.length) {
    console.error(`FAIL: photo-editor-crop-full-resolution-browser (${failures.length} of ${checks})`);
    process.exit(1);
  }
  console.log(`PASS: photo-editor-crop-full-resolution-browser (${checks} checks)`);
})().catch((e) => { console.error(e); process.exit(1); });

// ===== SNAPSMACK EOF =====
