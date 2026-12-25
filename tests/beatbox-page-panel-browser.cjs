// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.24 PANEL (SS-2087). BEATBOX now has AURORA's readability panel instead of the
// 0.1.19-0.1.23 panel that sat behind the text of pages and posts only: ONE centred column,
// fixed, the full height of the window, behind the header, menu, grid and footer on every
// page, Panel Extend wider on each side. Its settings are AURORA's (PANEL section, Opacity
// 0-100 default 50, Extend 0-100 step 5 default 0) under BEATBOX's own keys, so an owner's
// saved values survive, and core applies them in PHP (--panel-bg / --panel-extend) as it
// does for AURORA. Full screen hides it with everything else. The page is the real BEATBOX
// layout rendered through core under the real stylesheet; the panel is read from its
// computed style and box.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const css = read('skins/beatbox/style.css');
const manifest = JSON.parse(read('skins/beatbox/manifest.json'));
const ORIGIN = 'http://bb-panel.test';

const PHP = `<?php
$root = getenv('BB_ROOT'); chdir($root);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/skin-presentation.php';
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
if (!defined('BASE_URL')) define('BASE_URL', '/');
$o = json_decode(getenv('BB_OPTS'), true);
$presentation = snapsmack_skin_presentation($o['settings'], 'beatbox');
$presentation['music']['count'] = 1;
$view = snapsmack_build_skin_view(['kind' => $o['kind'], 'status' => 200, 'page_title' => 'P', 'item' => ['title' => 'P', 'content' => snapsmack_trusted_html(str_repeat('<p>Words on the page.</p>', 30))], 'navigation' => [], 'items' => []], [
  'site_name' => 's', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
  'registered_assets' => [], 'owner_custom_code' => '', 'skin_slug' => 'beatbox', 'skin_canvas_width_option' => '',
  'search_dock' => ['enabled' => true],
  'skin_presentation' => $presentation,
  'footer' => ['site_name' => 's', 'site_url' => '/', 'slots' => [['kind' => 'copyright', 'year' => '2026', 'site_name' => 's']]],
]);
ob_start(); @snapsmack_render_strict_skin_template($root . '/skins/beatbox', 'layout.php', $view); echo (string)ob_get_clean();
`;
const render = (settings, kind) => execFileSync('php', [], { input: PHP, encoding: 'utf8',
  env: { ...process.env, BB_ROOT: root, BB_OPTS: JSON.stringify({ settings, kind }) } });

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };

  const o = manifest.options || {};
  const c = o.bb_panel_color || {}, p = o.bb_panel_opacity || {}, e = o.bb_panel_extend || {};
  const inPhp = (x) => !('selector' in x) && !('property' in x);
  check('Panel Colour is a PANEL colour, #141416 by default, applied by core',
    c.section === 'PANEL' && c.type === 'color' && c.default === '#141416' && inPhp(c), c);
  check('Panel Opacity is a PANEL range from 0 to 100 %, 50 by default, applied by core',
    p.section === 'PANEL' && p.type === 'range_numeric' && p.min === '0' && p.max === '100' && p.step === '5'
      && p.default === '50' && p.unit === '%' && inPhp(p), p);
  check('Panel Extend is a PANEL range from 0 to 100 px in steps of 5, 0 by default, applied by core',
    e.section === 'PANEL' && e.type === 'range_numeric' && e.min === '0' && e.max === '100' && e.step === '5'
      && e.default === '0' && e.unit === 'px' && inPhp(e), e);
  const au = JSON.parse(read('skins/aurora/manifest.json')).options;
  for (const k of ['opacity', 'extend']) {
    const a = au['au_panel_' + k], b = o['bb_panel_' + k];
    check(`Panel ${k} has AURORA's range and default`, a.min === b.min && a.max === b.max && a.step === b.step && a.default === b.default, [a, b]);
  }

  // The layout prints the panel once, outside the content column and after the photo wall,
  // so fullscreen can hide it without hiding the content column.
  const layout = read('skins/beatbox/layout.php');
  check('the layout prints one panel', layout.split('<div class="bb-panel" aria-hidden="true"></div>').length === 2, null);
  check('the panel comes after the photo wall and before the content column',
    layout.indexOf('data-music-bg') < layout.indexOf('class="bb-panel"') && layout.indexOf('class="bb-panel"') < layout.indexOf('class="bb-content-wrap'), null);
  check('the 0.1.19-0.1.23 text-only panel is gone from the stylesheet, so nothing is painted twice',
    !/--bb-panel-(color|opacity|extend)|var\(--bb-panel\)/.test(css), null);

  const browser = await chromium.launch({ headless: true });
  let html = '';
  const measure = (pg) => pg.evaluate(() => {
    const panel = document.querySelector('.bb-panel');
    const cs = getComputedStyle(panel), r = panel.getBoundingClientRect();
    const wrap = document.querySelector('.bb-content-wrap').getBoundingClientRect();
    // Stacking (elementsFromPoint skips pointer-events:none layers, so read it instead): the
    // wall and the panel share z 0 and the panel comes later in the page, so it paints over
    // the wall; the content column is z 1 above both.
    const wall = document.querySelector('[data-music-bg]');
    const wcs = getComputedStyle(document.querySelector('.bb-content-wrap'));
    const order = { overWall: !wall || (getComputedStyle(wall).zIndex === cs.zIndex && !!(wall.compareDocumentPosition(panel) & Node.DOCUMENT_POSITION_FOLLOWING)),
      underContent: wcs.position === 'relative' && Number(wcs.zIndex) > Number(cs.zIndex) };
    return { pos: cs.position, bg: cs.backgroundColor, display: cs.display, left: r.left, top: r.top, width: r.width, height: r.height,
      vh: innerHeight, wrapLeft: wrap.left, wrapWidth: wrap.width, ...order };
  });
  const near = (x, y) => Math.abs(x - y) <= 1;
  for (const [w, h] of [[1920, 1080], [1440, 900], [1024, 768]]) {
    const context = await browser.newContext({ viewport: { width: w, height: h } });
    await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
    const pg = await context.newPage();
    for (const kind of ['landing', 'page', 'blogroll', 'post']) {
      for (const [label, settings, rgba, reach] of [
        ['unset', {}, [20, 20, 22, 0.5], 0],
        ['Opacity 0', { bb_panel_opacity: '0' }, [0, 0, 0, 0], 0],
        ['red at 100, Extend 40', { bb_panel_color: '#ff0000', bb_panel_opacity: '100', bb_panel_extend: '40' }, [255, 0, 0, 1], 40],
        ['Extend 100', { bb_panel_extend: '100' }, [20, 20, 22, 0.5], 100],
      ]) {
        html = render(settings, kind).replace('</head>', `<style>${css}</style></head>`);
        await pg.goto(ORIGIN + '/');
        const g = await measure(pg);
        const bg = g.bg.match(/[\d.]+/g).map(Number);
        const colourOk = rgba[3] === 0 ? (bg.length === 4 && bg[3] === 0)
          : bg.slice(0, 3).every((v, i) => v === rgba[i]) && Math.abs((bg.length > 3 ? bg[3] : 1) - rgba[3]) < 0.011;
        check(`${w} ${kind} ${label}: the panel is the owner's colour at the owner's opacity`, colourOk, g.bg);
        check(`${w} ${kind} ${label}: fixed, from the top of the window to the bottom`, g.pos === 'fixed' && g.top === 0 && near(g.height, g.vh), g);
        check(`${w} ${kind} ${label}: the content column plus ${reach}px each side, centred on it`,
          near(g.width, g.wrapWidth + 2 * reach) && near(g.left, g.wrapLeft - reach), g);
        if (rgba[3] > 0) check(`${w} ${kind} ${label}: it lies over the photo wall and under the content column`,
          g.overWall && g.underContent, g);
      }
    }
    // 0.1.28 (Sean on gg, PM 20486): full screen KEEPS the panel, on every page
    // including the home grid, exactly as it is outside full screen.
    for (const kind of ['landing', 'page', 'post']) {
      html = render({}, kind).replace('</head>', `<style>${css}</style></head>`);
      await pg.goto(ORIGIN + '/');
      const normal = await measure(pg);
      await pg.goto(ORIGIN + '/#bb-clean');
      const clean = await measure(pg);
      check(`${w} ${kind} full screen: the panel stays, with the same box and background, over the wall and under the content`,
        clean.display !== 'none' && clean.bg === normal.bg && near(clean.width, normal.width) && near(clean.left, normal.left)
          && clean.top === 0 && near(clean.height, clean.vh) && clean.overWall && clean.underContent, { normal, clean });
    }
    await context.close();
  }
  await browser.close();
  if (failures.length) { console.error(`\n${failures.length} FAILED`); process.exit(1); }
  console.log('\nBEATBOX panel: PASS');
})().catch((err) => { console.error(err); process.exit(1); });
// ===== SNAPSMACK EOF =====
