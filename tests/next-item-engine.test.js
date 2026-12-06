/**
 * SNAPSMACK NEXT ITEM (SS-1788): each click shows the next line, looping.
 *
 * The behaviour it must keep is the old TURDPRESS button's, measured by Codex
 * (room 12592): every press shows the next line in order and loops, the box
 * is un-hidden on the first press, a line's markup shows as text, and nothing
 * is sent. The PM chose a generic engine over a CSS-only chain (room 12610)
 * because a CSS chain cannot be pressed again on the same control.
 *
 * THIS IS A BEHAVIOUR TEST. It runs the real engine through node:vm against a
 * small fake DOM and clicks the button.
 *
 * Run:  node --test tests/next-item-engine.test.js
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const ENGINE = path.join(__dirname, '..', 'assets', 'js', 'ss-engine-next-item.js');
const SOURCE = fs.readFileSync(ENGINE, 'utf8');

function el(attrs, kids) {
    const node = {
        attrs: Object.assign({}, attrs),
        children: kids || [],
        hidden: true,
        textContent: '',
        listeners: {},
        innerHTMLWrites: 0,
        getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; },
        addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); },
        click() { (this.listeners.click || []).forEach((fn) => fn({ type: 'click' })); },
    };
    Object.defineProperty(node, 'innerHTML', { set() { node.innerHTMLWrites += 1; } });
    return node;
}
const li = (text) => Object.assign(el({}), { textContent: text });

function page(nodes, random = Math.random) {
    const all = nodes;
    const requests = [];
    const doc = {
        readyState: 'complete',
        querySelectorAll(selector) {
            const m = /^\[([a-z-]+)\]$/.exec(selector);
            assert.ok(m, 'engine used an unexpected selector: ' + selector);
            return all.filter((n) => n.getAttribute(m[1]) !== null);
        },
        addEventListener() {},
    };
    const sandbox = {
        document: doc,
        Math: Object.assign(Object.create(Math), { random }),
        fetch() { requests.push('fetch'); },
        XMLHttpRequest: function () { requests.push('xhr'); },
        navigator: { sendBeacon() { requests.push('beacon'); } },
        localStorage: { setItem() { requests.push('storage'); } },
    };
    vm.runInNewContext(SOURCE, sandbox, { filename: ENGINE });
    return { requests };
}

test('each click shows the next line, in order, looping', () => {
    const button = el({ 'data-ss-next-item': 'jokes' });
    const box = el({ 'data-ss-next-item-out': 'jokes', role: 'alert' });
    const list = el({ 'data-ss-next-item-list': 'jokes' }, [li('one'), li('  '), li(' two '), li('three')]);
    page([button, box, list]);
    assert.equal(box.hidden, true, 'the box stays hidden until the first press');
    const seen = [];
    for (let i = 0; i < 7; i++) { button.click(); seen.push(box.textContent); }
    assert.deepEqual(seen, ['one', 'two', 'three', 'one', 'two', 'three', 'one']);
    assert.equal(box.hidden, false);
});

test('a line is written as text, never as HTML, and nothing is sent or stored', () => {
    const button = el({ 'data-ss-next-item': 'x' });
    const box = el({ 'data-ss-next-item-out': 'x' });
    const list = el({ 'data-ss-next-item-list': 'x' }, [li('<b>two</b> & co.')]);
    const { requests } = page([button, box, list]);
    button.click();
    button.click();
    assert.equal(box.textContent, '<b>two</b> & co.');
    assert.equal(box.innerHTMLWrites, 0);
    assert.deepEqual(requests, []);
});

test('lists are matched by exact name, and two names keep separate places', () => {
    const a = el({ 'data-ss-next-item': 'a' });
    const b = el({ 'data-ss-next-item': 'a"]' });
    const boxA = el({ 'data-ss-next-item-out': 'a' });
    const boxB = el({ 'data-ss-next-item-out': 'a"]' });
    const listA = el({ 'data-ss-next-item-list': 'a' }, [li('a1'), li('a2')]);
    const listB = el({ 'data-ss-next-item-list': 'a"]' }, [li('b1'), li('b2')]);
    page([a, b, boxA, boxB, listA, listB]);
    a.click(); a.click(); b.click();
    assert.equal(boxA.textContent, 'a2');
    assert.equal(boxB.textContent, 'b1');
});

test('a button with no list or no box does nothing and does not throw', () => {
    const lonely = el({ 'data-ss-next-item': 'none' });
    const emptyButton = el({ 'data-ss-next-item': 'empty' });
    const emptyBox = el({ 'data-ss-next-item-out': 'empty' });
    const emptyList = el({ 'data-ss-next-item-list': 'empty' }, [li(' ')]);
    page([lonely, emptyButton, emptyBox, emptyList]);
    assert.equal((lonely.listeners.click || []).length, 0);
    assert.equal((emptyButton.listeners.click || []).length, 0);
    assert.equal(emptyBox.hidden, true);
});

test('opted-in inputs and buttons share one rotation from a random starting line', () => {
    const button = el({ 'data-ss-next-item': 'jokes' });
    const otherButton = el({ 'data-ss-next-item': 'jokes' });
    const user = el({ 'data-ss-next-item-enter': 'jokes' });
    const password = el({ 'data-ss-next-item-enter': 'jokes' });
    const box = el({ 'data-ss-next-item-out': 'jokes' });
    const list = el({
        'data-ss-next-item-list': 'jokes',
        'data-ss-next-item-random': '',
    }, [li('first'), li('second'), li('third')]);
    const nodes = [button, otherButton, user, password, box, list];
    for (const field of [user, password]) {
        Object.defineProperty(field, 'value', {
            get() { assert.fail('the engine read a parody input'); },
        });
    }
    let prevented = 0;
    const key = (field, event) => field.listeners.keydown.forEach(listener => listener({
        ...event,
        preventDefault() { prevented += 1; },
    }));

    const { requests } = page(nodes, () => 0.5);
    key(user, { key: 'A' });
    key(user, { key: 'Enter', isComposing: true });
    key(user, { key: 'Enter', repeat: true });
    assert.equal(box.hidden, true);
    key(user, { key: 'Enter' });
    assert.equal(box.textContent, 'second');
    key(password, { key: 'Enter' });
    assert.equal(box.textContent, 'third');
    button.click();
    assert.equal(box.textContent, 'first');
    otherButton.click();
    assert.equal(box.textContent, 'second');
    assert.equal(prevented, 2);
    assert.deepEqual(requests, []);
});

// ===== SNAPSMACK EOF =====
