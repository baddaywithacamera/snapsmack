// SNAPSMACK_EOF_HEADER
// SS-1495: on every skin that declares caption controls, the CSS those
// controls compile AT THEIR DEFAULTS leaves a rendered caption exactly as it
// was. Measured, not read: the PHP test compares defaults with a stylesheet's
// figcaption rule, and STANLEY and WRITING WITH IMPACT have no such rule --
// their captions simply follow the post text. The only way to know a default
// changes nothing there is to lay the page out and look.
//
// For each skin: the REAL fixture renderer writes its page with its real
// stylesheets; a captioned photograph (the editor's own figure markup,
// assets/js/smack-longform-image-blocks.js) is put in the post body; the
// caption's computed style is read at 1920, 1440 and 1024; then the REAL
// compiler's output at the defaults is added the way the runtime adds it, and
// the caption is read again. The two must be identical.
//
// Moved controls must change something, or this would pass with a compiler
// that emits nothing. A caption font, where a skin declares one, is chosen
// and must reach the computed font-family.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const out = fs.mkdtempSync(path.join(os.tmpdir(), 'ss1495-captions-'));
execFileSync('php', [path.join(root, 'tools/_build/render-geometry-fixtures.php'), out], { cwd: root, stdio: 'ignore' });

// Every skin declaring caption controls, with its compiled CSS at the
// defaults and with every control moved.
const compiled = JSON.parse(execFileSync('php', ['-r', `
  define('BASE_URL', '/');
  require 'core/font-stack.php'; require 'core/skin-settings.php'; require 'core/skin-presentation.php';
  $out = [];
  foreach (glob('skins/*/manifest.json') as $p) {
    $m = json_decode(file_get_contents($p), true);
    $o = $m['options'] ?? [];
    if (!isset($o['caption_color'])) continue;
    $slug = basename(dirname($p));
    $keys = array_values(array_filter(array_keys($o), fn($k) => str_starts_with($k, 'caption_')));
    $defaults = [];
    foreach ($keys as $k) $defaults[$k] = (string)($o[$k]['default'] ?? '');
    $moved = ['caption_color' => '#cc0000', 'caption_size' => '21', 'caption_style' =>
              ($defaults['caption_style'] === 'italic' ? 'normal' : 'italic'),
              'caption_gap' => '31', 'caption_align' => 'right'];
    if (isset($o['caption_font_family'])) $moved['caption_font_family'] = 'Lexend';
    $out[$slug] = ['keys' => $keys, 'defaults' => $defaults,
                   'atDefault' => snapsmack_declared_skin_style($slug, $defaults),
                   'moved' => snapsmack_declared_skin_style($slug, $moved)];
  }
  echo json_encode($out);
`], { cwd: root, encoding: 'utf8' }));

const FIGURE = '<figure class="snap-image-figure"><img src="cap.svg" width="800" height="533" alt="">'
  + '<figcaption>A caption under the photograph.</figcaption></figure>';
const ANCHOR = '<p>First paragraph of the page body';

let checks = 0;
const failures = [];
// Every failure is reported, not just the first: one skin's fault must not
// hide whether the next skin is right.
const ok = (cond, what) => { checks++; console.log((cond ? '  PASS  ' : '  FAIL  ') + what); if (!cond) failures.push(what); };

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const slugs = Object.keys(compiled);
    ok(slugs.length >= 4, `skins declaring caption controls: ${slugs.join(', ')}`);
    for (const slug of slugs) {
      const file = path.join(out, `${slug}--page.html`);
      const html = fs.readFileSync(file, 'utf8');
      ok(html.includes(ANCHOR), `${slug}: the page fixture prints the post body`);
      const withFigure = html.replace(ANCHOR, FIGURE + ANCHOR);
      const read = async (width, style) => {
        const target = path.join(out, `${slug}--caption.html`);
        fs.writeFileSync(target, style ? withFigure.replace('</head>', style + '</head>') : withFigure);
        const p = await browser.newPage({ viewport: { width, height: 1000 } });
        await p.goto(require('node:url').pathToFileURL(target).href);
        const s = await p.$eval('figcaption', e => {
          const c = getComputedStyle(e);
          return { color: c.color, fontSize: c.fontSize, fontStyle: c.fontStyle, paddingTop: c.paddingTop,
                   textAlign: c.textAlign, fontFamily: c.fontFamily, lineHeight: c.lineHeight };
        });
        await p.close();
        return s;
      };
      const c = compiled[slug];
      for (const width of [1920, 1440, 1024]) {
        const before = await read(width, '');
        const after = await read(width, c.atDefault);
        ok(JSON.stringify(before) === JSON.stringify(after),
          `${slug} @${width}: at the defaults the caption is unchanged (${before.fontSize}, ${before.fontStyle}, gap ${before.paddingTop}, ${before.color}, ${before.textAlign})`);
      }
      const before = await read(1440, '');
      const moved = await read(1440, c.moved);
      ok(moved.color === 'rgb(204, 0, 0)', `${slug}: Caption Colour, moved, reaches the caption (${moved.color})`);
      ok(moved.fontSize === '21px', `${slug}: Caption Size, moved, reaches the caption (${moved.fontSize})`);
      ok(moved.fontStyle !== before.fontStyle, `${slug}: Caption Style, moved, reaches the caption (${before.fontStyle} -> ${moved.fontStyle})`);
      ok(moved.paddingTop === '31px', `${slug}: Space Above Caption, moved, reaches the caption (${moved.paddingTop})`);
      ok(moved.textAlign === 'right', `${slug}: Caption Alignment, moved, reaches the caption (${moved.textAlign})`);
      if (c.keys.includes('caption_font_family')) {
        ok(c.defaults.caption_font_family === '', `${slug}: the caption font defaults to the post text`);
        ok(/^"?Lexend"?/.test(moved.fontFamily) && before.fontFamily !== moved.fontFamily,
          `${slug}: a chosen caption font reaches the caption (${moved.fontFamily})`);
      }
    }
  } finally {
    await browser.close();
    fs.rmSync(out, { recursive: true, force: true });
  }
  if (failures.length) {
    console.error(`SS-1495 FAILED -- ${failures.length} check(s):\n  - ` + failures.join('\n  - '));
    process.exitCode = 1;
    return;
  }
  console.log(`SS-1495: caption defaults change nothing, moved controls change the caption (${checks} checks)`);
})().catch(e => { console.error(e); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
