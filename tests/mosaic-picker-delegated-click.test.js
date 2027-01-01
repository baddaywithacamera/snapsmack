'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1757: the long-form editor's MOSAIC dialog lists mosaics without inline
 * onclick/onmouseover/onmouseout handlers (a strict script policy refuses
 * them). One delegated click listener on the list inserts the clicked row's
 * mosaic; the hover is a CSS rule. Runs the real mosaic section of
 * assets/js/smack-post-long-editor.js against a fake page and clicks a row.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..');
const src = fs.readFileSync(path.join(root, 'assets/js/smack-post-long-editor.js'), 'utf8');
const start = src.indexOf('function mosaicEsc');
const end = src.indexOf('(function () {\n    var panel', start);
const mosaicSection = src.slice(start, end);

function element(id) {
    const handlers = {};
    return {
        id, style: {}, value: '', innerHTML: '', selectionStart: 0, selectionEnd: 0,
        addEventListener(type, fn) { (handlers[type] = handlers[type] || []).push(fn); },
        dispatch(type, event) { (handlers[type] || []).forEach((fn) => fn.call(this, event)); },
        contains() { return true; },
        focus() {},
    };
}

test('a row click inserts that mosaic, with no inline handlers in the markup', () => {
    assert.ok(start >= 0 && end > start, 'the mosaic section of the editor script was found');
    const els = {};
    ['mosaic-modal', 'mosaic-modal-list', 'mosaic-insert-btn', 'long-content'].forEach((id) => { els[id] = element(id); });
    let xhr;
    const sandbox = {
        document: { getElementById: (id) => els[id] },
        XMLHttpRequest: function () { xhr = this; this.open = () => {}; this.send = () => {}; },
        __ssPostLongBase: '/', __ssPostLongPostId: 0,
    };
    sandbox.window = sandbox;
    vm.runInNewContext(mosaicSection, sandbox);

    sandbox.openMosaicModal();
    xhr.status = 200;
    xhr.responseText = JSON.stringify([{ id: 7, title: 'Seven', photos: [] }, { id: 9, title: 'Nine', photos: [] }]);
    xhr.onload();
    const html = els['mosaic-modal-list'].innerHTML;
    assert.match(html, /data-mosaic-id="7"/);
    assert.doesNotMatch(html, /\son(click|mouseover|mouseout)=/, 'rows must carry no inline handlers');

    const row = { getAttribute: (n) => (n === 'data-mosaic-id' ? '9' : null) };
    const target = { closest: (sel) => (sel === '.mosaic-picker-row' ? row : null) };
    els['mosaic-modal-list'].dispatch('click', { target });
    assert.equal(els['long-content'].value, '\n\n[mosaic:9]\n\n', 'the clicked row\'s mosaic is inserted');
    assert.equal(els['mosaic-modal'].style.display, 'none', 'the dialog closes after inserting');

    const css = fs.readFileSync(path.join(root, 'assets/css/admin-theme-geometry-master.css'), 'utf8');
    assert.match(css, /\.mosaic-picker-row:hover\s*\{[^}]*background:\s*var\(--hover-bg\)/, 'the hover lives in CSS');
});

// ===== SNAPSMACK EOF =====
