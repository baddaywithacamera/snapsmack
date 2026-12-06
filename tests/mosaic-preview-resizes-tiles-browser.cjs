// SNAPSMACK_EOF_HEADER
// SS-1796 pieces 2 and 7: in the CMS mosaic editor, Make larger / Make smaller
// on a preview tile changes that photo's size, as COLD SNAP's
// resize_preview_row does (tools/coldsnap/coldsnap_qt/mode_take.py:2365), and
// SAVE MOSAIC sends the sizes and the mirrored sections the editor holds.
//
// Runs the REAL assets/js/smack-mosaic-editor.js and the REAL
// ss-engine-mosaic.js in Chromium. The route below stands in for
// smack-mosaics.php: like core/parser.php it puts each posted weight on its
// photograph in data-mosaic, so the measured tile sizes are the engine's own.
// What the real server does with the fields is proved separately, on MariaDB,
// by mosaic-editor-saves-sizes-and-mirrors-regression.php.
//
// The mosaic starts as COLD SNAP left it: photo 13 large (weight 2) and
// photos 11 and 12 mirrored. A NEGATIVE CONTROL runs the editor as it was
// before this change and must show no resize control and send no sizes.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const root = path.resolve(__dirname, '..');
const EDITOR = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-mosaic-editor.js'), 'utf8');
const ENGINE = fs.readFileSync(path.join(root, 'assets', 'js', 'ss-engine-mosaic.js'), 'utf8');
const CSS = fs.readFileSync(path.join(root, 'assets', 'css', 'ss-engine-mosaic.css'), 'utf8');
// The editor as it stood at v0.7.1018D, before pieces 2 and 7.
const OLD_EDITOR = require('node:child_process')
  .execFileSync('git', ['show', 'v0.7.1018D:assets/js/smack-mosaic-editor.js'], { cwd: root, encoding: 'utf8' });

const PHOTOS = { 11: [1200, 800], 12: [1200, 800], 13: [1200, 800], 14: [1200, 800] };
const svg = (w, h, c) => `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}"><rect width="${w}" height="${h}" fill="${c}"/></svg>`;
const esc = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;');

const page = () => `<!doctype html><html><head><style>${CSS}</style></head><body>
<input id="mosaic-title" value="Test"><input id="mosaic-gap" value="4">
<select id="mosaic-emphasis"><option value="natural" selected>natural</option></select>
<select id="mosaic-layout"><option value="asymmetric" selected>asymmetric</option><option value="masonry">masonry</option></select>
<div id="emphasis-wrap"></div><span id="mosaic-shortcode"></span><div id="mosaic-selected"></div>
<div id="asset-picker"></div><div id="asset-picker-grid"></div><span id="picker-count"></span>
<input type="checkbox" id="picker-hide-used"><select id="picker-scope"><option value="all">all</option></select><input id="picker-search">
<p id="mosaic-preview-status"></p><span id="mosaic-save-status"></span><button id="mosaic-save-btn" onclick="saveMosaic()">SAVE</button>
<div id="mosaic-preview" style="width:900px;position:relative"></div>
<script src="/engine.js"></script>
<script src="/editor.js" data-base="/" data-mosaic-id="14" data-post-id="0"
  data-selected-ids="[11,12,13,14]" data-focus-positions="{}"
  data-mosaic-weights="${esc(JSON.stringify({ 13: 2 }))}" data-mosaic-mirrors="${esc(JSON.stringify([[11, 12]]))}"></script>
</body></html>`;

let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const open = async (editorSource) => {
      const p = await browser.newPage({ viewport: { width: 1200, height: 1100 } });
      const posts = [];
      await p.route('https://cms.test/**', async (r) => {
        const u = new URL(r.request().url());
        if (u.pathname === '/engine.js') return r.fulfill({ contentType: 'text/javascript', body: ENGINE });
        if (u.pathname === '/editor.js') return r.fulfill({ contentType: 'text/javascript', body: editorSource });
        const m = u.pathname.match(/^\/img(\d+)\.svg$/);
        if (m) { const [w, h] = PHOTOS[m[1]]; return r.fulfill({ contentType: 'image/svg+xml', body: svg(w, h, '#' + m[1] + '6644') }); }
        if (u.pathname === '/smack-mosaics.php' && r.request().method() === 'POST') {
          const body = Object.fromEntries(new URLSearchParams(r.request().postData() || ''));
          posts.push(body);
          if (body.action === 'list_assets') {
            return r.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, images: Object.keys(PHOTOS).map(id => ({ id: Number(id), asset_name: 'p' + id, asset_path: 'img' + id + '.svg' })), extra: [] }) });
          }
          if (body.action === 'preview_mosaic') {
            const ids = JSON.parse(body.asset_ids);
            const weights = body.mosaic_weights ? JSON.parse(body.mosaic_weights) : { 13: 2 };
            const data = ids.map(id => Object.assign({ id, src: '/img' + id + '.svg', width: PHOTOS[id][0], height: PHOTOS[id][1], alt: 'p' + id },
              weights[id] ? { weight: weights[id] } : {}));
            const html = `<!doctype html><html><body><div style="width:900px"><div class="snap-mosaic" data-gap="4" data-emphasis="natural" data-mosaic='${JSON.stringify(data)}'></div></div></body></html>`;
            return r.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, html }) });
          }
          if (body.action === 'save_mosaic') return r.fulfill({ contentType: 'application/json', body: '{"ok":true,"id":14,"shortcode":"[mosaic:14]"}' });
          return r.fulfill({ contentType: 'application/json', body: '{"ok":true}' });
        }
        return r.fulfill({ contentType: 'text/html', body: page() });
      });
      await p.goto('https://cms.test/smack-mosaics.php?edit=14');
      await p.waitForFunction(() => document.querySelectorAll('#mosaic-preview .mosaic-item').length === 4, null, { timeout: 10000 });
      await p.waitForTimeout(150);
      return { p, posts };
    };
    const area = (p, id) => p.$eval(`#mosaic-preview .mosaic-item img[data-asset-id="${id}"]`, img => {
      const b = img.closest('.mosaic-item').getBoundingClientRect(); return Math.round(b.width * b.height);
    });
    const press = async (p, id, label) => {
      // Mark the tiles on screen; the new preview has drawn when none of them is left.
      await p.evaluate(() => document.querySelectorAll('#mosaic-preview .mosaic-item').forEach(t => t.dataset.stale = '1'));
      await p.click(`#mosaic-preview .mosaic-item:has(img[data-asset-id="${id}"]) button[aria-label="${label}"]`);
      await p.waitForFunction(() => !document.querySelector('#mosaic-preview .mosaic-item[data-stale]')
        && document.querySelectorAll('#mosaic-preview .mosaic-item').length === 4, null, { timeout: 10000 });
      await p.waitForTimeout(150);
    };
    const lastPreview = (posts) => posts.filter(b => b.action === 'preview_mosaic').pop();
    const save = async (p, posts) => {
      await p.click('#mosaic-save-btn');
      await p.waitForFunction(() => document.getElementById('mosaic-save-status').dataset.state === 'saved', null, { timeout: 10000 });
      return posts.filter(b => b.action === 'save_mosaic').pop();
    };

    // ── NEGATIVE CONTROL: the editor before this change ──
    let s = await open(OLD_EDITOR);
    ok(await s.p.$('#mosaic-preview button[aria-label="Make larger"]') === null, 'CONTROL: the former editor offers no Make larger');
    let sent = await save(s.p, s.posts);
    ok(!('mosaic_weights' in sent) && !('mosaic_mirrors' in sent), 'CONTROL: and its save sends no sizes or mirrors');
    await s.p.close();

    // ── THE CHANGE ──
    s = await open(EDITOR);
    const { p, posts } = s;
    ok((await p.$$('#mosaic-preview button[aria-label="Make larger"]')).length === 4
       && (await p.$$('#mosaic-preview button[aria-label="Make smaller"]')).length === 4,
      'every tile has Make larger and Make smaller, in COLD SNAP\'s words');
    ok(JSON.parse(lastPreview(posts).mosaic_weights)[13] === 2, 'the size set on the desktop is in the first preview request');

    // Untouched, a save hands back exactly what the desktop stored.
    sent = await save(p, posts);
    ok(sent.mosaic_weights === '{"13":2}' && sent.mosaic_mirrors === '[[11,12]]',
      `an untouched save sends the desktop's sizes and mirrors back unchanged (${sent.mosaic_weights} ${sent.mosaic_mirrors})`);

    // The steps, exactly as resize_preview_row takes them: up through 1 to 2
    // and no further, down through normal (no entry) to -1 and no further.
    const w11 = () => JSON.parse(lastPreview(posts).mosaic_weights)[11];
    const a11 = await area(p, 11);
    await press(p, 11, 'Make larger');
    ok(w11() === 1, 'Make larger asks for a preview with photo 11 at size 1');
    await press(p, 11, 'Make larger');
    ok(w11() === 2, 'Make larger again: size 2');
    // MEASURED. The engine (the same one COLD SNAP previews with) honours a
    // size only where the block has room for it: in this four-landscape
    // mosaic sizes 1 and -1 leave the tiles as they were, and size 2 takes
    // photo 11 to the full width. So size 2 is what is measured here.
    const b11 = await area(p, 11);
    ok(b11 > a11 * 2, `and the engine draws photo 11 at size 2 much larger (${a11} -> ${b11} px²)`);
    await press(p, 11, 'Make larger');
    ok(w11() === 2, 'and it stops at 2, as COLD SNAP clamps');
    await press(p, 11, 'Make smaller');
    ok(w11() === 1, 'Make smaller: back to 1');
    await press(p, 11, 'Make smaller');
    ok(w11() === undefined, 'Make smaller: normal, which is no entry at all, as COLD SNAP pops it');
    ok(await area(p, 11) === a11, 'and photo 11 is drawn exactly as it was before any change');
    await press(p, 11, 'Make smaller');
    ok(w11() === -1, 'Make smaller: -1');
    await press(p, 11, 'Make smaller');
    ok(w11() === -1, 'and it stops at -1');

    // The save carries the sizes; a swap that breaks the mirror drops it.
    sent = await save(p, posts);
    ok(sent.mosaic_weights === '{"11":-1,"13":2}', `SAVE MOSAIC sends the sizes (${sent.mosaic_weights})`);
    ok(sent.mosaic_mirrors === '[[11,12]]', 'and the mirror, still a contiguous run');
    await p.evaluate(() => window.swapPreviewTiles(1, 2));
    await p.waitForTimeout(400);
    sent = await save(p, posts);
    ok(sent.mosaic_mirrors === '[]', `after a swap breaks 11,12 apart, the mirror is not sent, as COLD SNAP's mirror_positions (${sent.mosaic_mirrors})`);
    ok(sent.mosaic_weights === '{"11":-1,"13":2}', 'and each size stays with its photograph, not its position');
    await p.close();
  } finally {
    await browser.close();
  }
  console.log(`SS-1796: Make larger / Make smaller and saved sizes (${checks} checks)`);
})().catch(e => { console.error(e); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
