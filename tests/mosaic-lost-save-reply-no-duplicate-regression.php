<?php
/**
 * SS-1795 (Codex 13023): a new mosaic's save committed, its reply was lost,
 * the editor retried with id 0 and the database ended with two identical
 * mosaics. A retry carrying the same save_token must update the row the first
 * attempt made.
 *
 * Executes core/mosaic-save-token.php against a real snap_mosaics table and
 * replays the save sequence smack-mosaics.php runs, then checks the page
 * calls the same functions at the same points.
 */

require_once __DIR__ . '/../core/mosaic-save-token.php';

$fail = 0; $pass = 0;
function check(bool $ok, string $label): void {
    global $fail, $pass;
    if ($ok) { $pass++; echo "PASS  $label\n"; } else { $fail++; echo "FAIL  $label\n"; }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE snap_mosaics (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, asset_ids TEXT)');

// The same decision sequence as smack-mosaics.php save_mosaic.
function save(PDO $pdo, array &$session, int $id, $rawToken, string $title, string $ids): int {
    $token = snapsmack_mosaic_save_token_clean($rawToken);
    if ($id <= 0) $id = snapsmack_mosaic_save_token_target($pdo, $session, $token);
    if ($id > 0) {
        $pdo->prepare('UPDATE snap_mosaics SET title = ?, asset_ids = ? WHERE id = ?')->execute([$title, $ids, $id]);
    } else {
        $pdo->prepare('INSERT INTO snap_mosaics (title, asset_ids) VALUES (?, ?)')->execute([$title, $ids]);
        $id = (int)$pdo->lastInsertId();
        snapsmack_mosaic_save_token_remember($session, $token, $id);
    }
    return $id;
}
$rows = fn() => (int)$pdo->query('SELECT COUNT(*) FROM snap_mosaics')->fetchColumn();

$session = [];
$token = str_repeat('Ab3', 10) . 'xy'; // 32 chars

// THE FAULT: first save commits, reply lost, retry sends id 0 + same token.
$first = save($pdo, $session, 0, $token, 'Halloween', '[5,1,4,3]');
$retry = save($pdo, $session, 0, $token, 'Halloween', '[5,1,4,3]');
check($first === 1, 'first save of a new mosaic inserts row 1');
check($retry === $first, 'retry after a lost reply returns the same id');
check($rows() === 1, 'retry after a lost reply leaves ONE row, not two');

// A retry that also carries an edit updates the same row with the edit.
save($pdo, $session, 0, $token, 'Halloween 2026', '[1,5,4,3]');
$row = $pdo->query('SELECT title, asset_ids FROM snap_mosaics WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
check($rows() === 1 && $row['title'] === 'Halloween 2026' && $row['asset_ids'] === '[1,5,4,3]', 'a retry carrying an edit updates that row');

// A different new mosaic (its own token) is a new row.
$other = save($pdo, $session, 0, str_repeat('Zz9', 11), 'Other', '[2]');
check($other === 2 && $rows() === 2, 'a different new mosaic with its own token inserts its own row');

// No token (older page) keeps the old behaviour: each id-0 save inserts.
save($pdo, $session, 0, '', 'Tokenless', '[7]');
save($pdo, $session, 0, '', 'Tokenless', '[7]');
check($rows() === 4, 'without a token, each id-0 save still inserts (unchanged behaviour)');

// Junk tokens are ignored, never trusted.
check(snapsmack_mosaic_save_token_clean('short') === '', 'a token under 16 characters is ignored');
check(snapsmack_mosaic_save_token_clean("abcdefghijklmnop'; DROP") === '', 'a token with other characters is ignored');
check(snapsmack_mosaic_save_token_clean(['x']) === '', 'a non-string token is ignored');

// If the remembered row was deleted, the retry makes a new row rather than
// updating nothing.
$pdo->exec('DELETE FROM snap_mosaics WHERE id = 1');
$again = save($pdo, $session, 0, $token, 'Halloween', '[5,1,4,3]');
check($again > 4, 'a token whose row was deleted inserts a fresh row');

// Another session does not see this session's tokens.
$stranger = [];
check(snapsmack_mosaic_save_token_target($pdo, $stranger, $token) === 0, 'another session cannot claim this token');

// The map stays capped at 50.
$cap = [];
for ($i = 1; $i <= 60; $i++) snapsmack_mosaic_save_token_remember($cap, sprintf('tok%013d', $i), $i);
check(count($cap['snapsmack_mosaic_save_tokens']) === 50 && isset($cap['snapsmack_mosaic_save_tokens'][sprintf('tok%013d', 60)]), 'the session keeps the 50 most recent tokens');

// The page runs the same sequence: look up before deciding to insert,
// remember after the insert.
$page = file_get_contents(__DIR__ . '/../smack-mosaics.php');
$lookup = strpos($page, 'snapsmack_mosaic_save_token_target(');
$insert = strpos($page, 'INSERT INTO snap_mosaics (title, asset_ids, focus_positions');
$remember = strpos($page, 'snapsmack_mosaic_save_token_remember(');
check($lookup !== false && $insert !== false && $remember !== false && $lookup < $insert && $insert < $remember,
    'smack-mosaics.php looks the token up before the INSERT and remembers it after');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
// ===== SNAPSMACK EOF =====
