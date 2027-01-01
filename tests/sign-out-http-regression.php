<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * Signing out, over HTTP, with the real core/session-store.php and logout.php.
 * NOT COVERED: a full sign-in with a password and 2FA, and Apache or nginx.
 */
$root = dirname(__DIR__);
$work = str_replace('\\', '/', sys_get_temp_dir()) . '/sign-out-' . bin2hex(random_bytes(5));
$fails = 0;
$check = static function (string $what, bool $ok, string $detail = '') use (&$fails): void {
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $detail === '' ? '' : " -- {$detail}") . "\n";
    if (!$ok) $fails++;
};
mkdir("{$work}/core", 0777, true);
copy("{$root}/core/session-store.php", "{$work}/core/session-store.php");
copy("{$root}/logout.php", "{$work}/logout.php");
file_put_contents("{$work}/in.php", "<?php require __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();"
    . " if (isset(\$_GET['in'])) \$_SESSION['user_login'] = \$_GET['in']; echo \$_SESSION['user_login'] ?? 'nobody';");
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$web = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $work], [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes);
for ($i = 0; $i < 60; $i++) { if ($s = @fsockopen('127.0.0.1', $port, $n, $e, 0.2)) { fclose($s); break; } usleep(100000); }
$get = static function (string $page, string $id = '') use ($port): array {
    $curl = curl_init("http://127.0.0.1:{$port}{$page}");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_COOKIE => $id === '' ? '' : session_name() . '=' . $id]);
    return explode("\r\n\r\n", (string)curl_exec($curl), 2) + ['', ''];
};
try {
    [$head] = $get('/in.php?in=owner');
    preg_match('/^Set-Cookie: ' . preg_quote(session_name(), '/') . '=([^;\r]+)/mi', $head, $m);
    $id = $m[1] ?? '';
    [$head2] = $get('/in.php?in=phone');
    preg_match('/^Set-Cookie: ' . preg_quote(session_name(), '/') . '=([^;\r]+)/mi', $head2, $m2);
    $check('the owner is signed in, on two devices', $id !== '' && trim($get('/in.php', $id)[1]) === 'owner' && trim($get('/in.php', $m2[1] ?? '')[1]) === 'phone');
    [$head] = $get('/logout.php', $id);
    $check('sign out answers with a redirect', (bool)preg_match('/^HTTP\/\S+ 302/', $head), strtok($head, "\r\n"));
    $check('the browser is told to drop the cookie', (bool)preg_match('/^Set-Cookie: ' . preg_quote(session_name(), '/') . '=(deleted)?;[^\r]*path=\//mi', $head), $head);
    $check('the session is over on the server', trim($get('/in.php', $id)[1]) === 'nobody');
    $check('the other device stays signed in', trim($get('/in.php', $m2[1] ?? '')[1]) === 'phone');
    $check('signing out with no session is harmless', (bool)preg_match('/^HTTP\/\S+ 302/', $get('/logout.php')[0]));
} finally {
    proc_terminate($web); proc_close($web); usleep(300000);
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($all as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($work);
}
echo ($fails ? "FAIL: {$fails} check(s)" : 'PASS: signing out') . "\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
