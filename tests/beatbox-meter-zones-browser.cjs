// SNAPSMACK_EOF_HEADER
// BEATBOX's border meter has fixed zones along each side, as Sean ruled: green to 45%, yellow to
// 75%, red to the end. A quiet beat lights only green, and red shows only when the level reaches it.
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
  let got = await at(100, [0.2, 0.44, 0.46, 0.74, 0.76, 0.98]);
  check('full: green to 45%, yellow to 75%, red to the end', near(got[0], green) && near(got[1], green) && near(got[2], yellow) && near(got[3], yellow) && near(got[4], red) && near(got[5], red), got);
  got = await at(40, [0.2, 0.38, 0.5, 0.9]);
  check('a quiet beat (40%) is all green, and the rest stays grey', near(got[0], green) && near(got[1], green) && near(got[2], grey) && near(got[3], grey), got);
  got = await at(60, [0.2, 0.5, 0.58, 0.7]);
  check('60%: green, then yellow, no red', near(got[0], green) && near(got[1], yellow) && near(got[2], yellow) && near(got[3], grey), got);
  got = await at(0, [0.1, 0.5, 0.9]);
  check('silence: no colour', got.every((c) => near(c, grey)), got);
  const engine = fs.readFileSync(path.join(__dirname, '../assets/js/ss-engine-music-lights.js'), 'utf8');
  check('the peak marker uses the same zones', /var ZONES = \[0\.45, 0\.75\]/.test(engine) && /palette\[at < ZONES\[0\] \? 0 : at < ZONES\[1\] \? 1 : 2\]/.test(engine), '');
  await browser.close();
  if (failures.length) { console.error(`FAILED: ${failures.length}`); process.exit(1); }
  console.log('PASS: the border meter has fixed zones.');
})();
// ===== SNAPSMACK EOF =====
