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
 * Sean, 12 Dec, after 0.2.39 went live: "borders are set to 1px white."
 * 0.2.39 gave CHAPLIN its own border width and colour, and his site-wide
 * THUMBNAIL FRAME (1px white) stopped reaching the page: the new options
 * showed the skin default. The options now declare that they take over that
 * setting ("inherit"), and an unsaved option carries the owner's old choice.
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
/** Run one site's settings through the real chain; return the CSS and the packer inputs. */
function cof_render(array $settings): array {
    snapsmack_apply_skin_settings($settings, 'chaplin');
    $p = snapsmack_skin_presentation($settings, 'chaplin');
    $css = snapsmack_declared_skin_style('chaplin', $p['options']);
    preg_match('/--masonry-border-width:\s*([^;}]+)/', $css, $w);
    preg_match('/--masonry-border-color:\s*([^;}]+)/', $css, $c);
    return ['width' => trim($w[1] ?? ''), 'color' => strtolower(trim($c[1] ?? '')),
            'row' => $p['chaplin']['justified_row_height'] ?? null, 'gap' => $p['chaplin']['masonry_gap'] ?? null];
}

echo "SEAN'S SAVED FRAME CARRIES OVER\n";
$sean = cof_render(['archive_thumb_frame' => 'out_1px_white', 'justified_row_height' => '220']);
cof($sean['width'] === '1px' && $sean['color'] === '#ffffff', "1px white saved -> border {$sean['width']} {$sean['color']}");
$inner = cof_render(['archive_thumb_frame' => 'in_1px_white']);
cof($inner['width'] === '1px' && $inner['color'] === '#ffffff', 'the inside preset of the same frame carries over the same');
$double = cof_render(['archive_thumb_frame' => 'dbl_white']);
cof($double['width'] === '3px' && $double['color'] === '#d4d4d4', 'a double white frame carries its 3px #d4d4d4');

echo "\nA SITE THAT NEVER SAVED A FRAME KEEPS THE DEFAULT\n";
$fresh = cof_render([]);
cof($fresh['width'] === '3px' && $fresh['color'] === '#666666', 'no saved frame -> 3px #666666 (the 0.2.38 frame)');
$none = cof_render(['archive_thumb_frame' => 'none']);
cof($none['width'] === '3px' && $none['color'] === '#666666', '"No Border" saved -> the default, not a borderless page');
$junk = cof_render(['archive_thumb_frame' => '<script>']);
cof($junk['width'] === '3px' && $junk['color'] === '#666666', 'an unknown saved value is ignored');

echo "\nTHE OWNER'S NEW CHOICE WINS ONCE SAVED\n";
$saved = cof_render(['archive_thumb_frame' => 'out_1px_white', 'chaplin__masonry_border_width' => '5', 'chaplin__masonry_border_color' => '#333333']);
cof($saved['width'] === '5px' && $saved['color'] === '#333333', 'saved CHAPLIN border settings beat the old frame');

echo "\nJUSTIFIED ROW HEIGHT AND THE MASONRY GAP REACH THE PACKER\n";
cof($sean['row'] === 220, 'Sean\'s saved row height reaches CHAPLIN (' . var_export($sean['row'], true) . ')');
cof($fresh['row'] === 280, 'unsaved row height keeps 0.7.188D\'s 280');
$gap = cof_render(['chaplin__masonry_gap' => '12']);
cof($gap['gap'] === 12, 'the masonry gap setting reaches the packer (' . var_export($gap['gap'], true) . ')');
cof($fresh['gap'] === 4, 'unsaved masonry gap is 4');
$component = (string)@file_get_contents($root . '/core/chaplin-page-component.php');
cof(str_contains($component, "\$chapPresent['justified_row_height']") && str_contains($component, "\$chapPresent['masonry_gap']"),
    'the packer reads those two keys from skin_presentation.chaplin');

echo "\n  {$pass} passed, {$fail} failed\n";
echo $fail === 0 ? "CHAPLIN owner frame and row height carry over: PASS\n" : "CHAPLIN owner frame and row height carry over: FAIL ({$fail}).\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
