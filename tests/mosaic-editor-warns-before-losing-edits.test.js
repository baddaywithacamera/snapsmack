'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1763: the mosaic editor warns before an unsaved edit is lost.
 *
 * The warning itself now lives in the SS-1786/1787 editor (one path, agreed
 * in room 12567-12569): beforeunload compares the would-save fields with the
 * snapshot of the last successful save. This test was written for SS-1763's
 * earlier version and is ported to observe the warning ONLY through the
 * browser's own beforeunload event, so it does not depend on either
 * implementation's internal names.
 *
 * Removing a photo with x only changed the page; nothing was written until
 * SAVE MOSAIC, and leaving the page discarded the edit with no warning while
 * every post using the mosaic kept the saved version. On someshitifound a
 * removed photo therefore "came back" in the post (room 11846/11849).
 *
 * Runs the real assets/js/smack-mosaic-editor.js against a fake page and
 * drives its own controls: remove a photo, reframe, change a setting, save.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const src = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-mosaic-editor.js'), 'utf8');

function el(id, value) {
    const listeners = {};
    return {
        id, value: value === undefined ? '' : value, innerHTML: '', textContent: '', style: {}, dataset: {},
        classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } },
        addEventListener(t, f) { (listeners[t] = listeners[t] || []).push(f); },
        querySelectorAll() { return []; }, querySelector() { return null; },
        appendChild(c) { return c; }, setAttribute() {}, getAttribute() { return null; },
        closest() { return null; }, remove() {},
    };
}

function boot(initialIds) {
    const elements = {
        'mosaic-title': el('mosaic-title', 'Happy Halloween 2026'),
        'mosaic-gap': el('mosaic-gap', '4'),
        'mosaic-emphasis': el('mosaic-emphasis', 'natural'),
        'mosaic-layout': el('mosaic-layout', 'asymmetric'),
        'mosaic-shortcode': el('mosaic-shortcode'),
    };
    const docListeners = {};
    const winListeners = {};
    const requests = [];
    class FakeXHR {
        open(m, u) { this.url = u; }
        setRequestHeader() {}
        send(body) { this.body = body; requests.push(this); }
        respond(obj) { this.status = 200; this.responseText = JSON.stringify(obj); this.onload(); }
    }
    const document = {
        currentScript: { dataset: { base: '/', mosaicId: '1', selectedIds: JSON.stringify(initialIds), focusPositions: '{}' } },
        getElementById: (id) => elements[id] || (elements[id] = el(id)),
        addEventListener: (t, f) => { (docListeners[t] = docListeners[t] || []).push(f); },
        querySelectorAll: () => [], querySelector: () => null,
        createElement: () => el('created'),
    };
    const window = { addEventListener: (t, f) => { (winListeners[t] = winListeners[t] || []).push(f); } };
    const sandbox = {
        window, document, XMLHttpRequest: FakeXHR, history: { replaceState() {} },
        alert: () => {}, setTimeout: () => 0, clearTimeout: () => {}, console,
        Image: function () { return el('img'); }, Number, JSON, Object, Array, String, Math,
    };
    vm.createContext(sandbox);
    vm.runInContext(src, sandbox, { filename: 'smack-mosaic-editor.js' });
    (docListeners.DOMContentLoaded || []).forEach((f) => f());
    const leave = () => {
        const ev = { prevented: false, returnValue: undefined, preventDefault() { this.prevented = true; } };
        (winListeners.beforeunload || []).forEach((f) => f(ev));
        return ev;
    };
    const saveRequest = () => requests.filter((r) => /action=save_mosaic/.test(r.body || '')).pop();
    const unsaved = () => leave().prevented;
    return { window, elements, leave, unsaved, saveRequest };
}

test('a freshly opened mosaic has nothing unsaved and leaving is silent', () => {
    const { window, leave, unsaved } = boot([1, 3, 4, 5]);
    assert.equal(unsaved(), false);
    assert.equal(leave().prevented, false);
});

test('THE FAULT: removing a photo and leaving without SAVE MOSAIC asks first', () => {
    const { window, leave, unsaved } = boot([1, 3, 4, 5]);
    window.removeAsset(1); // the skulls, #3
    assert.equal(unsaved(), true);
    const ev = leave();
    assert.equal(ev.prevented, true, 'the browser is asked to confirm leaving');
    assert.notEqual(ev.returnValue, undefined, 'returnValue is set, which older browsers need to show the prompt');
});

test('changing the title, gap, emphasis or layout also counts as unsaved', () => {
    for (const [id, value] of [['mosaic-title', 'Renamed'], ['mosaic-gap', '9'], ['mosaic-emphasis', 'portrait'], ['mosaic-layout', 'rows']]) {
        const { window, elements, unsaved } = boot([1, 2]);
        elements[id].value = value;
        assert.equal(unsaved(), true, id + ' change is unsaved');
    }
});

test('putting an edit back the way it was is not unsaved', () => {
    const { window, elements, unsaved } = boot([1, 2]);
    elements['mosaic-title'].value = 'Other';
    elements['mosaic-title'].value = 'Happy Halloween 2026';
    assert.equal(unsaved(), false);
});

test('a successful SAVE MOSAIC clears the warning', () => {
    const { window, leave, unsaved, saveRequest } = boot([1, 3, 4, 5]);
    window.removeAsset(1);
    window.saveMosaic();
    saveRequest().respond({ ok: true, id: 1, shortcode: '[mosaic:1]' });
    assert.equal(unsaved(), false);
    assert.equal(leave().prevented, false);
});

test('a failed save keeps the warning', () => {
    const { window, unsaved, saveRequest } = boot([1, 3]);
    window.removeAsset(0);
    window.saveMosaic();
    saveRequest().respond({ ok: false, error: 'nope' });
    assert.equal(unsaved(), true);
});

test('an edit made while the save is in flight stays unsaved', () => {
    const { window, unsaved, saveRequest } = boot([1, 3, 4]);
    window.removeAsset(1);
    window.saveMosaic();
    const req = saveRequest();
    window.removeAsset(0);          // edited before the reply arrived
    req.respond({ ok: true, id: 1, shortcode: '[mosaic:1]' });
    assert.equal(unsaved(), true);
});

// ===== SNAPSMACK EOF =====
