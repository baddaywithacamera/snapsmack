<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1070 (Gemini 13158, PM 13160): metadata edits through a scoped GYSS key
 * leave an audit row -- which key, which user, which photograph, before and
 * after -- matching snap_gyss_delete_audit, which already covered deletes.
 *
 * Executed on SQLite: the real snapshot and record functions. Then the two
 * write paths in core/gyss-api.php are checked for where they call them.
 * NOT executed here: the API script itself (it needs an authenticated key and
 * exits through gy_ok/gy_err), and MySQL.
 */

$root = dirname(__DIR__);
require_once $root . '/core/gyss-metadata-audit.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_title TEXT, img_description TEXT, img_alt TEXT,
    img_display_options TEXT, img_color_mode TEXT, img_orientation INTEGER, sort_order INTEGER, content_warning TEXT, is_sensitive INTEGER)');
$pdo->exec('CREATE TABLE snap_tags (id INTEGER PRIMARY KEY, tag TEXT)');
$pdo->exec('CREATE TABLE snap_image_tags (image_id INTEGER, tag_id INTEGER)');
$pdo->exec('CREATE TABLE snap_image_cat_map (image_id INTEGER, cat_id INTEGER)');
$pdo->exec('CREATE TABLE snap_image_album_map (image_id INTEGER, album_id INTEGER)');
$pdo->exec("CREATE TABLE snap_collection_items (collection_id INTEGER, item_type TEXT, item_id INTEGER, image_id INTEGER)");
$pdo->exec("INSERT INTO snap_images VALUES (5, 'Harbour', 'Fog over the water', 'A harbour in fog', '{}', 'colour', 0, 3, NULL, 0)");
$pdo->exec("INSERT INTO snap_tags VALUES (1, 'fog'), (2, 'harbour')");
$pdo->exec('INSERT INTO snap_image_tags VALUES (5, 2), (5, 1)');
$pdo->exec('INSERT INTO snap_image_cat_map VALUES (5, 4)');
$pdo->exec('INSERT INTO snap_image_album_map VALUES (5, 9)');

gy_metadata_audit_ensure($pdo);
gy_metadata_audit_ensure($pdo);   // idempotent
$rows = static fn() => $pdo->query('SELECT * FROM snap_gyss_metadata_audit ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$check($rows() === [], 'the audit table exists and starts empty (and ensure() can run twice)');

$before = gy_metadata_snapshot($pdo, 5);
$check(($before['img_title'] ?? null) === 'Harbour' && $before['tags'] === ['fog', 'harbour']
    && $before['category_ids'] === ['4'] && $before['album_ids'] === ['9'] && $before['collection_ids'] === [],
    'the snapshot holds the fields and the memberships a GYSS edit can change, sorted');
$check(gy_metadata_snapshot($pdo, 999) === null, 'a missing photograph has no snapshot');

$batch = gy_metadata_audit_batch_id();
$check((bool)preg_match('/^[0-9a-f]{32}$/', $batch) && $batch !== gy_metadata_audit_batch_id(), 'each request gets its own 32-character batch id');

// No change, no row.
$check(gy_metadata_audit_record($pdo, $batch, 7, 2, 5, $before, gy_metadata_snapshot($pdo, 5)) === false && $rows() === [],
    'an edit that changed nothing writes no row');

// THE FAULT: a scoped-key edit of title, alt and a category.
$pdo->exec("UPDATE snap_images SET img_title = 'Harbour at dawn', img_alt = 'Boats in fog' WHERE id = 5");
$pdo->exec('DELETE FROM snap_image_cat_map WHERE image_id = 5');
$pdo->exec('INSERT INTO snap_image_cat_map VALUES (5, 6)');
$check(gy_metadata_audit_record($pdo, $batch, 7, 2, 5, $before, gy_metadata_snapshot($pdo, 5)) === true,
    'THE FAULT: a real edit writes a row');
$r = $rows()[0] ?? [];
$b = json_decode((string)($r['before_json'] ?? ''), true);
$a = json_decode((string)($r['after_json'] ?? ''), true);
$check((int)$r['key_id'] === 7 && (int)$r['user_id'] === 2 && (int)$r['image_id'] === 5 && $r['batch_id'] === $batch,
    'the row names the key, the key\'s user, the photograph and the request');
$check(($b['img_title'] ?? '') === 'Harbour' && ($a['img_title'] ?? '') === 'Harbour at dawn'
    && ($b['category_ids'] ?? []) === ['4'] && ($a['category_ids'] ?? []) === ['6'],
    'and holds what was there before and what replaced it, enough to put it back by hand');

// A key with no user is recorded as user 0, not refused.
$pdo->exec("UPDATE snap_images SET sort_order = 9 WHERE id = 5");
$check(gy_metadata_audit_record($pdo, $batch, 7, 0, 5, $a, gy_metadata_snapshot($pdo, 5)) && (int)$rows()[1]['user_id'] === 0,
    'a key that has no user is recorded as user 0');
$check(gy_metadata_audit_record($pdo, $batch, 7, 2, 5, null, $a) === false && gy_metadata_audit_record($pdo, $batch, 7, 2, 5, $a, null) === false,
    'a photograph that did not exist before or no longer exists is not recorded as an edit');

// The two write paths call it, at the right points.
$api = (string)file_get_contents($root . '/core/gyss-api.php');
$enrich = substr($api, (int)strpos($api, "if (\$resource === 'enrich-one'"), 20000);
$b4 = strpos($enrich, '$audit_before = gy_metadata_snapshot($pdo, $id);');
$tx = strpos($enrich, '$pdo->beginTransaction();');
$en = strpos($enrich, 'gy_metadata_audit_ensure($pdo);');
$rec = strpos($enrich, 'gy_metadata_audit_record($pdo, $audit_batch');
$commit = strpos($enrich, '$pdo->commit();', (int)$rec);
$check($en !== false && $b4 !== false && $tx !== false && $en < $tx && $b4 < $tx && $rec !== false && $rec > $tx && $commit !== false,
    'enrich-one: table made and snapshot taken BEFORE the transaction (DDL commits on MySQL), row written inside it before commit');
$batchSrc = substr($api, (int)strpos($api, "if (\$resource === 'batch-update'"), 40000);
$loop = strpos($batchSrc, 'foreach ($updates as $upd) {');
$firstFlush = strpos($batchSrc, '$audit_flush();', (int)$loop);
$lastFlush = strpos($batchSrc, "\$audit_flush();   // SS-1070: the last photograph of the batch");
$check($loop !== false && $firstFlush !== false && $firstFlush - $loop < 40 && $lastFlush !== false && $lastFlush > $firstFlush,
    'batch-update: each photograph\'s pending snapshot is flushed when the next starts and once after the loop, so every early exit is covered');

$schema = (string)file_get_contents($root . '/database/schema/snapsmack_canonical.sql');
$check(str_contains($schema, 'CREATE TABLE IF NOT EXISTS `snap_gyss_metadata_audit`'), 'the table is in the canonical schema beside snap_gyss_delete_audit');

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
