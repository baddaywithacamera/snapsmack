// SNAPSMACK_EOF_HEADER
// Branch-only owner flow using a disposable site and a deterministic model fixture.

const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require('@playwright/test');

const scripts = path.resolve(__dirname, '../../assets/js');
const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'ohsnap-owner-proof-'));
const siteRecord = path.join(scratch, 'private-effect.json');
const expectedWords = 'Make my photo brighten and drift with the sound, and give the border a blue glow.';
const generatedEffect = `function onDisplay(event, paint, canvas) {
    const light = event.level * event.intensity;
    paint({ action: 'visual', target: 'photo', x: event.offset + 9 * light, y: 0, scale: 1,
        brightness: 1 + light, border: '#389dcf', glow: 14 * light });
    const drawing = canvas.getContext('2d');
    drawing.fillStyle = '#389dcf';
    drawing.fillRect(0, 0, canvas.width * light, canvas.height);
}`;

function testSignal() {
    // Alternating silence and one test frequency. No music, microphones or downloaded media.
    const rate = 16000;
    const count = rate * 20;
    const wav = Buffer.alloc(44 + count * 2);
    wav.write('RIFF', 0);
    wav.writeUInt32LE(wav.length - 8, 4);
    wav.write('WAVEfmt ', 8);
    wav.writeUInt32LE(16, 16);
    wav.writeUInt16LE(1, 20);
    wav.writeUInt16LE(1, 22);
    wav.writeUInt32LE(rate, 24);
    wav.writeUInt32LE(rate * 2, 28);
    wav.writeUInt16LE(2, 32);
    wav.writeUInt16LE(16, 34);
    wav.write('data', 36);
    wav.writeUInt32LE(count * 2, 40);
    for (let i = 0; i < count; i++) {
        if (Math.floor(i / rate) % 2 === 0) continue;
        wav.writeInt16LE(Math.round(9000 * Math.sin(2 * Math.PI * 250 * i / rate)), 44 + i * 2);
    }
    return wav;
}

function readSite() {
    return fs.existsSync(siteRecord) ? JSON.parse(fs.readFileSync(siteRecord, 'utf8')) : null;
}

function saveSite(record) {
    fs.writeFileSync(siteRecord, JSON.stringify(record));
}

const page = `<!doctype html>
<meta charset="utf-8">
<title>OH SNAP private effect proof</title>
<style>
  body { background: #151820; color: #f5f6f8; font: 16px system-ui; max-width: 760px; margin: 32px auto; }
  label, textarea { display: block; }
  textarea { width: 100%; margin: 6px 0 12px; }
  button { margin-right: 8px; }
  #effect-area { contain: paint; background: #202635; padding: 28px; margin: 20px 0; }
  #photo { border: 4px solid transparent; width: 270px; height: 145px; margin: 10px 20px; background: linear-gradient(155deg,#374760 30%,#16302b 31%,#355951 72%,#497065 73%); }
</style>
<h1>Private effect proof</h1>
<div id="owner-controls">
  <label for="request">What should change?</label>
  <textarea id="request" rows="3"></textarea>
  <button id="suggest">Make effect</button>
  <p id="reply" aria-live="polite"></p>
  <button id="preview" disabled>Preview</button>
  <button id="install" disabled>Install on My Site</button>
</div>
<button id="activate" disabled>Turn On</button>
<button id="deactivate" disabled>Turn Off</button>
<p id="status" role="status">No effect installed</p>
<div id="effect-area">
  <div id="photo" role="img" aria-label="Test photograph"></div>
  <canvas id="drawing" width="160" height="12" aria-label="Effect drawing"></canvas>
  <button id="nudge">Move photo</button>
  <label>Intensity <input id="intensity" type="range" value="80"></label>
</div>
<p id="outside">Site text outside the effect</p>
<div data-music-bg aria-hidden="true"></div>
<div data-music data-bb-tracks='[{"src":"/test-tone.wav","title":"Test signal","artist":"Fixture"}]'>
    <div data-music-bar><button data-bb="play">Play test signal</button></div>
</div>
<script src="/host.js"></script>
<script src="/bridge.js"></script>
<script src="/beatbox.js"></script>`;

const assets = new Map([
    ['/host.js', ['text/javascript', fs.readFileSync(path.join(__dirname, 'local-skin-engine-owner-host.js'))]],
    ['/bridge.js', ['text/javascript', fs.readFileSync(path.join(scripts, 'local-skin-engine.js'))]],
    ['/runner.html', ['text/html', fs.readFileSync(path.join(scripts, 'local-skin-engine-runner.html'))]],
    ['/beatbox.js', ['text/javascript', fs.readFileSync(path.join(scripts, 'ss-engine-music-lights.js'))]],
    ['/test-tone.wav', ['audio/wav', testSignal()]],
]);

let modelCalls = 0;
const server = http.createServer(async (request, response) => {
    try {
        const { url, method } = request;
        if (method === 'GET' && (url === '/' || url === '/site')) {
            response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(page);
            return;
        }
        if (method === 'GET' && assets.has(url)) {
            const [type, content] = assets.get(url);
            response.writeHead(200, { 'Content-Type': type }).end(content);
            return;
        }
        if (url === '/fixture-state' && method === 'GET') {
            response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(readSite()));
            return;
        }
        if (method !== 'POST') {
            response.writeHead(404).end();
            return;
        }
        const parts = [];
        for await (const part of request) parts.push(part);
        const input = JSON.parse(Buffer.concat(parts));
        let result;
        switch (url) {
        case '/fixture-suggest':
            assert.equal(input.words, expectedWords);
            modelCalls++;
            result = { reply: 'The photo will brighten and drift, with a blue glow around the frame.', source: generatedEffect };
            break;
        case '/fixture-install':
            assert.equal(input.source, generatedEffect);
            result = { source: input.source, enabled: false };
            saveSite(result);
            break;
        case '/fixture-toggle':
            assert.equal(typeof input.enabled, 'boolean');
            result = { ...readSite(), enabled: input.enabled };
            saveSite(result);
            break;
        default:
            response.writeHead(404).end();
            return;
        }
        response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(result));
    } catch (error) {
        response.writeHead(500).end(error.message);
    }
});

(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = 'http://127.0.0.1:' + server.address().port;
    let browser;
    try {
        browser = await chromium.launch({ channel: process.env.SNAP_TEST_BROWSER, args: ['--mute-audio'] });
        const context = await browser.newContext();
        await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
        const owner = await context.newPage();
        owner.setDefaultTimeout(10000);
        const errors = [];
        owner.on('pageerror', error => errors.push(error.message));
        await owner.goto(origin);
        await owner.getByLabel('What should change?').fill(expectedWords);
        await owner.getByRole('button', { name: 'Make effect' }).click();
        await owner.waitForFunction(() => document.querySelector('#reply').textContent.includes('blue glow'));
        assert.equal(modelCalls, 1);
        assert.equal(readSite(), null);
        await owner.getByRole('button', { name: 'Preview' }).click();
        await owner.waitForFunction(() => document.querySelector('#photo').style.filter === 'brightness(1)');
        assert.equal(readSite(), null);
        await owner.locator('[data-bb="play"]').click();
        await owner.waitForFunction(() => /^brightness\(1\.[1-9]/.test(document.querySelector('#photo').style.filter));
        await owner.waitForFunction(() => document.querySelector('#photo').style.filter === 'brightness(1)');
        await owner.waitForFunction(() => /^brightness\(1\.[1-9]/.test(document.querySelector('#photo').style.filter));
        await owner.getByRole('button', { name: 'Move photo' }).click();
        await owner.waitForFunction(() => Number(document.querySelector('#photo').style.transform.match(/translate\(([^p]+)/)?.[1]) >= 16);
        await owner.locator('#intensity').fill('0');
        await owner.waitForFunction(() => document.querySelector('#photo').style.filter === 'brightness(1)');
        await owner.getByRole('button', { name: 'Install on My Site' }).click();
        await owner.waitForFunction(() => document.querySelector('#status').textContent === 'Installed · off');
        assert.equal(readSite().enabled, false);
        assert.equal(await owner.locator('iframe').count(), 0);
        const site = await context.newPage();
        site.on('pageerror', error => errors.push(error.message));
        await site.goto(origin + '/site');
        await site.waitForFunction(() => document.querySelector('#status').textContent === 'Installed · off');
        assert.equal(await site.locator('iframe').count(), 0);
        await owner.getByRole('button', { name: 'Turn On' }).click();
        await owner.waitForFunction(() => document.querySelector('#status').textContent === 'Installed · on');
        assert.equal(readSite().enabled, true);
        await site.reload();
        await site.waitForFunction(() => document.querySelector('#photo').style.filter === 'brightness(1)');
        await site.locator('[data-bb="play"]').click();
        await site.waitForFunction(() => /^brightness\(1\.[1-9]/.test(document.querySelector('#photo').style.filter));
        assert.equal(await site.locator('#outside').textContent(), 'Site text outside the effect');
        await owner.getByRole('button', { name: 'Turn Off' }).click();
        await owner.waitForFunction(() => document.querySelector('#status').textContent === 'Installed · off');
        assert.equal(readSite().enabled, false);
        await site.reload();
        await site.waitForFunction(() => document.querySelector('#status').textContent === 'Installed · off');
        assert.equal(await site.locator('iframe').count(), 0);
        assert.equal(await site.locator('#photo').evaluate(element => element.style.filter), '');
        assert.deepEqual(errors, []);
        console.log('PASS: words → fixture model → preview on real BEATBOX audio → private install → on/off across site reloads');
    } finally {
        await browser?.close();
        server.close();
        if (fs.existsSync(siteRecord)) fs.unlinkSync(siteRecord);
        fs.rmdirSync(scratch);
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});

// ===== SNAPSMACK EOF =====
