<?php
/**
 * SS-1511 gap 1. A desktop skin updated from an older version to a newer one
 * through the Update page's UPDATE button, on a real install, keeps what the
 * owner made and stays configurable.
 *
 * No test did this end to end. This one builds a real site (real MariaDB, the
 * real admin pages under php -S, an owner signed in through a fixture
 * session) and two signed versions of a real desktop skin, FULL MONTY:
 *
 *   OLDER   the skin as it is in skins/full-monty, packaged by the real
 *           packager (tools/_build/package-skin.php);
 *   NEWER   the same skin one patch version up, with a marker rule added to
 *           style.css and help.json dropped, packaged by the same packager
 *           from a scratch copy of the tree. A file that existed in the older
 *           version and not in the newer one must not linger on disk or in
 *           the integrity record.
 *
 * A throwaway Ed25519 key made here signs both; a second php -S on 127.0.0.1
 * serves the packages and registry.json. Only the throwaway site copy is
 * pointed at it (its core/db.php names the registry, its
 * core/release-pubkey.php holds the throwaway public key). The site runs with
 * allow_url_fopen off and a dead proxy for anything outside 127.0.0.1. No
 * real key, no network. The same arrangement as
 * tests/maintenance-reinstalls-phone-skin-real-install-regression.php.
 *
 * The path, all real code:
 *   1. the Skin Gallery's INSTALL installs the older package;
 *   2. Customize saves a setting for it (which also activates it);
 *   3. owner files are placed under uploads/skin-avatars/ (placed directly:
 *      FULL MONTY has no image control to upload through);
 *   4. the registry is moved on to the newer package, the real
 *      cron-version-check.php runs, the Update page lists the update, and
 *      the test submits the exact form the page drew for its UPDATE button;
 *   5. afterwards:
 *        - the newer version is on disk, help.json is gone, no retired copy
 *          is left in skins/;
 *        - the saved setting is still in the database and still drawn on the
 *          public page;
 *        - the files under uploads/skin-avatars/ are byte for byte the same;
 *        - the skin's integrity record is exactly the newer package's signed
 *          file list, and a Customize save goes through with no Recover;
 *        - the public page loads the newer stylesheet and it holds the newer
 *          rule;
 *        - a second scheduled check no longer offers the update.
 *
 * The core release server is unreachable here, so every core check reports
 * an error. That is the environment, not what is tested.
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
if ($needs && getenv('SNAPSMACK_SKINUPD_REEXEC') !== '1') {
    putenv('SNAPSMACK_SKINUPD_REEXEC=1');
    putenv('SNAPSMACK_SKINUPD_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SKINUPD_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'skinupd-' . bin2hex(random_bytes(4));
$site = "$work/site";
$feed = "$work/registry";
$tree = "$work/newer-tree";
mkdir($feed, 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = $registry = null;
$slug = 'full-monty';
$marker = '.ss1511-newer-package-marker{outline-offset:1px}';

try {
    // ── the two packages: the real packager, a throwaway key ─────────────────
    $older = (string)(json_decode((string)file_get_contents("$root/skins/{$slug}/manifest.json"), true)['version'] ?? '');
    $parts = array_map('intval', explode('.', $older));
    $parts[count($parts) - 1]++;
    $newer = implode('.', $parts);
    if (!is_file("$root/skins/{$slug}/help.json")) throw new RuntimeException("skins/{$slug}/help.json is gone; pick a file the newer package can drop");

    $pack = static function (string $from) use ($slug, $feed): string {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$from/tools/_build/package-skin.php")
            . ' ' . escapeshellarg($slug) . ' --output ' . escapeshellarg($feed) . ' 2>&1', $out, $code);
        if ($code !== 0) throw new RuntimeException("the packager refused {$from}: " . implode(' | ', array_slice($out, -3)));
        return implode(' | ', array_slice($out, -2));
    };
    $pack($root);
    // The newer version: a scratch copy of what the packager reads, with the
    // skin changed the way a release changes it.
    foreach (['core', 'assets'] as $dir) $copy("$root/$dir", "$tree/$dir");
    @mkdir("$tree/tools/_build", 0777, true);
    copy("$root/tools/_build/package-skin.php", "$tree/tools/_build/package-skin.php");
    $copy("$root/skins/{$slug}", "$tree/skins/{$slug}");
    $manifestText = (string)file_get_contents("$tree/skins/{$slug}/manifest.json");
    $bumped = preg_replace('/("version"\s*:\s*")' . preg_quote($older, '/') . '"/', '${1}' . $newer . '"', $manifestText, 1, $n);
    if ($n !== 1) throw new RuntimeException('could not raise the version in the scratch manifest');
    file_put_contents("$tree/skins/{$slug}/manifest.json", $bumped);
    file_put_contents("$tree/skins/{$slug}/style.css", rtrim((string)file_get_contents("$tree/skins/{$slug}/style.css")) . "\n{$marker}\n");
    unlink("$tree/skins/{$slug}/help.json");
    $pack($tree);

    $zipOld = "$feed/{$slug}-{$older}.zip";
    $zipNew = "$feed/{$slug}-{$newer}.zip";
    if (!is_file($zipOld) || !is_file($zipNew)) throw new RuntimeException('the two packages were not both built: ' . implode(', ', array_map('basename', glob("$feed/*.zip") ?: [])));
    $keypair = sodium_crypto_sign_keypair(); // throwaway, never stored
    $publicHex = sodium_bin2hex(sodium_crypto_sign_publickey($keypair));
    $registryPort = $port();
    $entry = static function (string $zip, string $version) use ($keypair, $registryPort): array {
        $body = (string)file_get_contents($zip);
        return ['name' => 'FULL MONTY', 'version' => $version, 'status' => 'stable',
            'download_url' => "http://127.0.0.1:{$registryPort}/" . basename($zip),
            'signature' => sodium_bin2hex(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($keypair))),
            'size' => strlen($body)];
    };
    $entryOld = $entry($zipOld, $older);
    $entryNew = $entry($zipNew, $newer);
    sodium_memzero($keypair);
    $publish = static fn(array $e) => file_put_contents("$feed/registry.json",
        json_encode(['skins' => [$slug => $e]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $publish($entryOld);
    $zn = new ZipArchive();
    $zn->open($zipNew);
    $newerSigned = json_decode((string)$zn->getFromName('smackback-manifest.json'), true)['files'] ?? [];
    $zn->close();
    $newerSigned = is_array($newerSigned) ? $newerSigned : [];

    $registry = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$registryPort}", '-t', $feed],
        [['file', $null, 'r'], ['file', "$work/registry.log", 'w'], ['file', "$work/registry.log", 'a']], $p);
    if (!$waitFor($registryPort)) throw new RuntimeException('the local registry never answered');
    $fetched = static fn(string $zip): int => substr_count((string)@file_get_contents("$work/registry.log"), '/' . basename($zip));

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
    $pdo->exec('CREATE DATABASE skinupd CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'skinupd'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE skinupd');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };
    $get = static fn(string $key): string => (string)$pdo->query('SELECT setting_val FROM snap_settings WHERE setting_key=' . $pdo->quote($key))->fetchColumn();
    $record = static function () use ($pdo, $slug): array {
        $st = $pdo->prepare('SELECT file_path, expected_hash FROM snap_file_manifest WHERE skin_id = ? ORDER BY file_path');
        $st->execute([$slug]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    };

    // ── the site itself, a copy, no skin installed yet ───────────────────────
    foreach (['core', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    copy("$root/protected_paths.json", "$site/protected_paths.json");
    @mkdir("$site/skins", 0777, true);
    $registryUrl = "http://127.0.0.1:{$registryPort}/registry.json";
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n"
        . "if (!defined('SKIN_REGISTRY_DEFAULT_URL')) define('SKIN_REGISTRY_DEFAULT_URL', '{$registryUrl}');\n"
        . "if (!defined('SKIN_REGISTRY_DEV_URL')) define('SKIN_REGISTRY_DEV_URL', '{$registryUrl}');\n"
        . "\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=skinupd;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents("$site/core/release-pubkey.php", "<?php\ndefine('SNAPSMACK_RELEASE_PUBKEY', '{$publicHex}');\n");
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");

    // Three published photographs so the home page draws the skin.
    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    for ($n = 1; $n <= 3; $n++) {
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 40 * $n, 90, 140));
        imagejpeg($img, "$site/img_uploads/seed/{$n}.jpg", 80);
        imagejpeg($img, "$site/img_uploads/seed/thumbs/{$n}.jpg", 80);
        $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Seed {$n}','seed-{$n}','single','published',9)");
        $post = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id)"
            . " VALUES ('Seed {$n}','seed-{$n}','img_uploads/seed/{$n}.jpg','img_uploads/seed/thumbs/{$n}.jpg','img_uploads/seed/thumbs/{$n}.jpg','published',DATE_SUB(NOW(), INTERVAL {$n} DAY),1200,800,{$post})");
        $image = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$post},{$image},0,1)");
    }

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'DESKTOP SKIN UPDATE FIXTURE', 'site_mode' => 'photoblog',
        'homepage_mode' => 'latest_post', 'active_skin' => $slug, 'page_cache_enabled' => '0', 'update_track' => 'stable']);
    $deadProxy = 'http://127.0.0.1:9';
    $offline = ['http_proxy' => $deadProxy, 'https_proxy' => $deadProxy, 'HTTPS_PROXY' => $deadProxy,
        'no_proxy' => '127.0.0.1', 'NO_PROXY' => '127.0.0.1'] + getenv();
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M', '-d', 'allow_url_fopen=0',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site, $offline);
    if (!$waitFor($webPort)) throw new RuntimeException('the site never answered');

    /** Returns [status, raw body]. Follows redirects, so a POST lands on the page it sends to. */
    $send = static function (string $path, array $fields = []) use ($base, $work): array {
        $c = curl_init(str_starts_with($path, 'http') ? $path : $base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 6,
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]
            + ($fields ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields)] : []));
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c); // writes the cookie jar
        return [$status, $body];
    };
    $text = static fn(string $html): string => trim((string)preg_replace('/\s+/', ' ', strip_tags($html)));
    $runCron = static function () use ($flags, $site, $work, $offline, $null): int {
        $cron = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'allow_url_fopen=0', "$site/cron-version-check.php"]),
            [['file', $null, 'r'], ['file', "$work/cron.log", 'a'], ['file', "$work/cron.log", 'a']], $p, $site, $offline);
        return proc_close($cron);
    };
    /** What the public home page draws: the skin stylesheet address and the page. */
    $publicPage = static function () use ($send, $slug): array {
        [$status, $html] = $send('');
        preg_match('#href=["\']([^"\']*/skins/' . preg_quote($slug, '#') . '/style\.css\?v=([^"\']+))["\']#', $html, $m);
        return ['status' => $status, 'html' => $html, 'css_url' => html_entity_decode($m[1] ?? ''), 'css_v' => html_entity_decode($m[2] ?? '')];
    };
    $blurDrawn = static fn(string $html, string $px): bool => (bool)preg_match('#--fm-blur\s*:\s*' . preg_quote($px, '#') . 'px#', $html);
    [$s] = $send('fixture-sign-in.php');
    if ($s !== 200) throw new RuntimeException('could not sign in');

    // ── 1. the Skin Gallery installs the older package ───────────────────────
    $send('smack-skin.php', ['gallery_action' => 'install', 'skin_slug' => $slug, 'csrf_token' => str_repeat('a', 64),
        'download_url' => $entryOld['download_url'], 'signature' => $entryOld['signature']]);
    $installedVersion = static fn(): string => (string)(json_decode((string)@file_get_contents("$site/skins/{$slug}/manifest.json"), true)['version'] ?? '');
    $check("the Skin Gallery installed {$slug} {$older} from the signed registry", $installedVersion() === $older && $fetched($zipOld) === 1,
        'on disk: ' . $installedVersion() . ', fetched ' . $fetched($zipOld));
    $check('the older package left help.json on disk and in the record',
        is_file("$site/skins/{$slug}/help.json") && isset($record()["skins/{$slug}/help.json"]), implode(', ', array_keys($record())));

    // ── 2. Customize saves a setting ─────────────────────────────────────────
    $send('smack-skin.php', ['save_skin_settings' => '1', 'csrf_token' => str_repeat('a', 64),
        'active_skin_target' => $slug, 'skin_opt' => ['fm_blur' => '61']]);
    $check('Customize saved Background Blur 61 on the older version', $get("{$slug}__fm_blur") === '61', $get("{$slug}__fm_blur"));
    $before = $publicPage();
    $check('before the update the public page answers 200 and loads the older stylesheet',
        $before['status'] === 200 && str_ends_with($before['css_v'], $older), $before['status'] . ' v=' . $before['css_v']);
    $check('before the update the public page draws Background Blur 61px', $blurDrawn($before['html'], '61'),
        preg_match('#--fm-blur[^;]{0,20}#', $before['html'], $m) ? $m[0] : 'no --fm-blur on the page');

    // ── 3. owner files under uploads/skin-avatars/ ───────────────────────────
    @mkdir("$site/uploads/skin-avatars", 0777, true);
    $owned = [];
    foreach (["{$slug}--owner_logo.png", 'photogram--skin_avatar.png'] as $i => $name) {
        $img = imagecreatetruecolor(64 + $i, 64);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30 * $i, 90));
        imagepng($img, "$site/uploads/skin-avatars/{$name}");
        $owned[$name] = hash_file('sha256', "$site/uploads/skin-avatars/{$name}");
    }
    $set(["{$slug}__owner_logo" => "uploads/skin-avatars/{$slug}--owner_logo.png"]);

    // ── 4. the registry moves on; cron finds it; the Update page's button ────
    $publish($entryNew);
    $cronCode = $runCron();
    $cached = json_decode($get('update_check_result'), true);
    $offered = array_values(array_filter(is_array($cached) ? ($cached['updated_skins'] ?? []) : [],
        static fn($s): bool => ($s['slug'] ?? '') === $slug));
    $check("the scheduled check offers {$slug} {$older} -> {$newer}",
        count($offered) === 1 && ($offered[0]['from'] ?? '') === $older && ($offered[0]['to'] ?? '') === $newer,
        "exit {$cronCode}; " . substr($get('update_check_result'), 0, 300));

    [$status, $updatePage] = $send('smack-update.php');
    $form = [];
    $dom = new DOMDocument();
    @$dom->loadHTML($updatePage);
    foreach ((new DOMXPath($dom))->query('//form[.//button[@name="action" and @value="skin_update"]]') as $f) {
        $fields = [];
        foreach ((new DOMXPath($dom))->query('.//input[@type="hidden"]', $f) as $in) $fields[$in->getAttribute('name')] = $in->getAttribute('value');
        if (($fields['skin_slug'] ?? '') === $slug) $form = $fields + ['action' => 'skin_update'];
    }
    $check("the Update page draws an UPDATE button for {$slug} carrying the newer package",
        $status === 200 && ($form['download_url'] ?? '') === $entryNew['download_url'] && ($form['signature'] ?? '') === $entryNew['signature'],
        $status . ' ' . json_encode($form));
    if (!$form) throw new RuntimeException('there is no UPDATE button to press');
    $send('smack-update.php', $form);

    // ── 5. what the update left ──────────────────────────────────────────────
    $check("the newer package was downloaded once", $fetched($zipNew) === 1, (string)$fetched($zipNew));
    $check("skins/{$slug} is now {$newer}", $installedVersion() === $newer, $installedVersion());
    $check('the newer stylesheet is on disk', str_contains((string)@file_get_contents("$site/skins/{$slug}/style.css"), $marker));
    $check('help.json, dropped by the newer package, is gone from disk', !file_exists("$site/skins/{$slug}/help.json"));
    $leftovers = array_values(array_filter(scandir("$site/skins"), static fn(string $f): bool => $f !== '.' && $f !== '..' && $f !== $slug));
    $check('no retired or staging copy is left in skins/', $leftovers === [], implode(', ', $leftovers));

    $check('the saved Background Blur is still 61 in the database', $get("{$slug}__fm_blur") === '61', $get("{$slug}__fm_blur"));
    $check('the saved owner logo setting is still in the database',
        $get("{$slug}__owner_logo") === "uploads/skin-avatars/{$slug}--owner_logo.png", $get("{$slug}__owner_logo"));
    $now = [];
    foreach (array_keys($owned) as $name) $now[$name] = is_file("$site/uploads/skin-avatars/{$name}") ? hash_file('sha256', "$site/uploads/skin-avatars/{$name}") : 'missing';
    $check('the files under uploads/skin-avatars/ are byte for byte unchanged', $now === $owned, json_encode($now));

    $rows = $record();
    $want = [];
    // The package lists its files relative to skins/ ("full-monty/style.css").
    foreach ($newerSigned as $path => $entry) $want['skins/' . ltrim((string)$path, '/')] = (string)($entry['hash'] ?? '');
    ksort($want);
    $check('the integrity record is exactly the newer package\'s signed file list (' . count($want) . ' files)',
        $want !== [] && array_keys($rows) === array_keys($want),
        'record: ' . implode(', ', array_keys($rows)) . ' | package: ' . implode(', ', array_keys($want)));
    $hashesMatch = $rows !== [];
    foreach ($rows as $path => $hash) {
        $hashesMatch = $hashesMatch && is_file("$site/$path") && hash_equals((string)$hash, hash_file('sha256', "$site/$path"));
    }
    $check('every recorded hash matches the file now on disk', $hashesMatch);
    $check('every recorded hash is the hash the newer package signed', $rows !== [] && $rows === $want,
        json_encode(array_diff_assoc($rows, $want)));
    $check('the record no longer lists help.json', !isset($rows["skins/{$slug}/help.json"]));

    $after = $publicPage();
    $check('after the update the public page answers 200', $after['status'] === 200, (string)$after['status']);
    $check("after the update the public page loads the {$newer} stylesheet", str_ends_with($after['css_v'], $newer), 'v=' . $after['css_v']);
    [$cssStatus, $css] = $after['css_url'] !== '' ? $send($after['css_url']) : [0, ''];
    $check('that stylesheet is the newer one', $cssStatus === 200 && str_contains($css, $marker), "{$cssStatus}, " . strlen($css) . ' bytes');
    $check('after the update the public page still draws Background Blur 61px', $blurDrawn($after['html'], '61'),
        preg_match('#--fm-blur[^;]{0,20}#', $after['html'], $m) ? $m[0] : 'no --fm-blur on the page');

    // Customize still saves, with no Recover.
    [, $skinPage] = $send('smack-skin.php', ['save_skin_settings' => '1', 'csrf_token' => str_repeat('a', 64),
        'active_skin_target' => $slug, 'skin_opt' => ['fm_blur' => '63']]);
    $check('after the update Customize saves Background Blur 63 with no Recover', $get("{$slug}__fm_blur") === '63',
        $get("{$slug}__fm_blur") . ' ' . (preg_match('#No setting, upload or mode change[^.]*\.[^.]*\.#', $text($skinPage), $m) ? $m[0] : ''));
    $check('the Customize page does not ask for RECOVER THE INTEGRITY RECORD',
        !str_contains($text($skinPage), 'No setting, upload or mode change can be saved'));
    $check('the public page draws the new 63px', $blurDrawn($publicPage()['html'], '63'));

    $runCron();
    $cached = json_decode($get('update_check_result'), true);
    $still = array_filter(is_array($cached) ? ($cached['updated_skins'] ?? []) : [], static fn($s): bool => ($s['slug'] ?? '') === $slug);
    $check('the next scheduled check no longer offers the update', is_array($cached) && $still === [], substr($get('update_check_result'), 0, 300));
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $registry, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_SKINUPD')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "desktop-skin-update-keeps-settings-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
