// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-1548. Driven by tests/community-master-override-real-install-regression.php,
// which builds a throwaway site on a real MariaDB and signs the owner in.
//
// Opens Interaction (smack-community-settings.php) in Chromium and reports, for
// every community control the master switch overrides, what the owner SEES in
// that control's own row: the value it holds and whether a drawn note in that
// row says, in words, that the control is overridden. It reads the page as
// loaded, after the master switch is clicked once and again, and after the
// real SAVE button is pressed and the page comes back.
//
//   node community-master-override-harness.cjs <base-url> <width> <steps>
//   steps: comma list of load | click | save   (each reads the page after it)
//   prints one JSON array, one reading per step.
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

const [base, width, stepList] = process.argv.slice(2);

// Each dependent control and the part of the page the owner reads as "its row".
const CONTROLS = [
  { name: 'comments', input: 'input[type=checkbox][name="community_comments_enabled"]', row: '.toggle-row' },
  { name: 'identity', input: 'select[name="comment_identity"]', row: '.field-row' },
  { name: 'likes', input: 'input[type=checkbox][name="community_likes_enabled"]', row: '.toggle-row' },
  { name: 'verification', input: 'input[type=checkbox][name="community_require_verification"]', row: '.toggle-row' },
  { name: 'dock', input: 'input[type=radio][name="community_dock_position"]:checked', row: '.box' },
];

const read = (page) => page.evaluate((controls) => {
  const drawn = (el) => {
    if (!el) return false;
    const r = el.getBoundingClientRect();
    const s = getComputedStyle(el);
    return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none' && Number(s.opacity) > 0;
  };
  const master = document.getElementById('community-master-toggle');
  const banner = document.getElementById('community-master-warning');
  const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
  const probe = document.createElement('span');
  probe.style.color = accent; // a throwaway element, never attached to the page markup
  document.body.appendChild(probe);
  const accentRgb = getComputedStyle(probe).color;
  probe.remove();
  // Which admin theme's colour file the page actually loaded.
  const theme = [...document.querySelectorAll('link[href*="/adminthemes/"]')]
    .map((l) => (l.href.match(/\/adminthemes\/([a-z0-9-]+)\//) || [])[1]).find(Boolean) || '';
  const out = { theme, masterOn: !!(master && master.checked), bannerDrawn: drawn(banner), accentRgb, controls: {} };
  for (const c of controls) {
    const input = document.querySelector(c.input);
    const row = input ? input.closest(c.row) : null;
    // The smallest drawn element in the row whose words say the control is
    // overridden by COMMUNITY SYSTEM. Words, not colour: the text is matched.
    const says = (el) => /OVERRIDDEN/i.test(el.innerText) && /COMMUNITY SYSTEM/i.test(el.innerText);
    const notes = row ? [...row.querySelectorAll('*')].filter((el) => drawn(el) && says(el)
      && ![...el.children].some((child) => drawn(child) && says(child))) : [];
    const note = notes[0] || null;
    let name = '';
    if (input && input.labels && input.labels.length) name = [...input.labels].map((l) => l.innerText).join(' ');
    out.controls[c.name] = {
      found: !!input,
      value: input ? (input.type === 'checkbox' ? input.checked : input.value) : null,
      noteDrawn: !!note,
      noteText: note ? note.innerText.replace(/\s+/g, ' ').trim() : '',
      noteColour: note ? getComputedStyle(note).color : '',
      labelText: name.replace(/\s+/g, ' ').trim(),
      // What a screen reader is given as the control's description: the
      // elements its aria-describedby names (on the control, or on the radio
      // group that holds it). Read as text even when hidden, which is why the
      // page must name the note only while it shows.
      described: (() => {
        const owner = input ? (input.closest('[role="radiogroup"]') || input) : null;
        const ids = owner ? (owner.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean) : [];
        return ids.map((id) => { const el = document.getElementById(id); return el ? el.textContent : ''; })
          .join(' ').replace(/\s+/g, ' ').trim();
      })(),
      rowOverflow: row ? row.scrollWidth > row.clientWidth + 1 : null,
    };
  }
  return out;
}, CONTROLS);

(async () => {
  const browser = await chromium.launch({ headless: true });
  const readings = [];
  try {
    const context = await browser.newContext({ viewport: { width: Number(width), height: 1000 } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
    await page.goto(base + 'fixture-sign-in.php');
    for (const step of stepList.split(',')) {
      if (step === 'load') {
        await page.goto(base + 'smack-community-settings.php', { waitUntil: 'load' });
      } else if (step === 'click') {
        await page.click('#community-master-toggle');
      } else if (step === 'save') {
        await Promise.all([page.waitForNavigation({ waitUntil: 'load' }),
          page.click('button[type=submit].btn-smack.btn-large')]);
      }
      await page.waitForTimeout(150);
      const r = await read(page);
      r.step = step;
      r.saved = /Community settings saved/i.test(await page.locator('body').innerText());
      r.errors = errors.slice();
      // Optional evidence: SS1548_SHOT_DIR=<dir> keeps a screenshot of the
      // SYSTEM TOGGLES box after every step.
      if (process.env.SS1548_SHOT_DIR) {
        const slug = r.theme || 'theme';
        await page.locator('.box').first().screenshot({
          path: require('node:path').join(process.env.SS1548_SHOT_DIR, `${slug}-${width}-${readings.length}-${step}.png`) });
      }
      readings.push(r);
    }
  } catch (e) {
    readings.push({ step: 'error', error: String(e && e.stack ? e.stack : e) });
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(readings));
})();
// ===== SNAPSMACK EOF =====
