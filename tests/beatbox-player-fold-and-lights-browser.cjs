// SNAPSMACK_EOF_HEADER
// SS-2064 (Sean, 18 Dec 2026): the BEATBOX player can be folded away, and a visitor must
// still have a Lights switch when it is. The real music engine runs on a real page:
// - every [data-bb="lights"] works and they all say the same thing;
// - a [data-bb="fold"] button folds the bar, the choice survives a reload, and with no songs
//   there is no bar and no fold button;
// - a header band the owner made see-through no longer hides the photographs behind it from
//   the flash count, while a near-solid band still does; a print being swapped is never lit.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const fs = require('node:fs');
const path = require('node:path');
const engine = fs.readFileSync(path.join(__dirname, '../assets/js/ss-engine-music-lights.js'), 'utf8');
const ORIGIN = 'http://bb.test';

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1200, height: 800 } });
  let html = '';
  await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
  const page = await context.newPage();
  const open = async (body) => { html = `<!doctype html><body style="margin:0">${body}<script>${engine}</script></body>`; await page.goto(ORIGIN + '/'); };

  const player = (hidden) => `<div data-music data-bb-tracks="[]"></div>
    <aside data-music-bar${hidden ? ' hidden' : ''}><button type="button" data-bb="lights" id="inbar"></button></aside>
    <button type="button" data-bb="fold" id="fold"></button><button type="button" data-bb="lights" id="outside"></button>`;

  // 1. Lights: the button outside the bar works, and both buttons agree.
  await open(player(false));
  await page.evaluate(() => localStorage.clear());
  await open(player(false));
  const labels = () => page.evaluate(() => [document.querySelector('#inbar').textContent, document.querySelector('#outside').textContent]);
  check('both Lights buttons start as "Lights on" (lights off until the visitor chooses)', JSON.stringify(await labels()) === '["Lights on","Lights on"]', await labels());
  await page.click('#outside');
  check('the Lights button outside the bar turns the lights on, and the bar button agrees', JSON.stringify(await labels()) === '["Lights off","Lights off"]', await labels());
  await page.click('#inbar');
  check('the bar button turns them off again, and the outside button agrees', JSON.stringify(await labels()) === '["Lights on","Lights on"]', await labels());

  // 2. Fold: the bar folds, the music is untouched, and the choice is kept.
  const folded = () => page.evaluate(() => ({ folded: document.querySelector('[data-music-bar]').hasAttribute('data-folded'),
    expanded: document.querySelector('#fold').getAttribute('aria-expanded'), kept: localStorage.getItem('ss_bb_player_folded'),
    foldHidden: document.querySelector('#fold').hidden, outsideHidden: document.querySelector('#outside').hidden }));
  let got = await folded();
  check('the player starts open', !got.folded && got.expanded === 'true', got);
  await page.click('#fold');
  got = await folded();
  check('the note button folds the player and remembers it', got.folded && got.expanded === 'false' && got.kept === '1', got);
  check('with the player folded the outside Lights button is still there', got.outsideHidden === false, got);
  await open(player(false));
  got = await folded();
  check('after a reload the player is still folded', got.folded && got.expanded === 'false', got);
  await page.click('#fold');
  await open(player(false));
  got = await folded();
  check('unfolded, and still unfolded after a reload', !got.folded && got.kept === '0', got);
  await open(player(true));
  got = await folded();
  check('with no songs there is no bar and no fold button', got.foldHidden === true, got);

  // 3. The flash count and see-through header bands. Photographs sit only behind the band.
  const wall = (alpha, swapping) => `<div data-music data-bb-tracks="[]"></div>
    <aside data-music-bar style="position:fixed;left:0;right:0;bottom:0;height:40px;z-index:10"><button type="button" data-bb="lights" id="inbar"></button></aside>
    <div data-music-bg style="position:fixed;inset:0;z-index:0;pointer-events:none"><div data-mayhem>
      ${[0, 1, 2, 3, 4, 5].map((i) => `<a class="om-card" id="c${i}"${swapping && i < 5 ? ' data-swapping' : ''} style="position:absolute;top:20px;left:${20 + i * 190}px;width:170px;height:150px;display:block;background:#888"></a>`).join('')}
    </div></div>
    <section class="bb-profile" style="position:fixed;top:0;left:0;right:0;height:200px;z-index:5;background:${typeof alpha === 'number' ? `rgba(20,20,22,${alpha})` : alpha}"></section>`;
  const lit = async () => {
    await page.click('#inbar');                              // lights on
    for (let i = 0; i < 6; i++) { await page.evaluate(() => window.SmackMusic.hit(0, 1)); await page.waitForTimeout(400); }
    return page.evaluate(() => Array.from(document.querySelectorAll('.om-card')).filter((c) => c.bbLitAt).map((c) => c.id));
  };
  await page.evaluate(() => localStorage.clear());
  await open(wall(0.88, false));
  got = await lit();
  check('behind a near-solid band (88%) no photograph is lit', got.length === 0, got);
  await page.evaluate(() => localStorage.clear());
  await open(wall(0.6, false));
  got = await lit();
  check('behind a see-through band (60%) the photographs are counted and lit', got.length > 0, got);
  await page.evaluate(() => localStorage.clear());
  await open(wall(0.6, true));
  got = await lit();
  check('a print being swapped is never lit; only the one not being swapped is', got.length > 0 && got.every((id) => id === 'c5'), got);
  // Codex review of 799dd87e: a band colour the engine cannot read must count as see-through,
  // so the photographs behind it are still counted. oklch() stays oklch() in computed style.
  await page.evaluate(() => localStorage.clear());
  await open(wall('oklch(0.2 0 0)', false));
  got = await lit();
  check('behind a band whose colour cannot be read, the photographs are still counted and lit', got.length > 0, got);
  await page.evaluate(() => localStorage.clear());
  await open(wall('rgb(20, 20, 22)', false));
  got = await lit();
  check('behind a band read as solid rgb(), no photograph is lit', got.length === 0, got);

  // The player can use the live wall hue only when the visitor allows motion.
  const hue = () => page.evaluate(() => ({
    wall: document.querySelector('[data-music-bg]').style.getPropertyValue('--bb-hue'),
    player: document.querySelector('[data-music-bar]').style.getPropertyValue('--bb-hue')
  }));
  await page.evaluate(() => localStorage.clear());
  const rgbWall = wall(0.6, false).replace('data-music ', `data-music data-bb-settings='{"tint":"rgb","hue":215}' `);
  await open(rgbWall);
  got = await hue();
  check('before Lights opt-in, the player has the steady configured hue', got.player === '215.0', got);
  await page.click('#inbar');
  got = await hue();
  check('with Lights on the player gets the same live hue as the wall', got.player !== '' && got.player === got.wall, got);
  await page.click('#inbar');
  await page.waitForTimeout(350);
  got = await hue();
  check('turning Lights off holds the player at the steady hue', got.player === '215.0', got);
  await page.click('#inbar');
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await open(rgbWall);
  got = await hue();
  check('the player uses the steady hue under reduced motion even if Lights was on', got.player === '215.0', got);

  await browser.close();
  if (failures.length) { console.log(`FAIL ${failures.length}`); process.exit(1); }
  console.log('PASS: BEATBOX player fold, lights switches and see-through covers');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
