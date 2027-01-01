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
$expect($DEV === 'https://snapsmack.ca/releases/skins/tracks/registry-dev.json', 'the dev feed sits beside the stable one');
$expect(skin_registry_feed_urls('stable', '') === [$STABLE], 'a BORING site reads the stable feed only');
$expect(skin_registry_feed_urls('stable', $STABLE) === [$STABLE], 'the address install.php writes is not a custom feed');
$expect(skin_registry_feed_urls('stable', 'https://snapsmack.ca/skins/registry.json') === [$STABLE],
    'the pre-move address is not a custom feed');
$expect(skin_registry_feed_urls('dev', '') === [$STABLE, $DEV], 'a dev-track site reads stable, then dev');
$expect(skin_registry_feed_urls('dev', $STABLE) === [$STABLE, $DEV], 'a dev-track site with the written default still reads both');
$expect(skin_registry_feed_urls('dev', SKIN_REGISTRY_LEGACY_URL) === [$STABLE, $DEV], 'an existing install with the old built-in URL also reads both new feeds');
$expect(skin_registry_is_dev_package('https://snapsmack.ca/releases/skins/tracks/dev/beatbox-0.9.1D.zip'),
    'the real dev package directory is restricted');
$expect(skin_registry_is_dev_package('https://snapsmack.ca/releases/skins/tracks/dev/beatbox.zip?download=1')
    && !skin_registry_is_dev_package('https://snapsmack.ca/releases/skins/tracks/stable/beatbox-0.9.0.zip'),
    'the restriction distinguishes the dev path from a stable package');
$expect(skin_registry_is_stable_entry(['version' => '0.1.16', 'status' => 'beta'], 'telegram')
    && !skin_registry_is_stable_entry(['version' => '0.1.16D', 'status' => 'beta'], 'telegram')
    && !skin_registry_is_stable_entry(['version' => '0.1.16', 'status' => 'beta'], 'tilez'),
    'the phone exception keeps TELEGRAM upkeep without opening the gallery to beta or dev packages');
$expect(!skin_registry_core_compatible(['requires_snapsmack' => '0.7.1055'], '0.7.1053')
    && skin_registry_core_compatible(['requires_snapsmack' => '0.7.1055'], '0.7.1055'),
    'the stable CMS comparison enforces both sides of the minimum version');
$expect(skin_registry_is_stable_entry(['version' => '0.9.3']), 'an entry with no status is stable');
$expect(skin_registry_recovery_entry(['skins' => ['beatbox' => ['version' => '0.9.0']]], 'beatbox', '0.1.29', 0) === null,
    'Recover does not select the latest version when the installed version differs');
$exact = ['version' => '0.1.29', 'status' => 'beta'];
$expect(skin_registry_recovery_entry(['skins' => [['slug' => 'beatbox'] + $exact]], 'beatbox', '0.1.29', 0) === ['slug' => 'beatbox'] + $exact
    && skin_registry_recovery_entry(['skins' => ['beatbox' => $exact]], 'beatbox', '0.1.29', 1) === null,
    'Recover can select the same installed legacy beta but never a different epoch');
$expect(skin_registry_feed_urls('dev', $CUSTOM, true) === [$CUSTOM], 'where a caller honours it, a custom feed wins over the dev track');
$expect(skin_registry_feed_urls('stable', $CUSTOM, true) === [$CUSTOM], 'a stable caller that historically honoured a private feed still reads it');
$expect(skin_registry_feed_urls('stable', $DEV, true) === [$STABLE]
    && skin_registry_feed_urls('stable', 'https://snapsmack.ca/releases/skins/registry-dev.json', true) === [$STABLE],
    'current and legacy built-in development addresses still follow the site track');
$expect(skin_registry_feed_urls('stable', $CUSTOM, false) === [$STABLE], 'a caller that ignored custom feeds still ignores them (PM 20473)');
$expect(skin_registry_feed_urls('dev', $CUSTOM, false) === [$STABLE, $DEV], '...and on a dev-track site it reads both official feeds');
$expect(skin_registry_feed_urls('nonsense', '') === [$STABLE], 'an unknown track is stable');

// ── 2. The merge: whole entries, newer and installable only ─────────────────────
$e = static fn(string $v, array $extra = []): array => $extra + [
    'version' => $v, 'download_url' => 'https://snapsmack.ca/releases/skins/x-' . $v . '.zip',
    'signature' => 'sig-' . $v, 'status' => 'stable', 'name' => 'X ' . $v];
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
    && ($m['beatbox']['download_url'] ?? '') === $devUrl('0.1.28D') && ($m['beatbox']['feed'] ?? '') === 'dev'
    && ($m['beatbox']['stable_offer']['version'] ?? '') === '0.1.27'
    && ($m['beatbox']['dev_offer']['version'] ?? '') === '0.1.28D',
    'a newer dev entry replaces the stable one WHOLE while preserving both stable_offer and dev_offer');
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
$ownedFeed = ['skins' => ['mine' => $e('0.1.1D', ['status' => 'beta'])]];
$feeds = [$STABLE => $stable, $DEV => $dev, $CUSTOM => $ownedFeed];

$set(['update_track' => 'stable', 'skin_registry_url' => $STABLE]);
$calls = [];
$r = skin_registry_fetch_for_site($pdo, true, false, $fake);
$expect($calls === [[$STABLE, true, false]], 'a BORING site makes one fetch to stable with no fallback: ' . json_encode($calls));
$expect($r === $stable, 'a BORING site gets the stable feed untouched');
$feeds[$STABLE]['skins']['leak_beta'] = $e('0.1.0', ['status' => 'beta']);
$feeds[$STABLE]['skins']['leak_d'] = $e('0.1.0D', ['status' => 'stable']);
$r_filtered = skin_registry_fetch_for_site($pdo, true, true, $fake);
$expect(!isset($r_filtered['skins']['leak_beta']) && !isset($r_filtered['skins']['leak_d']),
    'a BORING site filters out beta and D-version entries even if present in the feed');
unset($feeds[$STABLE]['skins']['leak_beta'], $feeds[$STABLE]['skins']['leak_d']);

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

$feeds = [$STABLE => $stable, $DEV => $dev, $CUSTOM => $ownedFeed];
$set(['update_track' => 'dev', 'skin_registry_url' => $CUSTOM]);
$calls = [];
$r = skin_registry_fetch_for_site($pdo, true, true, $fake);
$expect($calls === [[$CUSTOM, true, true]] && $r === $ownedFeed,
    'a caller that honours custom feeds reads only the custom feed, with its fall-back, even on dev track');
$calls = [];
skin_registry_fetch_for_site($pdo, true, false, $fake);
$expect($calls === [[$STABLE, true, false], [$DEV, true, false]], 'a caller that ignores custom feeds reads the official ones');
$set(['update_track' => 'stable', 'skin_registry_url' => $CUSTOM]);
$calls = [];
$r = skin_registry_fetch_for_site($pdo, true, true, $fake);
$expect($calls === [[$CUSTOM, true, true]] && $r === $ownedFeed,
    'an existing stable custom-feed caller receives its original entries and fallback');
$set([]);
$calls = [];
skin_registry_fetch_for_site($pdo, false, false, $fake);
$expect($calls === [[$STABLE, false, false]], 'a site with no settings rows is BORING');
$calls = [];
skin_registry_fetch_for_site(null, false, false, $fake);
$expect($calls === [[$STABLE, false, false]], 'no database is BORING');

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
$expect(str_contains($code($src('core/updater.php')), "'notice' => (string)(\$remote['notice'] ?? '')"),
    'the updater\'s skin check carries a feed warning in its return array');
$expect(str_contains($code($src('core/updater.php')), "'notice' => (string)(\$remote['notice'] ?? \$remote['error'] ?? '')"),
    '...and on its early return when no skins came back (Muse 20485 #3)');
$expect(str_contains($code($src('smack-update.php')), "error_log('SnapSmack mobile skin repair: skin feed: '"),
    'the mobile-skin repair logs a feed warning (Muse 20485 #3)');

// ── 5b. Hub pushes pick each target's feed by ITS track (PM 20481) ──────────────
// The hub page's own closures, cut out of smack-multisite.php and run with the
// fake fetcher: a DEV-track hub, a BORING spoke and a BITCHIN' spoke.
$multiSrc = $src('smack-multisite.php');
$cutM = static function (string $from, string $to) use ($multiSrc, $expect): string {
    $a = strpos($multiSrc, $from);
    $b = $a === false ? false : strpos($multiSrc, $to, $a);
    $expect($a !== false && $b !== false, 'smack-multisite.php still holds the block starting ' . substr($from, 0, 40));
    return ($a === false || $b === false) ? '' : substr($multiSrc, $a, $b - $a);
};
$feeds = [$STABLE => $stable, $DEV => $dev];
$bulkBlock = $cutM('$bulk_feeds   = [];', '$bulk_registry = $bulk_feed_for(');
$bulk = (static function () use ($bulkBlock, $fake): array {
    $settings = ['update_track' => 'dev', 'skin_registry_url' => SKIN_REGISTRY_DEFAULT_URL];
    $skin_feed_fetch = $fake;
    eval($bulkBlock);
    return ['hub' => $bulk_feed_for($settings['update_track']), 'boring' => $bulk_feed_for('stable'),
            'bitchin' => $bulk_feed_for('dev'), 'unknown' => $bulk_feed_for('')];
})();
$expect(($bulk['boring']['beatbox']['version'] ?? '') === '0.1.27', 'bulk push: a BORING spoke of a dev hub is compared with and sent the STABLE package');
$expect(($bulk['unknown']['beatbox']['version'] ?? '') === '0.1.27', 'bulk push: a spoke with no or an unknown track gets stable');
$expect(($bulk['bitchin']['beatbox']['version'] ?? '') === '0.1.28D', 'bulk push: a BITCHIN\' spoke gets the dev package');
$expect(($bulk['hub']['beatbox']['version'] ?? '') === '0.1.28D', 'bulk push: the dev-track hub uses its own track');
$expect(substr_count($multiSrc, "\$spoke_registry = \$bulk_feed_for((string)(\$tn['update_track'] ?? 'stable'));") === 1
    && str_contains($multiSrc, "\$rskin = \$spoke_registry[\$slug] ?? null;"),
    'bulk push: each spoke in the loop is looked up in its own feed');

$nodeBlock = $cutM('$track_feeds = [];', "if (isset(\$_POST['push_skin_all'])) {");
$devUrlFn = $devUrl;
$devUrlFeed = $DEV;
$np = (static function () use ($nodeBlock, $fake, $devUrlFn, $devUrlFeed, $CUSTOM, $ownedFeed, &$feeds): array {
    $feedsRef = &$feeds;
    $settings = ['update_track' => 'dev', 'skin_registry_url' => ''];
    $skin_feed_fetch = $fake;
    $skin_slug = 'beatbox'; $download_url = 'https://posted.invalid/beatbox.zip'; $signature = 'posted-sig'; $download_size = 9;
    $push_pkg = ['skin_slug' => 'beatbox', 'version' => '0.1.27', 'version_epoch' => 0];
    $skin_want = ['version' => '0.1.27', 'version_epoch' => 0];
    eval($nodeBlock);
    $out = ['boring' => $node_package('stable'), 'bitchin' => $node_package('dev')];
    // The page builds the closure for ONE skin, so build it again for a skin no feed has.
    $skin_slug = 'not-in-any-feed';
    eval($nodeBlock);
    $out['missing'] = $node_package('dev');
    $out['missing_stable'] = $node_package('stable');
    $out['want_dev'] = $want_for($out['bitchin']);
    // Muse 20498: never across tracks. A skin that exists ONLY in the dev feed,
    // posted with its dev package, to a stable target.
    $skin_slug = 'newskin'; $download_url = $devUrlFn('0.1.0D'); $signature = 'dev-only-sig';
    eval($nodeBlock);
    $out['devonly_boring']  = $node_package('stable');
    $out['devonly_bitchin'] = $node_package('dev');
    // The stable feed cannot be read, or comes back empty: a stable target gets nothing.
    $skin_slug = 'beatbox'; $download_url = 'https://posted.invalid/beatbox.zip'; $signature = 'posted-sig';
    $feedsNow = $feedsRef;
    $feedsRef = [$devUrlFeed => $feedsNow[$devUrlFeed]];
    eval($nodeBlock);
    $out['nostable_boring'] = $node_package('stable');
    $feedsRef = [SKIN_REGISTRY_DEFAULT_URL => ['skins' => []], $devUrlFeed => $feedsNow[$devUrlFeed]];
    eval($nodeBlock);
    $out['emptystable_boring'] = $node_package('stable');
    $settings['skin_registry_url'] = $CUSTOM;
    $feedsRef = [$CUSTOM => $ownedFeed];
    $skin_slug = 'mine';
    eval($nodeBlock);
    $out['custom_boring'] = $node_package('stable');
    $skin_slug = 'not-in-private-feed';
    $download_url = $devUrlFn('0.1.0D');
    eval($nodeBlock);
    $out['custom_fallback'] = $node_package('stable');
    $feedsRef = $feedsNow;
    return $out;
})();
$expect(($np['boring']['pkg']['version'] ?? '') === '0.1.27' && str_contains($np['boring']['download_url'], '/releases/skins/x-0.1.27'),
    'single push: a BORING spoke is sent the stable package, even from a dev hub');
$expect(($np['bitchin']['pkg']['version'] ?? '') === '0.1.28D' && $np['bitchin']['signature'] === 'dev-sig'
    && str_contains($np['bitchin']['download_url'], '/releases/skins/dev/'), 'single push: a BITCHIN\' spoke is sent the dev package, with its own signature');
$expect($np['missing']['download_url'] === 'https://posted.invalid/beatbox.zip' && $np['missing']['signature'] === 'posted-sig',
    'single push: a skin no feed lists falls back to the package the page posted');
$expect(($np['missing_stable']['download_url'] ?? '') === 'https://posted.invalid/beatbox.zip',
    'single push: a stable package in no feed still falls back to the posted one for a stable target');
$expect(isset($np['devonly_boring']['refuse']) && !isset($np['devonly_boring']['download_url']),
    'single push: a skin that exists only as a DEV package is never sent to a BORING spoke (Muse 20498)');
$expect(($np['devonly_bitchin']['pkg']['version'] ?? '') === '0.1.0D', '...while a BITCHIN\' spoke does get it');
$expect(isset($np['nostable_boring']['refuse']) && isset($np['emptystable_boring']['refuse']),
    'single push: when the stable list cannot be read or is empty, a BORING spoke is sent nothing (Muse 20498)');
$expect(($np['custom_boring']['pkg']['version'] ?? '') === '0.1.1D',
    'single push: a site with the existing private-feed override keeps the private package');
$expect(($np['custom_fallback']['download_url'] ?? '') === $devUrlFn('0.1.0D'),
    'single push: a private feed still permits the previously posted fallback');
$expect(str_contains($multiSrc, "if (isset(\$np['refuse'])) {") && str_contains($multiSrc, "if (isset(\$hub_np['refuse'])) {"),
    'single push: a refusal stops the send, for each spoke and for the hub');
$expect(($np['want_dev']['version'] ?? '') === '0.1.28D', 'single push: "already up to date" is judged against that target\'s own package');
$expect(str_contains($multiSrc, "\$np = \$node_package((string)(\$tn['update_track'] ?? 'stable'));")
    && str_contains($multiSrc, "'download_url' => \$np['download_url'], 'signature' => \$np['signature']")
    && str_contains($multiSrc, "\$push_verify(\$reply, \$np['pkg'])"),
    'single push: each spoke is sent, and verified against, its own package');
$expect(str_contains($multiSrc, "\$hub_np  = \$node_package((string)(\$settings['update_track'] ?? 'stable'));")
    && str_contains($multiSrc, "], \$hub_np['pkg']);"), 'single push: the hub installs and verifies its own track\'s package');
$expect(str_contains($multiSrc, "\$reg    = \$registry_for_node[\$slug] ?? null;"),
    'the fleet board badges each spoke against its own track\'s feed');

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
@mkdir($rel . '/skins/tracks/dev', 0777, true);
if (!defined('RELEASES_DIR')) define('RELEASES_DIR', $rel);
if (!defined('RELEASES_URL')) define('RELEASES_URL', 'https://snapsmack.ca/releases');

$runFeed = static function (array $post, array $get = []) use ($feedBlock): array {
    $_POST = $post; $_GET = $get;
    eval($feedBlock);
    return compact('feed', 'feed_dir', 'feed_url', 'registry_path');
};
$sf = $runFeed([]);
$expect($sf['feed'] === 'stable' && $sf['registry_path'] === $rel . '/skins/tracks/registry.json' && $sf['feed_dir'] === $rel . '/skins/tracks',
    'the packager defaults to the new stable feed');
$df = $runFeed(['feed' => 'development']);
$expect($df['feed'] === 'dev' && $df['registry_path'] === $rel . '/skins/tracks/registry-dev.json' && $df['feed_dir'] === $rel . '/skins/tracks/dev',
    'the dev feed writes registry-dev.json and keeps its packages in skins/tracks/dev/');
$expect($runFeed(['feed' => '../x'])['feed'] === 'stable' && $runFeed(['feed' => 'dev'])['feed'] === 'stable'
    && $runFeed([], ['feed' => 'development'])['feed'] === 'dev',
    'only the word development selects the dev feed; the page link (?feed=development) works too');

$zipName = 'beatbox-0.1.28D.zip';
$z = (static function (string $feed_dir, string $feed_url, string $zip_name) use ($zipLines): array {
    eval($zipLines);
    return [$zip_path, $download_url];
})($df['feed_dir'], $df['feed_url'], $zipName);
$expect($z[0] === $rel . '/skins/tracks/dev/' . $zipName, 'a dev package is written into skins/tracks/dev/');
$expect(str_contains($page, "Output: <code><?php echo htmlspecialchars(\$feed_dir . '/'); ?></code>"),
    'the packager\'s Output line names the folder of the feed being published (Muse 20498 #3)');
$expect(str_starts_with($z[1], 'https://snapsmack.ca/releases/skins/tracks/dev/'), 'a dev entry\'s download_url points into releases/skins/tracks/dev/: ' . $z[1]);
$expect(str_starts_with($z[1], dirname($df['feed_url']) . '/dev/'), 'the dev asset URL is beside the new stable asset directory');

// Delete from the DEV feed when both feeds hold a same-named zip.
file_put_contents($rel . '/skins/tracks/beatbox-0.1.27.zip', 'STABLE ZIP');
file_put_contents($rel . '/skins/tracks/dev/beatbox-0.1.27.zip', 'DEV ZIP');
$stableJson = json_encode(['registry_version' => 1, 'skins' => ['beatbox' => ['version' => '0.1.27',
    'download_url' => 'https://snapsmack.ca/releases/skins/tracks/beatbox-0.1.27.zip']]]);
file_put_contents($rel . '/skins/tracks/registry.json', $stableJson);
$devReg = ['registry_version' => 1, 'generated' => '', 'skins' => ['beatbox' => ['version' => '0.1.27',
    'download_url' => 'https://snapsmack.ca/releases/skins/tracks/dev/beatbox-0.1.27.zip']]];
file_put_contents($rel . '/skins/tracks/registry-dev.json', json_encode($devReg));
(static function () use ($delBlock, $df, $devReg): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['delete_skin' => '1', 'slug' => 'beatbox', 'feed' => 'development'];
    $feed_dir = $df['feed_dir']; $registry_path = $df['registry_path']; $existing_registry = $devReg;
    eval($delBlock . ' }');
})();
$expect(!is_file($rel . '/skins/tracks/dev/beatbox-0.1.27.zip'), 'a dev delete removes the dev zip');
$expect(is_file($rel . '/skins/tracks/beatbox-0.1.27.zip') && file_get_contents($rel . '/skins/tracks/beatbox-0.1.27.zip') === 'STABLE ZIP',
    'a dev delete leaves the same-named STABLE zip untouched');
$expect(file_get_contents($rel . '/skins/tracks/registry.json') === $stableJson, 'a dev delete leaves registry.json byte-identical');
$after = json_decode((string)file_get_contents($rel . '/skins/tracks/registry-dev.json'), true);
$expect(is_array($after) && !isset($after['skins']['beatbox']), 'the dev delete removes the entry from registry-dev.json');

// A dev publish removes no previous package; a stable publish removes the one it replaces.
$prevBlock = $cut('// Only the STABLE feed removes', "\$existing_registry['skins'][\$slug] = [");
$prev = static function (string $feed) use ($prevBlock, $rel): array {
    $slug = 'beatbox'; $published_version = '0.1.27'; $previous_zips = [];
    $zip_path = $rel . ($feed === 'dev' ? '/skins/tracks/dev/' : '/skins/tracks/') . 'beatbox-0.1.28.zip';
    eval($prevBlock);
    return $previous_zips;
};
$expect($prev('dev') === [], 'a dev publish deletes nothing: no previous dev zip is queued for removal (PM 20488)');
$expect($prev('stable') === [$rel . '/skins/tracks/beatbox-0.1.27.zip'], 'a stable publish still removes the stable package it replaces, and only that');

$prune = $cut("if (\$_SERVER['REQUEST_METHOD'] === 'POST' && isset(\$_POST['prune_old_packages']))", 'foreach (glob(');
$expect(str_contains($prune, "\$tracks_dir . '/'") && !str_contains($prune, 'feed_dir'),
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
