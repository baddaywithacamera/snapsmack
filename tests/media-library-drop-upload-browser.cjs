// SNAPSMACK_EOF_HEADER
// SS-1151, Codex 13226: on the Media Library, accepting the scale-down offer
// for a DROPPED photo produced zero upload requests. The box has always said
// "drag & drop here", but the page had no drop handler. This drives the REAL
// drop-zone markup (cut from smack-media.php at test time, so it cannot drift)
// with the REAL Media Library engine and the REAL scale-down engine in
// Chromium, and counts the upload requests the page actually sends.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const media = fs.readFileSync('assets/js/ss-engine-media-library.js', 'utf8');
const scaledown = fs.readFileSync('assets/js/ss-engine-upload-scaledown.js', 'utf8');
const pagePhp = fs.readFileSync('smack-media.php', 'utf8');

// The upload box exactly as the page prints it: progress bar + drop zone.
const start = pagePhp.indexOf('<div class="progress-container" id="p-container">');
const zoneAt = pagePhp.indexOf('id="drop-zone"', start);
const end = pagePhp.indexOf('</div>', pagePhp.indexOf('id="file-input"', zoneAt)) + '</div>'.length;
assert.ok(start > 0 && zoneAt > start && end > zoneAt, 'found the upload box in smack-media.php');
const box = pagePhp.slice(start, end);
assert.ok(!box.includes('<?'), 'the cut markup is plain HTML');
assert.ok(box.includes('data-snap-scaledown'), 'and the drop zone is marked for the scale-down');

const page = `<!doctype html><html><head><meta name="snapsmack-image-limits" content='{"maxEdge":4000,"maxPixels":16000000}'>
<script src="/scaledown.js"></script></head><body>${box}<script src="/media.js"></script></body></html>`;

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const p = await browser.newPage();
    const posts = [];
    await p.route('https://admin.test/**', async r => {
      const req = r.request();
      const path = new URL(req.url()).pathname;
      if (path === '/scaledown.js') return r.fulfill({ contentType: 'application/javascript', body: scaledown });
      if (path === '/media.js') return r.fulfill({ contentType: 'application/javascript', body: media });
      if (req.method() === 'POST') {
        posts.push(req.postDataBuffer() || Buffer.alloc(0));
        return r.fulfill({ contentType: 'application/json', body: '{"status":"success"}' });
      }
      return r.fulfill({ contentType: 'text/html', body: page });
    });
    await p.goto('https://admin.test/smack-media.php');
    // The engine reloads the page after a successful upload; keep the count.
    const dialogs = [];
    p.on('dialog', d => { dialogs.push(d.message()); d.accept(); });

    const drop = async (w, h, name) => p.evaluate(async ([w, h, name]) => {
      const c = document.createElement('canvas'); c.width = w; c.height = h;
      c.getContext('2d').fillStyle = '#336699'; c.getContext('2d').fillRect(0, 0, w, h);
      const blob = await new Promise(res => c.toBlob(res, 'image/jpeg', 0.8));
      const dt = new DataTransfer(); dt.items.add(new File([blob], name, { type: 'image/jpeg' }));
      const label = document.getElementById('file-name-display');   // a child of the zone, as a real drop lands
      label.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: dt }));
      label.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: dt }));
    }, [w, h, name]);

    // 1. dragover is accepted (preventDefault), or the browser would refuse the drop.
    const accepted = await p.evaluate(() => {
      const dt = new DataTransfer();
      const ev = new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: dt });
      document.getElementById('drop-zone').dispatchEvent(ev);
      return ev.defaultPrevented;
    });
    assert.equal(accepted, true, 'the drop zone accepts a drag (dragover default prevented)');

    // 2. A 24 MP drop: one offer, accepted, ONE upload request carrying a 4000 px file.
    // The engine reloads the page after a successful upload; a marker on the
    // old page tells us when that reload has finished (navigating ourselves
    // would race it).
    await p.evaluate(() => { window.__beforeUpload = true; });
    await drop(6000, 4000, 'big-drop.jpg');
    for (let i = 0; i < 100 && posts.length === 0; i++) await new Promise(r => setTimeout(r, 100));
    assert.equal(dialogs.length, 1, 'the oversized drop gets the scale-down offer');
    assert.equal(posts.length, 1, 'THE FAULT: accepting the offer now sends exactly one upload request (it sent zero)');
    const body = posts[0].toString('latin1');
    assert.match(body, /name="file"; filename="big-drop\.jpg"/, 'as the "file" field the server reads, under its own name');
    const jpegAt = body.indexOf('\xFF\xD8');
    const sof = body.indexOf('\xFF\xC0', jpegAt);
    const height = (body.charCodeAt(sof + 5) << 8) | body.charCodeAt(sof + 6);
    const width = (body.charCodeAt(sof + 7) << 8) | body.charCodeAt(sof + 8);
    assert.equal(Math.max(width, height), 4000, 'and the uploaded file is the scaled one, 4000 px on the long side');
    console.log('PASS media library drop: 24 MP photo offered, one upload of the 4000 px file');

    // 3. A small drop: no offer, one upload of the original bytes.
    await p.waitForFunction(() => !window.__beforeUpload && document.readyState === 'complete'
      && !!document.getElementById('file-name-display'), null, { timeout: 15000 });
    const before = posts.length;
    await drop(1200, 800, 'small-drop.jpg');
    for (let i = 0; i < 100 && posts.length === before; i++) await new Promise(r => setTimeout(r, 100));
    assert.equal(dialogs.length, 1, 'no offer for a photo within the limits');
    assert.equal(posts.length, before + 1, 'and it is uploaded once');
    assert.match(posts[before].toString('latin1'), /filename="small-drop\.jpg"/);
    console.log('PASS media library drop: small photo uploaded once, no prompt');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
