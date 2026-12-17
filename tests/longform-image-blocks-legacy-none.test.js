'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
// SS-1314. The long-form editor's image cards read the same tokens the public
// parser does. A legacy alignment of "none" got no card. This runs the editor's
// own pattern, parse() and shortcode(), cut from the shipped file.

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const src = fs.readFileSync(
    path.resolve(__dirname, '..', 'assets', 'js', 'smack-longform-image-blocks.js'), 'utf8'
).replace(/\r\n/g, '\n');

function cut(from, to) {
    const a = src.indexOf(from);
    const b = src.indexOf(to, a + from.length);
    assert.ok(a >= 0 && b > a, 'anchor missing: ' + from);
    return src.slice(a, b);
}

function editor(value) {
    const box = { ta: { value } };
    vm.createContext(box);
    vm.runInContext(cut('    var rx = /', '    function clampWidth(')
        + cut('    function clampWidth(', '    function snapWidth(')
        + cut('    function unesc(', '    function parse()')
        + cut('    function parse()', '    function renderedBlock(')
        + '\nthis.parse = parse; this.shortcode = shortcode;', box);
    return box;
}

test('a legacy none token gets a card, centred', () => {
    const blocks = editor('Intro\n\n[img:g42|full|none]\n\nOutro').parse();
    assert.equal(blocks.length, 1);
    assert.equal(blocks[0].id, 42);
    assert.equal(blocks[0].align, 'center');
});

test('none is accepted in any case and keeps its width', () => {
    const blocks = editor('[img:7|small|None|50]').parse();
    assert.equal(blocks.length, 1);
    assert.equal(blocks[0].align, 'center');
    assert.equal(blocks[0].width, 50);
});

test('editing a legacy block writes an alignment every reader accepts', () => {
    const box = editor('[img:g42|full|none]');
    assert.equal(box.shortcode(box.parse()[0]), '[img:g42|full|center|100]');
});

test('left, right and an omitted alignment are unchanged', () => {
    const blocks = editor('[img:1|full|left] [img:2|full|right] [img:3]').parse();
    assert.deepEqual(Array.from(blocks, (b) => b.align), ['left', 'right', 'center']);
});

// ===== SNAPSMACK EOF =====
