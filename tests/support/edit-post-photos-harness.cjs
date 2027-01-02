// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// Driven by tests/edit-post-keeps-its-cover-real-install-regression.php, which
// builds the throwaway site. Opens Edit Post as the owner and works its photo
// strip the way a person does, then prints one JSON object.
//
//   node edit-post-photos-harness.cjs <base-url> <photo-id> <width> <folder> <step>...
//   steps: remove:N  add:FILE  front:N  measure  save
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
      } else if (what === 'front') {
        const dataTransfer = await page.evaluateHandle(() => new DataTransfer());
        const moved = await cards.nth(+value).elementHandle();
        await moved.dispatchEvent('dragstart', { dataTransfer });
        await cards.nth(0).dispatchEvent('drop', { dataTransfer });
        await moved.dispatchEvent('dragend', { dataTransfer });
      }
      else if (what === 'measure') result.measured = await measure(page);
      else if (what === 'save') await Promise.all([page.waitForNavigation(), page.click('.master-update-btn')]);
    }
  } catch (e) { result.error = String(e); }
  console.log(JSON.stringify(result));
  await browser.close();
})();
// ===== SNAPSMACK EOF =====
