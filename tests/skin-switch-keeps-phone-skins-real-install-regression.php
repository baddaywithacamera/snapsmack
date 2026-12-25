<?php
/**
 * SS-2143. Switching skins never removes either phone skin.
 *
 * When the owner activates a skin, smack-skin.php removes every inactive
 * installed skin (skin_registry_evaporate_inactive). Both activation paths --
 * the gallery's ACTIVATE button (gallery_action=activate) and saving the
 * Customize tab for another skin (save_skin_settings with a new
 * active_skin_target) -- kept only SNAPSMACK_MOBILE_SKIN, PHOTOGRAM. TELEGRAM,
 * the phone skin for SMACKTALK essay sites, was removed with the rest, and a
 * phone visitor to the essay site got PHOTOGRAM until the updater reinstalled
 * TELEGRAM.
 *
 * This test builds a real site (real MariaDB, the real admin page under
 * php -S, an owner signed in through a fixture session) with six skins
 * installed and a signed-package integrity record for each, switches skins
 * through each admin path on a SMACKTALK site and on a photoblog site, and
 * then reads what is left in skins/ and which skin draws the home page for a
 * phone and for a desktop.
 *
 * Measured on 1f3953253 (25 Dec 2026) before the repair: on both paths and
 * both site types skins/telegram was removed; on the SMACKTALK site the phone
 * visitor then got PHOTOGRAM.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_KEEPPHONE_REEXEC') !== '1') {
    putenv('SNAPSMACK_KEEPPHONE_REEXEC=1');
    putenv('SNAPSMACK_KEEPPHONE_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_KEEPPHONE_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'keepphone-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

$phoneUa = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
$deskUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

// Each case: the site, the skins installed before the switch, the skin
// activated, and the phone skin a phone visitor must get afterwards.
$cases = [
    ['mode' => 'smacktalk', 'from' => 'alfred', 'to' => 'comrade', 'path' => 'gallery',
     'installed' => ['alfred', 'comrade', 'stanley', 'rational-geo', 'telegram', 'photogram'], 'phone' => 'telegram'],
    ['mode' => 'smacktalk', 'from' => 'alfred', 'to' => 'stanley', 'path' => 'customize',
     'installed' => ['alfred', 'comrade', 'stanley', 'rational-geo', 'telegram', 'photogram'], 'phone' => 'telegram'],
    ['mode' => 'photoblog', 'from' => 'rational-geo', 'to' => 'new-horizon', 'path' => 'gallery',
     'installed' => ['rational-geo', 'new-horizon', 'onyx', 'alfred', 'telegram', 'photogram'], 'phone' => 'photogram'],
    ['mode' => 'photoblog', 'from' => 'rational-geo', 'to' => 'onyx', 'path' => 'customize',
     'installed' => ['rational-geo', 'new-horizon', 'onyx', 'alfred', 'telegram', 'photogram'], 'phone' => 'photogram'],
];
$phoneSkins = ['telegram', 'photogram'];

try {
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
    $pdo->exec('CREATE DATABASE keepphone CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'keepphone'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE keepphone');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };

    // ── the site itself, a copy ──────────────────────────────────────────────
    foreach (['core', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=keepphone;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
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
    $set(['site_url' => $base, 'site_name' => 'KEEP PHONE SKINS FIXTURE', 'homepage_mode' => 'latest_post', 'page_cache_enabled' => '0']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $send = static function (string $path, array $fields = []) use ($base, $work): string {
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_PROXY => '',
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]
            + ($fields ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields)] : []));
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c); // writes the cookie jar
        return $status . ' ' . substr(trim(preg_replace('/\s+/', ' ', strip_tags($body))), 0, 200);
    };
    /** The skin whose own stylesheet draws the home page for this visitor. */
    $drawnBy = static function (string $ua, ?string $hint) use ($base): string {
        $c = curl_init($base);
        $headers = ['User-Agent: ' . $ua];
        if ($hint !== null) $headers[] = 'Sec-CH-UA-Mobile: ' . $hint;
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 6, CURLOPT_HTTPHEADER => $headers]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        preg_match_all('#<link\b[^>]*\bhref=["\'][^"\']*?/skins/([a-z0-9-]+)/[^"\']*\.css#i', $body, $m);
        return $status . ' ' . implode('+', array_values(array_unique($m[1])));
    };
    if (!str_contains($send('fixture-sign-in.php'), 'in')) throw new RuntimeException('could not sign in');

    foreach ($cases as $case) {
        ['mode' => $mode, 'from' => $from, 'to' => $to, 'path' => $path, 'installed' => $installed, 'phone' => $phone] = $case;
        $label = "{$mode} site, {$from} to {$to} through the " . ($path === 'gallery' ? 'gallery ACTIVATE button' : 'Customize tab SAVE');
        echo "\n── {$label} ──\n";

        // Install the skins as a signed package would: the files, and an
        // integrity record for every file (the admin refuses to activate a
        // skin without one).
        $erase("$site/skins");
        $pdo->exec('DELETE FROM snap_file_manifest');
        $record = $pdo->prepare("INSERT INTO snap_file_manifest (file_path, expected_hash, file_size, skin_id, baseline_set, last_status, baseline_origin)"
            . " VALUES (?, ?, ?, ?, NOW(), 'ok', 'release')");
        foreach ($installed as $skin) {
            $copy("$root/skins/$skin", "$site/skins/$skin");
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$site/skins/$skin", FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile()) continue;
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen("$site/")));
                $record->execute([$relative, hash_file('sha256', $file->getPathname()), $file->getSize(), $skin]);
            }
        }
        $set(['site_mode' => $mode, 'active_skin' => $from]);
        $before = $drawnBy($phoneUa, '?1');
        $check("{$label}: before the switch a phone gets {$phone}", $before === "200 {$phone}", $before);

        $answer = $path === 'gallery'
            ? $send('smack-skin.php?tab=gallery', ['gallery_action' => 'activate', 'skin_slug' => $to, 'csrf_token' => str_repeat('a', 64)])
            : $send('smack-skin.php?s=' . $to, ['save_skin_settings' => '1', 'active_skin_target' => $to, 'csrf_token' => str_repeat('a', 64)]);
        $active = (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='active_skin'")->fetchColumn();
        $check("{$label}: the switch happened (active_skin is {$to})", $active === $to, "active_skin={$active}; admin answered: {$answer}");

        $left = array_values(array_filter(scandir("$site/skins"), static fn(string $f): bool => $f[0] !== '.' && is_dir("$site/skins/$f")));
        sort($left);
        echo "  skins/ afterwards: " . implode(', ', $left) . "\n";
        foreach ($phoneSkins as $keep) {
            $check("{$label}: skins/{$keep} is still installed", in_array($keep, $left, true), implode(', ', $left));
        }
        // Inactive desktop skins are still removed exactly as before.
        $gone = array_values(array_diff($installed, [$to], $phoneSkins));
        $check("{$label}: inactive desktop skins were removed (" . implode(', ', $gone) . ')',
            array_intersect($gone, $left) === [], implode(', ', $left));
        $check("{$label}: the new active skin is installed", in_array($to, $left, true), implode(', ', $left));

        $after = $drawnBy($phoneUa, '?1');
        $check("{$label}: afterwards a phone gets {$phone}", $after === "200 {$phone}", $after);
        $desk = $drawnBy($deskUa, null);
        $check("{$label}: afterwards a desktop gets {$to}", $desk === "200 {$to}", $desk);
    }
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_KEEPPHONE')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "skin-switch-keeps-phone-skins-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
