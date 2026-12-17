// SNAPSMACK_EOF_HEADER
// SCROLL TIME stopped two minutes after the last scroll or mouse move, so a visitor sitting back
// and listening was not counted. Music that is really playing, in the window in front, counts.
// The real player and the real counter run together here; only the clock is moved by hand.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const js = (name) => fs.readFileSync(path.join(__dirname, '../assets/js', name), 'utf8');

const N = 8000 * 120;                                                   // two silent minutes
const wav = Buffer.alloc(44 + N, 0x80);
wav.write('RIFF', 0); wav.writeUInt32LE(36 + N, 4); wav.write('WAVEfmt ', 8);
wav.writeUInt32LE(16, 16); wav.writeUInt16LE(1, 20); wav.writeUInt16LE(1, 22);
wav.writeUInt32LE(8000, 24); wav.writeUInt32LE(8000, 28); wav.writeUInt16LE(1, 32); wav.writeUInt16LE(8, 34);
wav.write('data', 36); wav.writeUInt32LE(N, 40);

const page1 = (player) => `<!doctype html><body>
  ${player ? `<div data-music data-bb-tracks='[{"title":"A","src":"/a.wav"}]'><div data-music-bar></div><div data-music-bg></div></div>
  <script src="/ss-engine-music-lights.js"></script>` : ''}
  <script id="ss-scrolltime" src="/ss-engine-scrolltime.js" data-hit="7" data-token="t" data-endpoint="/beacon"></script></body>`;

(async () => {
  const browser = await chromium.launch({ headless: true, args: ['--autoplay-policy=no-user-gesture-required'] });
  const failures = [];
  // Minutes counted in five minutes of nobody touching anything.
  const run = async (name, { player = true, play = true, then = null, blocked = false }, low, high) => {
    const page = await browser.newPage();
    try {
      await page.clock.install();
      await page.route('http://site.test/**', (route) => {
        const at = new URL(route.request().url()).pathname;
        if (at === '/') return route.fulfill({ contentType: 'text/html', body: page1(player) });
        if (at === '/a.wav') return route.fulfill({ contentType: 'audio/wav', body: wav });
        if (at.endsWith('.js')) return route.fulfill({ contentType: 'text/javascript', body: js(at.slice(1)) });
        return route.fulfill({ status: 204, body: '' });
      });
      await page.addInitScript((no) => {
        window.front = true; window.shown = 'visible'; window.counted = 0;
        document.hasFocus = () => window.front;
        Object.defineProperty(document, 'visibilityState', { get: () => window.shown });
        navigator.sendBeacon = (_, blob) => { blob.text().then((t) => { window.counted = Math.max(window.counted, JSON.parse(t).ms); }); return true; };
        if (no) HTMLMediaElement.prototype.play = () => Promise.reject(new DOMException('blocked', 'NotAllowedError'));
        window.requestAnimationFrame = (f) => setTimeout(f, 5000);                // nothing is looked at here
        const Real = window.Audio;
        window.Audio = function () { const a = new Real(); window.song = a; return a; };
      }, blocked);
      await page.goto('http://site.test/');
      await page.evaluate(() => window.dispatchEvent(new Event('scroll')));        // the visitor arrives
      if (player && play) {
        await page.evaluate(() => { window.SmackMusic.play(); });
        if (!blocked) await page.waitForFunction(() => window.song && !window.song.paused && window.song.currentTime > 0, null, { polling: 50 }).catch(() => { throw new Error('the song never played'); });
      }
      if (then) await page.evaluate(then);
      await page.evaluate(() => new Promise((r) => { const c = new MessageChannel(); c.port1.onmessage = () => r(); c.port2.postMessage(0); }));
      await page.clock.runFor(300000);
      const minutes = (await page.evaluate(() => window.counted)) / 60000;
      assert.ok(minutes >= low && minutes <= high, `counted ${minutes.toFixed(1)} of 5 minutes, wanted ${low} to ${high}`);
      console.log(`PASS ${name}: ${minutes.toFixed(1)} of 5 minutes`);
    } catch (error) {
      failures.push(name);
      console.log(`FAIL ${name}: ${String(error.message).split('\n')[0]}`);
    } finally {
      await page.close();
    }
  };

  await run('a song playing in the window in front counts all the way', {}, 4.7, 5.1);
  await run('a song playing behind another window stops at two minutes', { then: () => { window.front = false; window.dispatchEvent(new Event('blur')); } }, 1.7, 2.1);
  await run('a song playing in a hidden tab is not counted', { then: () => { window.shown = 'hidden'; document.dispatchEvent(new Event('visibilitychange')); } }, 0, 0.2);
  await run('a paused song stops at two minutes', { then: () => new Promise((r) => { window.song.addEventListener('pause', () => r(), { once: true }); window.SmackMusic.pause(); }) }, 1.7, 2.1);
  await run('a song the browser would not start stops at two minutes', { blocked: true }, 1.7, 2.1);
  await run('a player nobody pressed stops at two minutes', { play: false }, 1.7, 2.1);
  await run('a page with no player is as it was', { player: false }, 1.7, 2.1);

  await browser.close();
  if (failures.length) { console.error(`FAILED: ${failures.length}`); process.exit(1); }
  console.log('PASS: music playing in front counts as scroll time, and nothing else changed.');
})();
// ===== SNAPSMACK EOF =====
