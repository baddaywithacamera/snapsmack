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
 * started with -n, a plain http:// read by PHP with its own settings, or code
 * that opens a raw socket or names its own proxy. A secure PHP read from this
 * computer works, but it does not follow redirects and $http_response_header is
 * not filled in for it.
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

    // PHP's own web reads do not know the "not for this computer" setting, so the
    // listener passes those on. Secure reads are replaced outright, because code
    // that brings its own settings would otherwise go straight out.
    file_put_contents("{$dir}/prepend.php", <<<PHP
<?php
stream_context_set_default(['http' => ['proxy' => 'tcp://127.0.0.1:{$port}', 'request_fulluri' => true]]);
// A web server with a router page runs this twice in one request.
if (!class_exists('SnapTestGuardHttps', false) && in_array('https', stream_get_wrappers(), true)) {
    final class SnapTestGuardHttps {
        public \$context;
        private \$real;
        public function stream_open(string \$path, string \$mode): bool {
            if (in_array(strtolower((string)parse_url(\$path, PHP_URL_HOST)), ['127.0.0.1', 'localhost', '[::1]'], true)) {
                \$options = stream_context_get_options(\$this->context ?? stream_context_get_default());
                unset(\$options['http']['proxy'], \$options['http']['request_fulluri']);
                \$options['http']['follow_location'] = 0;   // a redirect could lead off this computer
                stream_wrapper_restore('https');
                try { \$this->real = fopen(\$path, \$mode, false, stream_context_create(\$options)); }
                finally { stream_wrapper_unregister('https'); stream_wrapper_register('https', self::class, STREAM_IS_URL); }
                return \$this->real !== false;
            }
            file_put_contents('{$dir}/asked', strtolower((string)parse_url(\$path, PHP_URL_HOST)) . "\\n", FILE_APPEND);
            return false;
        }
        public function stream_read(int \$count): string|false { return fread(\$this->real, \$count); }
        public function stream_eof(): bool { return feof(\$this->real); }
        public function stream_stat(): array|false { return fstat(\$this->real); }
        public function stream_set_option(int \$option, int \$a, ?int \$b): bool { return false; }
        public function stream_close(): void { fclose(\$this->real); }
    }
    stream_wrapper_unregister('https');
    stream_wrapper_register('https', 'SnapTestGuardHttps', STREAM_IS_URL);
}
PHP);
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
    $peer = [];      // each open connection and the other end it is joined to
    $waiting = [];   // connections whose request has not fully arrived
    $socket = [];
    $close = static function ($s) use (&$peer, &$waiting, &$socket): void {
        unset($peer[(int)$s], $waiting[(int)$s], $socket[(int)$s]);
        fclose($s);
    };
    while (is_dir($dir) && time() < $until) {
        $read = [$server, ...array_values($socket)];
        $w = $x = null;
        if (!@stream_select($read, $w, $x, 5)) continue;
        foreach ($read as $s) {
            if ($s === $server) {
                if ($c = @stream_socket_accept($server, 0)) { $socket[(int)$c] = $c; $waiting[(int)$c] = ''; }
                continue;
            }
            if (!isset($socket[(int)$s])) continue;   // closed earlier in this round
            $data = (string)fread($s, 65536);
            $other = $peer[(int)$s] ?? null;
            if ($other !== null) {
                if ($data !== '') @fwrite($other, $data);
                elseif (feof($s)) { $close($other); $close($s); }
                continue;
            }
            $waiting[(int)$s] .= $data;
            if (!str_contains($waiting[(int)$s], "\r\n\r\n")) {
                if (feof($s) || strlen($waiting[(int)$s]) > 262144) $close($s);
                continue;
            }
            // "CONNECT host:443 HTTP/1.1" or "GET http://host/path HTTP/1.1"
            [$line, $rest] = explode("\r\n", $waiting[(int)$s], 2);
            [$verb, $target] = explode(' ', $line) + ['', ''];
            $url = parse_url(str_contains($target, '://') ? $target : "http://{$target}") ?: [];
            $host = strtolower((string)($url['host'] ?? ''));
            if (in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)) {
                $up = @stream_socket_client('tcp://' . ($host === '[::1]' ? $host : '127.0.0.1') . ':' . ($url['port'] ?? 80), $n, $e, 2);
                if (!$up) { @fwrite($s, "HTTP/1.1 502 Nothing answers there\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"); $close($s); continue; }
                if ($verb === 'CONNECT') fwrite($s, "HTTP/1.1 200 Connected\r\n\r\n");
                else fwrite($up, $verb . ' ' . ($url['path'] ?? '/') . (isset($url['query']) ? '?' . $url['query'] : '') . " HTTP/1.1\r\n" . $rest);
                unset($waiting[(int)$s]);
                $socket[(int)$up] = $up; $peer[(int)$up] = $s; $peer[(int)$s] = $up;
                continue;
            }
            if ($host !== '') file_put_contents("{$dir}/asked", $host . "\n", FILE_APPEND);
            @fwrite($s, "HTTP/1.1 403 Refused by the SNAPSMACK test guard\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            $close($s);
        }
    }
}
// ===== SNAPSMACK EOF =====
