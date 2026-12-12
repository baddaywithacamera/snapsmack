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
assert.ok(hook.includes("if not os.path.isfile(gate_tool):") && hook.includes("but tools/_build/visual-gate.cjs does not; the visual gate cannot run; commit stopped"),
  'no gate tool: skipped only when there are no references either; references without the tool stop the commit');
const { alternativeValue, controlVariants } = require(path.join(root, 'tools', '_build', 'visual-gate.cjs'));
assert.equal(alternativeValue({ type: 'select', default: 'card', options: { card: 'Full', minimal: 'Title' } }), 'minimal', 'select: another listed value');
assert.equal(alternativeValue({ type: 'select', default: '0', options: ['No', 'Yes'] }), '1', 'list select: the other index');
assert.equal(alternativeValue({ type: 'select', default: 'x' }), null, 'select without a list: cannot choose');
assert.equal(alternativeValue({ type: 'range', default: '4', min: '2', max: '25' }), '25', 'range: the far end');
assert.equal(alternativeValue({ type: 'range', default: '25', min: '2', max: '25' }), '2', 'range at max: the other end');
assert.equal(alternativeValue({ type: 'color', default: '#d4d4d4' }), '#ff00ff', 'colour: magenta');
assert.equal(alternativeValue({ type: 'image', default: '' }), null, 'image: not chosen');
const cv = controlVariants('chaplin', { options: {
  chap_nav_color: { type: 'color', default: '#d4d4d4' }, chap_title_font: { type: 'select', options: { A: 'A', B: 'B' }, default: 'A' },
  logo: { type: 'image' } } });
assert.deepEqual(cv.variants.map((v) => v.id), ['chaplin--base', 'chaplin--opt--chap_nav_color'], 'a base and one state per checkable control');
assert.deepEqual(cv.variants[1].settings, { chaplin__chap_nav_color: '#ff00ff', chap_nav_color: '#ff00ff' }, 'saved as the CMS saves a skin option');
assert.deepEqual(cv.notChecked.map((n) => n.key).sort(), ['chap_title_font', 'logo'], 'fonts and images are reported, never passed');
// Muse 16676 items 1, 2 and 5.
const { unstagedRenderedPaths } = require(path.join(root, 'tools', '_build', 'visual-gate.cjs'));
assert.equal(baselineTrailerProblems(['tools/_build/visual-gate-controls.json'], 'U\n').length, 2, 'an exemption change needs both trailers');
assert.equal(baselineTrailerProblems(['tests/visual-baselines/environment.json'], 'U\n').length, 2, 'an environment change needs both trailers');
assert.equal(baselineTrailerProblems(['tests/visual-baselines/chaplin/status.json'], 'U\n').length, 2, 'a status change needs both trailers');
assert.deepEqual(hookScope(['tests/visual-baselines/chaplin/archive-1440.png']), { all: false, skins: ['chaplin'] }, 'a staged reference (even a deletion) is checked');
assert.equal(hookScope(['tests/visual-baselines/environment.json']).all, true, 'the environment belongs to every skin');
assert.deepEqual(unstagedRenderedPaths(['skins/chaplin/style.css', 'docs/x.md', 'core/a.php', 'tests/visual-baselines/chaplin/a.png']),
  ['skins/chaplin/style.css', 'core/a.php', 'tests/visual-baselines/chaplin/a.png'], 'unstaged changes that would be rendered are named');
console.log('visual gate rules: PASS');
// ===== SNAPSMACK EOF =====
