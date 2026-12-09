// STANLEY 0.7.15 end-to-end: switch, follow links, OLIVIA; measure the flash; screenshots.
const { chromium } = require('playwright');
const fs = require('fs'); const path = require('path');
const base = process.argv[2]; const out = process.argv[3];
fs.mkdirSync(out, { recursive: true });
const results = []; const ok = (c, m, extra = '') => { results.push((c ? 'PASS ' : 'FAIL ') + m + (extra ? '  [' + extra + ']' : '')); };
(async () => {
  const browser = await chromium.launch();
  async function ctx(consent) {
    const c = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    if (consent !== null) await c.addCookies([{ name: 'snap_consent', value: consent, url: base }]);
    // Record when the other-side class first appears, relative to first paint.
    await c.addInitScript(() => {
      window.__crossAt = null;
      new MutationObserver(() => {
        if (window.__crossAt === null && document.body && document.body.classList.contains('stanley-other-side-active'))
          window.__crossAt = performance.now();
      }).observe(document, { subtree: true, childList: true, attributes: true, attributeFilter: ['class'] });
    });
    return c;
  }
  const crossedNow = (p) => p.evaluate(() => document.body.classList.contains('stanley-other-side-active'));
  const openBox = async (p) => { await p.keyboard.press('Control+Shift+F'); await p.waitForSelector('dialog.ss-crossover-box[open]'); };
  const typeWord = async (p, w) => { await p.fill('.ss-crossover-input', w); await p.press('.ss-crossover-input', 'Enter'); };

  // --- WITH PREFERENCES ALLOWED --------------------------------------------------
  const c1 = await ctx('1'); const p = await c1.newPage();
  await p.goto(base + '/'); await p.waitForLoadState('load');
  ok(!(await crossedNow(p)), 'a first visit loads classic');
  await p.screenshot({ path: path.join(out, 'classic-feed-1440.png') });
  await openBox(p);
  ok((await p.textContent('.ss-crossover-label')) === 'REPORT TO WALTERNATE', 'classic box label', await p.textContent('.ss-crossover-label'));
  await p.screenshot({ path: path.join(out, 'classic-box-1440.png') });
  await typeWord(p, 'FAUXLIVIA'); await p.waitForTimeout(2600);
  ok(await crossedNow(p), 'FAUXLIVIA crosses on the page where it was typed');
  await p.screenshot({ path: path.join(out, 'other-feed-1440.png') });
  const flashes = [];
  for (const route of ['/archive', '/photograph-1', '/about', '/', '/?page=2', '/archive?category=1']) {
    await p.goto(base + route); await p.waitForLoadState('load'); await p.waitForTimeout(150);
    const crossed = await crossedNow(p);
    const t = await p.evaluate(() => {
      const fp = performance.getEntriesByType('paint').find((e) => e.name === 'first-paint');
      return { crossAt: window.__crossAt, firstPaint: fp ? fp.startTime : null };
    });
    const flash = (t.crossAt !== null && t.firstPaint !== null) ? Math.max(0, t.crossAt - t.firstPaint) : null;
    flashes.push(flash);
    ok(crossed, 'still on the Other Side after following a link to ' + route,
       'class at ' + (t.crossAt === null ? 'never' : t.crossAt.toFixed(1) + 'ms') + ', first paint ' + (t.firstPaint === null ? 'n/a' : t.firstPaint.toFixed(1) + 'ms') + ', classic shown for ' + (flash === null ? 'n/a' : flash.toFixed(1) + 'ms'));
  }
  await p.goto(base + '/'); await p.waitForLoadState('load'); await p.waitForTimeout(300);
  await openBox(p);
  ok((await p.textContent('.ss-crossover-label')) === 'CHECK ON PETER', 'Other Side box label', await p.textContent('.ss-crossover-label'));
  await p.screenshot({ path: path.join(out, 'other-box-1440.png') });
  await typeWord(p, 'OLIVIA'); await p.waitForTimeout(500);
  ok(!(await crossedNow(p)), 'OLIVIA returns to classic');
  for (const route of ['/archive', '/photograph-1', '/']) {
    await p.goto(base + route); await p.waitForLoadState('load'); await p.waitForTimeout(300);
    ok(!(await crossedNow(p)), 'stays classic after OLIVIA on ' + route);
  }
  await p.setViewportSize({ width: 768, height: 1024 });
  await p.goto(base + '/'); await p.waitForLoadState('load'); await p.waitForTimeout(300);
  await p.screenshot({ path: path.join(out, 'classic-feed-768.png'), fullPage: false });
  await openBox(p); await p.screenshot({ path: path.join(out, 'classic-box-768.png') });
  await typeWord(p, 'FAUXLIVIA'); await p.waitForTimeout(2600);
  await p.screenshot({ path: path.join(out, 'other-feed-768.png') });
  await openBox(p); await p.screenshot({ path: path.join(out, 'other-box-768.png') });
  await typeWord(p, 'OLIVIA'); await p.waitForTimeout(300);
  // thumbnail alignment (item 9) on classic at 1440
  await p.setViewportSize({ width: 1440, height: 900 });
  await p.goto(base + '/'); await p.waitForLoadState('load');
  // The fixture feed renders its thumbnails in the default mode; give the first
  // three the square mode's class, which is all the item-9 rule keys on.
  await p.evaluate(() => [...document.querySelectorAll('.summary-thumb')].slice(0, 3).forEach((a) => { a.className = 'summary-thumb summary-thumb-square'; }));
  await p.screenshot({ path: path.join(out, 'classic-square-thumbs-1440.png') });
  const align = await p.evaluate(() => [...document.querySelectorAll('.summary-thumb-square img')].slice(0, 3).map((img) => {
    const t = img.closest('.stanley-post-summary').querySelector('.summary-title');
    return { img: Math.round(img.getBoundingClientRect().left), text: Math.round(t.getBoundingClientRect().left) };
  }));
  ok(align.length > 0 && align.every((a) => Math.abs(a.img - a.text) <= 1), 'classic square thumbnails start at the text column', JSON.stringify(align));
  await c1.close();

  // --- PREFERENCES DECLINED: crosses, but does not follow links -----------------
  const c2 = await ctx('0'); const q = await c2.newPage();
  await q.goto(base + '/'); await openBox(q); await typeWord(q, 'FAUXLIVIA'); await q.waitForTimeout(2600);
  ok(await crossedNow(q), 'declined: FAUXLIVIA still crosses on the page');
  await q.goto(base + '/archive'); await q.waitForLoadState('load'); await q.waitForTimeout(300);
  ok(!(await crossedNow(q)), 'declined: the next page is classic (nothing remembered)');
  await c2.close();
  await browser.close();
  fs.writeFileSync(path.join(out, 'results.txt'), results.join('\n') + '\n');
  console.log(results.join('\n'));
  const valid = flashes.filter((f) => f !== null);
  console.log('FLASH ms per page:', JSON.stringify(flashes.map((f) => f === null ? null : +f.toFixed(1))), 'max', valid.length ? Math.max(...valid).toFixed(1) : 'n/a');
  process.exit(results.some((r) => r.startsWith('FAIL')) ? 1 : 0);
})();
