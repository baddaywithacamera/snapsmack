'use strict';
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
// SS-1907: which commits the visual gate checks, and what a baseline change
// must carry. Calls the runner's own rules (tools/_build/visual-gate.cjs).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const { hookScope, baselineTrailerProblems } = require(path.join(root, 'tools', '_build', 'visual-gate.cjs'));

assert.deepEqual(hookScope(['skins/chaplin/style.css', 'README.md']), { all: false, skins: ['chaplin'] }, 'a skin change checks that skin');
assert.deepEqual(hookScope(['skins/chaplin/style.css', 'skins/onyx/layout.php']).skins.sort(), ['chaplin', 'onyx'], 'two skins, both');
for (const shared of ['core/skin-presentation.php', 'assets/css/page-archive.css', 'assets/js/ss-engine-calendar.js',
  'tools/_build/render-geometry-fixtures.php', 'tools/browser-tests/skin-render-pixel-parity.cjs']) {
  assert.equal(hookScope([shared]).all, true, `${shared} can change every skin, so all are checked`);
}
assert.deepEqual(hookScope(['docs/notes.md', 'tests/foo.php']), { all: false, skins: [] }, 'nothing that draws a page: no check');

const png = ['tests/visual-baselines/chaplin/archive-1920.png'];
assert.equal(baselineTrailerProblems(png, 'Update\n').length, 2, 'a bare baseline change is refused on both counts');
assert.equal(baselineTrailerProblems(png, 'U\n\nVisual-change: room 16000\n').length, 1, 'the order alone is not enough');
assert.equal(baselineTrailerProblems(png, 'U\n\nVisual-review: Muse 16001\n').length, 1, 'the review alone is not enough');
assert.equal(baselineTrailerProblems(png, 'U\n\nVisual-change: room 16000\nVisual-review: Muse 16001\n').length, 0, 'both: allowed');
assert.equal(baselineTrailerProblems(['skins/chaplin/style.css'], 'U\n').length, 0, 'no baseline touched: no trailer needed');

const hook = fs.readFileSync(path.join(root, '.githooks', 'commit-msg'), 'utf8');
assert.ok(hook.includes("os.path.join('tools', '_build', 'visual-gate.cjs'), 'hook'"), 'commit-msg runs the gate');
assert.ok(/node not found in PATH; the visual gate could not run; commit stopped'\)\s*\n\s*return 1/.test(hook), 'no node: the commit stops');
console.log('visual gate rules: PASS');
// ===== SNAPSMACK EOF =====
