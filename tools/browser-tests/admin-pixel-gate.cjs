// SNAPSMACK_EOF_HEADER
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const os = require('node:os');
const { chromium } = require('./runtime.cjs');
const { assertAdminResponseBody } = require('./admin-response-check.cjs');

const pages = [
    ['dashboard', '/smack-admin.php', /^SYSTEM DASHBOARD$/i],
    ['new-post', '/smack-post-solo.php', /^NEW POST$/i],
    ['archive', '/smack-manage.php', /^MANAGE ARCHIVE/i],
    ['settings', '/smack-settings.php', /^CONFIGURATION$/i],
    ['media', '/smack-media.php', /^MEDIA LIBRARY$/i],
];
const viewports = [
    { width: 1920, height: 1080 },
    { width: 1366, height: 900 },
    { width: 768, height: 1050 },
];
const baselineRoot = path.join(__dirname, 'baselines', 'admin');
const fixtureTime = new Date('2026-10-01T18:00:00Z');
const fixtureFooterVersion = '0.7.1014D';

async function openPage(page, origin, route) {
    const response = await page.goto(origin + route, { waitUntil: 'load' });
    assert.equal(response.status(), 200, route);
    assert.equal(new URL(page.url()).pathname, route, `Redirected from ${route}`);
    assertAdminResponseBody(await page.locator('body').innerText(), route);
}

async function captureTabletComposer(page, browser, filename) {
    // Chromium's fullPage capture clips the composer at this width. Scroll
    // the real viewport and use the overlap to keep the sticky bar only once.
    const { bodyScroll, height, visibleHeight } = await page.evaluate(() => {
        const root = document.scrollingElement;
        const body = document.body;
        const bodyScroll = body.scrollHeight - body.clientHeight > root.scrollHeight - root.clientHeight;
        const scroller = bodyScroll ? body : root;
        return { bodyScroll, height: scroller.scrollHeight, visibleHeight: scroller.clientHeight };
    });
    const { width } = page.viewportSize();
    const tiles = [];
    // SS-1979: the first piece was taken without a scroll, and Chrome then drew some rounded
    // corners one of two ways (9 pixels, 1 or 2 shades), so the same commit failed one run
    // in two. Scroll to the end and back first, so every piece is drawn after a scroll.
    await page.evaluate(async ({ bodyScroll, height }) => {
        const scroller = bodyScroll ? document.body : document.scrollingElement;
        for (const top of [height, 0]) {
            scroller.scrollTo({ top, behavior: 'instant' });
            for (let frame = 0; frame < 3; frame++) {
                await new Promise(resolve => requestAnimationFrame(resolve));
            }
        }
    }, { bodyScroll, height });
    for (let covered = 0; covered < height;) {
        const top = await page.evaluate(async ({ bodyScroll, top }) => {
            const scroller = bodyScroll ? document.body : document.scrollingElement;
            scroller.scrollTo({ top, behavior: 'instant' });
            // Wait for the scrolled frame to paint before requesting a tile.
            for (let frame = 0; frame < 3; frame++) {
                await new Promise(resolve => requestAnimationFrame(resolve));
            }
            return scroller.scrollTop;
        }, { bodyScroll, top: Math.max(0, covered - 128) });
        const end = Math.min(height, top + visibleHeight);
        assert.ok(end > covered, 'Tablet composer stopped scrolling before the end');
        const capture = await page.screenshot({ animations: 'disabled', caret: 'hide' });
        tiles.push({ png: capture.toString('base64'), skip: covered - top, start: covered, count: end - covered });
        covered = end;
    }
    const decoder = await browser.newPage();
    try {
        const png = await decoder.evaluate(async ({ tiles, width, height }) => {
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const ctx = canvas.getContext('2d');
            for (const tile of tiles) {
                const img = new Image();
                img.src = 'data:image/png;base64,' + tile.png;
                await img.decode();
                ctx.drawImage(img, 0, tile.skip, width, tile.count, 0, tile.start, width, tile.count);
            }
            return canvas.toDataURL().split(',')[1];
        }, { tiles, width, height });
        await fs.writeFile(filename, Buffer.from(png, 'base64'));
    } finally {
        await decoder.close();
    }
}

async function capture(browser, origin, output, sourceVersion) {
    await fs.mkdir(output, { recursive: true });
    const context = await browser.newContext({
        deviceScaleFactor: 1, locale: 'en-CA', timezoneId: 'America/Edmonton',
        ignoreHTTPSErrors: true, colorScheme: 'dark', serviceWorkers: 'block',
    });
    try {
        await context.route('**/*', route => new URL(route.request().url()).origin === origin
            ? route.continue()
            : route.abort());
        const page = await context.newPage();
        await page.clock.setFixedTime(fixtureTime);
        const loginPath = '/fixture-admin-entry';
        await openPage(page, origin, loginPath);
        await page.locator('#username').fill('fixture-owner');
        await page.locator('#password').fill(process.env.FIXTURE_PASSWORD);
        await Promise.all([
            page.waitForURL(url => url.pathname !== loginPath),
            page.locator('#password').locator('..').locator('..').locator('button[type=submit]').first().click(),
        ]);
        // Exercise the real authenticated route without changing the 15 screenshot baselines.
        await openPage(page, origin, '/smack-appearance-solo.php');
        await page.locator('button[name="save_solo_appearance"]').waitFor({ state: 'visible' });
        for (const viewport of viewports) {
            await page.setViewportSize(viewport);
            for (const [name, route, title] of pages) {
                await openPage(page, origin, route);
                assert.match((await page.locator('.main h2').first().innerText()).trim(), title);
                // Keep the controls and their layout visible. Stabilize only the
                // two presentation values that depend on the fixture host.
                if (name === 'dashboard') {
                    await page.getByText(/^DISK USAGE \(/).evaluate(label => {
                        label.textContent = 'DISK USAGE (25%)';
                        label.nextElementSibling.textContent = '25.00 GB of 100.00 GB';
                        label.nextElementSibling.nextElementSibling.querySelector('.progress-bar').style.width = '25%';
                    });
                }
                if (name === 'new-post') {
                    await page.locator('input[name="title"]').focus();
                    await page.locator('input[type="datetime-local"][name="img_date"]').evaluate(input => {
                        input.value = '2026-10-01T12:00';
                    });
                }
                // Check what the CMS actually printed, then pin just the
                // version token. The footer's remaining text and geometry
                // still participate in the exact pixel comparison.
                const footerVersion = await page.locator('#admin-universal-footer > .footer-right')
                    .evaluate((footer, { sourceVersion, fixtureVersion }) => {
                        const text = footer.firstChild;
                        if (text?.nodeType !== Node.TEXT_NODE) return null;
                        const pattern = /^(\s*SNAPSMACK\s+[A-Z]+\s+)(\d+\.\d+\.\d+D?)(?=\s+©)/;
                        const found = text.nodeValue.match(pattern)?.[2];
                        if (found === sourceVersion) {
                            text.nodeValue = text.nodeValue.replace(pattern, (_, prefix) => prefix + fixtureVersion);
                        }
                        return found ?? null;
                    }, { sourceVersion, fixtureVersion: fixtureFooterVersion });
                assert.equal(footerVersion, sourceVersion, `Unexpected footer version on ${route}`);
                await page.evaluate(async () => {
                    await document.fonts.ready;
                    for (const img of document.images) {
                        img.loading = 'eager';
                    }
                    await Promise.allSettled([...document.images].map(img => img.decode()));
                    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                });
                const filename = path.join(output, `${name}-${viewport.width}.png`);
                if (name === 'new-post' && viewport.width === 768) {
                    await captureTabletComposer(page, browser, filename);
                } else {
                    await page.screenshot({ path: filename, fullPage: true, animations: 'disabled', caret: 'hide' });
                }
            }
        }
    } finally {
        await context.close();
    }
}

async function compare(browser, expectedRoot, actualRoot, evidenceRoot) {
    const decoder = await browser.newPage();
    const results = [];
    try {
        for (const { width } of viewports) {
            for (const [name] of pages) {
                const file = `${name}-${width}.png`;
                const expected = await fs.readFile(path.join(expectedRoot, file)).catch(error => {
                    if (error.code === 'ENOENT') return null;
                    throw error;
                });
                const actual = await fs.readFile(path.join(actualRoot, file));
                if (expected?.equals(actual)) continue;
                const result = expected ? await decoder.evaluate(async ([before, after]) => {
                    async function pixels(encoded) {
                        const img = new Image();
                        img.src = 'data:image/png;base64,' + encoded;
                        await img.decode();
                        const canvas = document.createElement('canvas');
                        canvas.width = img.naturalWidth;
                        canvas.height = img.naturalHeight;
                        const ctx = canvas.getContext('2d');
                        ctx.drawImage(img, 0, 0);
                        return { width: canvas.width, height: canvas.height, canvas, ctx,
                            data: ctx.getImageData(0, 0, canvas.width, canvas.height).data };
                    }
                    const a = await pixels(before);
                    const b = await pixels(after);
                    const dimensions = { expected: [a.width, a.height], actual: [b.width, b.height] };
                    if (a.width !== b.width || a.height !== b.height) return { dimensions, changed: null };
                    const diff = b.ctx.createImageData(b.width, b.height);
                    let changed = 0;
                    for (let i = 0; i < a.data.length; i += 4) {
                        if (a.data[i] === b.data[i] && a.data[i + 1] === b.data[i + 1] &&
                            a.data[i + 2] === b.data[i + 2] && a.data[i + 3] === b.data[i + 3]) continue;
                        changed++;
                        diff.data[i] = diff.data[i + 3] = 255;
                    }
                    if (!changed) return { dimensions, changed };
                    b.ctx.putImageData(diff, 0, 0);
                    return { dimensions, changed, diff: b.canvas.toDataURL().split(',')[1] };
                }, [expected.toString('base64'), actual.toString('base64')]) : { missing: true };
                if (result.changed === 0) continue;
                const { diff, ...report } = result;
                results.push({ file, ...report });
                await fs.mkdir(evidenceRoot, { recursive: true });
                if (expected) await fs.writeFile(path.join(evidenceRoot, `expected-${file}`), expected);
                if (diff) await fs.writeFile(path.join(evidenceRoot, `diff-${file}`), Buffer.from(diff, 'base64'));
            }
        }
    } finally {
        await decoder.close();
    }
    if (results.length) await fs.writeFile(path.join(evidenceRoot, 'differences.json'), JSON.stringify(results, null, 2));
    return results;
}

async function main() {
    const [origin, output, mode] = process.argv.slice(2);
    assert.match(origin ?? '', /^https?:\/\/127\.0\.0\.1:\d+$/, 'Use the loopback admin fixture');
    assert.ok(output && process.env.FIXTURE_PASSWORD, 'Pass an output directory and fixture credentials');
    assert.ok(mode === undefined || mode === '--candidate', 'Expected --candidate or no mode');
    const outputRoot = path.resolve(output);
    const relativeToBaselines = path.relative(baselineRoot, outputRoot);
    assert.ok(relativeToBaselines.startsWith('..' + path.sep), 'Capture outside the baseline directory');
    const constants = await fs.readFile(path.join(__dirname, '../../core/constants.php'), 'utf8');
    const sourceVersion = constants.match(
        /^\s*define\(\s*['"]SNAPSMACK_VERSION_SHORT['"]\s*,\s*['"](\d+\.\d+\.\d+D?)['"]\s*\);/m,
    )?.[1];
    assert.ok(sourceVersion, 'Expected the core build version in core/constants.php');
    const browser = await chromium.launch();
    try {
        const environment = { chrome: browser.version(), os: os.release(), platform: process.platform, arch: process.arch };
        await fs.mkdir(path.dirname(outputRoot), { recursive: true });
        await fs.mkdir(outputRoot);
        const actual = path.join(outputRoot, 'actual');
        if (!mode) {
            const approved = JSON.parse(await fs.readFile(path.join(baselineRoot, 'environment.json'), 'utf8'));
            assert.deepEqual(environment, approved, 'Use the same browser and OS as the approved baselines');
        }
        await capture(browser, origin, actual, sourceVersion);
        const expected = mode === '--candidate' ? path.join(outputRoot, 'repeat') : baselineRoot;
        if (mode) await capture(browser, origin, expected, sourceVersion);
        const results = await compare(browser, expected, actual, path.join(outputRoot, 'differences'));
        assert.equal(results.length, 0, `Admin pixel differences: ${outputRoot}`);
        if (mode) await fs.writeFile(path.join(actual, 'environment.json'), JSON.stringify(environment, null, 2) + '\n');
        console.log(`PASS: ${pages.length * viewports.length} admin PNGs (${mode ? 'repeatable candidate' : 'approved baseline'})`);
    } finally {
        await browser.close();
    }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
