// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-1733. Driven by tests/ai-assist-dialog-opens-real-install-regression.php,
// which builds a throwaway site on a real MariaDB with AI set up (a stand-in
// key; no provider is ever called) and signs the owner in.
//
// Opens the single-photo composer (smack-post-solo.php) at one width, then
// reads the AI Assist dialog three times: before any click, after clicking
// AI ASSIST, and after clicking its close button. Each reading gives the
// computed display, whether the hidden attribute is set, the dialog box's
// size and position on screen, and whether the element at the dialog's centre
// is inside it (so it is really on top, not covered). Also reports requests
// to any host other than the site, and page errors.
//
//   node ai-assist-dialog-harness.cjs <base-url> <width>
//   prints one JSON object.
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

const [base, width] = process.argv.slice(2);

const read = (page) => page.evaluate(() => {
  const panel = document.getElementById('ai-assist-panel');
  const modal = document.getElementById('ai-assist-modal');
  if (!panel || !modal) return { present: false };
  const r = modal.getBoundingClientRect();
  const cx = r.left + r.width / 2, cy = r.top + r.height / 2;
  const top = (r.width > 0 && r.height > 0) ? document.elementFromPoint(cx, cy) : null;
  return {
    present: true,
    hidden: panel.hidden,
    display: getComputedStyle(panel).display,
    box: { left: r.left, top: r.top, width: r.width, height: r.height },
    onTop: !!(top && modal.contains(top)),
    viewport: { width: innerWidth, height: innerHeight },
    focusInInput: document.activeElement && document.activeElement.id === 'ai-assist-input',
  };
});

(async () => {
  const browser = await chromium.launch({ headless: true });
  let out;
  try {
    const context = await browser.newContext({ viewport: { width: Number(width), height: 1000 } });
    const page = await context.newPage();
    const errors = [];
    const foreign = [];
    const origin = new URL(base).origin;
    page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
    page.on('request', (req) => { if (!req.url().startsWith(origin) && !req.url().startsWith('data:')) foreign.push(req.url()); });
    await page.goto(base + 'fixture-sign-in.php');
    await page.goto(base + 'smack-post-solo.php', { waitUntil: 'load' });
    await page.waitForTimeout(200);
    const button = page.locator('#btn-ai-assist');
    const hasButton = await button.count() === 1;
    const before = await read(page);
    let opened = null, closed = null;
    if (hasButton) {
      await button.scrollIntoViewIfNeeded();
      await button.click();
      await page.waitForTimeout(150);
      opened = await read(page);
      // Only a dialog that opened has a close button to press.
      if (opened.present && !opened.hidden && opened.display !== 'none') {
        await page.locator('#ai-assist-close').click();
        await page.waitForTimeout(150);
        closed = await read(page);
      }
    }
    out = { width: Number(width), hasButton, before, opened, closed, errors, foreign };
  } catch (e) {
    out = { error: String(e && e.stack ? e.stack : e) };
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(out));
})();
// ===== SNAPSMACK EOF =====
