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
 *   node tools/_build/visual-gate.cjs controls --skins a,b  every control drawn in two states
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
  const out = { mode: argv[0] || '', skins: null, all: false, evidence: '', messageFile: '', strict: false };
  for (let i = 1; i < argv.length; i++) {
    if (argv[i] === '--skins') out.skins = String(argv[++i] || '').split(',').map((s) => s.trim()).filter(Boolean);
    else if (argv[i] === '--all') out.all = true;
    else if (argv[i] === '--strict') out.strict = true;
    else if (argv[i] === '--evidence') out.evidence = path.resolve(String(argv[++i] || ''));
    else if (argv[i] === '--message-file') out.messageFile = path.resolve(String(argv[++i] || ''));
    else throw new Error('Unknown argument: ' + argv[i]);
  }
  if (out.mode === 'controls' && !out.all && !(out.skins && out.skins.length)) throw new Error('controls needs --skins a,b or --all');
  if (!['check', 'update', 'hook', 'controls'].includes(out.mode)) throw new Error('Usage: visual-gate.cjs check|update|hook [--skins a,b] [--all] [--evidence DIR] [--message-file F]');
  if (out.mode === 'update' && !out.all && !(out.skins && out.skins.length)) {
    // Writing every baseline must be a deliberate act, never a default.
    throw new Error('update needs --skins a,b or --all');
  }
  return out;
}

function generateFixtures(settingsFile) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'snapsmack-visual-gate-'));
  const argv = [path.join(ROOT, 'tools', '_build', 'render-geometry-fixtures.php'), dir];
  if (settingsFile) argv.push(settingsFile);
  const scripted = masonryScriptSkins();
  if (scripted.length) argv.push('--engine-scripts=' + scripted.join(','));
  const php = spawnSync('php', argv, {
    cwd: ROOT, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024,
  });
  if (php.status !== 0) throw new Error('fixture generation failed: ' + (php.stderr || php.stdout || '').slice(0, 2000));
  const index = JSON.parse(fs.readFileSync(path.join(dir, 'index.json'), 'utf8'));
  if (!Array.isArray(index.pages) || index.pages.length === 0) throw new Error('fixture index lists no pages');
  return { dir, pages: index.pages, notCovered: Array.isArray(index.not_covered) ? index.not_covered : [] };
}

// SCRIPT-PACKED MASONRY WALLS the gate may draw with their real scripts:
// only skins whose fixture wall matched the live wall and rendered the same
// twice (Codex 16692/16695, PM 16694). Guarded like the references. Absent
// = none, so every script-packed wall stays "not covered".
const MASONRY_SCRIPTS_FILE = path.join(__dirname, 'visual-gate-masonry.json');
function masonryScriptSkins() {
  if (!fs.existsSync(MASONRY_SCRIPTS_FILE)) return [];
  const list = JSON.parse(fs.readFileSync(MASONRY_SCRIPTS_FILE, 'utf8')).engine_scripts;
  if (!Array.isArray(list) || list.some((s) => typeof s !== 'string' || !/^[a-z0-9-]+$/.test(s))) {
    throw new Error('tools/_build/visual-gate-masonry.json: "engine_scripts" must be a list of skin slugs');
  }
  return list;
}

function baselineFile(skin, kind, width) {
  return path.join(BASELINES, skin, `${kind}-${width}.png`);
}

function listBaselinePngs(skin) {
  const dirs = skin ? [skin] : (fs.existsSync(BASELINES) ? fs.readdirSync(BASELINES).filter((d) => fs.statSync(path.join(BASELINES, d)).isDirectory()) : []);
  const out = [];
  for (const d of dirs) {
    const dir = path.join(BASELINES, d);
    if (!fs.existsSync(dir)) continue;
    for (const f of fs.readdirSync(dir)) if (f.endsWith('.png')) out.push(path.join(dir, f));
  }
  return out;
}

function sameEnvironment(a, b) {
  return ['chrome', 'os', 'platform', 'arch'].every((k) => String(a[k]) === String(b[k]));
}

// WHICH SKINS A COMMIT CAN CHANGE THE LOOK OF. A file under skins/<x>/ can
// change skin x; anything every skin is drawn from -- core, the shared CSS and
// JS, the fixture generator -- can change all of them (design 16565, item 6).
const SHARED = [/^core\//, /^assets\/css\//, /^assets\/js\//, /^tools\/_build\/render-geometry-fixtures\.php$/,
  /^tools\/_build\/fixture-head\.php$/, /^tools\/_build\/visual-gate-masonry\.json$/, /^tools\/_build\/visual-gate\.cjs$/, /^tools\/browser-tests\/skin-render-pixel-parity\.cjs$/];
function hookScope(staged) {
  // A staged reference image, environment or status is checked too (Muse
  // 16676 item 2): deleting a reference must not slip through with an empty
  // scope. The recorded environment belongs to every skin.
  if (staged.some((f) => SHARED.some((re) => re.test(f)) || f === 'tests/visual-baselines/environment.json')) return { all: true, skins: [] };
  const skins = [...new Set(staged.map((f) => (f.match(/^(?:skins|tests\/visual-baselines)\/([^/]+)\//) || [])[1]).filter(Boolean))];
  return { all: false, skins };
}

// What the hook would render from. The renders read the working tree, so a
// commit is refused while any of these has changes that are not staged
// (Muse 16676 item 5): otherwise a tree nobody rendered could be committed.
const RENDERED = [/^skins\//, /^tests\/visual-baselines\//, ...SHARED];
function unstagedRenderedPaths(changed) {
  return changed.filter((f) => RENDERED.some((re) => re.test(f)));
}

// A baseline may change only with the room order that authorised the new
// look AND Muse's review of it in the same message (Muse requirement a, PM
// 16580). The hook cannot check offline who wrote those room messages; Muse
// confirms that at review.
const ORDER = /^\s*Visual-change:\s*room\s+\d+\b/im;
const REVIEW = /^\s*Visual-review:\s*Muse\s+\d+\b/im;
// Guarded the same way: every reference image, the recorded environment, each
// skin's status, and the control exemptions (Muse 16676 item 1) -- an
// exemption is where a dead control would hide.
const GUARDED = [/^tests\/visual-baselines\//, /^tools\/_build\/visual-gate-controls\.json$/, /^tools\/_build\/visual-gate-masonry\.json$/];
function baselineTrailerProblems(staged, message) {
  if (!staged.some((f) => GUARDED.some((re) => re.test(f)))) return [];
  const out = [];
  if (!ORDER.test(message)) out.push('a baseline changed without a "Visual-change: room <n>" trailer naming the order for the new look');
  if (!REVIEW.test(message)) out.push('a baseline changed without a "Visual-review: Muse <n>" trailer naming Muse\'s review');
  return out;
}

// TWO STATES OF EVERY CONTROL (Muse 16579: from day one). A control the
// owner can move that changes nothing on any page is the fault Sean kept
// finding by hand ("AN ENTIRE LIST OF CHOICES ... THAT DO NOT WORK").
// For each manifest option this picks a second value, draws the skin with it
// saved, and asks whether any page differs from the skin drawn with nothing
// saved. Types it cannot pick a value for are reported NOT CHECKED, never
// passed.
function alternativeValue(o) {
  const d = String(o.default ?? '');
  if (o.type === 'select') {
    if (!o.options || typeof o.options !== 'object') return null; // e.g. font lists filled at runtime
    const alt = Object.keys(o.options).find((v) => v !== d);
    return alt === undefined ? null : alt;
  }
  if (o.type === 'color') return d.toLowerCase() === '#ff00ff' ? '#00ff00' : '#ff00ff';
  if (o.type === 'range' || o.type === 'range_numeric') {
    const mx = Number(o.max), mn = Number(o.min);
    if (!Number.isFinite(mx) || !Number.isFinite(mn)) return null;
    return String(Number(d) === mx ? mn : mx);
  }
  return null;
}

// A range is tried at BOTH ends: a photo max width of 2560 changes nothing in
// a 1440 window, and its minimum does. Every other type has one second value.
function alternativeValues(o) {
  const first = alternativeValue(o);
  if (first === null) return [];
  if (o.type !== 'range' && o.type !== 'range_numeric') return [first];
  const other = String(Number(first) === Number(o.max) ? o.min : o.max);
  return other !== String(o.default ?? '') && other !== first ? [first, other] : [first];
}

// tools/_build/visual-gate-controls.json, per skin, per control:
//   {"with": {"chap_line_count": "3"}}  -- only shows when another control is
//       set; both states are drawn with that one saved too.
//   {"exempt": "reason"}                -- cannot show on a fixture page; the
//       reason is printed on every run.
function controlContext(skin) {
  const file = path.join(__dirname, 'visual-gate-controls.json');
  const all = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : {};
  return all[skin] || {};
}
function saved(skin, values) {
  const out = {};
  for (const [k, v] of Object.entries(values)) { out[`${skin}__${k}`] = String(v); out[k] = String(v); }
  return out;
}

function controlVariants(skin, manifest, context = {}) {
  const variants = [{ id: `${skin}--base`, skin, settings: {} }];
  const notChecked = [];
  for (const [key, o] of Object.entries(manifest.options || {})) {
    if (!o || typeof o !== 'object') continue;
    // A font choice cannot show offline: the renderer refuses the network, so
    // every web font falls back to the same face and both states look alike.
    // Reported as NOT CHECKED rather than as a dead control.
    if (/_font$/.test(key) || /font-family/.test(String(o.property || ''))) {
      notChecked.push({ key, type: o.type || '', reason: 'font files are not loadable offline' }); continue;
    }
    const alts = alternativeValues(o);
    if (alts.length === 0 || !/^[a-z0-9_]+$/i.test(key)) { notChecked.push({ key, type: o.type || '', reason: 'no second value to try' }); continue; }
    // Stored as the CMS stores a skin option (skin__key) and, for the few
    // keys Global Vibe owns, bare as well; snapsmack_apply_skin_settings
    // folds the scoped copy onto the bare key either way.
    const ctx = context[key] || {};
    const withSaved = ctx.with && typeof ctx.with === 'object' ? ctx.with : null;
    const baseId = withSaved ? `${skin}--ctx--${key}` : `${skin}--base`;
    if (withSaved) variants.push({ id: baseId, skin, settings: saved(skin, withSaved) });
    alts.forEach((alt, i) => variants.push({ id: `${skin}--opt--${key}` + (i ? `--${i}` : ''), skin, key, value: alt, baseId,
      settings: saved(skin, { ...(withSaved || {}), [key]: alt }) }));
  }
  return { variants, notChecked };
}

async function controls(args) {
  const { render, widthsFor } = require(RENDERER);
  const { chromium } = require(path.join(ROOT, 'tools', 'browser-tests', 'runtime.cjs'));
  const skins = args.all
    ? fs.readdirSync(path.join(ROOT, 'skins')).filter((s) => fs.existsSync(path.join(ROOT, 'skins', s, 'manifest.json')))
    : args.skins;
  const report = {}; let dead = 0;
  const browser = await chromium.launch({ headless: true });
  try {
    for (const skin of skins) {
      const manifest = JSON.parse(fs.readFileSync(path.join(ROOT, 'skins', skin, 'manifest.json'), 'utf8'));
      const context = controlContext(skin);
      const { variants, notChecked } = controlVariants(skin, manifest, context);
      const settingsFile = path.join(os.tmpdir(), `snapsmack-controls-${process.pid}-${skin}.json`);
      fs.writeFileSync(settingsFile, JSON.stringify({ variants }));
      let fixtures;
      try { fixtures = generateFixtures(settingsFile); } finally { fs.rmSync(settingsFile, { force: true }); }
      try {
        const widths = widthsFor(skin);
        const vp = widths[Math.min(1, widths.length - 1)]; // 1440 on desktop skins
        const byVariant = {};
        for (const p of fixtures.pages) (byVariant[p.variant] ||= []).push(p);
        const errors = [];
        const shots = async (id) => {
          const out = {};
          for (const p of byVariant[id] || []) {
            try {
              const r = await render(browser, path.join(fixtures.dir, p.file), vp, { fixtureRoot: fixtures.dir });
              if (r.brokenImages && r.brokenImages.length) errors.push(`${p.file}: broken image(s) ${r.brokenImages.join(', ')}`);
              out[p.kind] = r.png;
            } catch (e) {
              errors.push(`${p.file}: ${e && e.message ? e.message : e}`);
            }
          }
          return out;
        };
        const bases = { [`${skin}--base`]: await shots(`${skin}--base`) };
        if (Object.keys(bases[`${skin}--base`]).length === 0) throw new Error(`${skin}: no base pages drawn`);
        const rows = { changed: [], no_change: [], exempt: [], not_checked: notChecked, errors };
        // A control passes if ANY of its tried values changes ANY page.
        const byKey = new Map();
        for (const v of variants) {
          if (!v.key) continue;
          bases[v.baseId] ||= await shots(v.baseId);
          const base = bases[v.baseId]; const s = await shots(v.id);
          const changedOn = Object.keys(base).filter((k) => !s[k] || !s[k].equals(base[k]));
          const prev = byKey.get(v.key) || { key: v.key, tried: [], pages: [] };
          prev.tried.push(v.value); prev.pages = [...new Set([...prev.pages, ...changedOn])];
          byKey.set(v.key, prev);
        }
        for (const row of byKey.values()) {
          const ctx = context[row.key] || {};
          if (ctx.with) row.with = ctx.with;
          if (row.pages.length) rows.changed.push(row);
          else if (ctx.exempt) rows.exempt.push({ ...row, reason: ctx.exempt });
          else { rows.no_change.push(row); dead++; }
        }
        if (errors.length) dead += errors.length;
        report[skin] = { width: vp.width, pages: Object.keys(bases[`${skin}--base`]), ...rows };
        console.log(`${skin} @${vp.width}: ${rows.changed.length} change the page, ${rows.no_change.length} change nothing, `
          + `${rows.exempt.length} exempt, ${rows.not_checked.length} not checked`);
        for (const r of rows.no_change) console.log(`    NO CHANGE  ${r.key} tried ${r.tried.join(', ')}` + (r.with ? ` with ${JSON.stringify(r.with)}` : ''));
        for (const r of rows.exempt) console.log(`    EXEMPT     ${r.key}: ${r.reason}`);
        for (const e of errors) console.log(`    ERROR      ${e}`);
      } finally {
        fs.rmSync(fixtures.dir, { recursive: true, force: true });
      }
    }
  } finally {
    await browser.close();
  }
  if (args.evidence) {
    fs.mkdirSync(args.evidence, { recursive: true });
    fs.writeFileSync(path.join(args.evidence, 'controls-report.json'), JSON.stringify(report, null, 2) + '\n');
  }
  const notChecked = Object.values(report).reduce((n, r) => n + r.not_checked.length, 0);
  console.log(`controls: ${notChecked} control(s) NOT CHECKED. An exit code of 0 means no dead control was FOUND, not that every control works`
    + (args.strict ? '; --strict fails on any not checked.' : '.'));
  if (args.strict && notChecked && !dead) fail(`${notChecked} control(s) not checked (--strict)`);
  if (dead) fail(`${dead} control(s) change nothing on any fixture page, or a page failed to draw (context or exemption, with a reason, in tools/_build/visual-gate-controls.json)`);
}

async function main() {
  const args = parseArgs(process.argv.slice(2));
  if (args.mode === 'controls') return controls(args);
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
      // But reference images without their environment is a disarmed gate,
      // not an unarmed one: fail (Muse 16676 item 2).
      if (listBaselinePngs().length) return fail('reference images exist but tests/visual-baselines/environment.json does not; the gate cannot be disarmed by removing it');
      console.log('[visual-gate] no baselines recorded yet (tests/visual-baselines/); the visual gate is not armed.');
      return;
    }
    const lines = (a) => spawnSync('git', a, { cwd: ROOT, encoding: 'utf8' }).stdout.split(/\r?\n/).map((x) => x.trim()).filter(Boolean);
    const dirty = unstagedRenderedPaths([...lines(['diff', '--name-only']), ...lines(['ls-files', '--others', '--exclude-standard'])]);
    if (dirty.length) {
      return fail('these files are changed or new but not staged, and the check renders what is on disk, not what is being committed:\n  '
        + dirty.slice(0, 20).join('\n  ') + '\nStage them or set them aside, then commit again.');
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
    if (args.mode === 'update' && !args.all && fs.existsSync(envFile)
        && !sameEnvironment(JSON.parse(fs.readFileSync(envFile, 'utf8')), env)) {
      // Other skins' references were recorded on another browser/OS; a
      // partial update cannot re-label them (Muse 16676 item 3).
      return fail('this browser/OS differs from the recorded one; only update --all may change the recorded environment');
    }
    if (args.mode === 'check') {
      if (!fs.existsSync(envFile)) return fail(`no recorded environment (${path.relative(ROOT, envFile)}); baselines were never written`);
      const recorded = JSON.parse(fs.readFileSync(envFile, 'utf8'));
      if (!sameEnvironment(recorded, env)) {
        return fail('this browser/OS is not the one the baselines were recorded on, so pixels cannot be compared.\n'
          + '  recorded: ' + JSON.stringify(recorded) + '\n  this run: ' + JSON.stringify(env));
      }
    }
    let checked = 0; const problems = []; const toWrite = new Map(); const expected = new Set();
    for (const page of pages) {
      for (const vp of widthsFor(page.skin)) {
        const label = `${page.skin}/${page.kind}@${vp.width}`;
        expected.add(path.resolve(baselineFile(page.skin, page.kind, vp.width)));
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
        expected.add(path.resolve(file));
        checked++;
        if (args.mode === 'update') { toWrite.set(file, shot.png); continue; }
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
    // ORPHANS (Muse 16676 item 4): a reference with no page any more is never
    // compared, so it is a failure, not clutter. On update they are removed.
    const scopeSkins = args.all || !args.skins
      ? (fs.existsSync(BASELINES) ? fs.readdirSync(BASELINES).filter((d) => fs.statSync(path.join(BASELINES, d)).isDirectory()) : [])
      : args.skins;
    const orphans = scopeSkins.flatMap((skin) => listBaselinePngs(skin)).filter((f) => !expected.has(path.resolve(f)));
    if (args.mode === 'check') for (const o of orphans) problems.push(`${path.relative(ROOT, o)}: reference with no fixture page`);
    for (const n of fixtures.notCovered.filter((n) => args.all || !args.skins || args.skins.includes(n.skin))) {
      console.log(`  NOT COVERED ${n.skin}/${n.kind}: ${n.reason}`);
    }
    if (args.mode === 'update') {
      // NOTHING IS WRITTEN UNLESS THE WHOLE RUN WAS CLEAN (Muse 16676 item 3).
      if (problems.length) {
        for (const p of problems) console.error('  - ' + p);
        return fail(`${problems.length} page render(s) failed; no reference, environment or status was written`);
      }
      for (const [file, png] of toWrite) { fs.mkdirSync(path.dirname(file), { recursive: true }); fs.writeFileSync(file, png); }
      for (const o of orphans) fs.rmSync(o, { force: true });
      fs.mkdirSync(BASELINES, { recursive: true });
      fs.writeFileSync(envFile, JSON.stringify(env, null, 2) + '\n');
      const skins = [...new Set(pages.map((p) => p.skin))];
      for (const skin of skins) {
        // New pixels never inherit an approval: every rewrite resets the skin
        // to accepted-as-is. Only Sean's own look, recorded by hand with its
        // evidence after this, may say "sean-approved" (Muse 16676 item 3).
        fs.writeFileSync(path.join(BASELINES, skin, 'status.json'),
          JSON.stringify({ status: 'accepted-as-is', note: 'rendered from this tree; not Sean-approved' }, null, 2) + '\n');
      }
      console.log(`Visual gate: wrote ${toWrite.size} baselines for ${skins.length} skin(s)` + (orphans.length ? `, removed ${orphans.length} orphan(s)` : '') + '.');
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
module.exports = { hookScope, baselineTrailerProblems, unstagedRenderedPaths, alternativeValue, alternativeValues, controlVariants };

// ===== SNAPSMACK EOF =====
