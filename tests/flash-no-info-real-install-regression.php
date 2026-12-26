<?php
/**
 * SS-2177, flash. Sean, 26 Dec 2026: "if no flash info it should say no info."
 *
 * The upload, the post page, the edit and swap pages and the carousel editor
 * all wrote flash "No" when the file had no flash tag at all, so a scan or a
 * PNG claimed the flash had not fired. They now store and offer "No info"; a
 * measured or hand-picked "No" stays "No", and stored values are not
 * rewritten.
 *
 * Signed in as an administrator on a real site (real MariaDB, the real admin
 * files under php -S):
 *   - a JPEG with no camera information is uploaded through the real post
 *     page with FLASH FIRED left on Auto-detect: it is stored as "No info";
 *   - the edit page for that photograph selects "No info", and saving the
 *     form as a browser submits it keeps "No info";
 *   - a photograph already stored with "No" shows "No" selected, and saving
 *     the form keeps "No";
 *   - the swap page and the carousel editor offer "No info";
 *   - the photograph's public page shows no technical section for the
 *     upload whose only detail is flash "No info".
 *
 * FAILS without SNAPSMACK_MARIADB_BIN rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom', 'fileinfo', 'exif'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_FLASHINFO_REEXEC') !== '1') {
    putenv('SNAPSMACK_FLASHINFO_REEXEC=1');
    putenv('SNAPSMACK_FLASHINFO_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_FLASHINFO_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flashinfo-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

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
    if (!$pdo) throw new RuntimeException('the database never answered');
    $pdo->exec('CREATE DATABASE flashinfo CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'flashinfo'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE flashinfo');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };
    $storedFlash = static function (int $id) use ($pdo): ?string {
        $q = $pdo->prepare('SELECT img_exif FROM snap_images WHERE id=?'); $q->execute([$id]);
        $exif = json_decode((string)$q->fetchColumn(), true);
        return is_array($exif) && array_key_exists('flash', $exif) ? (string)$exif['flash'] : null;
    };

    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['core', 'skins', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (array_merge(glob("$root/*.php"), glob("$root/*.js")) as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=flashinfo;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64),'user_ui_mode'=>'pimpmobile']; echo 'in';\n");
    file_put_contents("$site/fixture-router.php", <<<'ROUTER'
<?php
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
chdir(__DIR__);
if (preg_match('#^/([a-zA-Z0-9_-]+)/?$#', $path, $m)) $_GET['name'] = $m[1];
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
require __DIR__ . '/index.php';
return true;
ROUTER);

    // A photograph already stored with a hand-picked "No", beside a camera.
    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    $img = imagecreatetruecolor(1200, 800);
    imagefill($img, 0, 0, imagecolorallocate($img, 60, 90, 140));
    imagejpeg($img, "$site/img_uploads/seed/kept.jpg", 80);
    imagejpeg($img, "$site/img_uploads/seed/thumbs/kept.jpg", 80);
    $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Kept No','kept-no','single','published',9)");
    $keptPost = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id,img_exif)"
        . " VALUES ('Kept No','kept-no','img_uploads/seed/kept.jpg','img_uploads/seed/thumbs/kept.jpg','img_uploads/seed/thumbs/kept.jpg','published',NOW(),1200,800,?,?)")
        ->execute([$keptPost, json_encode(['camera' => 'NIKON D850', 'flash' => 'No'])]);
    $keptId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$keptPost},{$keptId},0,1)");
    // A carousel post, for the carousel editor.
    imagejpeg($img, "$site/img_uploads/seed/car.jpg", 80);
    imagejpeg($img, "$site/img_uploads/seed/thumbs/car.jpg", 80);
    $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Car','car','carousel','published',9)");
    $carPost = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id,img_exif)"
        . " VALUES ('Car','car','img_uploads/seed/car.jpg','img_uploads/seed/thumbs/car.jpg','img_uploads/seed/thumbs/car.jpg','published',NOW(),1200,800,?,?)")
        ->execute([$carPost, json_encode(['camera' => ''])]);
    $carId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$carPost},{$carId},0,1)");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'FLASH FIXTURE', 'page_cache_enabled' => '0', 'active_skin' => 'true-grit', 'site_mode' => 'photoblog']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $send = static function (string $path, $body = null) use ($base, $work): array {
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_PROXY => '',
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]
            + ($body !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body] : []));
        $out = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        return [$status, $out];
    };
    if (!str_contains($send('fixture-sign-in.php')[1], 'in')) throw new RuntimeException('could not sign in');

    /** The form holding $field, read off the real page, as a browser submits it. */
    $form = static function (string $html, string $field): ?array {
        $doc = new DOMDocument();
        @$doc->loadHTML($html);
        foreach ($doc->getElementsByTagName('form') as $f) {
            $has = false;
            foreach ($f->getElementsByTagName('select') as $s) if ($s->getAttribute('name') === $field) $has = true;
            if (!$has) continue;
            $values = [];
            foreach ($f->getElementsByTagName('*') as $el) {
                $name = $el->getAttribute('name');
                if ($name === '' || $el->hasAttribute('disabled')) continue;
                $tag = strtolower($el->nodeName); $type = strtolower($el->getAttribute('type'));
                if ($tag === 'input') {
                    if (in_array($type, ['checkbox', 'radio'], true)) { if ($el->hasAttribute('checked')) $values[] = [$name, $el->getAttribute('value') ?: 'on']; }
                    elseif (!in_array($type, ['file', 'image', 'reset', 'submit', 'button'], true)) $values[] = [$name, $el->getAttribute('value')];
                } elseif ($tag === 'select') {
                    $chosen = null; $first = null;
                    foreach ($el->getElementsByTagName('option') as $o) {
                        $v = $o->hasAttribute('value') ? $o->getAttribute('value') : $o->textContent;
                        if ($first === null) $first = $v;
                        if ($o->hasAttribute('selected')) $chosen = $v;
                    }
                    if (!$el->hasAttribute('multiple')) $values[] = [$name, (string)($chosen ?? $first)];
                } elseif ($tag === 'textarea') $values[] = [$name, $el->textContent];
            }
            return $values;
        }
        return null;
    };
    $selected = static function (?array $values, string $field): ?string {
        foreach ($values ?? [] as [$n, $v]) if ($n === $field) return $v;
        return null;
    };
    $encode = static fn(array $values): string => implode('&', array_map(static fn($p) => rawurlencode($p[0]) . '=' . rawurlencode($p[1]), $values));

    // ── 1. upload a JPEG with no camera information, flash on Auto-detect ──
    $plain = imagecreatetruecolor(1600, 1000);
    imagefill($plain, 0, 0, imagecolorallocate($plain, 120, 80, 40));
    imagejpeg($plain, "$work/no-camera.jpg", 85);
    [$status] = $send('smack-post-solo.php', ['title' => 'No Camera', 'desc' => 'x', 'img_status' => 'published',
        'flash_fire' => '', 'csrf_token' => str_repeat('a', 64), '_snapsmack_ajax' => '1',
        'img_file' => new CURLFile("$work/no-camera.jpg", 'image/jpeg', 'no-camera.jpg')]);
    $uploaded = (int)$pdo->query("SELECT id FROM snap_images WHERE img_title='No Camera' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $check('the post page stored the upload', $uploaded > 0, "status {$status}");
    $check('an upload with no flash tag is stored as flash "No info"', $uploaded > 0 && $storedFlash($uploaded) === 'No info',
        var_export($uploaded > 0 ? $storedFlash($uploaded) : null, true));

    // ── 2. its edit page selects "No info", and saving keeps it ────────────
    if ($uploaded > 0) {
        [, $html] = $send("smack-edit.php?id={$uploaded}");
        $values = $form($html, 'flash_fire');
        $check('the edit page offers "No info"', str_contains($html, '<option value="No info"'), 'no option');
        $check('the edit page selects "No info" for it', $selected($values, 'flash_fire') === 'No info', var_export($selected($values, 'flash_fire'), true));
        if ($values !== null) $send("smack-edit.php?id={$uploaded}", $encode($values));
        $check('saving the edit form unchanged keeps "No info"', $storedFlash($uploaded) === 'No info', var_export($storedFlash($uploaded), true));
    }

    // ── its public page: flash "No info" alone is no technical section ────
    // Checked on a photograph stored exactly as the upload above stores one,
    // published a day ago (the post page stamps its own time, which a test
    // database in another zone can read as not yet published).
    imagejpeg($img, "$site/img_uploads/seed/info.jpg", 80);
    imagejpeg($img, "$site/img_uploads/seed/thumbs/info.jpg", 80);
    $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Only Flash','only-flash','single','published',9)");
    $infoPost = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id,img_exif)"
        . " VALUES ('Only Flash','only-flash','img_uploads/seed/info.jpg','img_uploads/seed/thumbs/info.jpg','img_uploads/seed/thumbs/info.jpg','published',DATE_SUB(NOW(), INTERVAL 1 DAY),1200,800,?,?)")
        ->execute([$infoPost, json_encode(['camera' => '', 'lens' => '', 'focal' => '', 'iso' => '', 'aperture' => '', 'shutter' => '', 'flash' => 'No info'])]);
    $infoId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$infoPost},{$infoId},0,1)");
    [$ps, $page] = $send('only-flash');
    $check('its public page opens', $ps === 200 && str_contains($page, 'Only Flash'), (string)$ps);
    // Only meaningful on a page that opened: never "nothing found on a 404".
    $check('a photograph whose only detail is flash "No info" shows no technical section',
        $ps === 200 && stripos($page, 'TECHNICAL SPECIFICATIONS') === false && stripos($page, 'No info') === false, 'section or value present');

    // ── 3. a stored "No" stays "No" ───────────────────────────────────────
    [, $html] = $send("smack-edit.php?id={$keptId}");
    $values = $form($html, 'flash_fire');
    $check('a stored "No" is shown selected as "No"', $selected($values, 'flash_fire') === 'No', var_export($selected($values, 'flash_fire'), true));
    if ($values !== null) $send("smack-edit.php?id={$keptId}", $encode($values));
    $check('saving the edit form keeps a stored "No"', $storedFlash($keptId) === 'No', var_export($storedFlash($keptId), true));

    // ── 4. the swap page and the carousel editor offer "No info" ──────────
    [, $html] = $send("smack-swap.php?id={$keptId}");
    $swap = $form($html, 'flash_fire');
    $check('the swap page offers "No info" and starts on it', $selected($swap, 'flash_fire') === 'No info', var_export($selected($swap, 'flash_fire'), true));
    // The carousel editor is the edit page of the GRAMOFSMACK skins
    // (manifest edit_page "carousel"), so this site wears one for this step.
    $set(['active_skin' => 'game-on', 'site_mode' => 'carousel']);
    [, $html] = $send("smack-edit.php?id={$carId}");
    $car = $form($html, "exif[{$carId}][flash]");
    $check('the carousel editor offers "No info" and selects it when nothing is stored',
        $selected($car, "exif[{$carId}][flash]") === 'No info', var_export($selected($car, "exif[{$carId}][flash]"), true));
} catch (Throwable $e) {
    $check('the fixture site ran', false, $e->getMessage());
} finally {
    if (is_resource($web)) { proc_terminate($web); proc_close($web); }
    if (is_resource($db)) { proc_terminate($db); proc_close($db); }
    usleep(300000);
    $erase($work);
}

echo $fails ? "\nFAIL: " . count($fails) . " of {$checks} checks failed\n" : "\nPASS: all {$checks} checks\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
