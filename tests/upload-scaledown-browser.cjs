// SNAPSMACK_EOF_HEADER
// SS-1151 (Sean, 5 Dec 2026): a photo over 4000 px on the long side (or 16 MP)
// is offered a scale-down IN THE BROWSER before upload, or left out; JPEG
// EXIF and ICC are kept with Orientation set to 1. Runs the real engine in
// Chromium against a page whose own handlers record what they receive, the
// way the admin upload forms do, through both a file picker and a drop zone.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const engine = fs.readFileSync('assets/js/ss-engine-upload-scaledown.js', 'utf8');

// A minimal big-endian EXIF APP1: Make = "TESTCAM", Orientation = 6 (rotated).
function exifApp1() {
  const tiff = Buffer.alloc(46);
  tiff.write('MM', 0, 'ascii'); tiff.writeUInt16BE(42, 2); tiff.writeUInt32BE(8, 4);
  tiff.writeUInt16BE(2, 8);
  tiff.writeUInt16BE(0x010F, 10); tiff.writeUInt16BE(2, 12); tiff.writeUInt32BE(8, 14); tiff.writeUInt32BE(38, 18);
  tiff.writeUInt16BE(0x0112, 22); tiff.writeUInt16BE(3, 24); tiff.writeUInt32BE(1, 26); tiff.writeUInt16BE(6, 30);
  tiff.writeUInt32BE(0, 34);
  tiff.write('TESTCAM\0', 38, 'ascii');
  const body = Buffer.concat([Buffer.from('Exif\0\0', 'binary'), tiff]);
  const head = Buffer.from([0xFF, 0xE1, 0, 0]); head.writeUInt16BE(body.length + 2, 2);
  return Buffer.concat([head, body]);
}
// A stand-in ICC profile segment with a marker the test can look for.
function iccApp2() {
  const body = Buffer.concat([Buffer.from('ICC_PROFILE\0', 'binary'), Buffer.from([1, 1]), Buffer.from('ORIGINAL-PROFILE-'.repeat(30), 'ascii')]);
  const head = Buffer.from([0xFF, 0xE2, 0, 0]); head.writeUInt16BE(body.length + 2, 2);
  return Buffer.concat([head, body]);
}
function withExif(jpeg) { return Buffer.concat([jpeg.subarray(0, 2), exifApp1(), iccApp2(), jpeg.subarray(2)]); }
function iccSegments(buf) {
  const out = [];
  for (let i = 2; i + 4 < buf.length && buf[i] === 0xFF;) {
    const m = buf[i + 1], len = buf.readUInt16BE(i + 2);
    if (m === 0xDA) break;
    if (m === 0xE2 && buf.toString('binary', i + 4, i + 16) === 'ICC_PROFILE\0') out.push(buf.toString('binary', i + 18, i + 2 + len));
    i += 2 + len;
  }
  return out;
}
function readExif(buf) {
  for (let i = 2; i + 4 < buf.length && buf[i] === 0xFF;) {
    const m = buf[i + 1], len = buf.readUInt16BE(i + 2);
    if (m === 0xE1 && buf.toString('binary', i + 4, i + 10) === 'Exif\0\0') {
      const t = i + 10, ifd = t + buf.readUInt32BE(t + 4), n = buf.readUInt16BE(ifd);
      const out = {};
      for (let e = 0; e < n; e++) {
        const p = ifd + 2 + e * 12, tag = buf.readUInt16BE(p);
        if (tag === 0x0112) out.orientation = buf.readUInt16BE(p + 8);
        if (tag === 0x010F) out.make = buf.toString('ascii', t + buf.readUInt32BE(p + 8), t + buf.readUInt32BE(p + 8) + 7);
      }
      return out;
    }
    if (m === 0xDA) break;
    i += 2 + len;
  }
  return null;
}

const page = `<!doctype html><html><head><meta name="snapsmack-image-limits" content='{"maxEdge":4000,"maxPixels":16000000}'>
<script src="/engine.js"></script></head><body>
<input type="file" id="pick" accept="image/*" multiple><input type="file" id="logo" name="site_logo_file"><div id="zone" style="width:300px;height:200px">drop</div>
<script>
window.received = [];
async function record(source, files) {
  const out = [];
  for (const f of files) {
    let b = { width: 0, height: 0 };
    try { b = await createImageBitmap(f); } catch (e) { /* an SVG File may not decode here; record it anyway */ }
    out.push({ source, name: f.name, type: f.type, size: f.size, w: b.width, h: b.height,
      b64: btoa(String.fromCharCode(...new Uint8Array(await f.slice(0, 65536).arrayBuffer()))) });
  }
  window.received.push(out);
}
document.getElementById('pick').addEventListener('change', e => record('picker', e.target.files));
document.getElementById('logo').addEventListener('change', e => window.received.push(Array.from(e.target.files).map(f => ({ source: 'logo', name: f.name, type: f.type, size: f.size }))));
document.getElementById('zone').addEventListener('drop', e => { e.preventDefault(); record('drop', e.dataTransfer.files); });
</script></body></html>`;

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const p = await browser.newPage();
    await p.route('https://admin.test/**', r => {
      const path = new URL(r.request().url()).pathname;
      if (path === '/engine.js') return r.fulfill({ contentType: 'application/javascript', body: engine });
      return r.fulfill({ contentType: 'text/html', body: page });
    });
    await p.goto('https://admin.test/smack-post-solo.php');
    const makeJpeg = (w, h) => p.evaluate(async ([w, h]) => {
      const c = document.createElement('canvas'); c.width = w; c.height = h;
      const g = c.getContext('2d'); g.fillStyle = '#336699'; g.fillRect(0, 0, w, h); g.fillStyle = '#fff'; g.fillRect(0, 0, w / 2, h / 3);
      const blob = await new Promise(res => c.toBlob(res, 'image/jpeg', 0.8));
      return Array.from(new Uint8Array(await blob.arrayBuffer()));
    }, [w, h]).then(a => Buffer.from(a));
    const big = withExif(await makeJpeg(6000, 4000));      // Orientation 6: upright it is 4000 x 6000
    const small = withExif(await makeJpeg(3000, 2000));
    const dialogs = [];
    let answer = true;
    p.on('dialog', d => { dialogs.push(d.message()); answer ? d.accept() : d.dismiss(); });
    const waitFor = n => p.waitForFunction(n => window.received.length >= n, n);

    // 1. Picker, accept: the page receives the scaled photo, never the big one.
    await p.setInputFiles('#pick', { name: 'big.jpg', mimeType: 'image/jpeg', buffer: big });
    await waitFor(1);
    let got = (await p.evaluate(() => window.received[0]))[0];
    assert.equal(dialogs.length, 1, 'one offer for the oversized photo');
    assert.match(dialogs[0], /4000 x 6000 \(24\.0 MP\)/, 'the offer names the photo\'s upright size');
    assert.ok(/^[\x00-\x7F]*$/.test(dialogs[0]), 'in plain ASCII, so a server that sends no charset cannot garble it');
    assert.match(dialogs[0], /camera details \(EXIF\) are kept; colours are saved in the browser's standard colour space \(sRGB\)/, 'and says what a JPEG keeps');
    assert.equal(Math.max(got.w, got.h), 4000, 'THE RULING: the page receives the photo at 4000 px on the long side');
    assert.equal(got.w, 2667, 'upright and in proportion (2667 x 4000)');
    assert.ok(got.size < big.length, 'smaller than the original');
    const ex = readExif(Buffer.from(got.b64, 'base64'));
    assert.ok(ex && ex.make === 'TESTCAM', 'the original EXIF is carried into the scaled file');
    assert.equal(ex.orientation, 1, 'with Orientation set to 1, because the pixels are already upright');
    const icc = iccSegments(Buffer.from(got.b64, 'base64'));
    assert.ok(icc.length <= 1, 'at most ONE colour profile in the scaled file (Codex 13209 found two)');
    assert.ok(!icc.some(p => p.includes('ORIGINAL-PROFILE')), 'and never the original profile, which no longer describes the converted pixels');
    console.log('PASS picker: 24 MP photo offered, scaled to 2667x4000, EXIF kept, Orientation 1');

    // 2. Picker, cancel: the photo is left out.
    answer = false;
    await p.setInputFiles('#pick', { name: 'big2.jpg', mimeType: 'image/jpeg', buffer: big });
    await waitFor(2);
    assert.equal((await p.evaluate(() => window.received[1])).length, 0, 'cancelled: the page receives no file');
    assert.equal(await p.evaluate(() => document.getElementById('pick').files.length), 0, 'and the picker is emptied');
    console.log('PASS picker cancel: photo left out');

    // 3. A photo within the limits is untouched and asks nothing.
    answer = true;
    const before = dialogs.length;
    await p.setInputFiles('#pick', { name: 'small.jpg', mimeType: 'image/jpeg', buffer: small });
    await waitFor(3);
    got = (await p.evaluate(() => window.received[2]))[0];
    assert.equal(dialogs.length, before, 'no offer for a photo within the limits');
    assert.equal(got.size, small.length, 'and the page receives the original bytes, unchanged');
    console.log('PASS within limits: no prompt, original file');

    // 4. Drop zone, accept.
    await p.evaluate(async b64 => {
      const bytes = Uint8Array.from(atob(b64), c => c.charCodeAt(0));
      const dt = new DataTransfer(); dt.items.add(new File([bytes], 'dropped.jpg', { type: 'image/jpeg' }));
      document.getElementById('zone').dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: dt }));
    }, big.toString('base64'));
    await waitFor(4);
    got = (await p.evaluate(() => window.received[3]))[0];
    assert.equal(got.source, 'drop');
    assert.equal(Math.max(got.w, got.h), 4000, 'a dropped oversized photo also reaches the page scaled to 4000');
    assert.equal(await p.evaluate(() => window.received.length), 4, 'the page saw the drop once, not the original as well');
    console.log('PASS drop zone: scaled before the page saw it, once');

    // 5. Not display photos (Codex 13209): SVG and GIF, and the branding picker.
    const promptsBefore = dialogs.length;
    const bigSvg = Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" width="9000" height="6000"><rect width="9000" height="6000"/></svg>');
    await p.setInputFiles('#pick', { name: 'logo.svg', mimeType: 'image/svg+xml', buffer: bigSvg });
    await waitFor(5);
    let r = await p.evaluate(() => window.received[4]);
    assert.equal(dialogs.length, promptsBefore, 'an SVG gets no photo offer');
    assert.equal(r.length, 1, 'and is handed on');
    assert.equal(r[0].type, 'image/svg+xml', 'still an SVG, not turned into JPEG bytes');
    const bigPngForLogo = await p.evaluate(async () => {
      const c = document.createElement('canvas'); c.width = 6000; c.height = 1000;
      const blob = await new Promise(res => c.toBlob(res, 'image/png'));
      return Array.from(new Uint8Array(await blob.arrayBuffer()));
    }).then(a => Buffer.from(a));
    await p.setInputFiles('#logo', { name: 'masthead.png', mimeType: 'image/png', buffer: bigPngForLogo });
    await waitFor(6);
    r = await p.evaluate(() => window.received[5]);
    assert.equal(dialogs.length, promptsBefore, 'the masthead logo picker gets no photo offer, even for a 6000 px PNG');
    assert.equal(r[0].size, bigPngForLogo.length, 'and its file is untouched');
    console.log('PASS scope: SVG and the branding logo picker are left alone');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
