<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.
//
// SS-1904: once the fleet login address expires, blogs refuse sign-in and tell
// the owner to rotate it from the hub. The hub used to send its own admin to
// the Login Address page and kept Fleet Settings, the only page that rotates,
// out of reach. This runs the REAL sign-in gate (core/auth-smack.php) and the
// REAL Fleet Settings page on a local port, signed in as an admin, with a
// sqlite database. Only the admin header, sidebar and footer are blank. Nothing
// here reaches a live site.

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/snap-ss1904-' . bin2hex(random_bytes(6));
mkdir($work . '/core', 0777, true);
$passed = 0;
$failed = 0;
$check = function (string $label, bool $ok, string $got = '') use (&$passed, &$failed): void {
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($ok || $got === '' ? '' : "\n          got: {$got}") . "\n";
    $ok ? $passed++ : $failed++;
};
$rm = static function (string $dir): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
};

foreach (glob($root . '/core/*.php') as $f) {
    if (basename($f) !== 'db.php') copy($f, $work . '/core/' . basename($f));
}
foreach (['admin-header.php', 'admin-footer.php', 'sidebar.php'] as $f) file_put_contents($work . '/core/' . $f, '');
copy($root . '/smack-fleet-settings.php', $work . '/smack-fleet-settings.php');
$db = str_replace('\\', '/', $work . '/site.sqlite');
file_put_contents($work . '/core/db.php', "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('sqlite:{$db}');\n\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n@\$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));\n");
$pdo = new PDO("sqlite:{$db}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
    CREATE TABLE snap_users (id INTEGER PRIMARY KEY, username TEXT, user_role TEXT, password_hash TEXT, preferred_skin TEXT, ui_mode TEXT, email TEXT, force_password_change INTEGER NOT NULL DEFAULT 0);
    INSERT INTO snap_users (id, username, user_role) VALUES (1, 'admin', 'admin');
    CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, site_url TEXT, site_name TEXT, api_key_local TEXT, role TEXT, status TEXT);");

// Other admin pages, each behind the same real gate.
foreach (['smack-admin.php', 'smack-settings.php', 'smack-login-address.php', 'smack-update.php'] as $f) {
    file_put_contents($work . '/' . $f, "<?php\nrequire_once 'core/auth-smack.php';\necho 'REACHED ' . basename(__FILE__);\n");
}
file_put_contents($work . '/sign-in-fixture.php', "<?php\nrequire_once __DIR__ . '/core/session-store.php';\nsnap_use_private_session_store();\nsession_start();\n\$_SESSION['user_login'] = 'admin';\n\$_SESSION['user_role'] = \$_GET['role'];\nrequire_once __DIR__ . '/core/csrf.php';\necho csrf_token();\n");

$slot = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr(stream_socket_get_name($slot, false), ':'), 1);
fclose($slot);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $work], [0 => ['pipe', 'r'], 1 => ['file', $work . '/server.log', 'a'], 2 => ['file', $work . '/server.log', 'a']], $pipes);
$end = microtime(true) + 8;
do { usleep(50000); $up = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); } while (!$up && microtime(true) < $end);
if (!$up) { fwrite(STDERR, "fixture server did not start\n"); exit(1); }
fclose($up);

/** @return array{code:int,to:string,html:string,text:string} */
$get = static function (string $path, string $jar, ?array $post = null, array $headers = []) use ($port): array {
    $ch = curl_init("http://127.0.0.1:{$port}/{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    $html = (string)curl_exec($ch);
    $to = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    return ['code' => $code, 'to' => basename((string)parse_url($to, PHP_URL_PATH)) . (parse_url($to, PHP_URL_FRAGMENT) ? '#' . parse_url($to, PHP_URL_FRAGMENT) : ''),
        'html' => $html, 'text' => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)))];
};
$site = static function (string $role, int $due, bool $withBlog = true) use ($pdo): void {
    $pdo->exec('DELETE FROM snap_settings');
    $put = $pdo->prepare('INSERT INTO snap_settings VALUES (?, ?)');
    foreach (['multisite_role' => $role, 'site_url' => 'http://127.0.0.1/', 'site_name' => 'Fixture', 'login_slug' => 'current1fleet2address3',
        'login_slug_chosen_at' => (string)(time() - 40 * 86400), 'fleet_login_enabled' => '1', 'fleet_login_interval_months' => '1',
        'fleet_login_set_at' => (string)(time() - 40 * 86400), 'fleet_login_due_at' => (string)$due] as $k => $v) $put->execute([$k, $v]);
    $pdo->exec('DELETE FROM snap_multisite_nodes');
    if ($withBlog) $pdo->exec("INSERT INTO snap_multisite_nodes VALUES (1, 'http://127.0.0.1:9/', 'Blog one', 'k', 'spoke', 'active')");
};
$got = static fn(array $r): string => $r['code'] . ' ' . $r['to'] . ' ' . substr($r['text'], 0, 200);

$jar = $work . '/admin.txt';
// The real admin footer adds this token to every form; the footer is blank here.
$formToken = $get('sign-in-fixture.php?role=admin', $jar)['text'];
$past = time() - 3600;

// 1. The hub, after the address has expired.
$site('hub', $past);
$r = $get('smack-admin.php', $jar);
$check('expired hub: any admin page leads to the rotate form', $r['code'] === 302 && $r['to'] === 'smack-fleet-settings.php#fleet-login-address', $got($r));
$page = $get('smack-fleet-settings.php', $jar);
$check('expired hub: Fleet Settings opens and offers the rotation', $page['code'] === 200 && str_contains($page['html'], 'name="fleet_login_slug"'), $got($page));
$check('expired hub: Fleet Settings says the address expired and what to do',
    str_contains($page['text'], 'The fleet login address expired on ' . gmdate('Y-m-d', $past)) && str_contains($page['text'], 'Rotate it below'), $got($page));
preg_match('/name="csrf" value="([^"]+)"/', $page['html'], $token);
$preview = $get('smack-fleet-settings.php', $jar, ['csrf_token' => $formToken, 'csrf' => $token[1] ?? '', 'step' => 'preview_login', 'fleet_login_slug' => 'a7k9m2p4x8q3w5z1n6b8c4v2',
    'fleet_login_interval' => '1', 'fleet_spoke_ids' => ['1']]);
$check('expired hub: the rotation form can be submitted, up to the password and 2FA step',
    $preview['code'] === 200 && str_contains($preview['text'], 'Preview login address rotation') && str_contains($preview['html'], 'type="password"'), $got($preview));
foreach (['smack-login-address.php', 'smack-update.php'] as $f) {
    $r = $get($f, $jar);
    $check("expired hub: {$f} still opens", $r['code'] === 200 && $r['text'] === "REACHED {$f}", $got($r));
}
$r = $get('smack-settings.php', $jar);
$check('expired hub: ordinary settings stay behind the rotation', $r['code'] === 302, $got($r));

// A hub with no active blog has no rotate form, so it must not be sent to one.
$site('hub', $past, false);
$r = $get('smack-fleet-settings.php', $jar);
$check('expired hub with no active blog: the page points to Login Address', $r['code'] === 200
    && str_contains($r['html'], 'href="smack-login-address.php"') && !str_contains($r['text'], 'Rotate it below'), $got($r));

// 2. A blog is unchanged: it cannot rotate, so it still goes to Login Address.
$site('spoke', $past);
foreach (['smack-admin.php', 'smack-fleet-settings.php'] as $f) {
    $r = $get($f, $jar);
    $check("expired blog: {$f} still leads to Login Address", $r['code'] === 302 && $r['to'] === 'smack-login-address.php', $got($r));
}

// 3. Nothing changes before the address expires.
$site('hub', time() + 20 * 86400);
$r = $get('smack-admin.php', $jar);
$check('hub in date: admin pages open as usual', $r['code'] === 200 && $r['text'] === 'REACHED smack-admin.php', $got($r));
$r = $get('smack-fleet-settings.php', $jar);
$check('hub in date: Fleet Settings carries no expiry notice', $r['code'] === 200 && !str_contains($r['text'], 'The fleet login address expired'), $got($r));

// 4. Nobody new gets in.
$site('hub', $past);
$r = $get('smack-fleet-settings.php', $work . '/nobody.txt');
$check('expired hub: signed out, the rotate form is not shown', !str_contains($r['html'], 'fleet_login_slug'), $got($r));
$get('sign-in-fixture.php?role=editor', $work . '/editor.txt');
$r = $get('smack-fleet-settings.php', $work . '/editor.txt');
$check('expired hub: an editor is refused', $r['code'] === 403 && !str_contains($r['html'], 'fleet_login_slug'), $got($r));

proc_terminate($server);
proc_close($server);
if ($failed) echo "\n[server log]\n" . substr((string)file_get_contents($work . '/server.log'), -900) . "\n";
unset($pdo);
$rm($work);
echo "\nss1904-expired-hub-can-rotate-regression: {$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
// ===== SNAPSMACK EOF =====
