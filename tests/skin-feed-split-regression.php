<?php
declare(strict_types=1);
/**
 * Stable and dev skin feeds (plan room 20464, Muse 20472, PM rulings 20473).
 *
 * A BORING (stable track) site reads releases/skins/registry.json exactly as
 * before. A BITCHIN' (dev track) site reads that and registry-dev.json, and per
 * skin keeps the newer WHOLE entry it can install. The Skin Packager publishes
 * to one feed at a time, and a dev publish or delete never touches the stable
 * feed or its zips.
 *
 * Executed, not read: the feed selection and the merge are called with real
 * inputs; skin_registry_fetch_for_site() runs against a real SQLite settings
 * table with an injected fetcher; and the Skin Packager's own feed block and
 * delete handler are cut out of sc-skins.php by their source markers and run
 * against a temporary releases folder.
 *
 * NOT covered here: a real HTTP fetch, the signing step (unchanged), and the
 * version-number rule across the two feeds, which is held for Sean (20467).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', '0.7.1052D');
require_once $root . '/core/skin-registry.php';

$failures = [];
$checks = 0;
$expect = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) $failures[] = $what;
};

$STABLE = SKIN_REGISTRY_DEFAULT_URL;
$DEV    = SKIN_REGISTRY_DEV_URL;
$CUSTOM = 'https://feeds.example.invalid/my-skins.json';

// ── 1. Which feeds a site reads ────────────────────────────────────────────────
$expect($DEV === 'https://snapsmack.ca/releases/skins/registry-dev.json', 'the dev feed sits beside the stable one');
$expect(skin_registry_feed_urls('stable', '') === [$STABLE], 'a BORING site reads the stable feed only');
$expect(skin_registry_feed_urls('stable', $STABLE) === [$STABLE], 'the address install.php writes is not a custom feed');
$expect(skin_registry_feed_urls('stable', 'https://snapsmack.ca/skins/registry.json') === [$STABLE],
    'the pre-move address is not a custom feed');
$expect(skin_registry_feed_urls('dev', '') === [$STABLE, $DEV], 'a dev-track site reads stable, then dev');
$expect(skin_registry_feed_urls('dev', $STABLE) === [$STABLE, $DEV], 'a dev-track site with the written default still reads both');
$expect(skin_registry_feed_urls('dev', $CUSTOM, true) === [$CUSTOM], 'where a caller honours it, a custom feed wins over the dev track');
$expect(skin_registry_feed_urls('stable', $CUSTOM, true) === [$CUSTOM], 'where a caller honours it, a custom feed is the only feed');
$expect(skin_registry_feed_urls('stable', $CUSTOM, false) === [$STABLE], 'a caller that ignored custom feeds still ignores them (PM 20473)');
$expect(skin_registry_feed_urls('dev', $CUSTOM, false) === [$STABLE, $DEV], '...and on a dev-track site it reads both official feeds');
$expect(skin_registry_feed_urls('nonsense', '') === [$STABLE], 'an unknown track is stable');

// ── 2. The merge: whole entries, newer and installable only ─────────────────────
$e = static fn(string $v, array $extra = []): array => $extra + [
    'version' => $v, 'download_url' => 'https://snapsmack.ca/releases/skins/x-' . $v . '.zip',
    'signature' => 'sig-' . $v, 'status' => 'beta', 'name' => 'X ' . $v];
$stable = ['registry_version' => 1, 'skins' => [
    'beatbox' => $e('0.1.27'), 'tilez' => $e('0.2.80'), 'onyx' => $e('0.3.1'),
    'glide' => $e('0.4.5'), 'scroll' => $e('0.5.5'), 'aurora' => $e('0.9.2'), 'old' => $e('2.1.30'),
]];
$devUrl = static fn(string $v): string => 'https://snapsmack.ca/releases/skins/dev/x-' . $v . '.zip';
$dev = ['skins' => [
    'beatbox' => $e('0.1.28D', ['download_url' => $devUrl('0.1.28D'), 'signature' => 'dev-sig']),  // newer: wins
    'tilez'   => $e('0.2.79D', ['download_url' => $devUrl('0.2.79D')]),                            // older: stable stays
    'onyx'    => $e('0.3.2D', ['download_url' => $devUrl('0.3.2D'), 'status' => 'development']), // not installable
    'glide'   => $e('0.4.6.1', ['download_url' => $devUrl('0.4.6.1')]),                           // unreadable version
    'scroll'  => $e('0.5.6D', ['download_url' => $devUrl('0.5.6D'), 'requires_snapsmack' => '0.7.2000']), // needs newer core
    'aurora'  => $e('0.9.3D', ['download_url' => '']),                                             // no package
    'old'     => $e('0.7.31D', ['download_url' => $devUrl('0.7.31D'), 'version_epoch' => 1]),       // epoch: newer
    'newskin' => $e('0.1.0D', ['download_url' => $devUrl('0.1.0D')]),                               // dev only, usable
    'devonly' => $e('0.1.0D', ['download_url' => $devUrl('0.1.0D'), 'status' => 'development']),   // dev only, not usable
]];
$m = skin_registry_merge_feeds($stable, $dev, '0.7.1052D')['skins'];
$expect(($m['beatbox']['version'] ?? '') === '0.1.28D' && ($m['beatbox']['signature'] ?? '') === 'dev-sig'
    && ($m['beatbox']['download_url'] ?? '') === $devUrl('0.1.28D') && ($m['beatbox']['feed'] ?? '') === 'dev',
    'a newer dev entry replaces the stable one WHOLE: version, package, signature');
$expect(($m['tilez']['version'] ?? '') === '0.2.80' && !isset($m['tilez']['feed']), 'an older dev entry does not replace stable');
$expect(($m['onyx']['version'] ?? '') === '0.3.1', 'a dev entry with status development never hides an installable stable one');
$expect(($m['glide']['version'] ?? '') === '0.4.5', 'a dev entry with an unreadable version keeps stable');
$expect(($m['scroll']['version'] ?? '') === '0.5.5', 'a dev entry that needs a newer core than this one keeps stable');
$expect(($m['aurora']['version'] ?? '') === '0.9.2', 'a dev entry with no package keeps stable');
$expect(($m['old']['version'] ?? '') === '0.7.31D', 'the comparison is epoch-aware: 1:0.7.31D beats 2.1.30');
$expect(isset($m['newskin']) && !isset($m['devonly']), 'a dev-only skin appears only if it is installable');
$tie = skin_registry_merge_feeds(['skins' => ['a' => $e('0.1.5')]], ['skins' => ['a' => $e('0.1.5', ['signature' => 'other'])]])['skins'];
$expect(($tie['a']['signature'] ?? '') === 'sig-0.1.5', 'a tie keeps the stable entry');
$m2 = skin_registry_merge_feeds($stable, $dev, '0.7.2000')['skins'];
$expect(($m2['scroll']['version'] ?? '') === '0.5.6D', 'the same entry is used on a core that meets its requirement');
$expect(skin_registry_merge_feeds($stable, ['skins' => []])['skins'] === $stable['skins'], 'an empty dev feed changes nothing');

// ── 3. fetch_for_site against a real settings table ──────────────────────────────
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$set = static function (array $kv) use ($pdo): void {
    $pdo->exec('DELETE FROM snap_settings');
    $st = $pdo->prepare('INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)');
    foreach ($kv as $k => $v) $st->execute([$k, $v]);
};
$calls = [];
$feeds = [];
$fake = static function (string $url, bool $fresh, bool $fallback) use (&$calls, &$feeds): array {
    $calls[] = [$url, $fresh, $fallback];
    return $feeds[$url] ?? ['error' => 'HTTP 404 at ' . $url];
};
$feeds = [$STABLE => $stable, $DEV => $dev, $CUSTOM => ['skins' => ['mine' => $e('0.1.1')]]];

$set(['update_track' => 'stable', 'skin_registry_url' => $STABLE]);
$calls = [];
$r = skin_registry_fetch_for_site($pdo, true, false, $fake);
$expect($calls === [[$STABLE, true, true]], 'a BORING site makes exactly today\'s one fetch, with its fall-back: ' . json_encode($calls));
$expect($r === $stable, 'a BORING site gets the stable feed untouched');

$set(['update_track' => 'dev', 'skin_registry_url' => $STABLE]);
$calls = [];
$r = skin_registry_fetch_for_site($pdo, false, false, $fake);
$expect($calls === [[$STABLE, false, false], [$DEV, false, false]], 'a dev site reads both feeds, neither falling back on its own: ' . json_encode($calls));
$expect(($r['skins']['beatbox']['version'] ?? '') === '0.1.28D' && empty($r['notice']), 'a dev site gets the merged feed, with no notice');

$feeds = [$STABLE => $stable];
$r = skin_registry_fetch_for_site($pdo, false, false, $fake);
$expect(($r['skins']['beatbox']['version'] ?? '') === '0.1.27' && str_contains((string)($r['notice'] ?? ''), 'registry-dev.json'),
    'dev feed missing: stable alone, and a notice names the dev feed');
$feeds = [$DEV => $dev];
$r = skin_registry_fetch_for_site($pdo, false, false, $fake);
$expect(($r['skins']['beatbox']['version'] ?? '') === '0.1.28D' && !isset($r['skins']['onyx'])
    && str_contains((string)($r['notice'] ?? ''), 'stable skin feed'),
    'stable feed missing: the usable dev entries alone, and a notice names the stable feed');
$feeds = [];
$r = skin_registry_fetch_for_site($pdo, false, false, $fake);
$expect(!empty($r['error']) && empty($r['skins']), 'both feeds missing is an error');

$feeds = [$STABLE => $stable, $DEV => $dev, $CUSTOM => ['skins' => ['mine' => $e('0.1.1')]]];
$set(['update_track' => 'dev', 'skin_registry_url' => $CUSTOM]);
$calls = [];
$r = skin_registry_fetch_for_site($pdo, true, true, $fake);
$expect($calls === [[$CUSTOM, true, true]] && isset($r['skins']['mine']),
    'a caller that honours custom feeds reads only the custom feed, with its fall-back, even on dev track');
$calls = [];
skin_registry_fetch_for_site($pdo, true, false, $fake);
$expect($calls === [[$STABLE, true, false], [$DEV, true, false]], 'a caller that ignores custom feeds reads the official ones');
$set([]);
$calls = [];
skin_registry_fetch_for_site($pdo, false, false, $fake);
$expect($calls === [[$STABLE, false, true]], 'a site with no settings rows is BORING');
$calls = [];
skin_registry_fetch_for_site(null, false, false, $fake);
$expect($calls === [[$STABLE, false, true]], 'no database is BORING');

// ── 4. One cache per feed, and clear means all of them ────────────────────────────
$expect(skin_registry_cache_key($STABLE) !== skin_registry_cache_key($DEV), 'the two feeds are cached under different keys');
// The real fetch, served from a primed cache (no network): each URL must get its own data back.
$_SESSION = [
    skin_registry_cache_key($STABLE) => ['fetched' => time(), 'data' => ['skins' => ['s' => 1]]],
    skin_registry_cache_key($DEV)    => ['fetched' => time(), 'data' => ['skins' => ['d' => 1]]],
];
$expect(skin_registry_fetch($STABLE) === ['skins' => ['s' => 1]] && skin_registry_fetch($DEV) === ['skins' => ['d' => 1]],
    'skin_registry_fetch reads each feed from its own cache entry');
$_SESSION = ['skin_registry_cache' => 1, skin_registry_cache_key($STABLE) => 2, skin_registry_cache_key($DEV) => 3, 'other' => 4];
skin_registry_clear_cache();
$expect($_SESSION === ['other' => 4], 'clearing the cache clears every feed and the old single key, nothing else');

// ── 5. Who reads what (source; the behaviour is above) ───────────────────────────
$src = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$code = static fn(string $s): string => (string)preg_replace('~^\s*(//|\*|/\*).*$~m', '', $s);
foreach (['core/updater.php', 'smack-update.php', 'smack-maintenance.php', 'smack-skin.php'] as $f) {
    $c = $code($src($f));
    $expect(preg_match('/skin_registry_fetch_for_site\(\$pdo(, (true|false))?\)/', $c) === 1,
        "{$f} reads this site's feed, without honouring a custom URL it ignored before");
    $expect(!str_contains($c, 'skin_registry_fetch(SKIN_REGISTRY_DEFAULT_URL') && !preg_match('/\$registry_url\s*=\s*SKIN_REGISTRY_DEFAULT_URL;/', $c),
        "{$f} no longer reads the stable address directly");
}
$reg = $code($src('core/skin-registry.php'));
$expect(str_contains($reg, "? skin_registry_fetch_for_site(\$pdo, true, true)"),
    'provenance recovery with no URL reads the site feed AND honours a custom URL, as it did');
$expect(str_contains($code($src('smack-skin.php')), "skin_registry_recover_provenance(\$pdo, \$slug, '', \$recovery_message)"),
    'the recovery button asks for the site\'s own feed');
$multi = $code($src('smack-multisite.php'));
$expect(!str_contains($multi, 'SKIN_REGISTRY_DEV_URL') && !str_contains($multi, 'skin_registry_fetch_for_site')
    && !str_contains($multi, 'registry-dev.json'), 'hub pushes never read the dev feed (PM 20473: stable only)');
$expect(str_contains($code($src('core/updater.php')), "'notice' => (string)(\$remote['notice'] ?? '')"),
    'the updater\'s skin check carries a feed warning in its return array');

// ── 6. The Skin Packager, executed against a temporary releases folder ─────────────
$page = $src('smack-central/sc-skins.php');
$cut = static function (string $from, string $to) use ($page, $expect): string {
    $a = strpos($page, $from);
    $b = $a === false ? false : strpos($page, $to, $a);
    $expect($a !== false && $b !== false, 'sc-skins.php still holds the block starting ' . substr($from, 0, 40));
    return ($a === false || $b === false) ? '' : substr($page, $a, $b - $a);
};
$feedBlock = $cut('$feed = (($_POST', '$existing_registry = [');
$zipLines  = $cut('$zip_path     = $feed_dir', '$published_entry');
$delBlock  = $cut("if (\$_SERVER['REQUEST_METHOD'] === 'POST' && isset(\$_POST['delete_skin']))", "    header('Location:");

$rel = sys_get_temp_dir() . '/skin-feeds-' . bin2hex(random_bytes(4));
@mkdir($rel . '/skins/dev', 0777, true);
if (!defined('RELEASES_DIR')) define('RELEASES_DIR', $rel);
if (!defined('RELEASES_URL')) define('RELEASES_URL', 'https://snapsmack.ca/releases');

$runFeed = static function (array $post, array $get = []) use ($feedBlock): array {
    $_POST = $post; $_GET = $get;
    eval($feedBlock);
    return compact('feed', 'feed_dir', 'feed_url', 'registry_path');
};
$sf = $runFeed([]);
$expect($sf['feed'] === 'stable' && $sf['registry_path'] === $rel . '/skins/registry.json' && $sf['feed_dir'] === $rel . '/skins',
    'the packager defaults to the stable feed, exactly where it was');
$df = $runFeed(['feed' => 'development']);
$expect($df['feed'] === 'dev' && $df['registry_path'] === $rel . '/skins/registry-dev.json' && $df['feed_dir'] === $rel . '/skins/dev',
    'the dev feed writes registry-dev.json and keeps its packages in skins/dev/');
$expect($runFeed(['feed' => '../x'])['feed'] === 'stable' && $runFeed(['feed' => 'dev'])['feed'] === 'stable'
    && $runFeed([], ['feed' => 'development'])['feed'] === 'dev',
    'only the word development selects the dev feed; the page link (?feed=development) works too');

$zipName = 'beatbox-0.1.28D.zip';
$z = (static function (string $feed_dir, string $feed_url, string $zip_name) use ($zipLines): array {
    eval($zipLines);
    return [$zip_path, $download_url];
})($df['feed_dir'], $df['feed_url'], $zipName);
$expect($z[0] === $rel . '/skins/dev/' . $zipName, 'a dev package is written into skins/dev/');
$expect(str_starts_with($z[1], 'https://snapsmack.ca/releases/skins/dev/'), 'a dev entry\'s download_url points into releases/skins/dev/: ' . $z[1]);
$expect(str_starts_with($z[1], dirname(SKIN_REGISTRY_DEV_URL) . '/dev/'), '...the folder beside the feed sites read');

// Delete from the DEV feed when both feeds hold a same-named zip.
file_put_contents($rel . '/skins/beatbox-0.1.27.zip', 'STABLE ZIP');
file_put_contents($rel . '/skins/dev/beatbox-0.1.27.zip', 'DEV ZIP');
$stableJson = json_encode(['registry_version' => 1, 'skins' => ['beatbox' => ['version' => '0.1.27',
    'download_url' => 'https://snapsmack.ca/releases/skins/beatbox-0.1.27.zip']]]);
file_put_contents($rel . '/skins/registry.json', $stableJson);
$devReg = ['registry_version' => 1, 'generated' => '', 'skins' => ['beatbox' => ['version' => '0.1.27',
    'download_url' => 'https://snapsmack.ca/releases/skins/dev/beatbox-0.1.27.zip']]];
file_put_contents($rel . '/skins/registry-dev.json', json_encode($devReg));
(static function () use ($delBlock, $df, $devReg): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['delete_skin' => '1', 'slug' => 'beatbox', 'feed' => 'development'];
    $feed_dir = $df['feed_dir']; $registry_path = $df['registry_path']; $existing_registry = $devReg;
    eval($delBlock . ' }');
})();
$expect(!is_file($rel . '/skins/dev/beatbox-0.1.27.zip'), 'a dev delete removes the dev zip');
$expect(is_file($rel . '/skins/beatbox-0.1.27.zip') && file_get_contents($rel . '/skins/beatbox-0.1.27.zip') === 'STABLE ZIP',
    'a dev delete leaves the same-named STABLE zip untouched');
$expect(file_get_contents($rel . '/skins/registry.json') === $stableJson, 'a dev delete leaves registry.json byte-identical');
$after = json_decode((string)file_get_contents($rel . '/skins/registry-dev.json'), true);
$expect(is_array($after) && !isset($after['skins']['beatbox']), 'the dev delete removes the entry from registry-dev.json');

$prune = $cut("if (\$_SERVER['REQUEST_METHOD'] === 'POST' && isset(\$_POST['prune_old_packages']))", 'foreach (glob(');
$expect(str_contains($prune, "rtrim(RELEASES_DIR, '/') . '/skins/'") && !str_contains($prune, 'feed_dir'),
    'the prune still works on the stable folder only, so it never sees a dev zip (no dev prune: PM 20473)');

$rm = static function (string $d) use (&$rm): void {
    foreach (glob($d . '/*') ?: [] as $p) is_dir($p) ? $rm($p) : @unlink($p);
    @rmdir($d);
};
$rm($rel);

if ($failures) {
    fwrite(STDERR, "FAIL: skin-feed-split-regression\n");
    foreach ($failures as $f) fwrite(STDERR, '  - ' . $f . "\n");
    exit(1);
}
echo "PASS: skin-feed-split-regression ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
