<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be // ===== SNAPSMACK EOF =====

$root = dirname(__DIR__);
require_once $root . '/core/bucket.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$pdo = class_exists(Pdo\Sqlite::class) ? new Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE snap_bucket_items (
    id INTEGER PRIMARY KEY, post_id INTEGER NOT NULL, image_id INTEGER NOT NULL,
    position INTEGER NOT NULL, UNIQUE(post_id, image_id))');
$check(snap_bucket_save($pdo, 7, [2]) === 1 && !$pdo->inTransaction(), 'Standalone save must commit its own transaction.');
$pdo->beginTransaction();
$check(snap_bucket_save($pdo, 7, [3, 5, 3]) === 2 && $pdo->inTransaction(),
    'An importer save must leave the transaction with its caller.');
$check(snap_bucket_ids($pdo, 7) === [3, 5], 'The importer can read the reordered bucket before commit.');
$pdo->rollBack();
$check(snap_bucket_ids($pdo, 7) === [2], 'A rollback must restore the earlier bucket.');

$pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_title TEXT, img_alt TEXT, img_file TEXT)');
$pdo->exec("INSERT INTO snap_images VALUES (7, 'Fixture', 'Fixture photograph', 'img_uploads/fixture.jpg')");
$pdo->exec("CREATE TABLE snap_import_map (tool_type TEXT, destination_type TEXT, destination_id INTEGER, verified_at TEXT)");
$pdo->exec("INSERT INTO snap_import_map VALUES ('bloggerflogger', 'media', 7, NULL)");
$now = static fn(): string => '2027-01-01 00:00:00';
if ($pdo instanceof Pdo\Sqlite) $pdo->createFunction('NOW', $now);
else $pdo->sqliteCreateFunction('NOW', $now);
$source = file_get_contents($root . '/core/smackpress-api.php');
$start = strpos($source, "if (\$blogger_flogger && preg_match('#^verify/");
$stop = $start === false ? false : strpos($source, '// FALLBACK', $start);
$check($start !== false && $stop !== false, 'The media readback route is present.');
$blogger_flogger = true;
$sub = 'verify/media/7';
$method = 'GET';
$payload = null;
function smackpress_ok(array $data): void { $GLOBALS['payload'] = $data; }
function smackpress_error(int $code, string $message): never { throw new RuntimeException("$code: $message"); }
eval(substr($source, $start, $stop - $start));
$check(($payload['record']['img_file'] ?? '') === 'img_uploads/fixture.jpg',
    'Imported media readback must return the actual stored file.');
$check($pdo->query('SELECT verified_at FROM snap_import_map')->fetchColumn() === '2027-01-01 00:00:00',
    'The import map must record successful readback.');
echo "Importer bucket transactions and media readback passed.\n";

// ===== SNAPSMACK EOF =====
