// SNAPSMACK_EOF_HEADER
// Real Ollama adapter through a loopback server. No provider keys or paid calls.

const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../src');
const engine = `function onDisplay(event, paint, canvas) {
    paint({ action: 'visual', target: 'photo', x: 12 * event.moved, y: 0,
        scale: 1, brightness: 1 + event.level * event.intensity, border: '#389dcf', glow: 10 * event.level });
}`;
const refusalCases = [
    { prompt: 'Simulate a bad key.', http: 400,
        body: { error: { code: 'api_key_invalid', message: 'API key not valid: synthetic-credential' } },
        expected: 'Ollama rejected the credentials. Check the API key in Settings.' },
    { prompt: 'Simulate insufficient credit.', http: 429,
        body: { error: { code: 'insufficient_quota', message: 'Billing account detail: synthetic-credential' } },
        expected: 'Ollama reported a billing or credit problem. Check your account balance and billing settings.' },
    { prompt: 'Simulate a busy provider.', http: 429,
        body: { error: 'Too many requests for bearer synthetic-credential' },
        expected: 'Ollama is limiting requests. Try again after its rate limit resets.' },
    { prompt: 'Simulate a server failure.', http: 503, body: '<html>synthetic-credential</html>',
        expected: 'Ollama could not process the request (HTTP 503). Try again when the service is responding.' },
];
let received;
let requests = 0;
const server = http.createServer(async (req, res) => {
    res.setHeader('Access-Control-Allow-Origin', '*');
    res.setHeader('Access-Control-Allow-Headers', 'Content-Type');
    res.setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
    if (req.method === 'OPTIONS') { res.writeHead(204).end(); return; }
    if (req.method === 'POST' && req.url === '/api/generate') {
        const parts = [];
        for await (const part of req) parts.push(part);
        received = JSON.parse(Buffer.concat(parts));
        requests++;
        const refusal = refusalCases.find(test => received.prompt.includes(test.prompt));
        if (refusal) {
            res.writeHead(refusal.http, {
                'Content-Type': typeof refusal.body === 'string' ? 'text/html' : 'application/json',
            }).end(typeof refusal.body === 'string' ? refusal.body : JSON.stringify(refusal.body));
            return;
        }
        res.setHeader('Content-Type', 'application/json');
        const noOp = received.prompt.includes('Do nothing to the photo.');
        const prose = received.prompt.includes('This fixture returns prose.');
        const source = noOp ? 'function onDisplay() {}' : engine;
        res.end(JSON.stringify({ response: prose ? 'No effect was written.' : JSON.stringify({ source }) }));
        return;
    }
    const name = path.resolve(root, '.' + (req.url === '/' ? '/index.html' : req.url));
    if (!name.startsWith(root + path.sep) || !fs.existsSync(name) || !fs.statSync(name).isFile()) {
        res.writeHead(404).end();
        return;
    }
    const types = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css' };
    res.setHeader('Content-Type', types[path.extname(name)] || 'application/octet-stream');
    fs.createReadStream(name).pipe(res);
});

(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = 'http://127.0.0.1:' + server.address().port;
    const cdp = process.env.OH_SNAP_NATIVE_CDP;
    let browser;
    try {
        browser = cdp ? await chromium.connectOverCDP(cdp) : await chromium.launch({ channel: process.env.SNAP_TEST_BROWSER });
        const page = cdp ? browser.contexts()[0].pages()[0] : await browser.newPage();
        if (!cdp) await page.goto(origin);
        await page.waitForSelector('[data-open-private-effect]');
        await page.evaluate(endpoint => {
            localStorage.setItem('ohsnap_settings', JSON.stringify({
                ai_provider: 'ollama', ollama_endpoint: endpoint, ollama_model: 'preview-fixture',
            }));
            localStorage.removeItem('ohsnap_private_effect');
        }, origin);
        const words = 'Make the frame glow blue when the sound gets louder.';
        await page.getByRole('button', { name: 'Private Effect', exact: true }).filter({ visible: true }).click();
        await page.getByRole('textbox', { name: 'Describe the effect' }).fill(words);
        await page.getByRole('button', { name: 'Make Effect' }).click();
        await page.waitForFunction(() => document.getElementById('private-effect-status').textContent === 'Your effect is ready to preview.');
        assert.equal(requests, 1);
        assert.equal(received.model, 'preview-fixture');
        assert.equal(received.format, 'json');
        assert.ok(received.prompt.includes('Photo effect request: ' + words));
        assert.match(received.prompt, /onDisplay/);
        assert.equal(await page.evaluate(() => localStorage.getItem('ohsnap_private_effect')), null);
        await page.getByRole('button', { name: 'Preview', exact: true }).filter({ visible: true }).first().click();
        await page.waitForFunction(() => /brightness\(1\.[1-9]/.test(document.getElementById('private-effect-photo').style.filter));
        await page.getByRole('button', { name: 'Move Photo' }).click();
        await page.waitForFunction(() => document.getElementById('private-effect-photo').style.transform.includes('12px'));
        await page.getByRole('button', { name: 'Keep on This Computer' }).click();
        await page.waitForFunction(() => document.getElementById('private-effect-status').textContent.startsWith('Kept on this computer'));
        assert.equal(await page.evaluate(() => JSON.parse(localStorage.getItem('ohsnap_private_effect'))[0].source), engine);
        assert.ok(await page.getByText('Install on My Site and Send for Review are unavailable in this build.').isVisible());
        assert.equal((await page.locator('dialog').innerText()).includes('function onDisplay'), false);
        await page.getByRole('button', { name: 'Stop Preview' }).click();
        assert.equal(await page.locator('#private-effect-photo').evaluate(el => el.style.filter), '');
        await page.reload();
        await page.getByRole('button', { name: 'Private Effect', exact: true }).filter({ visible: true }).click();
        assert.equal(await page.getByRole('button', { name: 'Preview', exact: true }).filter({ visible: true }).first().isEnabled(), true);
        assert.equal(requests, 1);

        const wordsBox = page.getByRole('textbox', { name: 'Describe the effect' });
        const make = page.getByRole('button', { name: 'Make Effect' });
        const preview = page.getByRole('button', { name: 'Preview', exact: true }).filter({ visible: true }).first();
        for (const { prompt, expected } of refusalCases) {
            const before = requests;
            await wordsBox.fill(prompt);
            await make.click();
            await page.waitForFunction(text => document.getElementById('private-effect-status').textContent === text, expected);
            assert.equal(requests, before + 1, 'the provider request is not retried');
            assert.equal((await page.locator('dialog').innerText()).includes('synthetic-credential'), false);
            assert.equal(await page.evaluate(() => JSON.parse(localStorage.getItem('ohsnap_private_effect'))[0].source), engine);
        }
        await wordsBox.fill('This fixture returns prose.');
        await make.click();
        await page.waitForFunction(() => document.getElementById('private-effect-status').textContent.startsWith('The AI replied without an effect'));
        await wordsBox.fill('Do nothing to the photo.');
        await make.click();
        await page.waitForFunction(() => document.getElementById('private-effect-status').textContent === 'Your effect is ready to preview.');
        await preview.click();
        await page.waitForFunction(() => document.getElementById('private-effect-status').textContent.includes('has not changed the preview yet'));
        assert.equal(await page.getByRole('button', { name: 'Keep on This Computer' }).isEnabled(), false);
        assert.equal(requests, 3 + refusalCases.length);

        // Exercise the real Kimi adapter without sending a request off the machine.
        await page.evaluate(() => {
            localStorage.setItem('ohsnap_settings', JSON.stringify({
                ai_provider: 'kimi', kimi_key: 'synthetic-credential', kimi_model: 'preview-fixture',
            }));
            window.kimiFixtureRequests = 0;
            const originalFetch = window.fetch;
            window.fetch = (url, options) => {
                if (url !== 'https://api.moonshot.ai/v1/chat/completions') return originalFetch(url, options);
                window.kimiFixtureRequests++;
                return Promise.resolve(new Response(JSON.stringify({
                    error: { type: 'exceeded_current_quota_error',
                        message: 'Check your plan and billing details. Request key synthetic-credential.' },
                }), { status: 429, headers: { 'Content-Type': 'application/json' } }));
            };
        });
        await wordsBox.fill('Simulate the Kimi billing response.');
        await make.click();
        await page.waitForFunction(() => document.getElementById('private-effect-status').textContent ===
            'Kimi reported a billing or credit problem. Check your account balance and billing settings.');
        assert.equal(await page.evaluate(() => window.kimiFixtureRequests), 1);
        assert.equal((await page.locator('dialog').innerText()).includes('synthetic-credential'), false);
        console.log((cdp ? 'Native WebView2' : 'Browser') + ' private effect: adapter request, preview, off, private save and reload PASS.');
    } finally {
        await browser?.close();
        server.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
