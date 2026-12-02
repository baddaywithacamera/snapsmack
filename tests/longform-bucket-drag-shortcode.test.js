'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * Dragging a bucket photo into a longform post must drop the Gallery
 * shortcode, never the thumbnail URL. Also covers the move of the editor's
 * inline script into assets/js/smack-post-long-editor.js.
 *
 * Room 11630: an image dragged from the post's bucket rendered huge in the
 * post, from .../thumbs/a_*.jpg. The bucket had no drag handler at all, so the
 * browser dropped the dragged <img>'s src, which is the 900px aspect
 * thumbnail (SNAPSMACK_THUMB_ASPECT_LONG). The site then stretched that
 * thumbnail across the column.
 *
 * This runs the real editor script, as the page loads it, against a small fake
 * DOM: document.currentScript carries the data-* attributes the page emits,
 * the bucket request is answered with one photo, and a dragstart is fired.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const editorSrc = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-post-long-editor.js'), 'utf8');
const page = fs.readFileSync(path.join(root, 'smack-post-long.php'), 'utf8');

function fakeElement() {
    const listeners = {};
    return {
        style: {},
        value: '',
        checked: false,
        disabled: false,
        innerHTML: '',
        textContent: '',
        classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } },
        dataset: {},
        _listeners: listeners,
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        removeEventListener() {},
        fire(type, event) { (listeners[type] || []).forEach((fn) => fn.call(this, event)); },
        getAttribute() { return null; },
        setAttribute() {},
        querySelector() { return null; },
        querySelectorAll() { return []; },
        appendChild(c) { return c; },
        focus() {},
    };
}

/** Run the editor script the way smack-post-long.php loads it. */
function run(attrs) {
    const els = {};
    const byId = (id) => (els[id] = els[id] || fakeElement());
    const script = { getAttribute: (name) => (name in attrs ? String(attrs[name]) : null) };
    const requests = [];

    function FakeXHR() {}
    FakeXHR.prototype.open = function (method, url) { this.url = url; requests.push(url); };
    FakeXHR.prototype.setRequestHeader = function () {};
    FakeXHR.prototype.send = function () {
        this.status = 200;
        this.responseText = /ajax=bucket/.test(this.url)
            ? JSON.stringify({
                images: [{ id: 42, name: 'test photo', path: 'img_uploads/2026/12/thumbs/a_test.jpg' }],
                bucket: [42],
                total: 1,
                shown: 1,
            })
            : JSON.stringify({});
        if (this.onload) this.onload();
    };

    const window = { addEventListener() {} };
    const sandbox = {
        document: {
            currentScript: script,
            readyState: 'complete',
            getElementById: byId,
            querySelector: () => null,
            querySelectorAll: () => [],
            addEventListener() {},
            createElement: () => fakeElement(),
        },
        window,
        XMLHttpRequest: FakeXHR,
        fetch: () => Promise.resolve({ json: () => Promise.resolve({}) }),
        setTimeout,
        clearTimeout,
        JSON,
        String,
        parseInt,
        Math,
        Array,
        encodeURIComponent,
    };
    vm.createContext(sandbox);
    vm.runInContext(editorSrc, sandbox, { filename: 'smack-post-long-editor.js' });
    return { els, requests, window, sandbox };
}

const SAVED_POST = { 'data-post-id': '42', 'data-slug-edited': '1', 'data-base': '/' };

function dragFrom(panel, dragId) {
    const calls = [];
    const tile = { getAttribute: (name) => (name === 'data-drag-id' ? String(dragId) : null) };
    const img = { closest: (sel) => (sel === '[data-drag-id]' ? tile : null) };
    const dataTransfer = {
        clearData() { calls.push(['clearData']); },
        setData(type, value) { calls.push(['setData', type, value]); },
        effectAllowed: 'uninitialized',
    };
    panel.fire('dragstart', { target: img, dataTransfer });
    return { calls, dataTransfer };
}

test('the page loads the editor as a file, with its values as data attributes, and no inline script', () => {
    assert.match(page,
        /<script src="assets\/js\/smack-post-long-editor\.js\?v=<\?php echo SNAPSMACK_VERSION_SHORT; \?>" data-post-id="[^"]+" data-slug-edited="[^"]+" data-base="[^"]+"><\/script>/);
    assert.ok(!/<script>\s*\/\/ --- Slug auto-generation/.test(page), 'the old inline block is gone');
    assert.ok(!editorSrc.includes('<?php'), 'no PHP left in the moved script');
});

test('the moved script reads the post id and base from its own tag', () => {
    const { requests } = run(SAVED_POST);
    assert.ok(requests.some((u) => /ajax=bucket&post_id=42\b/.test(u)), 'bucket loads for post 42: ' + requests.join(' | '));
});

test('the slug-edited flag survives the move: 1 -> true, 0 -> false', () => {
    assert.equal(run(SAVED_POST).sandbox._slugManuallyEdited, true);
    assert.equal(run({ 'data-post-id': '0', 'data-slug-edited': '0', 'data-base': '/' }).sandbox._slugManuallyEdited, false);
});

test('a new post (id 0) still runs and asks for bucket post 0, as the inline block did', () => {
    const { requests } = run({ 'data-post-id': '0', 'data-slug-edited': '0', 'data-base': '/' });
    assert.ok(requests.some((u) => /ajax=bucket&post_id=0\b/.test(u)));
});

test('bucket strip and picker grid tiles are draggable and carry the image id', () => {
    const { els } = run(SAVED_POST);
    assert.match(els['bucket-selected'].innerHTML, /data-drag-id="42" draggable="true"/, 'bucket strip tile');
    assert.match(els['bucket-grid'].innerHTML, /data-drag-id="42" draggable="true"/, 'picker grid tile');
    assert.ok(els['bucket-selected'].innerHTML.includes('src="/img_uploads/2026/12/thumbs/a_test.jpg"'),
        'BASE from data-base still builds the thumbnail src for the strip');
});

test('dragging a bucket photo drops the Gallery shortcode, not the thumbnail URL', () => {
    const { els } = run(SAVED_POST);
    const { calls, dataTransfer } = dragFrom(els['bucket-panel'], 42);

    assert.deepEqual(calls[0], ['clearData'], "the browser's own URL/HTML for the <img> is cleared first");
    const set = calls.filter((c) => c[0] === 'setData');
    assert.equal(set.length, 1, 'exactly one payload is put on the drag');
    assert.equal(set[0][1], 'text/plain');
    assert.equal(set[0][2], '\n\n[img:g42|full|center|100]\n\n');
    assert.ok(!/thumbs|a_test|https?:|img_uploads/.test(set[0][2]), 'no file path or URL is dropped');
    assert.equal(dataTransfer.effectAllowed, 'copy');
});

test('a drag that does not start on a bucket tile is left alone', () => {
    const { els } = run(SAVED_POST);
    const calls = [];
    els['bucket-panel'].fire('dragstart', {
        target: { closest: () => null },
        dataTransfer: { clearData() { calls.push('clear'); }, setData() { calls.push('set'); } },
    });
    assert.deepEqual(calls, []);
});

test('the dropped shortcode is the same one the GALLERY button inserts', () => {
    const picker = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-longform-gallery-picker.js'), 'utf8');
    assert.match(picker, /'\[img:g' \+ id \+ '\|full\|center\|' \+ width \+ '\]'/,
        'gallery picker still inserts [img:gID|full|center|W]; keep the two in step');
});

test('the live bucket list is published for the IMG button (room 11628)', () => {
    const { window } = run(SAVED_POST);
    assert.equal(typeof window.ssLongformBucketIds, 'function');
    assert.deepEqual(Array.from(window.ssLongformBucketIds()), [42]);
});
// ===== SNAPSMACK EOF =====
