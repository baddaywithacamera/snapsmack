<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1264: WHEN RECOVER FAILS, THE OWNER IS TOLD WHAT HAPPENED AND WHAT TO DO.
 *
 * Before this, every registry failure read "Could not reach the skin registry
 * at <url>", including HTTP 404, 403 and 500, where the server WAS reached and
 * answered. Recover then wrapped every one of them in the same closing
 * sentence, "Try again when Smack Central is reachable", which is the wrong
 * advice for a wrong address or a blocked server. A signature failure on
 * Recover is NOT reworded (PM ruling): the original refusal reaches the owner
 * unchanged and nothing is installed.
 *
 * NO MESSAGE OFFERS WAITING (Sean's standing rule): "try again later" is not
 * a next step. Every message names what failed and something the owner can
 * do now -- check an address, ask the web host, or report it on the Community
 * Forum. Checked on every message produced here, on every advice the
 * describer can return, and on every string literal in skin-registry.php.
 *
 * HOW THIS IS MEASURED. Real requests, no stubs: a fake registry runs under
 * `php -S` on loopback and answers each case the way a real host would. Each
 * Recover runs in its own PHP process, because the registry address is a
 * constant and constants are per process. The database is sqlite, following
 * skin-feed-split-regression.php: nothing in a failed Recover writes to it,
 * and that is one of the things asserted.
 *
 * WHAT IS NOT MEASURED. A DNS failure needs a resolver, which is network; it
 * is checked through the classifier only. A real expired certificate is not
 * produced; the TLS case is a TLS handshake against a plain HTTP server.
 *
 * Needs curl and sodium. Without them it says so and fails.
 */

$root = dirname(__DIR__);

// ---------------------------------------------------------------------------
// CHILD: one Recover in a fresh process.
// argv: --child <work> <default-url> <dev-url> <track> <custom-url or '-'>
// ---------------------------------------------------------------------------
if (($argv[1] ?? '') === '--child') {
    [, , $work, $default, $dev, $track, $custom] = $argv;
    define('SNAPSMACK_VERSION_SHORT', '0.7.1052D');
    define('SKINS_DIR', $work . '/skins');
    define('SKIN_REGISTRY_DEFAULT_URL', $default);
    define('SKIN_REGISTRY_DEV_URL', $dev);
    $_SESSION = [];
    $pdo = new PDO('sqlite:' . $work . '/site.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('DELETE FROM snap_settings');
    $ins = $pdo->prepare('INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)');
    $ins->execute(['update_track', $track]);
    if ($custom !== '-') $ins->execute(['skin_registry_url', $custom]);
    require $root . '/core/skin-registry.php';
    $msg = null;
    // smack-skin.php calls it exactly this way: the site's own feed.
    $ok = skin_registry_recover_provenance($pdo, 'ss-test-skin', '', $msg);
    echo json_encode(['ok' => $ok, 'message' => $msg], JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

$pass = 0; $fail = 0;
function rw(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    {$what}\n"; }
    else     { $fail++; echo "  FAIL  {$what}\n"; }
}

if (!function_exists('curl_init') || !function_exists('sodium_crypto_sign_keypair') || !extension_loaded('pdo_sqlite')) {
    echo "FAIL: this test needs curl, sodium and pdo_sqlite; this PHP lacks one. Nothing was asserted.\n";
    exit(1);
}

$free_port = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $n = stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr($n, strrpos($n, ':') + 1);
};

$work = sys_get_temp_dir() . '/ss1264-recover-' . bin2hex(random_bytes(4));
@mkdir($work . '/www', 0777, true);
@mkdir($work . '/skins/ss-test-skin', 0777, true);
file_put_contents($work . '/skins/ss-test-skin/manifest.json', "{\"name\":\"SS TEST SKIN\",\"version\":\"1.0\"}\n");
file_put_contents($work . '/skins/ss-test-skin/style.css', "body { color: #000; }\n");

$db = new PDO('sqlite:' . $work . '/site.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$db->exec('CREATE TABLE snap_file_manifest (id INTEGER PRIMARY KEY, skin_id TEXT, file_path TEXT, expected_hash TEXT)');
$db = null;

// A package signed with a key this core does not hold: what an old core sees
// when the registry's packages are signed with the new release key.
$pkg = random_bytes(4096);
file_put_contents($work . '/www/pkg.zip', $pkg);
$other_key = sodium_crypto_sign_keypair();
$sig = bin2hex(sodium_crypto_sign_detached($pkg, sodium_crypto_sign_secretkey($other_key)));
file_put_contents($work . '/www/sig.txt', $sig);

file_put_contents($work . '/router.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$base = 'http://' . $_SERVER['HTTP_HOST'];
$send = function (int $code, string $body, string $type = 'application/json') {
    http_response_code($code); header('Content-Type: ' . $type); echo $body; exit;
};
if ($path === '/slow/registry.json') { sleep(17); $send(200, '{}'); }
if ($path === '/pkg/ss-test-skin.zip') { $send(200, file_get_contents(__DIR__ . '/www/pkg.zip'), 'application/zip'); }
switch ($path) {
    case '/sig/registry.json':
        $send(200, json_encode(['registry_version' => 1, 'skins' => ['ss-test-skin' => [
            'version' => '1.0',
            'download_url' => $base . '/pkg/ss-test-skin.zip',
            'signature' => trim(file_get_contents(__DIR__ . '/www/sig.txt')),
            'size' => filesize(__DIR__ . '/www/pkg.zip'),
        ]]]));
    case '/pkg404/registry.json':
        $send(200, json_encode(['registry_version' => 1, 'skins' => ['ss-test-skin' => [
            'version' => '1.0',
            'download_url' => $base . '/nopkg/ss-test-skin.zip',
            'signature' => trim(file_get_contents(__DIR__ . '/www/sig.txt')),
            'size' => filesize(__DIR__ . '/www/pkg.zip'),
        ]]]));
    case '/html/registry.json': $send(200, '<html>maintenance</html>', 'text/html');
    case '/403/registry.json':  $send(403, 'forbidden', 'text/plain');
    case '/500/registry.json':  $send(500, 'error', 'text/plain');
    case '/503/registry.json':  $send(503, 'unavailable', 'text/plain');
    case '/moved/registry.json': http_response_code(302); header('Location: ' . $base . '/gone/registry.json'); exit;
}
$send(404, 'not found', 'text/html');
PHP);

$reg_port = $free_port();
$slow_port = $free_port();
$null = stripos(PHP_OS, 'WIN') === 0 ? 'NUL' : '/dev/null';
$servers = [];
foreach ([$reg_port, $slow_port] as $p) {
    $servers[] = proc_open([PHP_BINARY, '-n', '-S', '127.0.0.1:' . $p, $work . '/router.php'],
        [0 => ['file', $null, 'r'], 1 => ['file', $work . '/srv-' . $p . '.log', 'w'], 2 => ['file', $work . '/srv-' . $p . '.log', 'a']], $pipes);
}
// Wait until both answer.
foreach ([$reg_port, $slow_port] as $p) {
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $p, $en, $es, 0.2);
        if ($c) { fclose($c); break; }
        usleep(100000);
    }
}

$L = 'http://127.0.0.1:' . $reg_port;
$DEAD = 'http://127.0.0.1:1/registry.json';

$skins_state = static function () use ($work): string {
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work . '/skins', FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($work . '/skins')));
        $out[$rel] = $f->isDir() ? 'dir' : hash_file('sha256', $f->getPathname());
    }
    ksort($out);
    return hash('sha256', json_encode($out));
};
$skins_before = $skins_state();

$recover = static function (string $default, string $track = 'stable', string $custom = '-', string $dev = '', array $ini = [])
    use ($root, $work, $DEAD): array {
    $args = [PHP_BINARY];
    foreach ($ini as $k => $v) { $args[] = '-d'; $args[] = $k . '=' . $v; }
    array_push($args, __FILE__, '--child', $work, $default, $dev === '' ? $DEAD : $dev, $track, $custom);
    $t = microtime(true);
    $p = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    proc_close($p);
    $line = '';
    foreach (preg_split('/\R/', (string)$out) as $l) if (str_starts_with(trim($l), '{')) $line = trim($l);
    $r = json_decode($line, true);
    if (!is_array($r)) $r = ['ok' => null, 'message' => 'CHILD PRODUCED NO RESULT: ' . trim($out . ' ' . $err)];
    $r['secs'] = round(microtime(true) - $t, 1);
    return $r;
};

$nothing_changed = static function (array $r, string $label) use ($work, $skins_state, $skins_before): void {
    $db = new PDO('sqlite:' . $work . '/site.sqlite');
    $rows = (int)$db->query("SELECT COUNT(*) FROM snap_file_manifest")->fetchColumn();
    rw($r['ok'] === false, "{$label}: Recover reports failure");
    rw(str_contains((string)$r['message'], 'othing was changed'), "{$label}: the message says nothing was changed");
    rw($rows === 0, "{$label}: no integrity record was written ({$rows} rows)");
    rw($skins_state() === $skins_before, "{$label}: the skin directory is byte-for-byte unchanged");
};

$messages = [];
try {
    echo "CLASSIFIER (no network needed)\n";
    require_once $root . '/core/skin-registry.php';
    $has = function_exists('skin_registry_classify_fetch_failure');
    rw($has, 'skin_registry_classify_fetch_failure() exists');
    if ($has) {
        rw(skin_registry_classify_fetch_failure(404, 0, '')['kind'] === 'http', 'HTTP 404 is an answer, not a lost connection');
        rw(skin_registry_classify_fetch_failure(0, 28, 'Operation timed out after 15007 milliseconds')['kind'] === 'timeout', 'curl 28 is a timeout');
        rw(skin_registry_classify_fetch_failure(0, 60, 'SSL certificate problem: certificate has expired')['kind'] === 'tls', 'curl 60 (certificate) is TLS');
        rw(skin_registry_classify_fetch_failure(0, 6, 'Could not resolve host: example.invalid')['kind'] === 'dns', 'curl 6 is a name lookup failure');
        rw(skin_registry_classify_fetch_failure(0, 7, 'Failed to connect')['kind'] === 'connect', 'curl 7 is no connection');
        $d = skin_registry_describe_fetch_failure('https://x.example/registry.json', ['kind' => 'dns', 'http' => 0]);
        rw(str_contains($d['what'], 'host name could not be looked up') && str_contains($d['advice'], 'DNS'),
            'a DNS failure says so and points at DNS and outbound HTTPS');
        // Every advice the describer can give, for every kind and a spread of statuses.
        $cases = [['kind' => 'timeout', 'http' => 0], ['kind' => 'tls', 'http' => 0], ['kind' => 'dns', 'http' => 0],
            ['kind' => 'connect', 'http' => 0], ['kind' => 'no_transport'], null];
        foreach ([400, 401, 403, 404, 410, 418, 429, 500, 502, 503, 504] as $c) $cases[] = ['kind' => 'http', 'http' => $c];
        foreach ($cases as $c) {
            $d = skin_registry_describe_fetch_failure('https://x.example/registry.json', $c);
            $label = ($c['kind'] ?? 'unknown') . (isset($c['http']) && $c['http'] ? ' ' . $c['http'] : '');
            $messages['describe ' . $label] = $d['what'] . ' Next step: ' . $d['advice'];
        }
    }
    // String literals only: a comment explaining the rule must not count.
    $literals = [];
    foreach (token_get_all((string)file_get_contents($root . '/core/skin-registry.php')) as $t) {
        if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) $literals[] = $t[1];
    }
    $waiting = '/\\b(later|wait\\w*|shortly|a minute|in a while)\\b/i';
    $bad = array_values(array_filter($literals, static fn(string $l): bool => preg_match($waiting, $l) === 1));
    rw(count($literals) > 100 && $bad === [], 'no string in core/skin-registry.php offers waiting'
        . ($bad === [] ? ' (' . count($literals) . ' strings read)' : ': ' . implode(' | ', $bad)));

    echo "\n1. NO CONNECTION: connection refused\n";
    $r = $recover($DEAD);
    $messages['refused'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, 'refused');
    rw(str_contains($r['message'], 'could not connect to the skin registry at ' . $DEAD . ': no connection could be made'),
        'says the server could not connect, and names the URL');
    rw(str_contains($r['message'], "Next step: Ask your web host to check this server's outbound HTTPS"),
        'next step: the host\'s outbound HTTPS');
    rw(!str_contains($r['message'], 'answered HTTP'), 'does not claim the registry answered');

    echo "\n2. NO CONNECTION: TLS handshake fails\n";
    $tls = 'https://127.0.0.1:' . $reg_port . '/sig/registry.json';
    $r = $recover($tls);
    $messages['tls'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, 'tls');
    rw(str_contains($r['message'], 'could not connect to the skin registry at ' . $tls . ': the secure (TLS) connection failed'),
        'names TLS as the cause, with the URL');
    rw(str_contains($r['message'], 'certificate (CA) bundle'), 'next step: the host\'s outbound HTTPS and CA bundle');

    echo "\n3. NO CONNECTION: timeout (curl only, so this costs one 15 s timeout, not two)\n";
    $slow = 'http://127.0.0.1:' . $slow_port . '/slow/registry.json';
    $r = $recover($slow, 'stable', '-', '', ['allow_url_fopen' => '0']);
    $messages['timeout'] = $r['message'];
    echo "        -> {$r['message']} ({$r['secs']} s)\n";
    $nothing_changed($r, 'timeout');
    rw(str_contains($r['message'], 'could not connect to the skin registry at ' . $slow . ': the request timed out'),
        'says the request timed out, with the URL');
    rw(str_contains($r['message'], "Next step: Ask your web host to check this server's outbound HTTPS to the address above."),
        'next step: the host\'s outbound HTTPS to the named address');

    echo "\n4. ANSWERED HTTP 404\n";
    $u = $L . '/missing/registry.json';
    $r = $recover($u);
    $messages['404'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, '404');
    rw(str_contains($r['message'], 'The skin registry at ' . $u . ' answered HTTP 404'), 'says the registry answered HTTP 404, with the URL used');
    rw(str_contains($r['message'], 'Next step: The address is wrong'), 'next step: the address is wrong');
    rw(str_contains($r['message'], 'Check the address above, then report this message on the Community Forum (under Help in the admin menu)'),
        'next step: check the address, then report it on the Community Forum');
    // Codex review 21252: there is no Settings control for the registry address, so no message sends the owner to one.
    rw(!str_contains($r['message'], 'skin_registry_url') && !str_contains($r['message'], 'in Settings'),
        'does not point the owner at a Settings control that does not exist');
    rw(!str_contains($r['message'], 'Could not reach') && !str_contains($r['message'], 'could not connect'),
        'does not say the server could not be reached');

    echo "\n4b. REDIRECT TO A MISSING PAGE, NO CURL (streams only; Codex review)\n";
    $u = $L . '/moved/registry.json';
    $r = $recover($u, 'stable', '-', '', ['disable_functions' => 'curl_init,curl_exec,curl_setopt,curl_setopt_array']);
    $messages['302-404-streams'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, '302 then 404, streams');
    rw(str_contains($r['message'], 'answered HTTP 404'), 'streams path reports the FINAL status (404), not the redirect');
    rw(!str_contains($r['message'], 'answered HTTP 302'), 'streams path does not report the redirect status');
    rw(str_contains($r['message'], 'Next step: The address is wrong'), 'streams path gives the 404 next step');

    echo "\n4c. THE REGISTRY LISTS THE SKIN BUT ITS PACKAGE ANSWERS HTTP 404\n";
    $r = $recover($L . '/pkg404/registry.json');
    $messages['package-404'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, 'package 404');
    rw(str_contains($r['message'], 'the registry lists skin ss-test-skin, but its package answered HTTP 404'),
        'names the skin and the 404 its package answered');
    // Codex review 21252: a custom feed's package address can be private or signed, and the
    // owner is told to post this message publicly, so the address is not in it.
    rw(!str_contains($r['message'], '/nopkg/') && !str_contains($r['message'], 'http://') && !str_contains($r['message'], 'https://'),
        'does not include the package address in a message the owner is told to post');
    rw(str_contains($r['message'], "the package is missing from the registry's server"), 'says what the 404 means');
    rw(str_contains($r['message'], 'Next step: Report this on the Community Forum (under Help in the admin menu), naming the skin and the HTTP 404'),
        'next step: report it on the Community Forum, naming the skin and the status');

    echo "\n5. ANSWERED HTTP 403\n";
    $u = $L . '/403/registry.json';
    $r = $recover($u);
    $messages['403'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, '403');
    rw(str_contains($r['message'], 'The skin registry at ' . $u . ' answered HTTP 403'), 'says the registry answered HTTP 403, with the URL');
    rw(str_contains($r['message'], "may be blocked by the registry's host. Contact your web host"),
        'next step: this server may be blocked; contact your web host');

    echo "\n6. ANSWERED HTTP 500\n";
    $u = $L . '/500/registry.json';
    $r = $recover($u);
    $messages['500'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, '500');
    rw(str_contains($r['message'], 'The skin registry at ' . $u . ' answered HTTP 500'), 'says the registry answered HTTP 500, with the URL');
    rw(str_contains($r['message'], "Next step: The fault is on the registry's server, not this site. Report this message on the Community Forum (under Help in the admin menu).")
        , 'next step: the fault is the registry\'s; report it on the Community Forum');

    echo "\n7. ANSWERED 200, BUT NOT A REGISTRY\n";
    $u = $L . '/html/registry.json';
    $r = $recover($u);
    $messages['not-registry'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, 'not a registry');
    rw(str_contains($r['message'], 'The skin registry at ' . $u . ' answered, but what it sent is not a skin registry'),
        'says it answered with something that is not a registry, with the URL');
    rw(str_contains($r['message'], 'Next step: Check the address above'), 'next step: check the address');
    rw(str_contains($r['message'], 'Check the address above, then report this message on the Community Forum (under Help in the admin menu)'),
        'and then report it on the Community Forum');

    echo "\n8. A CONFIGURED ADDRESS 404s AND THE BUILT-IN DEFAULT 503s\n";
    $cu = $L . '/missing/registry.json';
    $du = $L . '/503/registry.json';
    $r = $recover($du, 'stable', $cu);
    $messages['both'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, 'configured + default');
    rw(str_contains($r['message'], 'The skin registry at ' . $cu . ' answered HTTP 404')
        && str_contains($r['message'], 'The built-in default was tried as well. The skin registry at ' . $du . ' answered HTTP 503'),
        'names both addresses and what each answered');
    rw(str_contains($r['message'], 'The address is wrong') && str_contains($r['message'], "Also: The fault is on the registry's server"),
        'and gives the next step for each');

    echo "\n9. DEV TRACK: BOTH FEEDS 404\n";
    $r = $recover($L . '/missing/registry.json', 'dev', '-', $L . '/missing/registry-dev.json');
    $messages['dev-both'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, 'dev both');
    rw(str_contains($r['message'], 'answered HTTP 404') && str_contains($r['message'], 'The address is wrong'),
        'the dev-track message carries the classified cause and next step too');

    echo "\n10. EVERY REGISTRY FAILURE DROPS THE OLD FIXED SENTENCE\n";
    foreach ($messages as $k => $m) {
        rw(!str_contains((string)$m, 'Try again when Smack Central is reachable'), "{$k}: no longer says \"Try again when Smack Central is reachable\"");
        rw(preg_match($waiting, (string)$m) !== 1, "{$k}: does not offer waiting as the next step");
        rw($k === 'signature' || str_contains((string)$m, 'Next step: '), "{$k}: gives a next step");
    }
    rw(count(array_unique([$messages['refused'], $messages['404'], $messages['403'], $messages['500']])) === 4,
        'refused, 404, 403 and 500 give four different messages');

    echo "\n11. SIGNATURE FAILS ON RECOVER (package signed with a key this core does not hold)\n";
    $r = $recover($L . '/sig/registry.json');
    $messages['signature'] = $r['message'];
    echo "        -> {$r['message']}\n";
    $nothing_changed($r, 'signature');
    rw($r['message'] === 'Recovery failed and nothing was changed: Signature verification FAILED. The download may have been tampered with.',
        'the original refusal reaches the owner unchanged, with nothing appended');

    echo "\n12. THE INSTALL ITSELF STILL REFUSES (verification unchanged)\n";
    $src = (string)file_get_contents($root . '/core/skin-registry.php');
    rw(str_contains($src, "if (!sodium_crypto_sign_verify_detached(\$sig_bin, \$zip_data, \$key_bin)) {"),
        'the Ed25519 check in skin_registry_install() is still the same call');
} finally {
    foreach ($servers as $h) if (is_resource($h)) { proc_terminate($h); @proc_close($h); }
    $rm = static function (string $d) use (&$rm): void {
        foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) ? $rm($f) : @unlink($f);
        @rmdir($d);
    };
    $rm($work);
}

echo "\n{$pass} checks, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
// ===== SNAPSMACK EOF =====
