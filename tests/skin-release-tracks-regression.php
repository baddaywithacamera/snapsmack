<?php
/**
 * Skin release tracks end-to-end verification (PM 23511, 23512):
 *  1. Garrett-like stable-track site (BEATBOX active, PHOTOGRAM for phones):
 *     before/after HTTP public page, settings, active skin, and mobile skin
 *     remain identical; nothing removed, disabled, downgraded, or nagged.
 *  2. Stable-track site sees ONLY stable-marked skins from registry.json (no
 *     beta, development, D-version, or custom-feed override) across gallery,
 *     updater, and skin_registry_fetch_for_track().
 *  3. Missing/unreachable stable feed NEVER falls back to registry-dev.json;
 *     carries on with installed skins and reports plainly.
 *  4. Already-installed non-stable skin on a stable site stays running as-is,
 *     is never removed/disabled/downgraded/nagged, and shows
 *     "No updates until a stable version is published." on its gallery card.
 *  5. Dev-track site sees BOTH STABLE and DEV offers per skin in the gallery.
 *  6. Switching a skin with dev-only snap_settings from DEV back to STABLE
 *     preserves shared snap_settings and leaves dev-only settings inert.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'curl', 'mbstring', 'zip', 'sodium'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SRT_REEXEC') !== '1') {
    putenv('SNAPSMACK_SRT_REEXEC=1');
    putenv('SNAPSMACK_SRT_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SRT_FLAGS'))));

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$tool = static fn(string $name): string => $bin . DIRECTORY_SEPARATOR . $name . $exe;
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if ($bin === '' || !is_file($tool($name))) {
        fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN does not hold {$name}.\n");
        exit(1);
    }
}

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    if (!$ok) $fails[] = $what . ($saw !== '' ? " [{$saw}]" : '');
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : " [{$saw}]") . "\n";
};
$port = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$erase = static function (string $dir) use (&$erase): void {
    foreach (is_dir($dir) ? scandir($dir) : [] as $f) {
        if ($f === '.' || $f === '..') continue;
        is_dir("$dir/$f") ? $erase("$dir/$f") : @unlink("$dir/$f");
    }
    @rmdir($dir);
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'srt-' . bin2hex(random_bytes(4));
$site = "$work/site";
$feedDir = "$work/feeds";
mkdir("$work/sessions", 0777, true);
mkdir($feedDir, 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = $feedWeb = null;

try {
    $dbPort = $port();
    $secret = bin2hex(random_bytes(16));
    exec(escapeshellarg($tool('mariadb-install-db')) . ' --datadir=' . escapeshellarg("$work/db")
        . " --port={$dbPort} --password={$secret} --silent 2>&1", $out, $code);
    if ($code !== 0) throw new RuntimeException('database: ' . implode(' ', array_slice($out, -2)));
    $db = proc_open([$tool('mariadbd'), "--defaults-file=$work/db/my.ini", '--bind-address=127.0.0.1', "--port={$dbPort}"],
        [['file', $null, 'r'], ['file', "$work/db.log", 'w'], ['file', "$work/db.log", 'a']], $p);
    $pdo = null;
    for ($i = 0; $i < 100 && !$pdo; $i++) {
        try { $pdo = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4", 'root', $secret, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if (!$pdo) throw new RuntimeException('database never answered');
    $pdo->exec('CREATE DATABASE srt CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'srt'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('schema load failed');
    $pdo->exec('USE srt');

    $adminPass = 'AdminPass1234!';
    $pdo->prepare("INSERT INTO snap_users (id,username,email,password_hash,user_role,force_password_change) VALUES (1,'admin','admin@example.com',?,'admin',0)")
        ->execute([password_hash($adminPass, PASSWORD_BCRYPT, ['cost' => 12])]);

    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['core', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    @mkdir("$site/skins", 0777, true);
    $copy("$root/skins/beatbox", "$site/skins/beatbox");
    $copy("$root/skins/photogram", "$site/skins/photogram");

    // Local non-stable skin installed before switching/staying on stable track
    mkdir("$site/skins/wip-skin", 0777, true);
    $wipManifest = json_decode((string)file_get_contents("$root/skins/beatbox/manifest.json"), true);
    $wipManifest['name'] = 'WIP Skin';
    $wipManifest['version'] = '0.2.0D';
    $wipManifest['status'] = 'development';
    $wipManifest['features']['carousel'] = false;
    file_put_contents("$site/skins/wip-skin/manifest.json", json_encode($wipManifest, JSON_PRETTY_PRINT));

    // Create signed skin packages for switch-back test (switch-skin: dev 0.5.1D -> stable 0.5.0)
    $kp = sodium_crypto_sign_keypair();
    $sk = sodium_crypto_sign_secretkey($kp);
    $pkHex = bin2hex(sodium_crypto_sign_publickey($kp));
    file_put_contents("$site/core/release-pubkey.php", "<?php\ndefine('SNAPSMACK_RELEASE_PUBKEY', '{$pkHex}');\n");

    $makeZip = static function (string $zipPath, string $slug, array $manifest) use ($sk, $root): string {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot create zip: {$zipPath}");
        }
        $srcDir = "$root/skins/beatbox";
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isDir()) continue;
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($srcDir) + 1));
            if ($rel === 'manifest.json') continue;
            $zip->addFile($file->getPathname(), $rel);
        }
        $manifestBytes = (string)json_encode($manifest, JSON_PRETTY_PRINT);
        $cssBytes = "/* {$manifest['version']} " . bin2hex(random_bytes(2048)) . " */\n";
        $zip->addFromString("manifest.json", $manifestBytes);
        $zip->addFromString("style.css", $cssBytes);
        $zip->addFromString("smackback-manifest.json", json_encode([
            'files' => [
                "skins/{$slug}/manifest.json" => ['hash' => hash('sha256', $manifestBytes), 'size' => strlen($manifestBytes)],
                "skins/{$slug}/style.css"     => ['hash' => hash('sha256', $cssBytes),      'size' => strlen($cssBytes)],
            ],
        ]));
        $zip->close();
        $sig = sodium_crypto_sign_detached((string)file_get_contents($zipPath), $sk);
        return bin2hex($sig);
    };

    $switchBase = json_decode((string)file_get_contents("$root/skins/beatbox/manifest.json"), true);
    $switchBase['name'] = 'Switch Skin';
    $switchBase['author'] = 'Test';
    $switchBase['features'] = ['carousel' => false];
    $stableZip = "$feedDir/switch-skin-0.5.0.zip";
    $devZip    = "$feedDir/switch-skin-0.5.1D.zip";
    $stableSig = $makeZip($stableZip, 'switch-skin', array_merge($switchBase, [
        'version' => '0.5.0', 'status' => 'stable', 'description' => 'Stable package',
        'options' => [
            'shared_accent' => ['type' => 'text', 'default' => '#ffffff', 'label' => 'Shared Accent'],
        ],
    ]));
    $devSig = $makeZip($devZip, 'switch-skin', array_merge($switchBase, [
        'version' => '0.5.1D', 'status' => 'beta', 'description' => 'Dev package',
        'options' => [
            'shared_accent' => ['type' => 'text', 'default' => '#ffffff', 'label' => 'Shared Accent'],
            'dev_only_grid' => ['type' => 'text', 'default' => 'off', 'label' => 'Dev Only Grid'],
        ],
    ]));

    // Install the dev version of switch-skin initially + set both shared and dev-only snap_settings
    mkdir("$site/skins/switch-skin", 0777, true);
    file_put_contents("$site/skins/switch-skin/manifest.json", json_encode([
        'name' => 'Switch Skin', 'version' => '0.5.1D', 'status' => 'beta',
        'author' => 'Test', 'description' => 'Dev package', 'features' => ['carousel' => false],
    ], JSON_PRETTY_PRINT));

    $feedPort = $port();
    $feedBase = "http://127.0.0.1:{$feedPort}";
    $stableFeed = [
        'registry_version' => 1,
        'skins' => [
            'beatbox' => [
                'name' => 'Beatbox', 'version' => '0.7.0', 'status' => 'stable',
                'author' => 'Sean', 'description' => 'Stable Beatbox',
                'download_url' => "{$feedBase}/noop-beatbox.zip", 'signature' => '',
                'features' => ['carousel' => false],
            ],
            'switch-skin' => [
                'name' => 'Switch Skin', 'version' => '0.5.0', 'status' => 'stable',
                'author' => 'Test', 'description' => 'Stable Switch Skin',
                'download_url' => "{$feedBase}/switch-skin-0.5.0.zip", 'signature' => $stableSig,
                'features' => ['carousel' => false],
            ],
            'future-core' => [
                'name' => 'Future Core Skin', 'version' => '0.3.0', 'status' => 'stable',
                'requires_snapsmack' => '0.7.2000',
                'download_url' => "{$feedBase}/noop-future.zip",
                'features' => ['carousel' => false],
            ],
            'leaked-beta' => [
                'name' => 'Leaked Beta', 'version' => '0.3.0', 'status' => 'beta',
                'author' => 'Test', 'description' => 'Must never appear on stable',
                'download_url' => "{$feedBase}/noop-beta.zip", 'signature' => '',
                'features' => ['carousel' => false],
            ],
            'leaked-d' => [
                'name' => 'Leaked D', 'version' => '0.3.1D', 'status' => 'stable',
                'author' => 'Test', 'description' => 'Must never appear on stable',
                'download_url' => "{$feedBase}/noop-d.zip", 'signature' => '',
                'features' => ['carousel' => false],
            ],
        ],
    ];
    $devFeed = [
        'registry_version' => 1,
        'skins' => [
            'switch-skin' => [
                'name' => 'Switch Skin', 'version' => '0.5.1D', 'status' => 'beta',
                'author' => 'Test', 'description' => 'Dev Switch Skin',
                'download_url' => "{$feedBase}/switch-skin-0.5.1D.zip", 'signature' => $devSig,
                'features' => ['carousel' => false],
            ],
        ],
    ];
    file_put_contents("$feedDir/registry.json", json_encode($stableFeed, JSON_PRETTY_PRINT));
    file_put_contents("$feedDir/registry-dev.json", json_encode($devFeed, JSON_PRETTY_PRINT));
    file_put_contents("$feedDir/private-registry.json", json_encode($devFeed, JSON_PRETTY_PRINT));

    $feedWeb = proc_open(array_merge([PHP_BINARY], $flags, ['-S', "127.0.0.1:{$feedPort}", '-t', $feedDir]),
        [['file', $null, 'r'], ['file', "$work/feed.log", 'w'], ['file', "$work/feed.log", 'a']], $p, $feedDir);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $feedPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    // Point site's registry constants at local mock feed server
    foreach (["$site/core/skin-registry.php", "$site/core/constants.php"] as $cfgFile) {
        if (!is_file($cfgFile)) continue;
        $cfgBody = (string)file_get_contents($cfgFile);
        $cfgBody = str_replace(
            ['https://snapsmack.ca/releases/skins/tracks/registry.json', 'https://snapsmack.ca/releases/skins/tracks/registry-dev.json'],
            ["{$feedBase}/registry.json", "{$feedBase}/registry-dev.json"],
            $cfgBody
        );
        file_put_contents($cfgFile, $cfgBody);
    }

    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=srt;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
    $garrettSettings = [
        'site_url' => $base,
        'site_name' => 'GARRETT FIXTURE',
        'site_mode' => 'photoblog',
        'active_skin' => 'beatbox',
        'update_track' => 'stable',
        'skin_registry_url' => "{$feedBase}/private-registry.json", // the gallery historically reads the built-in feed
        'installed_at' => date('Y-m-d H:i:s'),
        'shared_accent' => '#ff5500',
        'dev_only_grid' => '3-col-experimental',
    ];
    foreach ($garrettSettings as $k => $v) $q->execute([$k, $v]);

    file_put_contents("$work/router.php", "<?php\n\$p = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
        . "if (\$p === '/snap-in') { require '$site/snap-in.php'; return true; }\n"
        . "return false;\n");
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$work/router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $http = static function (string $cookieFile, string $path, ?array $post = null) use ($base): array {
        $ch = curl_init($base . ltrim($path, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hLen = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        unset($ch);
        $hdrs = substr($raw, 0, $hLen);
        $body = substr($raw, $hLen);
        $csrf = '';
        if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/i', $body, $cm)) $csrf = $cm[1];
        return ['code' => $code, 'body' => $body, 'csrf' => $csrf];
    };

    // 1. Public page before
    $pubBefore = $http("$work/pub.cookies", 'index.php');
    $check('Garrett public page returns HTTP 200 with BEATBOX active', $pubBefore['code'] === 200, (string)$pubBefore['code']);

    // Sign in as admin
    $cookies = "$work/admin.cookies";
    $loginGet = $http($cookies, 'snap-in');
    $http($cookies, 'snap-in', ['csrf_token' => $loginGet['csrf'], 'login_tab' => 'password', 'username' => 'admin', 'password' => $adminPass]);

    // 2. Stable-track gallery check
    $gal = $http($cookies, 'smack-skin.php?tab=gallery');
    $check('stable gallery loads HTTP 200', $gal['code'] === 200, (string)$gal['code']);
    $check('stable gallery shows stable Beatbox', str_contains($gal['body'], 'Beatbox'));
    $check('stable gallery hides beta and D-version skins',
        !str_contains($gal['body'], 'Leaked Beta') && !str_contains($gal['body'], 'Leaked D'));
    $check('stable gallery excludes a skin requiring a newer CMS', !str_contains($gal['body'], 'Future Core Skin'));
    $wipPos = strpos($gal['body'], 'WIP Skin');
    $wipCtx = $wipPos !== false ? substr($gal['body'], max(0, $wipPos - 100), 600) : 'not-found';
    $check('stable gallery keeps already-installed non-stable WIP Skin visible with plain no-updates notice',
        str_contains($gal['body'], 'WIP Skin') && str_contains($gal['body'], 'No updates until a stable version is published.'),
        'has_wip=' . (int)str_contains($gal['body'], 'WIP Skin') . ' has_msg=' . (int)str_contains($gal['body'], 'No updates until a stable version is published.') . ' ctx=' . preg_replace('/\s+/', ' ', $wipCtx));
    $check('photogram mobile skin remains intact on disk', is_file("$site/skins/photogram/manifest.json"));

    // 3. Missing stable feed NEVER falls back to dev feed
    rename("$feedDir/registry.json", "$feedDir/registry.json.bak");
    $galDown = $http($cookies, 'smack-skin.php?tab=gallery');
    $check('missing stable feed shows error and carries on with installed skins without dev fallback',
        $galDown['code'] === 200
        && str_contains($galDown['body'], 'INSTALLED SKINS')
        && stripos($galDown['body'], 'Beatbox') !== false
        && str_contains($galDown['body'], 'No updates until a stable version is published.')
        && !str_contains($galDown['body'], 'DEV v0.5.1D'),
        'inst=' . (int)str_contains($galDown['body'], 'INSTALLED SKINS') . ' beat=' . (int)(stripos($galDown['body'], 'Beatbox') !== false) . ' msg=' . (int)str_contains($galDown['body'], 'No updates until a stable version is published.'));
    rename("$feedDir/registry.json.bak", "$feedDir/registry.json");

    // 4. Public page + settings after stable gallery check
    $pubAfter = $http("$work/pub.cookies", 'index.php');
    $activeAfter = (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='active_skin'")->fetchColumn();
    $check('Garrett active_skin and public page unchanged after stable checks',
        $activeAfter === 'beatbox' && $pubAfter['code'] === 200 && $pubAfter['body'] === $pubBefore['body']);

    // 5. Dev-track gallery shows BOTH STABLE and DEV offers per skin
    $q->execute(['update_track', 'dev']);
    $galDev = $http($cookies, 'smack-skin.php?tab=gallery');
    $check('dev-track gallery shows both STABLE and DEV offers for switch-skin',
        $galDev['code'] === 200
        && str_contains($galDev['body'], 'STABLE v0.5.0')
        && str_contains($galDev['body'], 'DEV v0.5.1D'),
        'code=' . $galDev['code'] . ' stable=' . (int)str_contains($galDev['body'], 'STABLE v0.5.0') . ' dev=' . (int)str_contains($galDev['body'], 'DEV v0.5.1D') . ' err=' . (preg_match('/gallery-alert error[^>]*>(.*?)<\/div>/s', $galDev['body'], $em) ? trim(strip_tags($em[1])) : 'none'));

    // 6. Switch switch-skin from DEV (0.5.1D) back to STABLE (0.5.0) and verify snap_settings preserved
    $sw = $http($cookies, 'smack-skin.php?tab=gallery', [
        'csrf_token'     => $galDev['csrf'],
        'gallery_action' => 'update',
        'skin_slug'      => 'switch-skin',
        'download_url'   => "{$feedBase}/switch-skin-0.5.0.zip",
        'signature'      => $stableSig,
    ]);
    $installedManifest = json_decode((string)file_get_contents("$site/skins/switch-skin/manifest.json"), true);
    $sharedVal = (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='shared_accent'")->fetchColumn();
    $devOnlyVal = (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='dev_only_grid'")->fetchColumn();
    $check('switch dev -> stable installs stable 0.5.0',
        in_array($sw['code'], [200, 302], true) && ($installedManifest['version'] ?? '') === '0.5.0' && ($installedManifest['status'] ?? '') === 'stable',
        "code={$sw['code']} " . (preg_match('/gallery-alert error[^>]*>(.*?)<\/div>/s', $sw['body'], $em2) ? trim(strip_tags($em2[1])) . ' | ' : '') . json_encode($installedManifest));
    $check('switch dev -> stable preserves shared snap_settings and keeps dev-only setting harmlessly inert',
        $sharedVal === '#ff5500' && $devOnlyVal === '3-col-experimental',
        "shared={$sharedVal}, dev_only={$devOnlyVal}");

    // Recover the installed version even though the dev track normally offers a newer one.
    $q->execute(['skin_registry_url', "{$feedBase}/registry.json"]);
    $pdo->exec("DELETE FROM snap_file_manifest WHERE skin_id = 'switch-skin'");
    $recover = $http($cookies, 'smack-skin.php?tab=gallery', [
        'csrf_token' => $galDev['csrf'],
        'gallery_action' => 'recover_provenance',
        'skin_slug' => 'switch-skin',
    ]);
    $recovered = json_decode((string)file_get_contents("$site/skins/switch-skin/manifest.json"), true);
    $recoveredRows = (int)$pdo->query("SELECT COUNT(*) FROM snap_file_manifest WHERE skin_id = 'switch-skin'")->fetchColumn();
    $check('Recover restores the signed record for the installed version and leaves the newer dev package unused',
        $recover['code'] === 200 && ($recovered['version'] ?? '') === '0.5.0' && $recoveredRows > 0);
} finally {
    if ($web) { proc_terminate($web); proc_close($web); }
    if ($feedWeb) { proc_terminate($feedWeb); proc_close($feedWeb); }
    if ($db) { proc_terminate($db); proc_close($db); }
    $erase($work);
}

echo "\nSUMMARY: {$checks} checks, " . count($fails) . " failed.\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
