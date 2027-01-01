<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be // ===== SNAPSMACK EOF =====
// SS-1374: the legacy archive page built thumbnail URLs by string surgery on
// img_file and never read the recorded thumbnail columns, so a row stored any
// other way showed an empty square (a URL that could only 404), and
// str_replace mangled paths that repeat the file name. It now asks
// snapsmack_legacy_archive_thumb(): the first available derivative, then the original.

declare(strict_types=1);
require_once __DIR__ . '/../core/skin-view-contract.php';

$failures = [];
$check = static function (bool $ok, string $what) use (&$failures): void { if (!$ok) $failures[] = $what; };

$site = sys_get_temp_dir() . '/ss1374-' . bin2hex(random_bytes(5));
@mkdir($site . '/img_uploads/2026/12/thumbs', 0777, true);
@mkdir($site . '/img_uploads/sunset.jpg-set/thumbs', 0777, true);
touch($site . '/img_uploads/2026/12/thumbs/t_old.jpg');
touch($site . '/img_uploads/2026/12/thumbs/t_new.jpg');
touch($site . '/img_uploads/2026/12/thumbs/a_gone.jpg');
touch($site . '/img_uploads/sunset.jpg-set/thumbs/a_sunset.jpg');

$t = static fn(array $row, string $style): string => snapsmack_legacy_archive_thumb($row, $style, $site);

$check($t(['img_file' => 'img_uploads/2026/12/new.jpg', 'img_thumb_square' => '/img_uploads/2026/12/thumbs/t_new.jpg'], 'square')
    === 'img_uploads/2026/12/thumbs/t_new.jpg', 'a recorded square thumbnail is served from its recorded path');
$check($t(['img_file' => 'img_uploads/2026/12/old.jpg', 'img_thumb_square' => ''], 'square')
    === 'img_uploads/2026/12/thumbs/t_old.jpg', 'an older row with no recorded thumb still uses the thumbnail on disk');
$check($t(['img_file' => 'img_uploads/2026/12/old.jpg', 'img_thumb_square' => 'img_uploads/2026/12/thumbs/missing.jpg'], 'square')
    === 'img_uploads/2026/12/thumbs/t_old.jpg', 'a stale recorded path falls back to an existing derived thumbnail');
$check($t(['img_file' => 'img_uploads/2026/12/gone.jpg', 'img_thumb_square' => 'img_uploads/2026/12/thumbs/t_gone.jpg', 'img_thumb_aspect' => 'img_uploads/2026/12/thumbs/a_gone.jpg'], 'square')
    === 'img_uploads/2026/12/thumbs/a_gone.jpg', 'a missing recorded square thumb falls back to an existing recorded aspect thumb');
$check($t(['img_file' => '/img_uploads/2026/12/bare.jpg', 'img_thumb_aspect' => '/img_uploads/2026/12/thumbs/a_bare.jpg', 'img_thumb_square' => '/img_uploads/2026/12/thumbs/t_bare.jpg'], 'aspect')
    === 'img_uploads/2026/12/bare.jpg', 'two missing recorded derivatives fall back to the photograph');
$check($t(['img_file' => '/img_uploads/2026/12/bare.jpg'], 'square')
    === 'img_uploads/2026/12/bare.jpg', 'a photo with no thumbnail anywhere shows the photograph, not a 404');
$check($t(['img_file' => 'img_uploads/sunset.jpg-set/sunset.jpg'], 'aspect')
    === 'img_uploads/sunset.jpg-set/thumbs/a_sunset.jpg', 'a folder that repeats the file name is not mangled');

$archive = (string)file_get_contents(__DIR__ . '/../archive.php');
$check(substr_count($archive, 'snapsmack_legacy_archive_thumb($img,') === 2, 'both archive.php thumbnail grids must use the helper');
$check(!str_contains($archive, "str_replace(\$filename, '', \$full_img_path)"), 'archive.php still rebuilds thumbnail paths by string surgery');

foreach (['img_uploads/2026/12/thumbs/t_old.jpg', 'img_uploads/2026/12/thumbs/t_new.jpg', 'img_uploads/2026/12/thumbs/a_gone.jpg', 'img_uploads/sunset.jpg-set/thumbs/a_sunset.jpg'] as $f) @unlink("$site/$f");
foreach (['img_uploads/2026/12/thumbs', 'img_uploads/2026/12', 'img_uploads/2026', 'img_uploads/sunset.jpg-set/thumbs', 'img_uploads/sunset.jpg-set', 'img_uploads', ''] as $d) @rmdir(rtrim("$site/$d", '/'));

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "legacy-archive-thumb-path-regression: OK\n";
// ===== SNAPSMACK EOF =====
