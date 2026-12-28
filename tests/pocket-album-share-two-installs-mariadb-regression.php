<?php
/**
 * SS-1600. POCKET ALBUM sharing, checked on TWO real installs.
 *
 * Commit 3600bc6ac gave the sharing switch a control and a save path, and its
 * test drove the save on sqlite inside one process. What the ticket asks for
 * before it closes is the part that test could not reach: the owner of one
 * site switches sharing on in the admin, and a SECOND site can then read the
 * album. This builds both sites and checks that whole path:
 *
 *   1. the source site, sharing off by default, answers the second site 404
 *      and the second site's page shows nothing;
 *   2. the owner signs in at snap-in.php with a password, opens the real
 *      Configuration page, and submits EVERY field of the real form as the
 *      page served it, with ALBUM SHARING changed to ON;
 *   3. the stored value is 'on', and a fresh load of the Configuration page
 *      shows ON selected;
 *   4. the source now answers the album over HTTP, the second site's cache
 *      refresh (the cron's own function) stores it, and the second site's
 *      page, fetched over HTTP, shows the photographs;
 *   5. switched OFF through the same form, the source refuses again.
 *
 * Two sites, two document roots, two databases (on one MariaDB server), two
 * PHP web servers. NO HUB AND NO JOIN: POCKET ALBUM is a plain public read,
 * and neither site is told about the other except through the shortcode.
 *
 * THE ONE SUBSTITUTION, said plainly. The second site's refresh normally
 * fetches through snap_safe_remote_get(), which refuses loopback addresses,
 * so two installs on one machine can never reach each other through it.
 * The source is therefore given the public-looking address 203.0.113.10
 * (TEST-NET-3, documentation-only, never routed), the shortcode names that
 * address so it passes the second site's address check, and the refresh is
 * handed a fetcher that carries the same request to the source's real
 * server on 127.0.0.1. Every byte the second site stores came from the
 * source over HTTP. The address check itself is covered by
 * tests/pocket-album-display-regression.php.
 *
 * It FAILS without SNAPSMACK_MARIADB_BIN rather than skipping, for the reason
 * given in smackpress-keeps-albums-it-was-not-told-about-regression.php.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'curl', 'mbstring', 'gd', 'fileinfo', 'openssl', 'sodium', 'dom'],
    static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_PA2_REEXEC') !== '1') {
    putenv('SNAPSMACK_PA2_REEXEC=1');
    putenv('SNAPSMACK_PA2_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_PA2_FLAGS'))));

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

// The source's public name. Documentation-only address; see the docblock.
const PA2_SOURCE = 'http://203.0.113.10';
const PA2_ALBUM = 1;

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pa2-' . bin2hex(random_bytes(4));
mkdir($work, 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null;
$webs = [];

try {
    // ── one MariaDB server, two databases, the canonical schema in each ─────
    $dbPort = $port();
    $secret = bin2hex(random_bytes(16));
    exec(escapeshellarg($tool('mariadb-install-db')) . ' --datadir=' . escapeshellarg("$work/db")
        . " --port={$dbPort} --password={$secret} --silent 2>&1", $out, $code);
    if ($code !== 0) throw new RuntimeException('database: ' . implode(' ', array_slice($out, -2)));
    $db = proc_open([$tool('mariadbd'), "--defaults-file=$work/db/my.ini", '--bind-address=127.0.0.1', "--port={$dbPort}"],
        [['file', $null, 'r'], ['file', "$work/db.log", 'w'], ['file', "$work/db.log", 'a']], $p);
    $server = null;
    for ($i = 0; $i < 100 && !$server; $i++) {
        try { $server = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4", 'root', $secret, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if (!$server) throw new RuntimeException('the database never answered');

    $password = bin2hex(random_bytes(12));
    $sites = [];
    foreach (['source', 'display'] as $name) {
        $server->exec("CREATE DATABASE pa2_{$name} CHARACTER SET utf8mb4");
        $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', "pa2_{$name}"],
            [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
            $p, null, ['MYSQL_PWD' => $secret] + getenv());
        if (proc_close($load) !== 0) throw new RuntimeException("the schema did not load into {$name}");
        $pdo = new PDO("mysql:host=127.0.0.1;port={$dbPort};dbname=pa2_{$name};charset=utf8mb4", 'root', $secret,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

        // ── the install: its own copy of the product and its own db.php ─────
        $dir = "$work/$name";
        $copy("$root/core", "$dir/core");
        $copy("$root/assets", "$dir/assets");
        $copy("$root/skins/new-horizon", "$dir/skins/new-horizon");
        foreach (glob("$root/*.php") as $f) copy($f, "$dir/" . basename($f));
        file_put_contents("$dir/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=pa2_{$name};charset=utf8mb4','root','{$secret}',"
            . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");

        $webPort = $port();
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ([
            'site_url' => ($name === 'source' ? PA2_SOURCE : "http://127.0.0.1:{$webPort}") . '/',
            'site_name' => $name === 'source' ? 'Source Fixture' : 'Display Fixture',
            'site_mode' => 'photoblog', 'active_skin' => 'new-horizon', 'active_theme' => 'midnight-lime',
            'timezone' => 'America/Edmonton', 'date_format' => 'Y-m-d', 'last_update_check' => '2099-01-01 00:00:00',
            'fedi_enabled' => '0', 'fediverse_enabled' => '0', 'page_cache_enabled' => '0', 'cache_enabled' => '0',
        ] as $k => $v) $q->execute([$k, $v]);

        $router = "{$work}/{$name}-router.php";
        file_put_contents($router, "<?php\n"
            // SS-2061: /snap-in.php no longer answers, so the login is reached as
            // a browser reaches it, at /snap-in, which .htaccess routes to
            // snap-in.php. php -S reads no .htaccess; this router does that one
            // rewrite and leaves every other request to php -S. It lives outside
            // the site folder so it is never one of the site's files.
            . "\$p = (string)parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);\n"
            . "if (\$p !== '/snap-in') return false;\n"
            . "chdir(" . var_export($dir, true) . "); \$_SERVER['SCRIPT_FILENAME'] = " . var_export($dir, true) . " . '/snap-in.php'; \$_SERVER['SCRIPT_NAME'] = '/snap-in.php';\n"
            . "require " . var_export($dir, true) . " . '/snap-in.php';\n");
        $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'log_errors=1',
            '-d', "error_log={$work}/{$name}-php.log", '-S', "127.0.0.1:{$webPort}", '-t', $dir, $router]),
            [['file', $null, 'r'], ['file', "$work/{$name}-web.log", 'w'], ['file', "$work/{$name}-web.log", 'a']], $p);
        $webs[] = $web;
        for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }
        $sites[$name] = ['pdo' => $pdo, 'port' => $webPort, 'dir' => $dir, 'jar' => "$work/{$name}.cookies"];
    }
    $source = $sites['source'];
    $display = $sites['display'];

    // ── the source: an owner who signs in with a password, and an album ──────
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $source['pdo']->prepare("INSERT INTO snap_users (username,email,password_hash,user_role,preferred_skin) VALUES ('fixture-owner','owner@example.test',?,'admin','midnight-lime')")
        ->execute([$hash]);
    $source['pdo']->exec("INSERT INTO snap_albums (id,album_name,album_slug) VALUES (" . PA2_ALBUM . ",'Shared fixture album','shared-fixture-album')");
    foreach ([1 => [1200, 800], 2 => [800, 1200], 3 => [1000, 1000]] as $id => [$w, $h]) {
        $source['pdo']->exec("INSERT INTO snap_images (id,img_title,img_slug,img_file,img_thumb_aspect,img_status,img_date,img_width,img_height)
            VALUES ({$id},'Shared {$id}','shared-{$id}','img_uploads/shared-{$id}.jpg','img_uploads/thumbs/shared-{$id}.jpg','published','2026-12-01 12:00:00',{$w},{$h})");
        $source['pdo']->exec("INSERT INTO snap_image_album_map (image_id,album_id) VALUES ({$id}," . PA2_ALBUM . ")");
    }
    // A photograph NOT in the album, so a source that ignored the album id
    // would be caught by the count.
    $source['pdo']->exec("INSERT INTO snap_images (id,img_title,img_slug,img_file,img_status,img_date,img_width,img_height)
        VALUES (4,'Not shared','not-shared','img_uploads/not-shared.jpg','published','2026-12-01 12:00:00',900,600)");

    // ── the display site: one public page carrying the shortcode ─────────────
    $display['pdo']->prepare("INSERT INTO snap_pages (slug,title,content,is_active) VALUES ('shared-album','Shared album',?,1)")
        ->execute(['<p>Album from the other site.</p>[pocket_album src="' . PA2_SOURCE . '" album="' . PA2_ALBUM . '"]']);

    // ── HTTP ─────────────────────────────────────────────────────────────────
    $http = static function (array $site, string $path, ?string $body = null): array {
        $c = curl_init("http://127.0.0.1:{$site['port']}/{$path}");
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEJAR => $site['jar'], CURLOPT_COOKIEFILE => $site['jar']]
            + ($body !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']] : []));
        $text = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c); // writes the cookie jar
        return [$status, $text];
    };
    // What the display site's refresh is handed instead of snap_safe_remote_get:
    // the same request, carried to the source's real server. Same return shape.
    $fetcher = static function (string $url, string $agent, array $accept = []) use ($source): array {
        if (strpos($url, PA2_SOURCE . '/') !== 0) {
            return ['ok' => false, 'code' => 0, 'body' => '', 'error' => 'fixture fetcher: not the source ' . $url];
        }
        $c = curl_init("http://127.0.0.1:{$source['port']}/" . substr($url, strlen(PA2_SOURCE . '/')));
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => $agent, CURLOPT_HTTPHEADER => $accept]);
        $body = (string)curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        return $code === 200 && $body !== ''
            ? ['ok' => true, 'code' => $code, 'body' => $body, 'error' => '']
            : ['ok' => false, 'code' => $code, 'body' => '', 'error' => 'HTTP ' . $code];
    };
    $stored = static function () use ($source): ?string {
        $v = $source['pdo']->query("SELECT setting_val FROM snap_settings WHERE setting_key='pocket_album_share'")->fetchColumn();
        return $v === false ? null : (string)$v;
    };
    $api = static fn(): array => $http($source, 'api.php?route=pocket-album&album=' . PA2_ALBUM . '&page=1');

    // The display site's code, loaded the way its cron loads it.
    require_once $display['dir'] . '/core/pocket-album-display.php';
    $refresh = static fn(): array => pocket_album_refresh_one($display['pdo'], PA2_SOURCE, PA2_ALBUM, null, $fetcher);
    $tiles = static function () use ($http, $display): array {
        [$status, $html] = $http($display, 'index.php?name=shared-album');
        preg_match_all('/<a class="snap-pocket-tile[^"]*" href="([^"]*)"/', $html, $m);
        return [$status, $m[1], $html];
    };

    // ── the Configuration form, read and submitted as a browser would ────────
    $configForm = static function (string $html): array {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $form = $dom->getElementById('config-form');
        if (!$form) return [null, []];
        $xp = new DOMXPath($dom);
        // A field belongs to the form if it is inside it or names it with form="".
        $fields = [];
        $nodes = $xp->query('.//input | .//select | .//textarea', $form);
        $outside = $xp->query('//*[@form="config-form"]');
        $all = array_merge(iterator_to_array($nodes), iterator_to_array($outside));
        $shareSelected = null;
        foreach ($all as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $el->hasAttribute('disabled')) continue;
            $tag = strtolower($el->nodeName);
            if ($tag === 'input') {
                $type = strtolower($el->getAttribute('type') ?: 'text');
                if (in_array($type, ['submit', 'button', 'image', 'reset', 'file'], true)) continue;
                if (in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked')) continue;
                $fields[] = [$name, $el->hasAttribute('value') ? $el->getAttribute('value') : ($type === 'checkbox' ? 'on' : '')];
            } elseif ($tag === 'textarea') {
                $fields[] = [$name, $el->textContent];
            } else {
                $options = $xp->query('.//option', $el);
                $pick = null;
                foreach ($options as $o) if ($o->hasAttribute('selected')) $pick = $o;
                if (!$pick && $options->length) $pick = $options->item(0);
                $value = $pick ? ($pick->hasAttribute('value') ? $pick->getAttribute('value') : trim($pick->textContent)) : '';
                if ($name === 'settings[pocket_album_share]') $shareSelected = $value;
                $fields[] = [$name, $value];
            }
        }
        return [$shareSelected, $fields];
    };
    $submit = static function (array $fields, string $share) use ($http, $source): array {
        $pairs = [];
        $seen = false;
        foreach ($fields as [$name, $value]) {
            if ($name === 'settings[pocket_album_share]') { $value = $share; $seen = true; }
            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }
        if (!$seen) return [0, 'the form carried no ALBUM SHARING control'];
        $pairs[] = 'save_settings=';
        return $http($source, 'smack-settings.php', implode('&', $pairs));
    };

    // ════ 1. OFF UNTIL SOMEONE TURNS IT ON ═══════════════════════════════════
    $check('a new source has no stored sharing value', $stored() === null, var_export($stored(), true));
    [$status, $body] = $api();
    $check('with sharing off, the source answers the album request 404', $status === 404, "{$status} {$body}");
    $r = $refresh();
    $check('with sharing off, the display site\'s refresh gets nothing', !$r['ok'] && str_contains($r['error'], '404'), json_encode($r));
    [$status, $hrefs, $html] = $tiles();
    $check('the display site\'s page itself answers 200', $status === 200, (string)$status);
    $check('the display site\'s page carries the page body (it is the right page)', str_contains($html, 'Album from the other site.'), substr(strip_tags($html), 0, 200));
    $check('with sharing off, the display site\'s page shows no photographs from the source', $hrefs === [], implode(' ', $hrefs));

    // ════ 2. THE OWNER SIGNS IN AND SAVES THE REAL FORM ══════════════════════
    [$status] = $http($source, 'snap-in');
    $check('the source\'s login page answers', $status === 200, (string)$status);
    [$status, $body] = $http($source, 'snap-in',
        http_build_query(['login_type' => 'password', 'username' => 'fixture-owner', 'password' => $password]));
    $check('the owner\'s password is accepted (the login redirects)', $status === 302 || $status === 303, $status . ' ' . substr(strip_tags($body), 0, 200));
    [$status, $html] = $http($source, 'smack-settings.php');
    $check('the Configuration page opens for the signed-in owner', $status === 200 && str_contains($html, 'id="config-form"'), $status . ' ' . substr(strip_tags($html), 0, 200));
    [$shown, $fields] = $configForm($html);
    $check('the Configuration form carries the ALBUM SHARING control', $shown !== null, 'no settings[pocket_album_share] in the form');
    $check('before any save, ALBUM SHARING shows OFF', $shown === 'off', var_export($shown, true));
    $check('the form carries its CSRF token', in_array('csrf_token', array_column($fields, 0), true), implode(',', array_column($fields, 0)));
    $siteUrlBefore = $source['pdo']->query("SELECT setting_val FROM snap_settings WHERE setting_key='site_url'")->fetchColumn();

    [$status, $after] = $submit($fields, 'on');
    $check('the save is accepted', $status === 200 && str_contains($after, 'Engine parameters updated successfully'), $status . ' ' . substr(strip_tags($after), 0, 300));

    // ════ 3. STORED, AND STILL ON AFTER A FRESH LOAD ═════════════════════════
    $check('the stored value is exactly "on"', $stored() === 'on', var_export($stored(), true));
    $check('saving the whole form left the site address as it was',
        $source['pdo']->query("SELECT setting_val FROM snap_settings WHERE setting_key='site_url'")->fetchColumn() === $siteUrlBefore);
    [$status, $html] = $http($source, 'smack-settings.php');
    [$shown, $fields] = $configForm($html);
    $check('a fresh load of the Configuration page shows ALBUM SHARING ON', $status === 200 && $shown === 'on', $status . ' ' . var_export($shown, true));

    // ════ 4. THE SECOND SITE CAN READ THE ALBUM ══════════════════════════════
    [$status, $body] = $api();
    $payload = json_decode($body, true);
    $check('with sharing on, the source answers the album request 200', $status === 200, "{$status} " . substr($body, 0, 200));
    $ids = array_map(static fn($p) => (int)($p['id'] ?? 0), $payload['photographs'] ?? []);
    sort($ids);
    $check('the source sends exactly the album\'s three photographs', $ids === [1, 2, 3], json_encode($ids));
    $check('every URL the source sends is on its own public address',
        ($payload['photographs'] ?? []) !== [] && array_reduce($payload['photographs'], static fn($ok, $p) =>
            $ok && str_starts_with((string)$p['page_url'], PA2_SOURCE . '/') && str_starts_with((string)$p['thumb_url'], PA2_SOURCE . '/'), true),
        substr($body, 0, 300));
    $r = $refresh();
    $check('the display site\'s refresh stores the album', $r['ok'] && $r['fetched'] === 3, json_encode($r));
    [$status, $hrefs] = $tiles();
    sort($hrefs);
    $want = [PA2_SOURCE . '/shared-1', PA2_SOURCE . '/shared-2', PA2_SOURCE . '/shared-3'];
    $check('the display site\'s page shows the source\'s three photographs, linked to the source',
        $status === 200 && $hrefs === $want, $status . ' ' . implode(' ', $hrefs));

    // ════ 5. A CRAFTED VALUE IS STORED AS OFF; OFF THROUGH THE FORM REFUSES ══
    [$status] = $submit($fields, '1');
    $check('a crafted value ("1") posted through the form is stored as "off"', $stored() === 'off', var_export($stored(), true));
    [$status] = $submit($fields, 'on');
    $check('switched back on through the form', $stored() === 'on', var_export($stored(), true));
    [$status, $html] = $http($source, 'smack-settings.php');
    [, $fields] = $configForm($html);
    [$status] = $submit($fields, 'off');
    $check('switched OFF through the form, the stored value is "off"', $stored() === 'off', var_export($stored(), true));
    [$status, $html] = $http($source, 'smack-settings.php');
    [$shown] = $configForm($html);
    $check('a fresh load after switching off shows ALBUM SHARING OFF', $shown === 'off', var_export($shown, true));
    [$status, $body] = $api();
    $check('switched off, the source answers the album request 404 again', $status === 404, "{$status} {$body}");
    $r = $refresh();
    $check('switched off, the display site\'s next refresh gets nothing', !$r['ok'] && str_contains($r['error'], '404'), json_encode($r));

    $logs = '';
    foreach (['source', 'display'] as $name) $logs .= (string)@file_get_contents("$work/{$name}-php.log");
    $check('neither site logged a PHP fatal error', !preg_match('/PHP Fatal/i', $logs), substr($logs, 0, 400));
} catch (Throwable $e) {
    $fails[] = 'the test sites could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach (array_merge($webs, [$db]) as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($server, $pdo, $source, $display, $sites, $refresh, $fetcher, $stored, $tiles, $api, $submit, $http);
    if (getenv('SNAPSMACK_KEEP_PA2')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "pocket-album-share-two-installs-mariadb-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
