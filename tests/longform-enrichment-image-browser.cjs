// SNAPSMACK_EOF_HEADER
// SS-1811 (PM 13331, option B): the long-form editor's AI fill buttons read
// the post's own photo. Sean's report: "Choose an image first" on a post that
// had a bucket photo and an image in the body (someshitifound). The engine
// only knew the new-post file picker and the solo edit page's fixed image, and
// the long-form page has neither.
//
// This runs the REAL ss-engine-ai-enrichment.js and the REAL resolver (cut
// from smack-post-long-editor.js at test time) in Chromium against the
// long-form editor's own element ids, clicks the tags fill button, and checks
// which photo the request carried.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const engine = fs.readFileSync('assets/js/ss-engine-ai-enrichment.js', 'utf8');
const editor = fs.readFileSync('assets/js/smack-post-long-editor.js', 'utf8');
const start = editor.indexOf('window.snapsmackAiImageUrl = function () {');
const end = editor.indexOf('\n};', start) + 3;
assert.ok(start > 0 && end > start, 'the resolver is in smack-post-long-editor.js');
const resolver = editor.slice(start, end);

const longPhp = fs.readFileSync('smack-post-long.php', 'utf8');
for (const id of ['long-cover-image-id', 'long-cover-preview', 'lc-cover-img', 'long-tags']) {
  assert.ok(longPhp.includes(`id="${id}"`), `smack-post-long.php still has #${id}`);
}
assert.ok(editor.includes("getElementById('bucket-selected')"), 'the editor still renders #bucket-selected');
assert.ok(fs.readFileSync('assets/js/smack-longform-image-blocks.js', 'utf8').includes("getElementById('long-image-block-list')"),
  'the body image blocks still render into #long-image-block-list');

// Three distinguishable same-origin photos: solid red, green and blue (8 x 8, made with Pillow).
const PNG = {
  cover: 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEklEQVR4nGP8z4AdMOEQH6QSAM1BAQ/oQeJvAAAAAElFTkSuQmCC',
  bucket: 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAE0lEQVR4nGNk+M+AFTBhFx6sEgDMQgEPMsBb2QAAAABJRU5ErkJggg==',
  body: 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAFElEQVR4nGNkYPjPgA0wYRUdtBIAy0MBD1YkjLoAAAAASUVORK5CYII=',
};

const page = (o) => `<!doctype html><html><body>
<input type="text" name="tags" id="long-tags">
<input type="hidden" name="featured_image_id" id="long-cover-image-id" value="${o.cover ? '42' : ''}">
<div id="long-cover-preview">${o.cover ? '<img src="/img/cover-thumb.png" alt="">' : ''}</div>
<div id="long-cover-crop-wrap"><img id="lc-cover-img" src="${o.cover ? '/img/cover.png' : ''}" alt=""></div>
<div id="bucket-selected">${o.bucket ? '<div><img src="/img/bucket.png" alt=""></div>' : '<p class="dim">Nothing in the bucket yet.</p>'}</div>
<div id="long-image-blocks"><div id="long-image-block-list">${o.body ? '<div><img src="/img/body.png" alt=""></div>' : ''}</div></div>
<script>${resolver}</script>
<script src="/engine.js"></script>
</body></html>`;

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const run = async (o) => {
      const p = await browser.newPage();
      const sent = [];
      await p.route('https://admin.test/**', async r => {
        const url = new URL(r.request().url());
        if (url.pathname === '/engine.js') return r.fulfill({ contentType: 'application/javascript', body: engine });
        if (url.pathname.startsWith('/img/')) {
          const which = url.pathname.includes('cover') ? 'cover' : url.pathname.includes('bucket') ? 'bucket' : 'body';
          return r.fulfill({ contentType: 'image/png', body: Buffer.from(PNG[which], 'base64') });
        }
        if (url.pathname.endsWith('smack-ai-assist.php')) {
          sent.push(r.request().postData() || '');
          return r.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, tags: '#rust #gate' }) });
        }
        return r.fulfill({ contentType: 'text/html', body: page(o) });
      });
      await p.goto('https://admin.test/smack-post-long.php');
      await p.waitForSelector('#long-tags ~ .ss-ai-spark, .ss-ai-field .ss-ai-spark', { timeout: 5000 });
      await p.click('.ss-ai-spark');
      await p.waitForTimeout(1500);
      const status = await p.evaluate(() => (document.querySelector('.ss-ai-spark-status') || {}).textContent || '');
      const tags = await p.$eval('#long-tags', el => el.value);
      // The colour of the photo the engine drew, read back from the posted JPEG.
      let colour = null;
      if (sent[0]) {
        const m = /data:image\/jpeg;base64,([A-Za-z0-9+\/=%]+)/.exec(decodeURIComponent(sent[0]));
        if (m) {
          colour = await p.evaluate(async b64 => {
            const img = new Image(); img.src = 'data:image/jpeg;base64,' + b64; await img.decode();
            const c = document.createElement('canvas'); c.width = c.height = 1;
            c.getContext('2d').drawImage(img, 0, 0, 1, 1);
            return Array.from(c.getContext('2d').getImageData(0, 0, 1, 1).data.slice(0, 3));
          }, m[1]);
        }
      }
      await p.close();
      return { sent, status, tags, colour };
    };
    const nearest = (rgb) => {
      const ref = { cover: [255, 0, 0], bucket: [0, 255, 0], body: [0, 0, 255] };
      let best = '', d = Infinity;
      for (const [k, v] of Object.entries(ref)) {
        const dd = v.reduce((s, x, i) => s + (x - rgb[i]) ** 2, 0);
        if (dd < d) { d = dd; best = k; }
      }
      return best;
    };

    let r = await run({ cover: false, bucket: true, body: true });
    assert.equal(r.sent.length, 1, "SEAN'S CASE: a bucket photo and a body image, no cover -- the request is made");
    assert.ok(!/Choose an image first/.test(r.status), 'and it no longer says "Choose an image first"');
    assert.equal(nearest(r.colour), 'bucket', 'the first bucket photo is the one sent');
    assert.equal(r.tags, '#rust #gate', 'and the tags field is filled from the reply');
    console.log('PASS bucket + body, no cover: the bucket photo is used and tags fill');

    r = await run({ cover: true, bucket: true, body: true });
    assert.equal(nearest(r.colour), 'cover', 'with a cover chosen, the cover is used');
    console.log('PASS cover chosen: the cover is used');

    r = await run({ cover: false, bucket: false, body: true });
    assert.equal(nearest(r.colour), 'body', 'with only a body image, that image is used');
    console.log('PASS body image only: it is used');

    r = await run({ cover: false, bucket: false, body: false });
    assert.equal(r.sent.length, 0, 'no photo anywhere: no request is made');
    assert.match(r.status, /Choose an image first/, 'and the honest message is still shown');
    console.log('PASS no photo anywhere: no request, the message stands');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
