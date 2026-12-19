// SNAPSMACK_EOF_HEADER
// SS-2059 (Sean, 18 Dec 2026: tuning saved in Chrome was not there in Brave). The real music
// lights engine with the line the BEATBOX layout prints as data-bb-settings (escaped by the
// real snap_escape_attr; tests/beatbox-light-settings-save-path-regression.php proves the save,
// reload and layout). What every visitor's browser then does with it, read from the values the
// engine writes on the page: rest, boost, border thickness.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const engine = fs.readFileSync(path.join(root, 'assets/js/ss-engine-music-lights.js'), 'utf8');
const ORIGIN = 'http://bb.test';
const escapeAttr = (s) => execFileSync('php', ['-r',
  'define("SNAPSMACK_SKIN_RENDER", true); require $argv[1]; require $argv[2]; echo snap_escape_attr($argv[3]);',
  path.join(root, 'core/trusted-html.php'), path.join(root, 'core/skin-render-helpers.php'), s], { encoding: 'utf8' });

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1200, height: 800 } });
  let html = '';
  await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
  const page = await context.newPage();
  await page.goto(ORIGIN + '/');

  // owner = the tuning panel is on the page (layout.php prints it for the owner only).
  const read = async (line, owner = false, kept = null) => {
    await page.evaluate((k) => { localStorage.clear(); if (k) localStorage.setItem('ss_bb_tune', k); }, kept);
    html = `<!doctype html><body data-music data-bb-tracks="[]"${line === null ? '' : ` data-bb-settings="${escapeAttr(line)}"`}>
      <div data-music-bg><div data-mayhem></div></div>
      <aside data-music-bar><button type="button" data-bb="lights"></button></aside>
      ${owner ? '<div data-bb-tune></div>' : ''}<script>${engine}</script></body>`;
    await page.goto(ORIGIN + '/');
    return page.evaluate(() => {
      const bg = getComputedStyle(document.querySelector('[data-music-bg]'));
      return { rest: bg.getPropertyValue('--bb-rest').trim(), boost: bg.getPropertyValue('--bb-boost').trim(),
        thick: getComputedStyle(document.body).getPropertyValue('--bb-thick').trim() };
    });
  };

  const builtIn = await read(null);
  check('with no line, a visitor gets the built-in settings (rest 0.28, boost 2.00, border 3px)',
    builtIn.rest === '0.28' && builtIn.boost === '2.00' && builtIn.thick === '3px', builtIn);
  let got = await read('');
  check('a blank box gives the built-in settings', JSON.stringify(got) === JSON.stringify(builtIn), got);
  got = await read('{"rest":40,"thick":5}');
  check('a visitor with no tuning of their own gets the site line', got.rest === '0.40' && got.thick === '5px', got);
  got = await read('{"boost":300}');
  check('Safe limits left out of the line stays ON: boost held at 200', got.boost === '2.00', got);
  got = await read('{"boost":300,"safe":"off"}');
  check('"safe":"off" in the line is the owner\'s choice for every visitor: boost 300', got.boost === '3.00', got);
  got = await read('{"rest":1,"thick":99}');
  check('values past a slider\'s end are held at its end (rest 8%, border 10px)', got.rest === '0.08' && got.thick === '10px', got);
  got = await read('{"bogus":1,"rest":40}');
  check('an unknown name is ignored and the rest still applies', got.rest === '0.40', got);
  got = await read('{"rest":40');
  check('a line that cannot be read quietly gives the built-in settings', JSON.stringify(got) === JSON.stringify(builtIn), got);
  got = await read('"><script>window.__x=1</script>{"rest":40}');
  check('markup in the line runs nothing', !(await page.evaluate(() => window.__x)) && JSON.stringify(got) === JSON.stringify(builtIn), got);
  got = await read('{"rest":40}', true, '{"rest":50}');
  check('in the owner\'s own browser their tuning panel still wins (rest 50 over the site\'s 40)', got.rest === '0.50', got);
  got = await read('{"rest":40}', false, '{"rest":50}');
  check('a visitor\'s browser ignores stored tuning: only the owner panel reads it', got.rest === '0.40', got);

  await browser.close();
  if (failures.length) { console.log(`FAIL ${failures.length}`); process.exit(1); }
  console.log('PASS: BEATBOX light show settings reach every visitor');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
