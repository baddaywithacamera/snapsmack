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
// opts.fieldValue: what the server printed into #bucket-image-ids (the saved bucket).
// opts.holdBucket: hold the bucket request; the returned release() answers it.
function run(attrs, opts) {
    opts = opts || {};
    const els = {};
    const byId = (id) => (els[id] = els[id] || fakeElement());
    if (opts.fieldValue !== undefined) byId('bucket-image-ids').value = opts.fieldValue;
    const script = { getAttribute: (name) => (name in attrs ? String(attrs[name]) : null) };
    const requests = [];
    const held = [];

    function FakeXHR() {}
    FakeXHR.prototype.open = function (method, url) { this.url = url; requests.push(url); };
    FakeXHR.prototype.setRequestHeader = function () {};
    FakeXHR.prototype.send = function () {
        if (opts.holdBucket && /ajax=bucket/.test(this.url)) { held.push(this); return; }
        this.respond();
    };
    FakeXHR.prototype.respond = function () {
        this.status = 200;
        this.responseText = /ajax=bucket/.test(this.url)
            ? JSON.stringify({
                images: [
                    { id: 42, name: 'test photo', path: 'img_uploads/2026/12/thumbs/a_test.jpg' },
                    { id: 9, name: 'grid photo not in the bucket', path: 'img_uploads/2026/12/thumbs/a_9.jpg' },
                ],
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
    const release = () => { while (held.length) held.shift().respond(); };
    return { els, requests, window, sandbox, release };
}

const SAVED_POST = { 'data-post-id': '42', 'data-slug-edited': '1', 'data-base': '/' };

function dragFrom(panel, dragId, fromGrid) {
    const calls = [];
    const tile = {
        getAttribute: (name) => (name === 'data-drag-id' ? String(dragId) : (name === 'data-pick' && fromGrid ? String(dragId) : null)),
        hasAttribute: (name) => name === 'data-drag-id' || (name === 'data-pick' && !!fromGrid),
    };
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

// ── Room 11656: Sean's ruling — every photo reaches the post through its bucket ──

test('the hidden bucket field starts equal to the saved bucket, so a post save keeps it', () => {
    const { els } = run(SAVED_POST);
    assert.equal(els['bucket-image-ids'].value, '[42]');
});

test('a Gallery pick goes INTO the bucket: id added once, field synced, strip shows it', () => {
    const { els, window } = run(SAVED_POST);
    assert.equal(window.ssLongformBucketAdd(7, { name: 'Picked elsewhere', path: 'img_uploads/thumbs/a_7.jpg' }), true);
    assert.equal(els['bucket-image-ids'].value, '[42,7]');
    assert.ok(els['bucket-selected'].innerHTML.includes('data-drag-id="7"'), 'strip draws the newly added photo');
    assert.ok(els['bucket-selected'].innerHTML.includes('src="/img_uploads/thumbs/a_7.jpg"'), 'from the info the picker passed');
    assert.equal(window.ssLongformBucketAdd(7), false, 'adding it again changes nothing');
    assert.equal(els['bucket-image-ids'].value, '[42,7]');
    assert.match(els['bucket-status'].textContent, /2 photos — unsaved/);
});

test('a NEW post has a working bucket: no separate Save button, status says it saves with the post', () => {
    const { els, window } = run({ 'data-post-id': '0', 'data-slug-edited': '0', 'data-base': '/' });
    assert.equal(els['bucket-save-btn'].hidden, true, 'Save bucket would always fail without a post id, so it is hidden');
    assert.equal(typeof window.ssLongformBucketIds, 'function', 'the picker can read the new post bucket');
    window.ssLongformBucketAdd(3, { name: 'Blue door', path: 'img_uploads/thumbs/a_3.jpg' });
    assert.ok(Array.from(window.ssLongformBucketIds()).includes(3));
    assert.ok(els['bucket-image-ids'].value.includes('3'), 'the field the post form sends carries it');
    assert.match(els['bucket-status'].textContent, /saved with the post/);
});

test('a SAVED post keeps its Save bucket button', () => {
    const { els } = run(SAVED_POST);
    assert.notEqual(els['bucket-save-btn'].hidden, true);
});

test('a Gallery-grid photo that is DROPPED into the text joins the bucket, after the drag ends', () => {
    const { els } = run(SAVED_POST);
    const before = els['bucket-selected'].innerHTML;
    const { calls } = dragFrom(els['bucket-panel'], 9, true);
    assert.equal(calls.filter((c) => c[0] === 'setData')[0][2].trim(), '[img:g9|full|center|100]');
    assert.equal(els['bucket-image-ids'].value, '[42]', 'nothing added while the drag is still in the air');
    assert.equal(els['bucket-selected'].innerHTML, before, 'NOT redrawn mid-drag (that would destroy the dragged tile)');
    els['bucket-panel'].fire('dragend', { dataTransfer: { dropEffect: 'copy' } });   // the text box accepted it
    assert.equal(els['bucket-image-ids'].value, '[42,9]', 'added once the drop succeeded');
    assert.ok(els['bucket-selected'].innerHTML.includes('data-drag-id="9"'), 'and drawn in the strip');
});

test('Codex 11663: a CANCELLED grid drag adds nothing to the bucket', () => {
    const { els } = run(SAVED_POST);
    dragFrom(els['bucket-panel'], 9, true);
    els['bucket-panel'].fire('dragend', { dataTransfer: { dropEffect: 'none' } });   // Esc, or dropped nowhere
    assert.equal(els['bucket-image-ids'].value, '[42]');
    assert.ok(!els['bucket-selected'].innerHTML.includes('data-drag-id="9"'));
    // and a later unrelated dragend does not resurrect it
    els['bucket-panel'].fire('dragend', { dataTransfer: { dropEffect: 'copy' } });
    assert.equal(els['bucket-image-ids'].value, '[42]', 'the pending drag was cleared, not left waiting');
});

test('Codex 11660: a pick made BEFORE the bucket request answers keeps the saved photos', () => {
    // The server printed the saved bucket [42] into the field; the request is held.
    const { els, window, release } = run(SAVED_POST, { fieldValue: '[42]', holdBucket: true });
    assert.deepEqual(Array.from(window.ssLongformBucketIds()), [42], 'the in-page bucket starts from the saved list, not empty');
    window.ssLongformBucketAdd(7, { name: 'Early pick', path: 'img_uploads/thumbs/a_7.jpg' });
    assert.equal(els['bucket-image-ids'].value, '[42,7]', 'the field the post form sends still holds the saved photo');
    release();   // now the bucket request answers with bucket [42]
    assert.equal(els['bucket-image-ids'].value, '[42,7]', 'after the reply: saved photo kept, early pick kept');
    assert.deepEqual(Array.from(window.ssLongformBucketIds()), [42, 7]);
    assert.ok(els['bucket-selected'].innerHTML.includes('data-drag-id="42"') && els['bucket-selected'].innerHTML.includes('data-drag-id="7"'),
        'the strip shows both');
});

test('a malformed bucket field falls back to the server bucket instead of breaking', () => {
    const { els, window } = run(SAVED_POST, { fieldValue: 'not json' });
    assert.deepEqual(Array.from(window.ssLongformBucketIds()), [42]);
    assert.equal(els['bucket-image-ids'].value, '[42]');
});

test('dragging a photo already in the bucket strip does not add it twice', () => {
    const { els } = run(SAVED_POST);
    dragFrom(els['bucket-panel'], 42, false);
    assert.equal(els['bucket-image-ids'].value, '[42]');
});

test('the live bucket list is published for the IMG button (room 11628)', () => {
    const { window } = run(SAVED_POST);
    assert.equal(typeof window.ssLongformBucketIds, 'function');
    assert.deepEqual(Array.from(window.ssLongformBucketIds()), [42]);
});
// ===== SNAPSMACK EOF =====
