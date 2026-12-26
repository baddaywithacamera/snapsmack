<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1287. The update screen's list of pending database updates must be true:
 * an applied update is never pending, and a real unapplied one always shows
 * until an update applies it. Measured on real MariaDB, the engine the fleet
 * runs, through the real paths:
 *
 *  1. A FRESH INSTALL, driven over HTTP through install.php (php -S, steps 2,
 *     2, 3). It builds the schema from canonical and must record every shipped
 *     update, so updater_migration_status() -- what the Schema Recovery panel
 *     renders -- lists nothing pending. Fixed by 1ee50720; kept here.
 *
 *  2. AN EXISTING SITE WHOSE RECORD IS EMPTY (installed before 1ee50720), with
 *     the shipped update files on disk as a release puts them there. The
 *     updater's own runner (updater_find_migrations + updater_run_migrations,
 *     what smack-update.php's premigrate stage calls) must apply every one and
 *     leave nothing pending. Measured on dev 4600315ca, 2026-12-25: it applied
 *     33, then failed on migrate-trigram-type.sql with MySQL 1064, because the
 *     runner split statements with explode(';') and that file has a semicolon
 *     inside a quoted COMMENT. The run stops at the first failure, so that file
 *     and the four sorted after it stayed PENDING for ever and every update on
 *     such a site reported PRE-MIGRATION FAILED.
 *
 *     SS-2116 then retired all 38 legacy updates: they never run and are never
 *     pending, whatever the record holds. So an empty record no longer makes
 *     the 38 pending, and this section now ships its own two new updates the
 *     way a release after SS-2116 would (named in the known list, file in
 *     migrations/): the first has migrate-trigram-type.sql's shape, a quoted
 *     semicolon in a COMMENT, and the second sorts after it. The pre-fix runner
 *     fails on the first and stops, leaving both pending. The section also
 *     checks that none of the 38 retired updates is listed as pending while
 *     their files sit on disk with nothing recorded.
 *
 *  3. A NEWLY SHIPPED UPDATE that has not run shows as pending, and after the
 *     runner it is applied (its column exists) and no longer pending. Its SQL
 *     carries a quoted semicolon, so it also fails on the pre-fix runner.
 *
 * NOT COVERED, on purpose: the MARK ALL MIGRATIONS APPLIED button in
 * smack-update.php still records updates without running them and so can hide
 * a real one. Changing or removing it is a product decision (SS-1287 report).
 *
 * CONTROL: SS1287_SOURCE_ROOT=<tree> runs the same checks against another
 * checkout (e.g. `git archive 4600315ca install.php core database/schema
 * migrations`). On dev 4600315ca checks 2 and 3 fail; on 1ee50720^ check 1
 * fails as well. Since the SS-2116 rewrite of section 2, the control is the
 * stack commit just before SS-1287 (SS-2116 present, splitter absent):
 * sections 2 and 3 fail there.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip.
 */

$root = dirname(__DIR__);
$source = rtrim((string)(getenv('SS1287_SOURCE_ROOT') ?: $root), '/\\');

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

echo "SS-1287: the pending database update list is true (real MariaDB, real installer, real runner)\n";
echo "  source: {$source}\n\n";

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1287-' . bin2hex(random_bytes(4));
$site = $work . DIRECTORY_SEPARATOR . 'site';
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null;
$web = null;
$pdo = null;
$admin = null;
// A newly shipped update the site has not run. The quoted semicolon is the
// shape migrate-trigram-type.sql has.
$probeName = 'migrate-zz-ss1287-probe.sql';
$probeSql = "-- SS-1287 probe\nALTER TABLE `snap_settings`\n    ADD COLUMN IF NOT EXISTS `ss1287_probe` VARCHAR(10) NULL\n"
    . "    COMMENT 'first; second'; -- trailing comment; with a semicolon\n"
    // Codex review (room 20740): a multi-line quoted value holding a line that
    // starts with "--" must reach the database whole, and a "#" comment with a
    // semicolon in it must not split a statement.
    . "# a hash comment; with a semicolon\n"
    . "INSERT INTO `snap_settings` (setting_key, setting_val) VALUES ('ss1287_probe_text',\n"
    . "'line one\n-- line two; kept\nline three');\n";
$probeText = "line one\n-- line two; kept\nline three";

@mkdir($site, 0777, true);

try {
    foreach (['install.php', 'core', 'database/schema', 'migrations'] as $part) {
        if (!file_exists("$source/$part")) throw new RuntimeException("source has no {$part}");
        $copyTree("$source/$part", "$site/$part");
    }
    $shipped = array_map('basename', glob("$site/migrations/migrate*.sql") ?: []);
    sort($shipped);

    $dbPort = $freePort();
    $webPort = $freePort();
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

    // ── 1. Fresh install through install.php over HTTP ──────────────────────
    $web = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-S', "127.0.0.1:{$webPort}", '-t', $site],
                     [0 => ['file', $nullIn, 'r'], 1 => ['file', "$work/web.log", 'w'], 2 => ['file', "$work/web.log", 'a']], $webPipes);
    $cookie = '';
    $request = static function (array $post = []) use (&$cookie, $webPort): string {
        $opts = ['method' => $post ? 'POST' : 'GET', 'header' => "Cookie: {$cookie}\r\n", 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60];
        if ($post) {
            $opts['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
            $opts['content'] = http_build_query($post);
        }
        $body = false;
        for ($try = 0; $try < 40 && $body === false; $try++) {
            $body = @file_get_contents("http://127.0.0.1:{$webPort}/install.php", false, stream_context_create(['http' => $opts]));
            if ($body === false) usleep(150000);
        }
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $line, $m)) $cookie = $m[1];
        }
        return (string)$body;
    };
    $request();
    $request(['step' => '2', 'site_mode' => 'photoblog']);
    // The installer builds its DSN as "host=<db_host>;dbname=...", so the
    // fixture's port rides in the host field.
    $request(['step' => '2', 'db_host' => "127.0.0.1;port={$dbPort}", 'db_name' => 'site', 'db_user' => 'root', 'db_pass' => $password]);
    $page = $request(['step' => '3']);
    $check('fresh install: install.php built the schema and moved on to the admin step',
        str_contains($page, 'Step 4') && str_contains($page, 'All tables created successfully'),
        substr(trim(strip_tags($page)), 0, 200));

    $pdo = new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $recorded = $pdo->query('SELECT migration FROM snap_migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
    $check('fresh install: every shipped database update is recorded as applied',
        $recorded === $shipped, count($recorded) . ' recorded of ' . count($shipped) . ' shipped');

    // The site's own updater, run the way smack-update.php runs it, in a child
    // process each time so a "new release" can change its known list between
    // steps. Including it self-heals .htaccess and .user.ini into the COPY's
    // root, which is removed afterwards.
    $inSite = static function (string $body) use ($site, $dsn, $password): array {
        $code = 'error_reporting(E_ALL & ~E_DEPRECATED); ob_start(); chdir(' . var_export($site, true) . ');'
            . ' require ' . var_export("$site/core/updater.php", true) . ';'
            . ' $pdo = new PDO(' . var_export($dsn . ';dbname=site', true) . ', "root", ' . var_export($password, true)
            . ', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
            . ' $r = (function ($pdo) { ' . $body . ' })($pdo); ob_end_clean(); echo "\n@@" . json_encode($r);';
        // An argument array, not a shell string: escapeshellarg() on Windows
        // turns every double quote into a space.
        $proc = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'display_errors=stderr', '-r', $code],
                          [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        $text = $stdout . "\n" . stream_get_contents($pipes[2]);
        proc_close($proc);
        $at = strrpos($stdout, "\n@@");
        if ($at === false) throw new RuntimeException('site updater did not answer: ' . substr($text, -400));
        $decoded = json_decode(trim(substr($stdout, $at + 3)), true);
        if (!is_array($decoded)) throw new RuntimeException('site updater answered something else: ' . substr($text, -400));
        return $decoded;
    };
    $status = $inSite('return updater_migration_status($pdo);');
    $check('fresh install: the Schema Recovery panel lists nothing pending and no ghosts',
        $status['pending'] === [] && $status['ghosts'] === [],
        'pending=' . implode(',', $status['pending']) . ' ghosts=' . implode(',', $status['ghosts']));
    $known = $inSite('return UPDATER_KNOWN_MIGRATIONS;');
    sort($known);
    $check('the known list and the shipped files agree', $known === $shipped,
        'known not shipped=' . implode(',', array_diff($known, $shipped)) . ' shipped not known=' . implode(',', array_diff($shipped, $known)));

    // The real update step: find, then run (smack-update.php premigrate).
    $update = 'return updater_run_migrations($pdo, updater_find_migrations($pdo));';

    // ── 2. Existing site with an empty record: an update clears it ──────────
    $pdo->exec('DELETE FROM snap_migrations');
    // The release re-extracts migrations/ (the panel deletes applied files).
    foreach (glob("$source/migrations/migrate*.sql") ?: [] as $f) copy($f, "$site/migrations/" . basename($f));
    // SS-2116 retired the 38 legacy updates, so after it an empty record makes
    // none of them pending. The updates this site has not run are the ones a
    // newer release ships: named in the known list, file in migrations/. The
    // first has migrate-trigram-type.sql's shape (a quoted semicolon in a
    // COMMENT); the second sorts after it, so a runner that stops at the first
    // leaves both pending.
    $updaterPath = "$site/core/updater.php";
    $marker = 'const UPDATER_KNOWN_MIGRATIONS = [';
    $shipUpdate = static function (string $name, string $sql) use ($updaterPath, $marker, $site): void {
        $src = (string)file_get_contents($updaterPath);
        if (!str_contains($src, $marker)) throw new RuntimeException('the known-update list is not where it was');
        file_put_contents($updaterPath, str_replace($marker, $marker . "\n    '{$name}',", $src));
        file_put_contents("$site/migrations/{$name}", $sql);
    };
    $newUpdates = ['migrate-ss1287-a-quoted.sql', 'migrate-ss1287-b-after.sql'];
    $shipUpdate($newUpdates[0], "-- SS-1287 fixture: migrate-trigram-type.sql's shape\nALTER TABLE `snap_settings`\n"
        . "    ADD COLUMN IF NOT EXISTS `ss1287_quoted` VARCHAR(10) NULL COMMENT 'slice=cut; group=probe';\n");
    $shipUpdate($newUpdates[1], "-- SS-1287 fixture: sorts after the quoted one\nALTER TABLE `snap_settings`\n"
        . "    ADD COLUMN IF NOT EXISTS `ss1287_after` VARCHAR(10) NULL;\n");
    $columnExists = static fn(string $col): bool => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = 'site' AND TABLE_NAME = 'snap_settings' AND COLUMN_NAME = " . $pdo->quote($col))->fetchColumn() === 1;
    $retired = $inSite('return UPDATER_RETIRED_MIGRATIONS;');
    $retiredOnDisk = array_values(array_filter($retired, static fn(string $n): bool => is_file("$site/migrations/{$n}")));
    $before = $inSite('return updater_migration_status($pdo);')['pending'];
    $run = $inSite($update);
    $after = $inSite('return updater_migration_status($pdo);')['pending'];
    $ranFiles = array_values(array_filter($run['applied'] ?? [], static fn($a): bool => is_string($a) && !str_starts_with($a, '[')));
    sort($before);
    sort($ranFiles);
    $check('existing site, empty record: none of the 38 retired updates is listed as pending, with all 38 files on disk',
        count($retired) === 38 && count($retiredOnDisk) === 38 && array_intersect($before, $retired) === [],
        count($retired) . ' retired, ' . count($retiredOnDisk) . ' on disk, listed: ' . implode(',', array_intersect($before, $retired)));
    $check('existing site, empty record: the panel lists every unapplied shipped update as pending before the update',
        $before === $newUpdates, count($before) . ' pending: ' . implode(',', $before));
    $check('existing site, empty record: the update runner applies every one without an error',
        ($run['success'] ?? null) === true && ($run['errors'] ?? null) === [] && $ranFiles === $newUpdates
        && $columnExists('ss1287_quoted') && $columnExists('ss1287_after'),
        'ran=' . implode(',', $ranFiles) . ' errors=' . json_encode($run['errors'] ?? $run));
    $check('existing site, empty record: after the update nothing is pending',
        $after === [], implode(',', $after));
    $shipped = array_merge($shipped, $newUpdates);

    // ── 3. A newly shipped update shows, then applies, then stops showing ───
    // A release adds it to the known list and ships the file. Everything that
    // shipped before it is recorded first, so this section stands on its own
    // even where section 2 failed.
    $stamp = $pdo->prepare('INSERT IGNORE INTO snap_migrations (migration, applied_at) VALUES (?, NOW())');
    foreach ($shipped as $name) $stamp->execute([$name]);
    $updaterPath = "$site/core/updater.php";
    $updaterSrc = (string)file_get_contents($updaterPath);
    $marker = 'const UPDATER_KNOWN_MIGRATIONS = [';
    if (!str_contains($updaterSrc, $marker)) throw new RuntimeException('the known-update list is not where it was');
    file_put_contents($updaterPath, str_replace($marker, $marker . "\n    '{$probeName}',", $updaterSrc));
    file_put_contents("$site/migrations/{$probeName}", $probeSql);
    $hasColumn = static fn(): bool => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'site'
        AND TABLE_NAME = 'snap_settings' AND COLUMN_NAME = 'ss1287_probe'")->fetchColumn() === 1;
    $pending = $inSite('return updater_migration_status($pdo);')['pending'];
    $check('new update: before it runs, the panel lists it and only it as pending',
        $pending === [$probeName] && !$hasColumn(), implode(',', $pending));
    $run = $inSite($update);
    $pending = $inSite('return updater_migration_status($pdo);')['pending'];
    $check('new update: the update runner applies it (a quoted semicolon does not split the statement)',
        ($run['success'] ?? null) === true && $hasColumn(), json_encode($run['errors'] ?? $run));
    $check('new update: after it runs, nothing is pending', $pending === [], implode(',', $pending));
    $stored = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'ss1287_probe_text'")->fetchColumn();
    $check('new update: a multi-line quoted value with a line starting "--" is stored exactly as written',
        $stored === $probeText, var_export($stored, true));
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
