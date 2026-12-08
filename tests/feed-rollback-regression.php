<?php
/**
 * SNAPSMACK — Feed Rollback regression test (SS-1846)
 *
 * Verifies:
 * 1. SnapsmackPublicRepository::rollbackCandidates() enforces cutoffMonths (1..120),
 *    excludes trigram/unpublished posts, excludes visible slugs, and bounds results.
 * 2. snapsmack_public_engine_config() gates rollback on rollback_enabled === '1'.
 * 3. All 9 3-column GRAMOFSMACK skins declare smack-feed-rollback, options, and help.json;
 *    PHOTOGRAM does not.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
require_once $root . '/core/public-config.php';
require_once $root . '/core/public-repository.php';

$pass = 0;
$fail = 0;
$check = static function (bool $cond, string $label) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
};

// 1. Config gate
$cfgOff = snapsmack_public_engine_config(['rollback_enabled' => '0'], 'https://example.test/');
$check(!isset($cfgOff['rollback']), 'rollback omitted from SMACK_CONFIG when disabled');

$cfgOn = snapsmack_public_engine_config(['rollback_enabled' => '1', 'rollback_cutoff_months' => '120'], 'https://example.test/');
$check(($cfgOn['rollback']['enabled'] ?? false) === true && ($cfgOn['rollback']['cutoffMonths'] ?? 0) === 120 && ($cfgOn['rollback']['offscreenMode'] ?? '') === 'animate', 'rollback emitted with clamped cutoffMonths=120 and default offscreenMode=animate');

$cfgSilent = snapsmack_public_engine_config(['rollback_enabled' => '1', 'rollback_offscreen_mode' => 'silent'], 'https://example.test/');
$check(($cfgSilent['rollback']['offscreenMode'] ?? '') === 'silent', 'rollback emits offscreenMode=silent when configured');

// 2. Bounded SQLite repository query
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("
    CREATE TABLE snap_posts (
        id INTEGER PRIMARY KEY,
        title TEXT,
        slug TEXT,
        post_type TEXT,
        trigram_id INTEGER,
        created_at TEXT,
        status TEXT,
        exclude_from_archive INTEGER DEFAULT 0
    );
    CREATE TABLE snap_images (
        id INTEGER PRIMARY KEY,
        img_title TEXT,
        img_slug TEXT,
        img_alt TEXT,
        img_file TEXT,
        img_thumb_square TEXT,
        img_thumb_aspect TEXT,
        img_status TEXT,
        img_date TEXT
    );
    CREATE TABLE snap_post_images (
        post_id INTEGER,
        image_id INTEGER,
        is_cover INTEGER,
        sort_position INTEGER
    );
");

$oldDate1 = gmdate('Y-m-d H:i:s', strtotime('-4 months'));
$oldDate2 = gmdate('Y-m-d H:i:s', strtotime('-36 months'));
$veryOld  = gmdate('Y-m-d H:i:s', strtotime('-130 months'));
$recent   = gmdate('Y-m-d H:i:s', strtotime('-5 days'));

$rows = [
    [1, 'Old 1', 'old-1', null, $oldDate1, 'published'],
    [2, 'Old 2', 'old-2', null, $oldDate2, 'published'],
    [3, 'Old 3', 'old-3', null, $veryOld, 'published'],
    [4, 'Trigram', 'tri-1', 99, $oldDate2, 'published'],
    [5, 'Recent', 'recent-1', null, $recent, 'published'],
    [6, 'Draft', 'draft-1', null, $oldDate2, 'draft'],
];
foreach ($rows as [$id, $title, $slug, $tri, $dt, $st]) {
    $pdo->prepare("INSERT INTO snap_posts VALUES (?, ?, ?, 'image', ?, ?, ?, 0)")->execute([$id, $title, $slug, $tri, $dt, $st]);
    $pdo->prepare("INSERT INTO snap_images VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([$id, $title, $slug, $title, "img/{$slug}.jpg", "img/t_{$slug}.jpg", "img/a_{$slug}.jpg", $st, $dt]);
    $pdo->prepare("INSERT INTO snap_post_images VALUES (?, ?, 1, 0)")->execute([$id, $id]);
}

$repo = new SnapPublicRepository($pdo);
$cands2m = $repo->rollbackCandidates(2, ['old-1']);
$slugs2m = array_column($cands2m, 'post_slug');
sort($slugs2m);
$check($slugs2m === ['old-2', 'old-3'], '2-month cutoff excludes recent, draft, trigram, and visible old-1');

$cands120m = $repo->rollbackCandidates(120, []);
$slugs120m = array_column($cands120m, 'post_slug');
$check($slugs120m === ['old-3'], '120-month cutoff returns 10+-year-old post only');

// 3. Nine target skins + PHOTOGRAM exclusion
$targetSkins = ['aurora', 'game-on', 'heuristic', 'instant-camera', 'jive-turkey', 'parade', 'sliders', 'sudden-impact', 'the-grid'];
foreach ($targetSkins as $slug) {
    $m = json_decode((string)file_get_contents($root . "/skins/{$slug}/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    $h = json_decode((string)file_get_contents($root . "/skins/{$slug}/help.json"), true, 512, JSON_THROW_ON_ERROR);
    $check(in_array('smack-feed-rollback', $m['require_scripts'] ?? [], true), "{$slug} requires smack-feed-rollback");
    $check(($m['options']['rollback_enabled']['default'] ?? null) === '0', "{$slug} rollback_enabled defaults to 0");
    $check(($m['options']['rollback_cutoff_months']['min'] ?? '') === '1' && ($m['options']['rollback_cutoff_months']['max'] ?? '') === '120' && ($m['options']['rollback_cutoff_months']['default'] ?? '') === '2', "{$slug} rollback_cutoff_months range 1..120 default 2");
    $check(($m['options']['rollback_offscreen_mode']['default'] ?? null) === 'animate' && isset($m['options']['rollback_offscreen_mode']['options']['silent']), "{$slug} rollback_offscreen_mode defaults to animate with silent option");
    $hasHelp = false;
    foreach (($h['topics'] ?? []) as $t) {
        if (($t['title'] ?? '') === 'Feed Rollback') $hasHelp = true;
    }
    $check($hasHelp, "{$slug} help.json documents Feed Rollback");
}

$pg = json_decode((string)file_get_contents($root . '/skins/photogram/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$check(!in_array('smack-feed-rollback', $pg['require_scripts'] ?? [], true), 'photogram does NOT include smack-feed-rollback');

echo "PASS: {$pass}, FAIL: {$fail}\n";
exit($fail > 0 ? 1 : 0);
// ===== SNAPSMACK EOF =====
