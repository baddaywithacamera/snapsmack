// SNAPSMACK_EOF_HEADER
// BEATBOX's border meter, as Sean ruled: fixed colours along each side that blend, green turning
// yellow around 45%, yellow turning red around 75%, with smooth ends. A quiet beat lights only green.
// Read from the pixels the real stylesheet draws, not from the stylesheet's text.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');
const css = fs.readFileSync(path.join(__dirname, '../skins/beatbox/style.css'), 'utf8');

(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 600, height: 600 }, deviceScaleFactor: 1 });
  await page.setContent(`<!doctype html><style>${css}</style><style>body{margin:0;background:#000}</style>
    <div id="browse-grid"><div class="bb-tile" style="position:absolute;left:50px;top:50px;width:500px;height:500px;--bb-thick:6px"></div></div>`);
  const reader = await browser.newPage();
  const colour = (hex) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
  const want = await page.evaluate(() => ['--bb-meter-low', '--bb-meter-mid', '--bb-meter-high']
    .map((n) => getComputedStyle(document.querySelector('.bb-tile')).getPropertyValue(n).trim()));
  const [green, yellow, red] = want.map(colour);
  const grey = [0x6a, 0x6d, 0x75];
  const at = async (len, parts) => {
    await page.evaluate((len) => document.querySelector('.bb-tile').style.setProperty('--bb-bdr-len', len + '%'), len);
    const shot = await page.screenshot({ clip: { x: 50, y: 52, width: 500, height: 1 } });
    // A second page decodes the picture, so no image library is needed.
    return reader.evaluate(async ({ data, parts }) => {
      const img = new Image();
      img.src = 'data:image/png;base64,' + data;
      await img.decode();
      const c = document.createElement('canvas');
      c.width = img.width; c.height = img.height;
      const g = c.getContext('2d');
      g.drawImage(img, 0, 0);
      return parts.map((f) => Array.from(g.getImageData(Math.floor(img.width * f), 0, 1, 1).data.slice(0, 3)));
    }, { data: shot.toString('base64'), parts });
  };
  const near = (a, b) => a.every((v, i) => Math.abs(v - b[i]) <= 6);
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };
  const between = (c, a, b) => c.every((v, i) => v >= Math.min(a[i], b[i]) - 6 && v <= Math.max(a[i], b[i]) + 6) && !near(c, a) && !near(c, b);
  let got = await at(100, [0.2, 0.45, 0.6, 0.75, 0.9, 0.99, 0.01]);
  check('full: green, blending to yellow around 45%, yellow, blending to red around 75%, red',
    near(got[0], green) && between(got[1], green, yellow) && near(got[2], yellow) && between(got[3], yellow, red) && near(got[4], red), got);
  check('the ends are smooth: it fades in from grey at the start and back to grey at the end',
    between(got[6], grey, green) && between(got[5], red, grey), got);
  got = await at(40, [0.2, 0.3, 0.5, 0.9]);
  check('a quiet beat (40%) is all green, and the rest stays grey', near(got[0], green) && near(got[1], green) && near(got[2], grey) && near(got[3], grey), got);
  got = await at(60, [0.2, 0.45, 0.7]);
  check('60%: green, then turning yellow, no red', near(got[0], green) && between(got[1], green, yellow) && near(got[2], grey), got);
  got = await at(0, [0.01, 0.1, 0.5, 0.9]);
  check('silence: no colour anywhere', got.every((c) => near(c, grey)), got);
  // The three colours, where each is pure, must be told apart. Yellow and red: 3 to 1 in
  // brightness. Green and yellow: Sean ruled a hot green (PM room 18906, 18 Dec 2026: "let's
  // make the green hotter. hot. HAWT."), which is as bright as the yellow, so those two are told
  // apart by colour: at least 60 degrees apart on the colour wheel.
  const lum = (c) => { const v = c.map((x) => { x /= 255; return x <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4; }); return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]; };
  const ratio = (a, b) => (Math.max(lum(a), lum(b)) + 0.05) / (Math.min(lum(a), lum(b)) + 0.05);
  const hue = (c) => { const [r, g, b] = c.map((x) => x / 255), mx = Math.max(r, g, b), mn = Math.min(r, g, b), d = mx - mn;
    if (!d) return 0; const h = mx === r ? ((g - b) / d) % 6 : mx === g ? (b - r) / d + 2 : (r - g) / d + 4; return (h * 60 + 360) % 360; };
  const hueGap = Math.abs(hue(green) - hue(yellow));
  check('green is the hot green, #00ff41', want[0] === '#00ff41', want);
  check('green and yellow are at least 60 degrees apart in colour (' + Math.round(hueGap) + ')', hueGap >= 60, want);
  check('yellow and red are at least 3 to 1 apart in brightness (' + ratio(yellow, red).toFixed(2) + ')', ratio(yellow, red) >= 3, want);
  const engine = fs.readFileSync(path.join(__dirname, '../assets/js/ss-engine-music-lights.js'), 'utf8');
  check('the peak marker uses the same blend', /var BLENDS = \[\[0\.35, 0\.55\], \[0\.65, 0\.85\]\]/.test(engine) && /BLENDS\[1\]\[0\]\) \/ \(BLENDS\[1\]\[1\] - BLENDS\[1\]\[0\]\)/.test(engine), '');
  await browser.close();
  if (failures.length) { console.error(`FAILED: ${failures.length}`); process.exit(1); }
  console.log('PASS: the border meter blends, as ruled.');
})();
// ===== SNAPSMACK EOF =====
