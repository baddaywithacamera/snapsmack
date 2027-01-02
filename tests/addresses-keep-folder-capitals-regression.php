<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2263. A site or account address is saved and compared with its domain in small
 * letters and its folder exactly as given, so /Alice and /alice stay two sites.
 * The functions are run, on SQLite where they need a database.
 * NOT COVERED: real MariaDB, whose address columns still ignore capitals.
 */

error_reporting(E_ALL & ~E_DEPRECATED);   // sqliteCreateFunction
$root = dirname(__DIR__);
$fails = 0;
$check = static function (string $what, $want, $saw) use (&$fails): void {
    $ok = $want === $saw;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok ? '' : "\n          want: " . json_encode($want) . "\n          saw:  " . json_encode($saw)) . "\n";
    if (!$ok) $fails++;
};
/** One function out of a file that cannot be loaded whole here. */
$lift = static function (string $file, string ...$names) use ($root): void {
    $src = str_replace("\r\n", "\n", (string)file_get_contents("{$root}/{$file}"));
    foreach ($names as $name) {
        if (!preg_match("/^function {$name}\\(.*?^\\}/ms", $src, $m)) { echo "FAIL: {$name} is not in {$file}\n"; exit(1); }
        eval(str_replace('__DIR__', var_export(dirname("{$root}/{$file}"), true), $m[0]));
    }
};
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', 'test');
require_once $root . '/core/site-list.php';
require_once $root . '/core/fedboard.php';
require_once $root . '/core/blogroll-push.php';
require_once $root . '/core/blogroll-groups.php';

foreach ([
    'HTTPS://Shared.Example/Alice/ap/actor' => 'https://shared.example/Alice/ap/actor',
    'https://shared.example/Alice/?A=B#C'   => 'https://shared.example/Alice/?A=B#C',
    'https://Shared.Example:8443/Alice'     => 'https://shared.example:8443/Alice',
    'https://Name:Pass@Shared.Example/A'    => 'https://Name:Pass@shared.example/A',
    'https://Shared.Example?Q=1'            => 'https://shared.example?Q=1',
    'acct:Alice@Shared.Example'             => 'acct:Alice@Shared.Example',
    ''                                      => '',
] as $given => $want) $check("address: {$given}", $want, snap_site_list_address($given));

// ── What another server sends ───────────────────────────────────────────────
$raw = 'https://Shared.Example/Alice/ap/actor';
$one = 'https://shared.example/Alice/ap/actor';
$post = 'https://Shared.Example/Alice/ap/note/i/Ab1';
$doc = snap_site_list_accounts(['id' => $raw, 'type' => 'Person', 'inbox' => 'https://Shared.Example/Alice/ap/inbox',
    'publicKey' => ['id' => $raw . '#main-key', 'owner' => $raw, 'publicKeyPem' => 'PEM']]);
$check('account document: its id', $one, $doc['id']);
$check('account document: the key still belongs to it', $doc['id'], $doc['publicKey']['owner']);
$check('account document: the key name is untouched, signatures name it', $raw . '#main-key', $doc['publicKey']['id']);
$spoof = snap_site_list_accounts(['id' => $one, 'inbox' => 'x', 'publicKey' => ['owner' => 'https://shared.example/alice/ap/actor']]);
$check("a neighbour's key is still not this account's", false, $spoof['id'] === $spoof['publicKey']['owner']);
$got = snap_site_list_accounts(['type' => 'Create', 'actor' => $raw, 'object' => ['id' => $post, 'type' => 'Note', 'attributedTo' => $raw]]);
$check('new post: who sent it', $one, $got['actor']);
$check('new post: who wrote it', $one, $got['object']['attributedTo']);
$check('new post: its own address is untouched', $post, $got['object']['id']);
$got = snap_site_list_accounts(['type' => 'Delete', 'actor' => $raw, 'object' => $raw]);
$check('account gone: still names itself', $got['actor'], $got['object']);
$got = snap_site_list_accounts(['type' => 'Delete', 'actor' => ['id' => $raw], 'object' => ['id' => $raw, 'type' => 'Tombstone']]);
$check('account gone, long form: still names itself', $got['actor']['id'], $got['object']['id']);
$got = snap_site_list_accounts(['type' => 'Undo', 'actor' => $raw, 'object' => ['type' => 'Follow', 'actor' => $raw, 'object' => 'https://Mine.Example/ap/actor']]);
$check('undo follow: the follower', $one, $got['object']['actor']);
$check('undo follow: our own address comes back as sent', 'https://Mine.Example/ap/actor', $got['object']['object']);
$got = snap_site_list_accounts(['id' => $post, 'attributedTo' => [$raw, ['id' => $raw, 'type' => 'Person']]]);
$check('several authors', [$one, ['id' => $one, 'type' => 'Person']], $got['attributedTo']);
$odd = ['actor' => 7, 'attributedTo' => null, 'object' => [], 'publicKey' => 'x'];
$check('odd values pass through', $odd, snap_site_list_accounts($odd));

// ── The hub's lists ─────────────────────────────────────────────────────────
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE snap_multisite_nodes (site_url, site_name, role, status, maintenance_mode DEFAULT 0, software_version DEFAULT '',
    fediverse_enabled DEFAULT 1, fedboard_sso_enabled DEFAULT 1, site_tagline, blogroll_desc)");
$pdo->exec("INSERT INTO snap_multisite_nodes (site_url, site_name, role, status) VALUES
    ('https://Shared.Example/Alice', 'A', 'spoke', 'active'), ('https://shared.example/alice', 'B', 'spoke', 'active')");
$urls = static fn(array $rows, string $column): array => array_column($rows, $column);
$roster = fb_roster($pdo, ['site_url' => 'https://hub.example/', 'site_name' => 'Z', 'multisite_role' => 'hub']);
$check('FEDBOARD lists both sites', ['https://shared.example/Alice', 'https://shared.example/alice', 'https://hub.example'], $urls($roster, 'site_url'));

$pdo->exec('CREATE TABLE snap_blogroll_cats (id, cat_name)');
$pdo->exec('CREATE TABLE snap_blogroll (peer_name, peer_url, peer_rss, peer_desc, cat_id)');
$pdo->exec("INSERT INTO snap_blogroll VALUES ('A', 'https://shared.example/Alice/', '', '', 0)");
$entries = blogroll_build_entries($pdo, ['blogroll_my_blogs_enabled' => '1']);
$check('the blogroll a hub sends adds only the missing site', ['https://shared.example/alice/', 'https://shared.example/Alice/'], $urls($entries, 'peer_url'));
$groups = snapsmack_blogroll_groups([['peer_url' => 'https://shared.example/Alice'], ['peer_url' => 'https://shared.example/alice'],
    ['peer_url' => 'https://Shared.Example/alice/']], []);
$check('the blogroll page shows both, each once', ['https://shared.example/Alice', 'https://shared.example/alice'], $urls($groups[0]['items'] ?? [], 'url'));

// ── The id a site checks in with ────────────────────────────────────────────
$lift('core/updater.php', '_updater_install_uid');
$id = static fn(string $address): string => substr(hash('sha256', $address), 0, 32);
$check('update check: no capitals, same id as before', $id('https://shared.example/alice'), _updater_install_uid('https://Shared.Example/alice/', ''));
$check('update check: a new folder site has its own id', $id('https://shared.example/Alice'), _updater_install_uid('https://shared.example/Alice/', ''));
$check('update check: a site already counted keeps its id', $id('https://shared.example/alice'), _updater_install_uid('https://shared.example/Alice/', $id('https://shared.example/alice')));

// ── Rows saved before this change, with capitals in the domain ──────────────
$GLOBALS['followed'] = $GLOBALS['withdrawn'] = [];
function sv_enabled(array $s): bool { return true; }
function sv_actor_url(array $s): string { return 'https://Mine.Example/ap/actor'; }
function sv_follow_actor(PDO $pdo, array $s, string $actor): array { $GLOBALS['followed'][] = $actor; return [true, '']; }
function sv_set_setting(PDO $pdo, array &$s, string $k, string $v): void {}
function sv_fetch_ap(string $url, ?array $s = null): ?array { return snap_site_list_accounts(['id' => $url, 'attributedTo' => $url === 'moved' ? 'https://other.example/a' : 'https://Shared.Example/Alice/ap/actor']); }
function sv_ingest_timeline(): void {}
function pc_reconcile_object(): void {}
function pc_enabled(array $s): bool { return true; }
function pc_ensure_tables(): void {}
function pc_activate_due_prompts(): void {}
function pc_withdraw_object(PDO $pdo, array $s, string $object, string $why): void { $GLOBALS['withdrawn'][] = $object; }
$pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'site');
foreach (['NOW', 'UTC_TIMESTAMP'] as $clock) $pdo->sqliteCreateFunction($clock, static fn(): string => gmdate('Y-m-d H:i:s'));
$pdo->exec("ATTACH ':memory:' AS information_schema");
$pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA, TABLE_NAME)');
$pdo->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME)');
$pdo->exec("INSERT INTO information_schema.TABLES VALUES ('site', 'snap_multisite_nodes')");
$pdo->exec('CREATE TABLE snap_ap_following (actor_url, state, followed_at)');
$pdo->exec("INSERT INTO snap_multisite_nodes (site_url, site_name, role, status) VALUES ('https://Mine.Example', 'M', 'hub', 'active')");
$pdo->exec("INSERT INTO snap_ap_following VALUES ('https://Shared.Example/Alice/ap/actor', 'accepted', '2026-01-01')");
$lift('core/fediverse.php', 'sv_reconcile_mesh_follows');
sv_reconcile_mesh_follows($pdo, [], 5);
$check('fleet follows: only the site not followed yet', ['https://shared.example/alice/ap/actor'], $GLOBALS['followed']);

$pdo->exec('CREATE TABLE pc_rounds (finalized_at, window_end, window_start, week_key)');
$pdo->exec("CREATE TABLE pc_admissions (id, object_id, actor_url, status DEFAULT 'active', last_checked_at, check_failures DEFAULT 0, boost_state)");
$pdo->exec("INSERT INTO pc_admissions (id, object_id, actor_url) VALUES (1, 'kept', 'https://Shared.Example/Alice/ap/actor'), (2, 'moved', 'https://Shared.Example/Alice/ap/actor')");
$lift('core/photochallenge.php', 'pc_cron_maintain');
$settings = [];
pc_cron_maintain($pdo, $settings, 10);
$check('photo challenge: an older entry is kept, a changed author is not', ['moved'], $GLOBALS['withdrawn']);

if ($fails) { fwrite(STDERR, "FAIL: {$fails} address checks.\n"); exit(1); }
echo "PASS: the domain ignores capitals, the folder does not.\n";
// ===== SNAPSMACK EOF =====
