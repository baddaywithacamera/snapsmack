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
// Then it exercises what the dialog is for, with the site's AI endpoint
// (smack-ai-assist.php) answered by the browser itself with a fixed reply,
// so nothing reaches the server's AI code or any provider: SP/GR on text in
// the editor (the corrected text is shown, REPLACE puts it in the editor),
// and a chat message (sent, the reply shown, INSERT puts it in the editor).
// Every request the page makes to that endpoint is recorded with its mode
// and whether it carried the session token.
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
    const aiCalls = [];
    await page.route('**/smack-ai-assist.php', async (route) => {
      const req = route.request();
      const body = req.postData() || '';
      const m = body.match(/name="mode"\r?\n\r?\n([^\r\n]*)/);
      const mode = m ? m[1] : '';
      aiCalls.push({ mode, token: !!(await req.allHeaders())['x-csrf-token'] });
      const text = mode === 'spellcheck' ? 'The corrected fixture sentence.' : 'Fixture reply from the assistant.';
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true, text }) });
    });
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
    let spell = null, chat = null;
    if (hasButton) {
      // SP/GR on the whole text.
      await page.locator('#desc').fill('Teh fixture sentance.');
      await page.locator('#btn-spellcheck').click();
      await page.locator('#ss-spell-overlay').waitFor({ state: 'visible', timeout: 5000 }).catch(() => {});
      const shown = await page.locator('#ss-spell-result').count()
        ? await page.locator('#ss-spell-result').inputValue() : null;
      const minHeight = await page.locator('#ss-spell-result').count()
        ? await page.locator('#ss-spell-result').evaluate((el) => getComputedStyle(el).minHeight) : null;
      if (await page.locator('#ss-spell-apply').count()) await page.locator('#ss-spell-apply').click();
      spell = { shown, minHeight, editor: await page.locator('#desc').inputValue(),
                overlayGone: (await page.locator('#ss-spell-overlay').count()) === 0 };
      // A chat message, then INSERT -- only if the dialog exists to type in.
      if (opened && opened.present) {
      await page.locator('#btn-ai-assist').click();
      await page.locator('#ai-assist-input').fill('Make it shorter.');
      await page.locator('#ai-assist-send').click();
      await page.locator('#ai-assist-messages .ai-msg-ai').waitFor({ timeout: 5000 }).catch(() => {});
      const said = await page.locator('#ai-assist-messages .ai-msg').evaluateAll((els) => els.map((e) => [e.className, e.textContent]));
      const dump = page.locator('#ai-assist-dump');
      const dumpShown = await dump.isVisible();
      await page.locator('#desc').evaluate((el) => { el.setSelectionRange(el.value.length, el.value.length); });
      if (dumpShown) await dump.click();
      chat = { said, dumpShown, editor: await page.locator('#desc').inputValue() };
      }
    }
    out = { width: Number(width), hasButton, before, opened, closed, spell, chat, aiCalls, errors, foreign };
  } catch (e) {
    out = { error: String(e && e.stack ? e.stack : e) };
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(out));
})();
// ===== SNAPSMACK EOF =====
