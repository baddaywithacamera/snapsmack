// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-1802. Driven by tests/solo-appearance-real-install-regression.php, which
// builds a throwaway site, saves Solo Image Appearance through its real form
// and hands this file the solo photo pages to open.
//
// Opens each page in Chromium and reports what a visitor's browser computed
// for the elements named in the case: whether each one is drawn, its box, and
// the computed value of the CSS properties asked for. Geometry and computed
// style, not markup.
//
//   node solo-appearance-harness.cjs <cases.json>
//   cases.json: [{ id, url, width, height, probes: [{ name, selector, props: [] }] }]
//   prints one JSON object { id: { status, probes: { name: { found, drawn, width, height, classes, props } }, error } }
const fs = require('node:fs');
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

(async () => {
  const cases = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  const out = {};
  const browser = await chromium.launch({ headless: true });
  try {
    for (const c of cases) {
      const context = await browser.newContext({ viewport: { width: c.width, height: c.height || 900 } });
      try {
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
        const response = await page.goto(c.url, { waitUntil: 'load', timeout: 30000 });
        await page.waitForTimeout(400);
        const probes = await page.evaluate((list) => {
          const result = {};
          for (const p of list) {
            const el = document.querySelector(p.selector);
            if (!el) { result[p.name] = { found: false, drawn: false }; continue; }
            const cs = getComputedStyle(el);
            const r = el.getBoundingClientRect();
            const props = {};
            for (const name of p.props || []) props[name] = cs.getPropertyValue(name).trim();
            result[p.name] = {
              found: true,
              drawn: cs.display !== 'none' && cs.visibility !== 'hidden' && r.width > 0 && r.height > 0,
              width: Math.round(r.width),
              height: Math.round(r.height),
              classes: el.className && typeof el.className === 'string' ? el.className : '',
              props,
            };
          }
          return result;
        }, c.probes || []);
        out[c.id] = { status: response ? response.status() : 0, probes };
        if (errors.length) out[c.id].error = errors.join(' | ').slice(0, 300);
      } catch (e) {
        out[c.id] = { error: String(e && e.message ? e.message : e).slice(0, 300) };
      } finally {
        await context.close();
      }
    }
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(out));
})().catch((e) => { process.stdout.write(JSON.stringify({ __harness_error: String(e && e.stack ? e.stack : e) })); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
