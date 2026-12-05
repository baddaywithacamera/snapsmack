/**
 * SS-1435 — the shared dropdown engine works from the keyboard.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * Codex measured two failures on 50 SHADES (room 12883), both in the shared
 * assets/js/ss-engine-nav-dropdown.js and so on every skin that loads it:
 *   1. Escape from a focused child did not close the submenu.
 *   2. Enter on the parent toggled the submenu instead of following the link,
 *      so a keyboard user could never reach the parent page.
 *
 * EXECUTED: the real engine file in Chromium, against the markup the
 * navigation-tree renderer prints. Real key presses, real focus.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const ENGINE = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'ss-engine-nav-dropdown.js'), 'utf8');
const FIXTURE = `
<nav class="navigation" aria-label="Primary"><ul class="nav-menu">
  <li><a href="#home" id="home">Home</a></li>
  <li class="nav-has-children"><a href="#portfolio" id="parent">Portfolio</a>
    <ul class="nav-submenu"><li><a href="#archive" id="child">Archive</a></li></ul></li>
  <li><a href="#about" id="about">About</a></li>
</ul></nav>
<style>.nav-submenu{display:none}.nav-has-children.open>.nav-submenu{display:block}</style>`;

let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    const fresh = async () => {
      await page.setContent(`<body>${FIXTURE}</body>`);
      // setContent keeps the previous address, hash included, so clear it.
      await page.evaluate(() => { location.hash = ''; });
      await page.addScriptTag({ content: ENGINE });
    };
    const hash = () => page.evaluate(() => location.hash);
    const isOpen = () => page.evaluate(() => document.querySelector('.nav-has-children').classList.contains('open'));
    const expanded = () => page.getAttribute('#parent', 'aria-expanded');

    await fresh();
    await page.focus('#parent');
    await page.keyboard.press('Space');
    ok(await isOpen() && (await expanded()) === 'true', 'Space on the parent opens the submenu and says so (aria-expanded=true)');
    await page.keyboard.press('Space');
    ok(!(await isOpen()), 'Space again closes it');

    await page.keyboard.press('Space');
    await page.focus('#child');
    await page.keyboard.press('Escape');
    ok(!(await isOpen()) && (await expanded()) === 'false', 'Escape from a focused CHILD closes the submenu (failure 1)');
    ok(await page.evaluate(() => document.activeElement && document.activeElement.id) === 'parent',
      'and focus returns to the parent, not a hidden link');

    await page.keyboard.press('Space');
    await page.keyboard.press('Escape');
    ok(!(await isOpen()), 'Escape from the parent still closes it');

    await fresh();
    await page.focus('#parent');
    await page.keyboard.press('Enter');
    ok((await hash()) === '#portfolio', 'Enter on the parent follows its link (failure 2)');

    await fresh();
    await page.click('#parent');
    ok(await isOpen() && (await hash()) === '', 'touch/click: the first tap opens and does not navigate');
    await page.click('#parent');
    ok((await hash()) === '#portfolio', 'the second tap follows the parent link (unchanged)');
  } finally {
    await browser.close();
  }
  console.log(`SS-1435: dropdown keyboard (${checks} checks)`);
})().catch((error) => { console.error(error); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
