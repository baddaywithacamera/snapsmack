<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

/**
 * NO TEST MAY REACH A LIVE SERVICE.
 *
 * A test that copied a whole site and opened every admin page registered a
 * throwaway site on the real forum each time it ran (SS-2242). This guard makes
 * that impossible for every test a runner starts.
 *
 * lg_start() opens a small listener on this computer and points every child
 * process at it as its web proxy. The listener refuses every address and writes
 * down who asked for what. Calls to this computer itself do not go through it.
 *
 * COVERS: PHP curl, PHP's own web reads, Python, Node, and the browsers Node
 * starts. DOES NOT COVER: a test started by hand without a runner, a child PHP
 * started with -n, or code that opens a raw socket or names its own proxy.
 */

/** Start the guard for this process and everything it starts afterwards. */
function lg_start(): array
{
    $dir = str_replace('\\', '/', sys_get_temp_dir()) . '/ss-live-guard-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open([PHP_BINARY, __FILE__, '--listen', $dir],
        [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes);
    for ($i = 0; $i < 100 && !is_file("{$dir}/port"); $i++) usleep(50000);
    $port = (int)@file_get_contents("{$dir}/port");
    if ($port === 0) throw new RuntimeException('the live-service guard did not start, so no test may run');

    file_put_contents("{$dir}/prepend.php", "<?php stream_context_set_default(['http' => ['proxy' => 'tcp://127.0.0.1:{$port}', 'request_fulluri' => true]]);\n");
    file_put_contents("{$dir}/guard.ini", "auto_prepend_file=\"{$dir}/prepend.php\"\n");
    // A browser does not read the proxy settings, so it is told to find no outside address.
    file_put_contents("{$dir}/guard.cjs", "const cp = require('child_process'); const real = cp.spawn;\n"
        . "cp.spawn = function (cmd, args, ...rest) {\n"
        . "  if (Array.isArray(args) && args.some(a => String(a).startsWith('--remote-debugging')) && !args.some(a => String(a).startsWith('--host-resolver-rules')))\n"
        . "    args = ['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost', ...args];\n"
        . "  return real.call(this, cmd, args, ...rest);\n};\n");
    $before = [];
    foreach (['http_proxy', 'https_proxy', 'all_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'no_proxy', 'NO_PROXY',
        'NODE_USE_ENV_PROXY', 'NODE_OPTIONS', 'PHP_INI_SCAN_DIR'] as $name) $before[$name] = getenv($name);
    $url = "http://127.0.0.1:{$port}";
    foreach (['http_proxy', 'https_proxy', 'all_proxy'] as $name) { putenv("{$name}={$url}"); putenv(strtoupper($name) . "={$url}"); }
    foreach (['no_proxy', 'NO_PROXY'] as $name) putenv("{$name}=127.0.0.1,localhost,::1");
    putenv('NODE_USE_ENV_PROXY=1');
    putenv('NODE_OPTIONS=' . trim((string)getenv('NODE_OPTIONS') . " --require={$dir}/guard.cjs"));
    // A leading separator keeps PHP's own folder of settings as well.
    putenv('PHP_INI_SCAN_DIR=' . (string)getenv('PHP_INI_SCAN_DIR') . PATH_SEPARATOR . $dir);
    return ['dir' => $dir, 'proc' => $proc, 'read' => 0, 'before' => $before];
}

/** The outside addresses asked for since the last call, each once. */
function lg_hits(array &$guard): array
{
    $all = (string)@file_get_contents($guard['dir'] . '/asked');
    $new = substr($all, $guard['read']);
    $guard['read'] = strlen($all);
    return array_values(array_unique(array_filter(explode("\n", $new))));
}

/** Stop the guard and put the settings back: a release still has to reach GitHub. */
function lg_stop(array $guard): void
{
    foreach ($guard['before'] as $name => $value) putenv($value === false ? $name : "{$name}={$value}");
    proc_terminate($guard['proc']);
    proc_close($guard['proc']);
    foreach (glob($guard['dir'] . '/*') ?: [] as $f) @unlink($f);
    @rmdir($guard['dir']);
}

if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--listen' && realpath((string)$argv[0]) === __FILE__) {
    $dir = (string)$argv[2];
    $server = stream_socket_server('tcp://127.0.0.1:0');
    file_put_contents("{$dir}/port", substr(strrchr((string)stream_socket_get_name($server, false), ':'), 1));
    $until = time() + 6 * 3600;   // a runner that was stopped cannot stop us, so we stop ourselves
    while (is_dir($dir) && time() < $until) {
        $client = @stream_socket_accept($server, 5);
        if (!$client) continue;
        stream_set_timeout($client, 2);
        $line = (string)fgets($client, 4096);
        // "CONNECT host:443 HTTP/1.1" or "GET http://host/path HTTP/1.1"
        $target = explode(' ', trim($line))[1] ?? '';
        $host = str_contains($target, '://') ? (string)parse_url($target, PHP_URL_HOST) : (string)preg_replace('/:\d+$/', '', $target);
        if ($host !== '') file_put_contents("{$dir}/asked", strtolower($host) . "\n", FILE_APPEND);
        for ($i = 0; $i < 60 && !in_array(fgets($client, 8192), ["\r\n", "\n", false], true); $i++);
        fwrite($client, "HTTP/1.1 403 Refused by the SNAPSMACK test guard\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($client);
    }
}
// ===== SNAPSMACK EOF =====
