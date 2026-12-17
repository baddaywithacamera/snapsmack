<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2042. A picture uploaded in a skin's settings (a profile picture, say) is saved in
 * uploads/skin-avatars/. The backup listed three folders and not that one, so a restored
 * site pointed at a picture it no longer had.
 *
 * Asks the real inventory, the one the desktop backup downloads from, about a small site.
 */
$root = dirname(__DIR__);
require_once $root . '/core/export-engine.php';
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$site = sys_get_temp_dir() . '/ss2042-' . bin2hex(random_bytes(5));
$files = ['assets/img/logo.png', 'media_assets/a.jpg', 'img_uploads/2026/12/b.jpg',
    'uploads/skin-avatars/the-grid--skin_avatar.png', 'uploads/.htaccess', 'core/db.php'];
foreach ($files as $f) {
    @mkdir(dirname("{$site}/{$f}"), 0777, true);
    file_put_contents("{$site}/{$f}", $f);
}
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT, setting_val TEXT)');
$list = (new SnapSmackExport($pdo, $site))->exportInventory()['files'] ?? [];

$avatar = 'uploads/skin-avatars/the-grid--skin_avatar.png';
$check(isset($list[$avatar]), 'the profile picture is in the backup list');
$check(($list[$avatar]['restores_to'] ?? '') === $avatar, 'and it goes back where the setting points');
foreach (array_slice($files, 0, 3) as $f) $check(isset($list[$f]), "{$f} is still listed");
$check(!isset($list['uploads/.htaccess']) && !isset($list['core/db.php']), 'hidden files and site credentials are not listed');

$source = (string)file_get_contents($root . '/core/export-engine.php');
$check(substr_count($source, "/uploads';") === 2, 'the recovery kit lists the same folder as the desktop backup');

// The desktop backup asks for each listed file by name, and one refusal stops the backup.
preg_match('/\$allowed = \[([^\]]+)\]/', (string)file_get_contents($root . '/suyb-export.php'), $m);
preg_match_all("/'([^']+)'/", $m[1] ?? '', $roots);
foreach (array_keys($list) as $key) {
    $served = array_filter($roots[1], static fn(string $r): bool => str_starts_with($key, $r . '/'));
    $check($served !== [], "{$key} is listed, so it must be handed over too");
}

foreach ($files as $f) @unlink("{$site}/{$f}");
$dirs = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($dirs as $d) @rmdir($d->getPathname());
@rmdir($site);
echo $fail === 0 ? "PASS a backup carries a skin's uploaded images.\n" : "{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
