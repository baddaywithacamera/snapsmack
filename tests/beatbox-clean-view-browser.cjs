// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.21 clean view. Sean (17-18 Dec 2026): "this honestly needs a way to go completely
// full screen. lose the dropdown menu even. it's just too good to clutter." PM rulings, room
// 19094/19106: skin only; everything but the photo wall, the flashing-lights warning, the Lights
// switch and the exit hides; the player folds down to its Lights switch, which is never hidden
// (flash safety, found missing in 13267d6a5, room 19138); "Full Screen Button" Show/Hide, default Show; the exit is at least
// 44x44, in view and tappable, phone width (390) included.
//
// The page is the real BEATBOX layout rendered by PHP, with the asterisk circle (search and
// social links), the player bar and the warning all present, under the real stylesheets.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const css = read('skins/beatbox/style.css') + read('assets/css/ss-engine-social-dock.css') + read('assets/css/ss-engine-gram-search.css');
const ORIGIN = 'http://bb-clean.test';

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
$view = snapsmack_build_skin_view(['kind' => 'page', 'status' => 200, 'page_title' => 'P', 'item' => ['title' => 'P', 'content' => str_repeat('<p>Words on the page.</p>', 30)], 'navigation' => [], 'items' => []], [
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

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };

  const shown = render({});
  const hidden = render({ bb_clean_mode: '0' });
  const noWall = render({ bb_bg_mode: 'off' });
  check('by default the owner shows the button: the menu link and the phone button are there',
    shown.includes('<a class="bb-clean-enter" href="#bb-clean">Full screen</a>') && shown.includes('class="bb-clean-enter-phone" href="#bb-clean"'), '');
  check('the clean-view anchor is the first thing in the page body, before the wall',
    /<body[^>]*>\s*<span id="bb-clean" class="bb-clean-anchor"><\/span><a class="bb-clean-exit" href="#"/.test(shown), shown.slice(shown.indexOf('<body'), shown.indexOf('<body') + 400));
  check('Hide removes both entry links and nothing else', !hidden.includes('bb-clean-enter') && hidden.includes('id="bb-clean"'), '');
  check('with no photo wall there is no clean view to offer', !noWall.includes('bb-clean'), '');

  const page = shown.replace('</head>', `<style>${css}</style></head>`);
  const browser = await chromium.launch({ headless: true });
  // Everything but the wall, the warning, the Lights switch and the exit hides. The player's
  // other controls are measured one by one: the bar itself stays, folded to its Lights switch.
  const parts = ['.bb-profile', '.bb-sticky-nav', '#scroll-stage', '.bb-star', '#system-footer', '.bb-clean-enter-phone',
    '[data-music-bar] [data-bb="play"]', '[data-music-bar] [data-bb="prev"]', '[data-music-bar] [data-bb="next"]', '[data-music-bar] [data-bb="vol"]', '[data-music-bar] .bb-meta'];
  const boxes = (p) => p.evaluate((parts) => {
    const r = (s) => { const e = document.querySelector(s); if (!e) return null; const b = e.getBoundingClientRect(); return [Math.round(b.x), Math.round(b.y), Math.round(b.width), Math.round(b.height)]; };
    const o = {}; for (const s of [...parts, '[data-music-bar]', '[data-bb="lights"]', '[data-music-bg]', '.bb-clean-exit', '.bb-clean-enter', '[data-bb-warning]']) o[s] = r(s);
    o.doc = document.documentElement.scrollHeight; return o;
  }, parts);
  const hit = (p, sel) => p.evaluate((sel) => { const e = document.querySelector(sel); const b = e.getBoundingClientRect();
    const h = document.elementFromPoint(b.x + b.width / 2, b.y + b.height / 2);
    return { hit: h === e || e.contains(h), inView: b.x >= 0 && b.y >= 0 && b.right <= innerWidth && b.bottom <= innerHeight, w: b.width, h: b.height }; }, sel);

  for (const [w, h] of [[1920, 1080], [1440, 900], [1024, 768], [390, 844]]) {
    const context = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w <= 760 });
    await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: page }));
    const p = await context.newPage();
    await p.goto(ORIGIN + '/');
    // The flashing-lights warning is due: it must survive the clean view.
    await p.evaluate(() => document.querySelector('[data-bb-warning]').removeAttribute('hidden'));
    const before = await boxes(p);
    const entry = w <= 760 ? '.bb-clean-enter-phone' : '.bb-clean-enter';
    const e = await hit(p, entry);
    check(`${w}: the asterisk circle, the player and its Lights switch are on the page before`, before['.bb-star'][2] > 0 && before['[data-music-bar]'][2] > 0 && before['[data-bb="lights"]'][2] > 0, before);
    check(`${w}: the "Full screen" entry is in view and is what a tap at its centre reaches`, e.hit && e.inView, e);
    if (w <= 760) check(`${w}: the phone entry is at least 44x44`, e.w >= 44 && e.h >= 44, e);
    else check(`${w}: the phone button is not shown`, before['.bb-clean-enter-phone'][2] === 0, before['.bb-clean-enter-phone']);
    const eb = await p.evaluate((s) => { const b = document.querySelector(s).getBoundingClientRect(); return [b.x + b.width / 2, b.y + b.height / 2]; }, entry);
    if (w <= 760) await p.touchscreen.tap(eb[0], eb[1]); else await p.mouse.click(eb[0], eb[1]);
    await p.waitForTimeout(100);
    const clean = await boxes(p);
    const lights = await hit(p, '[data-bb="lights"]');
    check(`${w}: the Lights off switch is still shown, in view, at least 44 high, and a tap at its centre reaches it`,
      lights.hit && lights.inView && lights.h >= 44, lights);
    check(`${w}: in the clean view every other part is gone, the player's other controls and the circle included`,
      parts.every((s) => !clean[s] || (clean[s][2] === 0 && clean[s][3] === 0)), clean);
    check(`${w}: the photo wall fills the whole screen and the page is one screen tall`,
      JSON.stringify(clean['[data-music-bg]']) === JSON.stringify([0, 0, w, h]) && clean.doc === h, { wall: clean['[data-music-bg]'], doc: clean.doc });
    check(`${w}: the flashing-lights warning is still shown`, clean['[data-bb-warning]'][2] > 0 && clean['[data-bb-warning]'][3] > 0, clean['[data-bb-warning]']);
    const x = await hit(p, '.bb-clean-exit');
    check(`${w}: the exit is at least 44x44, in view, and a tap at its centre reaches it`, x.hit && x.inView && x.w >= 44 && x.h >= 44, x);
    check(`${w}: the exit is reachable by keyboard`, await p.evaluate(() => document.querySelector('.bb-clean-exit').tabIndex === 0), '');
    const xb = clean['.bb-clean-exit'];
    if (w <= 760) await p.touchscreen.tap(xb[0] + xb[2] / 2, xb[1] + xb[3] / 2); else await p.mouse.click(xb[0] + xb[2] / 2, xb[1] + xb[3] / 2);
    await p.waitForTimeout(100);
    const after = await boxes(p);
    check(`${w}: the exit brings every part back exactly where it was`, JSON.stringify(after) === JSON.stringify(before), { before, after });
    await context.close();
  }
  await browser.close();
  if (failures.length) { console.error(`\n${failures.length} FAILED`); process.exit(1); }
  console.log('\nbeatbox-clean-view-browser: all passed');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
