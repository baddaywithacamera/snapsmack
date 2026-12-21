// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.21 footer. Sean, 19 Dec 2026: "the footer is damn fugly. yes?" Codex measured
// it (room 19171): under a page the footer was 1120px against the text's 850, its text 111px
// further left, with a thin rule and up to 351px of bare wall between the two panels. Under a
// page or a post it is now the same panel as the text: the same width and left edge, its text
// on the text's edge, no rule, straight under the text with the two panels meeting in one line
// (no strip of wall, no doubled colour at a part-see-through opacity), at every Panel Extend. The page is the real BEATBOX layout rendered by PHP
// under the real stylesheet.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const css = read('skins/beatbox/style.css');
const ORIGIN = 'http://bb-footer.test';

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
$presentation['music']['count'] = 1;            // an owner with songs: the player shows
$view = snapsmack_build_skin_view(['kind' => $o['kind'], 'status' => 200, 'page_title' => 'P', 'item' => ['title' => 'P', 'content' => snapsmack_trusted_html(str_repeat('<p>Words on the page.</p>', $o['kind'] === 'page' ? 4 : 30))], 'rendered_content' => snapsmack_trusted_html(str_repeat('<p>Words on the page.</p>', 4)), 'navigation' => [], 'items' => []], [
  'site_name' => 's', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
  'registered_assets' => [], 'owner_custom_code' => '', 'skin_slug' => 'beatbox', 'skin_canvas_width_option' => '',
  'search_dock' => ['enabled' => true],
  'crop_circles' => ['social' => [['url' => 'https://pixelfed.social/someone', 'label' => 'Pixelfed', 'icon' => 'pixelfed']],
    'icon_sprite_url' => '/assets/img/crop-circles.svg', 'icon_style' => 'outline', 'appearance' => []],
  'skin_presentation' => $presentation,
  'footer' => ['site_name' => 's', 'site_url' => '/', 'slots' => [['kind' => 'copyright', 'year' => '2026', 'site_name' => 's']]],
]);
ob_start(); @snapsmack_render_strict_skin_template($root . '/skins/beatbox', 'layout.php', $view); echo (string)ob_get_clean();
`;
const render = (settings, kind = 'page') => execFileSync('php', [], { input: PHP, encoding: 'utf8',
  env: { ...process.env, BB_ROOT: root, BB_OPTS: JSON.stringify({ settings, kind }) } });

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };
  const browser = await chromium.launch({ headless: true });
  let html = '';
  const measure = (p) => p.evaluate(() => {
    const art = document.querySelector('#scroll-stage > .bb-page, #scroll-stage > .single-post');
    const f = document.querySelector('#system-footer');
    const text = (el) => { const wk = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, { acceptNode: (n) => n.textContent.trim() ? 1 : 2 }); const n = wk.nextNode(); const r = document.createRange(); r.selectNodeContents(n); return r.getBoundingClientRect().left; };
    const a = art.getBoundingClientRect(), b = f.getBoundingClientRect();
    return { aL: a.left, aW: a.width, aText: text(art), fL: b.left, fW: b.width, fText: text(f), gap: b.top - a.bottom,
      scrollX: document.documentElement.scrollWidth - innerWidth, rule: getComputedStyle(f).borderTopWidth, below: document.documentElement.scrollHeight - (b.bottom + scrollY) };
  });
  for (const [w, h] of [[1920, 1080], [1440, 900], [1024, 768], [820, 900], [390, 844]]) {
    const context = await browser.newContext({ viewport: { width: w, height: h } });
    await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
    const p = await context.newPage();
    for (const extend of ['0', '24', '60']) {
      html = render({ bb_panel_opacity: '100', bb_panel_extend: extend }).replace('</head>', `<style>${css}</style><style>:root{--bb-panel-opacity:100%;--bb-panel-extend:${extend}px}</style></head>`);
      await p.goto(ORIGIN + '/');
      const g = await measure(p);
      const near = (x, y) => Math.abs(x - y) <= 1;
      check(`${w} extend ${extend}: under a page the footer has the text panel's width and left edge`, near(g.fL, g.aL) && near(g.fW, g.aW), g);
      check(`${w} extend ${extend}: text keeps a 24px gutter without horizontal overflow`, g.aText >= 23 && g.scrollX === 0, g);
      check(`${w} extend ${extend}: the footer text starts on the page text's edge`, near(g.fText, g.aText), g);
      check(`${w} extend ${extend}: no rule across it, and it sits straight under the text`, g.rule === '0px' && near(g.gap, 0), g);
      check(`${w} extend ${extend}: the page still ends at least a player bar's height below the footer`, g.below >= 60, g);
    }
    // Over a plain white page with the panel half see-through, the colour just above the
    // join, on it and just below must be the panel's one colour: no doubled band, no gap.
    for (const extend of ['0', '24', '60']) {
      html = render({}).replace('</head>', `<style>${css}</style><style>:root{--bb-panel-opacity:50%;--bb-panel-extend:${extend}px} body{background:#fff !important} [data-music-bg]{display:none !important}</style></head>`);
      await p.goto(ORIGIN + '/');
      const at = await p.evaluate(() => { const a = document.querySelector('#scroll-stage > .bb-page').getBoundingClientRect(); window.scrollTo(0, a.bottom + scrollY - innerHeight / 2);
        const b = document.querySelector('#scroll-stage > .bb-page').getBoundingClientRect(); return { x: Math.round(b.left + 4), y: Math.round(b.bottom) }; });
      const shot = await p.screenshot({ clip: { x: at.x, y: at.y - 6, width: 1, height: 13 } });
      const px = await p.evaluate(async (b64) => { const img = new Image(); img.src = 'data:image/png;base64,' + b64; await img.decode();
        const c = document.createElement('canvas'); c.width = 1; c.height = 13; const x = c.getContext('2d'); x.drawImage(img, 0, 0);
        return [...Array(13).keys()].map((i) => [...x.getImageData(0, i, 1, 1).data.slice(0, 3)].join(',')); }, shot.toString('base64'));
      check(`${w} extend ${extend}: across the join the panel is one colour, with no doubled band and no gap`, px.every((c) => c === px[0]) && px[0] !== '255,255,255', px);
    }
    await context.close();
  }
  // The home grid already lines up; its footer keeps the full width.
  const context = await browser.newContext({ viewport: { width: 1920, height: 1080 } });
  html = render({}, 'landing').replace('</head>', `<style>${css}</style></head>`);
  await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
  const p = await context.newPage();
  await p.goto(ORIGIN + '/');
  const grid = await p.evaluate(() => { const f = document.querySelector('#system-footer').getBoundingClientRect(); const s = document.querySelector('#scroll-stage').getBoundingClientRect();
    return { f: [f.left, f.width], s: [s.left, s.width], rule: getComputedStyle(document.querySelector('#system-footer')).borderTopWidth, page: !!document.querySelector('#scroll-stage > .bb-page, #scroll-stage > .single-post') }; });
  check('on the home grid the footer keeps the stage\'s full width and its rule', !grid.page && grid.f[0] === grid.s[0] && grid.f[1] === grid.s[1] && grid.rule === '1px', grid);
  await browser.close();
  if (failures.length) { console.error(`\n${failures.length} FAILED`); process.exit(1); }
  console.log('\nbeatbox-footer-panel-browser: all passed');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
