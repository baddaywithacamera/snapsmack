<?php
/**
 * SS-1635 (PM 13354/13355): the guest comment endpoint requires the session
 * token, the token reaches the page, and a page carrying a token is never
 * stored in the page cache.
 *
 * Gemini, room 13318: process-comment.php checked no token, and
 * csrf_ok_public() lets a request with no session through, so a cross-site
 * submission from a reader who never opened a session here was accepted under
 * that reader's address. This pins the strict check, its place in the
 * endpoint, the carrier, and the cache rule that keeps one visitor's token off
 * everyone else's page (which would otherwise make their likes and comments
 * fail). The endpoint itself needs a database; Codex checks it installed.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

// Buffered so PHP does not treat the printed lines as headers already sent,
// which would stop the session below from opening.
ob_start();
$root = dirname(__DIR__);
$checks = 0; $fails = [];
$check = static function (string $what, bool $ok, string $saw = '') use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   saw: $saw") . "\n";
    if (!$ok) $fails[] = $what;
};

require_once $root . '/core/csrf.php';
require_once $root . '/core/public-config.php';

echo "\nTHE STRICT CHECK\n";
$_POST = [];
$check('no session at all: refused (the cookie-less cross-site case)', csrf_ok_public_strict() === false);
$check('and the lenient check would have let it through (why a strict one exists)', csrf_ok_public() === true);
$check('no session: the config tag carries NO token', !str_contains(snapsmack_public_bootstrap_tags([], '/', 'x'), 'data-csrf'));

$sessDir = sys_get_temp_dir() . '/ss1635-' . bin2hex(random_bytes(4));
mkdir($sessDir);
session_save_path($sessDir);
session_start();
$token = csrf_token();
$check('session open, request carries no token: refused', csrf_ok_public_strict() === false);
$_POST['csrf_token'] = 'not-the-token';
$check('session open, wrong token: refused', csrf_ok_public_strict() === false);
$_POST['csrf_token'] = $token;
$check('session open, its own token: accepted', csrf_ok_public_strict() === true);
$tag = snapsmack_public_bootstrap_tags([], '/', 'x');
$check('session open: the config tag carries exactly that token', str_contains($tag, 'data-csrf="' . htmlspecialchars($token, ENT_QUOTES) . '"'), $tag);
unset($_SESSION['csrf_token']);
$_POST['csrf_token'] = '';
$check('session open but holding no token, request sends none: refused', csrf_ok_public_strict() === false);
session_destroy();
foreach (glob($sessDir . '/*') ?: [] as $f) @unlink($f);
@rmdir($sessDir);

echo "\nTHE ENDPOINT\n";
$ep = (string)file_get_contents($root . '/process-comment.php');
$gate = strpos($ep, 'if (!csrf_ok_public_strict())');
$sessionOpen = strpos($ep, 'snap_tile_like_session();');
$input = strpos($ep, "\$img_id  = (int)(\$_POST['img_id'] ?? 0);");
$rate = strpos($ep, "community_rate_limit('image_comments')");
$check('process-comment.php runs the strict check', $gate !== false);
$check('it opens the shared session first, so a real reader\'s session is resumed', $sessionOpen !== false && $sessionOpen < $gate);
$check('the check comes BEFORE any input is read or stored', $gate !== false && $input !== false && $gate < $input);
$check('a refusal is 403', (bool)preg_match('/csrf_ok_public_strict\(\)\)\s*\{\s*http_response_code\(403\)/', substr($ep, $gate, 200)));
$check('the 429 rate limit is still there', $rate !== false);

echo "\nTHE SESSION OPENS WHERE THE ENGINE THAT POSTS HERE IS LOADED\n";
$rt = (string)file_get_contents($root . '/core/public-runtime.php');
$check("public-runtime opens the session when the manifest loads smack-photogram and comments or likes are on",
    (bool)preg_match("/in_array\('smack-photogram', \\\$_tileRequires, true\).{0,400}snap_tile_like_session\(\);/s", $rt));

echo "\nTHE PAGE CACHE NEVER STORES A PAGE DRAWN WITH A SESSION\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1635c-' . bin2hex(random_bytes(4));
mkdir($work . '/core', 0777, true);
foreach (['page-cache.php', 'session-store.php'] as $f) copy($root . '/core/' . $f, $work . '/core/' . $f);
file_put_contents($work . '/router.php', <<<'PHP'
<?php
require __DIR__ . '/core/page-cache.php';
if (($_GET['s'] ?? '') === '1') { session_save_path(__DIR__); session_start(); }
page_cache_serve_or_start(['cache_enabled' => '1', 'cache_ttl' => '300']);
echo '<!doctype html><title>t</title>' . (session_status() === PHP_SESSION_ACTIVE ? 'TOKEN-HERE' : 'no-token');
PHP);
$sock = stream_socket_server('tcp://127.0.0.1:0');
$name = (string)stream_socket_get_name($sock, false);
$port = (int)substr($name, strrpos($name, ':') + 1);
fclose($sock);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $work . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $work . '/out.log', 'w'], 2 => ['file', $work . '/err.log', 'w']], $pipes, $work);
$get = static function (string $path) use ($port): string {
    for ($i = 0; $i < 50; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $e, $s, 2);
        if ($fp) {
            fwrite($fp, "GET $path HTTP/1.0\r\nHost: 127.0.0.1\r\n\r\n");
            $raw = (string)stream_get_contents($fp); fclose($fp);
            return $raw;
        }
        usleep(100000);
    }
    return '';
};
try {
    // Paths without a query string are the cacheable ones; the router reads
    // the switch from a separate path segment instead.
    file_put_contents($work . '/router.php', str_replace("(\$_GET['s'] ?? '') === '1'", "str_contains(\$_SERVER['REQUEST_URI'], '/with-session')", (string)file_get_contents($work . '/router.php')));
    $first = $get('/with-session');
    $cached = glob($work . '/data/cache/pages/*.html') ?: [];
    $check('a page drawn WITH a session is served', str_contains($first, 'TOKEN-HERE'), substr($first, -60));
    $check('and NOT written to the page cache', count($cached) === 0, implode(',', $cached));
    $plain = $get('/plain');
    $cached = glob($work . '/data/cache/pages/*.html') ?: [];
    $check('a page drawn without a session still caches as before', str_contains($plain, 'no-token') && count($cached) === 1, (string)count($cached));
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $rm = static function (string $d) use (&$rm): void {
        foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $p) {
            if (in_array(basename($p), ['.', '..'], true)) continue;
            is_dir($p) ? $rm($p) : @unlink($p);
        }
        @rmdir($d);
    };
    $rm($work);
}

echo "\n{$checks} checks, " . count($fails) . " failed\n";
ob_end_flush();
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
