// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const root = path.join(__dirname, '..');
const counts = [1, 2, 20];
const fixture = counts.map(count => ({
    id: `https://fixture.invalid/post/${count}`,
    url: `https://fixture.invalid/post/${count}`,
    count,
    text: `Post with ${count} photos`,
    sensitive: count === 2,
    summary: count === 2 ? 'Bright flashes' : '',
    images: Array.from({ length: count }, (_, index) => `https://fixture.invalid/${count}-${index + 1}.jpg`),
    attachments: Array.from({ length: count }, (_, index) => ({ description: `Photo ${index + 1} of ${count}` })),
}));

async function expectPhoto(container, count, index) {
    const image = container.locator('img');
    assert.equal(await image.getAttribute('src'), `https://fixture.invalid/${count}-${index}.jpg`);
    assert.equal(await image.getAttribute('alt'), `Photo ${index} of ${count}`);
}

async function checkReader(browser, style, width) {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => route.fulfill({
        contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="300"/>',
    }));
    try {
        await page.setContent(`<main class="sx-app sx-reader-${style}" data-reader-style="${style}">
            <nav class="sx-nav"><a href="#" data-panel="discover">Discover</a></nav>
            <section class="sx-panel" data-panel="home"><div class="sx-panel-body"></div></section>
            <section class="sx-panel" data-panel="discover"><div class="sx-panel-body"></div></section>
            </main>`);
        await page.evaluate(items => { window.SX_FIXTURE = { home: { ok: true, items }, global: { ok: true, items } }; }, fixture);
        await page.addStyleTag({ path: path.join(root, 'assets/css/ss-pixel.css') });
        await page.addScriptTag({ path: path.join(root, 'assets/js/ss-pixel.js') });

        const lightbox = page.locator('.sx-lb');
        const cards = page.locator('.sx-panel[data-panel="home"] .sx-card');
        for (const [index, count] of counts.entries()) {
            const card = cards.nth(index);
            const media = card.locator('.sx-media');
            const enlarge = media.locator('.sx-photo-open');
            const previous = media.getByRole('button', { name: 'Previous photo' });
            await expectPhoto(media, count, 1);
            if (count === 2) {
                assert.equal(await card.locator('.sx-cw').textContent(), 'Content warning: Bright flashes');
                assert.equal(await enlarge.isDisabled(), true);
                assert.equal(await previous.isVisible(), false);
                assert.match(await media.locator('img').evaluate(img => getComputedStyle(img).filter), /blur\(/);
                await media.getByRole('button', { name: 'Show sensitive media' }).click();
                assert.equal(await enlarge.isEnabled(), true);
                assert.equal(await media.locator('img').evaluate(img => getComputedStyle(img).filter), 'none');
            }
            if (count > 1) {
                await previous.click();
                await expectPhoto(media, count, count);
                assert.equal(await media.locator('.sx-frame-position').textContent(), `${count} / ${count}`);
                assert.equal(await media.locator('.sx-frame-controls').evaluate(el => el.scrollWidth <= el.clientWidth), true);
            } else {
                assert.equal(await media.locator('.sx-frame-controls').count(), 0);
            }
            await enlarge.click();
            await expectPhoto(lightbox, count, count);
            if (count > 1) {
                for (const name of ['Close', 'Previous photo', 'Next photo']) {
                    const button = lightbox.getByRole('button', { name });
                    assert.equal(await button.isVisible(), true);
                    assert.equal(await button.isEnabled(), true);
                }
                await page.keyboard.press('Tab');
                assert.equal(await page.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Close');
                await page.keyboard.press('ArrowRight');
                await expectPhoto(lightbox, count, 1);
                await page.keyboard.press('ArrowLeft');
                await expectPhoto(lightbox, count, count);
                await page.keyboard.press('Shift+Tab');
                assert.equal(await page.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Next photo');
                for (let frame = 1; frame < count; frame++) {
                    await page.keyboard.press('ArrowRight');
                    await expectPhoto(lightbox, count, frame);
                }
                await page.keyboard.press('ArrowLeft');
                await expectPhoto(lightbox, count, count === 2 ? 2 : count - 2);
            } else {
                assert.equal(await lightbox.locator('.sx-frame-controls').count(), 0);
                await page.keyboard.press('Tab');
                await page.keyboard.press('Shift+Tab');
                assert.equal(await page.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Close');
            }
            await page.keyboard.press('Escape');
            assert.equal(await lightbox.isVisible(), false);
            assert.equal(await enlarge.evaluate(el => document.activeElement === el), true);
            await expectPhoto(media, count, count);
        }

        await page.getByRole('link', { name: 'Discover' }).click();
        await page.locator('.sx-grid .sx-tile').nth(2).click();
        const post = page.locator('.sx-postlb.open');
        await post.getByRole('button', { name: 'Next photo' }).click();
        await expectPhoto(post.locator('.sx-media'), 20, 2);
        await post.locator('.sx-photo-open').click();
        await page.keyboard.press('Escape');
        assert.equal(await post.isVisible(), true);
        await page.keyboard.press('Escape');
        assert.equal(await post.count(), 0);
        assert.deepEqual(errors, []);
        console.log(`PASS ${style} at ${width}px: 1, 2 and 20 frames, keyboard, warnings, alt and Discover`);
    } finally {
        await page.close();
    }
}

(async () => {
    const browser = await chromium.launch();
    try {
        for (const style of ['pixelfed', 'mastodon']) {
            for (const width of [1920, 1440, 1024]) await checkReader(browser, style, width);
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
