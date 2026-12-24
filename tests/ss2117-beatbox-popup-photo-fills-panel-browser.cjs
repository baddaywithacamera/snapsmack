// SNAPSMACK_EOF_HEADER
// SS-2117: the BEATBOX pop-up photograph fills its panel, inside the meter ring.
//
// BEATBOX 0.1.24 brought AURORA's ".bb-single-img { max-height: 80vh }". The
// pop-up's image panel is taller than 80vh on most windows (it is sized by
// min(100vh - 100px, 900px, 92vw - 335px)), so a square photograph stopped
// short of the panel and object-fit left black all round it, inside the LED
// meter ring: 42px each side at 1440x945. 0.1.18 had no such rule.
//
// Runs the REAL skins/beatbox/style.css in Chromium on the pop-up markup the
// CMS serves for ?modal=1 (single photograph and multi-photo carousel), at
// 1920x1080, 1440x945 and 1024x768, and measures where the picture is drawn.
// A control re-adds the 0.1.24 rule and must show the gap, so the measurement
// is proven able to see the fault.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const root = path.resolve(__dirname, '..');
const CSS = fs.readFileSync(path.join(root, 'skins', 'beatbox', 'style.css'), 'utf8');

let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

// A photograph of a stated size, so the drawn size is exact and offline.
const photo = (w, h) => 'data:image/svg+xml,' + encodeURIComponent(
  `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}"><rect width="100%" height="100%" fill="#c0f"/></svg>`);

// The same element structure as the ?modal=1 fragment inside layout.php's overlay.
const single = (w, h) => `<article class="bb-post-ig"><div class="bb-post-ig-image"><img class="bb-single-img" src="${photo(w, h)}" alt=""></div><div class="bb-post-ig-info"><div class="bb-post-ig-header"></div><div class="bb-post-ig-body"></div></div></article>`;
const multi = (w, h) => `<article class="bb-post-ig"><div class="bb-post-ig-image"><div class="bb-carousel-wrap"><div id="bb-carousel" class="ss-slider" data-slider-mode="carousel"><div class="slider-track"><div class="slider-slide"><img src="${photo(w, h)}" alt=""></div></div></div></div></div><div class="bb-post-ig-info"><div class="bb-post-ig-header"></div><div class="bb-post-ig-body"></div></div></article>`;
const page = (css, article) => `<!doctype html><html><head><style>${css}</style></head><body class="beatbox-v2">
<div id="bb-modal-overlay" class="bb-modal-overlay" data-music-ring><div class="bb-modal-backdrop"></div><div id="bb-modal-frame" class="bb-modal-frame">${article}</div></div></body></html>`;

async function measure(p, html) {
  await p.setContent(html);
  await p.waitForFunction(() => [...document.images].every((i) => i.complete && i.naturalWidth > 0));
  return p.evaluate(() => {
    const panel = document.querySelector('.bb-modal-frame .bb-post-ig-image');
    const img = panel.querySelector('img');
    const P = panel.getBoundingClientRect();
    const pad = parseFloat(getComputedStyle(panel).paddingLeft);
    const I = img.getBoundingClientRect();
    const s = Math.min(I.width / img.naturalWidth, I.height / img.naturalHeight);
    const dw = img.naturalWidth * s; const dh = img.naturalHeight * s;
    return { innerW: P.width - 2 * pad, innerH: P.height - 2 * pad, drawnW: dw, drawnH: dh };
  });
}
const near = (a, b) => Math.abs(a - b) <= 1;

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    for (const [w, h] of [[1920, 1080], [1440, 945], [1024, 768]]) {
      const p = await browser.newPage({ viewport: { width: w, height: h } });
      const vp = `${w}x${h}`;

      const sq = await measure(p, page(CSS, single(1600, 1600)));
      ok(sq.innerH > 0 && near(sq.drawnW, sq.innerW) && near(sq.drawnH, sq.innerH),
        `${vp}: a square photograph fills the pop-up panel (${Math.round(sq.drawnW)}x${Math.round(sq.drawnH)} in ${Math.round(sq.innerW)}x${Math.round(sq.innerH)})`);

      const tall = await measure(p, page(CSS, single(1067, 1600)));
      ok(near(tall.drawnH, tall.innerH),
        `${vp}: a portrait photograph runs the full height of the panel (${Math.round(tall.drawnH)} of ${Math.round(tall.innerH)})`);

      const wide = await measure(p, page(CSS, multi(1800, 1013)));
      ok(near(wide.drawnW, wide.innerW),
        `${vp}: a landscape slide in a multi-photo pop-up runs the full width of the panel (${Math.round(wide.drawnW)} of ${Math.round(wide.innerW)})`);

      const sqMulti = await measure(p, page(CSS, multi(1600, 1600)));
      ok(near(sqMulti.drawnW, sqMulti.innerW) && near(sqMulti.drawnH, sqMulti.innerH),
        `${vp}: a square slide in a multi-photo pop-up fills the panel`);
      await p.close();
    }

    // Control: the 0.1.24 rule put back. The measurement must see the gap.
    const p = await browser.newPage({ viewport: { width: 1440, height: 945 } });
    const old = await measure(p, page(CSS + '\n.bb-single-img { width: 100%; max-height: 80vh; object-fit: contain; display: block; }', single(1600, 1600)));
    const gap = Math.round((old.innerH - old.drawnH) / 2);
    ok(gap >= 40, `control: with 0.1.24's max-height: 80vh back, the square photograph sits ${gap}px inside the panel, as on the owner's site`);
    await p.close();
  } finally {
    await browser.close();
  }
  console.log(`PASS: SS-2117 BEATBOX pop-up photograph fills its panel (${checks} checks).`);
})().catch((e) => { console.error('FAIL: ' + (e && e.message ? e.message : e)); process.exit(1); });
// ===== SNAPSMACK EOF =====
