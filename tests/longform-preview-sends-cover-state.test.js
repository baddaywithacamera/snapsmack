'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1760, Codex 11747: the editor's Preview button sends the CURRENT cover
 * box and framing, not just the saved ones.
 *
 * An unticked checkbox is absent from FormData, so before this the preview
 * received nothing and fell back to the saved value: untick the box, press
 * Preview, and the cover was still there. The toolbar now sends
 * show_featured_image explicitly as 1 or 0, plus cover_pos_x/y and cover_zoom.
 *
 * Runs the real shortcode-toolbar.js against a fake DOM, clicks the real
 * Preview button, and reads what the submitted form carries.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const toolbarSrc = fs.readFileSync(path.join(root, 'assets', 'js', 'shortcode-toolbar.js'), 'utf8');

function el(attrs) {
    attrs = attrs || {};
    const listeners = {};
    const kids = [];
    return {
        style: {}, value: '', id: attrs.id || '', name: '', type: '', checked: false,
        classList: { add() {}, remove() {}, toggle() {} },
        _kids: kids, _children: {},
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        fire(type) { (listeners[type] || []).forEach((fn) => fn.call(this, { preventDefault() {} })); },
        getAttribute(name) { return name in attrs ? String(attrs[name]) : null; },
        setAttribute(name, value) { attrs[name] = value; },
        querySelectorAll(sel) { return this._children[sel] || []; },
        appendChild(c) { kids.push(c); return c; },
        focus() {},
    };
}

function preview(editorValues, checkbox) {
    const textarea = el({ id: 'long-content' });
    textarea.value = 'Body';
    const editorForm = el();
    editorForm._values = editorValues;
    editorForm.querySelector = (sel) => (sel === 'input[name="show_featured_image"]' ? checkbox : null);
    textarea.closest = (sel) => (sel === 'form' ? editorForm : null);
    const btn = el({ 'data-action': 'preview' });
    const toolbar = el({ 'data-target': 'long-content' });
    toolbar._children['[data-action]'] = [btn];
    toolbar._children['.sc-shortcode-select'] = [];
    const submitted = [];
    const created = [];
    class FakeFormData {
        constructor(form) { this.m = new Map(Object.entries(form._values || {})); }
        has(k) { return this.m.has(k); }
        get(k) { return this.m.get(k); }
    }
    const document = {
        readyState: 'complete',
        querySelectorAll: (sel) => (sel === '.sc-toolbar' ? [toolbar] : []),
        getElementById: (id) => (id === 'long-content' ? textarea : null),
        addEventListener() {},
        createElement: (tag) => {
            const e = el();
            if (tag === 'form') e.submit = () => submitted.push(e);
            created.push(e);
            return e;
        },
        body: { appendChild() {}, removeChild() {} },
    };
    const sandbox = { window: { document }, document, FormData: FakeFormData };
    vm.createContext(sandbox);
    vm.runInContext(toolbarSrc, sandbox, { filename: 'shortcode-toolbar.js' });
    btn.fire('click');
    assert.equal(submitted.length, 1, 'the Preview button submits one form');
    const sent = {};
    for (const f of submitted[0]._kids) sent[f.name] = f.value;
    return sent;
}

const saved = { title: 'T', post_id: '22', featured_image_id: '719', post_date: '',
                cover_pos_x: '30', cover_pos_y: '70', cover_zoom: '150' };

test('THE FAULT: an UNTICKED box is sent as 0, not left out', () => {
    const box = el(); box.checked = false;
    const sent = preview(saved, box);
    assert.equal(sent.show_featured_image, '0');
});

test('a ticked box is sent as 1', () => {
    const box = el(); box.checked = true;
    assert.equal(preview(saved, box).show_featured_image, '1');
});

test('the current cover framing is sent with the preview', () => {
    const box = el(); box.checked = true;
    const sent = preview(saved, box);
    assert.equal(sent.cover_pos_x, '30');
    assert.equal(sent.cover_pos_y, '70');
    assert.equal(sent.cover_zoom, '150');
    assert.equal(sent.featured_image_id, '719', 'the existing cover id still travels');
});

test('an editor without the box sends no show_featured_image at all', () => {
    const sent = preview({ title: 'Page' }, null);
    assert.equal('show_featured_image' in sent, false);
});

// ===== SNAPSMACK EOF =====
