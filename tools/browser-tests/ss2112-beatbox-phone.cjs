// SNAPSMACK_EOF_HEADER: retain the final source marker.
'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('./runtime.cjs');

const base = new URL(process.argv[2]);
assert.equal(base.hostname, '127.0.0.1', 'Use a disposable BEATBOX install');
const css = process.argv[3] || path.join(__dirname, '../../skins/beatbox/style.css');

async function pageFor(browser, viewport, isMobile) {
    const page = await browser.newPage({ viewport, isMobile, hasTouch: isMobile, ignoreHTTPSErrors: true });
    await page.route('**/*', (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== base.origin || route.request().resourceType() === 'media') return route.abort();
        if (url.pathname === '/skins/beatbox/style.css') {
            return route.fulfill({ path: css, contentType: 'text/css' });
        }
        return route.continue();
    });
    return page;
}

async function measure(page, pathname) {
    const response = await page.goto(new URL(pathname, base).href, { waitUntil: 'domcontentloaded' });
    assert.equal(response.status(), 200);
    const nav = page.getByRole('navigation', { name: 'Site navigation' });
    return nav.evaluate((element) => ({
        viewport: document.documentElement.clientWidth,
        document: document.documentElement.scrollWidth,
        dividerRights: ['::before', '::after'].map((part) => getComputedStyle(element, part).right),
    }));
}

async function main() {
    const browser = await chromium.launch();
    try {
        for (const width of [390, 360]) {
            const page = await pageFor(browser, { width, height: 844 }, true);
            try {
                for (const pathname of ['/', '/about', '/blogroll', '/archive', '/?view=post&id=3']) {
                    const result = await measure(page, pathname);
                    const label = `${width}px ${pathname}`;
                    assert.equal(result.viewport, width, label);
                    assert.equal(result.document, width, label + ' has horizontal overflow');
                    assert.deepEqual(result.dividerRights, ['0px', '0px'], label + ' divider ends');
                    console.log('PASS ' + label);
                }
            } finally {
                await page.close();
            }
        }
        for (const width of [769, 800, 900, 935, 936, 937, 938, 1023, 1024, 1440, 1920]) {
            const page = await pageFor(browser, { width, height: 900 }, false);
            try {
                const result = await measure(page, '/');
                assert.equal(result.document, result.viewport, `${width}px desktop has horizontal overflow`);
                const overhang = Math.min(2, Math.max(0, (width - 935) / 2));
                assert.deepEqual(result.dividerRights, [`${-overhang}px`, `${-overhang}px`], `${width}px divider ends`);
                console.log(`PASS ${width}px desktop`);
            } finally {
                await page.close();
            }
        }
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
// ===== SNAPSMACK EOF =====
