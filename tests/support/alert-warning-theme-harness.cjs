// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
//
// SS-2160. Driven by tests/alert-warning-follows-admin-theme-real-install-regression.php,
// which builds a throwaway site on a real MariaDB and signs the owner in.
//
// Opens one admin page in Chromium and reports, for every drawn warning box
// (.alert-warning), the colours the owner SEES: the box's own background and
// border, the background actually behind its words (the box composited over
// every ancestor), the colour of every piece of its text, and the contrast
// between them. Also reports the admin theme's --accent and the text colour
// of the element the box sits in.
//
//   node alert-warning-theme-harness.cjs <base-url> <width> <page.php>
//   prints one JSON object.
const { chromium } = require('../../tools/browser-tests/runtime.cjs');

const [base, width, pageName, selectorArg] = process.argv.slice(2);
const alertSelector = selectorArg || '.alert-warning';

const read = (page, sel) => page.evaluate((boxSelector) => {
  // Any CSS colour string -> [r, g, b, a] with r,g,b in 0..255.
  const parse = (s) => {
    s = String(s || '').trim();
    let m = s.match(/^rgba?\(\s*([\d.]+)[ ,]+([\d.]+)[ ,]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)$/);
    if (m) return [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : (m[4].endsWith('%') ? parseFloat(m[4]) / 100 : +m[4])];
    m = s.match(/^color\(srgb\s+([\d.e-]+)\s+([\d.e-]+)\s+([\d.e-]+)(?:\s*\/\s*([\d.]+%?))?\s*\)$/);
    if (m) return [m[1] * 255, m[2] * 255, m[3] * 255, m[4] === undefined ? 1 : (m[4].endsWith('%') ? parseFloat(m[4]) / 100 : +m[4])];
    return null;
  };
  // A colour value resolved the way the browser resolves it on an element.
  const resolve = (value) => {
    const probe = document.createElement('span');
    probe.style.color = value; // a throwaway element, removed at once
    document.body.appendChild(probe);
    const out = getComputedStyle(probe).color;
    probe.remove();
    return out;
  };
  const over = (top, under) => {
    const a = top[3] + under[3] * (1 - top[3]);
    if (a === 0) return [0, 0, 0, 0];
    return [0, 1, 2].map((i) => (top[i] * top[3] + under[i] * under[3] * (1 - top[3])) / a).concat([a]);
  };
  // What is painted behind an element: its background over every ancestor's,
  // over the white canvas.
  const behind = (el) => {
    const layers = [];
    for (let n = el; n && n.nodeType === 1; n = n.parentElement) layers.push(parse(getComputedStyle(n).backgroundColor) || [0, 0, 0, 0]);
    let painted = [255, 255, 255, 1];
    for (let i = layers.length - 1; i >= 0; i--) painted = over(layers[i], painted);
    return painted;
  };
  const lum = (c) => {
    const ch = c.slice(0, 3).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
    return 0.2126 * ch[0] + 0.7152 * ch[1] + 0.0722 * ch[2];
  };
  const contrast = (fg, bg) => {
    const f = over(fg, bg);
    const a = lum(f), b = lum(bg);
    return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
  };
  const drawn = (el) => {
    const r = el.getBoundingClientRect();
    const s = getComputedStyle(el);
    return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none' && Number(s.opacity) > 0;
  };
  const theme = [...document.querySelectorAll('link[href*="/adminthemes/"]')]
    .map((l) => (l.href.match(/\/adminthemes\/([a-z0-9-]+)\//) || [])[1]).find(Boolean) || '';
  const accentRaw = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
  const accent = parse(resolve(accentRaw));
  const boxes = [...document.querySelectorAll(boxSelector)].filter(drawn).map((box) => {
    const s = getComputedStyle(box);
    const ground = behind(box);
    // Every element in the box that holds words of its own.
    const texts = [box, ...box.querySelectorAll('*')].filter((el) => drawn(el)
      && [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim() !== ''))
      .map((el) => {
        const fg = parse(getComputedStyle(el).color);
        const bg = behind(el);
        return { tag: el.tagName.toLowerCase(), colour: getComputedStyle(el).color,
          contrast: Math.round(contrast(fg, bg) * 100) / 100,
          // Unrounded, for the 4.5:1 check (Muse 21230: 4.496 must not round up to pass).
          contrastRaw: contrast(fg, bg) };
      });
    const r = box.getBoundingClientRect();
    return {
      id: box.id || '', text: box.innerText.replace(/\s+/g, ' ').trim().slice(0, 80),
      background: s.backgroundColor, backgroundRgba: parse(s.backgroundColor),
      ground: ground.map((v) => Math.round(v)),
      borderTop: parse(s.borderTopColor), borderLeft: parse(s.borderLeftColor),
      borderTopWidth: parseFloat(s.borderTopWidth), borderLeftWidth: parseFloat(s.borderLeftWidth),
      colour: s.color, parentColour: box.parentElement ? getComputedStyle(box.parentElement).color : '',
      borderContrast: Math.round(contrast(parse(s.borderLeftColor), behind(box.parentElement || box)) * 100) / 100,
      texts, overflow: box.scrollWidth > box.clientWidth + 1, left: r.left, right: r.right,
    };
  });
  return { theme, accentRaw, accent, boxes, viewport: window.innerWidth };
}, sel);

(async () => {
  const browser = await chromium.launch({ headless: true });
  let out;
  try {
    const context = await browser.newContext({ viewport: { width: Number(width), height: 1000 } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e && e.message ? e.message : e)));
    await page.goto(base + 'fixture-sign-in.php');
    await page.goto(base + pageName, { waitUntil: 'load' });
    await page.waitForTimeout(150);
    out = await read(page, alertSelector);
    out.errors = errors;
    out.page = pageName;
    // Optional evidence: SS2160_SHOT_DIR=<dir> keeps a screenshot of every
    // drawn box in the part of the page it sits in.
    if (process.env.SS2160_SHOT_DIR) {
      const boxes = page.locator('.alert-warning:visible');
      for (let i = 0; i < await boxes.count(); i++) {
        const box = boxes.nth(i);
        const holder = box.locator('xpath=ancestor::*[contains(concat(" ",normalize-space(@class)," ")," box ")][1]');
        const target = (await holder.count()) ? holder : box;
        const tag = (process.env.SS2160_SHOT_TAG || '') + `${out.theme || 'theme'}-${width}-${pageName.replace(/\.php$/, '')}-${i + 1}.png`;
        await target.screenshot({ path: require('node:path').join(process.env.SS2160_SHOT_DIR, tag) });
      }
    }
  } catch (e) {
    out = { error: String(e && e.stack ? e.stack : e) };
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(out));
})();
// ===== SNAPSMACK EOF =====
