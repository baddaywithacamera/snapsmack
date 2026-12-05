<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

/**
 * SS-1800: peers A to Z, the owner's own fleet LAST, on BOTH blogroll builders.
 *
 * Sean, 5 Dec 2026: "alphabetical is fine for blogroll but the fleet blogs
 * should go at the bottom. featuring your own fleet is incidental to
 * promoting peers. don't be greedy."
 *
 * The fault, measured live on someshitifound (STANLEY): FRIENDS AND FAMILY,
 * INSPIRATION, MY BLOGS, WHAT BLOGGING SHOULD BE -- plain A to Z. STANLEY and
 * ALFRED build /blogroll in core/smacktalk-public-controller.php, which had no
 * order at all; photoblog skins use core/public-controller.php, which only
 * moved a group named by blogroll_my_blogs_cat (Codex 13080/13082).
 *
 * Executed here against a real PDO: the SAME rows through BOTH real
 * controllers must give the SAME order.
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/public-repository.php';
require_once $root . '/core/public-controller.php';
require_once $root . '/core/smacktalk-public-controller.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

/** @param array<int,array{0:string,1:string}> $peers [name, category] */
function fl_pdo(array $peers): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE snap_blogroll_cats (id INTEGER PRIMARY KEY AUTOINCREMENT, cat_name TEXT)');
    $pdo->exec('CREATE TABLE snap_blogroll (id INTEGER PRIMARY KEY AUTOINCREMENT, peer_name TEXT, peer_url TEXT,
        peer_desc TEXT, peer_rss TEXT, cat_id INTEGER NOT NULL DEFAULT 0, sort_order INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, content TEXT, image_asset TEXT,
        image_size TEXT, image_align TEXT, image_shadow TEXT, menu_order INTEGER, created_at TEXT, is_active INTEGER)');
    $cats = [];
    foreach ($peers as $i => $p) {
        if ($p[1] !== '' && !isset($cats[$p[1]])) {
            $pdo->prepare('INSERT INTO snap_blogroll_cats (cat_name) VALUES (?)')->execute([$p[1]]);
            $cats[$p[1]] = (int)$pdo->lastInsertId();
        }
        $pdo->prepare('INSERT INTO snap_blogroll (peer_name,peer_url,peer_desc,peer_rss,cat_id) VALUES (?,?,?,?,?)')
            ->execute([$p[0], 'https://peer' . $i . '.test/', '', '', $p[1] === '' ? 0 : $cats[$p[1]]]);
    }
    return $pdo;
}
$labels = static fn(array $groups): array => array_map(static fn(array $g): string => (string)$g['label'], $groups);
$photoblog = static fn(array $peers, array $settings): array => $labels(
    snapsmack_public_controller(new SnapPublicRepository(fl_pdo($peers)), ['route' => 'blogroll'], $settings)['blogroll_groups'] ?? []);
$smacktalk = static fn(array $peers, array $settings): array => $labels(
    snapsmack_smacktalk_blogroll(fl_pdo($peers), $settings)['blogroll_groups'] ?? []);

// someshitifound's four headings, as served live on 5 Dec.
$ssif = [['Fam', 'FRIENDS AND FAMILY'], ['Insp', 'INSPIRATION'], ['Mine A', 'MY BLOGS'], ['Mine B', 'MY BLOGS'], ['Peer', 'WHAT BLOGGING SHOULD BE']];
$want = ['FRIENDS AND FAMILY', 'INSPIRATION', 'WHAT BLOGGING SHOULD BE', 'MY BLOGS'];
$check($smacktalk($ssif, []) === $want, 'THE FAULT, SMACKTALK (STANLEY, ALFRED): MY BLOGS last with no setting (' . implode(', ', $smacktalk($ssif, [])) . ')');
$check($photoblog($ssif, []) === $want, 'THE FAULT, PHOTOBLOG: MY BLOGS last with no setting (' . implode(', ', $photoblog($ssif, [])) . ')');

// November's configured name still works, on both.
$custom = [['Ant', 'Antiques'], ['Mine', 'Mine renamed'], ['Zed', 'ZULU INDEPENDENT']];
$check($smacktalk($custom, ['blogroll_my_blogs_cat' => 'Mine renamed']) === ['Antiques', 'ZULU INDEPENDENT', 'Mine renamed'],
    'SMACKTALK: a custom owner name set in blogroll_my_blogs_cat goes last (Codex 13082 case)');
$check($photoblog($custom, ['blogroll_my_blogs_cat' => 'Mine renamed']) === ['Antiques', 'ZULU INDEPENDENT', 'Mine renamed'],
    'PHOTOBLOG: the same custom owner name goes last');
$check($smacktalk($custom, []) === ['Antiques', 'Mine renamed', 'ZULU INDEPENDENT'],
    'without the setting, a custom name is not guessed at: plain A to Z');

// July's other two names, and THE NETWORK made from a domain-shaped category.
$network = [['Ant', 'Antiques'], ['Hubbed', 'foundtextures.ca'], ['Sites', 'My Sites'], ['Zed', 'Zines']];
$check($smacktalk($network, []) === ['Antiques', 'Zines', 'My Sites', 'THE NETWORK']
    && $photoblog($network, []) === ['Antiques', 'Zines', 'My Sites', 'THE NETWORK'],
    'MY SITES and THE NETWORK (from a domain-shaped hub category) also go last, both builders');

// Peers are A to Z by name, whatever order the query hands them over in.
$mixed = [['z', 'zines'], ['a', 'Antiques'], ['m', 'my blogs'], ['b', 'Birds']];
$check($smacktalk($mixed, []) === ['Antiques', 'Birds', 'zines', 'my blogs'],
    'peer groups are A to Z ignoring case; the own group is last');

// Groups stay whole and the flag rides along.
$groups = snapsmack_smacktalk_blogroll(fl_pdo($ssif), [])['blogroll_groups'];
$mine = end($groups);
$check(($mine['is_own'] ?? null) === true && count($mine['items'] ?? []) === 2
    && ($groups[0]['is_own'] ?? null) === false,
    'the moved group keeps both sites, and every group says whether it is the owner\'s');

// One function, so the two cannot drift again.
$strip = static fn(string $f): string => (string)preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string)file_get_contents($root . '/' . $f));
$check(str_contains($strip('core/public-controller.php'), 'snapsmack_blogroll_groups($repository->blogrollPeers(), $settings)')
    && str_contains($strip('core/smacktalk-public-controller.php'), 'snapsmack_blogroll_groups($rows, $settings)')
    && str_contains($strip('core/smacktalk-public-controller.php'), 'snapsmack_smacktalk_blogroll($pdo, $settings)'),
    'both controllers call the one shared function, with the site settings');

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
