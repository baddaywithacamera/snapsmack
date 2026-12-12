#!/usr/bin/env node
'use strict';

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1907 VISUAL BASELINES: every skin's pages must render pixel-for-pixel as
 * their committed baseline, or the change fails.
 *
 * Design: room 16565 (Muse PASS 16579, PM 16580). Measured before building:
 * all 356 page/width renders came out byte-identical twice, so the tolerance
 * is ZERO -- any changed pixel or page size fails -- and a 4px gap change moves
 * about 70,000 pixels.
 *
 * Borrowed, not new: the pages come from tools/_build/render-geometry-fixtures.php
 * and every screenshot from render() in tools/browser-tests/skin-render-pixel-parity.cjs
 * (Codex's renderer: network blocked, animation off, fixed clock, locale and
 * time zone). This file only decides what to compare and whether it passes.
 *
 *   node tools/_build/visual-gate.cjs check [--skins a,b]   compare; exit 1 on any difference
 *   node tools/_build/visual-gate.cjs update --skins a,b    write those skins' baselines
 *   node tools/_build/visual-gate.cjs update --all          write every baseline
 *   node tools/_build/visual-gate.cjs hook --message-file F  what .githooks/commit-msg runs
 *
 * FAILS CLOSED. A missing baseline, a fixture that will not generate, a render
 * error, a broken fixture image, a size change, or a browser/OS different from
 * the one the baselines were recorded on is a FAIL, never a skip (Muse
 * requirement b). Baselines: tests/visual-baselines/<skin>/<page>-<width>.png,
 * with environment.json beside them and a status.json per skin that says
 * whether Sean approved the look or it was accepted as published.
 */

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const ROOT = path.resolve(__dirname, '..', '..');
const BASELINES = path.join(ROOT, 'tests', 'visual-baselines');
const RENDERER = path.join(ROOT, 'tools', 'browser-tests', 'skin-render-pixel-parity.cjs');

function fail(message) {
  console.error('VISUAL GATE FAILED: ' + message);
  process.exitCode = 1;
}

function parseArgs(argv) {
  const out = { mode: argv[0] || '', skins: null, all: false, evidence: '', messageFile: '' };
  for (let i = 1; i < argv.length; i++) {
    if (argv[i] === '--skins') out.skins = String(argv[++i] || '').split(',').map((s) => s.trim()).filter(Boolean);
    else if (argv[i] === '--all') out.all = true;
    else if (argv[i] === '--evidence') out.evidence = path.resolve(String(argv[++i] || ''));
    else if (argv[i] === '--message-file') out.messageFile = path.resolve(String(argv[++i] || ''));
    else throw new Error('Unknown argument: ' + argv[i]);
  }
  if (!['check', 'update', 'hook'].includes(out.mode)) throw new Error('Usage: visual-gate.cjs check|update|hook [--skins a,b] [--all] [--evidence DIR] [--message-file F]');
  if (out.mode === 'update' && !out.all && !(out.skins && out.skins.length)) {
    // Writing every baseline must be a deliberate act, never a default.
    throw new Error('update needs --skins a,b or --all');
  }
  return out;
}

function generateFixtures() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'snapsmack-visual-gate-'));
  const php = spawnSync('php', [path.join(ROOT, 'tools', '_build', 'render-geometry-fixtures.php'), dir], {
    cwd: ROOT, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024,
  });
  if (php.status !== 0) throw new Error('fixture generation failed: ' + (php.stderr || php.stdout || '').slice(0, 2000));
  const index = JSON.parse(fs.readFileSync(path.join(dir, 'index.json'), 'utf8'));
  if (!Array.isArray(index.pages) || index.pages.length === 0) throw new Error('fixture index lists no pages');
  return { dir, pages: index.pages };
}

function baselineFile(skin, kind, width) {
  return path.join(BASELINES, skin, `${kind}-${width}.png`);
}

function sameEnvironment(a, b) {
  return ['chrome', 'os', 'platform', 'arch'].every((k) => String(a[k]) === String(b[k]));
}

// WHICH SKINS A COMMIT CAN CHANGE THE LOOK OF. A file under skins/<x>/ can
// change skin x; anything every skin is drawn from -- core, the shared CSS and
// JS, the fixture generator -- can change all of them (design 16565, item 6).
const SHARED = [/^core\//, /^assets\/css\//, /^assets\/js\//, /^tools\/_build\/render-geometry-fixtures\.php$/,
  /^tools\/_build\/fixture-head\.php$/, /^tools\/_build\/visual-gate\.cjs$/, /^tools\/browser-tests\/skin-render-pixel-parity\.cjs$/];
function hookScope(staged) {
  if (staged.some((f) => SHARED.some((re) => re.test(f)))) return { all: true, skins: [] };
  const skins = [...new Set(staged.map((f) => (f.match(/^skins\/([^/]+)\//) || [])[1]).filter(Boolean))];
  return { all: false, skins };
}

// A baseline may change only with the room order that authorised the new
// look AND Muse's review of it in the same message (Muse requirement a, PM
// 16580). The hook cannot check offline who wrote those room messages; Muse
// confirms that at review.
const ORDER = /^\s*Visual-change:\s*room\s+\d+\b/im;
const REVIEW = /^\s*Visual-review:\s*Muse\s+\d+\b/im;
function baselineTrailerProblems(staged, message) {
  if (!staged.some((f) => /^tests\/visual-baselines\//.test(f))) return [];
  const out = [];
  if (!ORDER.test(message)) out.push('a baseline changed without a "Visual-change: room <n>" trailer naming the order for the new look');
  if (!REVIEW.test(message)) out.push('a baseline changed without a "Visual-review: Muse <n>" trailer naming Muse\'s review');
  return out;
}

async function main() {
  const args = parseArgs(process.argv.slice(2));
  if (args.mode === 'hook') {
    const staged = spawnSync('git', ['diff', '--cached', '--name-only'], { cwd: ROOT, encoding: 'utf8' }).stdout
      .split(/\r?\n/).map((s) => s.trim()).filter(Boolean);
    const message = args.messageFile ? fs.readFileSync(args.messageFile, 'utf8') : '';
    const trailers = baselineTrailerProblems(staged, message);
    if (trailers.length) return fail(trailers.join('; '));
    const scope = hookScope(staged);
    if (!scope.all && scope.skins.length === 0) return; // nothing that draws a page changed
    if (!fs.existsSync(path.join(BASELINES, 'environment.json'))) {
      // Not armed until the first baselines are committed after Muse's
      // review of this runner. Say so every time rather than pass silently.
      console.log('[visual-gate] no baselines recorded yet (tests/visual-baselines/); the visual gate is not armed.');
      return;
    }
    args.mode = 'check';
    args.all = scope.all;
    args.skins = scope.all ? null : scope.skins;
  }
  const { render, widthsFor, environment } = require(RENDERER);
  const { chromium } = require(path.join(ROOT, 'tools', 'browser-tests', 'runtime.cjs'));
  const fixtures = generateFixtures();
  const pages = fixtures.pages.filter((p) => args.all || !args.skins || args.skins.includes(p.skin));
  if (args.skins) {
    const known = new Set(fixtures.pages.map((p) => p.skin));
    for (const s of args.skins) if (!known.has(s)) throw new Error(`no fixture pages for skin "${s}"`);
  }
  const browser = await chromium.launch({ headless: true });
  try {
    const env = environment(browser);
    const envFile = path.join(BASELINES, 'environment.json');
    if (args.mode === 'check') {
      if (!fs.existsSync(envFile)) return fail(`no recorded environment (${path.relative(ROOT, envFile)}); baselines were never written`);
      const recorded = JSON.parse(fs.readFileSync(envFile, 'utf8'));
      if (!sameEnvironment(recorded, env)) {
        return fail('this browser/OS is not the one the baselines were recorded on, so pixels cannot be compared.\n'
          + '  recorded: ' + JSON.stringify(recorded) + '\n  this run: ' + JSON.stringify(env));
      }
    }
    let checked = 0; const problems = [];
    for (const page of pages) {
      for (const vp of widthsFor(page.skin)) {
        const label = `${page.skin}/${page.kind}@${vp.width}`;
        let shot;
        try {
          shot = await render(browser, path.join(fixtures.dir, page.file), vp, { fixtureRoot: fixtures.dir });
        } catch (e) {
          problems.push(`${label}: render error: ${e && e.message ? e.message : e}`); continue;
        }
        if (shot.brokenImages && shot.brokenImages.length) {
          problems.push(`${label}: broken fixture image(s): ${shot.brokenImages.join(', ')}`); continue;
        }
        const file = baselineFile(page.skin, page.kind, vp.width);
        checked++;
        if (args.mode === 'update') {
          fs.mkdirSync(path.dirname(file), { recursive: true });
          fs.writeFileSync(file, shot.png);
          continue;
        }
        if (!fs.existsSync(file)) { problems.push(`${label}: no baseline (${path.relative(ROOT, file)})`); continue; }
        if (!fs.readFileSync(file).equals(shot.png)) {
          problems.push(`${label}: renders differently from its baseline`);
          if (args.evidence) {
            fs.mkdirSync(args.evidence, { recursive: true });
            fs.copyFileSync(file, path.join(args.evidence, `${page.skin}--${page.kind}--${vp.width}--baseline.png`));
            fs.writeFileSync(path.join(args.evidence, `${page.skin}--${page.kind}--${vp.width}--candidate.png`), shot.png);
          }
        }
      }
    }
    if (args.mode === 'update') {
      fs.mkdirSync(BASELINES, { recursive: true });
      fs.writeFileSync(envFile, JSON.stringify(env, null, 2) + '\n');
      const skins = [...new Set(pages.map((p) => p.skin))];
      for (const skin of skins) {
        const status = path.join(BASELINES, skin, 'status.json');
        if (!fs.existsSync(status)) {
          // Never claimed as approved: only Sean's own look, recorded by hand
          // with its evidence, may say "sean-approved".
          fs.writeFileSync(status, JSON.stringify({ status: 'accepted-as-is', note: 'rendered from this tree; not Sean-approved' }, null, 2) + '\n');
        }
      }
      console.log(`Visual gate: wrote ${checked} baselines for ${skins.length} skin(s).` + (problems.length ? ` ${problems.length} problem(s).` : ''));
    }
    if (problems.length) {
      for (const p of problems) console.error('  - ' + p);
      return fail(`${problems.length} of ${checked + problems.filter((p) => !/renders differently|no baseline/.test(p)).length} page renders failed`);
    }
    if (args.mode === 'check') console.log(`Visual gate: PASS, ${checked} page renders identical to their baselines.`);
  } finally {
    await browser.close();
    fs.rmSync(fixtures.dir, { recursive: true, force: true });
  }
}

if (require.main === module) {
  main().catch((e) => { fail(e && e.message ? e.message : String(e)); });
}
module.exports = { hookScope, baselineTrailerProblems };

// ===== SNAPSMACK EOF =====
