<?php
/**
 * SS-1974. The owner picks MAX RESOLUTION: 4K, and New Post still shrank a
 * 3840 pixel photograph to 2500. New Post, the Gram composer and the carousel
 * editor each had a copy of the size rule that never read that choice.
 *
 * EXECUTED: each page's own statements that set its size limit are cut from
 * the page and run against the owner's settings. A page that goes back to a
 * private copy of the rule fails here, however the copy is written.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$fails = [];
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails[] = $what;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};
require_once $root . '/core/image-limits.php';

$fields = ['max_width_landscape' => '2500', 'max_height_portrait' => '1850'];
$cases = [
    '4K sets 3840 both ways' => [['image_max_resolution' => '4k'] + $fields, [3840, 3840]],
    'Full HD sets 1920 both ways' => [['image_max_resolution' => 'fullhd'] + $fields, [1920, 1920]],
    'custom keeps the fields' => [['image_max_resolution' => 'custom', 'max_width_landscape' => '3000', 'max_height_portrait' => '2000'], [3000, 2000]],
    'a site that never chose keeps the fields' => [$fields, [2500, 1850]],
    'a site with no size settings keeps the old defaults' => [[], [2500, 1850]],
];

$pages = ['smack-post-solo.php', 'smack-post-gram.php', 'smack-edit-carousel.php', 'core/image-ingest.php'];
foreach ($pages as $page) {
    $source = (string)file_get_contents($root . '/' . $page);
    // Every statement on the page that assigns a limit, in page order.
    preg_match_all('/^[ \t]*(?:\$max_[wh]\s*=[^;]*;|\[\$max_w,\s*\$max_h\]\s*=[^;]*;|\$res_preset\s*=[^;]*;|(?:else)?if\s*\(\$res_preset[^\n]*\})/m', $source, $m);
    $check("$page sets a size limit", $m[0] !== []);
    $run = static function (array $settings) use ($m): array {
        $max_w = $max_h = null;
        eval(implode("\n", $m[0]));
        return [$max_w, $max_h];
    };
    foreach ($cases as $name => [$settings, $want]) {
        $check("$page: $name", $run($settings) === $want);
    }
}

// EDIT IMAGE. It read a size setting nothing ever saved, and it posted to an
// address inside core/, which the site refuses, so it could not save at all.
$editor = (string)file_get_contents($root . '/core/photo-editor-save.php');
preg_match_all('/^[ \t]*(?:\[\$limit_w,\s*\$limit_h\]|\$max_size)\s*=[^;]*;/m', $editor, $m);
$check('Edit Image sets a size limit', $m[0] !== []);
foreach ($cases as $name => [$limit_settings, $want]) {
    $limit = static function (int $new_w, int $new_h) use ($m, $limit_settings): ?int {
        $pdo = new class { public function prepare(string $q): object { return $this; } public function execute(): bool { return true; } public function fetchColumn(): false { return false; } };
        $max_stmt = $pdo;
        $max_size = null;
        eval(implode("\n", $m[0]));
        return $max_size;
    };
    $check("Edit Image, landscape: $name", $limit(5000, 3000) === $want[0]);
    $check("Edit Image, portrait: $name", $limit(3000, 5000) === $want[1]);
}
$script = (string)file_get_contents($root . '/assets/js/ss-engine-photo-editor.js');
$check('Edit Image posts somewhere', preg_match("/xhr\\.open\\('POST', '([^']+)'/", $script, $m) === 1);
$check('and that address is outside core/ and exists', !str_starts_with($m[1] ?? 'core/', 'core/') && is_file($root . '/' . ($m[1] ?? '')));

if ($fails) {
    fwrite(STDERR, count($fails) . " failure(s)\n");
    exit(1);
}
echo "upload-pages-follow-max-resolution-regression: OK\n";
// ===== SNAPSMACK EOF =====
