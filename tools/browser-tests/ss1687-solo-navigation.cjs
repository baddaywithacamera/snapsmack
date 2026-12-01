// SNAPSMACK_EOF_HEADER: end this file with the canonical SNAPSMACK EOF marker.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const seam = process.env.SNAP_BROWSER_SEAM_ROOT || root;
const { chromium } = require(path.join(seam, 'tools/browser-tests/runtime.cjs'));

const assets = new Map(['comms', 'lightbox'].map(name => [
    '/engine-' + name,
    fs.readFileSync(path.join(root, 'assets/js/ss-engine-' + name + '.js')),
]));
const photo = '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="480"><rect width="640" height="480" fill="grey"/></svg>';
const adjacent = {
    '/photo/older': ['', '/photo/middle'],
    '/photo/middle': ['/photo/older', '/photo/newer'],
    '/photo/newer': ['/photo/middle', ''],
};
const keys = [['ArrowRight', 'older'], ['ArrowLeft', 'newer'], ['Space', 'older']];

function serve(request, response) {
    const url = new URL(request.url, 'http://localhost');
    if (assets.has(url.pathname)) {
        response.writeHead(200, { 'Content-Type': 'text/javascript' });
        response.end(assets.get(url.pathname));
    } else if (url.pathname.endsWith('.svg')) {
        response.writeHead(200, { 'Content-Type': 'image/svg+xml' });
        response.end(photo);
    } else if (Object.hasOwn(adjacent, url.pathname)) {
        const [previous, next] = adjacent[url.pathname];
        response.writeHead(200, { 'Content-Type': 'text/html' });
        response.end('<!doctype html><body><img class="post-image" src="' + url.pathname + '.svg">'
            + '<div hidden id="snap-nav-data" data-prev="' + previous + '" data-next="' + next + '"></div>'
            + '<script src="/engine-lightbox"></script><script src="/engine-comms"></script></body>');
    } else {
        response.writeHead(404).end();
    }
}

async function swipe(locator, rightward) {
    await locator.evaluate((element, rightward) => {
        const start = rightward ? 150 : 350;
        const end = rightward ? 350 : 150;
        const contact = x => new Touch({ identifier: 1, target: element, clientX: x, clientY: 200 });
        element.dispatchEvent(new TouchEvent('touchstart', { bubbles: true,
            touches: [contact(start)], changedTouches: [contact(start)] }));
        element.dispatchEvent(new TouchEvent('touchend', { bubbles: true, changedTouches: [contact(end)] }));
    }, rightward);
}

async function main() {
    const server = http.createServer(serve);
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    let browser;
    try {
        browser = await chromium.launch({ headless: true });
        const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, hasTouch: true });
        page.setDefaultTimeout(3600);
        const base = 'http://127.0.0.1:' + server.address().port + '/photo/';
        const viewer = page.locator('#ss-lightbox-overlay');
        const image = viewer.locator('img');
        for (const lightbox of [false, true]) {
            for (const [key, destination] of [...keys, ['SwipeRight', 'older'], ['SwipeLeft', 'newer']]) {
                await page.goto(base + 'middle');
                if (lightbox) {
                    await page.locator('img.post-image').click();
                    await viewer.waitFor({ state: 'visible' });
                }
                await Promise.all([
                    page.waitForURL(base + destination, {waitUntil: 'commit'}).catch(error => {
                        throw new Error(`${key} (lightbox=${lightbox}): ${page.url()} did not reach ${destination}`, {cause: error});
                    }),
                    key.startsWith('Swipe')
                        ? swipe(lightbox ? viewer : page.locator('body'), key === 'SwipeRight')
                        : page.keyboard.press(key),
                ]);
                if (lightbox) {
                    await viewer.waitFor({ state: 'visible' });
                    assert.equal(await image.getAttribute('src'), '/photo/' + destination + '.svg');
                }
            }
        }
        await page.goto(base + 'newer');
        await page.locator('img.post-image').click();
        await viewer.waitFor({ state: 'visible' });
        await page.keyboard.press('ArrowLeft');
        assert.equal(page.url(), base + 'newer');
        assert.equal(await image.getAttribute('src'), '/photo/newer.svg');
        assert.equal(await viewer.getByRole('button', { name: 'Previous' }).isVisible(), false);
        assert.equal(await viewer.getByRole('button', { name: 'Next' }).isVisible(), false);
        console.log('PASS: right/space/right-swipe open the older post, left/left-swipe the newer, in the page and open viewer.');
    } finally {
        if (browser) await browser.close();
        server.close();
    }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
