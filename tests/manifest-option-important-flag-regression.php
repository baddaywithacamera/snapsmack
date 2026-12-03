<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * A manifest option may declare "important": true, and its saved value then
 * beats a stylesheet default set with !important (SS-1761, PM 11798).
 *
 * WHY. TILEZ sets .post-inner width with !important (0.2.82). 0.2.86 moved
 * Post Content Width to a CSS variable that a 1013D core emitted even at the
 * untouched 800 default, squeezing every TILEZ post on that core. TILEZ 0.2.88
 * goes back to plain `width` -- safe on 1013D, where the plain declaration
 * loses to the stylesheet -- and declares "important" so a DELIBERATE saved
 * width wins on a current core. The decision lives in the manifest; core
 * names no skin (the agreed-rules gate refused the TILEZ-named alternative).
 *
 * Runs the real snapsmack_declared_skin_style() against a temporary fixture
 * skin, which is removed afterwards and its removal checked.
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/skin-presentation.php';

$fail = 0;
function imp_test(bool $ok, string $message): void {
    global $fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $message . "\n";
    if (!$ok) $fail++;
}

$slug = 'zz-important-fixture-' . getmypid();
$dir = $root . '/skins/' . $slug;
$cleanup = static function () use ($dir): void {
    if (is_file($dir . '/manifest.json')) @unlink($dir . '/manifest.json');
    if (is_dir($dir)) @rmdir($dir);
};
register_shutdown_function($cleanup);
@mkdir($dir, 0777, true);
file_put_contents($dir . '/manifest.json', json_encode([
    'schema_version' => 2, 'name' => 'FIXTURE', 'version' => '0.0.1',
    'options' => [
        // The TILEZ 0.2.88 shape.
        'post_content_width' => ['type' => 'range', 'default' => '800', 'min' => '480', 'max' => '1100',
            'selector' => '.post-inner', 'property' => 'width', 'unit' => 'px',
            'omit_if_default' => true, 'important' => true],
        // The same option without the flag: unchanged behaviour.
        'plain_width' => ['type' => 'range', 'default' => '800', 'selector' => '.plain', 'property' => 'width', 'unit' => 'px'],
        // Truthy but not true is not a declaration.
        'stringy' => ['type' => 'range', 'default' => '1', 'selector' => '.s', 'property' => 'width', 'unit' => 'px', 'important' => 'yes'],
    ],
]));

$css = snapsmack_declared_skin_style($slug, ['post_content_width' => '920', 'plain_width' => '920', 'stringy' => '5']);
imp_test(str_contains($css, '.post-inner{width:920px !important;}'),
    'a saved width on an "important" option is emitted with !important, so it beats the stylesheet default');
imp_test(str_contains($css, '.plain{width:920px;}'), 'an option without the flag is emitted exactly as before');
imp_test(str_contains($css, '.s{width:5px;}') && !str_contains($css, '.s{width:5px !important'),
    'only a boolean true declares it: "yes" does not');

$css = snapsmack_declared_skin_style($slug, ['post_content_width' => '800', 'plain_width' => '800']);
imp_test(!str_contains($css, '.post-inner{'),
    'the untouched default (800) emits nothing, so the stylesheet default shows');

$css = snapsmack_declared_skin_style($slug, ['post_content_width' => '800.0']);
imp_test(!str_contains($css, '.post-inner{'), 'an old fractional save of the default emits nothing either');

// Core must stay skin-neutral: this file is part of what the gate counts.
$presentation = (string)file_get_contents($root . '/core/skin-presentation.php');
$code = '';
foreach (token_get_all($presentation) as $tok) {
    if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
    $code .= is_array($tok) ? $tok[1] : $tok;
}
imp_test(!str_contains($code, "'til" . "ez'"), 'core/skin-presentation.php names no TILEZ slug in code');

$cleanup();
imp_test(!is_dir($dir), 'the temporary fixture skin was removed from the tree');

echo "\n";
if ($fail) { echo "FAILED ($fail)\n"; exit(1); }
echo "ALL PASS\n";

// NOT CHECKED here: the TILEZ 0.2.88 manifest declaring the flag and its
// max-width gutter -- that is the skin half (Codex) and its rendered matrix.

// ===== SNAPSMACK EOF =====
