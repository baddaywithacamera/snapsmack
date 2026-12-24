// SNAPSMACK_EOF_HEADER: retain the final source marker.
'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('./runtime.cjs');

const base = new URL(process.argv[2]);
assert.equal(base.hostname, '127.0.0.1', 'Use a disposable BEATBOX install');
const engine = process.argv[3] || path.join(__dirname, '../../assets/js/ss-engine-music-lights.js');

async function setup(browser, touch) {
    const page = await browser.newPage({
        viewport: { width: 820, height: 900 },
        hasTouch: touch,
        ignoreHTTPSErrors: true,
    });
    await page.route('**/*', (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== base.origin || route.request().resourceType() === 'media') return route.abort();
        if (url.pathname === '/assets/js/ss-engine-music-lights.js') {
            return route.fulfill({ path: engine, contentType: 'application/javascript' });
        }
        return route.continue();
    });
    await page.addInitScript(() => {
        // The seek UI can be checked with a clock and no audio asset.
        window.Audio = class extends EventTarget {
            duration = 120;
            paused = true;
            seconds = 0;
            constructor() {
                super();
                window.seekTestAudio = this;
            }
            get currentTime() { return this.seconds; }
            set currentTime(seconds) {
                this.seconds = seconds;
                this.dispatchEvent(new Event('timeupdate'));
            }
            removeAttribute() {}
        };
    });
    await page.goto(base.href, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => window.SmackMusic);
    await page.evaluate(() => {
        document.querySelector('[data-music-bar]').hidden = false;
        document.querySelector('#snap-consent-banner')?.remove();
    });
    const bar = page.locator('[data-bb="prog"]');
    await bar.waitFor({ state: 'visible' });
    const bounds = await bar.boundingBox();
    const x = (fraction) => Math.round(bounds.x + bounds.width * fraction);
    const y = Math.round(bounds.y + bounds.height / 2);
    const hit = await page.evaluate(({ x, y }) => {
        const element = document.elementFromPoint(x, y);
        return element?.closest('[data-bb="prog"]') ? null : element?.outerHTML.slice(0, 180);
    }, { x: x(0.25), y });
    assert.equal(hit, null, 'The progress bar must receive input');
    return { page, x, y };
}

async function checkProgress(page, seconds, label) {
    const result = await page.evaluate(() => ({
        time: window.seekTestAudio.currentTime,
        paused: window.seekTestAudio.paused,
        fill: parseFloat(document.querySelector('[data-bb="progfill"]').style.width),
    }));
    assert.ok(Math.abs(result.time - seconds) < 2, `${label}: expected ${seconds}, got ${result.time}`);
    assert.ok(Math.abs(result.fill - seconds / 1.2) < 2, label + ' moves the progress fill');
    assert.ok(result.paused, label + ' keeps playback paused');
}

async function main() {
    const browser = await chromium.launch();
    try {
        const mouse = await setup(browser, false);
        await mouse.page.mouse.click(mouse.x(0.25), mouse.y);
        await checkProgress(mouse.page, 30, 'mouse click');
        await mouse.page.mouse.move(mouse.x(0.25), mouse.y);
        await mouse.page.mouse.down();
        await mouse.page.mouse.move(mouse.x(0.75), mouse.y, { steps: 5 });
        await checkProgress(mouse.page, 90, 'mouse drag before release');
        await mouse.page.mouse.move(mouse.x(1) + 12, mouse.y);
        await mouse.page.mouse.up();
        await checkProgress(mouse.page, 120, 'mouse release outside the bar clamps to the end');
        console.log('PASS mouse click, drag and end clamp');

        const touch = await setup(browser, true);
        const session = await touch.page.context().newCDPSession(touch.page);
        await touch.page.touchscreen.tap(touch.x(0.25), touch.y);
        await checkProgress(touch.page, 30, 'touch tap');
        await session.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: touch.x(0.25), y: touch.y }] });
        await session.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: touch.x(0.75), y: touch.y }] });
        await checkProgress(touch.page, 90, 'touch drag before release');
        await session.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await checkProgress(touch.page, 90, 'touch release');
        console.log('PASS touch tap and drag');
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
// ===== SNAPSMACK EOF =====
