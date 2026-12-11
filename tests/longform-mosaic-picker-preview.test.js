'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1762: the longform MOSAIC picker shows each saved mosaic's photos.
 *
 * It listed a title and a shortcode only (Codex 11849). This runs the real
 * assets/js/smack-post-long-editor.js against a fake page, clicks MOSAIC,
 * answers the picker request the way smack-post-long.php?ajax=mosaics now
 * does, and reads what the picker drew -- then clicks the row and checks the
 * same [mosaic:N] is inserted as before.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const editorSrc = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-post-long-editor.js'), 'utf8');

function fakeElement() {
    const listeners = {};
    return {
        style: {}, value: '', checked: false, disabled: false, innerHTML: '', textContent: '',
        selectionStart: 0, selectionEnd: 0,
        classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } },
        dataset: {},
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        removeEventListener() {},
        fire(type, event) { (listeners[type] || []).forEach((fn) => fn.call(this, event || {})); },
        getAttribute() { return null; }, setAttribute() {},
        querySelector() { return null; }, querySelectorAll() { return []; },
        appendChild(c) { return c; }, focus() {},
    };
}

function run(mosaicsReply) {
    const els = {};
    const byId = (id) => (els[id] = els[id] || fakeElement());
    const attrs = { 'data-post-id': '7', 'data-slug-edited': '1', 'data-base': '/blog/' };
    const script = { getAttribute: (n) => (n in attrs ? attrs[n] : null) };
    function FakeXHR() {}
    FakeXHR.prototype.open = function (m, url) { this.url = url; };
    FakeXHR.prototype.setRequestHeader = function () {};
    FakeXHR.prototype.send = function () {
        this.status = 200;
        this.responseText = /ajax=mosaics/.test(this.url) ? JSON.stringify(mosaicsReply)
            : /ajax=bucket/.test(this.url) ? JSON.stringify({ images: [], bucket: [], total: 0, shown: 0 })
            : '{}';
        if (this.onload) this.onload();
    };
    const sandbox = {
        document: {
            currentScript: script, readyState: 'complete', getElementById: byId,
            querySelector: () => null, querySelectorAll: () => [], addEventListener() {},
            createElement: () => fakeElement(),
        },
        window: { addEventListener() {} },
        XMLHttpRequest: FakeXHR,
        fetch: () => Promise.resolve({ json: () => Promise.resolve({}) }),
        setTimeout, clearTimeout, JSON, String, parseInt, Math, Array, encodeURIComponent,
    };
    vm.createContext(sandbox);
    vm.runInContext(editorSrc, sandbox, { filename: 'smack-post-long-editor.js' });
    byId('mosaic-insert-btn').fire('click');
    return { els, sandbox, byId };
}

const HALLOWEEN = {
    id: 1, title: 'Happy Halloween 2026', photo_count: 4,
    photos: [
        { id: 1, path: 'img_uploads/2026/10/thumbs/a_pumpkin.jpg' },
        { id: 3, path: 'img_uploads/2026/10/thumbs/a_skulls.jpg' },
        { id: 4, path: 'img_uploads/2026/10/thumbs/a_lantern.jpg' },
        { id: 5, path: 'img_uploads/2026/10/thumbs/a_bats.jpg' },
    ],
};

test('THE FAULT: the picker row shows the saved mosaic\'s photos, in saved order', () => {
    const { els } = run([HALLOWEEN]);
    const html = els['mosaic-modal-list'].innerHTML;
    const ids = [...html.matchAll(/data-image-id="(\d+)"/g)].map((m) => Number(m[1]));
    assert.deepEqual(ids, [1, 3, 4, 5], 'each photo id of mosaic #1 is drawn, in its saved order');
    assert.ok(html.includes('src="/blog/img_uploads/2026/10/thumbs/a_skulls.jpg"'), 'thumbs are resolved against the site base');
    assert.ok(html.includes('Happy Halloween 2026') && html.includes('[mosaic:1]'), 'title and shortcode are still shown');
});

test('clicking the row still inserts exactly the same saved shortcode', () => {
    const { els, sandbox, byId } = run([HALLOWEEN]);
    // SS-1757: the row carries its id for the list's delegated click listener,
    // not an inline onclick.
    assert.ok(els['mosaic-modal-list'].innerHTML.includes('data-mosaic-id="1"'));
    assert.ok(!els['mosaic-modal-list'].innerHTML.includes('onclick='));
    const ta = byId('long-content');
    ta.value = 'before';
    ta.selectionStart = ta.selectionEnd = 6;
    sandbox.insertMosaic(1);
    assert.equal(ta.value, 'before\n\n[mosaic:1]\n\n');
});

test('a mosaic with more photos than the strip shows the remainder as a count', () => {
    const big = { id: 9, title: 'Big', photo_count: 12, photos: HALLOWEEN.photos };
    const { els } = run([big]);
    assert.ok(els['mosaic-modal-list'].innerHTML.includes('+8'));
});

test('a mosaic whose photos are all gone says so instead of drawing nothing', () => {
    const { els } = run([{ id: 2, title: 'Empty', photo_count: 0, photos: [] }]);
    assert.ok(els['mosaic-modal-list'].innerHTML.includes('No photos'));
});

test('a title is escaped, not injected as markup', () => {
    const { els } = run([{ id: 3, title: '<img src=x onerror=alert(1)>', photo_count: 0, photos: [] }]);
    const html = els['mosaic-modal-list'].innerHTML;
    assert.ok(!html.includes('<img src=x'), 'raw title markup is not emitted');
    assert.ok(html.includes('&lt;img src=x onerror=alert(1)&gt;'));
});

test('an older server reply with no photos field still lists the mosaic', () => {
    const { els } = run([{ id: 4, title: 'Old reply', updated_at: '2026-01-01' }]);
    const html = els['mosaic-modal-list'].innerHTML;
    assert.ok(html.includes('Old reply') && html.includes('[mosaic:4]'));
});

// ===== SNAPSMACK EOF =====
