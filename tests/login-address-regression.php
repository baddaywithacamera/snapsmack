<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1677. Every install gets its own login address (Sean, 30 Nov); 30 days to
 * choose, then the next login must choose; no auto-assign, no dead default.
 *
 * Before this, Settings -> LOGIN SLUG saved a value nothing routed: the only
 * route was the shared .htaccess ^snap-in$ rule, rewritten by every update, so
 * a custom value only sent logout and session expiry to a 404 while /snap-in
 * kept logging in (room 12209, Muse 12214).
 *
 * WHAT IS CHECKED HOW. The rules live in core/login-address.php and are
 * CALLED here, against SQLite for the deadline and slug collisions.
 * index.php and snap-in.php cannot be included without a live core/db.php
 * and a whole request, so their wiring is read from source with comments
 * stripped (the brand-logo-reaches-a-strict-skin pattern), and the functions
 * they call are the ones exercised above. NOT CHECKED here: a real Apache
 * request through the chosen address (Codex's fixture), MySQL.
 */

$root = dirname(__DIR__);
require_once $root . '/core/login-address.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};
$src = static function (string $file) use ($root): string {
    return (string)preg_replace('~/\*.*?\*/|^\s*//[^\n]*|<!--.*?-->~ms', '', (string)file_get_contents($root . '/' . $file));
};

// --- the address rules -------------------------------------------------------------
foreach (['my-front-door', 'abcd1234', 'a1-b2-c3-d4', str_repeat('a', 64)] as $ok) {
    $check("accepted: {$ok}", snapsmack_login_slug_shape_ok($ok));
}
foreach (['short', 'My-Door-Here', '-leading-hyphen', 'trailing-hyphen-', 'double--hyphen', 'has space in', 'slash/inside', str_repeat('a', 65), ''] as $bad) {
    $check("refused shape: '{$bad}'", !snapsmack_login_slug_shape_ok($bad));
}

$none   = ['site_url' => 'https://example.ca/'];
$legacy = ['site_url' => 'https://example.ca/', 'login_slug' => 'my-old-door'];
$chosen = ['site_url' => 'https://example.ca/', 'login_slug' => 'my-front-door', 'login_slug_chosen_at' => '2026-12-03 10:00:00'];
$sub    = ['site_url' => 'https://example.ca/blog', 'login_slug' => 'my-front-door', 'login_slug_chosen_at' => '2026-12-03 10:00:00'];
$check('no choice yet: the login is /snap-in, as today', snapsmack_login_slug($none) === 'snap-in' && snapsmack_login_path($none) === '/snap-in');
$check('a value saved by the old, never-working Settings field is NOT a choice', !snapsmack_login_slug_chosen($legacy)
    && snapsmack_login_slug($legacy) === 'snap-in');
$check('"snap-in" itself can never count as a chosen address',
    !snapsmack_login_slug_chosen(['login_slug' => 'snap-in', 'login_slug_chosen_at' => 'x']));
$check('a chosen address is used everywhere', snapsmack_login_slug($chosen) === 'my-front-door'
    && snapsmack_login_path($chosen) === '/my-front-door'
    && snapsmack_login_url($chosen, 'https://example.ca/') === 'https://example.ca/my-front-door');
$check('a site in a subfolder keeps its folder', snapsmack_login_path($sub) === '/blog/my-front-door');

// --- which requests reach the login ------------------------------------------------
$req = static fn(string $line, string $uri = ''): array => ['THE_REQUEST' => $line, 'REQUEST_URI' => $uri ?: explode(' ', $line)[1]];
$check('the chosen address is recognised', snapsmack_login_request_is_chosen_address($req('GET /my-front-door HTTP/1.1'), $chosen));
$check('with a trailing slash and a query too', snapsmack_login_request_is_chosen_address($req('POST /my-front-door/?x=1 HTTP/1.1'), $chosen));
$check('in a subfolder install', snapsmack_login_request_is_chosen_address($req('GET /blog/my-front-door HTTP/2.0'), $sub)
    && !snapsmack_login_request_is_chosen_address($req('GET /my-front-door HTTP/1.1'), $sub));
$check('a prefix of it is not it', !snapsmack_login_request_is_chosen_address($req('GET /my-front-door-x HTTP/1.1'), $chosen)
    && !snapsmack_login_request_is_chosen_address($req('GET /my-front HTTP/1.1'), $chosen));
$check('before a choice nothing is intercepted', !snapsmack_login_request_is_chosen_address($req('GET /my-old-door HTTP/1.1'), $legacy));
$check('before a choice /snap-in logs in, as today',
    snapsmack_login_entry_allowed($req('GET /snap-in HTTP/1.1', '/snap-in.php'), $none));
// SS-2061 (Sean, 28 Dec 2026): no login page answers an address ending .php,
// before a choice or after it.
foreach (['GET /snap-in.php HTTP/1.1', 'GET /SNAP-IN.PHP HTTP/1.1', 'GET /snap-in.php?key=x HTTP/1.1',
          'GET /snap-in.php/anything HTTP/1.1', 'POST /snap-in.php HTTP/1.1', 'GET /blog/snap-in.php HTTP/1.1'] as $line) {
    $check("before a choice, refused: {$line}", !snapsmack_login_entry_allowed($req($line), $none));
}
// The two shapes measured on real Apache 2.4 with this install's .htaccess
// under mod_php, the fleet's PHP: there is no THE_REQUEST, and REQUEST_URI is
// what the browser asked for.
$check('mod_php shape: /snap-in, rewritten to snap-in.php, still logs in',
    snapsmack_login_entry_allowed(['REQUEST_URI' => '/snap-in', 'REDIRECT_URL' => '/snap-in'], $none)
    && snapsmack_login_entry_allowed(['REQUEST_URI' => '/snap-in?x=1', 'REDIRECT_URL' => '/snap-in'], $none));
$check('mod_php shape: a request for /snap-in.php itself is refused',
    !snapsmack_login_entry_allowed(['REQUEST_URI' => '/snap-in.php'], $none)
    && !snapsmack_login_entry_allowed(['REQUEST_URI' => '/snap-in.php/extra', 'PATH_INFO' => '/extra'], $none));
// Spellings Apache decodes before it finds snap-in.php, measured on Apache 2.4
// under mod_php and CGI (Muse 22312): each ran snap-in.php with ".php" absent
// from the raw REQUEST_URI.
foreach (['/snap-in%2ephp', '/snap-in%2Ephp', '/snap-in.ph%70', '/snap-in.php%20', '/snap-in.php.',
          '/snap%2din.php', '/snap-in%252ephp', '/blog/snap-in%2ephp'] as $uri) {
    $check("before a choice, refused: {$uri}", !snapsmack_login_entry_allowed(['REQUEST_URI' => $uri], $none));
}
// Any letter case (Muse 22322): a case-insensitive file system serves these.
foreach (['/snap-in.PHP', '/snap-in.Php', '/snap-in.pHp/x'] as $uri) {
    $check("before a choice, refused: {$uri}", !snapsmack_login_entry_allowed(['REQUEST_URI' => $uri], $none));
}
// A site installed in a folder whose name contains ".php" (Muse 22322): its own
// folder is taken off before the check, so its login is not locked out.
$dotted       = ['site_url' => 'https://example.ca/photos.php/blog/'];
$dottedChosen = $dotted + ['login_slug' => 'my-front-door', 'login_slug_chosen_at' => '2026-12-03 10:00:00'];
$check('dotted install folder, before a choice: /photos.php/blog/snap-in logs in',
    snapsmack_login_entry_allowed(['REQUEST_URI' => '/photos.php/blog/snap-in'], $dotted));
$check('dotted install folder, after a choice: the chosen address logs in',
    snapsmack_login_entry_allowed(['REQUEST_URI' => '/photos.php/blog/my-front-door'], $dottedChosen));
$check('dotted install folder: /photos.php/blog/snap-in.php is still refused',
    !snapsmack_login_entry_allowed(['REQUEST_URI' => '/photos.php/blog/snap-in.php'], $dotted)
    && !snapsmack_login_entry_allowed(['REQUEST_URI' => '/photos.php/blog/snap-in%2Ephp'], $dotted));
$check('control: a clean address with an encoded character is not mistaken for .php',
    snapsmack_login_entry_allowed(['REQUEST_URI' => '/snap-in?next=%2Fsmack-admin.php'], $none));
$check('a chosen address is never matched with .php on it either',
    !snapsmack_login_entry_allowed($req('GET /my-front-door.php HTTP/1.1'), $chosen));
$check('after a choice /snap-in is shut', !snapsmack_login_entry_allowed($req('GET /snap-in HTTP/1.1', '/snap-in.php'), $chosen));
$check('after a choice /snap-in.php is shut', !snapsmack_login_entry_allowed($req('GET /snap-in.php HTTP/1.1'), $chosen));
$check('after a choice the chosen address opens it', snapsmack_login_entry_allowed($req('GET /my-front-door HTTP/1.1', '/index.php'), $chosen));

// --- collisions ----------------------------------------------------------------------
$check('reserved route names are refused', snapsmack_login_slug_problem('collections', $root) !== ''
    && snapsmack_login_slug_problem('password-reset', $root) !== '' && snapsmack_login_slug_problem('break-glass', $root) !== '');
$check('smack- and snap- names are refused', snapsmack_login_slug_problem('smack-dashboard', $root) !== ''
    && snapsmack_login_slug_problem('snap-in-again', $root) !== '');
$check('fixture premise: feed-rss.php exists at the root', is_file($root . '/feed-rss.php'));
$check('a name that is already a file on the site is refused (feed-rss)', snapsmack_login_slug_problem('feed-rss', $root) !== '');
$check('a good, free name passes', snapsmack_login_slug_problem('my-front-door', $root) === '');

$pdo = class_exists('Pdo\Sqlite') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$pdo->exec('CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, slug TEXT)');
$pdo->exec("INSERT INTO snap_pages (slug) VALUES ('about-the-photographer')");
$check('a page already using the name is refused', snapsmack_login_slug_problem('about-the-photographer', $root, $pdo) !== '');
$check('a table the install does not have cannot collide', snapsmack_login_slug_problem('my-front-door', $root, $pdo) === '');

// --- the 30 days ---------------------------------------------------------------------
$t0 = 1_800_000_000;
$s = snapsmack_login_settings($pdo);
$d = snapsmack_login_deadline($pdo, $s, $t0);
$check('the clock starts at 30 days the first time it is asked for', $d === $t0 + 30 * 86400);
$check('and is stored, so it does not restart', snapsmack_login_deadline($pdo, snapsmack_login_settings($pdo), $t0 + 999) === $d
    && (int)(snapsmack_login_settings($pdo)['login_slug_deadline'] ?? 0) === $d);
$check('30 days left on day one, 1 on the last day', snapsmack_login_days_left($d, $t0) === 30 && snapsmack_login_days_left($d, $d - 10) === 1);
$check('not overdue before the deadline', !snapsmack_login_choice_overdue($s, $d, $d - 1));
$check('overdue at the deadline', snapsmack_login_choice_overdue($s, $d, $d));
snapsmack_login_save_choice($pdo, 'my-front-door', $t0 + 5);
$after = snapsmack_login_settings($pdo);
$check('choosing records the address and when', snapsmack_login_slug_chosen($after) && ($after['login_slug'] ?? '') === 'my-front-door');
$check('once chosen there is no deadline and nothing is overdue',
    snapsmack_login_deadline($pdo, $after, $t0) === 0 && !snapsmack_login_choice_overdue($after, $d, $d + 86400));

// --- the entry points, from source ---------------------------------------------------
$index = $src('index.php');
$posIntercept = strpos($index, 'snapsmack_login_request_is_chosen_address($_SERVER, $settings)');
$check('index.php serves the login at the chosen address', $posIntercept !== false
    && preg_match('~if \(snapsmack_login_request_is_chosen_address\(\$_SERVER, \$settings\)\) \{\s*snapsmack_login_admin_headers\(\);\s*require __DIR__ \. \'/snap-in\.php\';\s*exit;~', $index) === 1);
$check('right after the settings it loads anyway (no extra query on public pages, Muse 12226)',
    $posIntercept !== false && $posIntercept > (int)strpos($index, '$settings = $settings_stmt->fetchAll(PDO::FETCH_KEY_PAIR);')
    && !str_contains($index, 'snapsmack_login_settings($pdo)'));
$check('before the public CSP, the maintenance gate and the page cache',
    $posIntercept !== false && $posIntercept < (int)strpos($index, 'snapsmack_emit_public_csp(')
    && $posIntercept < (int)strpos($index, 'core/maintenance-gate.php') && $posIntercept < (int)strpos($index, 'core/page-cache.php'));
$check('and at the top level, not inside a function (snap-in.php needs the global $pdo)',
    preg_match('~\bfunction\s+[a-z_]+\s*\(~i', substr($index, 0, (int)$posIntercept)) === 0);
$check('the browser-side pattern refuses double hyphens too, as the server does (Muse 12226)',
    str_contains($src('smack-login-address.php'), 'pattern="[a-z0-9](?:[a-z0-9]|-(?!-)){6,62}[a-z0-9]"'));
$snapIn = $src('snap-in.php');
$posGate = strpos($snapIn, 'snapsmack_login_entry_allowed($_SERVER, snapsmack_login_settings($pdo))');
$check('snap-in.php shuts the old door once an address is chosen, before any login code runs',
    $posGate !== false && $posGate < (int)strpos($snapIn, "require_once 'core/auth-recovery.php'"));
$check('a refused request becomes an ordinary missing page through index.php, not a 403',
    preg_match("~if \(!snapsmack_login_entry_allowed\(.*?\)\) \{\s*\\\$_GET = \['name' => 'snap-in'\];\s*\\\$_POST = \[\];\s*require __DIR__ \. '/index\.php';\s*exit;~s", $snapIn) === 1);
$check('the generic Settings save cannot set the address (only its own screen can)',
    str_contains($src('smack-settings.php'), "unset(\$_POST['settings']['login_slug'], \$_POST['settings']['login_slug_chosen_at'],"));
$screen = $src('smack-login-address.php');
// The step-up result decides the save: verify, refuse on failure, save only in the else.
$stepUpThenSave = '~\$auth = reauth_verify\(\$pdo, [^;]*reauth_password[^;]*reauth_totp[^;]*\);\s*if \(empty\(\$auth\[.ok.\]\)\) \{.*?\} else \{\s*snapsmack_login_save_choice\(\$pdo, \$slug\);~s';
$check('the choose screen is admin-only, checks collisions and asks for password + 2FA before saving',
    str_contains($screen, 'smack_require_admin();') && str_contains($screen, 'snapsmack_login_slug_problem($slug, __DIR__, $pdo)')
    && preg_match($stepUpThenSave, $screen) === 1
    && str_contains($screen, 'csrf_field()'));
$auth = $src('core/auth-smack.php');
$check('after 30 days an admin is sent to choose, editors never, XHR never',
    str_contains($auth, "&& smack_is_admin()") && str_contains($auth, 'snapsmack_login_choice_overdue($_la_settings, $_la_deadline)')
    && str_contains($auth, "'smack-login-address.php', 'smack-update.php', 'smack-change-password.php', 'smack-2fa.php'")
    && str_contains($auth, '!$_la_xhr'));
$check('the forced password change still comes first',
    (int)strpos($auth, "isset(\$_SESSION['force_password_change'])") < (int)strpos($auth, 'snapsmack_login_choice_overdue('));

// --- every way back to the login goes to where it answers now (Muse 12214 note 3) ---
// SS-1876 changed these two: a visitor with no session is sent to /snap-in
// only BEFORE a choice, and never to a chosen private address. What they now
// receive is measured over HTTP in
// tests/login-address-never-told-to-anonymous-http-regression.php; this only
// checks the wiring still goes through the helpers.
$check('session expiry redirects through the helper only before a choice', str_contains($auth, 'snapsmack_login_url($_la_gate_settings, BASE_URL)')
    && str_contains($auth, 'if (!snapsmack_login_slug_chosen($_la_gate_settings))')
    && !str_contains($auth, "WHERE setting_key = 'login_slug'"));
$check('logout goes to the public address, never the private one', str_contains($auth, 'snapsmack_login_public_href(snapsmack_login_settings($pdo))')
    && str_contains($src('logout.php'), 'snapsmack_login_public_href('));
$check('a failed 2FA goes back through the helper', str_contains($src('smack-2fa-verify.php'), 'snapsmack_login_path($login_settings_2fa)'));
$check('the public address is /snap-in before a choice and the home page after one',
    snapsmack_login_public_href($none) === '/snap-in'
    && snapsmack_login_public_href($chosen) === '/'
    && snapsmack_login_public_href($sub) === '/blog/');
$check('the recovery email names the real address', str_contains($src('core/auth-recovery.php'), 'Go to {$login_url} and use')
    && !str_contains($src('core/auth-recovery.php'), '{$site_url}snap-in'));
foreach (['password-reset.php', 'sso.php'] as $f) {
    $check("{$f} has no hard-coded snap-in link left", !preg_match('~href="snap-in"~', $src($f)));
}
$check('the hub links a spoke itself, whose private address it cannot know', !str_contains($src('smack-multisite-sso.php'), "'/snap-in'"));
$check('a new Break-Glass card records the address the login really answers at',
    str_contains($src('core/break-glass.php'), 'snapsmack_login_slug(['));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
