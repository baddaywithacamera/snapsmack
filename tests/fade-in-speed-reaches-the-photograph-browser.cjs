// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
'use strict';

/**
 * SS-1290 item 3: the owner's Fade-In Speed reaches the photographs, measured
 * in a browser on every skin that loads either fade engine.
 *
 * THE FAULT. Skin Admin shows "Fade-In Speed (ms)", 0 to 800, under the Lazy
 * Loading Engine, on the six skins that load that engine. The saved value
 * reached the page as SMACK_CONFIG.lazy.fadeDuration and ss-engine-lazyload.js
 * read it, but the photographs are faded in by a different engine,
 * ss-engine-image-fade-load.js, which hardcoded 0.4s. So the slider changed
 * the lazily loaded thumbnails and never the photographs.
 *
 * WHAT IS MEASURED. Each page is rendered by tools/_build/render-fade-speed-page.php
 * from the row Skin Admin stores ("<skin>__lazy_fade_duration") through the
 * real settings loader, the real config tag and the skin's real deferred
 * engine tags, served over a routed origin. The browser then records every
 * OPACITY TRANSITION that actually runs (transitionrun -> transitionend, wall
 * clock and the browser's own elapsedTime) and which engine owned the element.
 * Not markup: a transition that never runs is not counted as one.
 *
 *   - unset: the fade engine runs 400 ms and the lazy engine 300 ms, as before;
 *   - 800:   both engines run 800 ms on the skins that show the slider;
 *   - 0:     neither animates, and every faded element ends visible.
 *
 * NEGATIVE CONTROL, in the run: the same 800 page with the fade engine's
 * config read disabled must measure 400 ms again. If it does not, this test
 * cannot tell the fault from the fix and it fails.
 *
 *   node tests/fade-in-speed-reaches-the-photograph-browser.cjs
 *   SS1290_WIDTHS=1920,1440,1024 (default) controls the widths for the six.
 */

const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const ROOT = path.join(__dirname, '..');
const ORIGIN = 'http://fade.test';
const FADE_SELECTORS = ['.post-image', '.pg-post-image', '.tg-image', '.inline-asset', 'img[data-lightbox-src]'];
const WIDTHS = (process.env.SS1290_WIDTHS || '1920,1440,1024').split(',').map(Number);
const PHP = process.env.PHP_BINARY || 'php';

function manifestOf(skin) {
    return JSON.parse(fs.readFileSync(path.join(ROOT, 'skins', skin, 'manifest.json'), 'utf8'));
}
const skins = fs.readdirSync(path.join(ROOT, 'skins'))
    .filter(s => fs.existsSync(path.join(ROOT, 'skins', s, 'layout.php')) && fs.existsSync(path.join(ROOT, 'skins', s, 'manifest.json')))
    .map(s => ({ skin: s, req: manifestOf(s).require_scripts || [], modes: manifestOf(s).modes || [] }))
    .filter(s => s.req.includes('smack-image-fade-load') || s.req.includes('smack-lazyload'))
    .filter(s => !process.env.SS1290_SKINS || process.env.SS1290_SKINS.split(',').includes(s.skin));

const renderCache = new Map();
function render(skin, kind, fade) {
    const key = skin + '|' + kind + '|' + fade;
    if (!renderCache.has(key)) {
        const out = execFileSync(PHP, [path.join(ROOT, 'tools/_build/render-fade-speed-page.php'), skin, kind, String(fade)],
            { cwd: ROOT, maxBuffer: 64 * 1024 * 1024, stdio: ['ignore', 'pipe', 'ignore'] });
        renderCache.set(key, JSON.parse(out.toString('utf8')));
    }
    return renderCache.get(key);
}

function svg(name) {
    const m = /(\d+)x(\d+)\.svg$/.exec(name) || [0, 1200, 800];
    return `<svg xmlns="http://www.w3.org/2000/svg" width="${m[1]}" height="${m[2]}"><rect width="100%" height="100%" fill="#777"/></svg>`;
}

// Recorder, installed before any page script runs.
const RECORDER = `(() => {
  const FADE = ${JSON.stringify(FADE_SELECTORS)}.join(',');
  window.__fade = { runs: [], started: [], open: 0 };
  const open = new Map();
  const owner = (el) => {
    const fade = el.matches && el.matches(FADE);
    const lazy = el.classList && (el.classList.contains('ss-lazy-done') || el.classList.contains('ss-lazy'));
    return fade && lazy ? 'both' : fade ? 'fade' : lazy ? 'lazy' : 'other';
  };
  // The duration the browser is applying to opacity on this element, read
  // when the transition starts: the LAST opacity (or all) entry of the
  // computed lists wins, exactly as the cascade resolves a repeated property.
  const effective = (el) => {
    const cs = getComputedStyle(el);
    const props = cs.transitionProperty.split(',').map(x => x.trim());
    const durs = cs.transitionDuration.split(',').map(x => x.trim());
    let ms = null;
    props.forEach((p, i) => { if (p === 'opacity' || p === 'all') {
      const d = durs[i % durs.length]; ms = Math.round(parseFloat(d) * (d.endsWith('ms') ? 1 : 1000)); } });
    return ms;
  };
  document.addEventListener('transitionrun', (e) => {
    if (e.propertyName !== 'opacity') return;
    window.__fade.started.push({ owner: owner(e.target), eff: effective(e.target) });
    open.set(e.target, performance.now());
    window.__fade.open = open.size;
  }, true);
  document.addEventListener('transitionend', (e) => {
    if (e.propertyName !== 'opacity') return;
    const start = open.get(e.target);
    open.delete(e.target);
    window.__fade.open = open.size;
    window.__fade.runs.push({ owner: owner(e.target), wall: start === undefined ? null : performance.now() - start,
      elapsed: Math.round(e.elapsedTime * 1000), tag: e.target.tagName });
  }, true);
  document.addEventListener('transitioncancel', (e) => {
    if (e.propertyName !== 'opacity') return;
    open.delete(e.target);
    window.__fade.open = open.size;
  }, true);
})();`;

async function measure(context, skin, kind, fade, width, mutateEngine) {
    const page = await context.newPage();
    await page.setViewportSize({ width, height: 900 });
    const rendered = render(skin, kind, fade);
    await page.addInitScript(RECORDER);
    await page.route(ORIGIN + '/**', (route) => {
        const url = new URL(route.request().url());
        if (url.pathname === '/' ) return route.fulfill({ contentType: 'text/html', body: rendered.html });
        if (url.pathname.endsWith('.svg')) return route.fulfill({ contentType: 'image/svg+xml', body: svg(url.pathname) });
        const local = path.join(ROOT, decodeURIComponent(url.pathname));
        if (/\.(js|css)$/.test(url.pathname) && local.startsWith(ROOT) && fs.existsSync(local)) {
            let body = fs.readFileSync(local, 'utf8');
            if (mutateEngine && url.pathname.endsWith('/ss-engine-image-fade-load.js')) body = mutateEngine(body);
            return route.fulfill({ contentType: url.pathname.endsWith('.js') ? 'application/javascript' : 'text/css', body });
        }
        return route.fulfill({ status: 404, body: '' });
    });
    await page.route(/^(?!http:\/\/fade\.test\/)https?:\/\//, route => route.abort());
    const t0 = Date.now();
    await page.goto(ORIGIN + '/', { waitUntil: 'load', timeout: 20000 });
    // The fade engine's own safety net fires at 1500 ms, so wait past it, then
    // until no opacity transition is still running (the longest is 800 ms).
    await page.waitForTimeout(1700);
    await page.waitForFunction(() => window.__fade.open === 0, null, { timeout: 3000 }).catch(() => {});
    const result = await page.evaluate((FADE) => {
        const faded = [...document.querySelectorAll(FADE.join(','))]
            .filter(el => el.getClientRects().length > 0);
        return {
            runs: window.__fade.runs,
            started: window.__fade.started,
            config: window.SMACK_CONFIG && window.SMACK_CONFIG.lazy ? window.SMACK_CONFIG.lazy : null,
            fadeEngine: !!window._ssImageFadeLoaded,
            lazyEngine: !!window._ssLazyLoaded,
            visibleFaded: faded.length,
            stillHidden: faded.filter(el => parseFloat(getComputedStyle(el).opacity) < 0.99).length,
        };
    }, FADE_SELECTORS);
    await page.close();
    if (process.env.SS1290_VERBOSE) console.log(`  measured ${skin} ${kind} ${width}px fade=${fade} in ${Date.now() - t0} ms`);
    return result;
}

// The opacity duration in force on each element when its transition started.
// A lazy thumbnail's transition can be reversed part-way (its engine sets 0,
// then 1 on a cached image), and a reversed transition ends early by design,
// so its end event says nothing about the configured speed. The start does.
function durations(started, who) {
    return [...new Set(started.filter(r => r.owner === who || (who === 'fade' && r.owner === 'both')).map(r => r.eff))].sort((a, b) => a - b);
}
function wallRange(runs, who) {
    const w = runs.filter(r => r.owner === who && r.wall !== null).map(r => r.wall);
    return w.length ? `${Math.round(Math.min(...w))}-${Math.round(Math.max(...w))}` : '-';
}

(async () => {
    const browser = await chromium.launch({ headless: true });
    const rows = [];
    let checks = 0;
    const failures = [];
    const check = (cond, msg) => { checks++; if (!cond) failures.push(msg); };
    try {
    const context = await browser.newContext();

    for (const { skin, req, modes } of skins) {
        const hasSlider = req.includes('smack-lazyload');
        // The photograph's own page (photoblog 'photo', SMACKTALK 'single')
        // is where the fade engine works; the landing or feed is where both
        // engines meet; the archive is the lazy engine's ground.
        const smacktalk = modes.length === 1 && modes[0] === 'smacktalk';
        const solo = smacktalk ? 'single' : 'photo';
        const front = smacktalk ? 'feed' : 'landing';
        const plan = [{ kind: solo, fade: 'unset', width: 1440 }, { kind: front, fade: 'unset', width: 1440 }];
        if (hasSlider) {
            plan.push({ kind: 'archive', fade: 'unset', width: 1440 });
            for (const width of WIDTHS) for (const fade of [0, 800]) plan.push({ kind: solo, fade, width });
            for (const kind of [front, 'archive']) for (const fade of [0, 800]) plan.push({ kind, fade, width: 1440 });
        }
        for (const { kind, fade, width } of plan) {
            const r = await measure(context, skin, kind, fade, width);
            const fadeMs = durations(r.started, 'fade');
            const lazyMs = durations(r.started, 'lazy');
            rows.push({ skin, slider: hasSlider ? 'yes' : 'no', kind, width, fade: String(fade),
                fadeRuns: r.started.filter(x => x.owner === 'fade' || x.owner === 'both').length, fadeMs: fadeMs.join('/') || '-',
                fadeWall: wallRange(r.runs, 'fade'),
                lazyRuns: r.started.filter(x => x.owner === 'lazy').length, lazyMs: lazyMs.join('/') || '-',
                lazyWall: wallRange(r.runs, 'lazy'),
                faded: r.visibleFaded, hidden: r.stillHidden });
            const where = `${skin} ${kind} ${width}px fade=${fade}`;
            check(r.fadeEngine === req.includes('smack-image-fade-load'), `${where}: fade engine loaded as declared`);
            check(r.stillHidden === 0, `${where}: ${r.stillHidden} faded element(s) left below full opacity`);
            if (fade === 'unset') {
                check(r.config === null, `${where}: no lazy config when the owner never set it`);
                check(fadeMs.every(ms => ms === 400), `${where}: fade engine keeps its 400 ms (got ${fadeMs})`);
                check(lazyMs.every(ms => ms === 300), `${where}: lazy engine keeps its 300 ms (got ${lazyMs})`);
            } else if (fade === 800) {
                check(r.config && r.config.fadeDuration === 800, `${where}: the stored 800 reached SMACK_CONFIG`);
                check(fadeMs.every(ms => ms === 800) && lazyMs.every(ms => ms === 800),
                    `${where}: every opacity fade runs 800 ms (fade ${fadeMs}, lazy ${lazyMs})`);
                if (kind === 'photo' || kind === 'single') {
                    check(fadeMs.length > 0, `${where}: the photograph's fade actually ran`);
                    const done = r.runs.filter(x => x.owner !== 'lazy' && x.owner !== 'other' && x.wall !== null);
                    check(done.length > 0 && done.every(x => x.wall >= 700 && x.wall <= 1100),
                        `${where}: and took about 800 ms on the clock (${done.map(x => Math.round(x.wall))})`);
                }
            } else {
                check(r.config && r.config.fadeDuration === 0, `${where}: the stored 0 reached SMACK_CONFIG`);
                check(fadeMs.length === 0, `${where}: the fade engine animates nothing at 0 (got ${fadeMs})`);
            }
        }
    }

    // NEGATIVE CONTROL: put back the hardcoded 0.4s by disabling the config read.
    const controlRow = rows.find(r => r.slider === 'yes' && r.fade === '800' && r.fadeMs !== '-');
    check(!!controlRow, 'control: some skin with the slider ran a fade-engine transition at 800, so the control can run');
    if (controlRow) {
    const control = controlRow.skin;
    const controlKind = controlRow.kind;
    let mutated = false;
    const off = (src) => {
        const needle = 'function _ssFadeOwnerDuration() {';
        mutated = src.includes(needle);
        return src.replace(needle, needle + ' return null;');
    };
    const c = await measure(context, control, controlKind, 800, 1440, off);
    const cMs = durations(c.started, 'fade');
    check(mutated, 'control: the config read was found and disabled');
    check(cMs.length > 0 && cMs.every(ms => ms === 400),
        `control: with the read disabled, ${control} ${controlKind} at 800 measures 400 ms again (got ${cMs})`);
    console.log(`NEGATIVE CONTROL ${control} ${controlKind} 1440px fade=800, config read disabled: fade engine ${cMs.join('/')} ms`);
    }
    } finally {
        await browser.close();
    }
    console.log('\nskin | slider | page | width | saved | fade-engine runs | ms | wall | lazy-engine runs | ms | wall | faded visible | left hidden');
    for (const r of rows) {
        console.log([r.skin, r.slider, r.kind, r.width, r.fade, r.fadeRuns, r.fadeMs, r.fadeWall,
            r.lazyRuns, r.lazyMs, r.lazyWall, r.faded, r.hidden].join(' | '));
    }
    if (failures.length) {
        console.error('\nFAILED (' + failures.length + ' of ' + checks + '):\n  - ' + failures.join('\n  - '));
        process.exitCode = 1;
        return;
    }
    console.log(`\nSS-1290: Fade-In Speed reaches the photographs (${skins.length} skins, ${rows.length} pages, ${checks} checks)`);
})().catch((e) => { console.error(e); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
