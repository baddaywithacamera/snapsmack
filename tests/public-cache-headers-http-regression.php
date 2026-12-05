<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1490 part 1: cache headers, read OFF THE WIRE.
 *
 * Codex 13267, local installed 1015D with the page cache on: signed-in and
 * anonymous requests to the home page and archive both came back 200 with NO
 * Cache-Control and NO Vary; the signed-in admin had no-store but no Vary. So
 * an edge cache had nothing telling it a signed-in page is private, or that
 * the answer depends on the cookie -- which is how an owner behind Cloudflare
 * was served a cached page while logged in.
 *
 * This starts a real `php -S` server whose router calls the REAL
 * page_cache_serve_or_start() (every public page calls it, cache on or off)
 * and the REAL snap_use_private_session_store() + session_start() (every
 * admin page goes through it), and reads the response headers from the socket.
 * The full page through index.php needs a database; that is Codex's installed
 * check. Stdout/stderr go to FILES, not pipes: a php -S log pipe nobody drains
 * blocks the server (measured, tests/smackpress-keeps-albums-...).
 */

$root   = dirname(__DIR__);
$checks = 0;
$fails  = [];
$check  = static function (string $what, bool $ok, string $saw = '') use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   saw: $saw") . "\n";
    if (!$ok) { $fails[] = $what; }
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1490-' . bin2hex(random_bytes(5));
mkdir($work, 0777, true);
$core = str_replace('\\', '/', $root . '/core');
$sess = str_replace('\\', '/', $work . '/sessions');
mkdir($sess);
file_put_contents($work . '/router.php', <<<PHP
<?php
\$path = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (\$path === '/public') {
    require '$core/page-cache.php';
    page_cache_serve_or_start(['cache_enabled' => (\$_GET['cache'] ?? '0')]);
    echo '<!doctype html><title>public</title>';
    exit;
}
if (\$path === '/admin') {
    require '$core/session-store.php';
    snap_use_private_session_store();
    session_start();
    echo '<!doctype html><title>admin</title>';
    exit;
}
if (\$path === '/vary-origin') {
    require '$core/page-cache.php';
    header('Vary: Origin');
    page_cache_serve_or_start(['cache_enabled' => '0']);
    echo 'x';
    exit;
}
http_response_code(404);
PHP);

// The admin route opens a REAL session in this checkout's private store
// (core/session-store.php names it; it cannot be redirected). Note what is
// there now and remove only what this test adds.
$sessionDir = $root . '/data/sessions';
$sessionsBefore = glob($sessionDir . '/sess_*') ?: [];

$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = (int)substr((string)stream_socket_get_name($sock, false), strrpos((string)stream_socket_get_name($sock, false), ':') + 1);
fclose($sock);

$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", $work . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $work . '/out.log', 'w'], 2 => ['file', $work . '/err.log', 'w']],
    $pipes,
    $work
);

$get = static function (string $path, string $cookie = '') use ($port): array {
    $fp = @fsockopen('127.0.0.1', $port, $e, $s, 5);
    if (!$fp) return ['', []];
    fwrite($fp, "GET $path HTTP/1.0\r\nHost: 127.0.0.1\r\n" . ($cookie !== '' ? "Cookie: $cookie\r\n" : '') . "\r\n");
    $raw = stream_get_contents($fp);
    fclose($fp);
    [$head] = explode("\r\n\r\n", (string)$raw, 2) + [''];
    $lines = explode("\r\n", $head);
    $status = array_shift($lines);
    $h = [];
    foreach ($lines as $l) {
        $p = strpos($l, ':');
        if ($p === false) continue;
        $h[strtolower(trim(substr($l, 0, $p)))][] = trim(substr($l, $p + 1));
    }
    return [$status, $h];
};
$one = static fn(array $h, string $k): string => implode(' | ', $h[$k] ?? []);

try {
    for ($i = 0; $i < 50; $i++) { [$st] = $get('/public'); if (str_contains($st, '200')) break; usleep(100000); }
    $check('the scratch server answers', isset($st) && str_contains($st, '200'), (string)($st ?? ''));

    echo "\nANONYMOUS public page (cache off, then on)\n";
    foreach (['/public', '/public?cache=1'] as $url) {
        [$st, $h] = $get($url);
        $check("$url: Vary names Cookie", stripos($one($h, 'vary'), 'cookie') !== false, $one($h, 'vary'));
        $check("$url: no private/no-store for an anonymous visitor (no new lifetime decided here)",
            stripos($one($h, 'cache-control'), 'no-store') === false && stripos($one($h, 'cache-control'), 'private') === false, $one($h, 'cache-control'));
    }

    echo "\nSESSION-BEARING public page (the owner, signed in)\n";
    foreach (['PHPSESSID=abc123', 'ss_community_token=member-token'] as $cookie) {
        [$st, $h] = $get('/public', $cookie);
        $cc = $one($h, 'cache-control');
        $check("$cookie: Cache-Control is private and no-store", stripos($cc, 'private') !== false && stripos($cc, 'no-store') !== false, $cc);
        $check("$cookie: Vary names Cookie", stripos($one($h, 'vary'), 'cookie') !== false, $one($h, 'vary'));
    }

    echo "\nADMIN page (a session is opened)\n";
    [$st, $h] = $get('/admin');
    $check('admin: Cache-Control no-store (PHP sends it when the session starts)', stripos($one($h, 'cache-control'), 'no-store') !== false, $one($h, 'cache-control'));
    $check('admin: Vary names Cookie (Codex 13267 found it missing)', stripos($one($h, 'vary'), 'cookie') !== false, $one($h, 'vary'));

    echo "\nAN EXISTING Vary IS KEPT, Cookie added once\n";
    [$st, $h] = $get('/vary-origin');
    $vary = strtolower($one($h, 'vary'));
    $check('Vary keeps Origin and adds Cookie', str_contains($vary, 'origin') && str_contains($vary, 'cookie'), $vary);
    $check('Cookie appears once', substr_count($vary, 'cookie') === 1, $vary);
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach (array_diff(glob($sessionDir . '/sess_*') ?: [], $sessionsBefore) as $f) @unlink($f);
    foreach (glob($work . '/sessions/*') ?: [] as $f) @unlink($f);
    @rmdir($work . '/sessions');
    foreach (glob($work . '/*') ?: [] as $f) @unlink($f);
    @rmdir($work);
}

echo "\n{$checks} checks, " . count($fails) . " failed\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
