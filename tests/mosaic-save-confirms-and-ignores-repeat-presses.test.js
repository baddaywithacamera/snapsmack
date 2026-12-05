'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1795: SAVE MOSAIC says it saved, and pressing it again while a save is
 * in flight does nothing.
 *
 * The button gave no sign, so Sean pressed it four or five times. No earlier
 * version of smack-mosaics.php or smack-mosaic-editor.js ever showed a
 * confirmation (checked in git history), so this is new behaviour, copying the
 * Light Table's Saving… / Saved ✓ / error pattern. On a NEW mosaic (id 0) each
 * press sent its own INSERT, so repeated presses made duplicate mosaics.
 *
 * Runs the real assets/js/smack-mosaic-editor.js against a fake page.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const src = fs.readFileSync(path.join(root, 'assets', 'js', 'smack-mosaic-editor.js'), 'utf8');

function el(id, value) {
    return {
        id, value: value === undefined ? '' : value, innerHTML: '', textContent: '', style: {}, dataset: {},
        disabled: false,
        classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } },
        addEventListener() {}, querySelectorAll() { return []; }, querySelector() { return null; },
        appendChild(c) { return c; }, setAttribute() {}, getAttribute() { return null; },
        closest() { return null; }, remove() {},
    };
}

function boot(mosaicId, ids) {
    const elements = {
        'mosaic-title': el('mosaic-title', 'Happy Halloween 2026'),
        'mosaic-gap': el('mosaic-gap', '4'),
        'mosaic-emphasis': el('mosaic-emphasis', 'natural'),
        'mosaic-layout': el('mosaic-layout', 'asymmetric'),
        'mosaic-shortcode': el('mosaic-shortcode'),
        'mosaic-save-btn': el('mosaic-save-btn'),
        'mosaic-save-status': el('mosaic-save-status'),
    };
    const docListeners = {};
    const requests = [];
    class FakeXHR {
        open(m, u) { this.url = u; }
        setRequestHeader() {}
        send(body) { this.body = body; requests.push(this); }
        respond(obj) { this.status = 200; this.responseText = JSON.stringify(obj); this.onload(); }
        fail() { this.onerror(); }
    }
    const document = {
        currentScript: { dataset: { base: '/', mosaicId: String(mosaicId), selectedIds: JSON.stringify(ids), focusPositions: '{}' } },
        getElementById: (id) => elements[id] || (elements[id] = el(id)),
        addEventListener: (t, f) => { (docListeners[t] = docListeners[t] || []).push(f); },
        querySelectorAll: () => [], querySelector: () => null,
        createElement: () => el('created'),
    };
    const window = { addEventListener() {} };
    const sandbox = {
        window, document, XMLHttpRequest: FakeXHR, history: { replaceState() {} },
        alert: () => {}, setTimeout: () => 0, clearTimeout: () => {}, console,
        Image: function () { return el('img'); },
    };
    vm.createContext(sandbox);
    vm.runInContext(src, sandbox, { filename: 'smack-mosaic-editor.js' });
    (docListeners.DOMContentLoaded || []).forEach((f) => f());
    const saves = () => requests.filter((r) => /action=save_mosaic/.test(r.body || ''));
    return { window, elements, saves };
}

test('THE FAULT: five presses on a new mosaic send one save, not five', () => {
    const { window, elements, saves } = boot(0, [1, 3, 4, 5]);
    for (let i = 0; i < 5; i++) window.saveMosaic();
    assert.equal(saves().length, 1, 'one INSERT while the first is in flight');
    assert.equal(elements['mosaic-save-btn'].disabled, true, 'the button is disabled while saving');
    assert.match(elements['mosaic-save-status'].textContent, /Saving/);
});

test('a successful save says so and re-enables the button', () => {
    const { window, elements, saves } = boot(0, [1, 3]);
    window.saveMosaic();
    saves()[0].respond({ ok: true, id: 14, shortcode: '[mosaic:14]' });
    assert.match(elements['mosaic-save-status'].textContent, /^Saved ✓ at \d\d:\d\d$/);
    assert.equal(elements['mosaic-save-btn'].disabled, false);
});

test('the next press after a save updates the same mosaic, it does not insert another', () => {
    const { window, saves } = boot(0, [1, 3]);
    window.saveMosaic();
    saves()[0].respond({ ok: true, id: 14, shortcode: '[mosaic:14]' });
    window.saveMosaic();
    assert.equal(saves().length, 2);
    assert.match(saves()[1].body, /mosaic_id=14/);
});

test('repeated saves send the same photo order every time', () => {
    const { window, saves } = boot(7, [5, 1, 4, 3]);
    window.saveMosaic();
    const first = saves()[0];
    window.saveMosaic(); // ignored while in flight
    first.respond({ ok: true, id: 7, shortcode: '[mosaic:7]' });
    window.saveMosaic();
    assert.equal(saves().length, 2);
    const order = (r) => new URLSearchParams(r.body).get('asset_ids');
    assert.equal(order(first), '[5,1,4,3]', 'the order on the page is the order sent');
    assert.equal(order(saves()[1]), '[5,1,4,3]', 'order unchanged between saves');
});

test('a refused save says so and the button works again', () => {
    const { window, elements, saves } = boot(7, [1, 3]);
    window.saveMosaic();
    saves()[0].respond({ ok: false, error: 'Database error' });
    assert.match(elements['mosaic-save-status'].textContent, /Not saved — Database error/);
    assert.equal(elements['mosaic-save-btn'].disabled, false);
    window.saveMosaic();
    assert.equal(saves().length, 2, 'can retry');
});

test('a lost reply says the save is not confirmed, not that it failed, and the button works again', () => {
    const { window, elements, saves } = boot(7, [1, 3]);
    window.saveMosaic();
    saves()[0].fail();
    assert.match(elements['mosaic-save-status'].textContent, /not confirmed/);
    assert.doesNotMatch(elements['mosaic-save-status'].textContent, /Not saved/);
    assert.equal(elements['mosaic-save-btn'].disabled, false);
    window.saveMosaic();
    assert.equal(saves().length, 2, 'can retry');
});

// Codex 13023: the database committed a NEW mosaic, the reply was lost, and
// the retry sent id 0 again, making a second row. The retry must carry the
// same save_token so the server can recognise it.
test('THE LOST-REPLY FAULT: a new mosaic retry carries the same save token', () => {
    const { window, saves } = boot(0, [1, 3]);
    window.saveMosaic();
    const first = new URLSearchParams(saves()[0].body);
    assert.match(first.get('save_token') || '', /^[A-Za-z0-9]{32}$/);
    saves()[0].fail();
    window.saveMosaic();
    const second = new URLSearchParams(saves()[1].body);
    assert.equal(second.get('mosaic_id'), '0');
    assert.equal(second.get('save_token'), first.get('save_token'), 'same token on retry');
});

test('an existing mosaic sends no save token; its id already makes a retry an update', () => {
    const { window, saves } = boot(7, [1, 3]);
    window.saveMosaic();
    assert.equal(new URLSearchParams(saves()[0].body).get('save_token'), null);
});

// ===== SNAPSMACK EOF =====
