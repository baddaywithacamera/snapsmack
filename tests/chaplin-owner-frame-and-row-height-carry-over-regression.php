<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
/**
 * CHAPLIN 0.2.40: the owner's saved choices reach the archive.
 *
 * Sean, 12 Dec: "THERE IS AN ENTIRE LIST OF CHOICES IN THERE THAT DO NOT
 * WORK WHEN SELECTED." Archive Appearance's FRAME STYLE has drawn nothing on
 * CHAPLIN's thumbnails since 0.2.34, and 0.2.39 overrode it in masonry. Core
 * now draws the saved preset on CHAPLIN's own tiles at render time, from the
 * same preset table the admin uses (PM 16609: restore, don't hide).
 *
 * Also found on the live site the same morning: JUSTIFIED ROW HEIGHT was dead
 * on CHAPLIN since SS-1569 -- he saved 220 and the wall drew 280 -- because
 * the masonry packer read a key nothing ever set. 0.2.39's masonry gap read
 * the same empty place.
 *
 * EXECUTED through the functions the site uses (apply settings, presentation,
 * declared style), not read from the files. 0.2.39's checks read files and
 * passed while the manifest loader dropped two of its keys.
 */
$root = dirname(__DIR__);
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
foreach (['trusted-html', 'skin-render-helpers', 'skin-view-contract', 'skin-presentation', 'skin-settings', 'skin-manifest'] as $f) {
    require_once $root . '/core/' . $f . '.php';
}
$pass = 0; $fail = 0;
function cof(bool $ok, string $what): void {
    global $pass, $fail;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n";
    $ok ? $pass++ : $fail++;
}
/** Run one site's settings through the real chain; return the frame block and the packer inputs. */
function cof_render(array $settings): array {
    snapsmack_apply_skin_settings($settings, 'chaplin');
    $p = snapsmack_skin_presentation($settings, 'chaplin');
    $frame = preg_match('/id="snapsmack-chaplin-archive-frame">([^<]*)/', (string)($p['style'] ?? ''), $m) ? $m[1] : '';
    return ['frame' => $frame, 'row' => $p['chaplin']['justified_row_height'] ?? null, 'gap' => $p['chaplin']['masonry_gap'] ?? null];
}

echo "EVERY FRAME STYLE OPTION REACHES CHAPLIN'S THUMBNAILS AND MASONRY\n";
$presets = snapsmack_archive_thumb_frame_shadows();
cof(count($presets) === 13, count($presets) . ' presets in the one table Archive Appearance also uses');
$missing = [];
foreach ($presets as $key => $shadow) {
    if ($key === 'none') continue;
    $r = cof_render(['archive_thumb_frame' => $key]);
    $ok = str_contains($r['frame'], '#browse-grid .chap-archive-item .chap-thumb::after{')
        && str_contains($r['frame'], 'box-shadow:' . $shadow . ';')
        && str_contains($r['frame'], '#justified-grid .justified-row .justified-item::after{box-shadow:' . $shadow . ' !important;}')
        && str_contains($r['frame'], '.chap-thumb{border-width:0;box-shadow:none;}');
    if (!$ok) $missing[] = $key;
}
cof($missing === [], 'all 12 frames draw on T thumbnails and M images, replacing CHAPLIN\'s own frame' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''));
$sean = cof_render(['archive_thumb_frame' => 'out_1px_white', 'justified_row_height' => '220']);
cof(str_contains($sean['frame'], 'inset 0 0 0 1px #ffffff'), "Sean's saved \"1px Outside - White\" draws 1px white, with no re-save");
$fresh = cof_render([]);
cof($fresh['frame'] === '', 'never saved: no frame block, CHAPLIN\'s own frame stays');
cof(cof_render(['archive_thumb_frame' => 'none'])['frame'] === '', '"No Border": CHAPLIN\'s own frame stays');
cof(cof_render(['archive_thumb_frame' => '<script>'])['frame'] === '', 'an unknown saved value draws nothing');

echo "\nJUSTIFIED ROW HEIGHT AND THE MASONRY GAP REACH THE PACKER\n";
cof($sean['row'] === 220, 'Sean\'s saved row height reaches CHAPLIN (' . var_export($sean['row'], true) . ')');
cof($fresh['row'] === 280, 'unsaved row height keeps 0.7.188D\'s 280');
$gap = cof_render(['chaplin__masonry_gap' => '12']);
cof($gap['gap'] === 12, 'the masonry gap setting reaches the packer (' . var_export($gap['gap'], true) . ')');
cof($fresh['gap'] === 4, 'unsaved masonry gap is 4');
$component = (string)@file_get_contents($root . '/core/intertitle-page-component.php');
cof(str_contains($component, "\$chapPresent['justified_row_height']") && str_contains($component, "\$chapPresent['masonry_gap']"),
    'the packer reads those two keys from skin_presentation.chaplin');

// Muse 16647, the phantom save: Archive Appearance showed 220 on a CHAPLIN
// site that had never saved a row height while the wall drew 280, so saving
// the form for any other reason stored 220 and shrank the wall. Run the admin
// page's own line (the page needs a database, so the line is lifted out and
// executed, not matched) and check it shows what the wall draws.
$admin = (string)@file_get_contents($root . '/smack-appearance-archive.php');
cof((bool)preg_match('/^\$current_row_h\s*=\s*(.+);\s*$/m', $admin, $line), 'Archive Appearance sets $current_row_h on one line');
// The page loads the active skin's manifest into $manifest before this line
// (snapsmack_load_manifest), so the lifted line runs with the real one.
$adminShows = static function (array $settings, string $active_skin) use ($line): int {
    if (!function_exists('load_skin_manifest')) require_once dirname(__DIR__) . '/core/skin-manifest.php';
    $manifest = load_skin_manifest($active_skin);
    return eval('return ' . ($line[1] ?? '0') . ';');
};
cof($adminShows([], 'chaplin') === $fresh['row'],
    'unsaved, CHAPLIN: the slider shows what the wall draws (' . $adminShows([], 'chaplin') . ' vs ' . var_export($fresh['row'], true) . ')');
cof($adminShows(['justified_row_height' => '220'], 'chaplin') === $sean['row'], 'saved 220, CHAPLIN: slider and wall agree');
cof($adminShows([], 'true-grit') === 220, 'unsaved, any other skin: Archive Appearance\'s 220, unchanged');
echo "\n  {$pass} passed, {$fail} failed\n";
echo $fail === 0 ? "CHAPLIN owner frame and row height carry over: PASS\n" : "CHAPLIN owner frame and row height carry over: FAIL ({$fail}).\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
