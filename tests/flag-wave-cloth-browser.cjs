// SNAPSMACK_EOF_HEADER
// SS-2067: the flag engine is a cloth, to Muse's spec (room 18611 / 18931).
//
// Runs the REAL assets/js/ss-engine-flag-wave.js in Chromium on the PARADE
// trans flag and reads the pixels it draws:
//   - the stripes compress in the folds: the white stripe's thickness changes
//     across the flag (the old slice renderer only shifted stripes, so their
//     thickness never changed);
//   - the folds travel: two moments differ;
//   - the hoist is pinned: the stripes at the left edge stay where they hang;
//   - no bare edge at full wind (amplitude 100, speed 100) over many frames;
//   - reduced motion is a true still frame, and it still shows folds;
//   - the markup contract holds: plain and weighted stripe lists, opacity.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const ENGINE = fs.readFileSync(process.env.FLAG_ENGINE || path.join(__dirname, '..', 'assets', 'js', 'ss-engine-flag-wave.js'), 'utf8');
const TRANS = '["#55CDFC","#F7A8B8","#FFFFFF","#F7A8B8","#55CDFC"]';
let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

const page = (attrs) => `<!doctype html><html><body style="margin:0;background:#808"><div data-flag-wave ${attrs} style="position:fixed;inset:0"></div></body></html>`;

async function open(browser, attrs, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, reducedMotion: opts.reduced ? 'reduce' : 'no-preference' });
  const p = await ctx.newPage();
  await p.setContent(page(attrs));
  await p.addScriptTag({ content: ENGINE });
  // A cold browser draws its first frame after ~750 ms; start reading only
  // once the flag is on the canvas, so a slow start is never a false bare edge.
  await p.waitForFunction(() => {
    const c = document.querySelector('canvas.flag-wave-canvas');
    return c && c.getContext('2d').getImageData(c.width >> 1, c.height >> 1, 1, 1).data[3] > 250;
  }, null, { timeout: 15000 });
  await p.waitForTimeout(opts.wait || 300);
  return { p, ctx };
}

// Pixels of the engine's own canvas, read in the page.
const read = (p, fn, arg) => p.evaluate(({ fn, arg }) => {
  const c = document.querySelector('canvas.flag-wave-canvas');
  const g = c.getContext('2d'); const d = g.getImageData(0, 0, c.width, c.height);
  return (new Function('d', 'w', 'h', 'arg', fn))(d.data, c.width, c.height, arg);
}, { fn, arg });

// Thickness of the white stripe in sample columns. White (lit or in shadow) is
// grey-balanced; pink leans red, blue leans blue.
const WHITE_RUNS = `
  const out = [];
  for (let x = 40; x < w - 40; x += 40) {
    let run = 0;
    for (let y = 0; y < h; y++) {
      const o = (y * w + x) * 4, r = d[o], g = d[o + 1], b = d[o + 2];
      if (Math.abs(r - g) < 22 && Math.abs(g - b) < 22 && r > 90) run++;
    }
    out.push(run);
  }
  return out;`;

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    // 1. Folds compress the stripes, and they travel.
    let { p, ctx } = await open(browser, `data-stripes='${TRANS}' data-speed="30" data-amplitude="40"`);
    const runsA = await read(p, WHITE_RUNS);
    await p.waitForTimeout(700);
    const runsB = await read(p, WHITE_RUNS);
    const spread = Math.max(...runsA) - Math.min(...runsA);
    ok(Math.min(...runsA) > 100 && spread >= 6, `the white stripe's thickness changes across the flag, so the folds compress it (${Math.min(...runsA)}-${Math.max(...runsA)}px)`);
    ok(runsA.join() !== runsB.join(), 'the folds travel: the flag differs 0.7 s later');

    // 1b. The folds show on the white stripe, and not only at the far end: a
    // highlight alone is white on white there. Brightness along the middle row.
    const NEAR = `
      let lo = 255, hi = 0; const y = h >> 1;
      for (let x = Math.round(w * 0.06); x < w * 0.5; x++) { const g = d[(y * w + x) * 4 + 1]; if (g < lo) lo = g; if (g > hi) hi = g; }
      return [lo, hi];`;
    let near = [255, 0];
    for (let n = 0; n < 12; n++) {
      const seen = await read(p, NEAR);
      near = [Math.min(near[0], seen[0]), Math.max(near[1], seen[1])];
      await p.waitForTimeout(250);
    }
    ok(near[0] < 190 && near[1] > 250, `the white stripe is shaded in the half nearest the hoist (${near[0]}-${near[1]})`);

    // 2. The hoist is pinned: the colour boundaries at the left edge stay put.
    const EDGE = `
      const ys = []; let prev = null;
      for (let y = 0; y < h; y++) { const o = (y * w + 2) * 4; const k = d[o] > d[o + 2] + 20 ? 'p' : (d[o + 2] > d[o] + 60 ? 'b' : 'w');
        // One blended pixel between two stripes is not a stripe of its own.
        if (prev !== null && k !== prev && !(ys.length && y - ys[ys.length - 1] < 3)) ys.push(y); prev = k; }
      return ys;`;
    const edge1 = await read(p, EDGE);
    await p.waitForTimeout(900);
    const edge2 = await read(p, EDGE);
    ok(edge1.length >= 4 && edge1.length === edge2.length && edge1.every((y, i) => Math.abs(y - edge2[i]) <= 2), `the hoist is pinned: the stripe boundaries at the left edge stay put (${edge1.join(',')} then ${edge2.join(',')})`);
    await ctx.close();

    // 3. Full wind never shows the page behind the flag at any edge.
    ({ p, ctx } = await open(browser, `data-stripes='${TRANS}' data-speed="100" data-amplitude="100"`));
    let bare = 0;
    for (let n = 0; n < 30; n++) {
      bare += await read(p, `
        let bad = 0;
        const at = (x, y) => d[(y * w + x) * 4 + 3];
        for (let x = 0; x < w; x += 8) { if (at(x, 0) < 250) bad++; if (at(x, h - 1) < 250) bad++; }
        for (let y = 0; y < h; y += 8) { if (at(0, y) < 250) bad++; if (at(w - 1, y) < 250) bad++; }
        return bad;`);
      await p.waitForTimeout(90);
    }
    ok(bare === 0, `at amplitude 100 and speed 100, 30 frames show no bare edge (${bare} uncovered edge samples)`);
    await ctx.close();

    // 4. Reduced motion: a true still frame, with folds in it.
    ({ p, ctx } = await open(browser, `data-stripes='${TRANS}' data-speed="100" data-amplitude="60"`, { reduced: true }));
    const still1 = await read(p, WHITE_RUNS);
    await p.waitForTimeout(1200);
    const still2 = await read(p, WHITE_RUNS);
    ok(still1.join() === still2.join(), 'reduced motion: nothing moves in 1.2 s');
    ok(Math.max(...still1) - Math.min(...still1) >= 4, 'reduced motion: the still frame still shows folds');
    await ctx.close();

    // 5. The markup contract: weighted pairs, and the opacity control.
    ({ p, ctx } = await open(browser, `data-stripes='[["#D60270",2],["#9B4F96",1],["#0038A8",2]]' data-opacity="40"`));
    const contract = await p.evaluate(() => {
      const c = document.querySelector('canvas.flag-wave-canvas');
      const d = c.getContext('2d').getImageData(4, Math.floor(c.height / 2), 1, 1).data;
      return { opacity: c.style.opacity, centre: Array.from(d.slice(0, 3)) };
    });
    ok(contract.opacity === '0.4', `the opacity control still sets the canvas opacity (${contract.opacity})`);
    ok(Math.abs(contract.centre[0] - 0x9B) < 30 && Math.abs(contract.centre[2] - 0x96) < 40, `weighted stripe pairs still lay out: the hoist's middle is the narrow purple band (${contract.centre})`);
    await ctx.close();
  } finally {
    await browser.close();
  }
  console.log(`PASS: SS-2067 flag cloth engine (${checks} checks).`);
})().catch((e) => { console.error('FAIL: ' + (e && e.message ? e.message : e)); process.exit(1); });
// ===== SNAPSMACK EOF =====
