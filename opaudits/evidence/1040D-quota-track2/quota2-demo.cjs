// Page script for quota2-fixture.py (PM 16765 track 2). Borrowed from Codex's
// quota-page-demo.cjs: same login, fixed clock, local-only network, full-page
// captures at 1024/1440/1920. Adds, per capture, every element's computed
// style (keyed by DOM path) and the moved class names present on the page.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(path.resolve('tools/browser-tests/runtime.cjs'));
const [origin, out] = process.argv.slice(2);
const fixtureState = process.env.QUOTA_FIXTURE_STATE;
const MOVED = /^(mssettings|multisite-blogroll|masthead|twofa|multisite-stats)-s\d\d$/;

(async () => {
    fs.mkdirSync(out, { recursive: true });
    const browser = await chromium.launch({ headless: true });
    try {
        const context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-CA', timezoneId: 'America/Edmonton' });
        await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
        const page = await context.newPage();
        await page.clock.setFixedTime(new Date('2026-12-12T18:00:00Z'));
        const login = '/fixture-admin-entry';
        await page.goto(origin + login);
        await page.locator('#username').fill('fixture-owner');
        await page.locator('#password').fill(process.env.FIXTURE_PASSWORD);
        await Promise.all([
            page.waitForURL(url => url.pathname !== login, { waitUntil: 'domcontentloaded' }),
            page.locator('#password').locator('..').locator('..').locator('button[type=submit]').first().click({ noWaitAfter: true }),
        ]);
        const checked = [];
        const present = new Set();
        const computed = {};
        const visit = async (route) => {
            const response = await page.goto(origin + route, { waitUntil: 'load' });
            assert.equal(response.status(), 200, route);
            assert.equal(new URL(page.url()).pathname, route.split('?')[0], route + ' redirected to ' + page.url());
        };
        const capture = async (name, width) => {
            const destination = name + '-' + width + '.png';
            await page.evaluate(async () => {
                await document.fonts.ready;
                await Promise.all([...document.images].map(async image => {
                    if (image.loading !== 'lazy') return;
                    image.loading = 'eager';
                    try { await image.decode(); } catch {}
                }));
            });
            await page.screenshot({ fullPage: true, animations: 'disabled', caret: 'hide', path: path.join(out, destination) });
            checked.push(destination);
            const dump = await page.evaluate((movedSource) => {
                const moved = new RegExp(movedSource);
                const rows = {}; const classes = [];
                const pathOf = (el) => { const parts = []; for (let e = el; e && e.nodeType === 1; e = e.parentElement) { let i = 0, s = e; while ((s = s.previousElementSibling)) i++; parts.unshift(e.tagName + ':' + i); } return parts.join('/'); };
                for (const el of document.body.querySelectorAll('*')) {
                    for (const c of el.classList) if (moved.test(c)) classes.push(c);
                    const cs = getComputedStyle(el); const vals = [];
                    for (let i = 0; i < cs.length; i++) vals.push(cs[i] + ':' + cs.getPropertyValue(cs[i]));
                    rows[pathOf(el)] = vals.join(';');
                }
                return { rows, classes };
            }, MOVED.source);
            dump.classes.forEach(c => present.add(c));
            computed[destination] = dump.rows;
        };
        for (const width of [1024, 1440, 1920]) {
            await page.setViewportSize({ width, height: 900 });
            for (const [name, route] of [
                ['mssettings', '/smack-multisite-settings.php'],
                ['msblogroll', '/smack-multisite-blogroll.php'],
                ['msstats', '/smack-multisite-stats.php'],
                ['masthead', '/smack-masthead.php'],
                ['twofa', '/smack-2fa.php'],
            ]) {
                // The Masthead Cover page exists only for SLICKR (it sends any
                // other skin to Skin Settings); the populated state sets SLICKR.
                if (name === 'masthead' && fixtureState !== 'populated') continue;
                await visit(route);
                await capture(fixtureState + '-' + name, width);
            }
        }
        if (fixtureState === 'plain') {
            // 2FA setup (the pending-secret view): start setup once, then the
            // session keeps the pending secret and the page shows that view.
            await page.setViewportSize({ width: 1024, height: 900 });
            await visit('/smack-2fa.php');
            const start = page.locator('form:has(input[name="action"][value="generate"]) button[type=submit]');
            await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), start.click()]);
            for (const width of [1024, 1440, 1920]) {
                await page.setViewportSize({ width, height: 900 });
                await visit('/smack-2fa.php');
                await capture(fixtureState + '-twofa-setup', width);
            }
        }
        assert.ok(checked.length > 0);
        fs.writeFileSync(path.join(out, 'captures.json'), JSON.stringify({ fixtureState, checked, present: [...present].sort() }, null, 2));
        fs.writeFileSync(path.join(out, 'computed.json'), JSON.stringify(computed));
        console.log(fixtureState + ': ' + checked.length + ' captures, ' + present.size + ' moved classes present');
    } finally { await browser.close(); }
})().catch((e) => { console.error(e); process.exitCode = 1; });
