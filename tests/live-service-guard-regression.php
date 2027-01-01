<?php
declare(strict_types=1);
/**
 * No test a runner starts may reach a live service (tools/_build/live-guard.php).
 * Every address here ends in .invalid, which can never exist, so this test
 * cannot reach anything either way. What it proves is that the guard was asked.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
require $root . '/tools/_build/live-guard.php';
$fails = 0;
$check = static function (string $what, bool $ok, string $detail = '') use (&$fails): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : " -- {$detail}") . "\n";
    if (!$ok) $fails++;
};
$proxy = getenv('https_proxy');
$guard = lg_start();
$file = $guard['dir'] . '/child.php';
$run = static function (string $php) use ($file, &$guard): array {
    file_put_contents($file, '<?php ' . $php);
    $out = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1'));
    return [$out, lg_hits($guard)];
};
try {
    $curl = static fn(string $url): string => "\$c = curl_init('{$url}'); curl_setopt_array(\$c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]); curl_exec(\$c); echo curl_getinfo(\$c, CURLINFO_HTTP_CODE), ' ', curl_errno(\$c);";
    [$out, $asked] = $run($curl('https://curl-https.invalid/x'));
    $check('PHP curl over https is refused and written down', $asked === ['curl-https.invalid'], $out);
    [$out, $asked] = $run($curl('http://curl-http.invalid/x'));
    $check('PHP curl over http is refused and written down', $asked === ['curl-http.invalid'] && str_starts_with($out, '403'), $out);
    [$out, $asked] = $run("echo @file_get_contents('http://read.invalid/x') === false ? 'refused' : 'read';");
    $check('a plain PHP web read is refused and written down', $asked === ['read.invalid'] && $out === 'refused', $out);

    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    // With a router page, as the whole-site tests have: PHP then runs the guard's own file twice.
    file_put_contents($guard['dir'] . '/router.php', '<?php return false;');
    $web = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $guard['dir'], $guard['dir'] . '/router.php'], [['pipe', 'r'], ['file', $guard['dir'] . '/w', 'w'], ['file', $guard['dir'] . '/w', 'a']], $pipes);
    for ($i = 0; $i < 60; $i++) { if ($s = @fsockopen('127.0.0.1', $port, $n, $e, 0.2)) { fclose($s); break; } usleep(100000); }
    [$out, $asked] = $run($curl("http://127.0.0.1:{$port}/port"));
    $check('a test\'s own site on this computer still answers', $asked === [] && str_starts_with($out, '200'), $out);
    file_put_contents($guard['dir'] . '/echo.php', '<?php echo $_SERVER["REQUEST_METHOD"], " ", $_GET["q"] ?? "", " ", file_get_contents("php://input");');
    [$out, $asked] = $run("echo file_get_contents('http://127.0.0.1:{$port}/echo.php?q=a');");
    $check('and answers a plain PHP web read, through a router page', $asked === [] && $out === 'GET a', $out);
    [$out, $asked] = $run("stream_context_set_default(['http' => ['method' => 'POST', 'content' => 'body']]); echo file_get_contents('http://localhost:{$port}/echo.php?q=b'), ' ', \$http_response_header[0];");
    $check('with its method, body and headers', $asked === [] && str_contains($out, 'POST b body HTTP/1.'), $out);
    [$out, $asked] = $run("echo @file_get_contents('https://own.invalid/x', false, stream_context_create(['http' => ['timeout' => 3]])) === false ? 'refused' : 'read';");
    $check('a secure PHP read with its own settings is refused and written down', $asked === ['own.invalid'] && $out === 'refused', $out . implode(',', $asked));
    proc_terminate($web); proc_close($web);

    // A secure site on this computer, with a certificate made for this run.
    file_put_contents($guard['dir'] . '/tls.cnf', "[req]\ndistinguished_name=d\n[d]\n");
    $ssl = ['config' => $guard['dir'] . '/tls.cnf', 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
    $key = openssl_pkey_new($ssl);
    $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key, $ssl), null, $key, 1, $ssl);
    openssl_x509_export($cert, $certPem); openssl_pkey_export($key, $keyPem, null, $ssl);
    file_put_contents($guard['dir'] . '/tls.pem', $certPem . $keyPem);
    file_put_contents($guard['dir'] . '/tls.php', '<?php $s = stream_socket_server("ssl://127.0.0.1:' . $port . '", $n, $e, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,'
        . ' stream_context_create(["ssl" => ["local_cert" => __DIR__ . "/tls.pem"]])); while (true) { $c = @stream_socket_accept($s, 30); if (!$c) continue;'
        . ' $l = fgets($c); while (trim((string)fgets($c)) !== ""); fwrite($c, str_contains($l, "/away") ? "HTTP/1.0 302 Found\r\nLocation: https://127.0.0.1:' . $port . '/followed\r\n\r\nstayed" : "HTTP/1.0 200 OK\r\n\r\nsecure " . $l); fclose($c); }');
    $web = proc_open([PHP_BINARY, $guard['dir'] . '/tls.php'], [['pipe', 'r'], ['file', $guard['dir'] . '/w2', 'w'], ['file', $guard['dir'] . '/w2', 'a']], $pipes);
    for ($i = 0; $i < 60; $i++) { if ($s = @fsockopen('127.0.0.1', $port, $n, $e, 0.2)) { fclose($s); break; } usleep(100000); }
    $trust = "['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]";
    [$out, $asked] = $run("echo file_get_contents('https://localhost:{$port}/own', false, stream_context_create({$trust}));");
    $check('a secure site on this computer answers a PHP read with its own settings', $asked === [] && str_starts_with($out, 'secure GET /own'), $out);
    [$out, $asked] = $run("stream_context_set_default({$trust}); echo file_get_contents('https://127.0.0.1:{$port}/default');");
    $check('and one with the usual settings', $asked === [] && str_starts_with($out, 'secure GET /default'), $out);
    [$out, $asked] = $run("echo file_get_contents('https://127.0.0.1:{$port}/away', false, stream_context_create(['http' => ['follow_location' => 1]] + {$trust}));");
    $check('a redirect from it is not followed, even when the test asks for that', $asked === [] && $out === 'stayed', $out);
    [$out, $asked] = $run("\$c = curl_init('https://127.0.0.1:{$port}/tunnel'); curl_setopt_array(\$c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_NOPROXY => '', CURLOPT_TIMEOUT => 10]); echo curl_exec(\$c);");
    $check('and a tool that goes through the guard for everything', $asked === [] && str_starts_with($out, 'secure GET /tunnel'), $out);
    proc_terminate($web); proc_close($web);

    $js = $guard['dir'] . '/child.cjs';
    file_put_contents($js, "fetch('https://node.invalid/x').then(() => console.log('read'), () => console.log('refused'));");
    $out = trim((string)shell_exec('node ' . escapeshellarg($js) . ' 2>&1'));
    $asked = lg_hits($guard);
    $check('Node is refused and written down', $asked === ['node.invalid'] && str_contains($out, 'refused'), $out . ' ' . implode(',', $asked));
    file_put_contents($js, "const cp = require('child_process'); cp.spawn(process.execPath, ['-e', 'console.log(process.argv.slice(1).join(\" \"))', '--', '--remote-debugging-port=0'], {stdio: 'inherit'});");
    $out = (string)shell_exec('node ' . escapeshellarg($js) . ' 2>&1');
    // The release run's own function, lifted out, because loading that file starts a release.
    preg_match('/^function rf_guarded_test\(.*?^\}/ms', (string)file_get_contents($root . '/tools/release-flow.php'), $m);
    eval($m[0]);
    file_put_contents($file, "<?php @file_get_contents('https://failed.invalid/x'); echo 'it broke'; exit(3);");
    [$code, $said] = rf_guarded_test($file, $guard);
    $check('the release run names the host when the test fails', $code === 3 && str_contains($said, 'it broke') && str_contains($said, 'child.php asked for failed.invalid'), $said);
    file_put_contents($file, "<?php @file_get_contents('https://passed.invalid/x');");
    [$code, $said] = rf_guarded_test($file, $guard);
    $check('and when it passes', $code === 0 && str_contains($said, 'child.php asked for passed.invalid'), $said);
    $check('a browser started by a test is told to find no outside address', str_contains($out, 'host-resolver-rules') || str_contains($out, 'bad option'), $out);
} finally {
    $dir = $guard['dir'];
    lg_stop($guard);
}
$check('the guard cleans up after itself', !is_dir($dir));
$check('and puts the settings back, so a release can still reach GitHub', getenv('https_proxy') === $proxy);
$check('the release run starts the guard too', str_contains((string)file_get_contents($root . '/tools/release-flow.php'), '$guard = lg_start();'));
$check('the suite runner starts the guard before any test',
    strpos((string)file_get_contents($root . '/tools/run-suite.php'), '$guard = lg_start();') < strpos((string)file_get_contents($root . '/tools/run-suite.php'), 'rs_run_test($root, $path)'));
echo ($fails ? "FAILED: {$fails}" : 'PASSED: no test can reach a live service through a runner') . "\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
