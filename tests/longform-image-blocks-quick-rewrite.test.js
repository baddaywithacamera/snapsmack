'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1626 — two quick width changes must never leave shortcode text behind.
 *
 * Each image card in the longform editor used to remember where its shortcode
 * started and ended. When a width change rewrote the shortcode LONGER than the
 * original, those offsets went stale, and the card list only refreshes 120ms
 * later. A second change inside that window cut the text at the old offsets
 * and left the tail of the previous shortcode in the post as ordinary text.
 *
 * tests/longform-image-blocks-resize.test.js only checks that the source
 * contains `ordinal: blocks.length`. This file RUNS the real editor script
 * against a small fake DOM, holds the refresh timer so the second change lands
 * inside the window, and checks the post body that results.
 *
 * Set SS1626_SCRIPT to another copy of the script to check it instead
 * (used to confirm this test fails on the pre-fix file).
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const scriptPath = process.env.SS1626_SCRIPT
    || path.resolve(__dirname, '..', 'assets', 'js', 'smack-longform-image-blocks.js');
const src = fs.readFileSync(scriptPath, 'utf8');

function fakeElement(tag) {
    const listeners = {};
    const el = {
        tagName: String(tag || 'div').toUpperCase(),
        style: {},
        value: '',
        children: [],
        _parts: {},
        _listeners: listeners,
        getAttribute(name) { return this['attr:' + name] || null; },
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        dispatchEvent(event) {
            (listeners[event.type] || []).forEach((fn) => fn.call(el, event));
            return true;
        },
        appendChild(child) { this.children.push(child); return child; },
        querySelector(sel) {
            if (!this._parts[sel]) this._parts[sel] = fakeElement('part');
            return this._parts[sel];
        },
        querySelectorAll(selector) {
            // This fixture leaves rotation disabled, so the card has no rotate buttons.
            assert.equal(selector, '[data-rotate]');
            assert.doesNotMatch(this.innerHTML, /\bdata-rotate=/);
            return [];
        },
        getBoundingClientRect() { return { left: 0, right: 100, width: 100 }; },
        setPointerCapture() {},
        removeEventListener() {},
    };
    let html = '';
    Object.defineProperty(el, 'innerHTML', {
        get() { return html; },
        set(v) {
            html = String(v);
            if (html === '') this.children = [];
        },
    });
    return el;
}

/** Load the real script with a fake page. Timers are captured, never auto-run. */
function loadEditor(initialBody) {
    const panel = fakeElement('div');
    panel['attr:data-target'] = 'long-content';
    panel['attr:data-base'] = '/';
    const list = fakeElement('div');
    const ta = fakeElement('textarea');
    ta.value = initialBody;
    const byId = { 'long-image-blocks': panel, 'long-image-block-list': list, 'long-content': ta };
    const timers = [];

    const sandbox = {
        document: {
            getElementById: (id) => byId[id] || null,
            createElement: (tag) => fakeElement(tag),
        },
        Event: function Event(type) { this.type = type; },
        setTimeout: (fn) => { timers.push(fn); return timers.length; },
        clearTimeout: () => {},
        fetch: () => Promise.resolve({ json: () => Promise.resolve({ images: [] }) }),
        Promise,
        Object,
        Array,
        Math,
        String,
        parseInt,
    };
    vm.createContext(sandbox);
    vm.runInContext(src, sandbox, { filename: path.basename(scriptPath) });
    return { ta, list, timers };
}

/** Let the initial fetch -> render chain settle (microtasks only). */
async function settle() {
    for (let i = 0; i < 5; i++) await Promise.resolve();
}

function changeWidth(card, value) {
    const range = card.querySelector('[data-width]');
    range.value = String(value);
    range.dispatchEvent({ type: 'change' });
}

const SHORTCODE_TAIL = /\|(?:full|small|wall)\|(?:left|center|right)\|\d+\]|^\d*\]/m;

test('SS-1626: two quick width changes on a growing shortcode leave a clean body', async () => {
    // [img:5] is the short form; rewriting it adds |full|center|NN, so it grows.
    const { ta, list, timers } = loadEditor('Intro\n\n[img:5]\n\nOutro');
    await settle();
    assert.equal(list.children.length, 1, 'one image card rendered');
    const card = list.children[0];
    const refreshesBefore = timers.length;

    changeWidth(card, 50);
    changeWidth(card, 30); // same stale card, inside the 120ms refresh window

    assert.ok(timers.length > refreshesBefore, 'the refresh was scheduled and is still pending');
    assert.equal(ta.value, 'Intro\n\n[img:5|full|center|30]\n\nOutro');
    assert.equal((ta.value.match(/\[img:/g) || []).length, 1, 'exactly one shortcode remains');
    assert.ok(!/\]\s*\|?\d*\]/.test(ta.value), 'no orphaned shortcode tail after the shortcode');
});

test('SS-1626: a growing first image does not corrupt a quick change to the second', async () => {
    const { ta, list } = loadEditor('A\n\n[img:5]\n\nB\n\n[img:7]\n\nC');
    await settle();
    assert.equal(list.children.length, 2, 'two image cards rendered');
    const [first, second] = list.children;

    changeWidth(first, 50);  // first shortcode grows; second's old offsets are now wrong
    changeWidth(second, 40); // stale second card, inside the window

    assert.equal(ta.value, 'A\n\n[img:5|full|center|50]\n\nB\n\n[img:7|full|center|40]\n\nC');
});

test('SS-1626: after a remove, a quick change rewrites the image it belongs to, not its neighbour', async () => {
    // The same photo used three times. The author removes the first copy, then
    // changes the 70% copy before the card list refreshes.
    const { ta, list } = loadEditor('A [img:5|full|center|60] B [img:5|full|center|70] C [img:5|full|center|80] D');
    await settle();
    const [first, second] = list.children;
    first.querySelector('[data-remove]').dispatchEvent({ type: 'click' });
    changeWidth(second, 30);
    assert.equal(ta.value, 'A  B [img:5|full|center|30] C [img:5|full|center|80] D',
        'the 70% image became 30%; the 80% image is untouched');
});

test('SS-1626: after a remove, a quick change to a later image is applied, not dropped', async () => {
    const { ta, list } = loadEditor('A [img:4] B [img:9] C [img:5] D');
    await settle();
    const [first, , third] = list.children;
    first.querySelector('[data-remove]').dispatchEvent({ type: 'click' });
    changeWidth(third, 30);
    assert.equal(ta.value, 'A  B [img:9] C [img:5|full|center|30] D');
});

test('SS-1626: a removed image card cannot write again', async () => {
    const { ta, list } = loadEditor('A [img:4] B [img:9] C');
    await settle();
    const [first] = list.children;
    first.querySelector('[data-remove]').dispatchEvent({ type: 'click' });
    changeWidth(first, 30); // its card is still on screen for up to 120ms
    assert.equal(ta.value, 'A  B [img:9] C', 'the surviving image is not touched by the removed card');
});

test('SS-1626: many rapid changes still rewrite only the one shortcode', async () => {
    const { ta, list } = loadEditor('Lead [img:g12] tail');
    await settle();
    const card = list.children[0];
    [25, 100, 35, 90, 45].forEach((w) => changeWidth(card, w));
    assert.equal(ta.value, 'Lead [img:g12|full|center|45] tail');
    assert.ok(!SHORTCODE_TAIL.test(ta.value.replace('[img:g12|full|center|45]', '')),
        'no shortcode fragment outside the one shortcode');
});
// ===== SNAPSMACK EOF =====
