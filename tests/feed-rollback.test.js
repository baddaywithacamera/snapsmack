'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const rollback = require('../assets/js/ss-engine-feed-rollback.js');

function makeFakeTimers() {
    let now = 0;
    let nextId = 1;
    const queue = [];
    return {
        now: () => now,
        setTimeout(fn, ms) {
            const id = nextId++;
            queue.push({ id, at: now + Math.max(0, ms || 0), fn });
            queue.sort((a, b) => a.at - b.at || a.id - b.id);
            return id;
        },
        clearTimeout(id) {
            const idx = queue.findIndex((t) => t.id === id);
            if (idx !== -1) queue.splice(idx, 1);
        },
        async advanceBy(ms) {
            const target = now + ms;
            while (queue.length && queue[0].at <= target) {
                const job = queue.shift();
                now = job.at;
                job.fn();
                for (let m = 0; m < 8; m++) await Promise.resolve();
            }
            for (let m = 0; m < 8; m++) await Promise.resolve();
            now = target;
        }
    };
}

function makeFakeTile(slug, className = 'tg-tile', trigramId = '') {
    const imgAttrs = { src: `/img/${slug}.jpg`, alt: `Title ${slug}` };
    const aAttrs = { href: `/photo/${slug}`, title: `Title ${slug}` };
    const children = [];
    const anchor = {
        classList: {
            _set: new Set(),
            add(c) { this._set.add(c); },
            remove(c) { this._set.delete(c); }
        },
        getAttribute: (k) => aAttrs[k] ?? null,
        setAttribute: (k, v) => { aAttrs[k] = String(v); },
        appendChild: (c) => { c.parentNode = anchor; children.push(c); },
        removeChild: (c) => {
            const i = children.indexOf(c);
            if (i !== -1) children.splice(i, 1);
            c.parentNode = null;
        },
        children
    };
    const img = {
        getAttribute: (k) => imgAttrs[k] ?? null,
        setAttribute: (k, v) => { imgAttrs[k] = String(v); }
    };
    return {
        className,
        classList: { contains: (c) => className.split(/\s+/).includes(c) },
        getAttribute: (k) => (k === 'data-trigram-id' ? trigramId : null),
        querySelector: (sel) => (sel === 'a' ? anchor : sel === 'img' ? img : null),
        _anchor: anchor,
        _img: img
    };
}

function makeFakeDoc(tiles, hidden = false) {
    const listeners = {};
    return {
        hidden,
        getElementById: (id) => (id === 'browse-grid' ? { querySelectorAll: () => tiles } : null),
        createElement: () => ({
            className: '',
            style: {},
            offsetHeight: 100,
            setAttribute() {},
            classList: { add() {}, remove() {} },
            appendChild() {}
        }),
        addEventListener: (ev, fn) => { (listeners[ev] ||= []).push(fn); },
        removeEventListener: (ev, fn) => {
            if (!listeners[ev]) return;
            listeners[ev] = listeners[ev].filter((f) => f !== fn);
        },
        dispatch(ev) {
            for (const fn of (listeners[ev] || [])) fn();
        }
    };
}

test('honours prefers-reduced-motion and skips fetch/timers', async () => {
    const timers = makeFakeTimers();
    let fetched = 0;
    const win = {
        setTimeout: timers.setTimeout,
        clearTimeout: timers.clearTimeout,
        matchMedia: () => ({ matches: true })
    };
    const tiles = [makeFakeTile('a'), makeFakeTile('b'), makeFakeTile('c')];
    const ctrl = rollback.createController({
        window: win,
        document: makeFakeDoc(tiles),
        config: { enabled: true, cutoffMonths: 2, endpoint: '/?format=json&pg=rollback' },
        fetchCandidates: async () => { fetched++; return { items: [] }; }
    });
    assert.equal(ctrl.start(), false);
    await timers.advanceBy(10000);
    assert.equal(fetched, 0);
});

test('counts as motion for window.ssMotion consent', async () => {
    const timers = makeFakeTimers();
    let fetched = 0;
    const win = {
        setTimeout: timers.setTimeout,
        clearTimeout: timers.clearTimeout,
        ssMotion: { allowed: false },
        matchMedia: () => ({ matches: false })
    };
    const tiles = [makeFakeTile('a'), makeFakeTile('b'), makeFakeTile('c')];
    const ctrl = rollback.createController({
        window: win,
        document: makeFakeDoc(tiles),
        config: { enabled: true, cutoffMonths: 2, endpoint: '/?format=json&pg=rollback' },
        fetchCandidates: async () => { fetched++; return { items: [] }; }
    });
    assert.equal(ctrl.start(), false);
    await timers.advanceBy(10000);
    assert.equal(fetched, 0);
});

test('skips when fewer than 3 unique eligible candidates qualify', async () => {
    const timers = makeFakeTimers();
    const win = {
        setTimeout: timers.setTimeout,
        clearTimeout: timers.clearTimeout,
        matchMedia: () => ({ matches: false })
    };
    const tiles = [makeFakeTile('v1'), makeFakeTile('v2'), makeFakeTile('v3')];
    const ctrl = rollback.createController({
        window: win,
        document: makeFakeDoc(tiles),
        config: { enabled: true, cutoffMonths: 2, endpoint: '/?format=json&pg=rollback' },
        fetchCandidates: async () => ({
            items: [
                { slug: 'v1', url: '/photo/v1', thumb: '/img/v1.jpg', title: 'dup visible' },
                { slug: 'old1', url: '/photo/old1', thumb: '/img/old1.jpg', title: 'Old 1' },
                { slug: 'old1', url: '/photo/old1', thumb: '/img/old1.jpg', title: 'dup candidate' },
                { slug: 'old2', url: '/photo/old2', thumb: '/img/old2.jpg', title: 'Old 2' }
            ]
        })
    });
    ctrl.start();
    await timers.advanceBy(8000);
    assert.deepEqual(tiles.map((t) => t._img.getAttribute('src')), ['/img/v1.jpg', '/img/v2.jpg', '/img/v3.jpg']);
    ctrl.destroy();
});

test('pauses when document.hidden and resumes on visibilitychange', async () => {
    const timers = makeFakeTimers();
    let fetched = 0;
    const win = {
        setTimeout: timers.setTimeout,
        clearTimeout: timers.clearTimeout,
        matchMedia: () => ({ matches: false })
    };
    const tiles = [makeFakeTile('v1'), makeFakeTile('v2'), makeFakeTile('v3')];
    const doc = makeFakeDoc(tiles, true);
    const ctrl = rollback.createController({
        window: win,
        document: doc,
        config: { enabled: true, cutoffMonths: 2, endpoint: '/?format=json&pg=rollback' },
        fetchCandidates: async () => {
            fetched++;
            return {
                items: [
                    { slug: 'o1', url: '/photo/o1', thumb: '/img/o1.jpg', title: 'O1' },
                    { slug: 'o2', url: '/photo/o2', thumb: '/img/o2.jpg', title: 'O2' },
                    { slug: 'o3', url: '/photo/o3', thumb: '/img/o3.jpg', title: 'O3' }
                ]
            };
        }
    });
    ctrl.start();
    await timers.advanceBy(6000);
    assert.equal(fetched, 0);

    doc.hidden = false;
    doc.dispatch('visibilitychange');
    await timers.advanceBy(2000);
    assert.equal(fetched, 1);
    ctrl.destroy();
});

test('rolls in 3 older photos, holds 30s, chunks originals back, and repeats every 5 minutes', async () => {
    const timers = makeFakeTimers();
    let fetchCount = 0;
    const win = {
        setTimeout: timers.setTimeout,
        clearTimeout: timers.clearTimeout,
        matchMedia: () => ({ matches: false })
    };
    const tiles = [
        makeFakeTile('v1'),
        makeFakeTile('v2'),
        makeFakeTile('v3'),
        makeFakeTile('phantom', 'tg-tile tg-tile--phantom'),
        makeFakeTile('pano', 'tg-tile tg-tile--pano-first', 'tri-1')
    ];
    const doc = makeFakeDoc(tiles, false);
    const ctrl = rollback.createController({
        window: win,
        document: doc,
        rng: () => 0.1,
        config: { enabled: true, cutoffMonths: 2, endpoint: '/?format=json&pg=rollback' },
        fetchCandidates: async () => {
            fetchCount++;
            return {
                items: [
                    { slug: 'old1', url: '/photo/old1', thumb: '/img/old1.jpg', title: 'Old 1' },
                    { slug: 'old2', url: '/photo/old2', thumb: '/img/old2.jpg', title: 'Old 2' },
                    { slug: 'old3', url: '/photo/old3', thumb: '/img/old3.jpg', title: 'Old 3' }
                ]
            };
        }
    });
    ctrl.start();

    // After 5s delay + ~1.2s staggered reel settle, 3 eligible tiles hold older photos
    await timers.advanceBy(6500);
    assert.equal(fetchCount, 1);
    const swappedSrcs = tiles.slice(0, 3).map((t) => t._img.getAttribute('src')).sort();
    assert.deepEqual(swappedSrcs, ['/img/old1.jpg', '/img/old2.jpg', '/img/old3.jpg']);
    assert.equal(tiles[3]._img.getAttribute('src'), '/img/phantom.jpg');
    assert.equal(tiles[4]._img.getAttribute('src'), '/img/pano.jpg');

    // Still holding at +20s; after +32s reels have chunked back to originals
    await timers.advanceBy(32000);
    assert.deepEqual(
        tiles.slice(0, 3).map((t) => t._img.getAttribute('src')),
        ['/img/v1.jpg', '/img/v2.jpg', '/img/v3.jpg']
    );

    // 5-minute (300,000 ms) repeat fires next cycle
    await timers.advanceBy(300000);
    assert.equal(fetchCount, 2);
    ctrl.destroy();
});
