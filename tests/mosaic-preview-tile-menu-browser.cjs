// SNAPSMACK_EOF_HEADER
// SS-1796 piece 3: right-click a tile in the CMS mosaic editor's preview for
// COLD SNAP's own photo commands -- Move this image earlier / later, Make
// larger / smaller, Exclude this image -- each enabled under COLD SNAP's own
// condition (tools/coldsnap/coldsnap_qt/canvas.py add_mosaic_photo_actions).
// Move is copied from move_preview_row (mode_take.py:2326): the photo trades
// places with its neighbour, one step, never past either end.
//
// Runs the REAL editor and the REAL ss-engine-mosaic.js in Chromium; the
// route stands in for smack-mosaics.php as in the resize test. A NEGATIVE
// CONTROL runs the editor as committed before this change (db25a681) and must
// show no menu.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const root = path.resolve(__dirname, '..');
const EDITOR = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-mosaic-editor.js'), 'utf8');
const ENGINE = fs.readFileSync(path.join(root, 'assets', 'js', 'ss-engine-mosaic.js'), 'utf8');
const CSS = fs.readFileSync(path.join(root, 'assets', 'css', 'ss-engine-mosaic.css'), 'utf8');
// The editor as committed before this change (pieces 2 and 7, db25a681).
const OLD_EDITOR = require('node:child_process')
  .execFileSync('git', ['show', 'db25a681a:assets/js/smack-mosaic-editor.js'], { cwd: root, encoding: 'utf8' });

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

    const menuFor = async (p, id) => {
      await p.click(`#mosaic-preview .mosaic-item:has(img[data-asset-id="${id}"]) img`, { button: 'right' });
      await p.waitForTimeout(100);
      return p.$$eval('.mosaic-tile-menu button', bs => bs.map(b => (b.disabled ? '-' : '+') + b.textContent));
    };
    const choose = async (p, label) => {
      await p.evaluate(() => document.querySelectorAll('#mosaic-preview .mosaic-item').forEach(t => t.dataset.stale = '1'));
      await p.click(`.mosaic-tile-menu button:text-is("${label}")`);
      await p.waitForFunction(() => !document.querySelector('#mosaic-preview .mosaic-item[data-stale]')
        && document.querySelectorAll('#mosaic-preview .mosaic-item').length > 0, null, { timeout: 10000 });
      await p.waitForTimeout(150);
    };
    const order = (posts) => JSON.parse(lastPreview(posts).asset_ids);

    // ── NEGATIVE CONTROL: the editor before this change ──
    let s = await open(OLD_EDITOR);
    ok((await menuFor(s.p, 12)).length === 0, 'CONTROL: the former editor shows no tile menu on right-click');
    await s.p.close();

    // ── THE CHANGE ──
    s = await open(EDITOR);
    const { p, posts } = s;
    let items = await menuFor(p, 12);
    ok(JSON.stringify(items) === JSON.stringify(['+Move this image earlier', '+Move this image later', '+Make larger', '+Make smaller', '+Exclude this image']),
      `right-click lists COLD SNAP's commands in COLD SNAP's order (${items.join(' | ')})`);
    await p.keyboard.press('Escape');
    ok(await p.$('.mosaic-tile-menu') === null, 'Escape closes the menu');

    items = await menuFor(p, 11);
    ok(items[0] === '-Move this image earlier' && items[1] === '+Move this image later',
      'on the first photo, Move earlier is offered but disabled');
    await p.keyboard.press('Escape');
    items = await menuFor(p, 14);
    ok(items[1] === '-Move this image later' && items[0] === '+Move this image earlier',
      'on the last photo, Move later is disabled');
    await p.keyboard.press('Escape');

    await menuFor(p, 12);
    await choose(p, 'Move this image later');
    ok(JSON.stringify(order(posts)) === '[11,13,12,14]', `Move this image later: 12 trades places with 13 (${JSON.stringify(order(posts))})`);
    await menuFor(p, 12);
    await choose(p, 'Move this image earlier');
    ok(JSON.stringify(order(posts)) === '[11,12,13,14]', 'Move this image earlier puts it back');

    await menuFor(p, 14);
    await choose(p, 'Make larger');
    ok(JSON.parse(lastPreview(posts).mosaic_weights)[14] === 1, 'Make larger from the menu sets photo 14 to size 1');

    await menuFor(p, 13);
    await choose(p, 'Exclude this image');
    ok(JSON.stringify(order(posts)) === '[11,12,14]', 'Exclude this image takes photo 13 out of the mosaic');

    await p.click('#mosaic-preview .mosaic-item img', { button: 'right' });
    await p.waitForTimeout(100);
    await p.mouse.click(5, 5);
    ok(await p.$('.mosaic-tile-menu') === null, 'a click elsewhere closes the menu');
    await p.close();
  } finally {
    await browser.close();
  }
  console.log(`SS-1796: the tile menu (${checks} checks)`);
})().catch(e => { console.error(e); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
