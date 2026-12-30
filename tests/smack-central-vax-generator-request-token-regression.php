<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: preserve the canonical EOF marker below.

// The VAX Generator's CREATE and DELETE forms carry the page's request token,
// and a post without it changes nothing. Runs the real smack-central/sc-vax.php
// on loopback with a fixture session (the same pattern as the network alert
// request-token test). A throwaway signing key is generated here; no real key.
$scratch = sys_get_temp_dir() . '/sc-vax-token-' . bin2hex(random_bytes(6));
$server = null;
$checks = 0;

function vt_check(bool $ok, string $message): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
    echo "PASS {$message}\n";
}

try {
    if (!function_exists('sodium_crypto_sign_keypair')) throw new RuntimeException('sodium is required.');
    mkdir($scratch . '/sessions', 0700, true);
    mkdir($scratch . '/releases/vax', 0755, true);
    $root = dirname(__DIR__);
    copy($root . '/smack-central/sc-vax.php', $scratch . '/sc-vax.php');
    copy($root . '/smack-central/sc-vax-signed.php', $scratch . '/sc-vax-signed.php');
    $keypair = sodium_crypto_sign_keypair();
    $secret = sodium_bin2hex(sodium_crypto_sign_secretkey($keypair));

    file_put_contents($scratch . '/sc-auth.php', "<?php\n"
        . "session_save_path(__DIR__ . '/sessions');\n"
        . "session_start();\n"
        . "\$_SESSION['sc_admin_id'] = 1;\n"
        . "define('RELEASES_DIR', __DIR__ . '/releases/');\n"
        . "define('RELEASES_URL', 'http://127.0.0.1/releases/');\n"
        . "define('SMACK_RELEASE_PRIVKEY', '{$secret}');\n");
    foreach (['sc-layout-top.php', 'sc-layout-bottom.php'] as $file) {
        file_put_contents($scratch . '/' . $file, '<?php');
    }

    $port = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($port === false) throw new RuntimeException($error, $errno);
    $address = stream_socket_get_name($port, false);
    fclose($port);
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $scratch], [
        0 => ['pipe', 'r'],
        1 => ['file', $scratch . '/server.log', 'a'],
        2 => ['file', $scratch . '/server.log', 'a'],
    ], $pipes, $scratch);
    if (!is_resource($server)) throw new RuntimeException('Could not start the local PHP server.');
    fclose($pipes[0]);
    $listening = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.15);
        if ($socket !== false) { fclose($socket); $listening = true; break; }
        usleep(100000);
    }
    if (!$listening) throw new RuntimeException('The local PHP server did not start.');

    $request = static function (?array $form = null, string $cookie = '') use ($address): array {
        $headers = $cookie === '' ? [] : ['Cookie: ' . $cookie];
        if ($form !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $context = stream_context_create(['http' => [
            'method' => $form === null ? 'GET' : 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $form === null ? '' : http_build_query($form),
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $body = file_get_contents('http://' . $address . '/sc-vax.php', false, $context);
        if ($body === false) throw new RuntimeException('The local request failed.');
        $response = implode("\n", $http_response_header ?? []);
        preg_match('/^HTTP\/\S+ (\d+)/', $response, $status);
        preg_match('/Set-Cookie: ([^;]+)/i', $response, $set);
        return ['status' => (int)($status[1] ?? 0), 'body' => $body, 'cookie' => $set[1] ?? $cookie];
    };

    // A signed-in page load issues the session and its token.
    $page = $request();
    vt_check($page['status'] === 200 && $page['cookie'] !== '', 'the signed-in page loads and sets a session');
    $cookie = $page['cookie'];
    preg_match_all('/name="csrf" value="([0-9a-f]{64})"/', $page['body'], $tokens);
    vt_check(count(array_unique($tokens[1])) === 1 && count($tokens[1]) >= 2,
        'the create and upload forms carry the same page token (' . count($tokens[1]) . ' fields)');
    $token = $tokens[1][0];

    $vax = $scratch . '/releases/vax/';
    $plant = static function (string $pkg) use ($vax): void {
        file_put_contents($vax . $pkg . '.vax', "VAX-PKG: {$pkg}\nVAX-TOKEN: " . str_repeat('a', 64) . "\nVAX-EXPIRES: 0\n----\nSELECT 1;\n");
        file_put_contents($vax . $pkg . '.vax.sig', str_repeat('0', 128));
    };

    // The listed payload's DELETE form carries the token too.
    $plant('vax-keep');
    $listed = $request(null, $cookie);
    vt_check(preg_match('/value="delete">\s*<input type="hidden" name="csrf" value="' . $token . '">/', $listed['body']) === 1,
        'the DELETE form of a listed payload carries the page token');

    // DELETE without a token, or with a wrong one, removes nothing.
    foreach (['no token' => null, 'a wrong token' => str_repeat('b', 64)] as $label => $sent) {
        $form = ['action' => 'delete', 'pkg' => 'vax-keep'];
        if ($sent !== null) $form['csrf'] = $sent;
        $res = $request($form, $cookie);
        vt_check(is_file($vax . 'vax-keep.vax') && is_file($vax . 'vax-keep.vax.sig'),
            "DELETE with {$label} removes nothing");
        vt_check(str_contains($res['body'], 'Reload the VAX Generator page and try again.'),
            "DELETE with {$label} says to reload the page");
    }

    // CREATE without a token writes nothing.
    $before = glob($vax . '*') ?: [];
    $res = $request(['action' => 'create', 'pkg' => 'vax-forged', 'sql' => 'SELECT 1;', 'expires' => '0'], $cookie);
    vt_check(!is_file($vax . 'vax-forged.vax') && (glob($vax . '*') ?: []) == $before,
        'CREATE with no token writes no payload');
    vt_check(str_contains($res['body'], 'Reload the VAX Generator page and try again.'),
        'CREATE with no token says to reload the page');

    // With the page's token both still work as before.
    $res = $request(['action' => 'create', 'pkg' => 'vax-real', 'sql' => 'SELECT 1;', 'expires' => '0', 'csrf' => $token], $cookie);
    vt_check(is_file($vax . 'vax-real.vax') && is_file($vax . 'vax-real.vax.sig'),
        'CREATE with the page token writes the payload and its signature');
    $res = $request(['action' => 'delete', 'pkg' => 'vax-keep', 'csrf' => $token], $cookie);
    vt_check(!is_file($vax . 'vax-keep.vax') && !is_file($vax . 'vax-keep.vax.sig'),
        'DELETE with the page token removes the payload and its signature');
    vt_check(str_contains($res['body'], 'Deleted: vax-keep.vax'), 'DELETE with the page token reports what it removed');

    echo "VAX Generator request tokens: {$checks} checks passed.\n";
    $exit = 0;
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . "\n");
    if (is_file($scratch . '/server.log')) fwrite(STDERR, (string)file_get_contents($scratch . '/server.log'));
    $exit = 1;
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if (is_dir($scratch)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $entry) { $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname()); }
        @rmdir($scratch);
    }
}
exit($exit);

// ===== SNAPSMACK EOF =====
