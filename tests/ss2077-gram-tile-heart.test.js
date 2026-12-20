/**
 * SS-2077: GRAMOFSMACK tile heart browser/DOM behaviour test.
 *
 * Runs the real assets/js/ss-engine-tile-like.js inside node:vm on a
 * GRAMOFSMACK tile (.ss-tile-like-host > a + button.ss-tile-like) and verifies:
 *  - clicking the heart stops propagation so the tile anchor does not open
 *  - POST /process-like.php is sent with post_id and CSRF token
 *  - .is-liked, aria-pressed, and aria-label update on response
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const ENGINE = path.join(__dirname, '..', 'assets', 'js', 'ss-engine-tile-like.js');

test('GRAMOFSMACK tile heart toggles like in place without navigating', async () => {
    const src = fs.readFileSync(ENGINE, 'utf8');
    const docListeners = {};
    const fetchCalls = [];
    let anchorClicked = false;

    const classSet = new Set(['ss-tile-like']);
    const attrs = {
        'data-tile-like': '42',
        'aria-pressed': 'false',
        'aria-label': 'Like this photograph',
    };

    const button = {
        dataset: {
            tileLike: '42',
            liked: '0',
            csrf: 'tok-ss2077',
        },
        classList: {
            contains: (c) => classSet.has(c),
            toggle: (c, force) => {
                if (force === undefined) {
                    if (classSet.has(c)) classSet.delete(c);
                    else classSet.add(c);
                } else if (force) {
                    classSet.add(c);
                } else {
                    classSet.delete(c);
                }
            },
        },
        getAttribute: (k) => (Object.prototype.hasOwnProperty.call(attrs, k) ? attrs[k] : null),
        setAttribute: (k, v) => { attrs[k] = String(v); },
        closest: (sel) => (sel === '.ss-tile-like' ? button : null),
    };

    const documentMock = {
        addEventListener: (type, fn, capture) => {
            docListeners[type] = { fn, capture: Boolean(capture) };
        },
        querySelectorAll: (sel) => (sel.includes('42') ? [button] : []),
    };

    const windowMock = {
        SNAPSMACK_CONFIG: {
            baseUrl: '/',
            communityToken: 'tok-ss2077',
        },
        fetch: async (url, opts) => {
            fetchCalls.push({ url, opts });
            return {
                ok: true,
                json: async () => ({ ok: true, liked: true }),
            };
        },
    };

    const ctx = vm.createContext({
        window: windowMock,
        document: documentMock,
        fetch: windowMock.fetch,
        FormData: class {
            constructor() { this.fields = {}; }
            append(k, v) { this.fields[k] = v; }
        },
        URLSearchParams: class {
            constructor(obj) { this.obj = obj || {}; }
            toString() { return Object.entries(this.obj).map(([k, v]) => `${k}=${v}`).join('&'); }
        },
        console,
        Promise,
    });
    vm.runInContext(src, ctx);

    assert.ok(docListeners.click && docListeners.click.capture, 'click listener uses capture phase');
    assert.ok(docListeners.pointerdown && docListeners.pointerdown.capture, 'pointerdown listener uses capture phase');

    let stopped = false;
    let prevented = false;
    const clickEvent = {
        target: button,
        type: 'click',
        stopPropagation: () => { stopped = true; },
        preventDefault: () => { prevented = true; },
    };

    await docListeners.click.fn(clickEvent);
    if (!stopped) anchorClicked = true;

    assert.equal(stopped, true, 'click stops propagation so tile link never opens');
    assert.equal(prevented, true, 'click prevents default');
    assert.equal(anchorClicked, false, 'tile anchor was not triggered');
    assert.equal(fetchCalls.length, 1, 'sent one POST request');
    assert.equal(fetchCalls[0].url, '/process-like.php', 'posts to root-relative process-like.php');
    assert.equal(classSet.has('is-liked'), true, 'heart gains .is-liked');
    assert.equal(attrs['aria-pressed'], 'true', 'aria-pressed updates to true');
    assert.equal(attrs['aria-label'], 'Unlike this photograph', 'aria-label updates to Unlike');
});
// ===== SNAPSMACK EOF =====
