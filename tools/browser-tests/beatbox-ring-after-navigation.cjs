// SNAPSMACK_EOF_HEADER
// Run against a disposable local BEATBOX install with Home, About and Blogroll.
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('./runtime.cjs');

const base = new URL(process.argv[2]);
assert.equal(base.hostname, '127.0.0.1', 'Use a disposable loopback install');
const engine = process.env.BEATBOX_TEST_ENGINE ||
  path.join(__dirname, '../../assets/js/ss-engine-music-lights.js');

(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ ignoreHTTPSErrors: true });
    await page.route('**/*', async (route) => {
      const url = new URL(route.request().url());
      if (url.origin !== base.origin || route.request().resourceType() === 'media') {
        return route.abort();
      }
      if (url.pathname === '/assets/js/ss-engine-music-lights.js') {
        return route.fulfill({ path: engine, contentType: 'application/javascript' });
      }
      return route.continue();
    });
    await page.addInitScript(() => {
      // Exercise the transport without fetching or playing a recording.
      window.AudioContext = window.webkitAudioContext = undefined;
      window.Audio = class extends EventTarget {
        paused = true;
        currentTime = 0;
        playCalls = 0;
        constructor() {
          super();
          window.testAudio = this;
        }
        removeAttribute() {}
        play() {
          this.playCalls++;
          this.paused = false;
          this.dispatchEvent(new Event('play'));
          return Promise.resolve();
        }
      };
    });
    await page.goto(new URL('/about', base).href);
    await page.waitForFunction(() => window.SmackMusic);
    await page.evaluate(() => {
      document.querySelector('[data-bb="lights"]').click();
      window.SmackMusic.setPlaylist([{ src: location.origin + '/test-track' }]);
      window.playingAudio = window.testAudio;
      window.testAudio.currentTime = 37;
    });

    async function verify(selector, label) {
      const result = await page.evaluate((selector) => {
        const host = document.querySelector(selector);
        window.SmackMusic.level(1);
        return {
          ring: parseFloat(host.style.getPropertyValue('--bb-bdr-len')),
          sameTransport: window.testAudio === window.playingAudio &&
            !window.testAudio.paused && window.testAudio.playCalls === 1 &&
            window.testAudio.currentTime === 37,
        };
      }, selector);
      assert.ok(result.ring > 0, label + ' receives the ring');
      assert.ok(result.sameTransport, label + ' keeps the track and position');
      console.log('PASS ' + label);
    }

    async function menu(label, pathname) {
      const nav = page.getByRole('navigation', { name: 'Site navigation' });
      await nav.getByRole('link', { name: label, exact: true }).click();
      await page.waitForURL(new URL(pathname, base).href);
    }

    const about = 'main article.bb-static-page[data-music-ring]';
    await verify(about, 'direct About');
    await menu('Home', '/');
    await verify('#browse-grid', 'fetched Home');
    await page.evaluate(() => {
      window.savedGrid = document.querySelector('#browse-grid');
    });
    await menu('About the Darkroom', '/about');
    await verify(about, 'cached About');
    assert.ok(await page.evaluate(() => !window.savedGrid.isConnected));
    await menu('Blogroll', '/blogroll');
    assert.equal(await page.locator('main #browse-grid, main [data-music-ring]').count(), 0);
    await page.goBack();
    await page.waitForURL(new URL('/about', base).href);
    await verify(about, 'browser Back to About');
    await page.goBack();
    await page.waitForURL(new URL('/', base).href);
    assert.ok(await page.evaluate(() => window.savedGrid === document.querySelector('#browse-grid')));
    await verify('#browse-grid', 'browser Back to cached Home');
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
// ===== SNAPSMACK EOF =====
