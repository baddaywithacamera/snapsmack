// SNAPSMACK_EOF_HEADER: preserve the final EOF marker.
//
// SS-1817. A SMACKTALK post page asks for the display-size photograph, and
// the lightbox opens the original.
//
// Sean's report (5 Dec 2026, STANLEY on 1015D): the photograph in a single
// post loaded the full-size original from img_uploads/YYYY/MM/. Ingest has
// always written a 900px display file beside it (thumbs/a_). 0fe260c19 taught
// the parser to serve that file for a full-size post photograph, but only on
// a skin whose manifest declared prefer_display_size_post_images, and only
// STANLEY did. Live, TILEZ still sent the 1900px original to a 746 CSS px
// column.
//
// EXECUTED, NOT READ: every SMACKTALK skin's post is produced by the REAL
// snapsmack_smacktalk_single() from a sqlite post, printed by the skin's own
// layout.php (tests/support/render-smacktalk-post-photo.php), and opened in
// Chromium at 1920, 1440 and 1024 (TELEGRAM, a phone skin, also at 390). The
// test reads the NETWORK LOG for which photograph files the page fetched, the
// natural width of what was painted against the CSS width it was painted at,
// then clicks the photograph and checks the original is what the viewer loads.
//
// Each photograph is a real PNG of a stated pixel size, because the parser
// reads the display file's width from its header: a 1900 x 1267 landscape and
// a 1267 x 1900 portrait, each with the 900px-long-side derivative ingest
// writes (900 x 600 and 600 x 900).
//
// THE PORTRAIT KEEPS ITS ORIGINAL, on purpose. Its display file is 600px
// wide and every one of these columns paints it at 680-800 CSS px, so serving
// it there enlarges the photograph -- which STANLEY's opt-in had been doing.
// The parser takes the display file only when it is the full display width.
//
// Set SS1817_TABLE=1 to print the per-skin measurement table.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const zlib = require('node:zlib');
const { execFileSync } = require('node:child_process');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const root = path.join(__dirname, '..');
const token = 'ss1817-' + process.pid + '-' + Date.now();
const mediaRel = 'img_uploads/' + token;
const mediaDir = path.join(root, mediaRel);
const outDir = fs.mkdtempSync(path.join(os.tmpdir(), 'ss1817-'));
const uploadsCreated = !fs.existsSync(path.join(root, 'img_uploads'));

// A solid grey RGB PNG of w x h, built by hand: no image library needed.
function png(w, h, grey) {
  const crcTable = Array.from({ length: 256 }, (_, n) => {
    let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0;
  });
  const crc = (buf) => { let c = 0xffffffff; for (const b of buf) c = crcTable[(c ^ b) & 0xff] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
  const chunk = (type, data) => {
    const len = Buffer.alloc(4); len.writeUInt32BE(data.length);
    const body = Buffer.concat([Buffer.from(type, 'ascii'), data]);
    const sum = Buffer.alloc(4); sum.writeUInt32BE(crc(body));
    return Buffer.concat([len, body, sum]);
  };
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  const row = Buffer.alloc(1 + w * 3, grey); row[0] = 0;
  const raw = Buffer.concat(Array.from({ length: h }, () => row));
  return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    chunk('IHDR', ihdr), chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}
const PHOTOS = {
  'photo-land.png': png(1900, 1267, 0x77), 'thumbs/a_photo-land.png': png(900, 600, 0x77),
  'photo-port.png': png(1267, 1900, 0x99), 'thumbs/a_photo-port.png': png(600, 900, 0x99),
};
const PHONE_SKINS = new Set(['telegram', 'photogram']);
const DESKTOP = [[1920, 1080], [1440, 900], [1024, 768]];

const contentType = (p) => p.endsWith('.png') ? 'image/png' : p.endsWith('.js') ? 'application/javascript'
  : p.endsWith('.css') ? 'text/css' : p.endsWith('.html') ? 'text/html' : 'application/octet-stream';

let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); };

(async () => {
  fs.mkdirSync(path.join(mediaDir, 'thumbs'), { recursive: true });
  for (const [rel, body] of Object.entries(PHOTOS)) fs.writeFileSync(path.join(mediaDir, rel), body);
  const browser = await chromium.launch({ headless: true });
  const rows = [];
  try {
    const index = JSON.parse(execFileSync('php', [path.join('tests', 'support', 'render-smacktalk-post-photo.php'),
      outDir, mediaRel], { cwd: root, encoding: 'utf8' }));
    ok(index.length >= 6, `every SMACKTALK skin rendered a post (${index.map(p => p.skin).join(', ')})`);

    for (const { skin, file, version } of index) {
      const sizes = PHONE_SKINS.has(skin) ? [[390, 844], ...DESKTOP] : DESKTOP;
      for (const [w, h] of sizes) {
        const context = await browser.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: 1 });
        const page = await context.newPage();
        const fetched = [];
        await page.route('http://site.test/**', async (route) => {
          const url = new URL(route.request().url());
          const rel = decodeURIComponent(url.pathname).replace(/^\/+/, '');
          let local = null;
          if (/^[a-z0-9-]+--single\.html$/.test(rel)) local = path.join(outDir, rel);
          else if (/^(assets|skins|img_uploads)\//.test(rel) && !rel.includes('..')) local = path.join(root, rel);
          if (rel.startsWith(mediaRel + '/')) fetched.push(rel.slice(mediaRel.length + 1));
          if (!local || !fs.existsSync(local)) return route.fulfill({ status: 404, body: '' });
          return route.fulfill({ contentType: contentType(local), body: fs.readFileSync(local) });
        });
        await page.route(/^(?!http:\/\/site\.test\/)/, (route) => route.abort());
        await page.goto('http://site.test/' + file, { waitUntil: 'load' });
        await page.waitForTimeout(150);

        const photos = await page.$$eval('img[data-lightbox-src]', (imgs) => imgs.map((img) => {
          const r = img.getBoundingClientRect();
          return { src: img.currentSrc || img.src, natural: img.naturalWidth, shown: Math.round(r.width),
            lightbox: img.getAttribute('data-lightbox-src') };
        }));
        const bodyPhotos = photos.filter(p => /photo-(land|port)\.png$/.test(p.lightbox || ''));
        ok(bodyPhotos.length === 2, `${skin} ${w}: both post photographs are on the page and bound to the lightbox`);
        const before = [...fetched];

        // Open the first photograph the way a reader does.
        const first = await page.$('img[data-lightbox-src$="photo-land.png"]');
        await first.scrollIntoViewIfNeeded();
        await first.click();
        await page.waitForTimeout(250);
        const viewer = await page.evaluate(() => {
          const o = document.getElementById('ss-lightbox-overlay');
          const img = o && o.querySelector('img');
          return { open: !!(o && getComputedStyle(o).display !== 'none'), src: img ? img.src : '' };
        });
        await context.close();

        for (const p of bodyPhotos) {
          const name = p.lightbox.split('/').pop();
          rows.push({ skin, version, width: w, photo: name.includes('land') ? 'landscape' : 'portrait',
            served: p.src.split('/').slice(-2).join('/').replace(/^[^/]*ss1817-[^/]*\//, ''),
            natural: p.natural, shown: p.shown,
            originalBeforeClick: before.includes(name),
            viewerOpensOriginal: name === 'photo-land.png' ? (viewer.open && viewer.src.endsWith('/photo-land.png')) : null });
        }
      }
    }

    if (process.env.SS1817_TABLE) {
      console.log('skin | version | viewport | photo | file served | natural px | shown CSS px | original fetched before click | viewer opens original');
      for (const r of rows) console.log([r.skin, r.version, r.width, r.photo, r.served, r.natural, r.shown,
        r.originalBeforeClick ? 'YES' : 'no', r.viewerOpensOriginal === null ? '-' : (r.viewerOpensOriginal ? 'yes' : 'NO')].join(' | '));
    }

    for (const r of rows.filter(r => r.photo === 'landscape')) {
      ok(!r.originalBeforeClick,
        `${r.skin} ${r.width}px: the post page does not fetch the landscape original before the lightbox is opened (served ${r.served})`);
      ok(r.served === 'thumbs/a_photo-land.png', `${r.skin} ${r.width}px: the landscape photograph is the display-size file`);
      ok(r.viewerOpensOriginal === true, `${r.skin} ${r.width}px: the lightbox opens the original`);
    }
    for (const r of rows.filter(r => r.photo === 'portrait')) {
      ok(r.served === 'photo-port.png',
        `${r.skin} ${r.width}px: the portrait keeps its original, because its 600px display file would be enlarged (served ${r.served})`);
    }
    // NO VISIBLE QUALITY DROP is the ticket's third condition. A desktop skin
    // that paints a photograph wider than its display file at DPR 1 would be
    // enlarging it; that would make this default wrong for that skin.
    for (const r of rows.filter(r => !(PHONE_SKINS.has(r.skin) && r.width < 768))) {
      ok(r.shown <= r.natural,
        `${r.skin} ${r.width}px: the ${r.photo} display file (${r.natural}px) is not enlarged (painted at ${r.shown} CSS px)`);
    }
    console.log(`PASS ${checks} checks: every SMACKTALK post page serves the display-size photograph and the lightbox opens the original (SS-1817)`);
  } finally {
    await browser.close();
    fs.rmSync(mediaDir, { recursive: true, force: true });
    if (uploadsCreated) { try { fs.rmdirSync(path.join(root, 'img_uploads')); } catch (e) { /* not empty: leave it */ } }
    fs.rmSync(outDir, { recursive: true, force: true });
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
