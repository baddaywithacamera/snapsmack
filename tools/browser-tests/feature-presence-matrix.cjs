// SNAPSMACK_EOF_HEADER: end this file with the canonical SNAPSMACK EOF marker.

/**
 * Rendered feature-presence matrix for every skin.
 *
 * A PASS means the control was visible/clickable at all supported widths (and,
 * for keyboard/lightbox, that the declared engine actually responded). A FAIL
 * is measured browser evidence. NOT CHECKED and NOT APPLICABLE are deliberate
 * states; absence is never silently promoted to a pass.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const seam = process.env.SNAP_BROWSER_SEAM_ROOT || path.resolve(__dirname, '../..');
const { chromium } = require(path.join(seam, 'tools/browser-tests/runtime.cjs'));
const root = path.resolve(__dirname, '../..');
const out = process.env.SNAP_FEATURE_FIXTURES || fs.mkdtempSync(path.join(os.tmpdir(), 'snapsmack-feature-presence-'));
const reportPath = process.env.SNAP_FEATURE_REPORT || path.join(out, 'feature-presence-report.json');
const widths = [1920, 1440, 1024];
const features = [
    'consent', 'likes', 'downloads', 'lightbox', 'search', 'navigation',
    'archive-controls', 'archive-continuation', 'comments', 'help',
    'telemetry-eligibility', 'keyboard', 'prev-next'
];

function generateFixtures() {
    const skins = fs.readdirSync(path.join(root, 'skins'), { withFileTypes: true })
        .filter(entry => entry.isDirectory())
        .map(entry => entry.name).sort();
    assert.ok(skins.length, 'No skin directories found');
    for (const skin of skins) {
        for (const requiredFile of ['layout.php', 'manifest.json']) {
            const file = path.join(root, 'skins', skin, requiredFile);
            assert.ok(fs.statSync(file, { throwIfNoEntry: false })?.isFile(), `${skin}: missing ${requiredFile}`);
        }
    }
    const pages = [];
    for (const skin of skins) {
        const result = spawnSync('php', ['tools/browser-tests/feature-presence-fixtures.php', out, skin], {
            cwd: root, encoding: 'utf8'
        });
        if (result.status !== 0) throw new Error(result.stderr || result.stdout || `fixture generation failed for ${skin}`);
        const generated = JSON.parse(fs.readFileSync(path.join(out, 'index.json'), 'utf8')).pages;
        assert.equal(generated.length, 1, `${skin}: expected one isolated fixture`);
        pages.push(generated[0]);
    }
    fs.writeFileSync(path.join(out, 'index.json'), JSON.stringify({ pages }, null, 2));
    console.log(`${pages.length} isolated solo pages written to ${out}`);
    return skins;
}

function declared(page, feature) {
    const scripts = page.require_scripts || [];
    const community = Array.isArray(page.features?.community) ? page.features.community : [];
    const capabilities = page.capabilities || [];
    const carousel = page.site_mode === 'carousel';
    if (feature === 'likes') return community.includes('likes') || page.community_likes === '1'
        ? ['REQUIRED', 'manifest declares community likes'] : ['NOT APPLICABLE', 'manifest does not declare likes'];
    if (feature === 'comments') return community.includes('comments') || capabilities.includes('comments') || page.community_comments === '1'
        ? ['REQUIRED', 'manifest declares comments'] : ['NOT APPLICABLE', 'manifest does not declare comments'];
    if (feature === 'lightbox' && page.kind === 'single') return scripts.includes('smack-lightbox')
        ? ['REQUIRED', 'long-form manifest requires smack-lightbox for inline story media']
        : ['NOT APPLICABLE', 'long-form manifest does not declare an inline-media lightbox'];
    if (feature === 'lightbox') return scripts.includes('smack-lightbox')
        ? ['REQUIRED', 'manifest requires smack-lightbox'] : ['NOT APPLICABLE', 'manifest does not require smack-lightbox'];
    if (feature === 'keyboard' && carousel) return scripts.includes('smack-keyboard') && scripts.includes('smack-slider')
        ? ['REQUIRED', 'carousel declares keyboard and slider engines for modal cursor navigation']
        : ['NOT APPLICABLE', 'carousel does not declare modal cursor navigation'];
    if (feature === 'keyboard') return page.kind === 'photo'
        ? ['REQUIRED', 'core supplies keyboard navigation to every photoblog solo entry']
        : ['NOT APPLICABLE', 'long-form single entry has no image-order keyboard contract'];
    if (feature === 'help') return carousel
        ? ['NOT APPLICABLE', 'carousel mode deliberately omits F1 help']
        : ['REQUIRED', 'core supplies F1 help to every non-carousel public page'];
    if (feature === 'search') return scripts.includes('smack-gram-search')
        ? ['REQUIRED', 'manifest requires smack-gram-search']
        : ['NOT APPLICABLE', 'manifest does not declare a public search control'];
    if (feature === 'navigation') return ['REQUIRED', 'every public skin needs site navigation'];
    if (feature === 'prev-next' && carousel) return scripts.includes('smack-slider')
        ? ['REQUIRED', 'carousel declares slider controls for multi-photo modal navigation']
        : ['NOT APPLICABLE', 'carousel does not declare slider controls'];
    if (feature === 'prev-next') return page.kind === 'photo'
        ? ['REQUIRED', 'photoblog solo entry has previous and next targets'] : ['NOT APPLICABLE', 'long-form single entry has no image-order contract'];
    if (feature === 'archive-controls') return page.kind === 'single'
        ? ['NOT APPLICABLE', 'SMACKTALK has one story-feed layout rather than photograph archive controls']
        : ['REQUIRED', 'every photograph archive exposes its prepared controls'];
    if (feature === 'archive-continuation') return ['REQUIRED', 'every archive or story feed continues through endless scroll'];
    if (feature === 'downloads' && carousel) return ['NOT APPLICABLE', 'carousel modal fragment contract does not expose downloads'];
    if (feature === 'downloads') return page.kind === 'photo'
        ? ['REQUIRED', 'runtime supplied a prepared download link for this photoblog entry']
        : ['NOT APPLICABLE', 'long-form single entry has no photo-download contract'];
    if (feature === 'consent') return ['REQUIRED', 'core supplies the consent choice on a fresh public request'];
    if (feature === 'telemetry-eligibility') {
        if (carousel) return ['REQUIRED', 'carousel landing feed is eligible for Scroll Time'];
        if (page.site_mode === 'smacktalk') return ['REQUIRED', 'SMACKTALK story is eligible for Scroll Time'];
        return ['REQUIRED', 'photoblog archive is eligible for Scroll Time'];
    }
    return ['UNVERIFIED', 'classification pending'];
}

async function visibleCount(page, selector) {
    return page.locator(selector).evaluateAll(elements => elements.filter(element => {
        const style = getComputedStyle(element);
        const rect = element.getBoundingClientRect();
        return style.display !== 'none' && style.visibility !== 'hidden' && Number(style.opacity) > 0
            && rect.width > 0 && rect.height > 0;
    }).length);
}

async function clickFirstVisible(page, selectors) {
    for (const selector of selectors) {
        const candidates = page.locator(selector);
        const count = await candidates.count();
        for (let index = 0; index < count; index++) {
            const candidate = candidates.nth(index);
            if (!await candidate.isVisible()) continue;
            await candidate.click({ force: true });
            await page.waitForTimeout(100);
            return true;
        }
    }
    return false;
}

async function revealCommunity(page) {
    const communitySelector = '.ss-community, .ss-comment-form, .ss-like-btn, .ss-cdock-heart, [data-like]';
    if ((await visibleCount(page, communitySelector)) > 0) return true;
    const controls = [
        '#show-comments',
        '[data-pane="comments"]',
        '[data-ss-target*="community"]',
        '[aria-label*="comment" i]',
        'a[href="#comments"]',
        'button[title*="comment" i]'
    ];
    const clicked = await clickFirstVisible(page, controls);
    return clicked && (await visibleCount(page, communitySelector)) > 0;
}

async function revealSearch(page) {
    const searchSelector = 'input[type="search"], form[role="search"], [data-wall-search], [data-search-dock]';
    if ((await visibleCount(page, searchSelector)) > 0) return true;
    const clicked = await clickFirstVisible(page, [
        '.gsd-toggle',
        '[data-search-toggle]',
        '[aria-label="Search"]',
        '[title="Search"]',
        'a[href="#search"]'
    ]);
    return clicked && (await visibleCount(page, searchSelector)) > 0;
}

async function measureArchive(page) {
    const controls = await visibleCount(page, '.archive-controls, .archive-filter-row, [data-archive-layout]');
    const continuation = await page.locator(
        '[id$="-sentinel"][data-next], [id$="-sentinel"][data-next-url], '
        + '.scroll-wall-sentinel[data-next], [data-has-more="1"][data-next]'
    ).count();
    return { pass: controls > 0 && continuation > 0, controls, continuation };
}

function telemetryFixtureFile(fixture) {
    if (fixture.site_mode === 'carousel') return fixture.landing_file;
    if (fixture.site_mode === 'smacktalk') return fixture.file;
    return fixture.archive_file;
}

function startFixtureServer(fixtureIndex) {
    const fixtureBySkin = new Map(fixtureIndex.map(fixture => [fixture.skin, fixture]));
    const contentTypes = { '.html': 'text/html; charset=utf-8', '.svg': 'image/svg+xml', '.json': 'application/json' };
    const server = http.createServer((request, response) => {
        const requestUrl = new URL(request.url, 'http://127.0.0.1');
        if (requestUrl.pathname === '/previous' || requestUrl.pathname === '/next') {
            response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            response.end('<!doctype html><title>Fixture navigation destination</title>');
            return;
        }
        const modalMatch = requestUrl.pathname.match(/^\/modal\/([^/]+)\/[^/]+$/);
        let relative = requestUrl.pathname.replace(/^\/+/, '');
        if (modalMatch && requestUrl.searchParams.get('modal') === '1') {
            const fixture = fixtureBySkin.get(decodeURIComponent(modalMatch[1]));
            relative = fixture?.modal_file || '';
        }
        const absolute = path.resolve(out, relative || 'index.json');
        if (!absolute.startsWith(path.resolve(out) + path.sep) || !fs.existsSync(absolute) || !fs.statSync(absolute).isFile()) {
            response.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8' });
            response.end('Not found');
            return;
        }
        response.writeHead(200, { 'Content-Type': contentTypes[path.extname(absolute)] || 'application/octet-stream' });
        response.end(fs.readFileSync(absolute));
    });
    return new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', () => {
            const address = server.address();
            resolve({ server, baseUrl: `http://127.0.0.1:${address.port}/` });
        });
    });
}

function fixtureUrl(baseUrl, file) {
    return new URL(file, baseUrl).href;
}

async function freshPage(browser, viewport) {
    const page = await browser.newPage({ viewport });
    await page.context().clearCookies();
    await page.addInitScript(() => {
        localStorage.clear();
        sessionStorage.clear();
    });
    return page;
}

async function ensureCarouselModal(page) {
    const overlay = page.locator('[data-grid-url][id$="-modal-overlay"]');
    if (await overlay.count() && await overlay.isVisible()) return true;
    const tile = page.locator('#browse-grid article a, .public-grid article a').first();
    if (!await tile.count() || !await tile.isVisible()) return false;
    await tile.click({ force: true });
    try {
        await overlay.waitFor({ state: 'visible', timeout: 2500 });
    } catch (_) {
        return false;
    }
    return true;
}

async function followKeyboardDestination(page, key, expected) {
    const destination = page.waitForURL(url => url.href === expected, { waitUntil: 'commit', timeout: 1500 })
        .then(() => true, error => {
            if (error.name !== 'TimeoutError') throw error;
            return false;
        });
    await page.keyboard.press(key);
    return destination;
}

async function measure(page, feature, fixture = null) {
    const carousel = fixture?.site_mode === 'carousel';
    if (carousel && ['likes', 'comments', 'lightbox', 'keyboard', 'prev-next'].includes(feature)) {
        if (!await ensureCarouselModal(page)) return false;
    }
    if (feature === 'archive-controls') {
        return (await measureArchive(page)).controls > 0;
    }
    if (feature === 'archive-continuation') {
        return (await measureArchive(page)).continuation > 0;
    }
    if (feature === 'navigation') {
        return (await visibleCount(page, 'nav[aria-label*="navigation" i] a, nav.navigation a, a[href="/archive"], a[href="/about"], a[href="/blogroll"]')) > 0;
    }
    if (feature === 'comments') {
        if (carousel) {
            const modalSurface = page.locator('[data-grid-url][id$="-modal-overlay"] article, [data-grid-url][id$="-modal-overlay"]').first();
            if (await modalSurface.count()) {
                await modalSurface.hover({ force: true });
                await page.waitForTimeout(100);
            }
            const communityExists = (await page.locator('.ss-community, .ss-comment-form').count()) > 0;
            const accessVisible = (await visibleCount(page, '[data-ss-action="scroll-to"][aria-label*="comment" i], [aria-label*="comment" i]')) > 0;
            const communityVisible = (await visibleCount(page, '.ss-community, .ss-comment-form')) > 0;
            return communityExists && (accessVisible || communityVisible);
        }
        await revealCommunity(page);
        return (await visibleCount(page, '.ss-community, .ss-comment-form')) > 0;
    }
    if (feature === 'likes') {
        await revealCommunity(page);
        return (await visibleCount(page, '.ss-like-btn, .ss-cdock-heart, [data-like]')) > 0;
    }
    if (feature === 'prev-next') {
        if (carousel) {
            return (await visibleCount(page, '.ss-slider .slider-arrow-left')) > 0
                && (await visibleCount(page, '.ss-slider .slider-arrow-right')) > 0;
        }
        return (await visibleCount(page, 'a[rel="prev"]')) > 0 && (await visibleCount(page, 'a[rel="next"]')) > 0;
    }
    if (feature === 'downloads') return (await visibleCount(page, 'a[download], a[href*="/download"], .photo-download, .snap-download-btn')) > 0;
    if (feature === 'search') return revealSearch(page);
    if (feature === 'lightbox') {
        const image = page.locator('img[data-lightbox-src], img.post-image, img.pg-post-image').first();
        if (!await image.count() || !await image.isVisible()) return false;
        await image.click({ force: true });
        await page.waitForTimeout(120);
        const opened = await visibleCount(page, '#ss-lightbox-overlay, dialog[open], .lightbox.is-open, .wall-viewer[open]');
        await page.keyboard.press('Escape');
        return opened > 0;
    }
    if (feature === 'keyboard') {
        if (carousel) {
            const tiles = await page.locator('#browse-grid article a, .public-grid article a')
                .evaluateAll(links => links.map(link => link.href));
            const current = tiles.indexOf(page.url());
            const next = current >= 0 ? tiles[current + 1] : undefined;
            if (!next || next === page.url()) return false;
            if (!await followKeyboardDestination(page, 'ArrowRight', next)) return false;
            return page.locator('[data-grid-url][id$="-modal-overlay"]').isVisible();
        }
        const before = page.url();
        const arrows = [
            ['ArrowRight', 'prev'],
            ['ArrowLeft', 'next'],
        ];
        for (const [key, relation] of arrows) {
            const link = page.locator(`a[rel="${relation}"][href]`).first();
            if (!await link.count()) return false;
            const href = await link.getAttribute('href');
            if (!href) return false;
            const expected = new URL(href, before).href;
            if (expected === before) return false;

            if (!await followKeyboardDestination(page, key, expected)) return false;
            await page.goto(before, { waitUntil: 'load' });
        }
        return true;
    }
    if (feature === 'help') {
        await page.keyboard.press('F1');
        await page.waitForTimeout(80);
        const shown = await visibleCount(page, '#snap-public-help-backdrop, dialog[open][aria-label*="help" i], [role="dialog"][data-help]');
        await page.keyboard.press('Escape');
        return shown > 0;
    }
    if (feature === 'consent') {
        return (await visibleCount(page, '#snap-consent-banner #snap-consent-accept')) > 0
            && (await visibleCount(page, '#snap-consent-banner #snap-consent-decline')) > 0;
    }
    if (feature === 'telemetry-eligibility') {
        return (await page.locator(
            '#ss-scrolltime[data-hit]:not([data-hit=""])[data-token]:not([data-token=""])[data-endpoint]:not([data-endpoint=""])'
        ).count()) === 1;
    }
    return null;
}

async function negativeControl(browser, fixture, feature, control, baseUrl) {
    const page = await freshPage(browser, { width: 1440, height: 1000 });
    try {
        await page.goto(fixtureUrl(baseUrl, fixture.file), { waitUntil: 'load' });
        if (feature !== 'consent' && await page.locator('#snap-consent-decline').count()) {
            await page.locator('#snap-consent-decline').click({ force: true });
            await page.waitForTimeout(400);
        }
        const before = await measure(page, feature, fixture);
        assert.equal(before, true, `${fixture.skin}: ${feature} needs one passing fixture for its negative control`);
        if (feature === 'keyboard') {
            await page.goto(fixtureUrl(baseUrl, fixture.file), { waitUntil: 'load' });
        }
        if (typeof control === 'string') {
            await page.evaluate(value => document.querySelectorAll(value).forEach(element => element.remove()), control);
        } else {
            await control.mutate(page);
        }
        const after = await measure(page, feature, fixture);
        assert.equal(after, false, `${fixture.skin}: ${feature} detector did not fail after control removal`);
        return {
            feature,
            skin: fixture.skin,
            status: 'PASS',
            mutation: typeof control === 'string' ? `removed ${control}` : control.label
        };
    } finally {
        await page.close();
    }
}

(async () => {
    const skins = generateFixtures();
    const fixtureIndex = JSON.parse(fs.readFileSync(path.join(out, 'index.json'), 'utf8')).pages;
    assert.deepEqual(fixtureIndex.map(fixture => fixture.skin), skins, 'the matrix must cover every discovered skin');
    const { server, baseUrl } = await startFixtureServer(fixtureIndex);
    const browser = await chromium.launch({ channel: 'chrome' });
    const matrix = [];
    try {
        for (const fixture of fixtureIndex) {
            const cells = {};
            for (const feature of features) {
                const [requirement, reason] = declared(fixture, feature);
                cells[feature] = { requirement, reason, status: requirement === 'NOT APPLICABLE' ? 'NOT APPLICABLE' : 'NOT CHECKED', widths: {} };
            }
            for (const width of widths) {
                const page = await freshPage(browser, { width, height: 1000 });
                page.setDefaultTimeout(2500);
                const primaryFile = fixture.site_mode === 'carousel' ? fixture.landing_file : fixture.file;
                await page.goto(fixtureUrl(baseUrl, primaryFile), { waitUntil: 'load' });
                for (const feature of features) {
                    const cell = cells[feature];
                    if (cell.requirement !== 'REQUIRED') continue;
                    if (feature === 'archive-controls' || feature === 'archive-continuation'
                        || feature === 'telemetry-eligibility') continue;
                    // Help and lightbox probes can leave focus or an overlay
                    // that legitimately intercepts the solo navigation keys.
                    if (feature === 'keyboard'
                        || (fixture.site_mode === 'carousel' && ['likes', 'comments', 'lightbox', 'prev-next'].includes(feature))) {
                        await page.goto(fixtureUrl(baseUrl, primaryFile), { waitUntil: 'load' });
                    }
                    const value = await measure(page, feature, fixture);
                    if (value === null) continue;
                    cell.widths[String(width)] = value ? 'PASS' : 'FAIL';
                    if (feature === 'consent' && value) {
                        await page.locator('#snap-consent-decline').click({ force: true });
                        await page.waitForTimeout(400);
                    }
                    if (feature === 'keyboard' && page.url() !== fixtureUrl(baseUrl, primaryFile)) {
                        await page.goto(fixtureUrl(baseUrl, primaryFile), { waitUntil: 'load' });
                    }
                }
                await page.close();

                const archivePage = await freshPage(browser, { width, height: 1000 });
                archivePage.setDefaultTimeout(2500);
                await archivePage.addInitScript(() => {
                    window.IntersectionObserver = class {
                        observe() {}
                        unobserve() {}
                        disconnect() {}
                        takeRecords() { return []; }
                    };
                });
                await archivePage.route('**/archive?*', route => route.abort());
                await archivePage.goto(fixtureUrl(baseUrl, fixture.archive_file), { waitUntil: 'load' });
                const archiveValue = await measureArchive(archivePage);
                if (cells['archive-controls'].requirement === 'REQUIRED') {
                    cells['archive-controls'].widths[String(width)] = archiveValue.controls > 0 ? 'PASS' : 'FAIL';
                    cells['archive-controls'].observations ??= {};
                    cells['archive-controls'].observations[String(width)] = {
                        visible_control_count: archiveValue.controls
                    };
                }
                cells['archive-continuation'].widths[String(width)] = archiveValue.continuation > 0 ? 'PASS' : 'FAIL';
                cells['archive-continuation'].observations ??= {};
                cells['archive-continuation'].observations[String(width)] = {
                    continuation_marker_count: archiveValue.continuation
                };
                await archivePage.close();

                const telemetryFile = telemetryFixtureFile(fixture);
                assert.ok(telemetryFile, `${fixture.skin}: missing eligible telemetry fixture`);
                const telemetryPage = await freshPage(browser, { width, height: 1000 });
                telemetryPage.setDefaultTimeout(2500);
                await telemetryPage.goto(fixtureUrl(baseUrl, telemetryFile), { waitUntil: 'load' });
                const telemetryValue = await measure(telemetryPage, 'telemetry-eligibility', fixture);
                cells['telemetry-eligibility'].widths[String(width)] = telemetryValue ? 'PASS' : 'FAIL';
                await telemetryPage.close();
            }
            for (const cell of Object.values(cells)) {
                const values = Object.values(cell.widths);
                if (values.length) cell.status = values.every(value => value === 'PASS') ? 'PASS' : 'FAIL';
            }
            matrix.push({ skin: fixture.skin, version: fixture.version, kind: fixture.kind, features: cells });
        }

        const controls = [];
        const controlSpecs = {
            navigation: 'nav[aria-label*="navigation" i],nav.navigation,a[href="/archive"],a[href="/about"],a[href="/blogroll"]',
            comments: '.ss-community,.ss-comment-form',
            likes: '.ss-like-btn,.ss-cdock-heart,[data-like]',
            downloads: 'a[download],a[href*="/download"],.photo-download,.snap-download-btn',
            'prev-next': 'a[rel="prev"],a[rel="next"]',
            lightbox: 'img[data-lightbox-src],img.post-image,img.pg-post-image',
            search: {
                label: 'removed search controls and search surface',
                mutate: page => page.evaluate(() => {
                    const selector = [
                        'input[type="search"]', 'form[role="search"]', '[data-wall-search]', '[data-search-dock]',
                        '.search-toggle', '.search-button', '[data-search-toggle]', 'button[aria-label*="search" i]',
                        'a[aria-label*="search" i]', 'a[href="#search"]'
                    ].join(',');
                    document.querySelectorAll(selector).forEach(element => element.remove());
                })
            },
            consent: '#snap-consent-banner',
            'archive-controls': '.archive-controls,.archive-filter-row,[data-archive-layout]',
            'archive-continuation': '[id$="-sentinel"][data-next],[id$="-sentinel"][data-next-url],.scroll-wall-sentinel[data-next],[data-has-more="1"][data-next]',
            'telemetry-eligibility': '#ss-scrolltime',
            keyboard: {
                label: 'blocked ArrowLeft and ArrowRight before the skin keyboard handler',
                mutate: page => page.evaluate(() => {
                    window.addEventListener('keydown', event => {
                        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
                        event.preventDefault();
                        event.stopImmediatePropagation();
                    }, true);
                })
            },
            help: {
                label: 'blocked F1 before the public help handler',
                mutate: page => page.evaluate(() => {
                    window.addEventListener('keydown', event => {
                        if (event.key !== 'F1') return;
                        event.preventDefault();
                        event.stopImmediatePropagation();
                    }, true);
                })
            }
        };
        for (const [feature, control] of Object.entries(controlSpecs)) {
            const passing = fixtureIndex.filter((fixture, index) => matrix[index].features[feature].status === 'PASS');
            const samples = feature === 'keyboard'
                ? [passing.find(fixture => fixture.site_mode !== 'carousel'), passing.find(fixture => fixture.site_mode === 'carousel')]
                : [passing[0]];
            for (const fixture of samples) {
                assert.ok(fixture, `no passing ${feature} fixture available for negative control`);
                let controlFixture = fixture;
                if (feature === 'archive-controls' || feature === 'archive-continuation') {
                    controlFixture = { ...fixture, file: fixture.archive_file };
                } else if (feature === 'telemetry-eligibility') {
                    controlFixture = { ...fixture, file: telemetryFixtureFile(fixture) };
                } else if (fixture.site_mode === 'carousel') {
                    controlFixture = { ...fixture, file: fixture.landing_file };
                }
                controls.push(await negativeControl(browser, controlFixture, feature, control, baseUrl));
            }
        }

        const summary = {};
        for (const feature of features) {
            summary[feature] = { PASS: 0, FAIL: 0, 'NOT CHECKED': 0, 'NOT APPLICABLE': 0 };
            for (const row of matrix) summary[feature][row.features[feature].status]++;
        }
        const report = {
            generated_at: new Date().toISOString(), widths, page_type: 'solo entry, carousel landing/modal, and archive',
            meaning: 'PASS is rendered/browser measured; NOT CHECKED and NOT APPLICABLE are not passes.',
            summary, negative_controls: controls, skins: matrix
        };
        fs.writeFileSync(reportPath, JSON.stringify(report, null, 2));
        console.log(JSON.stringify(summary, null, 2));
        console.log(`PASS: ${matrix.length} skins classified; negative controls proved ${controls.map(item => item.feature).join(', ')}`);
        console.log(`Report: ${reportPath}`);
    } finally {
        await browser.close();
        await new Promise(resolve => server.close(resolve));
    }
})().catch(error => { console.error(error); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
