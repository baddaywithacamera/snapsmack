const { chromium } = require('playwright');
const fs = require('fs');
const pairs = [
  ['body', 'body', 'body'],
  ['page box', '#page', '#stanley-page'],
  ['header', '#masthead', '#stanley-header'],
  ['site title', '.site-title', '.site-title-text'],
  ['site title link', '.site-title a', '.site-title'],
  ['nav bar', '#nav-container', '.stanley-2024-nav'],
  ['nav link', '.nav-menu > li > a', '.stanley-2024-menu > li > a'],
  ['content column', '#primary', '#stanley-content'],
  ['post card', '#post-summaries article', '.stanley-post-summary'],
  ['post image', '#post-summaries article img', '.stanley-post-summary img'],
  ['post category', '#post-summaries .category-badge', '.stanley-2024-feed-categories a'],
  ['current nav link', '.nav-menu > li.current-menu-item > a, .nav-menu > li.current_page_item > a', '.stanley-2024-menu > li.current-menu-item > a'],
  ['post title', '#post-summaries .entry-title', '.summary-title'],
  ['post title link', '#post-summaries .entry-title a', '.summary-title a'],
  ['post text', '#post-summaries .entry-content p', '.summary-excerpt'],
  ['post footer', '#post-summaries .entry-footer', '.stanley-2024-feed-meta'],
  ['post meta item', '#post-summaries .post-meta li', '.stanley-2024-feed-byline time'],
  ['read more', '#post-summaries .entry-footer a, #post-summaries .more-link', '.stanley-2024-feed-more'],
  ['sidebar', '#secondary, aside.widget-area, .sidebar', '#stanley-sidebar'],
  ['sidebar heading', '#secondary .widget-title, aside .widget-title, .widget h2, .widget h3', '#stanley-sidebar h2'],
  ['sidebar link', '#secondary .widget a, aside .widget a', '#stanley-sidebar .widget a'],
  ['footer', '#colophon, footer.site-footer', '#stanley-footer'],
];
const props = ['text-decoration-line','display','font-family','font-size','font-weight','line-height','letter-spacing','text-transform','text-align','color','background-color','background-image','padding','margin','border-top','border-bottom','border-radius','box-shadow'];
(async () => {
  const [refUrl, stanUrl, outFile] = process.argv.slice(2);
  const browser = await chromium.launch();
  const result = {};
  for (const width of [1440, 1024, 768]) {
    for (const [side, url] of [['ref', refUrl], ['stanley', stanUrl]]) {
      const ctx = await browser.newContext({ viewport: { width, height: 900 } });
      const page = await ctx.newPage();
      if (side === 'stanley' && process.env.SKIN_DIR) {
        for (const f of ['other-side.css', 'style.css']) {
          await page.route('**/skins/stanley/' + f + '*', (route) => route.fulfill({ contentType: 'text/css', body: fs.readFileSync(process.env.SKIN_DIR + '/' + f, 'utf8') }));
        }
      }
      await page.goto(url, { waitUntil: 'load', timeout: 60000 });
      await page.waitForTimeout(1500);
      if (side === 'stanley') {
        await page.keyboard.press('Control+Shift+F');
        await page.waitForSelector('dialog.ss-crossover-box[open]', { timeout: 5000 });
        await page.fill('.ss-crossover-input', 'FAUXLIVIA');
        await page.press('.ss-crossover-input', 'Enter');
        await page.waitForTimeout(3500);
        result[`crossed-${width}`] = await page.evaluate(() => document.body.classList.contains('stanley-other-side-active'));
      }
      await page.screenshot({ path: outFile.replace('.json', `-${side}-${width}.png`), fullPage: false });
      result[`${side}-${width}`] = await page.evaluate(({ pairs, props, side }) => {
        const out = {};
        for (const [name, refSel, stanSel] of pairs) {
          const el = [...document.querySelectorAll(side === 'ref' ? refSel : stanSel)].find((e) => { const r = e.getBoundingClientRect(); const cs = getComputedStyle(e); return cs.display !== 'none' && r.width > 0; });
          if (!el) { out[name] = null; continue; }
          const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); const o = { x: Math.round(r.left), y: Math.round(r.top + scrollY), w: Math.round(r.width), h: Math.round(r.height) };
          for (const p of props) o[p] = cs.getPropertyValue(p).slice(0, 120);
          o.text = (el.innerText || '').trim().slice(0, 40);
          out[name] = o;
        }
        return out;
      }, { pairs, props, side });
      await ctx.close();
    }
  }
  await browser.close();
  fs.writeFileSync(outFile, JSON.stringify(result, null, 1));
  console.log('crossed', result['crossed-1440'], result['crossed-768']);
})();
