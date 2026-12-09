const { chromium } = require('playwright');
(async () => {
  const [base, out] = process.argv.slice(2);
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1440, height: 900 } });
  await p.goto(base + '/'); await p.waitForLoadState('load');
  await p.evaluate(() => [...document.querySelectorAll('.summary-thumb')].slice(0, 3).forEach((a) => { a.className = 'summary-thumb summary-thumb-square'; }));
  await p.evaluate(() => Promise.all([...document.images].map((i) => i.decode().catch(() => {}))));
  const r = await p.evaluate(() => [...document.querySelectorAll('.summary-thumb-square img')].slice(0, 2).map((img) => ({ img: Math.round(img.getBoundingClientRect().left), w: Math.round(img.getBoundingClientRect().width), text: Math.round(img.closest('.stanley-post-summary').querySelector('.summary-title').getBoundingClientRect().left) })));
  console.log(JSON.stringify(r));
  await p.screenshot({ path: out });
  await b.close();
})();
