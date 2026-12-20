// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.19 (PM room 18852, Sean 18 Dec 2026): the dark band behind the name and the menu
// takes the owner's Header Opacity (0-100%, 88% when unset, which is the 0.1.18 band), and the
// shared search magnifier is printed the way THE GRID prints it and rides above the player bar.
// Read from the computed styles and boxes the real stylesheets produce, not from their text.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const css = fs.readFileSync(path.join(root, 'skins/beatbox/style.css'), 'utf8');
const searchCss = fs.readFileSync(path.join(root, 'assets/css/ss-engine-gram-search.css'), 'utf8');
const layout = fs.readFileSync(path.join(root, 'skins/beatbox/layout.php'), 'utf8');
const grid = fs.readFileSync(path.join(root, 'skins/the-grid/layout.php'), 'utf8');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'skins/beatbox/manifest.json'), 'utf8'));

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };

  // The dock line is THE GRID's, unchanged, and BEATBOX prints it once, before its footer.
  const dockCall = "snap_render_component('gram-search-dock', ['dock' => $view['site']['search_dock'] ?? []])";
  check('THE GRID still prints the search dock this way', grid.includes(dockCall), null);
  const at = layout.indexOf(dockCall);
  check('BEATBOX prints the same search dock call exactly once', at > -1 && layout.indexOf(dockCall, at + 1) === -1, at);
  check('BEATBOX prints it before its footer', at > -1 && at < layout.indexOf('<footer id="system-footer"'), at);

  const opt = (manifest.options || {}).bb_header_opacity || {};
  // Sean, 19 Dec 2026: "don't put a floor in the opacity, should be user configurable."
  check('Header Opacity is a PROFILE HEADER range from 0 to 100, 88 by default',
    opt.section === 'PROFILE HEADER' && opt.type === 'range_numeric' && opt.min === '0' && opt.max === '100'
      && opt.default === '88' && opt.unit === '%' && opt.selector === ':root' && opt.property === '--bb-header-opacity', opt);
  check('its hint no longer promises a floor', !/stops at|60/.test(opt.hint || '') && /0 leaves no band/.test(opt.hint || ''), opt.hint);

  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 });
  const band = (opacity) => page.setContent(`<!doctype html><style>${css}</style>
    ${opacity === null ? '' : `<style>:root{--bb-header-opacity:${opacity}}</style>`}
    <body class="beatbox-v2"><section class="bb-profile">name</section>
    <nav class="bb-sticky-nav"><div class="bb-sticky-nav-inner"></div></nav></body>`)
    .then(() => page.evaluate(() => ['.bb-profile', '.bb-sticky-nav'].map((s) => getComputedStyle(document.querySelector(s)).backgroundColor)));
  // color-mix() computes to color(srgb r g b / a) with 0-1 channels; rgba() to 0-255 channels.
  const alpha = (c) => {
    const unit = /^color\(srgb/.test(c);
    const m = c.replace(/^color\(srgb/, '').match(/[\d.]+/g).map(Number);
    return { rgb: m.slice(0, 3).map((v) => unit ? Math.round(v * 255) : v), a: m.length > 3 ? m[3] : 1 };
  };
  const sameBand = (got, a) => got.every((c) => { const x = alpha(c); return Math.abs(x.a - a) < 0.011 && x.rgb.every((v, i) => Math.abs(v - [20, 20, 22][i]) <= 1); });

  let got = await band(null);
  check('unset, both bands are the 0.1.18 colour at 88%', sameBand(got, 0.88), got);
  got = await band('60%');
  check('at 60% both bands are 60% solid', sameBand(got, 0.6), got);
  got = await band('100%');
  check('at 100% both bands are solid', sameBand(got, 1), got);

  // The magnifier: where it sits with and without the player bar.
  const dock = `<div class="gram-search-dock" data-gram-search-dock style="--gsd-disc-bg:rgba(255,255,255,1.00);--gsd-glass-color:#262626">
    <form class="gsd-form" method="GET" action="/" role="search"><button type="button" class="gsd-toggle" aria-label="Search" aria-expanded="false"></button>
    <input type="search" name="q" class="gsd-input" tabindex="-1"></form></div>`;
  const place = (barHidden) => page.setContent(`<!doctype html><style>${css}</style><style>${searchCss}</style>
    <body class="beatbox-v2">${dock}<aside data-music-bar${barHidden ? ' hidden' : ''}><button type="button" data-bb="lights">Lights off</button></aside></body>`)
    .then(() => page.evaluate(() => {
      const d = document.querySelector('.gram-search-dock').getBoundingClientRect();
      const b = document.querySelector('[data-music-bar]').getBoundingClientRect();
      return { dockBottom: d.bottom, dockLeft: d.left, barTop: b.top, barHeight: b.height, vh: innerHeight };
    }));
  got = await place(false);
  check('with the player showing, the magnifier sits wholly above the bar', got.barHeight > 0 && got.dockBottom <= got.barTop, got);
  check('and 18px above it, on the left as on the other GRAMOFSMACK skins', Math.abs(got.barTop - got.dockBottom - 18) <= 1 && Math.abs(got.dockLeft - 18) <= 1, got);
  got = await place(true);
  check('with no songs there is no bar and the magnifier keeps its usual place', got.barHeight === 0 && Math.abs(got.vh - got.dockBottom - 18) <= 1, got);

  await browser.close();
  if (failures.length) { console.log(`FAIL ${failures.length}`); process.exit(1); }
  console.log('PASS: BEATBOX header opacity and search dock');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
