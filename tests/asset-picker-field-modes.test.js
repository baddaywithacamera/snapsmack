'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1797: the blog signature uses the shared Media Library picker
 * (assets/js/smack-asset-picker.js), as the skin image/avatar control does.
 *
 * Runs the real picker against a fake page and clicks its controls:
 *   - a skin image field (no data-picker-value) still receives the file PATH;
 *   - a signature field (data-picker-value="asset-ref") receives "asset:N";
 *   - the preview shows the chosen picture;
 *   - NONE clears the value and shows NONE.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const src = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'smack-asset-picker.js'), 'utf8');

function el(id, extra) {
    const listeners = {};
    const node = Object.assign({
        id, value: '', innerHTML: '', textContent: '', className: '', dataset: {}, children: [],
        classList: {
            set: new Set(),
            add(c) { this.set.add(c); }, remove(c) { this.set.delete(c); }, contains(c) { return this.set.has(c); },
        },
        addEventListener(t, f) { (listeners[t] = listeners[t] || []).push(f); },
        fire(t, ev) { (listeners[t] || []).forEach((f) => f.call(node, ev || { target: node })); },
        appendChild(c) { this.children.push(c); return c; },
        replaceChildren(...c) { this.children = c; this.innerHTML = ''; },
        querySelectorAll() { return []; },
    }, extra || {});
    return node;
}

function boot() {
    const assets = [
        { id: 5, asset_name: 'white-logo.png', asset_path: 'media_assets/white-logo.png' },
        { id: 9, asset_name: 'sig.png', asset_path: 'media_assets/sig.png' },
    ];
    const cells = [];
    const grid = el('asset-picker-grid', {
        dataset: { assets: JSON.stringify(assets), baseUrl: '/' },
        appendChild(c) { cells.push(c); return c; },
        querySelectorAll(sel) { return sel === '.asset-picker-cell' ? cells : []; },
    });
    const overlay = el('ss-asset-picker-overlay');
    overlay.classList.add('d-none');
    const els = {
        'asset-picker-grid': grid,
        'ss-asset-picker-overlay': overlay,
        'asset-picker-close': el('asset-picker-close'),
        'skinimgval-logo': el('skinimgval-logo', { dataset: { previewTarget: 'skinimgval-logo-preview' } }),
        'skinimgval-logo-preview': el('skinimgval-logo-preview'),
        'signature-default-dark': el('signature-default-dark', { value: 'asset:9', dataset: { previewTarget: 'signature-default-dark-preview', pickerValue: 'asset-ref' } }),
        'signature-default-dark-preview': el('signature-default-dark-preview'),
    };
    const chooseSkin = el('btn-skin', { dataset: { assetPickerField: 'skinimgval-logo' } });
    const chooseSig = el('btn-sig', { dataset: { assetPickerField: 'signature-default-dark' } });
    const clearSig = el('btn-none', { dataset: { assetPickerClear: 'signature-default-dark', emptyLabel: 'NONE' } });
    const document = {
        getElementById: (id) => els[id] || null,
        createElement: (tag) => el(tag),
        addEventListener() {},
        querySelectorAll(sel) {
            if (sel === '[data-asset-picker-field]') return [chooseSkin, chooseSig];
            if (sel === '[data-asset-picker-clear]') return [clearSig];
            return [];
        },
    };
    const window = {};
    vm.createContext({ window, document, JSON, console });
    vm.runInContext(src, vm.createContext(Object.assign({ window, document, JSON, console })), { filename: 'smack-asset-picker.js' });
    const pick = (assetId) => cells.find((c) => String(c.dataset.id) === String(assetId)).fire('click');
    return { els, overlay, chooseSkin, chooseSig, clearSig, pick };
}

test('a skin image field still receives the file path', () => {
    const { els, overlay, chooseSkin, pick } = boot();
    chooseSkin.fire('click');
    assert.equal(overlay.classList.contains('d-none'), false, 'the picker opens');
    pick(5);
    assert.equal(els['skinimgval-logo'].value, 'media_assets/white-logo.png');
    assert.match(els['skinimgval-logo-preview'].innerHTML, /<img src="\/media_assets\/white-logo\.png"/);
    assert.equal(overlay.classList.contains('d-none'), true, 'and closes');
});

test('THE RULING: the signature field receives "asset:N", the value the old grid stored', () => {
    const { els, chooseSig, pick } = boot();
    chooseSig.fire('click');
    pick(5);
    assert.equal(els['signature-default-dark'].value, 'asset:5');
    assert.match(els['signature-default-dark-preview'].innerHTML, /<img src="\/media_assets\/white-logo\.png"/,
        'the chosen picture is previewed');
});

test('NONE clears the signature and shows NONE', () => {
    const { els, clearSig } = boot();
    assert.equal(els['signature-default-dark'].value, 'asset:9');
    clearSig.fire('click');
    assert.equal(els['signature-default-dark'].value, '');
    const shown = els['signature-default-dark-preview'].children;
    assert.equal(shown.length, 1);
    assert.equal(shown[0].textContent, 'NONE');
    assert.equal(shown[0].className, 'dim');
});

// Codex 13038: with an empty Media Library there is no picker grid on the
// page, and a saved legacy signature could not be cleared.
test('THE EMPTY-LIBRARY FAULT: with no picker grid, NONE still clears and nothing throws', () => {
    const field = el('signature-default-light', { value: '1', dataset: { previewTarget: 'signature-default-light-preview' } });
    const preview = el('signature-default-light-preview');
    const clear = el('btn-none', { dataset: { assetPickerClear: 'signature-default-light', emptyLabel: 'NONE' } });
    const els = { 'signature-default-light': field, 'signature-default-light-preview': preview };
    const document = {
        getElementById: (id) => els[id] || null,
        createElement: (tag) => el(tag),
        addEventListener() {},
        querySelectorAll: (sel) => (sel === '[data-asset-picker-clear]' ? [clear] : []),
    };
    const window = {};
    assert.doesNotThrow(() => vm.runInContext(src, vm.createContext({ window, document, JSON, console }), { filename: 'smack-asset-picker.js' }));
    clear.fire('click');
    assert.equal(field.value, '', 'the saved legacy signature is cleared');
    assert.equal(preview.children[0].textContent, 'NONE');
});

// ===== SNAPSMACK EOF =====
