<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1149. The first admin login of a brand-new install must not be locked out
 * by SMACKBACK, and SMACKBACK must still catch a file nobody put there.
 *
 * Measured on 1 November 2026 on a real Apache install of 974D: the installer
 * baselined core/.snapsmack-installer-state.php and deleted it a few lines
 * later, so the first login showed "core/.snapsmack-installer-state.php
 * MISSING RESTORE" and "Admin access is restricted until the tampered files are
 * resolved." Fixed by 44e9ac0f8 (the file joined install.php and setup.php in
 * smackback_should_monitor()'s by-name list).
 *
 * This drives the real lifecycle, not the function: on real MariaDB, over
 * HTTP (php -S), a clean tree is installed through install.php to the end,
 * the new owner signs in through snap-in.php, and the dashboard is opened.
 *
 *  1. install.php completes, deletes itself and the state file;
 *  2. smackback_verify_all() right after install: clean, nothing missing,
 *     nothing unexpected;
 *  3. first login + dashboard: no breach page, no MISSING row, not restricted;
 *  4. a Recovery Kit made by the site's own exporter and imported by its own
 *     importer onto the fresh install (the engine smack-backup.php calls; the
 *     page's password+TOTP step-up is NOT driven here), then a fresh verify
 *     and the dashboard again: still clean;
 *  5. a stray core/ss1149-probe.php dropped in afterwards IS flagged
 *     UNEXPECTED and the dashboard IS restricted -- detection is retained.
 *
 * No network: the web server runs with every proxy variable pointed at a
 * closed local port and allow_url_fopen off, so the installer's skin fetch
 * from snapsmack.ca fails fast (a non-fatal warning), and mail() points at a
 * closed local port. The security screen is posted with SMACKBACK on and the
 * network alert boxes off.
 *
 * CONTROL: SS1149_SOURCE_ROOT=<tree> runs the same lifecycle on another tree.
 * On 44e9ac0f8^ (dd31c48b3, `git archive dd31c48b3`) checks 2 and 3 fail and
 * the dashboard is the breach page naming the state file MISSING.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip.
 * The MariaDB and php -S start-up are copied from
 * tests/ss1287-pending-db-updates-mariadb-regression.php (6eac02deb).
 */

$root = dirname(__DIR__);
$source = rtrim((string)(getenv('SS1149_SOURCE_ROOT') ?: $root), '/\\');

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n");
        exit(1);
    }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    $code = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}

$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows' ? ['mariadb-install-db.exe', 'mariadbd.exe'] : ['mariadb-install-db', 'mariadbd'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory. This test does not skip.\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$freePort = static function (): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};
$copyTree = static function (string $from, string $to) use (&$copyTree): void {
    if (is_dir($from)) {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $e) {
            if ($e !== '.' && $e !== '..') $copyTree("$from/$e", "$to/$e");
        }
    } else {
        copy($from, $to);
    }
};
// A breach page, by its own words (core/smackback.php smackback_render_breach).
$isBreachPage = static fn(string $body): bool =>
    str_contains($body, 'SMACKBACK BREACH') || str_contains($body, 'Admin access is restricted');
$text = static fn(string $body): string =>
    substr(preg_replace('/\s+/', ' ', trim(strip_tags(preg_replace('#<(style|script)\b.*?</\1>#is', '', $body)))), 0, 400);

echo "SS-1149: a fresh install's first login is not locked out; a stray file still is (real MariaDB, real installer, real login)\n";
echo "  source: {$source}\n\n";

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1149-' . bin2hex(random_bytes(4));
$site = $work . DIRECTORY_SEPARATOR . 'site';
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null;
$web = null;
$admin = null;
$statePath = $site . '/core/.snapsmack-installer-state.php';
$probeRel = 'core/ss1149-probe.php';

@mkdir($site, 0777, true);

try {
    // ── Stage a clean tree the way a site receives it ──────────────────────
    // Everything a site runs; none of the development directories the release
    // packager refuses (smack-central/sc-release.php). skins/ is left out: a
    // real installer fetches skins from snapsmack.ca, SMACKBACK never monitors
    // skins/, and the fetch failing here is the installer's own non-fatal path.
    $notSite = ['tests', 'tools', 'smack-central', '_review', '_continuity', '_spec', 'wip', 'docs',
                'screenshots', 'secaudits', 'opaudits', 'outputs', 'reference', 'logs', 'claude',
                'projects', 'skins', 'node_modules', 'media_assets', 'uploads', 'backups'];
    foreach (scandir($source) as $entry) {
        if ($entry === '.' || $entry === '..' || $entry[0] === '.' || in_array($entry, $notSite, true)) continue;
        if (is_file("$source/$entry") && !preg_match('/\.(php|css|js|json|txt|htaccess)$/i', $entry)) continue;
        $copyTree("$source/$entry", "$site/$entry");
    }
    if (!is_file("$site/install.php") || !is_file("$site/snap-in.php") || !is_file("$site/core/smackback.php")) {
        throw new RuntimeException('the source tree has no install.php, snap-in.php or core/smackback.php');
    }
    if (file_exists($statePath)) throw new RuntimeException('the staged tree already carries the installer state file');

    $dbPort = $freePort();
    $webPort = $freePort();
    $deadPort = $freePort();   // nothing listens here: proxies and SMTP go nowhere
    $password = bin2hex(random_bytes(12));
    exec(escapeshellarg($binDir . DIRECTORY_SEPARATOR . $needed[0]) . ' --datadir=' . escapeshellarg("$work/mariadb")
        . " --port={$dbPort} --password=" . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $db = proc_open([$binDir . DIRECTORY_SEPARATOR . $needed[1], '--defaults-file=' . "$work/mariadb/my.ini",
                     '--bind-address=127.0.0.1', "--port={$dbPort}"],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', "$work/mariadb.log", 'w'], 2 => ['file', "$work/mariadb.log", 'a']], $dbPipes);
    $dsn = "mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4";
    for ($i = 0; $i < 100 && $admin === null; $i++) {
        try { $admin = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); } catch (Throwable $e) { usleep(150000); }
    }
    if ($admin === null) throw new RuntimeException("mariadbd never answered; see {$work}/mariadb.log");
    $admin->exec('CREATE DATABASE site CHARACTER SET utf8mb4');

    $dead = "http://127.0.0.1:{$deadPort}";
    $env = getenv();
    foreach (['http_proxy', 'https_proxy', 'all_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY'] as $k) $env[$k] = $dead;
    unset($env['no_proxy'], $env['NO_PROXY']);
    $router = "{$work}/router.php";
    file_put_contents($router, "<?php\n"
            // SS-2061: /snap-in.php no longer answers, so the login is reached as
            // a browser reaches it, at /snap-in, which .htaccess routes to
            // snap-in.php. php -S reads no .htaccess; this router does that one
            // rewrite and leaves every other request to php -S. It lives outside
            // the site folder so it is never one of the site's files.
            . "\$p = (string)parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);\n"
            . "if (\$p !== '/snap-in') return false;\n"
            . "chdir(" . var_export($site, true) . "); \$_SERVER['SCRIPT_FILENAME'] = " . var_export($site, true) . " . '/snap-in.php'; \$_SERVER['SCRIPT_NAME'] = '/snap-in.php';\n"
            . "require " . var_export($site, true) . " . '/snap-in.php';\n");
    $web = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'allow_url_fopen=0',
                      '-d', 'SMTP=127.0.0.1', '-d', "smtp_port={$deadPort}",
                      '-S', "127.0.0.1:{$webPort}", '-t', $site, $router],
                     [0 => ['file', $nullIn, 'r'], 1 => ['file', "$work/web.log", 'w'], 2 => ['file', "$work/web.log", 'a']],
                     $webPipes, $site, $env);

    $jar = [];
    $http = static function (string $path, array $post = []) use (&$jar, $webPort): array {
        $cookie = implode('; ', array_map(static fn($k, $v) => "{$k}={$v}", array_keys($jar), $jar));
        $opts = ['method' => $post ? 'POST' : 'GET', 'header' => "Cookie: {$cookie}\r\n", 'ignore_errors' => true,
                 'follow_location' => 0, 'timeout' => 120];
        if ($post) {
            $opts['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
            $opts['content'] = http_build_query($post);
        }
        $body = false;
        for ($try = 0; $try < 40 && $body === false; $try++) {
            $body = @file_get_contents("http://127.0.0.1:{$webPort}/{$path}", false, stream_context_create(['http' => $opts]));
            if ($body === false) usleep(150000);
        }
        $status = 0;
        $location = '';
        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) $status = (int)$m[1];
            if (preg_match('/^Location:\s*(\S+)/i', $line, $m)) $location = $m[1];
            if (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) {
                if ($m[2] === '' || $m[2] === 'deleted') unset($jar[$m[1]]); else $jar[$m[1]] = $m[2];
            }
        }
        return ['status' => $status, 'location' => $location, 'body' => (string)$body];
    };

    // Runs PHP inside the installed site, the way its own pages load it.
    $inSite = static function (string $body) use ($site): array {
        $code = 'error_reporting(E_ALL & ~E_DEPRECATED); ob_start(); chdir(' . var_export($site, true) . ');'
            . ' $_SERVER["HTTP_HOST"] = "127.0.0.1"; $_SERVER["REQUEST_URI"] = "/";'
            . ' require ' . var_export("$site/core/db.php", true) . ';'
            . ' require_once ' . var_export("$site/core/smackback.php", true) . ';'
            . $body . ' ob_end_clean(); echo "\n@@" . json_encode($r);';
        $proc = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'display_errors=stderr', '-d', 'allow_url_fopen=0', '-r', $code],
                          [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $site);
        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        $all = $stdout . "\n" . stream_get_contents($pipes[2]);
        proc_close($proc);
        $at = strrpos($stdout, "\n@@");
        if ($at === false) throw new RuntimeException('site code did not answer: ' . substr($all, -600));
        $decoded = json_decode(trim(substr($stdout, $at + 3)), true);
        if (!is_array($decoded)) throw new RuntimeException('site code answered something else: ' . substr($all, -600));
        return $decoded;
    };
    $verify = static fn(): array => $inSite('$r = smackback_verify_all("ss1149-test");');
    $summary = static fn(array $v): string => 'status=' . ($v['status'] ?? '?')
        . ' missing=[' . implode(',', $v['missing'] ?? []) . '] unexpected=[' . implode(',', $v['unexpected'] ?? [])
        . '] tampered=[' . implode(',', $v['tampered'] ?? []) . '] checked=' . ($v['checked'] ?? '?');

    // ── 1. Install through install.php over HTTP, to the end ───────────────
    $http('install.php');
    $http('install.php', ['step' => '2', 'site_mode' => 'photoblog']);
    // The installer builds "host=<db_host>;dbname=...", so the port rides in host.
    $http('install.php', ['step' => '2', 'db_host' => "127.0.0.1;port={$dbPort}", 'db_name' => 'site', 'db_user' => 'root', 'db_pass' => $password]);
    $page = $http('install.php', ['step' => '3'])['body'];
    $check('install: the schema step moved on to the admin account step', str_contains($page, 'Step 4'), $text($page));
    $statePresentMidInstall = is_file($statePath);
    $ownerUser = 'ss1149owner';
    $ownerPass = bin2hex(random_bytes(10));
    $http('install.php', ['step' => '4', 'site_name' => 'SS-1149 fixture', 'site_tagline' => '',
        'site_url' => "http://127.0.0.1:{$webPort}", 'admin_user' => $ownerUser, 'admin_email' => 'owner@example.invalid',
        'admin_pass' => $ownerPass, 'admin_pass2' => $ownerPass]);
    // The security screen, posted as a person who keeps SMACKBACK on and
    // leaves every off-box box unticked.
    $done = $http('install.php', ['step' => '5', 'smackback_enabled' => '1'])['body'];
    $check('install: the installer reached INSTALLATION COMPLETE',
        stripos($done, 'INSTALLATION COMPLETE') !== false, $text($done));
    $check('install: the installer state file existed during the install (the thing SS-1149 is about)',
        $statePresentMidInstall);
    clearstatcache();
    $check('install: install.php deleted itself', !is_file("$site/install.php"));
    // Not asserted here: whether the state file is already gone. install.php
    // unlinks it on completion, and in 5 of 6 runs on Windows it was; once,
    // on 25 December 2026, it was still on disk straight after INSTALLATION
    // COMPLETE and was removed by the first admin page's installer cleanup
    // (core/installer-cleanup.php via core/auth-smack.php). Either way it must
    // never be baselined, never reported, and gone once the owner is in --
    // those are asserted below.
    $stateAfterInstall = is_file($statePath) ? 'present' : 'gone';
    echo "  NOTE  state file straight after install: {$stateAfterInstall}\n";

    $pdo = new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $setting = static function (string $key) use ($pdo): ?string {
        $s = $pdo->prepare('SELECT setting_val FROM snap_settings WHERE setting_key = ?');
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return $v === false ? null : (string)$v;
    };
    $baselined = (int)$pdo->query('SELECT COUNT(*) FROM snap_file_manifest')->fetchColumn();
    $check('install: SMACKBACK is on and armed with a baseline', $setting('smackback_enabled') === '1' && $baselined > 50,
        'enabled=' . var_export($setting('smackback_enabled'), true) . " baselined={$baselined}");
    $stateRows = (int)$pdo->query("SELECT COUNT(*) FROM snap_file_manifest WHERE file_path LIKE '%snapsmack-installer-state%'")->fetchColumn();
    $check('install: the installer state file was not baselined', $stateRows === 0, "{$stateRows} row(s)");

    // ── 2. SMACKBACK's own verify, right after install ─────────────────────
    $v = $verify();
    $check('verify after install: clean, nothing missing, nothing unexpected',
        ($v['status'] ?? '') === 'clean' && ($v['missing'] ?? null) === [] && ($v['unexpected'] ?? null) === [] && ($v['tampered'] ?? null) === [],
        $summary($v));

    // ── 3. First login as the new owner, then the dashboard ─────────────────
    $http('snap-in');
    $login = $http('snap-in', ['login_type' => 'password', 'username' => $ownerUser, 'password' => $ownerPass]);
    $check('login: /snap-in accepted the new owner and sent them to the dashboard',
        in_array($login['status'], [302, 303], true) && str_contains($login['location'], 'smack-admin.php'),
        "status {$login['status']} location '{$login['location']}' " . $text($login['body']));
    $dash = $http('smack-admin.php');
    $check('first dashboard: not the SMACKBACK breach page, admin access not restricted',
        $dash['status'] === 200 && !$isBreachPage($dash['body']), "status {$dash['status']}: " . $text($dash['body']));
    $check('first dashboard: no file is reported MISSING (the state file least of all)',
        !str_contains($dash['body'], 'MISSING') && !str_contains($dash['body'], 'snapsmack-installer-state'), $text($dash['body']));
    $check('first dashboard: it is the dashboard', str_contains($dash['body'], 'Dashboard'), $text($dash['body']));
    clearstatcache();
    $check('first dashboard: the installer state file is not on disk once the owner is in', !is_file($statePath));
    $check('first dashboard: SMACKBACK ran its verify and did not record a breach',
        $setting('smackback_last_full_verify') !== null && $setting('smackback_status') !== 'breach',
        'last_full_verify=' . var_export($setting('smackback_last_full_verify'), true) . ' status=' . var_export($setting('smackback_status'), true));

    // ── 4. Recovery Kit export + import onto the fresh install ─────────────
    $kit = $inSite('require_once "core/export-engine.php"; require_once "core/recovery-engine.php";'
        . ' $kit = (new SnapSmackExport($pdo, getcwd()))->exportRecoveryKit();'
        . ' $res = (new SnapSmackRecovery($pdo, getcwd()))->importRecoveryKit($kit); @unlink($kit);'
        . ' $r = ["errors" => $res["errors"] ?? null, "refused" => $res["refused"] ?? null, "sql" => $res["sql_imported"] ?? null];');
    $check('kit: the site\'s own kit imported onto the fresh install without an error or a refusal',
        ($kit['errors'] ?? null) === [] && ($kit['refused'] ?? null) === false && (int)($kit['sql'] ?? 0) > 0,
        json_encode($kit));
    $v = $verify();
    $check('kit: SMACKBACK verify after the import is clean', ($v['status'] ?? '') === 'clean'
        && ($v['missing'] ?? null) === [] && ($v['unexpected'] ?? null) === [] && ($v['tampered'] ?? null) === [], $summary($v));
    $pdo->exec("DELETE FROM snap_settings WHERE setting_key = 'smackback_last_full_verify'");   // make the next dashboard load verify
    $dash = $http('smack-admin.php');
    if (in_array($dash['status'], [302, 303], true)) {   // the import replaced the session's database rows: sign in again
        $http('snap-in', ['login_type' => 'password', 'username' => $ownerUser, 'password' => $ownerPass]);
        $dash = $http('smack-admin.php');
    }
    $check('kit: the dashboard after the import verifies again and is not restricted',
        $dash['status'] === 200 && !$isBreachPage($dash['body']) && str_contains($dash['body'], 'Dashboard')
        && $setting('smackback_last_full_verify') !== null,
        "status {$dash['status']}: " . $text($dash['body']));

    // ── 5. Detection retained: a stray PHP file in core/ ────────────────────
    file_put_contents("$site/{$probeRel}", "<?php // SS-1149 probe: a file nobody shipped\n// ===== SNAPSMACK EOF =====\n");
    $v = $verify();
    $check('control: a stray core/ss1149-probe.php is reported UNEXPECTED by verify',
        ($v['status'] ?? '') === 'breach' && in_array($probeRel, $v['unexpected'] ?? [], true), $summary($v));
    $pdo->exec("DELETE FROM snap_settings WHERE setting_key = 'smackback_last_full_verify'");
    $dash = $http('smack-admin.php');
    $check('control: the dashboard IS restricted and names the stray file UNEXPECTED',
        $isBreachPage($dash['body']) && str_contains($dash['body'], $probeRel) && str_contains($dash['body'], 'UNEXPECTED'),
        "status {$dash['status']}: " . $text($dash['body']));
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    $pdo = null;
    $admin = null;
    if (is_resource($web)) { @proc_terminate($web); @proc_close($web); }
    if (is_resource($db)) { @proc_terminate($db); @proc_close($db); }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
