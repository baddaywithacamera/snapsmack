<?php
declare(strict_types=1);

/**
 * SS-1634 — the community comment endpoint's request token.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * A community member is signed in by the ss_community_token cookie, not by
 * the PHP session, so csrf_ok_public() had nothing to compare and the guard it
 * once had validated nothing. The token for this endpoint is derived from the
 * member's own cookie (community_csrf_token / community_csrf_ok in
 * core/community-session.php), printed by core on the community block, and
 * sent by ss-engine-community.js with both actions.
 *
 * EXECUTED: the token rule with the real functions and a real salt read
 * through the real secret store (an in-memory database holding the setting),
 * including that a token is bound to the cookie it was issued for, and that
 * the page cache refuses a signed-in member.
 * SOURCE: that the endpoint checks before either action, that the component
 * prints the token only for a member, and that the engine sends it.
 */

$root   = dirname(__DIR__);
$checks = 0;
$fails  = [];
$check  = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};
$strip = static function (string $src): string {
    $src = (string) preg_replace('#/\*.*?\*/#s', '', $src);
    return (string) preg_replace('#^\s*//.*$#m', '', $src);
};

if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP: pdo_sqlite is not available\n";
    exit(0);
}

require_once $root . '/core/constants.php';
$salt = 'fixture-salt-' . bin2hex(random_bytes(16));
$pdo  = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$pdo->prepare('INSERT INTO snap_settings VALUES (?, ?)')->execute(['download_salt', $salt]);
$GLOBALS['pdo'] = $pdo;
require_once $root . '/core/community-session.php';

$member = ['id' => 7, 'username' => 'fixture-member'];
$cookieA = bin2hex(random_bytes(32));
$cookieB = bin2hex(random_bytes(32));

/** One request: which cookie it carries, which token it supplies, who is signed in. */
$ask = static function (?array $user, ?string $cookie, ?string $supplied, ?string $header = null): bool {
    if ($cookie === null) { unset($_COOKIE[COMMUNITY_COOKIE_NAME]); }
    else                  { $_COOKIE[COMMUNITY_COOKIE_NAME] = $cookie; }
    if ($supplied === null) { unset($_POST['csrf_token']); }
    else                    { $_POST['csrf_token'] = $supplied; }
    if ($header === null) { unset($_SERVER['HTTP_X_CSRF_TOKEN']); }
    else                  { $_SERVER['HTTP_X_CSRF_TOKEN'] = $header; }
    return community_csrf_ok($user);
};
/** The token the page would print for a member carrying this cookie. */
$issue = static function (string $cookie): string {
    $_COOKIE[COMMUNITY_COOKIE_NAME] = $cookie;
    return community_csrf_token();
};

echo "\n-- the token itself --\n";
$tokA = $issue($cookieA);
$tokB = $issue($cookieB);
$check('a member cookie produces a token', strlen($tokA) === 64 && ctype_xdigit($tokA));
$check('the same cookie produces the same token', $issue($cookieA) === $tokA);
$check('a different cookie produces a different token', $tokA !== $tokB);
$check('it is keyed on the site salt, not a bare hash of the cookie',
    $tokA !== hash('sha256', $cookieA) && $tokA === hash_hmac('sha256', "snapsmack-community-csrf\n" . $cookieA, $salt));
$check('it is domain-separated from the download/dwell HMACs on the same salt',
    $tokA !== hash_hmac('sha256', $cookieA, $salt)
    && $tokA !== hash_hmac('sha256', "snapsmack-dwell\n" . $cookieA, $salt));
unset($_COOKIE[COMMUNITY_COOKIE_NAME]);
$check('no cookie, no token', community_csrf_token() === '');

$tamper = strtr($tokA, '0123456789abcdef', '123456789abcdef0');
$check('the tamper below really changes the token', $tamper !== $tokA);

echo "\n-- the rule, executed --\n";
$check('a member with their own token is ALLOWED',          $ask($member, $cookieA, $tokA) === true);
$check('the X-CSRF-Token header is accepted too',           $ask($member, $cookieA, null, $tokA) === true);
$check('a member with NO token is REFUSED',                 $ask($member, $cookieA, null) === false);
$check('a member with a tampered token is REFUSED',         $ask($member, $cookieA, $tamper) === false);
$check('a member with an EMPTY token is REFUSED',           $ask($member, $cookieA, '') === false);
$check("a token issued for another member's cookie is REFUSED", $ask($member, $cookieA, $tokB) === false);
$check('a guest with no cookie and no token is ALLOWED',    $ask(null, null, null) === true);
$check('a stale cookie that is no longer a member is a guest: ALLOWED', $ask(null, $cookieA, null) === true);

echo "\n-- the endpoint --\n";
$ep = (string) @file_get_contents($root . '/process-community-comment.php');
$epCode = $strip($ep);
$check('the endpoint is readable', $ep !== '');
$guardAt  = strpos($epCode, 'community_csrf_ok($user)');
$userAt   = strpos($epCode, '$user = community_current_user();');
$actionAt = strpos($epCode, "\$action_type = trim(\$_POST['action']");
$check('it checks the token with the member it resolved', $guardAt !== false);
$check('after resolving the member', $userAt !== false && $guardAt !== false && $userAt < $guardAt);
$check('and before either action runs', $guardAt !== false && $actionAt !== false && $guardAt < $actionAt);
$check('a failed check refuses with 403 and stops',
    (bool) preg_match('/if\s*\(\s*!\s*community_csrf_ok\(\$user\)\s*\)\s*\{\s*http_response_code\(403\);.*?exit;/s', $epCode));
$check('csrf_ok_public() is NOT used here: it reads $_SESSION, which a member does not have',
    !str_contains($epCode, 'csrf_ok_public('));

echo "\n-- the carrier: core prints it, the engine sends it --\n";
$comp = (string) @file_get_contents($root . '/core/community-component.php');
$check('the community block carries data-csrf, printed only for a member',
    (bool) preg_match('/data-csrf="<\?php echo \$community_user \? htmlspecialchars\(community_csrf_token\(\)\) : \'\'; \?>"/', $comp));
$js = (string) @file_get_contents($root . '/assets/js/ss-engine-community.js');
$jsCode = $strip($js);
$check('the engine reads the token off the block', str_contains($jsCode, "root.dataset.csrf"));
$check('and sends it with a submission', str_contains($jsCode, 'payload.csrf_token = csrfToken'));
$check('and with a deletion', str_contains($jsCode, 'delPayload.csrf_token = csrfToken')
    && str_contains($jsCode, "post('/process-community-comment.php', delPayload)"));

echo "\n-- the page cache never stores or serves a member's page --\n";
require_once $root . '/core/page-cache.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/some-photo';
unset($_COOKIE[session_name()]);
$cacheOn = ['cache_enabled' => '1'];
unset($_COOKIE[COMMUNITY_COOKIE_NAME]);
$check('an anonymous visitor is still cacheable', page_cache_eligible($cacheOn) === true);
$_COOKIE[COMMUNITY_COOKIE_NAME] = $cookieA;
$check('a signed-in community member is NOT', page_cache_eligible($cacheOn) === false);
unset($_COOKIE[COMMUNITY_COOKIE_NAME]);

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    fwrite(STDERR, "\nThe community comment endpoint can be driven from another site.\n");
    exit(1);
}
echo "SS-1634: the community comment token holds ({$checks} checks)\n";
echo "NOT COVERED here: the browser leg (a real page, the engine sending the token)\n"
   . "and a real cross-site POST over HTTP. Those need a running site.\n";

// ===== SNAPSMACK EOF =====
