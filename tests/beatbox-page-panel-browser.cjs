// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.19 PAGE PANEL (PM room 18878/18882, Sean 18 Dec 2026: "need a background behind
// here i can set transparency of. can borrow from AURORA."). A panel behind the text of posts,
// pages, the blogroll, search and the footer, with the owner's colour, opacity and reach.
// Opacity 0 when unset, so nothing changes until the owner moves it; the reach never moves
// the layout. Where the panel is drawn by a layer behind the box (a page or post and the
// footer under it, joined in 0.1.21), the colour and reach are read from that layer. The owner's values go through the real core emitter
// (snapsmack_declared_skin_style), then the real stylesheet, then the computed style.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const css = fs.readFileSync(path.join(root, 'skins/beatbox/style.css'), 'utf8');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'skins/beatbox/manifest.json'), 'utf8'));

// The <style> block core prints for these saved option values.
const emitted = (options) => execFileSync('php', ['-r',
  'require $argv[1]; echo snapsmack_declared_skin_style("beatbox", json_decode($argv[2], true));',
  path.join(root, 'core/skin-presentation.php'), JSON.stringify(options)], { encoding: 'utf8' });

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };

  const o = manifest.options || {};
  const c = o.bb_panel_color || {}, p = o.bb_panel_opacity || {}, e = o.bb_panel_extend || {};
  check('Panel Colour is a PAGE PANEL colour, #141416 by default',
    c.section === 'PAGE PANEL' && c.type === 'color' && c.default === '#141416' && c.selector === ':root' && c.property === '--bb-panel-color', c);
  check('Panel Opacity is a PAGE PANEL range from 0 to 100 %, 0 by default (no floor)',
    p.section === 'PAGE PANEL' && p.type === 'range_numeric' && p.min === '0' && p.max === '100' && p.default === '0'
      && p.unit === '%' && p.selector === ':root' && p.property === '--bb-panel-opacity', p);
  check('Panel Extend is a PAGE PANEL range from 0 to 60 px, 24 by default',
    e.section === 'PAGE PANEL' && e.type === 'range_numeric' && e.min === '0' && e.max === '60' && e.default === '24'
      && e.unit === 'px' && e.selector === ':root' && e.property === '--bb-panel-extend', e);

  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 });
  const targets = ['.single-post', '.bb-page', '#system-footer'];
  const render = (options) => page.setContent(`<!doctype html><style>${css}</style>${options ? emitted(options) : ''}
    <body class="beatbox-v2"><main id="scroll-stage">
      <article class="single-post h-entry"><h1>Post</h1><p>Words on the wall.</p></article>
      <section class="bb-page"><h1>Blogroll</h1><p>Links.</p></section>
    </main><footer id="system-footer">Footer</footer></body>`)
    .then(() => page.evaluate((sel) => sel.map((s) => {
      const el = document.querySelector(s), cs = getComputedStyle(el), r = el.getBoundingClientRect();
      const layer = getComputedStyle(el, '::before');
      if (layer.content !== 'none' && layer.position === 'absolute' && cs.boxShadow === 'none') {
        return { bg: layer.backgroundColor, reach: -parseFloat(layer.left), via: 'layer', box: [r.x, r.y, r.width, r.height] };
      }
      const lengths = (cs.boxShadow.replace(/(rgba?|color)\([^)]*\)/g, '').match(/-?[\d.]+px/g) || []).map(parseFloat);
      return { bg: cs.backgroundColor, reach: lengths.length === 4 ? lengths[3] : null, via: 'shadow', box: [r.x, r.y, r.width, r.height] };
    }), targets));
  // color-mix() computes to color(srgb r g b / a) with 0-1 channels; rgba() to 0-255 channels.
  const colour = (s) => {
    const unit = /^color\(srgb/.test(s);
    const m = s.replace(/^color\(srgb/, '').match(/[\d.]+/g).map(Number);
    return { rgb: m.slice(0, 3).map((v) => unit ? Math.round(v * 255) : v), a: m.length > 3 ? m[3] : 1 };
  };
  const panelIs = (got, rgb, a) => got.every((x) => {
    const k = colour(x.bg);
    return Math.abs(k.a - a) < 0.011 && (a === 0 || k.rgb.every((v, i) => Math.abs(v - rgb[i]) <= 1));
  });
  // The reach: a shadow's spread (its fourth length), or how far the layer behind reaches out.
  const spreadIs = (got, px) => got.every((x) => x.reach === px);
  const DARK = [20, 20, 22];

  const unset = await render(null);
  check('unset, every panel is fully transparent (the 0.1.18 look)', panelIs(unset, DARK, 0), unset);
  const atDefaults = await render({ bb_panel_color: '#141416', bb_panel_opacity: '0', bb_panel_extend: '24' });
  check('saved at the defaults, every panel is still fully transparent', panelIs(atDefaults, DARK, 0), atDefaults);
  const half = await render({ bb_panel_opacity: '50' });
  check('at 50% the post, page and footer panels are #141416 at half', panelIs(half, DARK, 0.5), half);
  const solid = await render({ bb_panel_opacity: '100' });
  check('at 100% the panels are solid #141416', panelIs(solid, DARK, 1), solid);
  const red = await render({ bb_panel_color: '#ff0000', bb_panel_opacity: '100' });
  check('the owner colour is used', panelIs(red, [255, 0, 0], 1), red);
  check('the reach is 24px when unset', spreadIs(solid, 24), solid.map((x) => [x.via, x.reach]));
  const wide = await render({ bb_panel_opacity: '100', bb_panel_extend: '60' });
  check('the reach follows the Extend setting (60px)', spreadIs(wide, 60), wide.map((x) => [x.via, x.reach]));
  const flush = await render({ bb_panel_opacity: '100', bb_panel_extend: '0' });
  check('the reach follows the Extend setting (0px)', spreadIs(flush, 0), flush.map((x) => [x.via, x.reach]));
  const boxes = (got) => JSON.stringify(got.map((x) => x.box));
  check('no setting moves or resizes any box',
    [atDefaults, half, solid, red, wide, flush].every((g) => boxes(g) === boxes(unset)), [unset, wide].map(boxes));

  await browser.close();
  if (failures.length) { console.error(`\n${failures.length} FAILED`); process.exit(1); }
  console.log('\nBEATBOX page panel: PASS');
})().catch((err) => { console.error(err); process.exit(1); });
// ===== SNAPSMACK EOF =====
