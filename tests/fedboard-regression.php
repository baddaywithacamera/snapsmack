<?php
/**
 * SNAPSMACK — FEDBOARD regression checks.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
$failures = [];

function fb_expect(bool $condition, string $message): void {
    global $failures;
    if (!$condition) $failures[] = $message;
}

$read = static fn(string $path): string => file_get_contents($root . '/' . $path) ?: '';
$constants = $read('core/constants.php');
$roster = $read('core/fedboard.php');
$api = $read('core/multisite-api.php');
$consumer = $read('sso.php');
$hub = $read('smack-multisite-sso.php');
$multisite = $read('smack-multisite.php');
$mesh = $read('core/mesh-helpers.php');
$pixel = $read('gateway.php');
$css = $read('assets/css/ss-pixel.css');
$js = $read('assets/js/ss-pixel.js');
$fediverse = $read('core/fediverse.php');
$help = $read('smack-help.php');
$migration = $read('migrations/migrate-fedboard-sso.sql');
$updater = $read('core/updater.php');
$webcron = $read('core/fediverse-webcron.php');
$cron = $read('cron-fediverse.php');

// FEDBOARD SSO shipped in 0.7.587 "TOP OF THE PILE". The original check pinned
// the literal version string, which re-broke on EVERY later release (588+ all
// failed here). What it actually guards is "this build carries at least 587",
// so compare, don't pin.
if (preg_match("/SNAPSMACK_VERSION_SHORT', '([^']+)'/", $constants, $fb_m)
    && preg_match('/^(\d+)\.(\d+)\.(\d+)/', $fb_m[1], $fb_v)) {
    $fb_at_least_587 = version_compare("{$fb_v[1]}.{$fb_v[2]}.{$fb_v[3]}", '0.7.587', '>=');
} else {
    $fb_at_least_587 = false;
}
fb_expect($fb_at_least_587, 'release must be version 0.7.587 or later (FEDBOARD SSO baseline)');
fb_expect(str_contains($migration, 'token_hash') && !str_contains($migration, '`token` VARCHAR'), 'migration must store only ticket hashes');
fb_expect(str_contains(strtolower($migration), "enum('admin','fedboard')"), 'tickets must bind an allowlisted destination');
fb_expect(str_contains($updater, "'migrate-fedboard-sso.sql'"), 'updater must apply the FEDBOARD migration');

fb_expect(str_contains($api, "['admin','fedboard']"), 'SSO API must allowlist destinations');
fb_expect(str_contains($api, "hash('sha256', \$token)"), 'SSO API must hash tickets at rest');
fb_expect(str_contains($api, 'INTERVAL 5 MINUTE'), 'SSO tickets must expire after five minutes');
fb_expect(str_contains($consumer, 'FOR UPDATE') && str_contains($consumer, 'DELETE FROM snap_multisite_sso_tokens'), 'ticket consumption must be atomic and single-use');
fb_expect(str_contains($consumer, "\$destination === 'fedboard' ? 'gateway.php' : 'smack-admin.php'"), 'server-bound destination must control the post-login page');
fb_expect(str_contains($consumer, 'session_regenerate_id(true)'), 'SSO login must rotate the session id');
fb_expect(substr_count($consumer . $hub, "Referrer-Policy: no-referrer") >= 2, 'ticket redirects must suppress referrers');

fb_expect(str_contains($hub, "hash_equals(fb_base_url((string)\$candidate['site_url']), \$fedboard_site)"), 'hub must match FEDBOARD targets against its roster');
fb_expect(str_contains($hub, "role='spoke' AND status='active' AND maintenance_mode=0"), 'hub must refuse inactive or maintenance targets');
fb_expect(str_contains($multisite, "csrf_url('smack-multisite-sso.php?sat="), 'ordinary Remote Login must retain CSRF protection');
fb_expect(str_contains($multisite, 'fedboard_sso_enabled'), 'heartbeat storage must retain spoke FEDBOARD consent');
fb_expect(str_contains($mesh, "'fedboard_sso_enabled'"), 'mesh roster must propagate FEDBOARD consent state');
fb_expect(str_contains($mesh, 'function ms_ensure_fedboard_columns')
    && str_contains($mesh, "'fediverse_enabled' =>")
    && str_contains($mesh, "'fedboard_sso_enabled' =>"),
    'partially migrated roster tables must self-heal required FEDBOARD columns');

fb_expect(str_contains($roster, 'strnatcasecmp'), 'FEDBOARD roster must sort names naturally and case-insensitively');
fb_expect(str_contains($roster, 'function fb_refresh_sparse_roster')
    && str_contains($roster, "fedboard_roster_pull_attempt")
    && str_contains($pixel, 'fb_refresh_sparse_roster($pdo, $sv_settings)'),
    'a sparse spoke roster must self-heal from the hub without depending exclusively on cron');
fb_expect(str_contains($webcron, 'fedboard_roster_pull_attempt')
    && strpos($webcron, 'fedboard_roster_pull_attempt') < strpos($webcron, "fediverse_enabled'] ?? '0'"),
    'web-cron must refresh FEDBOARD independently of FEDIVERSE delivery');
fb_expect(strpos($cron, 'ms_spoke_pull_roster') < strpos($cron, 'if (!sv_enabled($settings))'),
    'CLI cron must refresh FEDBOARD before its FEDIVERSE enabled guard');
fb_expect(str_contains($mesh, 'fedboard_roster_pull_last_success') && str_contains($mesh, 'fedboard_roster_pull_error'),
    'roster pulls must expose their last success and failure reason');
fb_expect(str_contains($roster, "version_compare(\$version, '0.7.547', '>=')"), 'older fleet members must remain visible but unavailable');
fb_expect(str_contains($pixel, 'aria-current="page"') && str_contains($pixel, 'fb-cursor'), 'active site must be identified accessibly and visually');
fb_expect(!str_contains($pixel, 'target="_blank"'), 'FEDBOARD page must keep switching in the same tab');
fb_expect(str_contains($css, 'prefers-reduced-motion: reduce'), 'cursor must respect reduced-motion preferences');
fb_expect(str_contains($css, '.sx-nav a{ cursor:pointer; }'), 'FEDIVERSE navigation must show the link pointer on hover');
fb_expect(str_contains($js, 'fedboard-help-dismissed'), 'first-use FEDBOARD guidance must be dismissible');
fb_expect(str_contains($fediverse, "foreach (['uri', 'url'] as \$key)"), 'remote account mapping must prefer the ActivityPub actor URI and fall back to the profile URL');
fb_expect(substr_count($fediverse, "'id'     => \$actor_id") >= 3, 'all remote photo timelines must expose a usable actor id for Like and Comment actions');
fb_expect(str_contains($fediverse, 'sv_client_plain_text'), 'remote captions must decode HTML entities before client-side escaping');
fb_expect(str_contains($pixel, 'href="?panel=home"') && str_contains($pixel, 'href="?panel=profile"'), 'FEDIVERSE navigation must remain keyboard accessible without JavaScript');
fb_expect(str_contains($pixel, 'href="privacy-policy.php"') && !str_contains($pixel, '<a href="#">Privacy</a>'), 'FEDIVERSE footer must not contain dead privacy links');
fb_expect(!str_contains($js, 'sx-book'), 'FEDIVERSE must not show a non-functional bookmark control');
fb_expect(str_contains($help, "\$help_topics['fedboard']") && str_contains($help, 'RETURN TO FEDBOARD'), 'FEDBOARD help must ship with a return path');

if ($failures) {
    foreach ($failures as $failure) fwrite(STDERR, "FAIL: {$failure}\n");
    exit(1);
}

echo "PASS: FEDBOARD regression suite\n";
// ===== SNAPSMACK EOF =====
