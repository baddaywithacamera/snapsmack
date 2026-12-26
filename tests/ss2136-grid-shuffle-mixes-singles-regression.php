<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.
//
// SS-2136: "Randomize feed" (Maintenance) did not really mix the feed.
// feed_relayout() cut the single photos into rows of three in upload order and
// only then shuffled the rows, so every three consecutive uploads stayed side
// by side for ever. And the short last row (1 or 2 singles) was shuffled into
// the middle, which pushed every row under it off the three-column grid and
// split the trigrams (three-photo L/M/R sets) across two rows.
//
// This runs the real feed_relayout() from core/trigram.php against an
// in-memory database: 14 singles (so the last row is short), two trigrams
// whose slot order differs from upload order, one draft and one queued post.
// Shuffle mode is run under 200 fixed mt_srand() seeds. Chronological mode is
// compared against the exact order the code produced before this fix.
//
//   php tests/ss2136-grid-shuffle-mixes-singles-regression.php
//   php tests/ss2136-grid-shuffle-mixes-singles-regression.php --source=<trigram.php>
//
// --source runs the same checks against another copy of trigram.php (used to
// show the checks fail on the code before the fix).

$root   = dirname(__DIR__);
$source = $root . '/core/trigram.php';
foreach ($argv as $arg) {
    if (strncmp($arg, '--source=', 9) === 0) $source = substr($arg, 9);
}
require $source;

$passed = 0; $failed = 0;
$check = function (string $label, bool $ok, string $got = '') use (&$passed, &$failed): void {
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($ok || $got === '' ? '' : "  (got: {$got})") . "\n";
    $ok ? $passed++ : $failed++;
};

// ── Fixture ────────────────────────────────────────────────────────────────
// Upload order = id. Singles: 1-4, 8-15, 19-20 (14). Trigram 1 = ids 5,6,7
// laid out L=6, M=7, R=5. Trigram 2 = ids 16,17,18 laid out L=16, M=17, R=18.
// 21 is a draft, 22 is queued.
$singleIds = [1, 2, 3, 4, 8, 9, 10, 11, 12, 13, 14, 15, 19, 20];
$trigrams  = [1 => [6, 7, 5], 2 => [16, 17, 18]];
$tgOf = [];
foreach ($trigrams as $tg => $ids) foreach ($ids as $id) $tgOf[$id] = $tg;

$fresh = static function () use ($tgOf): PDO {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, trigram_id INTEGER NULL, status TEXT, sort_order INTEGER DEFAULT 0)');
    $pdo->exec('CREATE TABLE snap_trigrams (id INTEGER PRIMARY KEY, post_id_1 INTEGER, post_id_2 INTEGER, post_id_3 INTEGER)');
    $pdo->exec('INSERT INTO snap_trigrams VALUES (1, 6, 7, 5), (2, 16, 17, 18)');
    $ins = $pdo->prepare('INSERT INTO snap_posts (id, trigram_id, status, sort_order) VALUES (?, ?, ?, 0)');
    for ($id = 1; $id <= 22; $id++) {
        $status = $id === 21 ? 'draft' : ($id === 22 ? 'queued' : 'published');
        $ins->execute([$id, $tgOf[$id] ?? null, $status]);
    }
    return $pdo;
};

// Feed in display order: post ids sorted by sort_order.
$feed = static function (PDO $pdo): array {
    return array_map('intval', $pdo->query('SELECT id FROM snap_posts ORDER BY sort_order ASC')->fetchAll(PDO::FETCH_COLUMN));
};
$sortOrders = static function (PDO $pdo): array {
    return array_map('intval', $pdo->query('SELECT sort_order FROM snap_posts ORDER BY sort_order ASC')->fetchAll(PDO::FETCH_COLUMN));
};

// The original rows of three the old code cut the singles into (newest first).
$origRowOf = [];
foreach (array_chunk(array_reverse($singleIds), 3) as $r => $chunk) {
    foreach ($chunk as $id) $origRowOf[$id] = $r;
}

// ── Chronological mode: same output as before the fix ──────────────────────
// Captured from 4600315ca core/trigram.php on this fixture.
$expectedChrono = [20, 19, 15, 16, 17, 18, 14, 13, 12, 11, 10, 9, 8, 4, 3, 6, 7, 5, 2, 1, 22, 21];
$pdo = $fresh();
$n   = feed_relayout($pdo, 'chrono');
$check('chrono: returns 22 positions written', $n === 22, (string)$n);
$check('chrono: order is exactly the pre-fix order', $feed($pdo) === $expectedChrono, implode(',', $feed($pdo)));
$check('chrono: positions are 1..22 with no gaps', $sortOrders($pdo) === range(1, 22), implode(',', $sortOrders($pdo)));

// Chrono after a shuffle comes back to the same order (Restore undoes Randomize).
$pdo = $fresh();
mt_srand(7);
feed_relayout($pdo, 'shuffle');
feed_relayout($pdo, 'chrono');
$check('chrono after shuffle: back to the exact pre-fix order', $feed($pdo) === $expectedChrono, implode(',', $feed($pdo)));

// ── Shuffle mode, 200 seeded runs ──────────────────────────────────────────
$trials       = 200;
$mixedRuns    = 0;   // a row holds singles from two different original rows
$firstThree   = 0;   // newest three uploads (20,19,15) still share one row
$runsIntact   = 0;   // EVERY original upload row of three still sits contiguous in the feed
$shortLast    = 0;   // the short row of two singles is the last published row
$trigramsOk   = 0;   // both trigrams on one row each, L/M/R, starting column 0
$onceOk       = 0;   // every post exactly once, positions 1..22
$parkedOk     = 0;   // draft/queued after the published block, order kept
$orders       = [];

for ($seed = 1; $seed <= $trials; $seed++) {
    $pdo = $fresh();
    mt_srand($seed);
    $n = feed_relayout($pdo, 'shuffle');
    $f = $feed($pdo);
    $orders[implode(',', $f)] = true;

    $sorted = $f; sort($sorted);
    if ($n === 22 && $sorted === range(1, 22) && $sortOrders($pdo) === range(1, 22)) $onceOk++;

    $published = array_slice($f, 0, 20);
    if (array_slice($f, 20) === [22, 21]) $parkedOk++;

    $rows = array_chunk($published, 3);
    $mixed = false; $together = false;
    foreach ($rows as $row) {
        $origs = [];
        foreach ($row as $id) if (isset($origRowOf[$id])) $origs[$origRowOf[$id]] = true;
        if (count($origs) > 1) $mixed = true;
        if (count(array_intersect([20, 19, 15], $row)) === 3) $together = true;
    }
    if ($mixed) $mixedRuns++;

    // Measured on the feed itself, not on grid rows: are the original upload
    // rows of three still three neighbours in a row? A short row shuffled into
    // the middle shifts the grid, which hides this from a grid-row count.
    $intact = true;
    foreach (array_chunk(array_reverse($singleIds), 3) as $chunk) {
        if (count($chunk) < 3) continue;
        $pos = array_map(static fn($id) => array_search($id, $published, true), $chunk);
        sort($pos);
        if ($pos[2] - $pos[0] !== 2) { $intact = false; break; }
    }
    if ($intact) $runsIntact++;
    if ($together) $firstThree++;

    $last = end($rows);
    if (count($last) === 2 && !isset($tgOf[$last[0]]) && !isset($tgOf[$last[1]])) $shortLast++;

    $tgGood = true;
    foreach ($trigrams as $ids) {
        $at = array_search($ids[0], $published, true);
        if ($at === false || $at % 3 !== 0 || array_slice($published, $at, 3) !== $ids) $tgGood = false;
    }
    if ($tgGood) $trigramsOk++;
}

$check("shuffle: every post appears exactly once in all {$trials} runs", $onceOk === $trials, (string)$onceOk);
$check("shuffle: draft and queued posts stay after the published block in all {$trials} runs", $parkedOk === $trials, (string)$parkedOk);
$check("shuffle: singles from different upload rows share a row (at least 195 of {$trials} runs)", $mixedRuns >= 195, (string)$mixedRuns);
$check("shuffle: the upload rows of three are all still neighbours in fewer than 5 of {$trials} runs", $runsIntact < 5, (string)$runsIntact);
$check("shuffle: the newest three uploads share a row in fewer than 20 of {$trials} runs", $firstThree < 20, (string)$firstThree);
$check("shuffle: the short row of two singles is last in all {$trials} runs", $shortLast === $trials, (string)$shortLast);
$check("shuffle: both trigrams whole, L/M/R, starting a row in all {$trials} runs", $trigramsOk === $trials, (string)$trigramsOk);
$check("shuffle: the runs produce many different orders (at least 150 distinct)", count($orders) >= 150, (string)count($orders));

echo "\nss2136-grid-shuffle-mixes-singles-regression: {$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
// ===== SNAPSMACK EOF =====
