'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * Room 11628: the IMG toolbar button in a longform POST inserts from that
 * post's own photos. Only STATIC PAGES use the Media / Asset Library.
 *
 * Before: every editor's IMG button went to the Asset Library (or, where that
 * picker failed to load, a bare prompt('Image ID (from Media Library)')).
 *
 * After, in the longform editor only: IMG opens the existing Gallery picker on
 * THIS POST'S BUCKET, as it stands on screen (unsaved picks included). The
 * bucket/all switch is shown so the whole Gallery is still one click away.
 * The GALLERY button and the cover picker behave exactly as before.
 *
 * Runs the real shortcode-toolbar.js and smack-longform-gallery-picker.js
 * against a small fake DOM and checks what they request and call.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const toolbarSrc = fs.readFileSync(path.join(root, 'assets', 'js', 'shortcode-toolbar.js'), 'utf8');
const pickerSrc = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-longform-gallery-picker.js'), 'utf8');

function fakeElement(attrs) {
    attrs = attrs || {};
    const listeners = {};
    return {
        style: {},
        value: '',
        innerHTML: '',
        textContent: '',
        id: attrs.id || '',
        classList: { add() {}, remove() {}, toggle() {} },
        _listeners: listeners,
        _children: {},
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        fire(type, event) { (listeners[type] || []).forEach((fn) => fn.call(this, event || { preventDefault() {} })); },
        getAttribute(name) { return name in attrs ? String(attrs[name]) : null; },
        setAttribute(name, value) { attrs[name] = value; },
        querySelectorAll(sel) { return this._children[sel] || []; },
        appendChild(c) { return c; },
        focus() {},
    };
}

// ── shortcode-toolbar.js ───────────────────────────────────────────────────
function runToolbar(textareaId, globals) {
    const textarea = fakeElement({ id: textareaId });
    textarea.id = textareaId;
    const imgBtn = fakeElement({ 'data-action': 'img' });
    const toolbar = fakeElement({ 'data-target': textareaId });
    toolbar._children['[data-action]'] = [imgBtn];
    toolbar._children['.sc-shortcode-select'] = [];
    const prompts = [];
    const window = Object.assign({}, globals);
    const sandbox = {
        window,
        document: {
            readyState: 'complete',
            querySelectorAll: (sel) => (sel === '.sc-toolbar' ? [toolbar] : []),
            getElementById: (id) => (id === textareaId ? textarea : null),
            addEventListener() {},
            createElement: () => fakeElement(),
        },
        prompt: (msg) => { prompts.push(msg); return null; },
    };
    sandbox.window.document = sandbox.document;
    vm.createContext(sandbox);
    vm.runInContext(toolbarSrc, sandbox, { filename: 'shortcode-toolbar.js' });
    imgBtn.fire('click');
    return { prompts };
}

test('longform post: IMG opens the post-photo picker, not the Asset Library', () => {
    const calls = [];
    const { prompts } = runToolbar('long-content', {
        ssOpenPostGalleryPicker: () => calls.push('post-gallery'),
        ssOpenAssetPicker: () => calls.push('asset-library'),
    });
    assert.deepEqual(calls, ['post-gallery']);
    assert.deepEqual(prompts, [], 'no Media Library ID prompt');
});

test('static page: IMG still opens the Asset Library picker', () => {
    const calls = [];
    runToolbar('page-content', {
        ssOpenPostGalleryPicker: () => calls.push('post-gallery'),
        ssOpenAssetPicker: (ctx) => calls.push('asset-library:' + ctx),
    });
    assert.deepEqual(calls, ['asset-library:shortcode']);
});

test('longform post without the gallery picker loaded falls back to the old path, unchanged', () => {
    const calls = [];
    runToolbar('long-content', { ssOpenAssetPicker: () => calls.push('asset-library') });
    assert.deepEqual(calls, ['asset-library']);
});

// ── smack-longform-gallery-picker.js ───────────────────────────────────────
function runPicker(opts) {
    const els = {
        'gallery-insert-btn': fakeElement(),
        'long-cover-btn': fakeElement(),
        'gallery-pick-modal': fakeElement(),
        'gallery-pick-grid': fakeElement({ 'data-base': '/', 'data-post-id': String(opts.postId) }),
        'gallery-pick-search': fakeElement(),
        'gallery-pick-close': fakeElement(),
        'gallery-pick-empty': fakeElement(),
        'long-content': fakeElement({ id: 'long-content' }),
        'gallery-pick-scope': fakeElement(),
    };
    const requests = [];
    function FakeXHR() {}
    FakeXHR.prototype.open = function (method, url) { requests.push(url); };
    FakeXHR.prototype.send = function () {};
    const window = {};
    if (opts.liveBucket !== undefined) window.ssLongformBucketIds = () => opts.liveBucket.slice();
    const sandbox = {
        window,
        document: {
            getElementById: (id) => els[id] || null,
            addEventListener() {},
            createElement: () => fakeElement(),
        },
        XMLHttpRequest: FakeXHR,
        setTimeout,
        clearTimeout,
        encodeURIComponent,
        parseInt,
        Math,
        Array,
        String,
        JSON,
    };
    vm.createContext(sandbox);
    vm.runInContext(pickerSrc, sandbox, { filename: 'smack-longform-gallery-picker.js' });
    return { els, requests, window };
}

test('IMG on a saved post requests exactly the photos in the bucket on screen, unsaved picks included', () => {
    const { window, requests, els } = runPicker({ postId: 42, liveBucket: [7, 9, 13] });
    window.ssOpenPostGalleryPicker();
    assert.equal(requests.length, 1);
    assert.match(requests[0], /[?&]ids=7%2C9%2C13(&|$)/);
    assert.ok(!/bucket_post_id/.test(requests[0]), 'live list, not the saved bucket');
    assert.equal(els['gallery-pick-scope'].style.display, 'flex', 'the bucket/all switch is shown');
});

test('IMG with an empty bucket makes no request (an empty ids= list would return the whole Gallery)', () => {
    const { window, requests, els } = runPicker({ postId: 42, liveBucket: [] });
    window.ssOpenPostGalleryPicker();
    assert.deepEqual(requests, []);
    assert.match(els['gallery-pick-empty'].innerHTML, /bucket has no matching images/);
});

test('IMG on a new post (no bucket yet) opens the whole Gallery, never the Asset Library', () => {
    const { window, requests } = runPicker({ postId: 0 });
    window.ssOpenPostGalleryPicker();
    assert.equal(requests.length, 1);
    assert.match(requests[0], /^smack-gallery\.php\?ajax=1/);
    assert.ok(!/ids=|bucket_post_id/.test(requests[0]));
});

test('GALLERY button is unchanged: whole Gallery, no scope switch', () => {
    const { requests, els } = runPicker({ postId: 42, liveBucket: [7] });
    els['gallery-insert-btn'].fire('click');
    assert.equal(requests.length, 1);
    assert.ok(!/ids=|bucket_post_id/.test(requests[0]), requests[0]);
    assert.equal(els['gallery-pick-scope'].style.display, 'none');
});

test('cover picker is unchanged: it still reads the SAVED bucket', () => {
    const { requests, els } = runPicker({ postId: 42, liveBucket: [7] });
    assert.deepEqual(requests, [], 'nothing is requested until a button is pressed');
    els['long-cover-btn'].fire('click');
    assert.equal(requests.length, 1);
    assert.match(requests[0], /bucket_post_id=42/);
    assert.ok(!/ids=/.test(requests[0]), 'not the live list');
});
// ===== SNAPSMACK EOF =====
