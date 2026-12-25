// SNAPSMACK_EOF_HEADER
// BEATBOX Page Accent Colour (0.1.29). Sean, 24 Dec 2026 (PM, room 20521): the Events page
// text colour must be able to follow the RGB background. The music engine shares the light
// show's live hue with the page on the document root (steady when the lights are off or the
// visitor asks for less motion, as the player bar is), and BEATBOX gives one owner option,
// Page Accent Colour: Same as Accent / Link Colour (default), Custom, Follow the background
// colour. It sets --bb-page-accent, which page links and page content read.
//
// The page is the real BEATBOX layout rendered by PHP, under the real stylesheet, with the
// real engine. Contrast is measured in the browser from the computed colour, at every whole
// hue, against BEATBOX's own darkest page background and the dark Events card colours, and
// must be 7:1 or better.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const css = read('assets/css/public-base.css') + read('skins/beatbox/style.css');
const engine = read('assets/js/ss-engine-music-lights.js');
const ORIGIN = 'http://bb-page-accent.test';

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
$content = 'PAGE-BODY-HERE';
$view = snapsmack_build_skin_view(['kind' => 'page', 'status' => 200, 'page_title' => 'Events', 'item' => ['title' => 'Events', 'content' => $content], 'navigation' => [], 'items' => []], [
  'site_name' => 's', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
  'registered_assets' => [], 'owner_custom_code' => '', 'skin_slug' => 'beatbox', 'skin_canvas_width_option' => '',
  'skin_presentation' => $presentation,
  'footer' => ['site_name' => 's', 'site_url' => '/', 'slots' => []],
]);
ob_start(); @snapsmack_render_strict_skin_template($root . '/skins/beatbox', 'layout.php', $view); echo (string)ob_get_clean();
`;
const render = (settings) => execFileSync('php', [], { input: PHP, encoding: 'utf8',
  env: { ...process.env, BB_ROOT: root, BB_OPTS: JSON.stringify({ settings }) } });
// Page content that reads the variable, as gg's Events block does.
const pageCss = '#ev-date { color: var(--bb-page-accent, #ffc876); }';
// The page body goes in after rendering: a plain string is escaped by the renderer, as it should be.
const body = '<p>Words and <a id="page-link" href="/somewhere">a link</a>.</p><div class="ev"><span id="ev-date">Saturday 9 January</span></div>';
const build = (settings, withEngine = true) => render(settings).replace('PAGE-BODY-HERE', body)
  .replace('</head>', `<style>${css}${pageCss}</style></head>`)
  .replace('</body>', (withEngine ? `<script>${engine}</script>` : '') + '</body>');

const lum = ([r, g, b]) => { const c = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * c(r) + 0.7152 * c(g) + 0.0722 * c(b); };
const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
const rgb = (s) => (s.match(/[\d.]+/g) || []).slice(0, 3).map(Number);

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };
  const browser = await chromium.launch({ headless: true });
  const open = async (html, { lightsOn = true, reduced = false } = {}) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, reducedMotion: reduced ? 'reduce' : 'no-preference' });
    await context.addInitScript((on) => { try { localStorage.setItem('ss_bb_lights_off', on ? '0' : '1'); } catch (e) {} }, lightsOn);
    await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
    const p = await context.newPage();
    await p.goto(ORIGIN + '/');
    await p.waitForTimeout(400);
    return p;
  };
  const state = (p) => p.evaluate(() => ({
    hue: getComputedStyle(document.documentElement).getPropertyValue('--bb-hue').trim(),
    link: getComputedStyle(document.getElementById('page-link')).color,
    date: getComputedStyle(document.getElementById('ev-date')).color,
    accent: getComputedStyle(document.body).getPropertyValue('--accent-color').trim(),
    attr: document.body.getAttribute('data-bb-page-accent'),
  }));

  // 1. Default: nothing changes for a site that does not choose.
  let p = await open(build({}));
  let s = await state(p);
  check('by default the page says "accent", and page links keep the Accent / Link Colour (#8b8b94 = rgb(139, 139, 148))',
    s.attr === 'accent' && s.link === 'rgb(139, 139, 148)', s);
  await p.context().close();

  // 2. Custom.
  p = await open(build({ bb_page_accent: 'custom', bb_page_accent_custom: '#a0e0ff' }));
  s = await state(p);
  check('Custom colour: page links and page content take the chosen colour', s.attr === 'custom' && s.link === 'rgb(160, 224, 255)' && s.date === 'rgb(160, 224, 255)', s);
  await p.context().close();

  // 3. Follow, lights on: the hue on the document root moves, and the link and date move with it.
  p = await open(build({ bb_page_accent: 'follow' }));
  const a = await state(p);
  await p.waitForTimeout(1500);
  const b = await state(p);
  check('Follow, lights on: the engine shares a live hue on the document root, and it moves', a.hue !== '' && b.hue !== '' && a.hue !== b.hue, { a: a.hue, b: b.hue });
  check('Follow, lights on: page links and page content change colour with it', a.link !== b.link && b.link === b.date, { a, b });
  const want = await p.evaluate((h) => { const e = document.createElement('i'); e.style.color = `hsl(${h} 70% 80%)`; document.body.append(e); const c = getComputedStyle(e).color; e.remove(); return c; }, b.hue);
  check('Follow: the colour is the root hue at 70% saturation and 80% lightness', b.link === want, { link: b.link, want });
  await p.context().close();

  // 4. Follow, lights off: steady, as the player bar is.
  p = await open(build({ bb_page_accent: 'follow' }), { lightsOn: false });
  const c1 = await state(p); await p.waitForTimeout(1500); const c2 = await state(p);
  check('Follow, lights off: the shared hue is steady (the Tint colour, 215)', c1.hue === c2.hue && Number(c1.hue) === 215 && c1.link === c2.link, { c1, c2 });
  await p.context().close();

  // 5. Follow, less motion asked for: steady.
  p = await open(build({ bb_page_accent: 'follow' }), { reduced: true });
  const r1 = await state(p); await p.waitForTimeout(1500); const r2 = await state(p);
  check('Follow, the visitor asks for less motion: the shared hue is steady', r1.hue === r2.hue && Number(r1.hue) === 215 && r1.link === r2.link, { r1, r2 });
  await p.context().close();

  // 6. Follow on a core without the shared hue: one steady warm colour, not grey and not black.
  p = await open(build({ bb_page_accent: 'follow' }, false));
  const o1 = await state(p);
  const warm = await p.evaluate(() => { const e = document.createElement('i'); e.style.color = 'hsl(30 70% 80%)'; document.body.append(e); const c = getComputedStyle(e).color; e.remove(); return c; });
  check('Follow on an older core (no hue on the root): page links hold one steady warm colour', o1.hue === '' && o1.link === warm, { o1, warm });

  // 7. Contrast at every hue, from the computed colour, against the dark backgrounds the text sits on.
  const bgs = { 'BEATBOX page background #111112': [17, 17, 18], 'Events card #231b26': [35, 27, 38], 'Events hero #1d1520': [29, 21, 32] };
  let worst = { r: 99 };
  for (let h = 0; h < 360; h++) {
    const col = rgb(await p.evaluate((h) => { document.documentElement.style.setProperty('--bb-hue', String(h)); return getComputedStyle(document.getElementById('page-link')).color; }, h));
    for (const [name, bg] of Object.entries(bgs)) { const r = ratio(col, bg); if (r < worst.r) worst = { r: Math.round(r * 100) / 100, h, name, col }; }
  }
  check(`Follow: at every hue, page text is 7:1 or better on the dark backgrounds (weakest ${worst.r}:1 at hue ${worst.h} on ${worst.name})`, worst.r >= 7, worst);
  await p.context().close();

  // 8. SS-2129 (0.1.30, PM 20552): with the light show's tint on GREY, Follow is grey too,
  //    and the player's own Follow colour is left as it was.
  const tinted = async (tint) => {
    const pg = await open(build({ bb_page_accent: 'follow', bb_player_colour: 'follow',
      bb_light_settings: JSON.stringify({ tint, hue: 120 }) }));
    const got = await pg.evaluate(() => ({
      sat: getComputedStyle(document.documentElement).getPropertyValue('--bb-tint-sat').trim(),
      link: getComputedStyle(document.getElementById('page-link')).color,
      date: getComputedStyle(document.getElementById('ev-date')).color,
      player: getComputedStyle(document.querySelector('[data-music-bar]')).getPropertyValue('--bb-accent').trim(),
    }));
    await pg.context().close();
    return got;
  };
  const grey = await tinted('grey');
  const one = await tinted('colour');
  const [gr, gg, gb] = rgb(grey.link);
  check('Grey tint: the core shares saturation 0% with the page', grey.sat === '0%', grey);
  check('Grey tint, Follow: page links and page content are grey (red = green = blue), light',
    gr === gg && gg === gb && gr >= 190 && grey.link === grey.date, grey);
  check('Grey tint, Follow: 7:1 or better on the Events card', ratio([gr, gg, gb], [35, 27, 38]) >= 7, { ratio: ratio([gr, gg, gb], [35, 27, 38]) });
  check('One-colour tint, Follow: still the colour (saturation 70%), as in 0.1.29',
    one.sat === '70%' && one.link === 'rgb(168, 240, 168)', one);
  check('the player\'s Follow colour keeps its own 70% saturation under a grey tint',
    /70%/.test(grey.player) && grey.player.replace(/\s+/g, '') === one.player.replace(/\s+/g, ''), { grey: grey.player, one: one.player });

  await browser.close();
  if (failures.length) { console.log(`FAILED: ${failures.length}`); process.exit(1); }
  console.log('PASS: beatbox-page-accent-follows-the-lights-browser');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
