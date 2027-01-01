<?php
/*
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be: // ===== SNAPSMACK EOF =====
 */
/**
 * Mutual-auth A1 (SECAUDIT 054): a Bearer WRITE that names a different site is
 * refused; reads never are; the check is dark unless api_site_scope is set.
 * Runs core/api-site-scope.php against a stub PDO with the throw hook.
 *
 *   php tests/api-site-scope-regression.php      (exit 0 = pass)
 */
declare(strict_types=1);

define('SNAP_SCOPE_THROW', true);
$root = dirname(__DIR__);
require_once $root . '/core/api-site-scope.php';

class _ScopeStmt { public function __construct(private $v) {} public function fetchColumn() { return $this->v; } }
class _ScopePdo extends PDO {
    public array $settings = [];
    public function __construct() {}
    #[\ReturnTypeWillChange]
    public function query(string $sql, ...$a) {
        if (preg_match("/setting_key='(\\w+)'/", $sql, $m)) return new _ScopeStmt($this->settings[$m[1]] ?? '');
        return new _ScopeStmt('');
    }
}

$fail = 0;
function st(bool $ok, string $name): void { global $fail; echo ($ok ? "PASS " : "FAIL ") . $name . "\n"; if (!$ok) $fail++; }

/** null = passed silently; array = the refusal body. */
function run(array $settings, string $method, ?string $auth, ?string $declared): ?array {
    $pdo = new _ScopePdo(); $pdo->settings = $settings;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_HOST'] = 'fallback.example';
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_SNAP_SITE']);
    if ($auth !== null) $_SERVER['HTTP_AUTHORIZATION'] = $auth;
    if ($declared !== null) $_SERVER['HTTP_X_SNAP_SITE'] = $declared;
    try { snap_api_site_scope_check($pdo); return null; }
    catch (RuntimeException $e) { return json_decode($e->getMessage(), true); }
}

$own = ['site_url' => 'https://pixhellated.ca/'];
$B = 'Bearer ' . str_repeat('a', 64);

st(run($own + ['api_site_scope' => ''], 'POST', $B, 'other.example') === null,
   'dark by default: mismatch is ignored when api_site_scope is unset');
st(run($own + ['api_site_scope' => 'off'], 'POST', $B, 'other.example') === null,
   'off: mismatch is ignored');
st(run($own + ['api_site_scope' => 'enforce'], 'GET', $B, 'other.example') === null,
   'enforce: a READ aimed at another site is never refused');
st(run($own + ['api_site_scope' => 'enforce'], 'POST', null, 'other.example') === null,
   'enforce: no Bearer (session/admin) is never touched');
st(run($own + ['api_site_scope' => 'enforce'], 'POST', $B, null) === null,
   'enforce: a write with NO declared site (old tool) is allowed');
st(run($own + ['api_site_scope' => 'enforce'], 'POST', $B, 'pixhellated.ca') === null,
   'enforce: a write naming THIS site passes');
st(run($own + ['api_site_scope' => 'enforce'], 'POST', $B, 'https://PIXHELLATED.ca:443/api.php') === null,
   'enforce: full URL / case / port are normalised');
$r = run($own + ['api_site_scope' => 'enforce'], 'POST', $B, 'foundtextures.ca');
st(($r['code'] ?? '') === 'wrong_site' && ($r['declared'] ?? '') === 'foundtextures.ca' && ($r['site'] ?? '') === 'pixhellated.ca',
   'enforce: a write naming ANOTHER site is refused with both hosts named');
$r = run($own + ['api_site_scope' => 'require'], 'POST', $B, null);
st(($r['code'] ?? '') === 'site_scope_missing',
   'require: a write with no declared site is refused');
st(run($own + ['api_site_scope' => 'require'], 'POST', $B, 'pixhellated.ca') === null,
   'require: a correctly named write passes');
st(run(['api_site_scope' => 'enforce'], 'POST', $B, 'fallback.example') === null,
   'no site_url setting: falls back to HTTP_HOST');
st(run($own + ['api_site_scope' => 'enforce'], 'DELETE', $B, 'foundtextures.ca') !== null,
   'enforce: DELETE counts as a write');

// Two sites in folders of one domain, and one at the top, may share a key.
$at = static fn(string $url): array => ['site_url' => $url, 'api_site_scope' => 'enforce'];
$alice = $at('https://shared.example/alice/');
$top = $at('https://shared.example');
foreach (['shared.example/alice', 'https://Shared.example/alice/', 'shared.example/%61lice', 'https://shared.example/alice/api.php?route=x', 'https://shared.example:443/alice'] as $v) {
    st(run($alice, 'POST', $B, $v) === null, "one domain: '{$v}' reaches the site in that folder");
}
foreach (['shared.example/bob', 'shared.example/', 'shared.example/alice/more', 'shared.example/Alice', 'shared.example:8443/alice'] as $v) {
    st((run($alice, 'POST', $B, $v)['code'] ?? '') === 'wrong_site', "one domain: '{$v}' is refused by the site in /alice");
}
$r = run($alice, 'POST', $B, 'shared.example/bob');
st($r['declared'] === 'shared.example/bob' && $r['site'] === 'shared.example/alice', 'the refusal names both exact sites');
st(str_contains($r['error'], 'shared.example/bob') && str_contains($r['error'], 'shared.example/alice') && str_contains($r['error'], 'saved in the tool') && str_contains($r['error'], 'BASE SITE URL'),
    'on one domain the message names both addresses and where to correct each');
st(!str_contains(run($alice, 'POST', $B, 'elsewhere.example/')['error'], 'BASE SITE URL'), 'a different domain is simply the wrong site');
st(str_contains((string)file_get_contents($root . '/smack-settings.php'), '<label>BASE SITE URL</label>'), 'the Configuration page still uses that label');
st(run($top, 'POST', $B, 'shared.example/') === null && (run($top, 'POST', $B, 'shared.example/alice')['code'] ?? '') === 'wrong_site', 'the site at the top takes its own writes and not a folder\'s');
st(run($alice, 'POST', $B, 'shared.example') === null && run($top, 'POST', $B, 'shared.example') === null, 'an older tool, which names only the domain, still works on both');
st(run($alice, 'GET', $B, 'shared.example/bob') === null, 'a read is still never refused');
st(run(['api_site_scope' => 'enforce'], 'POST', $B, 'fallback.example/alice') === null, 'a site with no address saved compares only the domain');

// The rule the desktop tools use for saved profiles, on the same shared addresses:
// and a folder's or unusual port's key ends in the SHA-256 of the exact address.
$addresses = (array)json_decode((string)file_get_contents($root . '/tools/_shared/tests/fixtures/site-addresses.json'), true);
st(count($addresses) >= 17, 'the shared addresses were read');
foreach ($addresses as $r) {
    $site = snap_api_site_scope_site($r['address'] . (str_contains($r['address'], '://') ? '' : '/'));
    $hash = explode('--', $r['site_key'], 2)[1] ?? '';
    st($site === $r['site_address'], "shared address rule: {$r['case']} gives {$site}");
    st($hash === '' ? $site === $r['site_key'] . '/' : hash('sha256', rtrim($site, '/')) === $hash, "the saved profile's key is made from the same address: {$r['case']}");
}
foreach (['https://a.example:99999/x', 'https://a.example:port/x', 'https://a.example:-1/'] as $v) {
    st(snap_api_site_scope_site($v) === '', "a broken port is no address: {$v}");
}
foreach ([['https://a.example:80/x', 'a.example:80/x'], ['http://a.example:443/x', 'a.example:443/x'], ['http://a.example:80/x', 'a.example/x'], ['a.example:443/x', 'a.example:443/x'],
    ['https://a.example/x%2fy', 'a.example/x%2Fy'], ['https://a.example/x/y', 'a.example/x/y'], ["https://a.example/caf\u{e9}", 'a.example/caf%C3%A9']] as [$v, $want]) {
    st(snap_api_site_scope_site($v) === $want && snap_api_site_scope_site($want) === $want, "exact address: {$v}");
}
st((run($at('https://a.example:80'), 'POST', $B, 'a.example/')['code'] ?? '') === 'wrong_site' && run($at('https://a.example:80'), 'POST', $B, 'a.example:80/') === null, 'a site on an unusual port is not the site on the usual one');
st((run($at('https://a.example/x%2Fy'), 'POST', $B, 'a.example/x/y')['code'] ?? '') === 'wrong_site', 'an encoded slash is not a folder');

// What a new tool sends to a site on the version before this one, which cut everything after the domain.
st(snap_api_site_scope_host('shared.example/alice') === 'shared.example' && snap_api_site_scope_host('shared.example:8443/') === 'shared.example', 'the domain is still read from an exact name');

// wiring: both API doors include the module and call the check
$auth = file_get_contents($root . '/core/api-auth.php');
$api  = file_get_contents($root . '/api.php');
st(str_contains($auth, "api-site-scope.php") && str_contains($auth, 'snap_api_site_scope_check($pdo)'),
   'core/api-auth.php runs the check after a key authenticates');
st(str_contains($api, "core/api-site-scope.php") && str_contains($api, 'snap_api_site_scope_check($pdo)'),
   'api.php runs the check before dispatching any route');

echo $fail === 0 ? "ALL PASS\n" : "{$fail} FAILURE(S)\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
