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

  const resume = await browser.newPage();
  try {
    resume.setDefaultTimeout(8000);
    await resume.addInitScript(() => {
      const Real = window.Audio;
      window.Audio = function () { const song = new Real(); window.song = song; return song; };
    });
    const player = `<!doctype html><body>
      <div data-music data-bb-settings='{"shuffle":"off"}'
        data-bb-tracks='[{"title":"A","src":"/a.wav"},{"title":"B","src":"/b.wav"}]'>
        <aside data-music-bar>
          <button data-bb="play">Play</button><button data-bb="next">Next</button>
          <span data-bb="title"></span>
        </aside>
      </div>
      <a id="about" href="/about">About</a><a id="blocked" href="/blocked">Blocked</a>
      <script src="/ss-engine-music-lights.js"></script>`;
    await resume.route('http://resume.test/**', (route) => {
      const at = new URL(route.request().url()).pathname;
      if (at.endsWith('.wav')) {
        const range = /bytes=(\d+)-(\d*)/.exec(route.request().headers().range || '');
        const start = range ? Number(range[1]) : 0;
        const end = range && range[2] ? Math.min(Number(range[2]), wav.length - 1) : wav.length - 1;
        const headers = { 'Content-Type': 'audio/wav', 'Accept-Ranges': 'bytes', 'Content-Length': String(end - start + 1) };
        if (range) headers['Content-Range'] = `bytes ${start}-${end}/${wav.length}`;
        return route.fulfill({ status: range ? 206 : 200, headers, body: wav.subarray(start, end + 1) });
      }
      if (at.endsWith('.js')) return route.fulfill({ contentType: 'text/javascript', body: js(at.slice(1)) });
      // Simulate a browser refusing only the load-time attempt. The button
      // must still work with the real audio element at the restored offset.
      const reject = `<script>const start = HTMLMediaElement.prototype.play;
        HTMLMediaElement.prototype.play = function () {
          HTMLMediaElement.prototype.play = start;
          window.autoplayRejected = true;
          return Promise.reject(new DOMException('blocked', 'NotAllowedError'));
        };</script>`;
      return route.fulfill({ contentType: 'text/html', body: (at === '/blocked' ? reject : '') + player });
    });

    const read = () => resume.evaluate(() => ({
      title: document.querySelector('[data-bb="title"]').textContent,
      paused: window.song.paused,
      time: window.song.currentTime,
      button: document.querySelector('[data-bb="play"]').getAttribute('aria-label')
    }));
    const playButton = resume.locator('[data-bb="play"]');
    await resume.goto('http://resume.test/');
    await resume.locator('[data-bb="next"]').click();
    await resume.waitForFunction(() => window.song.readyState >= 1);
    await resume.evaluate(() => { window.song.currentTime = 30; });
    await playButton.click();
    await resume.waitForFunction(() => window.song.currentTime > 30 && !window.song.paused);
    await resume.locator('#about').click();
    await resume.waitForFunction(() => window.song.currentTime > 30 && !window.song.paused);
    assert.equal((await read()).title, 'B');
    console.log('PASS a new page resumes the selected second track at its previous position');

    await resume.goBack();
    await resume.waitForFunction(() => window.song.currentTime > 30 && !window.song.paused);
    assert.equal((await read()).title, 'B');
    console.log('PASS Back retains the selected track and current playback position');

    await playButton.click();
    const paused = await read();
    assert.equal(paused.paused, true);
    await resume.goForward();
    await resume.waitForFunction(() => window.song.currentTime >= 30);
    const forward = await read();
    assert.equal(forward.title, 'B');
    assert.equal(forward.paused, true);
    assert.ok(Math.abs(forward.time - paused.time) < 1);
    console.log('PASS Forward restores a paused track without starting it');

    await playButton.click();
    await resume.waitForFunction(() => window.song.currentTime > 30 && !window.song.paused);
    await resume.locator('#blocked').click();
    await resume.waitForFunction(() => window.autoplayRejected && window.song.currentTime >= 30);
    const denied = await read();
    assert.equal(denied.title, 'B');
    assert.equal(denied.paused, true);
    assert.equal(denied.button, 'Play');
    await playButton.click();
    await resume.waitForFunction(() => !window.song.paused);
    assert.ok((await read()).time >= denied.time);
    console.log('PASS a blocked autoplay leaves Play at the restored position');
  } catch (error) {
    failures.push('cross-page music resume');
    console.error('FAIL cross-page music resume:', error);
  } finally {
    await resume.close();
  }

  await browser.close();
  if (failures.length) { console.error(`FAILED: ${failures.length}`); process.exit(1); }
  console.log('PASS: music playing in front counts as scroll time, and nothing else changed.');
})();
// ===== SNAPSMACK EOF =====
