// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the canonical SNAPSMACK EOF marker.

const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { chromium } = require('@playwright/test');

const scripts = path.resolve(__dirname, '../../assets/js');
const routes = new Map([
    ['/bridge.js', ['text/javascript', fs.readFileSync(path.join(scripts, 'local-skin-engine.js'))]],
    ['/runner.html', ['text/html', fs.readFileSync(path.join(scripts, 'local-skin-engine-runner.html'))]],
]);
let externalRequests = 0;
const server = http.createServer((request, response) => {
    if (request.url === '/') {
        response.setHeader('Set-Cookie', 'host_only=fixture; SameSite=Lax');
        response.setHeader('Content-Type', 'text/html');
        response.end(`<style>#region { contain: paint; padding: 20px; } #photo { width: 100px; height: 40px; border: 3px solid black; }</style>
            <div id="region"><span id="caption"></span><div id="photo"></div><canvas id="drawing" width="24" height="24"></canvas>
            <button id="move">Move</button><input id="intensity" type="range" min="0" max="100"></div>
            <span id="outside">Outside</span><script src="/bridge.js"></script>`);
    } else if (routes.has(request.url)) {
        const [type, body] = routes.get(request.url);
        response.setHeader('Content-Type', type);
        response.end(body);
    } else {
        if (request.url === '/unavailable') externalRequests++;
        response.writeHead(404).end();
    }
});

(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = 'http://127.0.0.1:' + server.address().port;
    let browser;
    try {
        browser = await chromium.launch(process.env.SNAP_TEST_BROWSER ? { channel: process.env.SNAP_TEST_BROWSER } : {});
        const page = await browser.newPage();
        page.setDefaultTimeout(5000);
        await page.goto(origin);
        await page.evaluate(url => {
            const region = document.getElementById('region');
            const caption = document.getElementById('caption');
            window.engine = SnapLocalSkinEngine.start({
                region,
                targets: { caption: { element: caption, classes: ['active'] } },
                runnerUrl: '/runner.html',
                initialEvent: { caption: 'Ready', url },
                source: `async function onDisplay(event, paint) {
                    const response = await fetch(event.url).then(() => 'unexpected', () => 'blocked');
                    paint({ action: 'text', target: 'caption', value: event.caption + ': ' + response });
                    paint({ action: 'class', target: 'caption', value: 'active', enabled: true });
                    paint({ action: 'class', target: 'caption', value: 'unauthorized', enabled: true });
                    paint({ action: 'text', target: 'outside', value: 'changed' });
                }`,
                onError: message => { window.engineError = message; },
            });
        }, origin + '/unavailable');
        await page.waitForFunction(() => document.getElementById('caption').textContent || window.engineError);
        assert.equal(await page.locator('#caption').textContent(), 'Ready: blocked');
        assert.equal(await page.locator('#caption').getAttribute('class'), 'active');
        assert.equal(await page.locator('#outside').textContent(), 'Outside');
        assert.equal(externalRequests, 0);
        await page.evaluate(() => window.engine.stop());
        assert.equal(await page.locator('iframe').count(), 0);
        await page.evaluate(() => {
            const region = document.getElementById('region');
            SnapLocalSkinEngine.start({
                region,
                targets: { caption: { element: document.getElementById('caption') } },
                runnerUrl: '/runner.html',
                initialEvent: {},
                source: `function onDisplay() {
                    self.postMessage({ kind: 'done' });
                    while (true) {}
                }`,
                onError: message => { window.engineError = message; },
            });
        });
        await page.waitForFunction(() => window.engineError === 'The local engine stopped.');
        assert.equal(await page.locator('iframe').count(), 0);
        assert.equal(await page.locator('#caption').textContent(), 'Ready: blocked');
        await page.evaluate(() => {
            const region = document.getElementById('region');
            const photo = document.getElementById('photo');
            const canvas = document.getElementById('drawing');
            let x = 0;
            let intensity = 0.5;
            const publish = () => window.visualEngine.display({ x, intensity, levels: [0.25, 0.75, 0.1] });
            document.getElementById('move').onclick = () => { x += 12; publish(); };
            document.getElementById('intensity').oninput = event => { intensity = Number(event.target.value) / 100; publish(); };
            window.visualEngine = SnapLocalSkinEngine.start({
                region, targets: { photo: { element: photo } }, canvas,
                runnerUrl: '/runner.html',
                initialEvent: { x, intensity, levels: [0.25, 0.75, 0.1] },
                source: `function onDisplay(event, paint, canvas) {
                    const gain = event.levels[1] * event.intensity;
                    paint({ action: 'visual', target: 'photo', x: event.x, y: 0, scale: 1,
                        brightness: 1 + gain, border: '#13a43e', glow: 12 * gain });
                    const drawing = canvas.getContext('2d');
                    drawing.fillStyle = '#13a43e';
                    drawing.fillRect(0, 0, canvas.width, canvas.height);
                }`,
            });
            window.nextLevels = level => window.visualEngine.display({ x, intensity, levels: [0.05, level, 0.2] });
        });
        await page.waitForFunction(() => document.getElementById('photo').style.filter === 'brightness(1.375)');
        for (const level of [0.2, 0.4, 0.6]) {
            await page.evaluate(value => window.nextLevels(value), level);
            await page.waitForFunction(expected => {
                const value = Number(document.getElementById('photo').style.filter.match(/brightness\(([^)]+)/)?.[1]);
                return Math.abs(value - expected) < 0.001;
            }, 1 + level / 2);
        }
        await page.click('#move');
        await page.waitForFunction(() => document.getElementById('photo').style.transform.includes('12px'));
        await page.locator('#intensity').evaluate(input => {
            input.value = 80;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
        await page.waitForFunction(() => document.getElementById('photo').style.filter === 'brightness(1.6)');
        assert.equal(await page.locator('#photo').evaluate(el => el.style.borderColor), 'rgb(19, 164, 62)');
        const pixels = await page.locator('#drawing').screenshot();
        const painted = await page.evaluate(async data => {
            const blob = await fetch('data:image/png;base64,' + data).then(response => response.blob());
            const image = await createImageBitmap(blob);
            const canvas = document.createElement('canvas');
            const ctx = canvas.getContext('2d');
            ctx.drawImage(image, 0, 0);
            return [...ctx.getImageData(10, 10, 1, 1).data];
        }, pixels.toString('base64'));
        assert.deepEqual(painted, [19, 164, 62, 255]);
        await page.evaluate(() => window.visualEngine.stop());
        assert.equal(await page.locator('#photo').evaluate(el => el.style.filter), '');
        assert.equal(await page.locator('#outside').textContent(), 'Outside');
        console.log('Local engine reacted to level frames, clicks and sliders, animated photo and border, and drew inside its canvas.');
    } finally {
        await browser?.close();
        server.close();
    }
})().catch(error => {
    console.error(error);
    server.close();
    process.exitCode = 1;
});

// ===== SNAPSMACK EOF =====
