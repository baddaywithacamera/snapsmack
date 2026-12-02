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

/**
 * Like runPicker, but answers the gallery request with the images given and
 * exposes a way to click a rendered tile (els.__pick), so an insert can run.
 */
function runPickerWithGrid(opts) {
    const textarea = fakeElement({ id: 'long-content' });
    textarea.selectionStart = 0;
    textarea.selectionEnd = 0;
    const cells = [];
    const grid = fakeElement({ 'data-base': '/', 'data-post-id': String(opts.postId) });
    grid.appendChild = (c) => { cells.push(c); return c; };
    const els = {
        'gallery-insert-btn': fakeElement(),
        'long-cover-btn': fakeElement(),
        'gallery-pick-modal': fakeElement(),
        'gallery-pick-grid': grid,
        'gallery-pick-search': fakeElement(),
        'gallery-pick-close': fakeElement(),
        'gallery-pick-empty': fakeElement(),
        'long-content': textarea,
        'gallery-pick-scope': fakeElement(),
    };
    let pendingXhr = null;
    function FakeXHR() {}
    FakeXHR.prototype.open = function () {};
    FakeXHR.prototype.send = function () { pendingXhr = this; };
    const window = {};
    if (opts.liveBucket !== undefined) window.ssLongformBucketIds = () => opts.liveBucket.slice();
    const sandbox = {
        window,
        document: {
            getElementById: (id) => els[id] || null,
            addEventListener() {},
            createElement: () => fakeElement(),
        },
        Event: function Event(type, init) { this.type = type; this.bubbles = !!(init && init.bubbles); },
        XMLHttpRequest: FakeXHR,
        setTimeout, clearTimeout, encodeURIComponent, parseInt, Math, Array, String, JSON,
    };
    textarea.dispatchEvent = function (event) { this.fire(event.type, event); return true; };
    vm.createContext(sandbox);
    vm.runInContext(pickerSrc, sandbox, { filename: 'smack-longform-gallery-picker.js' });
    els.__pick = (img) => {
        pendingXhr.status = 200;
        pendingXhr.responseText = JSON.stringify({ images: [img] });
        pendingXhr.onload();
        const cell = cells[cells.length - 1];
        assert.ok(cell, 'a tile was rendered for the picked photo');
        cell.fire('click');
    };
    return { window, els };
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

test('room 11656: IMG on a NEW post opens its on-page bucket, not the whole Gallery', () => {
    const empty = runPicker({ postId: 0, liveBucket: [] });
    empty.window.ssOpenPostGalleryPicker();
    assert.deepEqual(empty.requests, [], 'empty bucket: no request');
    assert.match(empty.els['gallery-pick-empty'].innerHTML, /bucket has no matching images/);
    assert.equal(empty.els['gallery-pick-scope'].style.display, 'flex', 'the switch to all Gallery photos is still offered');

    const one = runPicker({ postId: 0, liveBucket: [3] });
    one.window.ssOpenPostGalleryPicker();
    assert.equal(one.requests.length, 1);
    assert.match(one.requests[0], /[?&]ids=3(&|$)/, 'exactly the photo picked into the new post bucket');
});

test('a longform page without the editor script falls back to the whole Gallery, never the Asset Library', () => {
    const { window, requests } = runPicker({ postId: 0 });
    window.ssOpenPostGalleryPicker();
    assert.equal(requests.length, 1);
    assert.match(requests[0], /^smack-gallery\.php\?ajax=1/);
    assert.ok(!/ids=|bucket_post_id/.test(requests[0]));
});

test('room 11656: every inserted photo is added to the bucket, from IMG and from GALLERY', () => {
    for (const open of ['img', 'gallery']) {
        const added = [];
        const { window, els } = runPickerWithGrid({ postId: 42, liveBucket: [1] });
        window.ssLongformBucketAdd = (id, info) => { added.push([id, info]); return true; };
        if (open === 'img') window.ssOpenPostGalleryPicker(); else els['gallery-insert-btn'].fire('click');
        els.__pick({ id: 8, img_title: 'Green field', thumb: '/img_uploads/thumbs/a_8.jpg', img_file: 'img_uploads/g8.jpg' });
        assert.match(els['long-content'].value, /\[img:g8\|full\|center\|100\]/, open + ': shortcode inserted');
        // Field by field: an object built inside the vm sandbox has its own
        // Object prototype, which deepStrictEqual would treat as a difference.
        assert.equal(added.length, 1, open + ': added to the bucket exactly once');
        assert.equal(added[0][0], 8, open + ': the picked photo id');
        assert.equal(added[0][1].name, 'Green field', open + ': with its name');
        assert.equal(added[0][1].path, 'img_uploads/thumbs/a_8.jpg', open + ': and its thumbnail path, leading slash removed');
    }
});

test('the cover picker never adds to the bucket and, on a new post, still opens the whole Gallery', () => {
    const added = [];
    const { requests, els, window } = runPicker({ postId: 0, liveBucket: [3] });
    window.ssLongformBucketAdd = (id) => { added.push(id); return true; };
    els['long-cover-btn'].fire('click');
    assert.equal(requests.length, 1);
    assert.ok(!/ids=|bucket_post_id/.test(requests[0]), 'cover on a new post: whole Gallery, as before');
    assert.deepEqual(added, []);
});

test('GALLERY button is unchanged: whole Gallery, no scope switch', () => {
    const { requests, els } = runPicker({ postId: 42, liveBucket: [7] });
    els['gallery-insert-btn'].fire('click');
    assert.equal(requests.length, 1);
    assert.ok(!/ids=|bucket_post_id/.test(requests[0]), requests[0]);
    assert.equal(els['gallery-pick-scope'].style.display, 'none');
});

test('picking a photo tells the editor the text changed, so the image-card panel shows it (room 11633)', () => {
    const { window, els } = runPickerWithGrid({ postId: 42, liveBucket: [1] });
    const events = [];
    els['long-content'].addEventListener('input', (e) => events.push(e.type));
    window.ssOpenPostGalleryPicker();
    els.__pick({ id: 1, img_title: 'Orange pumpkin', img_file: 'img_uploads/g1.jpg' });
    assert.match(els['long-content'].value, /\[img:g1\|full\|center\|100\]/);
    assert.deepEqual(events, ['input'], 'exactly one input event after the insert');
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
