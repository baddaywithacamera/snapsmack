<?php
/**
 * SS-2146. Maintenance's FORCE MOBILE SKIN UPDATE reinstalls the phone skin
 * the site serves, TELEGRAM included.
 *
 * The action (smack-maintenance.php, force_mobile_skin_update) reinstalled
 * SNAPSMACK_MOBILE_SKIN only: PHOTOGRAM. On a SMACKTALK essay site the phone
 * skin is TELEGRAM, so with skins/telegram gone the button put back a skin the
 * site's phones do not use and left TELEGRAM missing; phones kept getting
 * PHOTOGRAM, the fallback when skins/telegram is absent.
 *
 * This test builds a real site (real MariaDB, the real admin page under
 * php -S, an owner signed in through a fixture session), deletes the site's
 * phone skin, presses the button through the real admin POST, and reads what
 * is in skins/ afterwards, what the page reported, and which skin draws the
 * home page for a phone. Once on a SMACKTALK site (TELEGRAM deleted) and once
 * on a photoblog site (PHOTOGRAM deleted, the behaviour that already worked).
 *
 * THE REGISTRY IS LOCAL. The action reads the skin registry over the network.
 * Here the real packager (tools/_build/package-skin.php) builds the phone
 * skins into a scratch folder, a throwaway Ed25519 key made for this run signs
 * them, and a second php -S on 127.0.0.1 serves the packages and a
 * registry.json. Only the throwaway site copy is pointed at it: its core/db.php
 * names the registry URLs before core/skin-registry.php sets the defaults,
 * and its core/release-pubkey.php holds the throwaway public key. The site's
 * server runs with allow_url_fopen off and a dead proxy for anything outside
 * 127.0.0.1, so a slip that reached for the real registry fails instead of
 * fetching it. No real key, no network.
 *
 * Measured on 2ecc2f130 (25 Dec 2026) before the repair: on the SMACKTALK
 * site the button reported PHOTOGRAM reinstalled, skins/telegram stayed
 * missing, and a phone got PHOTOGRAM.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom', 'sodium', 'zip'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_MAINTPHONE_REEXEC') !== '1') {
    putenv('SNAPSMACK_MAINTPHONE_REEXEC=1');
    putenv('SNAPSMACK_MAINTPHONE_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_MAINTPHONE_FLAGS'))));

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$tool = static fn(string $name): string => $bin . DIRECTORY_SEPARATOR . $name . $exe;
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if ($bin === '' || !is_file($tool($name))) {
        fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN does not hold {$name}. This test does not skip.\n");
        exit(1);
    }
}

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    if (!$ok) $fails[] = $what;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : "   [{$saw}]") . "\n";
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
$copy = static function (string $from, string $to) use (&$copy): void {
    @mkdir($to, 0777, true);
    foreach (scandir($from) as $f) {
        if ($f === '.' || $f === '..') continue;
        is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
    }
};
$waitFor = static function (int $port): bool {
    for ($i = 0; $i < 80; $i++) {
        if ($s = @fsockopen('127.0.0.1', $port, $n, $e, 0.3)) { fclose($s); return true; }
        usleep(150000);
    }
    return false;
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'maintphone-' . bin2hex(random_bytes(4));
$site = "$work/site";
$feed = "$work/registry";
mkdir("$work/sessions", 0777, true);
mkdir($feed, 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = $registry = null;

$phoneUa = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
$phoneSkins = ['photogram', 'telegram'];
// Each case: the site, its desktop skin, and the phone skin that is deleted
// and must come back.
$cases = [
    ['mode' => 'smacktalk', 'active' => 'alfred', 'phone' => 'telegram'],
    ['mode' => 'photoblog', 'active' => 'rational-geo', 'phone' => 'photogram'],
];

try {
    // ── the signed packages and the local registry ───────────────────────────
    $keypair = sodium_crypto_sign_keypair(); // throwaway, never stored
    $publicHex = sodium_bin2hex(sodium_crypto_sign_publickey($keypair));
    $registryPort = $port();
    $entries = [];
    foreach ($phoneSkins as $slug) {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/tools/_build/package-skin.php")
            . ' ' . escapeshellarg($slug) . ' --output ' . escapeshellarg($feed) . ' 2>&1', $pkgOut, $pkgCode);
        $zips = glob("$feed/{$slug}-*.zip") ?: [];
        if ($pkgCode !== 0 || count($zips) !== 1) throw new RuntimeException("the packager did not build {$slug}: " . implode(' | ', array_slice($pkgOut, -3)));
        $body = (string)file_get_contents($zips[0]);
        $manifest = json_decode((string)file_get_contents("$root/skins/{$slug}/manifest.json"), true);
        $entries[$slug] = [
            'name' => strtoupper($slug),
            'version' => (string)($manifest['version'] ?? '0'),
            'status' => $manifest['status'] ?? 'stable',
            'features' => $manifest['features'] ?? [],
            'download_url' => "http://127.0.0.1:{$registryPort}/" . basename($zips[0]),
            'signature' => sodium_bin2hex(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($keypair))),
            'size' => strlen($body),
        ];
    }
    sodium_memzero($keypair);
    file_put_contents("$feed/registry.json", json_encode(['skins' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $registry = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$registryPort}", '-t', $feed],
        [['file', $null, 'r'], ['file', "$work/registry.log", 'w'], ['file', "$work/registry.log", 'a']], $p);
    if (!$waitFor($registryPort)) throw new RuntimeException('the local registry never answered');

    // ── a real MariaDB with the canonical schema ─────────────────────────────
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
    if (!$pdo) throw new RuntimeException('the database never answered');
    $pdo->exec('CREATE DATABASE maintphone CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'maintphone'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE maintphone');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };

    // ── the site itself, a copy ──────────────────────────────────────────────
    foreach (['core', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    // Everything below exists only in this throwaway copy: the database, the
    // local registry addresses, the throwaway public key, the signed-in owner.
    $registryUrl = "http://127.0.0.1:{$registryPort}/registry.json";
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n"
        . "if (!defined('SKIN_REGISTRY_DEFAULT_URL')) define('SKIN_REGISTRY_DEFAULT_URL', '{$registryUrl}');\n"
        . "if (!defined('SKIN_REGISTRY_DEV_URL')) define('SKIN_REGISTRY_DEV_URL', '{$registryUrl}');\n"
        . "\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=maintphone;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents("$site/core/release-pubkey.php", "<?php\ndefine('SNAPSMACK_RELEASE_PUBKEY', '{$publicHex}');\n");
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");

    // Three published photographs so every site type has a home page.
    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    for ($n = 1; $n <= 3; $n++) {
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 40 * $n, 90, 140));
        imagejpeg($img, "$site/img_uploads/seed/{$n}.jpg", 80);
        imagejpeg($img, "$site/img_uploads/seed/thumbs/{$n}.jpg", 80);
        $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Seed {$n}','seed-{$n}','carousel','published',9)");
        $post = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id)"
            . " VALUES ('Seed {$n}','seed-{$n}','img_uploads/seed/{$n}.jpg','img_uploads/seed/thumbs/{$n}.jpg','img_uploads/seed/thumbs/{$n}.jpg','published',DATE_SUB(NOW(), INTERVAL {$n} DAY),1200,800,{$post})");
        $image = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$post},{$image},0,1)");
    }

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'MAINTENANCE PHONE SKIN FIXTURE', 'homepage_mode' => 'latest_post',
        'page_cache_enabled' => '0', 'update_track' => 'stable']);
    $deadProxy = 'http://127.0.0.1:9';
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M', '-d', 'allow_url_fopen=0',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site,
        ['http_proxy' => $deadProxy, 'https_proxy' => $deadProxy, 'HTTPS_PROXY' => $deadProxy, 'no_proxy' => '127.0.0.1', 'NO_PROXY' => '127.0.0.1'] + getenv());
    if (!$waitFor($webPort)) throw new RuntimeException('the site never answered');

    $send = static function (string $path, array $fields = []) use ($base, $work): string {
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_PROXY => '',
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]
            + ($fields ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields)] : []));
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c); // writes the cookie jar
        return $status . ' ' . trim(preg_replace('/\s+/', ' ', strip_tags($body)));
    };
    /** The skin whose own stylesheet draws the home page for a phone. */
    $phoneGets = static function () use ($base, $phoneUa): string {
        $c = curl_init($base);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 6, CURLOPT_HTTPHEADER => ['User-Agent: ' . $phoneUa, 'Sec-CH-UA-Mobile: ?1']]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        preg_match_all('#<link\b[^>]*\bhref=["\'][^"\']*?/skins/([a-z0-9-]+)/[^"\']*\.css#i', $body, $m);
        return $status . ' ' . implode('+', array_values(array_unique($m[1])));
    };
    if (!str_contains($send('fixture-sign-in.php'), 'in')) throw new RuntimeException('could not sign in');

    foreach ($cases as ['mode' => $mode, 'active' => $active, 'phone' => $phone]) {
        $label = "{$mode} site, {$phone} deleted";
        echo "\n── {$label} ──\n";
        $erase("$site/skins");
        foreach (array_unique([$active, ...$phoneSkins]) as $skin) $copy("$root/skins/$skin", "$site/skins/$skin");
        $erase("$site/skins/$phone");
        $set(['site_mode' => $mode, 'active_skin' => $active]);
        $fetchesBefore = substr_count((string)@file_get_contents("$work/registry.log"), "/{$phone}-");
        $check("{$label}: before the button skins/{$phone} is missing", !is_dir("$site/skins/$phone"));

        $answer = $send('smack-maintenance.php', ['action' => 'force_mobile_skin_update', 'csrf_token' => str_repeat('a', 64)]);
        preg_match_all('#(?:SUCCESS|ERROR|WARNING|NOTICE): [^.]*(?:\.[^ A-Z][^.]*)*\.?#', $answer, $lines);
        $said = implode(' | ', array_filter($lines[0], static fn(string $l): bool => stripos($l, 'skin') !== false));
        echo "  the page said: {$said}\n";
        $left = array_values(array_filter(scandir("$site/skins"), static fn(string $f): bool => $f[0] !== '.' && is_dir("$site/skins/$f")));
        echo "  skins/ afterwards: " . implode(', ', $left) . "\n";

        $check("{$label}: the admin page answered 200", str_starts_with($answer, '200 '), substr($answer, 0, 200));
        $check("{$label}: the package was downloaded from the local registry",
            substr_count((string)@file_get_contents("$work/registry.log"), "/{$phone}-") > $fetchesBefore, (string)@file_get_contents("$work/registry.log"));
        $check("{$label}: the page reports {$phone} reinstalled",
            (bool)preg_match('#SUCCESS: Force-reinstalled [a-z ]*skin "' . $phone . '"#i', $answer), $said);
        $check("{$label}: skins/{$phone} is installed again with its manifest", is_file("$site/skins/$phone/manifest.json"), implode(', ', $left));
        $check("{$label}: the page reports no error", !preg_match('#ERROR: #', $answer), $said);
        $after = $phoneGets();
        $check("{$label}: afterwards a phone gets {$phone}", $after === "200 {$phone}", $after);
        $check("{$label}: the active desktop skin is untouched",
            (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='active_skin'")->fetchColumn() === $active);
    }
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $registry, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_MAINTPHONE')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "maintenance-reinstalls-phone-skin-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
