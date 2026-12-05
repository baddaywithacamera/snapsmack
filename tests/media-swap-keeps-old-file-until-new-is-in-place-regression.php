<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1807 (Codex 13174, PM 13183): the Media Library asset swap deleted the old
 * file BEFORE checking the new one, so a refused file type or a failed move
 * left the asset with no file. Executed with real files on disk and a real
 * SQLite row, through the same function smack-media.php now calls.
 */

$root = dirname(__DIR__);
require_once $root . '/core/media-asset-swap.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$dir = sys_get_temp_dir() . '/ss1807-' . bin2hex(random_bytes(4)) . '/';
mkdir($dir);
$fixture = static function () use ($dir): array {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE snap_assets (id INTEGER PRIMARY KEY, asset_name TEXT, asset_path TEXT, asset_checksum TEXT)');
    $old = $dir . 'old-' . bin2hex(random_bytes(3)) . '.png';
    file_put_contents($old, 'OLD-IMAGE-BYTES');
    $pdo->prepare('INSERT INTO snap_assets VALUES (5, ?, ?, ?)')->execute(['logo.png', $old, hash('sha256', 'OLD-IMAGE-BYTES')]);
    $tmp = $dir . 'upload-' . bin2hex(random_bytes(3));
    file_put_contents($tmp, 'NEW-IMAGE-BYTES');
    return [$pdo, $old, $tmp];
};
$row = static fn(PDO $pdo): array => $pdo->query('SELECT asset_name, asset_path, asset_checksum FROM snap_assets WHERE id = 5')->fetch(PDO::FETCH_ASSOC);
$okExt = static fn(string $p): ?string => 'jpg';
$badExt = static fn(string $p): ?string => null;
$move = static fn(string $from, string $to): bool => rename($from, $to);
$noMove = static fn(string $from, string $to): bool => false;

// THE FAULT: a refused type must leave the old file and the row alone.
[$pdo, $old, $tmp] = $fixture();
$r = snapsmack_media_asset_swap($pdo, 5, ['tmp_name' => $tmp, 'name' => 'evil.php'], $dir, $badExt, $move);
$check($r['status'] === 415, 'a refused file type is refused (415)');
$check(is_file($old) && file_get_contents($old) === 'OLD-IMAGE-BYTES', 'THE FAULT: the old file is still on disk after a refused swap');
$check($row($pdo)['asset_path'] === $old && $row($pdo)['asset_name'] === 'logo.png', 'and the asset still points at it');
$check(str_contains($r['body']['msg'] ?? '', 'existing file has been kept'), 'and the message says the existing file was kept');

// A failed move must also leave everything alone.
[$pdo, $old, $tmp] = $fixture();
$r = snapsmack_media_asset_swap($pdo, 5, ['tmp_name' => $tmp, 'name' => 'new.jpg'], $dir, $okExt, $noMove);
$check($r['status'] === 500 && is_file($old) && $row($pdo)['asset_path'] === $old, 'a failed move keeps the old file and the row');

// A failed database update must not strand the asset either.
[$pdo, $old, $tmp] = $fixture();
$pdo->exec('CREATE TRIGGER no_update BEFORE UPDATE ON snap_assets BEGIN SELECT RAISE(ABORT, \'locked\'); END');
$before = glob($dir . '*.jpg') ?: [];
$r = snapsmack_media_asset_swap($pdo, 5, ['tmp_name' => $tmp, 'name' => 'new.jpg'], $dir, $okExt, $move);
$check($r['status'] === 500 && is_file($old) && $row($pdo)['asset_path'] === $old, 'a failed save keeps the old file and the row');
$check((glob($dir . '*.jpg') ?: []) === $before, 'and the moved new file is removed again, so nothing is left orphaned');

// A good swap: new file in place, row updated, old file removed last.
[$pdo, $old, $tmp] = $fixture();
$r = snapsmack_media_asset_swap($pdo, 5, ['tmp_name' => $tmp, 'name' => 'new-logo.jpg'], $dir, $okExt, $move);
$new = $row($pdo);
$check($r['status'] === 200 && $r['body'] === ['status' => 'success'], 'a good swap succeeds');
$check($new['asset_path'] !== $old && is_file($new['asset_path']) && file_get_contents($new['asset_path']) === 'NEW-IMAGE-BYTES'
    && str_ends_with($new['asset_path'], '.jpg') && $new['asset_name'] === 'new-logo.jpg'
    && $new['asset_checksum'] === hash('sha256', 'NEW-IMAGE-BYTES'),
    'the asset points at the new file, named by the checked type, with its checksum');
$check(!is_file($old), 'and only then is the old file removed');

// Unknown asset.
[$pdo, $old, $tmp] = $fixture();
$check(snapsmack_media_asset_swap($pdo, 99, ['tmp_name' => $tmp], $dir, $okExt, $move)['status'] === 404 && is_file($old),
    'an unknown asset id is 404 and touches nothing');

// The page uses it, with the real type check and the real move.
$page = (string)file_get_contents($root . '/smack-media.php');
$check(str_contains($page, "snapsmack_media_asset_swap(\$pdo, (int)\$_POST['swap_id'], \$_FILES['file'], \$target_dir,\n        'snap_media_safe_ext', 'move_uploaded_file');"),
    'smack-media.php swaps through it with snap_media_safe_ext and move_uploaded_file');
$swapBlock = substr($page, (int)strpos($page, '// --- ASSET SWAP ---'), 1500);
$check(!str_contains($swapBlock, 'unlink($old_path)'), 'and no longer deletes the old file itself before checking');

array_map('unlink', glob($dir . '*') ?: []);
@rmdir($dir);
echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
