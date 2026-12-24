// SNAPSMACK_EOF_HEADER: retain the final source marker.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('./runtime.cjs');

const [address, output] = process.argv.slice(2);
const site = new URL(address);
assert.ok(['127.0.0.1', '[::1]', 'localhost'].includes(site.hostname), 'use the local BEATBOX fixture');

async function measure(panel, carousel) {
    const photo = panel.locator(carousel ? '.slider-slide img' : '.bb-single-img').first();
    await photo.waitFor({ state: 'visible' });
    return photo.evaluate(async (element) => {
        await element.decode();
        const stage = element.closest('.bb-post-ig-image');
        const style = getComputedStyle(stage);
        const photoBounds = element.getBoundingClientRect();
        const stageBounds = stage.getBoundingClientRect();
        const padding = (side) => parseFloat(style[side]);
        const width = stageBounds.width - padding('paddingLeft') - padding('paddingRight');
        const height = stageBounds.height - padding('paddingTop') - padding('paddingBottom');
        const actual = Math.min(photoBounds.width / element.naturalWidth, photoBounds.height / element.naturalHeight);
        const expected = Math.min(width / element.naturalWidth, height / element.naturalHeight, 1);
        return { stage: { width, height }, photo: { width: photoBounds.width, height: photoBounds.height },
            inset: (expected - actual) * Math.min(element.naturalWidth, element.naturalHeight) };
    });
}

async function main() {
    fs.mkdirSync(output, { recursive: true });
    const rows = [];
    const browser = await chromium.launch();
    try {
        for (const width of [1920, 1440, 1024]) {
            const context = await browser.newContext({ ignoreHTTPSErrors: true, reducedMotion: 'reduce', viewport: { width, height: 945 } });
            try {
                await context.route('**/*', (route) => new URL(route.request().url()).origin === site.origin
                    ? route.continue() : route.abort());
                const page = await context.newPage();
                for (const [slug, carousel] of [['alley-02', false], ['neon-03', true]]) {
                    await page.goto(new URL('/?page=2', site).href, { waitUntil: 'domcontentloaded' });
                    const consent = page.getByRole('button', { name: 'Continue without' });
                    if (await consent.isVisible()) await consent.click();
                    await page.locator('#browse-grid a[href$="/' + slug + '"]').click();
                    const popup = page.locator('#bb-modal-overlay:not([hidden]) .bb-post-ig-image');
                    const popupMetrics = await measure(popup, carousel);
                    rows.push({ width, slug, surface: 'popup', ...popupMetrics });
                    await page.screenshot({ path: path.join(output, slug + '-popup-' + width + '.png'), animations: 'disabled' });
                    await page.goto(new URL('/?view=post&id=' + (carousel ? '3' : '2'), site).href, { waitUntil: 'domcontentloaded' });
                    const post = page.locator('main .bb-post-ig-image');
                    assert.equal(await post.locator('.slider-slide img').count(), carousel ? 3 : 1);
                    const postMetrics = await measure(post, true);
                    rows.push({ width, slug, surface: 'post', ...postMetrics });
                    await page.screenshot({ path: path.join(output, slug + '-post-' + width + '.png'), animations: 'disabled' });
                }
            } finally {
                await context.close();
            }
        }
    } finally {
        await browser.close();
        fs.writeFileSync(path.join(output, 'geometry.json'), JSON.stringify(rows, null, 2) + '\n');
    }
    for (const row of rows) {
        assert.ok(row.inset <= 2, row.surface + ' ' + row.slug + ' at ' + row.width
            + ' has ' + Math.round(row.inset) + 'px of extra image inset');
    }
    console.log('PASS BEATBOX single and carousel photo fit, pop-up and permalink, at 1920/1440/1024');
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});

// ===== SNAPSMACK EOF =====
