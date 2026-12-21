// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JavaScript SNAPSMACK EOF marker.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('./runtime.cjs');

const root = path.resolve(__dirname, '../..');
const engine = fs.readFileSync(path.join(root, 'assets/js/ss-engine-grid-modal.js'), 'utf8');
const origin = 'http://inline-info.test';
const php = String.raw`<?php
require 'core/skin-view-contract.php';
require 'core/skin-render-helpers.php';
$kind = getenv('SS_INLINE_KIND');
$title = getenv('SS_INLINE_TITLE');
$sections = [
    ['label' => 'Home', 'url' => '/'],
    ['label' => 'About', 'url' => '/about'],
    ['label' => 'Blogroll', 'url' => '/blogroll'],
    ['label' => 'Info', 'url' => '/info'],
    ['label' => 'Unavailable', 'url' => '/unavailable'],
];
$response = ['status' => 200, 'kind' => $kind, 'page_title' => $title,
    'navigation' => $sections, 'item' => ['title' => $title], 'items' => []];
$view = snapsmack_build_skin_view($response, [
    'site_name' => 'Fixture', 'language' => 'en', 'direction' => 'ltr',
    'skin_style_url' => '', 'skin_slug' => 'beatbox', 'registered_assets' => [],
    'footer' => ['site_name' => 'Fixture', 'site_url' => '/', 'slots' => []],
]);
snapsmack_render_strict_skin_template('skins/beatbox', 'layout.php', $view);
`;

function render(kind, title, enabled = true) {
  const html = execFileSync('php', [], {
    cwd: root, input: php, encoding: 'utf8',
    env: { ...process.env, SS_INLINE_KIND: kind, SS_INLINE_TITLE: title },
  });
  const page = enabled ? html : html.replace('data-inline-info data-music-ring', 'data-music-ring');
  return page.replace('</body>', `
    <audio id="test-audio" src="/silence.wav" loop preload="auto"></audio>
    <button id="test-play" type="button">Play fixture audio</button>
    <script>
      window.fixtureAudio = document.querySelector('#test-audio');
      document.querySelector('#test-play').onclick = () => window.fixtureAudio.play();
    </script><script>${engine}</script></body>`);
}

function silentWav() {
  const sampleBytes = 8000 * 15;
  const wav = Buffer.alloc(44 + sampleBytes, 128);
  wav.write('RIFF', 0);
  wav.writeUInt32LE(wav.length - 8, 4);
  wav.write('WAVEfmt ', 8);
  wav.writeUInt32LE(16, 16);
  wav.writeUInt16LE(1, 20);
  wav.writeUInt16LE(1, 22);
  wav.writeUInt32LE(8000, 24);
  wav.writeUInt32LE(8000, 28);
  wav.writeUInt16LE(1, 32);
  wav.writeUInt16LE(8, 34);
  wav.write('data', 36);
  wav.writeUInt32LE(sampleBytes, 40);
  return wav;
}

async function expectPlaying(page, pathname, title) {
  await page.waitForFunction(({ pathname, title }) =>
    location.pathname === pathname && document.querySelector('title').textContent === title,
  { pathname, title });
  const time = await page.evaluate(() => {
    if (window.fixtureAudio !== window.originalAudio || window.fixtureAudio.paused) return -1;
    return window.fixtureAudio.currentTime;
  });
  assert.ok(time >= 0, `${pathname} replaced or paused the audio`);
  await page.waitForFunction(time => window.fixtureAudio === window.originalAudio
    && !window.fixtureAudio.paused && window.fixtureAudio.currentTime > time + 0.08, time);
}

(async () => {
  const pages = new Map([
    ['/', render('landing', 'Home')],
    ['/about', render('page', 'About')],
    ['/blogroll', render('blogroll', 'Blogroll')],
    ['/info', render('page', 'Info')],
    ['/disabled', render('landing', 'Disabled', false)],
  ]);
  const browser = await chromium.launch({ args: ['--mute-audio'] });
  try {
    for (const initial of ['/', '/about', '/disabled']) {
      const page = await browser.newPage();
      const fullLoads = [];
      page.on('request', req => { if (req.isNavigationRequest()) fullLoads.push(new URL(req.url()).pathname); });
      await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/silence.wav') return route.fulfill({ contentType: 'audio/wav', body: silentWav() });
        if (url.pathname === '/photo' && url.searchParams.get('modal') === '1') {
          return route.fulfill({ contentType: 'text/html', body: '<p>Photo fixture</p>' });
        }
        if (url.pathname === '/unavailable' && !route.request().isNavigationRequest()) {
          return route.fulfill({ contentType: 'text/plain', body: pages.get('/info') });
        }
        const body = pages.get(url.pathname === '/unavailable' ? '/info' : url.pathname);
        return body ? route.fulfill({ contentType: 'text/html', body }) : route.fulfill({ status: 404, body: 'Not found' });
      });
      await page.goto(origin + initial);
      const nav = page.getByRole('navigation', { name: 'Site navigation' });
      await nav.getByRole('link', { name: 'About', exact: true }).waitFor();
      if (initial === '/disabled') {
        await nav.getByRole('link', { name: 'About', exact: true }).click();
        await page.waitForURL(origin + '/about');
        assert.deepEqual(fullLoads, ['/disabled', '/about']);
        await page.close();
        continue;
      }
      await page.evaluate(() => {
        window.originalAudio = window.fixtureAudio;
        window.originalMain = document.querySelector('main');
      });
      await page.getByRole('button', { name: 'Play fixture audio' }).click();
      await page.waitForFunction(() => !window.fixtureAudio.paused && window.fixtureAudio.currentTime > 0.1);
      for (const [label, pathname] of initial === '/' ? [['About', '/about'], ['Blogroll', '/blogroll'], ['Info', '/info']] : [['Blogroll', '/blogroll']]) {
        await nav.getByRole('link', { name: label, exact: true }).click();
        await expectPlaying(page, pathname, label);
        assert.equal(await page.locator('main h1').innerText(), label);
        assert.equal(await nav.getByRole('link', { name: label, exact: true }).getAttribute('aria-current'), 'page');
        assert.equal(await page.evaluate(() => document.activeElement === document.querySelector('main')), true);
      }
      await page.goBack();
      await expectPlaying(page, initial === '/' ? '/blogroll' : '/about', initial === '/' ? 'Blogroll' : 'About');
      await page.goForward();
      await expectPlaying(page, initial === '/' ? '/info' : '/blogroll', initial === '/' ? 'Info' : 'Blogroll');
      if (initial === '/') {
        await nav.getByRole('link', { name: 'Home', exact: true }).click();
        await expectPlaying(page, '/', 'Home');
        assert.equal(await page.evaluate(() => document.querySelector('main') === window.originalMain), true);
        await page.locator('main').evaluate(main => {
          main.insertAdjacentHTML('afterbegin', '<div class="bb-tile"><a href="/photo">Photo fixture</a></div>');
        });
        await page.getByRole('link', { name: 'Photo fixture' }).click();
        const overlay = page.locator('[data-grid-url][data-inline-info]');
        await overlay.getByText('Photo fixture').waitFor();
        await page.goBack();
        await expectPlaying(page, '/', 'Home');
        assert.equal(await overlay.getAttribute('hidden'), '');
        await page.goBack();
        await expectPlaying(page, '/info', 'Info');
        await page.goForward();
        await expectPlaying(page, '/', 'Home');
      }
      assert.deepEqual(fullLoads, [initial]);
      if (initial === '/') {
        await nav.getByRole('link', { name: 'Unavailable', exact: true }).click();
        await page.waitForURL(origin + '/unavailable');
        assert.deepEqual(fullLoads, ['/', '/unavailable']);
      }
      if (initial === '/about') {
        await nav.getByRole('link', { name: 'Home', exact: true }).click();
        await page.waitForURL(origin + '/');
        assert.deepEqual(fullLoads, ['/about', '/']);
      }
      await page.close();
    }
  } finally {
    await browser.close();
  }
  console.log('PASS: BEATBOX information links and history preserve the same advancing audio element.');
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
// ===== SNAPSMACK EOF =====
