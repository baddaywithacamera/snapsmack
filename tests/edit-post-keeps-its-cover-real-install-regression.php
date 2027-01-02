<?php
/**
 * SS-1190, SS-1189. Changing a post's photos in Edit Post.
 *
 * Every photo added there was stored as "not the cover". Replacing a post's
 * only photo, or taking out its cover beside a new one, left the post with no
 * cover, and the public grid and the Light Table look posts up by cover: the
 * post vanished from one and was blank in the other. A new photo also showed
 * at its full size before saving, and taking out two new photos could take out
 * the wrong one.
 *
 * Builds a real site on a real MariaDB and uses the real edit page in a real
 * browser. FAILS without SNAPSMACK_MARIADB_BIN rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom', 'fileinfo', 'exif'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_KEEPCOVER_REEXEC') !== '1') {
    putenv('SNAPSMACK_KEEPCOVER_REEXEC=1');
    putenv('SNAPSMACK_KEEPCOVER_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_KEEPCOVER_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'keepcover-' . bin2hex(random_bytes(4));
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
    $pdo->exec('CREATE DATABASE keepcover CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'keepcover'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE keepcover');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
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
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=keepcover;charset=utf8mb4','root','{$secret}',"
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

    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    $picture = static function (string $to, int $w, int $h, int $red): void {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, $red, 90, 140));
        imagejpeg($img, $to, 80);
    };
    /** A published post holding these photos, the first of them its cover. */
    $post = static function (string $slug, int $photos) use ($pdo, $picture, $site): int {
        $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('{$slug}','{$slug}','" . ($photos > 1 ? 'carousel' : 'single') . "','published',9)");
        $id = (int)$pdo->lastInsertId();
        for ($n = 0; $n < $photos; $n++) {
            $file = "img_uploads/seed/{$slug}{$n}.jpg"; $thumb = "img_uploads/seed/thumbs/{$slug}{$n}.jpg";
            $picture("$site/$file", 1200, 800, 60); $picture("$site/$thumb", 400, 400, 60);
            $pdo->prepare("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id,img_exif)"
                . " VALUES (?,?,?,?,?,'published',NOW(),1200,800,?,'{}')")->execute([$slug, $slug . $n, $file, $thumb, $thumb, $id]);
            $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$id}," . (int)$pdo->lastInsertId() . ",{$n}," . ($n ? 0 : 1) . ')');
        }
        return $id;
    };
    /** [file, is it the cover] for each photo in the post, in order. */
    $holds = static fn(int $id): array => array_map(static fn($r) => [basename($r['img_file']), (int)$r['is_cover']],
        $pdo->query("SELECT i.img_file, pi.is_cover FROM snap_post_images pi JOIN snap_images i ON i.id=pi.image_id WHERE pi.post_id={$id} ORDER BY pi.sort_position")->fetchAll());
    foreach (['wide.jpg' => [4000, 2600], 'second.jpg' => [900, 600], 'third.jpg' => [600, 900]] as $name => [$w, $h]) $picture("$work/$name", $w, $h, 200);

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'COVER FIXTURE', 'page_cache_enabled' => '0', 'active_skin' => 'the-grid', 'site_mode' => 'carousel']);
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


    $grid = static fn(): string => $send('')[1];
    $edit = static function (int $id, array $steps, int $width = 1440) use ($root, $base, $work, $pdo): array {
        // Edit Post is opened by one of the post's photos.
        $photo = (int)$pdo->query("SELECT image_id FROM snap_post_images WHERE post_id={$id} ORDER BY sort_position LIMIT 1")->fetchColumn();
        $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/edit-post-photos-harness.cjs") . ' ' . escapeshellarg($base)
            . " {$photo} {$width} " . escapeshellarg($work) . ' ' . implode(' ', $steps) . ' 2>&1');
        $r = json_decode($raw, true);
        if (!is_array($r) || isset($r['error'])) throw new RuntimeException('the browser: ' . substr($raw, -400));
        return $r;
    };

    // ── the post's only photo is replaced ────────────────────────────────────
    $only = $post('only', 1);
    $check('before: the post is in the public grid', str_contains($grid(), 'only0.jpg'));
    $r = $edit($only, ['remove:0', 'add:wide.jpg', 'measure', 'save']);
    $now = $holds($only);
    $check('the new photo is the only one, and the cover', count($now) === 1 && $now[0][0] !== 'only0.jpg' && $now[0][1] === 1, json_encode($now));
    $check('and the public grid shows it', count($now) === 1 && str_contains($grid(), $now[0][0]));
    $check('no page error', $r['errors'] === [], json_encode($r['errors']));

    // ── a new photo fits its card before saving, at each supported width ─────
    foreach ([1920, 1440, 1024] as $width) {
        $m = $edit($post("fit{$width}", 1), ['add:wide.jpg', 'measure'], $width)['measured'];
        [$old, $new] = [$m['cards'][0] ?? [], $m['cards'][1] ?? []];
        $check("{$width}: the new card is the size of a saved one", $new !== [] && abs($old['card'] - $new['card']) < 1 && abs($old['square'] - $new['square']) < 1, json_encode($m));
        $check("{$width}: its photo is inside the square, whole", $new !== [] && $new['inside'] && abs($new['ratio'] - 4000 / 2600) < 0.02, json_encode($m));
        $check("{$width}: the page does not scroll sideways", $m['sideways'] === false, json_encode($m));
        $check("{$width}: its remove button can be reached", ($new['removable'] ?? false) === true, json_encode($m));
    }

    // ── only the cover is taken out ──────────────────────────────────────────
    $three = $post('three', 3);
    $edit($three, ['remove:0', 'add:second.jpg', 'save']);
    $now = $holds($three);
    $check('the next photo becomes the cover and the new one goes last',
        array_slice($now, 0, 2) === [['three1.jpg', 1], ['three2.jpg', 0]] && count($now) === 3 && $now[2][1] === 0, json_encode($now));

    // ── a new photo dragged to the front before the cover is taken out ───────
    $front = $post('front', 2);
    $r = $edit($front, ['add:second.jpg', 'cover', 'front:2', 'cover', 'remove:1', 'save', 'cover']);
    $now = $holds($front);
    $check('the new photo moved to the front is the cover after one save',
        array_column($now, 1) === [1, 0] && $now[1][0] === 'front1.jpg' && $now[0][0] !== 'front0.jpg', json_encode($now));
    $check('and it says so before and after saving', $r['cover'] === [[0], [0], [0]], json_encode($r['cover']));

    // ── a cover chosen elsewhere, such as the Light Table ────────────────────
    $chosen = static function (string $slug, int $photos, int $cover) use ($post, $pdo): int {
        $id = $post($slug, $photos);
        $pdo->exec("UPDATE snap_post_images SET is_cover=(sort_position={$cover}) WHERE post_id={$id}");
        return $id;
    };
    $names = static fn(array $now): array => array_map(static fn($p) => $p[1] ? "[{$p[0]}]" : $p[0], $now);
    $cases = [
        // what is done to three photos whose cover is the third => the result
        ['a small save keeps it',                    [],                         ['0.jpg', '1.jpg', '[2.jpg]']],
        ['moving other photos about keeps it',       ['move:0,1'],               ['1.jpg', '0.jpg', '[2.jpg]']],
        ['another photo moved to the front is it',   ['front:1'],                ['[1.jpg]', '0.jpg', '2.jpg']],
        ['taking it out gives it to the first',      ['remove:2'],               ['[0.jpg]', '1.jpg']],
        ['moved to the front, it stays the cover',   ['front:2'],                ['[2.jpg]', '0.jpg', '1.jpg']],
    ];
    foreach ($cases as $n => [$what, $steps, $want]) {
        $id = $chosen("chosen{$n}x", 3, 2);
        $edit($id, [...$steps, 'save']);
        $now = str_replace("chosen{$n}x", '', $names($holds($id)));
        $check("a chosen cover: {$what}", $now === $want, json_encode($now));
    }
    $away = $post('away', 3);
    $edit($away, ['move:0,2', 'save']);
    $check('a cover moved away from the front hands over to the new first photo',
        $names($holds($away)) === ['[away1.jpg]', 'away2.jpg', 'away0.jpg'], json_encode($holds($away)));

    // ── new photos are saved where they were put ─────────────────────────────
    $put = $post('put', 2);
    $edit($put, ['add:second.jpg', 'add:third.jpg', 'move:3,1', 'save']);
    $wide = $pdo->query("SELECT i.img_width FROM snap_post_images pi JOIN snap_images i ON i.id=pi.image_id WHERE pi.post_id={$put} ORDER BY pi.sort_position")->fetchAll(PDO::FETCH_COLUMN);
    $check('two new photos keep the order they were dragged into', array_map('intval', $wide) === [1200, 600, 1200, 900]
        && array_column($holds($put), 1) === [1, 0, 0, 0], json_encode([$wide, $holds($put)]));

    // ── an ordinary save changes nothing ─────────────────────────────────────
    $same = $post('same', 3); $before = $holds($same);
    $edit($same, ['save']);
    $check('saving without touching the photos keeps them and the cover', $holds($same) === $before, json_encode($holds($same)));

    // ── two of three new photos are taken out again ──────────────────────────
    $pick = $post('pick', 1);
    $edit($pick, ['add:wide.jpg', 'add:second.jpg', 'add:third.jpg', 'remove:1', 'remove:1', 'save']);
    $now = $holds($pick);
    $size = count($now) === 2 ? $pdo->query("SELECT i.img_width, i.img_height FROM snap_post_images pi JOIN snap_images i ON i.id=pi.image_id WHERE pi.post_id={$pick} ORDER BY pi.sort_position DESC LIMIT 1")->fetch(PDO::FETCH_NUM) : null;
    $check('the one left is the one that is saved', array_map('intval', (array)$size) === [600, 900], json_encode([$now, $size]));

    // ── SS-1814: the AI hashtags button reads the cover ──────────────────────
    // A stand-in key; the browser answers for the AI, so nothing is sent out.
    $set(['ai_cost_accepted' => '1', 'ai_provider' => 'gemini', 'ai_key_gemini' => 'fixture-not-a-real-key']);
    $near = static fn(array $sent, int $red, string $name): bool => abs($sent['red'] - $red) < 12 && $sent['name'] === $name;
    $picture("$work/other.jpg", 900, 600, 130);
    $r = $edit($post('aipost', 2), ['ai', 'ai', 'remove:0', 'remove:0', 'add:wide.jpg', 'ai']);
    $check('Edit Post: the saved cover is read, once', count($r['ai']) === 2 && $near($r['ai'][0], 60, 'aipost0.jpg')
        && $r['said'][0]['tags'] === '#photo1' && $r['said'][1]['tags'] === '#photo1', json_encode([$r['ai'], $r['said']]));
    $check('Edit Post: a photo that replaces it is read afresh, before saving', $near($r['ai'][1] ?? ['red' => 0, 'name' => ''], 200, 'wide.jpg')
        && $r['said'][2]['tags'] === '#photo2', json_encode([$r['ai'], $r['said']]));
    $r = $edit($only, ['gram', 'ai', 'stage:wide.jpg', 'stage:other.jpg', 'ai', 'first:1', 'ai']);
    $check('new post: with no photo, nothing is sent and it says so', str_contains($r['said'][0]['status'], 'Choose an image first') && $r['said'][0]['tags'] === '', json_encode($r['said']));
    $check('new post: the first photo is read', $near($r['ai'][0] ?? ['red' => 0, 'name' => ''], 200, 'wide.jpg') && $r['said'][1]['tags'] === '#photo1', json_encode([$r['ai'], $r['said']]));
    $check('new post: another photo moved to the front is read instead', count($r['ai']) === 2 && $near($r['ai'][1], 130, 'other.jpg') && $r['said'][2]['tags'] === '#photo2', json_encode([$r['ai'], $r['said']]));
    // The photo changes while the AI is still reading the one before it.
    foreach ([
        'new post'     => ['gram', 'stage:wide.jpg', 'stage:other.jpg', 'slow', 'caption', 'first:1', 'ai', 'answer'],
        'single photo' => ['solo', 'choose:wide.jpg', 'slow', 'caption', 'choose:other.jpg', 'ai', 'answer'],
    ] as $where => $steps) {
        $set(['site_mode' => $where === 'single photo' ? 'photoblog' : 'carousel']);
        $r = $edit($only, $steps);
        $check("{$where}: each photo is read for itself", count($r['ai']) === 2 && $near($r['ai'][0], 200, 'wide.jpg') && $near($r['ai'][1], 130, 'other.jpg'), json_encode($r['ai']));
        $check("{$where}: the late answer about the first photo is not used", $r['fields']['caption'] === '' && $r['fields']['tags'] === '#photo2'
            && str_contains($r['fields']['status'], 'The photo changed.'), json_encode($r['fields']));
    }
    $set(['site_mode' => 'carousel']);
    $r = $edit($only, ['gram', 'stage:wide.jpg', 'slow', 'caption', 'answer', 'ai']);
    $check('two buttons for one photo still make one request', count($r['ai']) === 1 && $r['fields']['caption'] === 'words1' && $r['said'][0]['tags'] === '#photo1', json_encode([$r['ai'], $r['fields']]));
    $check('no page error on either page', $r['errors'] === [], json_encode($r['errors']));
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
