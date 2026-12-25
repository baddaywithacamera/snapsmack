// SNAPSMACK_EOF_HEADER: the last non-empty line must be the SNAPSMACK EOF marker.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('./runtime.cjs');

const root = path.resolve(__dirname, '../..');
const origin = 'http://beatbox-fullscreen.test';
const css = fs.readFileSync(path.join(root, 'skins/beatbox/style.css'), 'utf8');
const compatEngine = process.env.SS_BEATBOX_COMPAT_ENGINE_FILE;
const engine = fs.readFileSync(compatEngine || path.join(root, 'assets/js/ss-engine-music-lights.js'), 'utf8');
const php = String.raw`<?php
require 'core/skin-view-contract.php';
require 'core/skin-render-helpers.php';
$kind = getenv('SS_FIXTURE_KIND');
$title = getenv('SS_FIXTURE_TITLE');
$response = ['status' => 200, 'kind' => $kind, 'page_title' => $title,
    'item' => ['title' => $title, 'content' => '<p>Main fixture content</p>'],
    'items' => [['url' => '/photo', 'img_title' => 'Fixture photo']],
];
$view = snapsmack_build_skin_view($response, [
    'site_name' => 'Fixture', 'language' => 'en', 'direction' => 'ltr',
    'skin_style_url' => '/skin.css', 'skin_slug' => 'beatbox',
]);
$view['site']['skin_presentation']['options']['bb_profile_header'] = '1';
if ($title !== 'No songs') {
    $view['site']['skin_presentation']['music'] = ['count' => 1,
        'tracks' => '[{"title":"Fixture","src":"/silent-fixture.mp3"}]'];
}
snapsmack_render_strict_skin_template('skins/beatbox', 'layout.php', $view);
`;

const routes = new Map([
  ['/', ['landing', 'Grid', '#browse-grid']],
  ['/about', ['page', 'About', '.bb-static-body']],
  ['/events', ['page', 'Events', '.bb-static-body']],
  ['/photo', ['post', 'A post', '.bb-post-caption-block']],
  ['/no-songs', ['page', 'No songs', '.bb-static-body']],
]);

async function checkHashFallback(page, pathname, content) {
  await page.goto(origin + pathname);
  await page.getByLabel('Social links and search').click();
  await page.getByRole('link', { name: 'Enter full screen' }).click();
  await page.waitForFunction(() => location.hash === '#bb-clean');
  assert.equal(await page.evaluate(() => document.fullscreenElement), null);
  assert.ok(await page.locator(content).isVisible(), `${pathname}: main content in clean view`);
  const nav = page.getByRole('navigation', { name: 'Site navigation' });
  assert.equal(await nav.isVisible(), false, `${pathname}: clean view hides navigation`);
  // 0.1.28 (PM 20486): the panel behind the content stays in clean view.
  assert.ok(await page.locator('.bb-panel').isVisible(), `${pathname}: clean view keeps the panel`);
  await checkLights(page, pathname);
  await page.getByRole('link', { name: 'Exit full screen' }).click();
  await page.waitForFunction(() => location.hash !== '#bb-clean');
  assert.ok(await nav.isVisible(), `${pathname}: hash exit restores navigation`);
  console.log(`PASS ${pathname} hash clean view, Lights switch and exit`);
}

async function checkLights(page, pathname) {
  if (pathname === '/no-songs') {
    assert.equal(await page.locator('[data-music-bar]').isVisible(), false, 'no-song player stays hidden');
    const state = await page.evaluate(() => {
      window.SmackMusic.play();
      return [window.SmackMusic.trackCount(), document.body.dataset.bbPlaying];
    });
    assert.deepEqual(state, [0, '0'], 'no songs means playback and audio-driven lights cannot start');
    return;
  }
  await page.getByRole('button', { name: 'Lights off' }).click();
  assert.ok(await page.getByRole('button', { name: 'Lights on' }).isVisible(), `${pathname}: Lights switch works`);
}

async function main() {
  const browser = await chromium.launch({ args: ['--mute-audio'] });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    // Record a choice so the production first-visit warning does not obscure the control.
    await page.addInitScript(() => {
      localStorage.setItem('ss_bb_lights_off', '0');
      if (location.pathname === '/denied') {
        Element.prototype.requestFullscreen = () => Promise.reject(new DOMException('Test denial', 'NotAllowedError'));
      }
    });
    const rendered = new Map();
    for (const [route, [kind, title]] of routes) {
      const html = execFileSync('php', [], {
        cwd: root, input: php, encoding: 'utf8',
        env: { ...process.env, SS_FIXTURE_KIND: kind, SS_FIXTURE_TITLE: title },
      });
      rendered.set(route, html.replace('</body>', '<script src="/music.js"></script></body>'));
    }
    rendered.set('/denied', rendered.get('/events'));
    await page.route(`${origin}/**`, async request => {
      const pathname = new URL(request.request().url()).pathname;
      if (pathname === '/skin.css') return request.fulfill({ contentType: 'text/css', body: css });
      if (pathname === '/music.js') return request.fulfill({ contentType: 'text/javascript', body: engine });
      if (rendered.has(pathname)) return request.fulfill({ contentType: 'text/html', body: rendered.get(pathname) });
      return request.abort();
    });

    if (compatEngine) {
      for (const [pathname, [, , content]] of routes) await checkHashFallback(page, pathname, content);
      return;
    }

    await checkHashFallback(page, '/denied', '.bb-static-body');
    for (const [pathname, [, , content]] of routes) {
      await page.goto(origin + pathname);
      const profile = page.locator('.bb-profile');
      const nav = page.getByRole('navigation', { name: 'Site navigation' });
      const dock = page.getByLabel('Social links and search');
      const enter = page.getByRole('link', { name: 'Enter full screen' });
      const exit = page.getByRole('link', { name: 'Exit full screen' });
      assert.ok(await profile.isVisible(), `${pathname}: profile before fullscreen`);
      assert.ok(await nav.isVisible(), `${pathname}: navigation before fullscreen`);
      await dock.click();
      await enter.click();
      await page.waitForFunction(() => document.fullscreenElement === document.documentElement &&
        document.getElementById('bb-clean').hasAttribute('data-bb-fullscreen'));
      assert.ok(await page.locator(content).isVisible(), `${pathname}: main content in fullscreen`);
      // 0.1.28 (PM 20486): the panel behind the content stays in full screen.
      assert.ok(await page.locator('.bb-panel').isVisible(), `${pathname}: panel kept in fullscreen`);
      assert.equal(await profile.isVisible(), false, `${pathname}: profile hidden`);
      assert.equal(await nav.isVisible(), false, `${pathname}: navigation hidden`);
      assert.equal(await page.locator('[data-bb="play"]').isVisible(), false, `${pathname}: transport hidden`);
      await checkLights(page, pathname);
      if (pathname === '/about') {
        // This exercises the same fullscreenchange event the browser sends on Escape.
        await page.evaluate(() => document.exitFullscreen());
      } else {
        await exit.click();
      }
      await page.waitForFunction(() => !document.fullscreenElement &&
        !document.getElementById('bb-clean').hasAttribute('data-bb-fullscreen'));
      assert.ok(await nav.isVisible(), `${pathname}: navigation restored after exit`);
      console.log(`PASS ${pathname} fullscreen content, chrome and Lights switch`);
    }

    await page.getByRole('link', { name: 'Enter full screen' }).click();
    await page.waitForFunction(() => document.fullscreenElement === document.documentElement);
    await page.goto(origin + '/events');
    assert.equal(await page.evaluate(() => document.fullscreenElement), null);
    assert.ok(await page.getByRole('navigation', { name: 'Site navigation' }).isVisible());
    await page.getByLabel('Social links and search').click();
    await page.getByRole('link', { name: 'Enter full screen' }).click();
    await page.waitForFunction(() => document.fullscreenElement === document.documentElement);
    console.log('PASS a new document restores normal chrome and can enter fullscreen again');
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
