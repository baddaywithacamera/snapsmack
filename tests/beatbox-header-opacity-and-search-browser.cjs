// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.19 (PM room 18852, Sean 18 Dec 2026) gave the dark band behind the name and the
// menu a Header Opacity. BEATBOX 0.1.24 (SS-2087) takes AURORA's header and menu: no band behind
// the name, and the same key (bb_header_opacity, so a saved value survives) now sets the MENU
// bar's opacity on Home once it sticks (AURORA's Navbar Opacity, 0-100, 50 by default), applied
// by core in PHP; other pages use Navbar Opacity - Other Pages. The shared search magnifier is
// printed the way THE GRID prints it and rides above the player bar.
// Read from the computed styles and boxes the real stylesheets produce, not from their text.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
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
  check('Menu Opacity (Home) keeps the key bb_header_opacity: a NAV range from 0 to 100, 50 by default, applied by core',
    opt.section === 'NAV' && opt.label === 'Menu Opacity (Home)' && opt.type === 'range_numeric' && opt.min === '0' && opt.max === '100'
      && opt.default === '50' && opt.unit === '%' && !('selector' in opt) && !('property' in opt), opt);
  check('its hint promises no floor', !/stops at|60/.test(opt.hint || '') && /0 = transparent/.test(opt.hint || ''), opt.hint);

  // The <style> blocks core prints for these saved settings.
  const emitted = (settings) => execFileSync('php', ['-r',
    'require $argv[1]; echo (string)(snapsmack_skin_presentation(json_decode($argv[2], true), "beatbox")["style"] ?? "");',
    path.join(root, 'core/skin-presentation.php'), JSON.stringify(settings)], { encoding: 'utf8' });
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 });
  const band = (settings, kind) => page.setContent(`<!doctype html><style>${css}</style>${emitted(settings)}
    <body class="beatbox-v2"><div class="bb-content-wrap"><section class="bb-profile">name</section>
    <nav class="bb-sticky-nav profile-hidden"><div class="bb-sticky-nav-inner"></div></nav>
    <main id="scroll-stage" data-inline-content="${kind}"></main></div></body>`)
    .then(() => page.evaluate(() => ['.bb-profile', '.bb-sticky-nav'].map((s) => getComputedStyle(document.querySelector(s)).backgroundColor)));
  const rgba = (c) => { const m = c.match(/[\d.]+/g).map(Number); return { rgb: m.slice(0, 3), a: m.length > 3 ? m[3] : 1 }; };
  const menuIs = (c, a) => { const x = rgba(c); return Math.abs(x.a - a) < 0.011 && (a === 0 || x.rgb.every((v, i) => Math.abs(v - [20, 20, 22][i]) <= 1)); };

  let got = await band({}, 'home');
  check('no band behind the name', rgba(got[0]).a === 0, got);
  check('unset, the stuck menu on Home is #141416 at 50%', menuIs(got[1], 0.5), got);
  got = await band({ bb_header_opacity: '88' }, 'home');
  check('a saved 88 (the old Header Opacity default) still reaches the menu, at 88%', menuIs(got[1], 0.88), got);
  got = await band({ bb_header_opacity: '100' }, 'home');
  check('at 100% the stuck menu is solid', menuIs(got[1], 1), got);
  got = await band({ bb_header_opacity: '0' }, 'home');
  check('at 0% the stuck menu is transparent', menuIs(got[1], 0), got);
  got = await band({ bb_header_opacity: '0', bb_navbar_opacity_inner: '70' }, 'info');
  check('on another page the menu takes Navbar Opacity - Other Pages instead', menuIs(got[1], 0.7), got);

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
