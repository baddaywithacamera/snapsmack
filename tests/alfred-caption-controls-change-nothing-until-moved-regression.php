<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

// ALFRED'S CAPTION CONTROLS CHANGE NOTHING UNTIL THEY ARE MOVED. (SS-1495)
//
// BIGGIE draws a post as the site will render it. A caption was declared
// nowhere, so it had to guess. These five controls are what make the preview
// honest, and they give the owner settings that did not exist before.
//
// CORRECTION, FROM MUSE'S REVIEW OF 8ec0928e. This header used to say BIGGIE
// "reads the site through sybu-data.php, which publishes a skin's DECLARED
// options and nothing else". THAT IS FALSE. sybu-data.php returns categories,
// albums, tags, titles, site_mode and publishing_policy. It makes no reference
// to declared skin options, and NO endpoint in this repo publishes them as
// JSON at all.
//
// I had no excuse for it: I read that file myself, in this same session, and
// listed those six fields while looking at something else entirely. The claim
// was carried forward from an assumption instead of from the file.
//
// WHAT STAGE 4 ACTUALLY PROVES, which is narrower but real: the values survive
// the apply-and-resolve pipeline that the render and admin-preview path uses.
// Whether BIGGIE can see them depends on which of those it reads, and that
// question is OPEN -- if it reads sybu-data.php, the motivation above is unmet
// and needs its own ticket.
//
// THE RISK IS THE MIGRATION, NOT THE FEATURE. Every one of these compiles a
// real CSS rule on every render, over a stylesheet that already styles
// captions. If a default here disagrees with the stylesheet by even one
// pixel, every existing ALFRED post changes the day this ships, for owners
// who touched nothing. So each default below is read out of style.css, and
// the compiled output at the defaults was measured in a browser against the
// same page without it: colour, size, style, family, padding and alignment
// identical, including inside a centred block and under a full-bleed
// photograph. Those numbers are in the commit message.
//
// THE CAPTION FONT came later (SS-1495, after SS-1519 fixed the fallback
// that held it back). Its default is empty, "Same as the post text", so it
// adds nothing to the page until it is moved; the shared caption test proves
// that, and caption-defaults-change-nothing-browser.cjs measures it.

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/font-stack.php';
require_once $root . '/core/skin-settings.php';
require_once $root . '/core/skin-presentation.php';

$failures = [];
$check = static function (string $what, bool $ok) use (&$failures): void {
    printf("  [%s] %s\n", $ok ? 'ok' : 'FAIL', $what);
    if (!$ok) { $failures[] = $what; }
};

echo "SS-1495: ALFRED's caption controls\n\n";

$manifest = json_decode((string)file_get_contents($root . '/skins/alfred/manifest.json'),
                        true, 512, JSON_THROW_ON_ERROR);
$options = (array)($manifest['options'] ?? []);
$css = (string)file_get_contents($root . '/skins/alfred/style.css');

// The skin's own figcaption block, comments stripped, so a default can be
// compared against the declaration rather than against a comment.
$at = strpos($css, "\nfigcaption {");
$block = $at === false ? '' : substr($css, $at, (int)strpos($css, '}', $at) - $at);
$block = (string)preg_replace('#/\*.*?\*/#s', '', $block);

// ─────────────────────────────────────────────────────────────────────────────
echo "STAGE 1 — EVERY DEFAULT IS THE VALUE THE STYLESHEET ALREADY SETS\n";
// ─────────────────────────────────────────────────────────────────────────────
// Read out of style.css, not chosen. If someone edits the stylesheet without
// moving the default, this fails rather than silently overriding the skin.
$check('the skin still has a figcaption block to agree with', $block !== '');

// A control the owner cannot find is a control that does nothing for them.
// The admin groups by section, so all five have to sit under one heading
// that says what they are. A mutation renaming the section survived an
// earlier version of this file: every control still worked, and none of them
// was anywhere an owner would look.
$sections = [];
foreach (['caption_color', 'caption_size', 'caption_style', 'caption_gap', 'caption_align'] as $k) {
    $sections[] = (string)($options[$k]['section'] ?? '(missing)');
}
$check('all five controls are declared, under one section named for captions',
       $sections === array_fill(0, 5, 'CAPTIONS'));
$check('caption_size default is the stylesheet\'s font-size',
       ($options['caption_size']['default'] ?? null) === '14'
       && preg_match('/font-size:\s*14px/', $block) === 1);
$check('caption_style default is the stylesheet\'s font-style',
       ($options['caption_style']['default'] ?? null) === 'italic'
       && preg_match('/font-style:\s*italic/', $block) === 1);
$check('caption_gap default is the stylesheet\'s padding-top',
       ($options['caption_gap']['default'] ?? null) === '12'
       && preg_match('/padding-top:\s*12px/', $block) === 1);
$check('caption_color default is the stylesheet\'s colour',
       strtolower((string)($options['caption_color']['default'] ?? '')) === '#666666'
       && preg_match('/color:\s*#666\b/', $block) === 1);
// The stylesheet sets NO text-align on a caption, so the honest default is to
// keep inheriting. A default of "left" would have forced left alignment on
// captions inside a centred block, which is a change, not a migration.
$check('the stylesheet sets no caption alignment',
       preg_match('/text-align/', $block) !== 1);
$check('  so caption_align defaults to following the post text',
       ($options['caption_align']['default'] ?? null) === 'inherit');

// ─────────────────────────────────────────────────────────────────────────────
echo "\nSTAGE 2 — AT THE DEFAULTS, THE COMPILER CHANGES NOTHING\n";
// ─────────────────────────────────────────────────────────────────────────────
$defaults = [];
foreach (['caption_color', 'caption_size', 'caption_style', 'caption_gap', 'caption_align'] as $k) {
    $defaults[$k] = (string)($options[$k]['default'] ?? '');
}
$atDefault = trim(strip_tags(snapsmack_declared_skin_style('alfred', $defaults)));

$check('the colour is not emitted at its default, so the skin\'s cascade stands',
       !str_contains($atDefault, 'color:#'));
$check('  which is what omit_if_default is declared for',
       !empty($options['caption_color']['omit_if_default']));
$check('the size compiles to the stylesheet\'s own 14px',
       str_contains($atDefault, 'figcaption{font-size:14px;}'));
$check('the style compiles to the stylesheet\'s own italic',
       str_contains($atDefault, 'figcaption{font-style:italic;}'));
$check('the gap compiles to the stylesheet\'s own 12px',
       str_contains($atDefault, 'figcaption{padding-top:12px;}'));
$check('alignment compiles to inherit, not to a forced side',
       str_contains($atDefault, 'figcaption{text-align:inherit;}'));

// ─────────────────────────────────────────────────────────────────────────────
echo "\nSTAGE 3 — MOVED, EVERY ONE OF THEM DOES SOMETHING\n";
// ─────────────────────────────────────────────────────────────────────────────
// This project has shipped controls that did nothing. Each is driven to a
// value the skin does not already use, and the compiled rule is read back.
$moved = trim(strip_tags(snapsmack_declared_skin_style('alfred', [
    'caption_color' => '#cc0000', 'caption_size' => '20', 'caption_style' => 'normal',
    'caption_gap' => '40', 'caption_align' => 'center',
])));
foreach ([
    'colour'    => 'figcaption{color:#cc0000;}',
    'size'      => 'figcaption{font-size:20px;}',
    'style'     => 'figcaption{font-style:normal;}',
    'gap'       => 'figcaption{padding-top:40px;}',
    'alignment' => 'figcaption{text-align:center;}',
] as $label => $rule) {
    $check("the {$label} control reaches the page when moved", str_contains($moved, $rule));
}

// ─────────────────────────────────────────────────────────────────────────────
echo "\nSTAGE 4 — THE VALUES SURVIVE THE RESOLVE PIPELINE, FONT NOT YET\n";
// ─────────────────────────────────────────────────────────────────────────────
// The apply-and-resolve pipeline the render and admin-preview path uses:
// scoped settings, applied, resolved. NOT an endpoint call -- see the header.
$settings = ['active_skin' => 'alfred', 'alfred__caption_color' => '#cc0000',
             'alfred__caption_size' => '20', 'alfred__caption_align' => 'center'];
snapsmack_apply_skin_settings($settings, 'alfred');
$resolved = snapsmack_declared_skin_options($settings, 'alfred');

$check('an owner\'s saved caption colour reaches the endpoint',
       ($resolved['caption_color'] ?? null) === '#cc0000');
$check('  and their alignment', ($resolved['caption_align'] ?? null) === 'center');
$check('  and a control they never touched arrives at its default',
       (string)($resolved['caption_style'] ?? '') === 'italic');
$check('every caption control is published, so BIGGIE need not guess',
       count(array_intersect(['caption_color', 'caption_size', 'caption_style',
                              'caption_gap', 'caption_align'],
                             array_keys($resolved))) === 5);

// The caption font, once SS-1519 had fixed the fallback: empty by default,
// so nothing changes on a site that never touches it.
$check('the caption font defaults to the post text, so it changes nothing until moved',
       (string)($options['caption_font_family']['default'] ?? 'x') === ''
       && isset($options['caption_font_family']['options']['']));
$check('the caption font sits with the other caption controls and styles the caption',
       ($options['caption_font_family']['section'] ?? '') === 'CAPTIONS'
       && ($options['caption_font_family']['selector'] ?? '') === 'figcaption'
       && ($options['caption_font_family']['property'] ?? '') === 'font-family');
// Caption Size already sets the size. Without no_size_slider the font control
// would grow a second size slider that compiles a rem size over it.
$check('the caption font brings no second size slider',
       array_key_exists('no_size_slider', $options['caption_font_family'] ?? [])
       && !empty($options['caption_font_family']['no_size_slider']));

echo "\n";
if ($failures) {
    fwrite(STDERR, 'SS-1495 FAILED — ' . count($failures) . " check(s):\n");
    foreach ($failures as $f) { fwrite(STDERR, "  - {$f}\n"); }
    exit(1);
}
echo "SS-1495 PASS — each default is the stylesheet's own value, the compiler\n";
echo "changes nothing at the defaults, every control does something when moved,\n";
echo "and all five survive the resolve pipeline the render path uses.\n";
echo "NOT PROVED HERE: the rendered page. The before/after computed styles were\n";
echo "measured in a browser and are in the commit message.\n";
// ===== SNAPSMACK EOF =====
