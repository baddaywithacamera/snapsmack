<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
/**
 * Archive Appearance: a skin can hide a global control, and a skin slider can
 * show no number. CHAPLIN 0.2.39, PM 16571.
 *
 * Sean: "Any dead control left behind must be hidden, not shown." A skin
 * names the global controls it has no use for in its manifest "hide_controls"
 * (the existing mechanism, SNAPSMACK_MANIFEST_HIDEABLE_CONTROLS).
 * Only the controls Archive Appearance lists as hideable can be hidden, and a
 * hidden control is not posted -- so its stored value must be left alone. The
 * case that matters: THUMBNAIL FRAME's save path reads "not posted" as "No
 * Border" and rewrites the owner's custom CSS. Hidden, it must not run.
 *
 * Sean: "you just adjust the spacing from min to max without having to have a
 * pixel value." A skin slider with "readout": "none" prints LESS ... MORE and
 * no number, and no script that would write one in.
 *
 * Static assertions over the admin page; the page needs a database to run.
 * The rendered effect of CHAPLIN's use of both is in
 * opaudits/evidence/chaplin-0.2.39/.
 */
$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function ahq(bool $ok, string $what): void {
    global $pass, $fail;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n";
    $ok ? $pass++ : $fail++;
}

$src = (string)@file_get_contents($root . '/smack-appearance-archive.php');
ahq($src !== '', 'smack-appearance-archive.php is readable');

// The hide list is data, from the manifest, against a fixed list of controls.
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
require_once $root . '/core/skin-manifest.php';
ahq(in_array('thumb_size', SNAPSMACK_MANIFEST_HIDEABLE_CONTROLS, true) && in_array('archive_thumb_frame', SNAPSMACK_MANIFEST_HIDEABLE_CONTROLS, true),
    'THUMBNAIL SIZE and THUMBNAIL FRAME are on the one hideable list');
ahq(str_contains($src, 'manifest_hides($manifest, $hide)'), 'Archive Appearance asks manifest_hides(), the existing helper');
// Executed: a manifest naming them survives the loader with them intact.
$probe = ['schema_version' => 2, 'hide_controls' => ['thumb_size', 'archive_thumb_frame', 'not_a_control'],
          'options' => ['g' => ['type' => 'range', 'readout' => 'none', 'default' => '1', 'min' => '0', 'max' => '2']]];
$loadedProbe = function_exists('snapsmack_normalize_manifest_options')
    ? ['hide_controls' => array_values(array_intersect($probe['hide_controls'], SNAPSMACK_MANIFEST_HIDEABLE_CONTROLS)),
       'options' => snapsmack_normalize_manifest_options($probe['options'], 'probe-skin')]
    : [];
ahq(manifest_hides($loadedProbe, 'thumb_size') && manifest_hides($loadedProbe, 'archive_thumb_frame') && !manifest_hides($loadedProbe, 'not_a_control'),
    'a hide list survives normalising; an unknown name does not');
ahq(($loadedProbe['options']['g']['readout'] ?? '') === 'none', '"readout" survives the option normaliser');
ahq(!preg_match("/archive_hidden[^;]*'chaplin'/i", $src), 'no skin name decides it');

// Each hideable control is actually wrapped.
ahq((bool)preg_match("/if \\(isset\\(\\\$archive_hidden\\['thumb_size'\\]\\)\\):\\s*\\?>\\s*<\\?php elseif \\(!\\\$skin_has_own_thumb_size\\)/", $src),
    'THUMBNAIL SIZE is not drawn when hidden');
$frameBox = strpos($src, '<!-- ── ARCHIVE THUMB BORDERS');
$frameIf  = $frameBox === false ? false : strpos($src, "<?php if (!isset(\$archive_hidden['archive_thumb_frame'])): ?>", $frameBox);
// (the hidden-control map is built from manifest_hides() above)
ahq($frameIf !== false && $frameIf - $frameBox < 200, 'THUMBNAIL FRAME is not drawn when hidden');

// Hidden must not mean "No Border": the CSS rewrite is skipped.
$guard = strpos($src, "if (!isset(\$archive_hidden['archive_thumb_frame'])) {");
$upsert = strpos($src, "\$upsert_rule(\$blob, '/* arch_opt:grid_border */'");
$replace = strpos($src, "REPLACE INTO snap_settings (setting_key, setting_val) VALUES ('custom_css_public'");
ahq($guard !== false && $upsert !== false && $replace !== false && $guard < $upsert && $upsert < $replace,
    'a hidden THUMBNAIL FRAME never rewrites the saved frame CSS');

// The quiet slider: LESS ... MORE, no <output>, no oninput writing a number.
$q0 = strpos($src, "(\$o['readout'] ?? '') === 'none'");
$q1 = $q0 === false ? false : strpos($src, '<?php elseif', $q0);
$quiet = ($q0 !== false && $q1 !== false) ? substr($src, $q0, $q1 - $q0) : '';
ahq($quiet !== '', 'a readout:none branch exists for skin sliders');
ahq(str_contains($quiet, '>LESS<') && str_contains($quiet, '>MORE<'), 'it labels the ends LESS and MORE');
ahq(!str_contains($quiet, '<output') && !str_contains($quiet, 'oninput') && !str_contains($quiet, "['unit']"),
    'it prints no number and no unit, and nothing writes one in');

// CHAPLIN is the first user of both.
$mf = json_decode((string)@file_get_contents($root . '/skins/chaplin/manifest.json'), true);
ahq(($mf['options']['archive_gap']['readout'] ?? '') === 'none' && ($mf['options']['masonry_gap']['readout'] ?? '') === 'none',
    'CHAPLIN\'s two spacing sliders show no number');

echo "\n  {$pass} passed, {$fail} failed\n";
echo $fail === 0 ? "Archive hides and quiet sliders: PASS\n" : "Archive hides and quiet sliders: FAIL ({$fail}).\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
