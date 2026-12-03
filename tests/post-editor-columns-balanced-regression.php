<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1754. The long-form post editor's two metadata columns were badly
 * unbalanced: at 1920 the left column (categories, albums, tags) ended near
 * y1557 while the right ran to y3397, because the four portfolio visibility
 * switches and the canonical album/category pickers sat in the right column
 * (Codex, room 12052). Codex's 788bb0db moves that one shared component call
 * below Tags in the left column; rendered at 1920/1440/1024 the lower panel
 * then ends near y2824 (room 12053).
 *
 * This guards the placement in the source: the component is rendered once,
 * inside LEFT META after the tags field and before RIGHT META begins. NOT
 * CHECKED here: geometry, which is Codex's browser measurement.
 */

$src = (string)file_get_contents(dirname(__DIR__) . '/smack-post-long.php');
// Comments describe the move and must not satisfy the checks.
$code = preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $src);

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$call = 'snap_portfolio_controls_render(';
$left = strpos($src, '<!-- LEFT META');
$right = strpos($src, '<!-- RIGHT META');
$tags = strpos($src, 'name="tags"');
$at = strpos($src, $call);

$check('the portfolio controls are rendered exactly once', substr_count($code, $call) === 1);
$check('the column markers are still there', $left !== false && $right !== false && $left < $right);
$check('the controls sit in the LEFT column', $at !== false && $left !== false && $right !== false && $at > $left && $at < $right);
$check('below the Tags field', $at !== false && $tags !== false && $at > $tags);
$check('the shared component file is still the one loaded',
    str_contains($code, "require_once __DIR__ . '/core/portfolio-designation-controls.php'"));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
