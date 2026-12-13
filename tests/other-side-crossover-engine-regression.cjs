/**
 * 1015D THE OTHER SIDE, ticket C: the crossover engine, run in a minimal DOM
 * sandbox with fake timers (the archive-cascade-engine pattern).
 *
 * Pins:
 *   - nothing is fetched at page load; the page holds keys only;
 *   - Shift+Ctrl+F opens the box; FAUXLIVIA fetches AT ONCE and crosses about
 *     two seconds later (room 14862), not before;
 *   - crossed: the other-side class is on, titles/names become their
 *     alternates as TEXT, a body becomes HTML only for a body reference, a
 *     reference with no alternate keeps its original, the favicon swaps;
 *   - OLIVIA restores every original exactly, the class and the favicon;
 *   - a failed fetch still crosses visually and changes no words;
 *   - retro-classic: no box at all; *-stable: the box works, no glimpse;
 *   - the glimpse is unchanged (flicker only, 25-35 min, never under reduced
 *     motion) and never runs while crossed;
 *   - the endpoint comes from the engine's own URL, so a subfolder works;
 *   - malformed data-ref values are never sent;
 *   - SEAN 9 DEC (room 15496): FAUXLIVIA is remembered across pages until
 *     OLIVIA (localStorage, or the cookie when storage is blocked); a page
 *     that loads remembered crosses at once with no tear; OLIVIA forgets it;
 *   - the box's label comes from the skin's data attributes, per side
 *     (room 15485), and a skin without them gets no label.
 *
 * Run:  node tests/other-side-crossover-engine-regression.cjs
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const SRC = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'ss-engine-crossover.js'), 'utf8');
let fails = 0;
function ok(cond, msg) { if (cond) console.log('ok: ' + msg); else { fails++; console.error('FAIL: ' + msg); } }
const tick = () => new Promise((r) => setImmediate(r));

const FAVICON = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'ss-engine-favicon.js'), 'utf8');

function bootFavicon(original) {
    const links = [];
    const listeners = {};
    const makeLink = () => ({ rel: '', href: '',
        getAttribute(name) { return this[name]; },
        setAttribute(name, value) { this[name] = value; },
        removeAttribute(name) { delete this[name]; },
        remove() { links.splice(links.indexOf(this), 1); }
    });
    if (original) links.push(Object.assign(makeLink(), { rel: 'shortcut icon', href: original }));
    const active = () => links.filter(link => /(?:^|\s)icon(?:$|\s)/i.test(link.rel || '') && link.href);
    class ImplicitIcon {
        constructor() { this.complete = false; this.naturalWidth = 0; }
        addEventListener(name, callback) { listeners[name] = () => {
            this.complete = true;
            this.naturalWidth = name === 'load' ? 16 : 0;
            callback();
        }; }
    }
    const window = {};
    const document = { createElement: makeLink, head: {
        querySelector: () => active()[0] || null, querySelectorAll: active, append: link => links.push(link)
    } };
    vm.runInNewContext(FAVICON, {window, document, Image: ImplicitIcon, URL, location: { href: 'https://photo.example/' }});
    return { active, listeners, swap: window.SnapFavicon.swap };
}

const september = 'https://photo.example/assets/site-images/september.png';
const explicit = bootFavicon('https://photo.example/owner.ico');
const restoreExplicit = explicit.swap(september);
ok(explicit.active().length === 1 && explicit.active()[0].href === september, 'crossing replaces the explicit icon');
restoreExplicit();
ok(explicit.active().length === 1 && explicit.active()[0].rel === 'shortcut icon', 'return restores the exact explicit icon relationship');

const missing = bootFavicon();
if (missing.listeners.error) missing.listeners.error();
const blank = missing.active()[0]?.href;
ok(blank?.startsWith('data:image/'), 'fresh classic page with no favicon supplies a blank candidate');
const restoreMissing = missing.swap(september);
ok(missing.active().length === 1 && missing.active()[0].href === september, 'only September is active while crossed');
restoreMissing();
ok(missing.active().length === 1 && missing.active()[0].href === blank, 'return restores a blank candidate instead of leaving the cached icon');

const pending = bootFavicon();
const restorePending = pending.swap(september);
if (pending.listeners.error) pending.listeners.error();
ok(pending.active().length === 1 && pending.active()[0].href === september, 'a failed implicit request cannot replace an active crossover icon');
restorePending();
ok(pending.active().length === 1 && pending.active()[0].href === blank, 'return with no original link replaces the crossover icon');

const late = bootFavicon();
late.swap(september)();
if (late.listeners.load) late.listeners.load();
ok(late.active().length === 1 && late.active()[0].href === 'https://photo.example/favicon.ico', 'a late successful implicit icon becomes the classic candidate');

function classList() {
    const set = new Set();
    return { add: (...c) => c.forEach((x) => set.add(x)), remove: (...c) => c.forEach((x) => set.delete(x)),
        toggle: (c, on) => { if (on) set.add(c); else set.delete(c); }, contains: (c) => set.has(c) };
}
function el(ref, html, display = null) {
    let inner = html;
    return { ref, getAttribute: (n) => (n === (display === 'excerpt' ? 'data-excerpt-ref' : 'data-ref') ? ref : null),
        get innerHTML() { return inner; }, set innerHTML(v) { inner = String(v); },
        get textContent() { return inner.replace(/<[^>]*>/g, ''); },
        set textContent(v) { inner = String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); } };
}

function boot(opts) {
    const o = Object.assign({ variant: 'retro-flicker', test: '0', reduced: false, src: 'https://site.example/assets/js/ss-engine-crossover.js?v=1',
        refs: [], captions: [], fetchResult: {}, fetchFails: false }, opts);
    let now = 0;
    const timers = [];
    const fetches = [];
    const favicon = { swaps: 0, restores: 0 };
    const listeners = {};
    const created = [];
    const page = { dataset: o.labels || {}, classList: classList() };
    const config = { variant: o.variant, test: o.test === '1' };
    if (o.legacy !== false) {
        config.selector = '#stanley-page';
        config.aliases = { active: 'stanley-other-side-active', manual: 'stanley-reality-manual',
            tear: 'stanley-reality-tear', snap: 'stanley-reality-snap' };
    }
    const configElement = { dataset: { ssCrossoverConfig: JSON.stringify(config) } };
    const body = { classList: classList(), append: (n) => created.push(n) };
    const [classic, other] = o.themes || ['STANLEY', 'STANLEY 2024'];
    const themeCredit = { textContent: o.variant.startsWith('other-') ? other : classic,
        dataset: { ssCrossoverClassic: classic, ssCrossoverOther: other } };
    const doc = {
        currentScript: { src: o.src }, body,
        head: { querySelector: () => null, querySelectorAll: () => [], append: (n) => created.push(n) },
        querySelector: (s) => ({
            '[data-ss-crossover-config]': configElement,
            [config.selector || '[data-ss-crossover-root]']: page,
            '[data-ss-crossover-classic][data-ss-crossover-other]': themeCredit,
        })[s] || null,
        querySelectorAll: (s) => (s === '[data-ref], [data-excerpt-ref]' ? o.refs : s === 'img[data-caption-ref]' ? o.captions : []),
        dispatchEvent: (event) => (listeners[event.type] || []).forEach((handler) => handler(event)),
        addEventListener: (t, f) => { (listeners[t] = listeners[t] || []).push(f); },
        createElement: (tag) => {
            const n = { tagName: tag, className: '', children: [], attrs: {}, append: (...c) => n.children.push(...c),
                setAttribute: (k, v) => { n.attrs[k] = v; }, removeAttribute: (k) => { delete n.attrs[k]; }, addEventListener: (t, f) => { (n.on = n.on || {})[t] = f; },
                focus: () => {}, value: '', open: false };
            if (tag === 'dialog') n.showModal = () => { n.open = true; };
            return n;
        },
        hidden: false,
        cookie: o.cookie || '',
    };
    const win = {
        matchMedia: () => ({ matches: o.reduced }),
        setTimeout: (f, d) => { timers.push({ due: now + (d || 0), f, id: timers.length + 1 }); return timers.length; },
        clearTimeout: (id) => { const t = timers.find((x) => x.id === id); if (t) t.cancelled = true; },
        SnapFavicon: { swap: () => { favicon.swaps++; return () => { favicon.restores++; }; } },
    };
    if (o.consent !== undefined) win.snapConsent = { ok: () => o.consent === true };
    const sandbox = { document: doc, window: win, URL, Set, Map, Promise, Object, Array, Math, String,
        Event: class { constructor(type) { this.type = type; } }, Date: { now: () => now },
        fetch: (url) => { fetches.push(String(url)); return o.fetchFails ? Promise.reject(new Error('down'))
            : Promise.resolve({ ok: true, json: () => Promise.resolve(o.fetchResult) }); } };
    if (o.storage) sandbox.localStorage = o.storage;
    vm.runInNewContext(SRC, sandbox);
    (listeners.DOMContentLoaded || []).forEach((f) => f());
    const advance = async (ms) => {
        const target = now + ms;
        for (;;) {
            await tick(); await tick();
            const due = timers.filter((t) => !t.done && !t.cancelled && t.due <= target).sort((a, b) => a.due - b.due)[0];
            if (!due) break;
            now = due.due; due.done = true; due.f();
        }
        now = target;
        await tick(); await tick();
    };
    const box = created.find((n) => n.tagName === 'dialog');
    const type = async (word) => {
        (listeners.keydown || []).forEach((f) => f({ ctrlKey: true, shiftKey: true, key: 'F', preventDefault() {} }));
        const form = box.children[0];
        form.children[0].value = word;
        form.on.submit();
        await tick();
    };
    const open = () => (listeners.keydown || []).forEach((f) => f({ ctrlKey: true, shiftKey: true, key: 'F', preventDefault() {} }));
    return { page, body, doc, fetches, favicon, timers, advance, type, open, box, created, listeners, themeCredit, get now() { return now; } };
}

(async () => {
    // --- FAUXLIVIA / OLIVIA on a flicker variant ------------------------------
    const title = el('p12.t', 'Original title');
    const bodyEl = el('p12.b', '<p>Original body</p>');
    const excerpt = el('p12.b', 'Original excerpt', 'excerpt');
    const name = el('c3.n', 'Apples');
    const missing = el('s0.g', 'Tagline stays');
    const bad = el('p12.t" onclick="x', 'bad');
    const empty = el('', 'no ref');
    const caption = { attrs: { 'data-caption-ref': 'x5.c', 'data-caption': 'Original caption' },
        getAttribute(key) { return this.attrs[key] ?? null; },
        setAttribute(key, value) { this.attrs[key] = value; },
        removeAttribute(key) { delete this.attrs[key]; } };
    const e = boot({ refs: [title, bodyEl, excerpt, name, missing, bad, empty], captions: [caption],
        fetchResult: { 'p12.t': { text: 'Other title' }, 'p12.b': { html: '<p>Other <b>body</b></p>', excerpt: 'Other excerpt <literal>' }, 'c3.n': { text: 'Oranges', html: '<i>no</i>' }, 'x5.c': { text: 'Other caption' } } });
    ok(e.themeCredit.textContent === 'STANLEY', 'the classic footer credits STANLEY');
    ok(e.fetches.length === 0, 'nothing is fetched at page load');
    ok(!!e.box && e.box.className === 'ss-crossover-box', 'the crossover box exists on a flicker variant');
    await e.type('fauxlivia');
    ok(e.fetches.length === 1, 'FAUXLIVIA (any case) fetches AT ONCE');
    const sent = decodeURIComponent((e.fetches[0].split('r=')[1] || '').replace(/\+/g, ' '));
    ok(e.fetches[0].startsWith('https://site.example/crossover.php?'), 'the endpoint comes from the engine\'s own URL');
    ok(sent === 'p12.t,p12.b,c3.n,s0.g,x5.c', 'every well-formed reference is sent once; malformed and empty ones never are');
    await e.advance(1999);
    ok(title.textContent === 'Original title' && !e.page.classList.contains('stanley-other-side-active'), 'nothing crosses before two seconds');
    await e.advance(1);
    ok(e.page.classList.contains('stanley-other-side-active') && e.body.classList.contains('stanley-other-side-active'), 'at two seconds, the page crosses');
    ok(e.themeCredit.textContent === 'STANLEY 2024', 'the footer credit crosses with the page');
    ok(title.textContent === 'Other title', 'a title becomes its alternate');
    ok(bodyEl.innerHTML === '<p>Other <b>body</b></p>', 'a BODY reference takes its alternate as HTML');
    ok(excerpt.innerHTML === 'Other excerpt &lt;literal&gt;', 'a feed excerpt uses plain alternate excerpt text');
    ok(name.innerHTML === 'Oranges', 'a name takes its alternate as TEXT even if html was offered');
    ok(caption.getAttribute('data-caption') === 'Other caption', 'a Library caption changes as text');
    ok(missing.textContent === 'Tagline stays', 'a reference with no alternate keeps its original');
    ok(e.favicon.swaps === 1, 'the favicon swaps while crossed');
    await e.advance(60 * 60 * 1000);
    ok(e.page.classList.contains('stanley-other-side-active') && title.textContent === 'Other title', 'it stays crossed (the glimpse never fires while crossed)');
    await e.type('OLIVIA');
    ok(e.themeCredit.textContent === 'STANLEY', 'returning restores the classic footer credit');
    ok(title.innerHTML === 'Original title' && bodyEl.innerHTML === '<p>Original body</p>' && excerpt.innerHTML === 'Original excerpt' && name.innerHTML === 'Apples', 'OLIVIA restores every original exactly');
    ok(caption.getAttribute('data-caption') === 'Original caption', 'crossing back restores the Library caption');
    ok(!e.page.classList.contains('stanley-other-side-active') && e.favicon.restores === 1, 'and the class and the favicon');

    // --- manual boundaries, including a return before the entry effect settles ---
    const manual = boot({ variant: 'retro-stable' });
    const hasPhase = (phase) => [manual.page, manual.body].every((element) =>
        element.classList.contains('stanley-reality-' + phase));
    await manual.type('FAUXLIVIA');
    await manual.advance(2000);
    ok(hasPhase('manual') && hasPhase('tear') && !hasPhase('snap'),
        'manual entry renders the tear with the existing two-second boundary');
    await manual.advance(120);
    ok(!hasPhase('tear') && hasPhase('snap'), 'manual entry uses one settling frame');
    await manual.type('OLIVIA');
    ok(hasPhase('tear') && !hasPhase('snap'), 'manual return starts its own tear immediately');
    await manual.advance(120);
    ok(hasPhase('snap'), 'manual return uses the same settling frame');
    await manual.advance(60);
    ok(hasPhase('snap'), 'the old entry timer cannot end the return effect early');
    await manual.advance(120);
    ok(!hasPhase('manual') && !hasPhase('snap') && !hasPhase('tear'),
        'manual effect leaves no classes behind when complete');

    // --- OLIVIA during the preload window calls the crossover off (Muse 12274) ------
    const w1 = el('p5.t', 'Stay');
    const w = boot({ refs: [w1], fetchResult: { 'p5.t': { text: 'Gone' } } });
    await w.type('FAUXLIVIA');
    await w.advance(1000);
    await w.type('OLIVIA');
    await w.advance(20000);
    ok(!w.page.classList.contains('stanley-other-side-active') && w1.textContent === 'Stay' && w.favicon.swaps === 0,
        'OLIVIA typed during the wait calls the crossover off: nothing crosses later');
    await w.type('FAUXLIVIA');
    await w.advance(2050);
    ok(w.page.classList.contains('stanley-other-side-active') && w1.textContent === 'Gone', 'and FAUXLIVIA works again afterwards');

    // --- a failed fetch ------------------------------------------------------------
    const t2 = el('p1.t', 'Keep');
    const f = boot({ refs: [t2], fetchFails: true });
    await f.type('FAUXLIVIA');
    await f.advance(2050);
    ok(f.page.classList.contains('stanley-other-side-active') && t2.textContent === 'Keep', 'a failed fetch still crosses visually and changes no words');

    // --- variants -------------------------------------------------------------------
    const c = boot({ variant: 'retro-classic', refs: [el('p1.t', 'x')] });
    ok(!c.box && (c.listeners.keydown || []).length === 0, 'retro-classic: no box, no shortcut');
    ok(c.timers.length === 0, 'retro-classic: no glimpse scheduled');
    const s = boot({ variant: 'retro-stable', refs: [el('p1.t', 'x')], fetchResult: { 'p1.t': { text: 'y' } } });
    ok(!!s.box, '*-stable: the box still works');
    ok(!s.timers.some((t) => t.due >= 25 * 60 * 1000), '*-stable: no glimpse scheduled');
    const other = boot({ variant: 'other-stable' });
    ok(other.page.classList.contains('stanley-other-side-active'), 'the configured starting variant is preserved');
    await other.type('FAUXLIVIA');
    await other.advance(2050);
    ok(other.page.classList.contains('stanley-other-side-active'), 'FAUXLIVIA stays on the Other Side from a modern start');
    await other.type('OLIVIA');
    ok(!other.page.classList.contains('stanley-other-side-active'), 'OLIVIA returns to classic from a modern start');
    const fl = boot({});
    const g = fl.timers.find((t) => t.due >= 25 * 60 * 1000);
    ok(!!g && g.due < 35 * 60 * 1000, 'flicker: the glimpse is scheduled 25-35 minutes out, as before');
    const rm = boot({ reduced: true });
    ok(!rm.timers.some((t) => t.due >= 25 * 60 * 1000) && !!rm.box, 'reduced motion: no glimpse, but the crossover box still works');

    await rm.type('FAUXLIVIA');
    await rm.advance(2000);
    ok(rm.body.classList.contains('stanley-other-side-active') &&
        !rm.body.classList.contains('stanley-reality-manual') &&
        !rm.body.classList.contains('stanley-reality-tear'),
        'reduced motion still crosses and omits the manual effect');
    await rm.type('OLIVIA');
    ok(!rm.body.classList.contains('stanley-other-side-active') &&
        !rm.body.classList.contains('stanley-reality-manual'),
        'reduced motion still returns and omits the manual effect');

    // --- subfolder install ----------------------------------------------------------------
    const sub = boot({ src: 'https://site.example/blog/assets/js/ss-engine-crossover.js', refs: [el('s0.t', 'x')] });
    await sub.type('FAUXLIVIA');
    ok(sub.fetches[0].startsWith('https://site.example/blog/crossover.php?'), 'a site in a subfolder asks its own crossover.php');

    // --- REMEMBERED UNTIL OLIVIA, ACROSS PAGES (Sean, 9 Dec 11:19, room 15496) -----------
    const memoryStore = () => { const m = new Map(); return { getItem: (k) => (m.has(k) ? m.get(k) : null),
        setItem: (k, v) => m.set(k, String(v)), removeItem: (k) => m.delete(k), has: (k) => m.has(k), raw: m }; };
    const store = memoryStore();
    const first = boot({ consent: true, storage: store, refs: [el('p1.t', 'Title one')], fetchResult: { 'p1.t': { text: 'Other one' } } });
    await first.type('FAUXLIVIA');
    await first.advance(2000);
    ok(store.getItem('snapsmack_crossover') === 'other' && /snapsmack_crossover=other/.test(first.doc.cookie)
        && /max-age=31536000/.test(first.doc.cookie) && /path=\//.test(first.doc.cookie),
        'FAUXLIVIA remembers the crossing in localStorage and a site-wide cookie (preferences allowed)');
    for (const [consent, why] of [[false, 'preferences declined'], [undefined, 'no consent engine on the page']]) {
        const noStore = memoryStore();
        const nc = boot({ consent, storage: noStore, refs: [el('p9.t', 'x')] });
        await nc.type('FAUXLIVIA');
        await nc.advance(2000);
        ok(nc.body.classList.contains('stanley-other-side-active') && !noStore.has('snapsmack_crossover')
            && !/snapsmack_crossover=other/.test(nc.doc.cookie),
            'FAUXLIVIA still crosses but remembers nothing when ' + why);
    }
    const next = boot({ consent: true, storage: store, refs: [el('p2.t', 'Title two')], fetchResult: { 'p2.t': { text: 'Other two' } } });
    ok(next.body.classList.contains('stanley-other-side-active'), 'the next page is on the other side as soon as it loads');
    ok(next.themeCredit.textContent === 'STANLEY 2024', 'a remembered crossing updates the footer at startup');
    ok(next.fetches.length === 1, 'the next page fetches its own alternates at once');
    await next.advance(0);
    ok(next.body.classList.contains('stanley-other-side-active') && !next.body.classList.contains('stanley-reality-tear')
        && !next.body.classList.contains('stanley-reality-manual'), 'a remembered page crosses with no wait and no tear');
    ok(!next.timers.some((t) => !t.done && !t.cancelled && t.due >= 25 * 60 * 1000),
        'no random glimpse is scheduled while remembered as crossed');
    const cookieOnly = boot({ cookie: 'theme=dark; snapsmack_crossover=other', refs: [el('p3.t', 'x')] });
    ok(cookieOnly.body.classList.contains('stanley-other-side-active'), 'the cookie alone remembers it when storage is blocked');
    const lookalike = boot({ cookie: 'not_snapsmack_crossover=other; snapsmack_crossover=', refs: [el('p4.t', 'x')] });
    ok(!lookalike.body.classList.contains('stanley-other-side-active') && lookalike.fetches.length === 0,
        'a different or empty cookie does not cross');
    await next.type('OLIVIA');
    ok(!store.has('snapsmack_crossover') && /snapsmack_crossover=;/.test(next.doc.cookie) && /max-age=0/.test(next.doc.cookie),
        'OLIVIA forgets the crossing in both places');
    const after = boot({ storage: store, refs: [el('p5.t', 'x')] });
    ok(!after.body.classList.contains('stanley-other-side-active') && after.fetches.length === 0,
        'after OLIVIA the next page loads classic and fetches nothing');
    const stableOther = boot({ variant: 'other-stable', storage: store });
    store.setItem('snapsmack_crossover', 'other');
    const classicSkin = boot({ variant: 'retro-classic', storage: store, refs: [el('p6.t', 'x')] });
    ok(!classicSkin.body.classList.contains('stanley-other-side-active') && classicSkin.fetches.length === 0,
        'retro-classic (no box) ignores a remembered crossing');
    store.removeItem('snapsmack_crossover');
    ok(!!stableOther.box, 'an other-side base still builds its box');

    // --- THE LABEL comes from the skin, per side (room 15485) ----------------------------
    const labelled = boot({ labels: { crossoverLabelRetro: 'RETRO WORDS', crossoverLabelOther: 'OTHER WORDS' },
        storage: memoryStore(), refs: [el('p7.t', 'x')] });
    const form = labelled.box.children[0];
    const label = form.children[0];
    const input = form.children[1];
    labelled.open();
    ok(label.tagName === 'label' && label.textContent === 'RETRO WORDS' && label.htmlFor === input.id && input.id !== '',
        'the classic side shows the skin\'s classic label, tied to the input');
    input.value = 'FAUXLIVIA';
    form.on.submit();
    await labelled.advance(2000);
    labelled.box.open = false;
    labelled.open();
    ok(label.textContent === 'OTHER WORDS', 'once crossed, the box shows the skin\'s other-side label');
    const externalTitle = el('p8.t', 'Original title');
    const neutral = boot({ variant: 'retro-stable', legacy: false, themes: ['CLASSIC', 'ACCENT'],
        refs: [externalTitle], fetchResult: { 'p8.t': { text: 'Other title' } } });
    await neutral.type('FAUXLIVIA');
    await neutral.advance(2000);
    ok(neutral.page.classList.contains('ss-crossover-active') && neutral.body.classList.contains('ss-crossover-active'),
        'a second skin uses the neutral state classes without compatibility aliases');
    ok(neutral.themeCredit.textContent === 'ACCENT' && externalTitle.textContent === 'Other title',
        'another skin crosses using its own theme credits and text');
    await neutral.type('OLIVIA');
    ok(neutral.themeCredit.textContent === 'CLASSIC' && !neutral.body.classList.contains('ss-crossover-active'),
        'return restores the second skin and its credit');
    const unlabelled = boot({ refs: [el('p8.t', 'x')] });
    ok(unlabelled.box.children[0].children.length === 1 && unlabelled.box.children[0].children[0].className === 'ss-crossover-input',
        'a skin without the label attributes gets no label, as before');

    if (fails) { console.error('\nFAILED (' + fails + ')'); process.exit(1); }
    console.log('\nALL PASS');
})();
// ===== SNAPSMACK EOF =====
