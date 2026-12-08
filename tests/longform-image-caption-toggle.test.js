'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1792 — an inline image's caption in the long-form editor: pre-filled from
 * the image's stored caption, with a "Show caption" switch.
 *
 * RUNS the real assets/js/smack-longform-image-blocks.js against the same small
 * fake page as tests/longform-image-blocks-quick-rewrite.test.js, and checks
 * the post body each action produces. Set SS1792_SCRIPT to another copy of the
 * script to check it instead (used to confirm this fails on the old file).
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const scriptPath = process.env.SS1792_SCRIPT
    || path.resolve(__dirname, '..', 'assets', 'js', 'smack-longform-image-blocks.js');
const src = fs.readFileSync(scriptPath, 'utf8');

function fakeElement(tag) {
    const listeners = {};
    const el = {
        tagName: String(tag || 'div').toUpperCase(),
        style: {}, value: '', checked: false, children: [], _parts: {},
        getAttribute(name) { return this['attr:' + name] || null; },
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        dispatchEvent(event) { (listeners[event.type] || []).forEach((fn) => fn.call(el, event)); return true; },
        appendChild(child) { this.children.push(child); return child; },
        querySelector(sel) { if (!this._parts[sel]) this._parts[sel] = fakeElement('part'); return this._parts[sel]; },
        querySelectorAll(selector) {
            // This fixture leaves rotation disabled, so the card has no rotate buttons.
            assert.equal(selector, '[data-rotate]');
            assert.doesNotMatch(this.innerHTML, /\bdata-rotate=/);
            return [];
        },
        getBoundingClientRect() { return { left: 0, right: 100, width: 100 }; },
        setPointerCapture() {}, removeEventListener() {},
    };
    let html = '';
    Object.defineProperty(el, 'innerHTML', {
        get() { return html; },
        set(v) {
            html = String(v);
            if (html === '') this.children = [];
            // The editor decodes entities the browser way: textarea.innerHTML
            // in, .value out (unesc()). Do the same here.
            if (this.tagName === 'TEXTAREA') {
                this.value = html.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&');
            }
        },
    });
    return el;
}

function loadEditor(initialBody, libraryImages) {
    const panel = fakeElement('div');
    panel['attr:data-target'] = 'long-content';
    panel['attr:data-base'] = '/';
    const list = fakeElement('div');
    const ta = fakeElement('textarea');
    ta.value = initialBody;
    const byId = { 'long-image-blocks': panel, 'long-image-block-list': list, 'long-content': ta };
    const timers = [];
    const sandbox = {
        document: { getElementById: (id) => byId[id] || null, createElement: (t) => fakeElement(t) },
        Event: function Event(type) { this.type = type; },
        setTimeout: (fn) => { timers.push(fn); return timers.length; },
        clearTimeout: () => {},
        fetch: (url) => Promise.resolve({ json: () => Promise.resolve({
            images: String(url).startsWith('smack-media.php') ? (libraryImages || []) : [] }) }),
        Promise, Object, Array, Math, String, parseInt,
    };
    vm.createContext(sandbox);
    vm.runInContext(src, sandbox, { filename: path.basename(scriptPath) });
    // Rebuild the cards the way the editor does 120ms after an edit.
    const refresh = async () => { const t = timers.splice(0); t.forEach((fn) => fn()); await settle(); };
    return { ta, list, refresh };
}
async function settle() { for (let i = 0; i < 8; i++) await Promise.resolve(); }
const fire = (el, type) => el.dispatchEvent({ type });

test('SS-1792: the card offers the image\'s stored caption, unticked, and writes nothing yet', async () => {
    const { ta, list } = loadEditor('A\n\n[img:5]\n\nB', [{ id: 5, img_title: 'Pier', img_caption: 'Steveston pier, 6 a.m.' }]);
    await settle();
    const card = list.children[0];
    assert.match(card.innerHTML, /data-caption-show type="checkbox">/, 'a Show caption checkbox, not ticked');
    assert.match(card.innerHTML, /data-caption type="text"[^>]*value="Steveston pier, 6 a\.m\."/, 'the box is pre-filled with the stored caption');
    assert.equal(ta.value, 'A\n\n[img:5]\n\nB', 'nothing is added to the post until the author asks');
});

test('SS-1792: ticking Show caption writes the pre-filled caption, escaped', async () => {
    const { ta, list } = loadEditor('[img:5]', [{ id: 5, img_caption: 'Fish & <chips>' }]);
    await settle();
    const card = list.children[0];
    card.querySelector('[data-caption]').value = 'Fish & <chips>';
    const show = card.querySelector('[data-caption-show]');
    show.checked = true; fire(show, 'change');
    assert.equal(ta.value, '<figure class="snap-image-figure">[img:5|full|center|100]<figcaption>Fish &amp; &lt;chips&gt;</figcaption></figure>');
});

test('SS-1792: typing a caption shows it at once, as before', async () => {
    const { ta, list } = loadEditor('[img:7]');
    await settle();
    const card = list.children[0];
    const box = card.querySelector('[data-caption]');
    box.value = 'Morning fog'; fire(box, 'change');
    assert.equal(ta.value, '<figure class="snap-image-figure">[img:7|full|center|100]<figcaption>Morning fog</figcaption></figure>');
    assert.equal(card.querySelector('[data-caption-show]').checked, true, 'the switch follows: it is now on');
});

test('SS-1792: unticking hides the caption but keeps the words; ticking brings them back', async () => {
    const { ta, list, refresh } = loadEditor('<figure class="snap-image-figure">[img:7|full|center|100]<figcaption>Morning fog</figcaption></figure>');
    await settle();
    let card = list.children[0];
    assert.match(card.innerHTML, /data-caption-show type="checkbox" checked>/, 'a caption already in the post shows the switch on');
    const show = card.querySelector('[data-caption-show]');
    card.querySelector('[data-caption]').value = 'Morning fog';
    show.checked = false; fire(show, 'change');
    assert.equal(ta.value, '[img:7|full|center|100]', 'hidden: the figure wrapper is gone');
    await refresh();
    card = list.children[0];
    assert.match(card.innerHTML, /value="Morning fog"/, 'the words are still in the box after the cards are rebuilt');
    const show2 = card.querySelector('[data-caption-show]');
    card.querySelector('[data-caption]').value = 'Morning fog';
    show2.checked = true; fire(show2, 'change');
    assert.equal(ta.value, '<figure class="snap-image-figure">[img:7|full|center|100]<figcaption>Morning fog</figcaption></figure>');
});

test('SS-1792: clearing the box removes the caption; ticking an empty box does nothing', async () => {
    const { ta, list } = loadEditor('<figure class="snap-image-figure">[img:7|full|center|100]<figcaption>X</figcaption></figure>');
    await settle();
    const card = list.children[0];
    const box = card.querySelector('[data-caption]');
    box.value = '   '; fire(box, 'change');
    assert.equal(ta.value, '[img:7|full|center|100]');
    const show = card.querySelector('[data-caption-show]');
    show.checked = true; fire(show, 'change');
    assert.equal(show.checked, false, 'nothing to show, so the switch goes back off');
    assert.equal(ta.value, '[img:7|full|center|100]', 'and the post is unchanged');
});
// ===== SNAPSMACK EOF =====
