// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.20, vertical in 0.1.21 (PM room 18921; Sean, 18 Dec 2026: "a circle with an asterisk and the social
// dock and search grow out of it on hover or tap"). Sean, 21 Dec: "it shouldn't open by itself, the asterisk menu." The markup is the real BEATBOX
// layout rendered by PHP with the real search and social components; the page loads the real
// BEATBOX, social dock and search stylesheets and the real search script.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const css = read('assets/css/public-base.css') + read('skins/beatbox/style.css') + read('assets/css/ss-engine-social-dock.css') + read('assets/css/ss-engine-gram-search.css');
const searchJs = read('assets/js/ss-engine-gram-search.js');
const ORIGIN = 'http://bb.test';

// The real layout, rendered, and its .bb-star cluster cut out.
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
$view = snapsmack_build_skin_view(['kind' => $o['kind'] ?? 'page', 'status' => 200, 'page_title' => 'P', 'item' => ['title' => 'P'], 'navigation' => [], 'items' => []], [
  'site_name' => 's', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
  'registered_assets' => [], 'owner_custom_code' => '', 'skin_slug' => 'beatbox', 'skin_canvas_width_option' => '',
  'search_dock' => $o['search'] ? ['enabled' => true] : [],
  'crop_circles' => ['social' => $o['social'] ? [['url' => 'https://pixelfed.social/someone', 'label' => 'Pixelfed', 'icon' => 'pixelfed'], ['url' => 'https://flickr.com/someone', 'label' => 'Flickr', 'icon' => 'flickr']] : [],
    'icon_sprite_url' => '/assets/img/crop-circles.svg', 'icon_style' => $o['style'], 'appearance' => []],
  'skin_presentation' => snapsmack_skin_presentation($o['settings'] ?? [], 'beatbox'),
  'footer' => ['site_name' => 's', 'site_url' => '/', 'slots' => []],
]);
ob_start(); @snapsmack_render_strict_skin_template($root . '/skins/beatbox', 'layout.php', $view); $html = (string)ob_get_clean();
if (isset($o['kind'])) { echo $html; return; }
$a = strpos($html, '<div class="bb-star">'); $b = strpos($html, '<footer id="system-footer"');
echo ($a === false || $b === false) ? '' : substr($html, $a, $b - $a);
`;
const cluster = (opts) => execFileSync('php', [], { input: PHP, encoding: 'utf8',
  env: { ...process.env, BB_ROOT: root, BB_OPTS: JSON.stringify({ search: true, social: true, style: 'outline', ...opts }) } });

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };

  const markup = cluster({});
  check('the layout prints the ✱ cluster with search and the social dock', /<summary[^>]*aria-label="Social links and search"/.test(markup)
    && markup.includes('data-gram-search-dock') && markup.includes('class="social-dock social-dock-inline"'), markup.slice(0, 300));
  check('the social icons use the outline set', markup.includes('crop-circles-outline.svg#pixelfed'), markup);
  check('an owner who chose solid icons gets the solid set', cluster({ style: 'solid' }).includes('crop-circles.svg#pixelfed'), '');
  const empty = cluster({ search: false, social: false, settings: { bb_clean_mode: '0' } });
  const onlyFull = cluster({ search: false, social: false });

  const browser = await chromium.launch({ headless: true });
  let html = '';
  const open = async (page, body) => { html = `<!doctype html><style>${css}</style><body class="beatbox-v2">${body}<script>${searchJs}</script></body>`; await page.goto(ORIGIN + '/'); };
  const shown = (page) => page.evaluate(() => getComputedStyle(document.querySelector('.bb-star-items')).visibility === 'visible');
  const bar = '<aside data-music-bar><button type="button" data-bb="lights">Lights</button></aside>';

  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
  const page = await context.newPage();

  await open(page, markup + bar + '<main id="scroll-stage">page</main>');
  check('on a page that is not the home grid it starts closed', !(await shown(page)), '');
  await page.hover('.bb-star summary');
  await page.waitForTimeout(300);
  check('hovering the ✱ opens it', await shown(page), '');
  await page.mouse.move(900, 300);
  await page.waitForTimeout(400);
  check('moving away closes it', !(await shown(page)), '');
  await page.keyboard.press('Tab');
  await page.waitForTimeout(300);
  check('Tab reaches the ✱ and keyboard focus opens it', (await page.evaluate(() => document.activeElement.tagName)) === 'SUMMARY' && await shown(page), '');
  await page.evaluate(() => document.activeElement.blur());
  await page.mouse.move(900, 300);
  await page.click('.bb-star summary');
  await page.mouse.move(900, 300);
  await page.waitForTimeout(300);
  check('a mouse click on the ✱ opens it and it stays open', await shown(page), '');
  await page.click('.bb-star summary');
  await page.mouse.move(900, 300);
  await page.waitForTimeout(300);
  check('a second click closes it, with no scripted blur', !(await shown(page)), '');

  // A real touch tablet: two taps, nothing scripted between them (Codex review of 9a403e1f:
  // a touch browser keeps :hover and focus after a tap, which held the cluster open).
  for (const mobile of [true, false]) {
    const touch = await browser.newContext({ viewport: { width: 1024, height: 768 }, hasTouch: true, isMobile: mobile });
    await touch.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
    const tab = await touch.newPage();
    await open(tab, markup + bar + '<main id="scroll-stage">page</main>');
    await tab.locator('.bb-star summary').tap();
    await tab.waitForTimeout(300);
    const first = await shown(tab);
    await tab.locator('.bb-star summary').tap();
    await tab.waitForTimeout(300);
    const second = await shown(tab);
    check(`touch${mobile ? ' (mobile)' : ''}: the first tap opens it, the second tap closes it`, first && !second, { first, second });
    await touch.close();
  }
  await page.click('.bb-star summary');
  await page.click('.gsd-toggle');
  await page.waitForTimeout(400);
  check('search still opens inside the cluster and takes the typing', await page.evaluate(() =>
    document.querySelector('[data-gram-search-dock]').classList.contains('is-open') && document.activeElement.classList.contains('gsd-input')), '');

  // Geometry with the player bar shown and hidden, at the supported widths and the phone
  // width (social icons show on phones inside the cluster). Sean, 19 Dec 2026: VERTICAL,
  // the asterisk on top, search at the bottom; closed shows only the asterisk.
  for (const [w, h] of [[1920, 1080], [1440, 900], [1024, 768], [390, 844]]) {
    await page.setViewportSize({ width: w, height: h });
    for (const withBar of [true, false]) {
      await open(page, markup + (withBar ? bar : '') + '<main id="scroll-stage">page</main>');
      const measure = () => page.evaluate(() => {
        const r = (el) => { const b = el.getBoundingClientRect(); return { l: b.left, r: b.right, t: b.top, b: b.bottom, w: b.width, h: b.height }; };
        const star = document.querySelector('.bb-star summary');
        const links = [...document.querySelectorAll('.bb-star .dock-link')].map(r);
        const search = document.querySelector('.bb-star .gsd-form');
        const full = document.querySelector('.bb-star .bb-fs-enter');
        const barEl = document.querySelector('[data-music-bar]');
        const ring = (el) => { const s = getComputedStyle(el); return s.borderTopWidth + ' ' + s.borderTopColor; };
        return { star: r(star), links, full: r(full), search: r(search), bar: barEl ? r(barEl) : null, vw: innerWidth, vh: innerHeight,
          rings: [star, full, search, ...document.querySelectorAll('.bb-star .dock-link')].map(ring) };
      });
      const tag = `${w}x${h} ${withBar ? 'with' : 'without'} the bar`;
      const floor = (g) => withBar ? g.bar.t : g.vh;
      let g = await measure();
      check(`${tag}: closed, the ✱ sits 18px above ${withBar ? 'the bar' : 'the bottom'} at the left`,
        Math.abs(floor(g) - g.star.b - 18) <= 1 && Math.abs(g.star.l - 18) <= 1, g.star);
      await page.click('.bb-star summary');
      await page.mouse.move(w / 2, 100);
      await page.waitForTimeout(300);
      g = await measure();
      const column = [g.star, ...g.links, g.full, g.search];
      check(`${tag}: open, top to bottom: the ✱, the social links, full screen, then search`,
        column.every((c, i) => i === 0 || c.t >= column[i - 1].b - 0.5) && g.links.length === 2, column);
      check(`${tag}: open, search sits 18px above ${withBar ? 'the bar' : 'the bottom'}, the column inside the screen and clear of the right corner`,
        Math.abs(floor(g) - g.search.b - 18) <= 1 && g.star.t >= 0 && column.every((c) => c.l >= 17 && c.r < g.vw - 18 - 44 - 20), g);
      check(`${tag}: every icon is the same 44px circle with the same light ring`,
        column.every((c) => Math.abs(c.w - 44) <= 0.5 && Math.abs(c.h - 44) <= 0.5) && g.rings.every((x) => x === g.rings[0]) && /^2px /.test(g.rings[0]), { column, rings: g.rings });
    }
  }

  // Check the native state and the computed visibility on the real routes.
  const renderRoute = (kind) => cluster({ kind }).replace('</head>', `<style>${css}</style></head>`);
  for (const { width, height } of [{width:1920,height:1080}, {width:1440,height:900}, {width:390,height:844}]) {
    await page.setViewportSize({ width, height });
    for (const kind of ['landing', 'archive', 'page']) {
      html = renderRoute(kind);
      await page.goto(ORIGIN + '/');
      const state = await page.locator('.bb-star').evaluate((star) => ({
        open: star.querySelector('details').open,
        animation: getComputedStyle(star.querySelector('.bb-star-items')).animationName,
      }));
      check(`${width} ${kind}: no opening or animation on load`, !state.open && state.animation === 'none' && !(await shown(page)), state);
    }
  }
  const home = renderRoute('landing');
  await context.close();
  const calm = await browser.newContext({ viewport: { width: 1440, height: 900 }, reducedMotion: 'reduce' });
  await calm.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
  const calmPage = await calm.newPage();
  html = home;
  await calmPage.goto(ORIGIN + '/');
  await calmPage.waitForTimeout(1000);
  check('a visitor who asks for less motion gets no automatic opening', !(await shown(calmPage)), '');
  await open(calmPage, empty + bar);
  check('with no search, no social link and the full-screen circle hidden there is no ✱', await calmPage.evaluate(() => {
    const s = document.querySelector('.bb-star'); return !s || getComputedStyle(s).display === 'none';
  }), empty);
  await open(calmPage, onlyFull + bar);
  check('with only the full-screen circle the ✱ still shows, so full screen stays reachable', await calmPage.evaluate(() => {
    const s = document.querySelector('.bb-star'); return !!s && getComputedStyle(s).display !== 'none';
  }), onlyFull);
  await calm.close();

  await browser.close();
  if (failures.length) { console.log(`FAIL ${failures.length}`); process.exit(1); }
  console.log('PASS: the BEATBOX asterisk cluster');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
