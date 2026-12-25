// SNAPSMACK_EOF_HEADER
// BEATBOX clean view. Sean (17-18 Dec 2026): "this honestly needs a way to go completely
// full screen. lose the dropdown menu even. it's just too good to clutter." PM rulings, room
// 19094/19106: skin only; everything but the photo wall, the flashing-lights warning, the Lights
// switch and the way out hides; the player folds down to its Lights switch, which is never hidden
// (flash safety, found missing in 13267d6a5, room 19138); "Full Screen Button" Show/Hide, default
// Show. Then 19160/19161 (Sean, 19 Dec): the way in and out is a circle in the asterisk cluster,
// between the social links and search, matching its neighbours, with GLIDE's enter and exit
// icons; nothing in the shared menu (the GRAMOFSMACK family identity rule); the cluster stays
// reachable in the clean view so the exit can be pressed; the cluster never covers the player,
// the Lights switch or the warning, at 1920/1440/1024/390, open and folded.
//
// The page is the real BEATBOX layout rendered by PHP, with the asterisk circle (search and
// social links), the player bar and the warning all present, under the real stylesheets.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const css = read('assets/css/public-base.css') + read('skins/beatbox/style.css') + read('assets/css/ss-engine-social-dock.css') + read('assets/css/ss-engine-gram-search.css');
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
$presentation['music']['count'] = $o['songs'];
$kind = $o['kind'];
$items = $kind === 'feed' ? [['url' => '/sample-photo', 'img_file' => '/test-photo.jpg', 'img_title' => 'Test photograph']] : [];
$view = snapsmack_build_skin_view(['kind' => $kind, 'status' => 200, 'page_title' => 'P', 'item' => ['title' => 'P', 'content' => str_repeat('<p>Words on the page.</p>', 30)], 'navigation' => [], 'items' => $items], [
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
const render = (settings, kind = 'page', songs = 1) => execFileSync('php', [], { input: PHP, encoding: 'utf8',
  env: { ...process.env, BB_ROOT: root, BB_OPTS: JSON.stringify({ settings, kind, songs }) } });

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };

  const shown = render({});
  const hidden = render({ bb_clean_mode: '0' });
  const noWall = render({ bb_bg_mode: 'off' });
  const star = (h) => h.slice(h.indexOf('<div class="bb-star">'), h.indexOf('<section data-bb-warning'));
  const nav = (h) => h.slice(h.indexOf('<nav class="bb-sticky-nav"'), h.indexOf('</nav>') + 6);
  const enterAt = star(shown).indexOf('class="bb-fs bb-fs-enter" href="#bb-clean"');
  const exitAt = star(shown).indexOf('class="bb-fs bb-fs-exit" href="#"');
  check('by default the cluster holds the enter and exit circles, after search and before the social links in the markup',
    enterAt > star(shown).indexOf('data-gram-search-dock') && exitAt > enterAt && star(shown).indexOf('social-dock') > exitAt, { enterAt, exitAt });
  check('they carry GLIDE\'s enter and exit icons', star(shown).includes('d="M9 4H4v5m11-5h5v5M4 15v5h5m11-5v5h-5"') && star(shown).includes('d="M4 9h5V4m11 5h-5V4M4 15h5v5m11-5h-5v5"'), '');
  check('nothing about full screen is in the shared menu', !/clean|bb-fs/.test(nav(shown)), nav(shown));
  check('the clean-view anchor is the first thing in the page body, before the wall',
    /<body[^>]*>\s*<span id="bb-clean" class="bb-clean-anchor"><\/span>\s*<div data-music-bg/.test(shown), shown.slice(shown.indexOf('<body'), shown.indexOf('<body') + 300));
  check('Hide removes the full-screen circles and nothing else', !hidden.includes('bb-fs') && hidden.includes('id="bb-clean"') && hidden.includes('data-gram-search-dock'), '');
  check('with no photo wall there is no clean view to offer', !noWall.includes('bb-clean') && !noWall.includes('bb-fs'), '');

  const page = shown.replace('</head>', `<style>${css}</style></head>`);
  const feed = render({}, 'feed').replace('</head>', `<style>${css}</style></head>`);
  const noSongs = render({}, 'page', 0).replace('</head>', `<style>${css}</style></head>`);
  const browser = await chromium.launch({ headless: true });
  // The main content, the panel behind it (0.1.28: Sean on gg, PM 20486), wall, warning,
  // Lights switch and cluster stay visible. The player's other controls are measured one by
  // one: the bar itself stays, folded to its Lights switch.
  const parts = ['.bb-profile', '.bb-sticky-nav', '#system-footer',
    '[data-music-bar] [data-bb="play"]', '[data-music-bar] [data-bb="prev"]', '[data-music-bar] [data-bb="next"]', '[data-music-bar] [data-bb="vol"]', '[data-music-bar] .bb-meta'];
  const boxes = (p) => p.evaluate((parts) => {
    const r = (s) => { const e = document.querySelector(s); if (!e) return null; const b = e.getBoundingClientRect(); return [Math.round(b.x), Math.round(b.y), Math.round(b.width), Math.round(b.height)]; };
    const o = {}; for (const s of [...parts, '#scroll-stage', '.bb-panel', '.bb-star', '[data-music-bar]', '[data-bb="lights"]', '[data-music-bg]', '.bb-fs-enter', '.bb-fs-exit', '[data-bb-warning]']) o[s] = r(s);
    const panel = document.querySelector('.bb-panel');
    o.panelBg = panel ? getComputedStyle(panel).backgroundColor : null;
    o.doc = document.documentElement.scrollHeight; return o;
  }, parts);
  const hit = (p, sel) => p.evaluate((sel) => { const e = document.querySelector(sel); const b = e.getBoundingClientRect();
    const h = document.elementFromPoint(b.x + b.width / 2, b.y + b.height / 2);
    return { hit: h === e || e.contains(h), inView: b.x >= 0 && b.y >= 0 && b.right <= innerWidth && b.bottom <= innerHeight, w: b.width, h: b.height }; }, sel);
  // Every circle of the open cluster, against the player's controls and the Lights switch: no box
  // may overlap. The warning is a dialog above everything (z 60), so on a phone the open cluster
  // can sit behind it; each of its buttons, and each player control, must still be what a tap
  // at its centre reaches.
  const clear = (p) => p.evaluate(() => {
    const vis = (e) => { const b = e.getBoundingClientRect(); return b.width > 0 && b.height > 0 ? b : null; };
    const circles = [...document.querySelectorAll('.bb-star summary, .bb-star .dock-link, .bb-star .bb-fs, .bb-star .gsd-form')].map(vis).filter(Boolean);
    const controls = [...document.querySelectorAll('[data-music-bar] button, [data-music-bar] input, [data-music-bar] [data-bb="prog"], [data-bb-warning] button')].filter(vis);
    const over = (a, b) => a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom;
    const bad = [];
    for (const c of controls) {
      const b = vis(c);
      if (!c.closest('[data-bb-warning]') && circles.some((k) => over(k, b))) bad.push('overlaps ' + (c.dataset.bb || c.textContent.trim()));
      const h = document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2);
      if (!(h === c || c.contains(h))) bad.push('not reachable ' + (c.dataset.bb || c.textContent.trim()));
    }
    return { circles: circles.length, controls: controls.length, bad };
  });
  const tapAt = async (p, w, sel) => { const b = await p.evaluate((s) => { const r = document.querySelector(s).getBoundingClientRect(); return [r.x + r.width / 2, r.y + r.height / 2]; }, sel);
    if (w <= 760) await p.touchscreen.tap(b[0], b[1]); else await p.mouse.click(b[0], b[1]); await p.waitForTimeout(250); };
  const away = (p, w) => w <= 760 ? null : p.mouse.move(w / 2, 5);

  for (const [w, h] of [[1920, 1080], [1440, 900], [1024, 768], [390, 844]]) {
    const context = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w <= 760 });
    await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: page }));
    const p = await context.newPage();
    await p.goto(ORIGIN + '/');
    // The flashing-lights warning is due: it must survive the clean view.
    await p.evaluate(() => document.querySelector('[data-bb-warning]').removeAttribute('hidden'));
    const before = await boxes(p);
    const seen = (sel) => p.evaluate((s) => getComputedStyle(document.querySelector(s)).visibility === 'visible' && document.querySelector(s).getBoundingClientRect().width > 0, sel);
    check(`${w}: closed, the cluster shows only the asterisk; the player and its Lights switch are on the page`,
      !(await seen('.bb-fs-enter')) && before['.bb-star'][2] > 0 && before['[data-music-bar]'][2] > 0 && before['[data-bb="lights"]'][2] > 0, before);
    await tapAt(p, w, '.bb-star summary');
    const e = await hit(p, '.bb-fs-enter');
    check(`${w}: open, the enter circle is 44x44, in view, the exit circle is not shown, and a tap at its centre reaches it`,
      e.hit && e.inView && Math.abs(e.w - 44) <= 0.5 && Math.abs(e.h - 44) <= 0.5 && !(await seen('.bb-fs-exit')), e);
    let c = await clear(p);
    check(`${w}: open, no circle overlaps a player control or the Lights switch, and none covers the warning's buttons`, c.bad.length === 0 && c.circles >= 4 && c.controls >= 5, c);
    await tapAt(p, w, '.bb-fs-enter');
    await away(p, w);
    const clean = await boxes(p);
    const lights = await hit(p, '[data-bb="lights"]');
    check(`${w}: the Lights off switch is still shown, in view, at least 44 high, and a tap at its centre reaches it`,
      lights.hit && lights.inView && lights.h >= 44, lights);
    check(`${w}: in the clean view every other part is gone, the player's other controls included`,
      parts.every((s) => !clean[s] || (clean[s][2] === 0 && clean[s][3] === 0)), clean);
    check(`${w}: the main stage stays visible`, clean['#scroll-stage'][2] > 0 && clean['#scroll-stage'][3] > 0, clean['#scroll-stage']);
    check(`${w}: the panel behind the content stays, at its normal width and height`,
      before['.bb-panel'] && before['.bb-panel'][2] > 0 && before['.bb-panel'][3] > 0
        && JSON.stringify(clean['.bb-panel']) === JSON.stringify(before['.bb-panel']), { before: before['.bb-panel'], clean: clean['.bb-panel'] });
    check(`${w}: the panel keeps its normal, solid background`,
      before.panelBg && before.panelBg !== 'rgba(0, 0, 0, 0)' && clean.panelBg === before.panelBg, { before: before.panelBg, clean: clean.panelBg });
    check(`${w}: the photo wall fills the whole screen`,
      JSON.stringify(clean['[data-music-bg]']) === JSON.stringify([0, 0, w, h]), clean['[data-music-bg]']);
    check(`${w}: the flashing-lights warning is still shown`, clean['[data-bb-warning]'][2] > 0 && clean['[data-bb-warning]'][3] > 0, clean['[data-bb-warning]']);
    // In full screen the cluster is still there; opened, it shows the exit icon in place of enter.
    if (await p.evaluate(() => !document.querySelector('.bb-star details').open)) await tapAt(p, w, '.bb-star summary');
    const x = await hit(p, '.bb-fs-exit');
    check(`${w}: in the clean view the cluster is reachable and shows the exit circle: 44x44, in view, a tap at its centre reaches it`,
      x.hit && x.inView && Math.abs(x.w - 44) <= 0.5 && Math.abs(x.h - 44) <= 0.5 && !(await seen('.bb-fs-enter')), x);
    check(`${w}: the exit is reachable by keyboard`, await p.evaluate(() => document.querySelector('.bb-fs-exit').tabIndex === 0), '');
    c = await clear(p);
    check(`${w}: in the clean view, open, no circle overlaps the folded player's Lights switch, and none covers the warning's buttons`, c.bad.length === 0 && c.controls >= 3, c);
    await tapAt(p, w, '.bb-fs-exit');
    const openAfterExit = await p.evaluate(() => document.querySelector('.bb-star details').open);
    // On a phone the open column reaches up behind the warning, which is a dialog above
    // everything, so a tap there answers to the warning, as it should; a visitor answers the
    // warning first. The test keeps the warning up throughout, so it closes the cluster
    // directly there.
    const underWarning = await p.evaluate(() => { const s = document.querySelector('.bb-star summary'); const b = s.getBoundingClientRect();
      const h = document.elementFromPoint(b.x + b.width / 2, b.y + b.height / 2); return !!(h && h.closest('[data-bb-warning]')); });
    if (openAfterExit && underWarning) await p.evaluate(() => { document.querySelector('.bb-star details').open = false; });
    else if (openAfterExit) await tapAt(p, w, '.bb-star summary');
    if (w > 760) check(`${w}: on a desktop the open cluster never reaches behind the warning`, !underWarning, '');
    await away(p, w);
    await p.waitForTimeout(300);
    const after = await boxes(p);
    check(`${w}: the exit brings every part back exactly where it was, once the cluster is closed again`, JSON.stringify(after) === JSON.stringify(before), { openAfterExit, before, after });
    await context.route(ORIGIN + '/feed', (route) => route.fulfill({ contentType: 'text/html', body: feed }));
    await p.goto(ORIGIN + '/feed#bb-clean');
    check(`${w}: clean view retains the feed and its photo link`, await p.locator('#browse-grid a[href="/sample-photo"] img').isVisible(), '');
    const insets = await p.evaluate(() => {
      const star = document.querySelector('.bb-star summary').getBoundingClientRect();
      const lights = document.querySelector('[data-bb="lights"]').getBoundingClientRect();
      return { starLeft: star.left, starBottom: innerHeight - star.bottom, lightsRight: innerWidth - lights.right, lightsBottom: innerHeight - lights.bottom };
    });
    console.log(`${w}: clean insets ${JSON.stringify(insets)}`);
    check(`${w}: asterisk uses the same left and bottom inset as Lights uses on the right`,
      insets.starLeft === insets.lightsRight && insets.starBottom === insets.lightsBottom && insets.starBottom === 16, insets);
    await context.route(ORIGIN + '/no-songs', (route) => route.fulfill({ contentType: 'text/html', body: noSongs }));
    await p.goto(ORIGIN + '/no-songs#bb-clean');
    check(`${w}: clean view keeps the no-song player hidden`, !(await p.locator('[data-music-bar]').isVisible()), '');
    await context.close();
  }
  await browser.close();
  if (failures.length) { console.error(`\n${failures.length} FAILED`); process.exit(1); }
  console.log('\nbeatbox-clean-view-browser: all passed');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
