// SNAPSMACK_EOF_HEADER
// SS-2041: the spacebar presses a focused button on every skin.
//
// A button reached with Tab could not be pressed with the spacebar: the
// keyboard engine (assets/js/ss-engine-comms.js, loaded by 25 skins through
// smack-keyboard) cancelled every space outside a text box and could send the
// reader to the previous photo instead, and the grid pop-up
// (assets/js/ss-engine-grid-modal.js, 10 skins) used space for its previous
// photo. Runs the REAL engine files in Chromium with real key presses.
// Checks both halves: a focused button is pressed and nothing else happens;
// space anywhere else still does exactly what it did (no scroll, previous
// photo).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const root = path.resolve(__dirname, '..');
const COMMS = fs.readFileSync(path.join(root, 'assets', 'js', 'ss-engine-comms.js'), 'utf8');
const MODAL = fs.readFileSync(path.join(root, 'assets', 'js', 'ss-engine-grid-modal.js'), 'utf8');

let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

// A solo photo page: the CMS navigation data the engine reads, a tall body so
// a scroll would show, and a focusable button and checkbox.
const soloPage = `<!doctype html><html><body style="height:4000px">
  <div id="snap-nav-data" data-prev="#went-previous" data-next="#went-next"></div>
  <button id="play" type="button">Play</button>
  <label><input id="tick" type="checkbox"> tick</label>
  <div id="pseudo" role="button" tabindex="0">pseudo</div>
  <a id="link" href="#link-target">a link</a>
  <p id="plain" tabindex="0">plain text</p>
  <script>window.clicks = 0; document.getElementById('play').addEventListener('click', () => window.clicks++);</script>
</body></html>`;

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const p = await browser.newPage();

    // --- the keyboard engine on a solo photo page ---
    // Served from a stand-in address, not setContent: the engine steps back by
    // setting location.href, which an about:blank page does not take.
    let served = soloPage;
    await p.route('http://fixture.test/**', r => r.fulfill({ contentType: 'text/html', body: served }));
    const load = async (src) => { await p.goto('http://fixture.test/photo'); await p.addScriptTag({ content: src }); };
    const freshSolo = async () => load(COMMS);

    await freshSolo();
    await p.focus('#play');
    await p.keyboard.press('Space');
    let s = await p.evaluate(() => ({ clicks: window.clicks, hash: location.hash, y: window.scrollY }));
    ok(s.clicks === 1, 'keyboard engine: Space on a focused button presses it');
    ok(s.hash === '' && s.y === 0, 'keyboard engine: and it neither goes to the previous photo nor scrolls');

    await freshSolo();
    await p.focus('#tick');
    await p.keyboard.press('Space');
    s = await p.evaluate(() => ({ checked: document.getElementById('tick').checked, hash: location.hash }));
    ok(s.checked === true && s.hash === '', 'keyboard engine: Space on a focused checkbox ticks it');

    await freshSolo();
    await p.focus('#pseudo');
    const pseudo = await p.evaluate(() => {
      const ev = new KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true });
      document.getElementById('pseudo').dispatchEvent(ev);
      return { prevented: ev.defaultPrevented, hash: location.hash };
    });
    ok(!pseudo.prevented && pseudo.hash === '', 'keyboard engine: a role="button" element keeps its space too');

    // Unchanged: space on plain content still steps back and never scrolls.
    await freshSolo();
    await p.focus('#plain');
    await p.keyboard.press('Space');
    await p.waitForTimeout(100);
    s = await p.evaluate(() => ({ hash: location.hash, y: window.scrollY }));
    ok(s.hash === '#went-previous' && s.y === 0, 'keyboard engine: Space elsewhere still goes to the previous photo and does not scroll');

    // Unchanged: a focused link is not a button; space keeps its old meaning.
    await freshSolo();
    await p.focus('#link');
    await p.keyboard.press('Space');
    await p.waitForTimeout(100);
    s = await p.evaluate(() => ({ hash: location.hash }));
    ok(s.hash === '#went-previous', 'keyboard engine: a focused link is left as before (space is not a link key)');

    // CONTROL: the engine as it was refuses the button its space.
    const BEFORE = require('node:child_process').execFileSync('git', ['show', 'fe989b7bf:assets/js/ss-engine-comms.js'], { cwd: root, encoding: 'utf8' });
    await load(BEFORE);
    await p.focus('#play');
    await p.keyboard.press('Space');
    s = await p.evaluate(() => ({ clicks: window.clicks }));
    ok(s.clicks === 0, 'CONTROL: the previous engine swallowed the space, so the button was not pressed');

    // --- the grid pop-up, open, on a gram page ---
    const gramPage = `<!doctype html><html><body>
      <div class="tg-grid"><div class="tg-tile"><a href="#one">1</a></div><div class="tg-tile"><a href="#two">2</a></div></div>
      <div id="tg-modal-overlay" data-prefix="tg"><button id="like" type="button">Like</button><p id="cap" tabindex="0">caption</p></div>
      <script>window.likes = 0; document.getElementById('like').addEventListener('click', () => window.likes++);</script>
    </body></html>`;
    await p.setContent(gramPage);
    await p.addScriptTag({ content: MODAL });
    const api = await p.evaluate(() => !!(window.SSGridModal && window.SSGridModal.pressesOnSpace));
    ok(api, 'grid pop-up: exposes pressesOnSpace beside isTypingTarget');
    const decided = await p.evaluate(() => {
      const f = window.SSGridModal.pressesOnSpace;
      return { button: f(document.getElementById('like')), text: f(document.getElementById('cap')), none: f(null) };
    });
    ok(decided.button === true && decided.text === false && decided.none === false,
      'grid pop-up: a button takes the space; caption text and nothing at all do not');
    // The OPEN pop-up, with a real key press: an overlay the engine binds to
    // (data-grid-url and a -modal-frame), served from a real address so a step
    // to the neighbouring photo can be seen.
    const openPopup = `<!doctype html><html><body>
      <div class="tg-grid"><div class="tg-tile"><a href="http://fixture.test/one">1</a></div><div class="tg-tile"><a href="http://fixture.test/two">2</a></div></div>
      <div id="tg-modal-overlay" data-grid-url="/"><div class="tg-modal-backdrop"></div>
        <div id="tg-modal-frame"><button id="like2" type="button">Like</button><p id="cap2" tabindex="0">caption</p></div></div>
      <script>window.likes = 0; document.getElementById('like2').addEventListener('click', () => window.likes++);</script>
    </body></html>`;
    served = openPopup;
    await p.goto('http://fixture.test/two'); await p.addScriptTag({ content: MODAL });
    await p.focus('#like2');
    await p.keyboard.press('Space');
    await p.waitForTimeout(150);
    let pop = await p.evaluate(() => ({ likes: window.likes, path: location.pathname }));
    ok(pop.likes === 1 && pop.path === '/two', 'open pop-up: Space on a focused button presses it and stays on this photo');
    await p.goto('http://fixture.test/two'); await p.addScriptTag({ content: MODAL });
    await p.focus('#cap2');
    await p.keyboard.press('Space');
    await p.waitForTimeout(300);
    pop = await p.evaluate(() => ({ likes: window.likes, path: location.pathname }));
    ok(pop.likes === 0 && pop.path === '/one', 'open pop-up: Space elsewhere still steps to the previous photo');
    served = soloPage;

    const modalSrc = MODAL;
    ok(/if \(e\.key === ' ' && \(pressesOnSpace\(e\.target\) \|\| pressesOnSpace\(document\.activeElement\)\)\) return;/.test(modalSrc),
      "grid pop-up: its keydown leaves a focused button's space alone before stepping photos");
  } finally {
    await browser.close();
  }
  console.log(`SS-2041 space presses a focused button (${checks} checks)`);
})().catch(e => { console.error(e); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
