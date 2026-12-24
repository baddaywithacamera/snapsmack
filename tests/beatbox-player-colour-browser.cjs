// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.21 Player Colour. Sean, 19 Dec 2026: "the orange controls on the player clash
// with the page", then "d) control that gives choice" (PM room 19166). Orange stays the
// default and changes nothing; Custom colour takes the owner's colour for the play button,
// the progress line, the middle level lights and the volume slider, and nothing outside the
// player. The page is the real BEATBOX layout rendered by PHP with the owner's settings,
// under the real stylesheet and the CSS the owner's options generate.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const css = read('skins/beatbox/style.css');
const manifest = JSON.parse(read('skins/beatbox/manifest.json'));
const ORIGIN = 'http://bb-colour.test';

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
$view = snapsmack_build_skin_view(['kind' => 'page', 'status' => 200, 'page_title' => 'P', 'item' => ['title' => 'P', 'content' => '<p>Words.</p>'], 'navigation' => [], 'items' => []], [
  'site_name' => 's', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
  'registered_assets' => [], 'owner_custom_code' => '', 'skin_slug' => 'beatbox', 'skin_canvas_width_option' => '',
  'search_dock' => ['enabled' => true],
  'crop_circles' => ['social' => [['url' => 'https://pixelfed.social/someone', 'label' => 'Pixelfed', 'icon' => 'pixelfed']],
    'icon_sprite_url' => '/assets/img/crop-circles.svg', 'icon_style' => 'outline', 'appearance' => []],
  'skin_presentation' => $presentation,
  'footer' => ['site_name' => 's', 'site_url' => '/', 'slots' => []],
]);
ob_start(); @snapsmack_render_strict_skin_template($root . '/skins/beatbox', 'layout.php', $view); echo (string)ob_get_clean();
`;
const render = (settings) => execFileSync('php', [], { input: PHP, encoding: 'utf8',
  env: { ...process.env, BB_ROOT: root, BB_OPTS: JSON.stringify({ settings }) } });

// WCAG contrast of two #rrggbb / rgb() colours.
const rgb = (c) => { const m = c.match(/[\d.]+/g).map(Number); return m.slice(0, 3); };
const lum = (c) => { const v = rgb(c).map((x) => { x /= 255; return x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4; }); return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]; };
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return Math.round((x + 0.05) / (y + 0.05) * 10) / 10; };
const hex = (h) => `rgb(${parseInt(h.slice(1, 3), 16)}, ${parseInt(h.slice(3, 5), 16)}, ${parseInt(h.slice(5, 7), 16)})`;

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };

  const sel = manifest.options.bb_player_colour || {}, pick = manifest.options.bb_player_custom || {};
  // 0.1.26 added Follow the background colour (PM room 20271, 20291), once the light engine
  // handed the wall's hue to the player; until then only Orange and Custom could be offered.
  check('Player Colour is a BEATBOX select, Orange by default, offering Orange, Custom colour and Follow the background colour',
    sel.type === 'select' && sel.section === 'BEATBOX' && sel.default === 'orange' && JSON.stringify(Object.keys(sel.options || {})) === '["orange","custom","follow"]', sel);
  check('Custom Player Colour is a colour picker that writes --bb-player-custom, today\'s orange by default',
    pick.type === 'color' && pick.default === '#e5a93c' && pick.selector === ':root' && pick.property === '--bb-player-custom', pick);
  check('its hint warns against a dark colour', /light colour/.test(pick.hint || '') && /dark colour/.test(pick.hint || ''), pick.hint);

  const plain = render({});
  check('with the default the player bar carries no colour marker', !/data-music-bar[^>]*data-bb-colour/.test(plain), '');
  check('with Orange chosen the markup is identical to the default', render({ bb_player_colour: 'orange' }) === plain, '');

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  let html = '';
  await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
  const p = await context.newPage();
  const look = async (settings) => {
    html = render(settings).replace('</head>', `<style>${css}</style></head>`);
    await p.goto(ORIGIN + '/');
    return p.evaluate(() => {
      const vu = document.querySelector('[data-music-bar] [data-bb="vu"]');
      const pip = document.createElement('i'); pip.dataset.level = 'mid'; vu.appendChild(pip);
      const cs = (s) => getComputedStyle(document.querySelector(s));
      return { play: cs('[data-music-bar] [data-bb="play"]').backgroundColor, prog: cs('[data-music-bar] [data-bb="progfill"]').backgroundColor,
        vu: getComputedStyle(pip).backgroundColor, vol: cs('[data-music-bar] [data-bb="vol"]').accentColor,
        glyph: cs('[data-music-bar] [data-bb="play"]').color, bar: cs('[data-music-bar]').backgroundColor,
        star: cs('.bb-star summary').color };
    });
  };
  const orange = hex('#e5a93c');
  const base = await look({});
  // BEATBOX 0.1.24 (owner order): the asterisk is no longer orange. It takes the Footer Link &
  // Asterisk Colour, grey #8b8b94 by default; the player keeps Player Colour.
  const grey = hex('#8b8b94');
  check('default: all four player parts are today\'s orange, and the asterisk is grey', ['play', 'prog', 'vu', 'vol'].every((k) => base[k] === orange) && base.star === grey, base);
  const red = await look({ bb_link_color: '#ff0000' });
  check('Footer Link & Asterisk Colour colours the asterisk and leaves the player orange', red.star === hex('#ff0000') && ['play', 'prog', 'vu', 'vol'].every((k) => red[k] === orange), red);
  const bar = 'rgb(18, 18, 20)';
  console.log(`  default: orange against the bar ${ratio(orange, bar)}:1, the play symbol on orange ${ratio(base.glyph, orange)}:1`);
  for (const c of ['#7fb4ff', '#9be29b', '#e58cc0', '#3355aa']) {
    const got = await look({ bb_player_colour: 'custom', bb_player_custom: c });
    check(`custom ${c}: the play button, progress line, level light and volume all take it; the asterisk stays grey`,
      ['play', 'prog', 'vu', 'vol'].every((k) => got[k] === hex(c)) && got.star === grey, got);
    console.log(`  ${c}: against the bar ${ratio(hex(c), bar)}:1, the play symbol on it ${ratio(got.glyph, hex(c))}:1`);
  }
  const kept = await look({ bb_player_custom: '#7fb4ff' });
  check('a saved custom colour does nothing while Player Colour is Orange', ['play', 'prog', 'vu', 'vol'].every((k) => kept[k] === orange), kept);
  check('a dark custom colour measures under 3:1, which is what the hint warns about', ratio(hex('#3355aa'), bar) < 3, ratio(hex('#3355aa'), bar));
  await browser.close();
  if (failures.length) { console.error(`\n${failures.length} FAILED`); process.exit(1); }
  console.log('\nbeatbox-player-colour-browser: all passed');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
