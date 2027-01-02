// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// Driven by tests/edit-post-keeps-its-cover-real-install-regression.php, which
// builds the throwaway site. Opens Edit Post as the owner and works its photo
// strip the way a person does, then prints one JSON object.
//
//   node edit-post-photos-harness.cjs <base-url> <photo-id> <width> <folder> <step>...
//   steps: remove:N  add:FILE  front:N  move:N,M  cover (says which card shows it)  measure  save
//          gram (the new-post page)  stage:FILE  first:N  ai (the AI hashtags button)
//          solo (the single-photo page)  choose:FILE
//          slow (the next AI answer waits)  caption (press its AI button)  answer (let it come)
const path = require('path');
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

const [base, photo, width, folder, ...steps] = process.argv.slice(2);

const measure = (page) => page.evaluate(() => ({
  cards: [...document.querySelectorAll('.ce-strip-item')].map((card) => {
    const square = card.querySelector('.ce-thumb-wrap').getBoundingClientRect();
    const img = card.querySelector('.ce-thumb').getBoundingClientRect();
    const button = card.querySelector('.ce-remove-btn').getBoundingClientRect();
    return {
      card: card.getBoundingClientRect().width, square: square.width, ratio: img.width / img.height,
      inside: img.left >= square.left - 1 && img.right <= square.right + 1 && img.top >= square.top - 1 && img.bottom <= square.bottom + 1,
      removable: button.width > 0 && button.left >= square.left && button.right <= square.right && button.top >= square.top,
    };
  }),
  sideways: document.documentElement.scrollWidth > innerWidth + 1,
}));

(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await (await browser.newContext({ viewport: { width: +width, height: 1000 } })).newPage();
  const result = { errors: [] };
  page.on('pageerror', (e) => result.errors.push(String(e)));
  page.on('dialog', (d) => d.accept());
  // The site's AI address is answered here, so nothing reaches a provider.
  // Each answer says which photo was sent, by its colour and its name.
  result.ai = [];
  let slow = false; let release = () => {};
  const spark = (field) => page.locator(`.ss-ai-field:has(${field}) .ss-ai-spark, ${field} ~ .ss-ai-spark`).first();
  await page.route('**/smack-ai-assist.php*', async (route) => {
    const form = route.request().postData() || '';
    const field = (name) => (new RegExp(`name="${name}"\\r\\n\\r\\n([^\\r]*)`).exec(form) || [])[1] || '';
    const red = await page.evaluate(async (src) => {
      const img = new Image(); img.src = src; await img.decode();
      const c = document.createElement('canvas'); c.width = c.height = 1;
      c.getContext('2d').drawImage(img, 0, 0, 1, 1);
      return c.getContext('2d').getImageData(0, 0, 1, 1).data[0];
    }, field('image'));
    result.ai.push({ red, name: field('filename') });
    const nth = result.ai.length;
    if (slow) { slow = false; await new Promise((go) => { release = go; }); }
    await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, tags: `#photo${nth}`, caption: `words${nth}` }) });
  });
  try {
    await page.goto(base + 'fixture-sign-in.php');
    await page.goto(`${base}smack-edit.php?id=${photo}`);
    await page.waitForSelector('#ce-strip .ce-strip-item');
    for (const step of steps) {
      const [what, value] = step.split(':');
      const cards = page.locator('.ce-strip-item');
      if (what === 'remove') await cards.nth(+value).locator('.ce-remove-btn').dispatchEvent('click');
      else if (what === 'add') {
        const had = await cards.count();
        if (await page.locator('#ce-add-zone').isHidden()) await page.click('#ce-add-toggle');
        await page.setInputFiles('#ce-file-input', path.join(folder, value));
        await page.waitForFunction((n) => {
          const all = document.querySelectorAll('.ce-strip-item');
          return all.length === n + 1 && all[n].querySelector('.ce-thumb').naturalWidth > 0;
        }, had);
      } else if (what === 'cover') {
        (result.cover ||= []).push(await page.evaluate(() => [...document.querySelectorAll('.ce-strip-item')]
          .flatMap((card, n) => (card.querySelector('.ce-cover-badge')?.getBoundingClientRect().width ? [n] : []))));
      } else if (what === 'front' || what === 'move') {
        const [from, to] = what === 'front' ? [value, 0] : value.split(',');
        const dataTransfer = await page.evaluateHandle(() => new DataTransfer());
        const moved = await cards.nth(+from).elementHandle();
        await moved.dispatchEvent('dragstart', { dataTransfer });
        await cards.nth(+to).dispatchEvent('drop', { dataTransfer });
        await moved.dispatchEvent('dragend', { dataTransfer });
      }
      else if (what === 'gram') {
        await page.goto(`${base}smack-post-gram.php`);
        await page.waitForSelector('#gp-file-input', { state: 'attached' });
      } else if (what === 'stage') {
        const had = await page.locator('#gp-strip .cp-strip-item').count();
        await page.setInputFiles('#gp-file-input', path.join(folder, value));
        await page.waitForFunction((n) => document.querySelectorAll('#gp-strip .cp-strip-item').length === n + 1, had);
      } else if (what === 'first') {
        for (let n = +value; n > 0; n--) await page.locator('#gp-strip .cp-strip-item').nth(n).locator('[data-move="-1"]').click();
      } else if (what === 'ai') {
        const button = spark('input[name="tags"]');
        await button.click();
        await page.waitForFunction((b) => !b.classList.contains('is-working'), await button.elementHandle());
        (result.said ||= []).push(await page.evaluate(() => ({
          tags: document.querySelector('input[name="tags"]').value,
          status: [...document.querySelectorAll('.ss-ai-spark-status')].map((e) => e.textContent).join(''),
        })));
      } else if (what === 'solo') {
        await page.goto(`${base}smack-post-solo.php`);
        await page.waitForSelector('#post-file-input', { state: 'attached' });
      } else if (what === 'choose') await page.setInputFiles('#post-file-input', path.join(folder, value));
      else if (what === 'slow') slow = true;
      else if (what === 'caption') {
        const sent = result.ai.length;
        await spark('textarea[name="desc"]').click();
        for (let i = 0; i < 100 && result.ai.length === sent; i++) await page.waitForTimeout(50);
      } else if (what === 'answer') {
        release();
        await page.waitForFunction(() => !document.querySelector('.ss-ai-spark.is-working'));
        result.fields = await page.evaluate(() => ({
          caption: document.querySelector('textarea[name="desc"]').value, tags: document.querySelector('input[name="tags"]').value,
          status: [...document.querySelectorAll('.ss-ai-spark-status')].map((e) => e.textContent).join(''),
        }));
      } else if (what === 'measure') result.measured = await measure(page);
      else if (what === 'save') await Promise.all([page.waitForNavigation(), page.click('.master-update-btn')]);
    }
  } catch (e) { result.error = String(e); }
  console.log(JSON.stringify(result));
  await browser.close();
})();
// ===== SNAPSMACK EOF =====
