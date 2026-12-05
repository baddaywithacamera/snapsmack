<?php
declare(strict_types=1);

/**
 * SS-1635 — a comment that did not come from this site is refused.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * A cross-site submission is made by a READER'S browser, so the ban list was
 * checked against that reader and the stored comment carried their address.
 * A token cannot close this for guests (no session to compare against), so
 * the guard is where the request came from: snapsmack_request_is_same_origin()
 * in core/csrf.php (PM ruling, room 12826).
 *
 * EXECUTED: the real helper, against the headers a browser sends in each case.
 * SOURCE: process-comment.php refuses with 403 and stores nothing before its
 * rate limit runs.
 */

$root   = dirname(__DIR__);
$checks = 0;
$fails  = [];
$check  = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

require_once $root . '/core/csrf.php';

$base = 'https://photos.example.test/';
$ok = static fn(array $server): bool => snapsmack_request_is_same_origin($server + ['HTTP_HOST' => 'photos.example.test', 'HTTPS' => 'on'], $base);

echo "\n-- refused: the request came from somewhere else --\n";
$check('Sec-Fetch-Site cross-site is refused, a script request or a form post alike',
    !$ok(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_MODE' => 'cors'])
    && !$ok(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_MODE' => 'navigate']));
$check('Sec-Fetch-Site same-site (a sibling subdomain) is refused',
    !$ok(['HTTP_SEC_FETCH_SITE' => 'same-site']));
$check('a cross-site Sec-Fetch-Site wins even when Origin claims to be this site',
    !$ok(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://photos.example.test']));
$check('with no Sec-Fetch-Site, a foreign Origin is refused',
    !$ok(['HTTP_ORIGIN' => 'https://attacker.example']));
$check('a foreign Origin on the same host name but another port is refused',
    !$ok(['HTTP_ORIGIN' => 'https://photos.example.test:8443']));
$check('an opaque Origin ("null", a sandboxed page) is refused',
    !$ok(['HTTP_ORIGIN' => 'null']));
$check('with no Origin either, a foreign Referer is refused',
    !$ok(['HTTP_REFERER' => 'https://attacker.example/page']));
$check('Origin decides before Referer: a foreign Origin is not rescued by a matching Referer',
    !$ok(['HTTP_ORIGIN' => 'https://attacker.example', 'HTTP_REFERER' => 'https://photos.example.test/post/1']));

echo "\n-- allowed: this site's own pages, and clients that state nothing --\n";
$check('Sec-Fetch-Site same-origin passes (the PHOTOGRAM comment box)',
    $ok(['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_SEC_FETCH_MODE' => 'cors']));
$check('Sec-Fetch-Site none passes (a request the reader made directly)',
    $ok(['HTTP_SEC_FETCH_SITE' => 'none']));
$check('with no Sec-Fetch-Site, a matching Origin passes, and so does a matching Referer',
    $ok(['HTTP_ORIGIN' => 'https://photos.example.test']) && $ok(['HTTP_REFERER' => 'https://photos.example.test/photo/7']));
$check('host names compare without regard to case, and the default port is implied',
    $ok(['HTTP_ORIGIN' => 'https://PHOTOS.example.test:443']));
$check('the request\'s own Host header counts as this site when BASE_URL is not given',
    snapsmack_request_is_same_origin(['HTTP_HOST' => 'blog.example.test', 'HTTP_ORIGIN' => 'http://blog.example.test'], ''));
$check('a client that sends none of the three is allowed (PM 12826: not a laundering path)',
    $ok([]));

echo "\n-- the endpoint --\n";
$src = (string)file_get_contents($root . '/process-comment.php');
$code = (string)preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $src);
$guardAt = strpos($code, '!snapsmack_request_is_same_origin()');
$limitAt = strpos($code, "community_rate_limit('image_comments')");
$insertAt = stripos($code, 'INSERT INTO snap_comments');
$check('process-comment.php loads the helper and refuses a POST that fails it',
    str_contains($code, "require_once __DIR__ . '/core/csrf.php';")
    && (bool)preg_match("/if\s*\(\s*\\\$_SERVER\['REQUEST_METHOD'\]\s*===\s*'POST'\s*&&\s*!snapsmack_request_is_same_origin\(\)\s*\)\s*\{\s*http_response_code\(403\);/", $code));
$check('the refusal exits before the rate limit and before anything is stored',
    $guardAt !== false && $limitAt !== false && $insertAt !== false && $guardAt < $limitAt && $guardAt < $insertAt
    && (bool)preg_match('/http_response_code\(403\);[^}]*exit;/s', $code));
$check('no session token check came back (it validates nothing for a guest)',
    !str_contains($code, 'csrf_ok_public('));

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1635: comments only from this site ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
