<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * Independent sites can share one domain, one per folder. The Fediverse code
 * must tell them apart by site, never by domain.
 *
 * Runs the real functions, lifted out of their files, against sqlite.
 */
$root = dirname(__DIR__);
$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) $fails++;
};
$lift = static function (string $file, array $names) use ($root): void {
    $source = str_replace("\r\n", "\n", (string)file_get_contents($root . '/' . $file));
    foreach ($names as $name) {
        if (!preg_match('/^function ' . $name . '\([^\n]*(?:\}$|\n.*?^\}$)/ms', $source, $m)) throw new RuntimeException("missing {$name}");
        eval($m[0]);
    }
};
$GLOBALS['queued'] = [];
function sv_queue_delivery(PDO $pdo, string $inbox, string $json, ?string $dedupe = null): int { $GLOBALS['queued'][] = $inbox; return 1; }
define('BASE_URL', 'https://unused.invalid/');
$lift('core/fediverse.php', ['sv_base', 'sv_site_relative', 'sv_url_is_ours', 'sv_resolve_target', 'sv_follower_inboxes', 'sv_forward_to_followers']);
$lift('core/fediverse-admin-shared.php', ['sc_fleet_alias_holder']);

$top   = ['site_url' => 'https://example.com/'];
$alice = ['site_url' => 'https://example.com/alice'];

echo "Whose photograph an address names\n";
foreach ([
    ['https://example.com/alice/ap/note/i/388', $alice, true,  'a folder site knows its own'],
    ['https://example.com/bob/ap/note/i/388',   $alice, false, 'a folder site refuses its neighbour\'s'],
    ['https://example.com/alice2/ap/note/i/388', $alice, false, 'a folder whose name only starts the same is refused'],
    ['https://example.com/ap/note/i/388',       $alice, false, 'a folder site refuses the top site\'s'],
    ['https://example.com/ap/note/i/388',       $top,   true,  'the top site knows its own'],
    ['https://example.com/alice/ap/note/i/388', $top,   false, 'the top site refuses a folder site\'s'],
    ['https://example.com/alice/my-photo',      $top,   false, 'the top site refuses a folder site\'s page'],
    ['https://example.com/my-photo/',           $top,   true,  'the top site knows its own page'],
    ['https://EXAMPLE.com/ap/note/p/5~2',       $top,   true,  'the domain ignores case, and a later generation still counts'],
    ['https://example.com/alice/fediverse.php?ap=note&id=4', $alice, true, 'an old-style address still counts'],
    ['https://elsewhere.example/ap/note/i/388', $top,   false, 'another domain is refused'],
    ['https://example.com:8443/alice/ap/note/i/388', $alice, false, 'the same folder on another port is another site'],
    ['https://example.com:443/alice/ap/note/i/388', $alice, true, 'the usual port written out is the same site'],
    ['http://example.com/alice/ap/note/i/388', $alice, true, 'an address from before the site moved to https still counts'],
    ['',                                        $top,   false, 'an empty address is refused'],
] as [$url, $settings, $want, $what]) $check($what, sv_url_is_ours($url, $settings) === $want);

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE snap_images (id INTEGER, post_id INTEGER, img_slug TEXT)");
$pdo->exec("INSERT INTO snap_images VALUES (7, 0, 'my-photo')");
$pdo->exec("CREATE TABLE snap_ap_followers (inbox_url TEXT, shared_inbox_url TEXT, is_active INTEGER)");
$check('a like on a folder site\'s page finds the photograph', sv_resolve_target('https://example.com/alice/my-photo', $pdo) === ['type' => 'image', 'id' => 7]);
$check('a like on a top site\'s page finds the photograph', sv_resolve_target('https://example.com/my-photo', $pdo) === ['type' => 'image', 'id' => 7]);
$check('an actor address is not a photograph', sv_resolve_target('https://example.com/alice/ap/my-photo', $pdo) === null);

echo "Who gets a forwarded reply\n";
foreach ([
    ['https://example.com/alice/ap/inbox', 'https://example.com/alice/ap/inbox'],
    ['https://example.com/bob/ap/inbox',   'https://example.com/bob/ap/inbox'],
    ['https://social.example/users/x/inbox', 'https://social.example/inbox'],
] as $r) $pdo->prepare('INSERT INTO snap_ap_followers VALUES (?,?,1)')->execute($r);
$forward = static function (string $actor, array $doc) use ($pdo): array {
    $GLOBALS['queued'] = [];
    sv_forward_to_followers($pdo, ['object' => ['id' => $actor . '/note/1']], $actor, $doc);
    sort($GLOBALS['queued']);
    return $GLOBALS['queued'];
};
$doc = ['inbox' => 'https://example.com/alice/ap/inbox', 'endpoints' => ['sharedInbox' => 'https://example.com/alice/ap/inbox']];
$check('a reply from alice reaches the neighbour bob, and not alice',
    $forward('https://example.com/alice/ap/actor', $doc) === ['https://example.com/bob/ap/inbox', 'https://social.example/inbox']);
$doc = ['inbox' => 'https://social.example/users/y/inbox', 'endpoints' => ['sharedInbox' => 'https://social.example/inbox']];
$check('a reply from a shared server is not sent back to it',
    $forward('https://social.example/users/y', $doc) === ['https://example.com/alice/ap/inbox', 'https://example.com/bob/ap/inbox']);
$check('with no known inbox the sender\'s domain is skipped, as before',
    $forward('https://social.example/users/y', []) === ['https://example.com/alice/ap/inbox', 'https://example.com/bob/ap/inbox']);

echo "Who holds a relay name\n";
$check('a site holding its own name is no clash', sc_fleet_alias_holder('https://example.com/alice/ap/actor', 'https://example.com/alice/') === '');
$check('a neighbour holding it is a clash, and is named', sc_fleet_alias_holder('https://example.com/bob/ap/actor', 'https://example.com/alice/') === 'example.com/bob');
$check('the top site holding it is a clash', sc_fleet_alias_holder('https://example.com/ap/actor', 'https://example.com/alice') === 'example.com');
$check('a folder site holding the top site\'s name is a clash', sc_fleet_alias_holder('https://example.com/alice/ap/actor', 'https://example.com') === 'example.com/alice');
$check('the same folder on another port is a clash, and the port is shown', sc_fleet_alias_holder('https://example.com:8443/alice/ap/actor', 'https://example.com/alice') === 'example.com:8443/alice');
$check('another domain holding it is a clash', sc_fleet_alias_holder('https://elsewhere.example/ap/actor', 'https://example.com/') === 'elsewhere.example');

echo ($fails ? "FAIL: {$fails} check(s)" : 'PASS: sites that share a domain are told apart') . "\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
