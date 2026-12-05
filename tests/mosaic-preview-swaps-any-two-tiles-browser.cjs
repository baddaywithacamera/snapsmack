// SNAPSMACK_EOF_HEADER
// SS-1796: in the CMS mosaic editor, dragging one preview tile onto another
// swaps them WHATEVER THEIR SIZES, as COLD SNAP's preview does
// (tools/coldsnap/coldsnap_qt/mode_take.py:338-343 emits the swap for any two
// tiles; swap_rows, :2317, swaps the two positions and nothing else).
//
// Runs the REAL assets/js/smack-mosaic-editor.js and the REAL
// ss-engine-mosaic.js in Chromium, with smack-mosaics.php answered by the
// route below. The drag is real pointer input on the rendered tiles. A
// negative control puts the editor's former same-size refusal back and must
// refuse the same drag, so the fixture is shown to reach the fault.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const root = path.resolve(__dirname, '..');
const EDITOR = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-mosaic-editor.js'), 'utf8');
const ENGINE = fs.readFileSync(path.join(root, 'assets', 'js', 'ss-engine-mosaic.js'), 'utf8');
const CALL = 'window.swapPreviewTiles(selectedIndex(source), selectedIndex(target));';
assert.ok(EDITOR.includes(CALL), 'the preview drop hands both tiles to swapPreviewTiles');
// The pre-SS-1796 drop handler body, as it stood at 902be7572.
const OLD_EDITOR = EDITOR.replace(CALL, `var first = selectedIndex(source);
                var second = selectedIndex(target);
                if (first < 0 || second < 0 || first === second) return;
                var a = source.getBoundingClientRect();
                var b = target.getBoundingClientRect();
                if (Math.abs(a.width - b.width) > 2 || Math.abs(a.height - b.height) > 2) {
                    document.getElementById('mosaic-preview-status').textContent = 'Choose a tile of the same size to swap.';
                    return;
                }
                [selectedIds[first], selectedIds[second]] = [selectedIds[second], selectedIds[first]];
                renderSelected();
                updatePreview();`);

// Three photographs: one portrait among landscapes gives tiles of different sizes.
const PHOTOS = { 11: [1200, 800], 12: [800, 1200], 13: [1200, 800] };
const svg = (w, h, c) => `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}"><rect width="${w}" height="${h}" fill="${c}"/></svg>`;

const page = (ids) => `<!doctype html><html><body>
<input id="mosaic-title" value="Test"><input id="mosaic-gap" value="4">
<select id="mosaic-emphasis"><option value="natural" selected>natural</option></select>
<select id="mosaic-layout"><option value="" selected>auto</option></select>
<div id="emphasis-wrap"></div><input id="mosaic-shortcode"><div id="mosaic-selected"></div>
<div id="asset-picker"></div><div id="asset-picker-grid"></div><span id="picker-count"></span>
<input type="checkbox" id="picker-hide-used"><select id="picker-scope"><option value="all">all</option></select><input id="picker-search">
<p id="mosaic-preview-status"></p><div id="mosaic-preview" style="width:900px;position:relative"></div>
<script src="/engine.js"></script>
<script src="/editor.js" data-base="/" data-mosaic-id="14" data-post-id="0" data-selected-ids="${JSON.stringify(ids)}" data-focus-positions="{}"></script>
</body></html>`;

let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const run = async (editorSource) => {
      const p = await browser.newPage({ viewport: { width: 1200, height: 1000 } });
      const previews = [];
      await p.route('https://cms.test/**', async (r) => {
        const u = new URL(r.request().url());
        if (u.pathname === '/engine.js') return r.fulfill({ contentType: 'text/javascript', body: ENGINE });
        if (u.pathname === '/editor.js') return r.fulfill({ contentType: 'text/javascript', body: editorSource });
        const m = u.pathname.match(/^\/img(\d+)\.svg$/);
        if (m) { const [w, h] = PHOTOS[m[1]]; return r.fulfill({ contentType: 'image/svg+xml', body: svg(w, h, '#' + m[1] + '6644') }); }
        if (u.pathname === '/smack-mosaics.php' && r.request().method() === 'POST') {
          const body = new URLSearchParams(r.request().postData() || '');
          if (body.get('action') === 'list_assets') {
            return r.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, images: Object.keys(PHOTOS).map(id => ({ id: Number(id), asset_name: 'p' + id, asset_path: 'img' + id + '.svg' })), extra: [] }) });
          }
          if (body.get('action') === 'preview_mosaic') {
            const ids = JSON.parse(body.get('asset_ids'));
            previews.push(ids);
            const data = ids.map(id => ({ id, src: '/img' + id + '.svg', width: PHOTOS[id][0], height: PHOTOS[id][1], alt: 'p' + id }));
            const html = `<!doctype html><html><body><div style="width:900px"><div class="snap-mosaic" data-gap="4" data-emphasis="natural" data-mosaic='${JSON.stringify(data)}'></div></div></body></html>`;
            return r.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, html }) });
          }
          return r.fulfill({ contentType: 'application/json', body: '{"ok":true}' });
        }
        return r.fulfill({ contentType: 'text/html', body: page([11, 12, 13]) });
      });
      await p.goto('https://cms.test/smack-mosaics.php?edit=14');
      await p.waitForFunction(() => document.querySelectorAll('#mosaic-preview .mosaic-item').length === 3, null, { timeout: 10000 });
      await p.$eval('#mosaic-preview', e => e.scrollIntoView({ block: 'start' }));
      await p.waitForTimeout(100);
      const tiles = await p.$$eval('#mosaic-preview .mosaic-item', els => els.map(e => {
        const b = e.getBoundingClientRect();
        return { id: Number(e.querySelector('img').dataset.assetId), x: b.x + b.width / 2, y: b.y + b.height / 2, w: Math.round(b.width), h: Math.round(b.height) };
      }));
      // Two tiles whose sizes differ by more than the old 2px tolerance.
      let pair = null;
      for (const a of tiles) for (const b of tiles) {
        if (!pair && a.id !== b.id && (Math.abs(a.w - b.w) > 2 || Math.abs(a.h - b.h) > 2)) pair = [a, b];
      }
      const before = previews.length;
      await p.mouse.move(pair[0].x, pair[0].y); await p.mouse.down();
      await p.mouse.move(pair[1].x, pair[1].y, { steps: 5 }); await p.mouse.up();
      await p.waitForTimeout(400);
      const status = await p.textContent('#mosaic-preview-status');
      const last = previews[previews.length - 1];
      await p.close();
      return { pair, before, after: previews.length, last, status, tiles };
    };

    let r = await run(OLD_EDITOR);
    ok(r.pair !== null, `the preview has two tiles of different sizes (${r.tiles.map(t => t.id + ':' + t.w + 'x' + t.h).join(', ')})`);
    ok(r.after === r.before && /same size/.test(r.status),
      `CONTROL: the former editor refuses that drag ("${r.status.trim()}") and asks for no new preview`);

    r = await run(EDITOR);
    const [a, b] = r.pair;
    const expected = [11, 12, 13].map(id => id === a.id ? b.id : id === b.id ? a.id : id);
    ok(r.after === r.before + 1, 'THE FIX: the same drag asks for a new preview');
    ok(JSON.stringify(r.last) === JSON.stringify(expected),
      `and the two photographs trade places, every other one staying put (${JSON.stringify(r.last)}, expected ${JSON.stringify(expected)})`);
    ok(!/same size/.test(r.status), 'with no "same size" refusal');
  } finally {
    await browser.close();
  }
  console.log(`SS-1796: a preview drag swaps any two tiles (${checks} checks)`);
})().catch(e => { console.error(e); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
