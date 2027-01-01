<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * A block or allow entry can name one site on a shared domain, and an entry
 * that names only a domain still means everybody on it. The real functions of
 * all three programs run here against SQLite, with text columns that ignore
 * capitals, as MySQL's do. NOT COVERED: MySQL itself, real deliveries, and the
 * password and 2FA step in front of the challenge's own form.
 */
$root = dirname(__DIR__);
$fails = 0;
$check = static function (string $what, bool $ok, string $detail = '') use (&$fails): void {
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $detail === '' ? '' : " -- {$detail}") . "\n";
    if (!$ok) $fails++;
};
function sv_url_is_public(string $url): bool { return true; }
function sc_relay_claim_alias(...$x): void {}
function pc_set_participant_state(PDO $pdo, array $settings, string $actor, string $state): void { $GLOBALS['withdrawn'][] = $actor; }
function relay_db(): PDO { return $GLOBALS['db']; }
function pfd_db(): PDO { return $GLOBALS['db']; }
function relay_setting(string $k, string $d): string { return $GLOBALS['mode'] ?? $d; }
/** One function out of a file that cannot be loaded whole here. */
$lift = static function (string $file, string ...$names) use ($root): void {
    $src = str_replace("\r\n", "\n", (string)file_get_contents("{$root}/{$file}"));
    foreach ($names as $name) {
        if (!preg_match("/^function {$name}\\([^\n]*\\{[^\n]*\\}\$|^function {$name}\\(.*?^\\}/ms", $src, $m)) { echo "FAIL: {$name} is not in {$file}\n"; exit(1); }
        eval($m[0]);
    }
};
require_once "{$root}/core/site-list.php";
$copy = (string)file_get_contents("{$root}/core/site-list.php");
foreach (['projects/photoblogs-relay/lib', 'projects/photofri-day/lib'] as $dir) {
    $check("the copy in {$dir} is the same", file_get_contents("{$root}/{$dir}/site-list.php") === $copy);
}
$lift('core/smackcast-relay.php', 'sc_relay_list_covers', 'sc_relay_actor_blocked', 'sc_relay_source_may_relay', 'sc_relay_join');
$lift('core/photochallenge.php', 'pc_is_blocked', 'pc_block');
$lift('projects/photoblogs-relay/lib/relay.php', 'relay_domain_of', 'relay_list_covers', 'relay_is_blocked', 'relay_is_allowed', 'relay_set_state_for');
$lift('projects/photofri-day/lib/participants.php', 'pfd_is_blocked');

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['snap_relay_allowlist', 'snap_relay_blocklist', 'relay_allowlist', 'relay_blocklist', 'pfd_blocklist'] as $t) $db->exec("CREATE TABLE {$t} (domain TEXT COLLATE NOCASE, note TEXT)");
foreach (['snap_ap_blocks', 'pc_blocklist'] as $t) $db->exec("CREATE TABLE {$t} (kind TEXT, value TEXT COLLATE NOCASE, reason TEXT)");

$top = 'https://shared.example/ap/actor';
$alice = 'https://shared.example/alice/ap/actor';
$bob = 'https://shared.example/bob/ap/actor';
$old = 'https://shared.example/alice/fediverse.php?r=actor';
$masto = 'https://social.example/users/carol';

/** Every block list, as the program that owns it reads it. */
$lists = [
    'the CMS block list' => ["INSERT INTO snap_ap_blocks (kind, value) VALUES ('domain', ?)", static fn(string $a): bool => sc_relay_actor_blocked($db, $a), 'snap_ap_blocks'],
    "the CMS relay's block list" => ['INSERT INTO snap_relay_blocklist (domain) VALUES (?)', static fn(string $a): bool => !sc_relay_source_may_relay($db, $a), 'snap_relay_blocklist'],
    'the challenge block list' => ["INSERT INTO pc_blocklist (kind, value) VALUES ('domain', ?)", static fn(string $a): bool => pc_is_blocked($db, $a), 'pc_blocklist'],
    "the relay program's block list" => ['INSERT INTO relay_blocklist (domain) VALUES (?)', static fn(string $a): bool => relay_is_blocked($a), 'relay_blocklist'],
    "the relay program's allow list" => ['INSERT INTO relay_allowlist (domain) VALUES (?)', static fn(string $a): bool => relay_is_allowed($a), 'relay_allowlist'],
    'PHOTOFRI.DAY\'s block list' => ['INSERT INTO pfd_blocklist (domain) VALUES (?)', static fn(string $a): bool => pfd_is_blocked($a), 'pfd_blocklist'],
];
$cases = [
    // entry => [actors it covers, actors it does not]
    'shared.example' => [[$top, $alice, $bob, $old], [$masto, 'https://notshared.example/ap/actor']],
    'Shared.Example' => [[$top, $alice], [$masto]],
    'shared.example/alice' => [[$alice, $old, 'https://shared.example/%61lice/ap/actor', 'https://shared.example/bob/../alice/ap/actor', 'https://shared.example//alice/ap/actor'],
        [$top, $bob, 'https://shared.example/alice/gallery/ap/actor', 'https://shared.example/alice2/ap/actor', 'https://shared.example/Alice/ap/actor', 'https://shared.example/alice/../bob/ap/actor', 'https://shared.example:8443/alice/ap/actor']],
    'shared.example/alice/' => [[$alice], [$bob, $top]],
    'shared.example/' => [[$top], [$alice, $bob, $old]],
    // A second site inside Alice's folder is a different site.
    'shared.example/alice/gallery' => [['https://shared.example/alice/gallery/ap/actor'], [$alice, $top]],
    'http://shared.example:80/alice' => [[$alice], [$bob]],
    'https://shared.example:80/alice' => [['https://shared.example:80/alice/ap/actor'], [$alice]],
    'shared.example/a%2Fb' => [['https://shared.example/a%2fb/ap/actor'], ['https://shared.example/a/b/ap/actor']],
    'social.example/' => [[$masto], [$top]],
];
foreach ($lists as $name => [$insert, $covers, $table]) {
    foreach ($cases as $entry => [$yes, $no]) {
        $db->exec("DELETE FROM {$table}");
        $check("{$name}, empty: nobody", !$covers($alice));
        // The forms clean what an owner types; older entries were stored as they are.
        $db->prepare($insert)->execute([str_contains($entry, '://') ? snap_site_list_typed($entry) : $entry]);
        $wrong = array_merge(array_filter($yes, static fn($a) => !$covers($a)), array_filter($no, $covers));
        $check("{$name}: '{$entry}'", $wrong === [], implode(' ', $wrong));
    }
    $db->exec("DELETE FROM {$table}");
}

// Joining the CMS relay: the block wins, and being allowed is for one site.
$db->exec('CREATE TABLE snap_relay_subscribers (actor_url TEXT)');
$join = static function (string $actor) use ($db): string {
    try { return sc_relay_join($db, [], [], ['id' => $actor, 'inbox' => 'https://shared.example/inbox']); }
    catch (PDOException $e) { return 'stored'; }   // MySQL goes on to answer 'active'
};
$db->exec("INSERT INTO snap_relay_allowlist (domain) VALUES ('shared.example')");
$db->exec("INSERT INTO snap_relay_blocklist (domain) VALUES ('shared.example/alice')");
$check('a whole domain allowed, one site on it blocked: the block wins', $join($alice) === 'blocked' && in_array($join($bob), ['stored', 'active'], true));
$check('the allow list covers one site only', (static function () use ($db, $alice, $bob): bool {
    $db->exec("DELETE FROM snap_relay_allowlist"); $db->exec("INSERT INTO snap_relay_allowlist (domain) VALUES ('shared.example/bob')");
    return sc_relay_list_covers($db, 'snap_relay_allowlist', $bob) && !sc_relay_list_covers($db, 'snap_relay_allowlist', $alice);
})());

// What the buttons write, and what an owner types.
foreach ([[$alice, 'shared.example/alice'], [$top, 'shared.example/'], [$old, 'shared.example/alice'], [$masto, 'social.example/'],
    ['https://shared.example/ap/ap/actor', 'shared.example/ap'], ['', '']] as [$actor, $want]) {
    $got = snap_site_list_actor_site($actor);
    $check("the button for '{$actor}' names one site", $got === $want && ($want === '' || snap_site_list_covers([$got], snap_site_list_keys($actor))), $got);
}
foreach (['https://Blog.Example/Alice/' => 'blog.example/Alice', 'https://blog.example' => 'blog.example/', 'https://blog.example:8443/a' => 'blog.example:8443/a',
    'http://blog.example:80/a' => 'blog.example/a', 'http://blog.example:443/a' => 'blog.example:443/a', 'https://blog.example/a/api.php?x=1' => 'blog.example/a'] as $site => $want) {
    $check("the fleet join names {$site}", snap_site_list_entry($site) === $want, snap_site_list_entry($site));
}
foreach (['Example.com' => 'example.com', ' https://example.com/alice/ ' => 'example.com/alice', 'example.com/' => 'example.com/', 'https://example.com:443' => 'example.com',
    'http://example.com:443' => 'example.com:443', 'https://example.com/' => 'example.com/', 'two words' => '', '' => '', '/alice' => '',
    'example.com/' . str_repeat('a', 300) => ''] as $typed => $want) {
    $check('typed: ' . substr($typed, 0, 30), snap_site_list_typed((string)$typed) === $want, snap_site_list_typed((string)$typed));
}

// The lists, the site's own check and the desktop tools read one address the same way.
require_once "{$root}/core/api-site-scope.php";
$addresses = json_decode((string)file_get_contents("{$root}/tools/_shared/tests/fixtures/site-addresses.json"), true);
foreach (array_merge(array_column($addresses, 'address'), ['http://a.example:443/x', 'https://a.example:80/', 'https://a.example/a%2fb/', 'https://a.example/%7Ebob/Sub/']) as $address) {
    if (!str_contains($address, '/')) continue;   // a bare domain names no one site
    $check("one rule: {$address}", snap_site_list_entry($address) === snap_api_site_scope_site($address), snap_site_list_entry($address) . ' / ' . snap_api_site_scope_site($address));
}
$check('the shared addresses were read', count((array)$addresses) >= 17);
foreach ((array)$addresses as $a) {
    if (str_contains($a['address'], '/')) $check("shared value: {$a['case']}", snap_site_list_entry($a['address']) === $a['site_address'], snap_site_list_entry($a['address']));
}
foreach (['https://shared.example/x/../alice', 'shared.example//alice', 'shared.example/%2e%2e/alice/'] as $typed) {
    $check("a typed {$typed} blocks alice", snap_site_list_typed($typed) === 'shared.example/alice', snap_site_list_typed($typed));
}
$check('climbing above the top is the top site, not the whole domain', snap_site_list_typed('shared.example/../') === 'shared.example/');
$check('a broken port is no address', snap_site_list_typed('https://a.example:99999/x') === '' && snap_site_list_keys('https://a.example:port/ap/actor') === []);

// Blocking changes the members it covers, and nobody else.
$db->exec('CREATE TABLE pc_participants (actor_url TEXT)');
$db->exec('CREATE TABLE relay_subscribers (id INTEGER PRIMARY KEY, actor_url TEXT, state TEXT)');
foreach ([$top, $alice, $bob, $masto] as $a) {
    $db->prepare('INSERT INTO pc_participants VALUES (?)')->execute([$a]);
    $db->prepare("INSERT INTO relay_subscribers (actor_url, state) VALUES (?, 'pending')")->execute([$a]);
}
$state = static fn(): array => $db->query('SELECT state FROM relay_subscribers ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
relay_set_state_for('shared.example/alice', 'blocked');
$check('the relay blocks one member', $state() === ['pending', 'blocked', 'pending', 'pending'], implode(',', $state()));
relay_set_state_for('shared.example', 'active', 'pending');
$check('allowing a domain lets its waiting members in, not the blocked one', $state() === ['active', 'blocked', 'active', 'pending'], implode(',', $state()));
$form = (string)file_get_contents("{$root}/projects/photoblogs-relay/public/admin.php");
$check("both of the relay's block buttons send the exact site", substr_count($form, 'value="<?php echo htmlspecialchars(snap_site_list_actor_site($r[\'actor_url\'])); ?>"><button>BLOCK THIS SITE') === 2);
echo ($fails ? "FAIL: {$fails} check(s)" : 'PASS: an entry can name one site, and old entries still mean the whole domain') . "\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
