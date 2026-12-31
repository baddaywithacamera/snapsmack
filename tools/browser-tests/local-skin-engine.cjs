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
        response.end('<div id="region"><span id="caption"></span></div><span id="outside">Outside</span><script src="/bridge.js"></script>');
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
        console.log('Local skin engine display, containment, network restriction, stop and timeout passed.');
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
