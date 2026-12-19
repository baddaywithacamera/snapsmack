<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.
//
// SS-2070: the hub's fleet login address goes only to the blogs the owner
// ticks, and one blog that is offline, older or refuses no longer stops the
// others. Sean, 2026-12-19: "Push to all spokes from hub ui was useless.
// Cannot set shared login slug." Before this, any blog that refused the check
// stopped the rotation for every blog and the hub, and every blog was always
// the target.
//
// The hub is the real smack-fleet-settings.php, run in its own PHP process
// with only sign-in and the password/2FA check stubbed to pass. Each "real"
// blog runs the real api.php and core on a local port with its own sqlite
// database, and logs every request it receives. Nothing here reaches a live site.

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/snap-fleet-login-' . bin2hex(random_bytes(6));
@mkdir($work, 0777, true);
$passed = 0;
$failed = 0;
$check = function (string $label, bool $ok) use (&$passed, &$failed): void {
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . "\n";
    $ok ? $passed++ : $failed++;
};

function fl_rm(string $d): void {
    if (!is_dir($d)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($d);
}
function fl_port(): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $n = stream_socket_get_name($s, false); fclose($s); return (int)substr($n, strrpos($n, ':') + 1); }
function fl_serve(string $doc, int $port, string $router) {
    $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $doc, $router], [0 => ['pipe', 'r'], 1 => ['file', $doc . '/server.log', 'a'], 2 => ['file', $doc . '/server.log', 'a']], $pipes);
    fclose($pipes[0]);
    $end = microtime(true) + 8;
    while (microtime(true) < $end) { $c = @fsockopen('127.0.0.1', $port, $a, $b, 0.2); if ($c) { fclose($c); return $p; } usleep(50000); }
    proc_terminate($p);
    return null;
}
function fl_log_lines(string $dir): array {
    $f = $dir . '/requests.log';
    return is_file($f) ? array_values(array_filter(explode("\n", (string)file_get_contents($f)))) : [];
}

/** kind: real | old (no login-address route) | slow (check ok, commit hangs) | offline | collide (real, with a page at the slug) */
function fl_blog(string $root, string $dir, array $spec, string $slug): array {
    fl_rm($dir);
    mkdir($dir . '/core', 0777, true);
    $key = bin2hex(random_bytes(32));
    $log = str_replace('\\', '/', $dir . '/requests.log');
    $kind = $spec['kind'];
    if (in_array($kind, ['real', 'collide'], true)) {
        foreach (glob($root . '/core/*.php') as $f) { if (basename($f) !== 'db.php') copy($f, $dir . '/core/' . basename($f)); }
        copy($root . '/api.php', $dir . '/api.php');
        $db = str_replace('\\', '/', $dir . '/blog.sqlite');
        file_put_contents($dir . '/core/db.php', "<?php\n\$pdo = new PDO('sqlite:{$db}');\n\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n@\$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));\n");
        $pdo = new PDO("sqlite:{$db}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
            CREATE TABLE snap_users (id INTEGER PRIMARY KEY, username TEXT, user_role TEXT, password_hash TEXT, email TEXT);
            CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, role TEXT, site_url TEXT, site_name TEXT, api_key_local TEXT, api_key_remote TEXT, api_key_backup TEXT, status TEXT, connected_at TEXT, last_seen_at TEXT);");
        $pdo->prepare("INSERT INTO snap_settings VALUES ('multisite_role','spoke'),('site_name',?),('admin_email','')")->execute([$spec['name']]);
        $pdo->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status) VALUES (1,'hub','http://127.0.0.1/','Test hub',?,'','','active')")->execute([$key]);
        if ($kind === 'collide') {
            $pdo->exec("CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, slug TEXT)");
            $pdo->prepare("INSERT INTO snap_pages (slug) VALUES (?)")->execute([$slug]);
        }
        $router = "<?php\nfile_put_contents('{$log}', (\$_GET['route'] ?? '') . \"\\n\", FILE_APPEND);\nchdir(__DIR__);\nrequire __DIR__ . '/api.php';\n";
    } elseif ($kind === 'old') {
        $router = "<?php\nfile_put_contents('{$log}', (\$_GET['route'] ?? '') . \"\\n\", FILE_APPEND);\nheader('Content-Type: application/json'); http_response_code(404); echo json_encode(['ok' => false, 'error' => 'Unknown multisite endpoint']);\n";
    } elseif ($kind === 'slow') {
        $router = "<?php\n\$r = \$_GET['route'] ?? '';\nfile_put_contents('{$log}', \$r . \"\\n\", FILE_APPEND);\nheader('Content-Type: application/json');\nif (str_ends_with(\$r, '/commit')) { sleep(12); }\necho json_encode(['ok' => true]);\n";
    } else {
        $router = '';
    }
    $port = fl_port();
    $proc = null;
    if ($router !== '') {
        file_put_contents($dir . '/router.php', $router);
        $proc = fl_serve($dir, $port, $dir . '/router.php');
    }
    return ['url' => "http://127.0.0.1:{$port}", 'name' => $spec['name'], 'key' => $key, 'dir' => $dir, 'kind' => $kind, 'proc' => $proc];
}
function fl_blog_slug(array $b): string {
    if (!in_array($b['kind'], ['real', 'collide'], true)) return '';
    $pdo = new PDO('sqlite:' . str_replace('\\', '/', $b['dir'] . '/blog.sqlite'));
    return (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='login_slug'")->fetchColumn();
}

function fl_hub(string $root, string $dir, array $blogs, bool $failHubSave): void {
    fl_rm($dir);
    mkdir($dir . '/core', 0777, true);
    $db = str_replace('\\', '/', $dir . '/hub.sqlite');
    $pdo = new PDO("sqlite:{$db}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
        INSERT INTO snap_settings VALUES ('multisite_role','hub'),('site_url','http://127.0.0.1/'),('site_name','Test hub');
        CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, site_url TEXT, site_name TEXT, api_key_local TEXT, role TEXT, status TEXT);");
    if ($failHubSave) {
        // The hub's own save fails: no blog may be told to commit.
        $pdo->exec("CREATE TRIGGER no_login_save BEFORE INSERT ON snap_settings WHEN NEW.setting_key = 'login_slug' BEGIN SELECT RAISE(ABORT, 'fixture: hub save refused'); END;");
    }
    foreach ($blogs as $i => $b) {
        $pdo->prepare("INSERT INTO snap_multisite_nodes VALUES (?,?,?,?, 'spoke', 'active')")->execute([$i + 1, $b['url'], $b['name'], $b['key']]);
    }
    file_put_contents($dir . '/core/auth-smack.php', "<?php\nfunction smack_require_admin(): void {}\ndefine('SNAPSMACK_VERSION_SHORT','fixture');\ndefine('BASE_URL','http://127.0.0.1/');\n\$pdo = new PDO('sqlite:{$db}', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);\n");
    file_put_contents($dir . '/core/reauth.php', "<?php\nfunction reauth_site_name(): string { return 'fixture hub'; }\nfunction reauth_verify(PDO \$p, string \$a, string \$b): array { return ['ok' => true, 'error' => '']; }\n");
    foreach (['admin-header.php', 'admin-footer.php', 'sidebar.php', 'ai-provider.php'] as $f) file_put_contents($dir . '/core/' . $f, '');
    copy($root . '/core/login-address.php', $dir . '/core/login-address.php');
    copy($root . '/core/fleet-login-pending.php', $dir . '/core/fleet-login-pending.php');
    copy($root . '/smack-fleet-settings.php', $dir . '/smack-fleet-settings.php');
    file_put_contents($dir . '/request.php', "<?php\n\$r = json_decode(stream_get_contents(STDIN), true);\n\$_SERVER['REQUEST_METHOD'] = 'POST';\n\$_POST = \$r['post'];\n\$_SESSION = \$r['session'];\nob_start();\nrequire __DIR__ . '/smack-fleet-settings.php';\necho json_encode(['html' => ob_get_clean(), 'session' => \$_SESSION]);\n");
}
function fl_post(string $dir, array $post, array $session): array {
    $p = proc_open([PHP_BINARY, 'request.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $dir);
    fwrite($pipes[0], json_encode(['post' => $post, 'session' => $session]));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    proc_close($p);
    $j = json_decode($out, true);
    if (!is_array($j)) { echo "    [hub output] " . substr($err . $out, 0, 600) . "\n"; return ['html' => '', 'session' => $session]; }
    return $j;
}
function fl_text(string $html): string {
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
}
function fl_hub_slug(string $dir): string {
    $pdo = new PDO('sqlite:' . str_replace('\\', '/', $dir . '/hub.sqlite'));
    return (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='login_slug'")->fetchColumn();
}

/**
 * One owner run: tick $tick (1-based blog numbers), Preview, then Confirm.
 * $tamper changes the ticks between Preview and Confirm.
 */
function fl_run(string $root, string $work, string $name, array $specs, array $tick, string $slug, bool $failHubSave = false, ?array $tamper = null): array {
    $dir = $work . '/' . $name;
    $blogs = [];
    foreach ($specs as $i => $spec) $blogs[] = fl_blog($root, $dir . '/blog' . ($i + 1), $spec, $slug);
    fl_hub($root, $dir . '/hub', $blogs, $failHubSave);
    $ids = array_map('strval', $tick);
    $session = ['csrf_token' => 'fixture-csrf'];
    $form = ['csrf' => 'fixture-csrf', 'fleet_login_slug' => $slug, 'fleet_login_interval' => '1', 'fleet_spoke_ids' => $ids];
    $preview = fl_post($dir . '/hub', $form + ['step' => 'preview_login'], $session);
    $nonce = preg_match('/name="fleet_nonce" value="([^"]+)"/', $preview['html'], $m) ? $m[1] : '';
    $confirm = ['html' => '', 'session' => $preview['session']];
    if ($nonce !== '') {
        $confirmForm = $form;
        if ($tamper !== null) $confirmForm['fleet_spoke_ids'] = array_map('strval', $tamper);
        $confirm = fl_post($dir . '/hub', $confirmForm + ['step' => 'confirm_login', 'fleet_nonce' => $nonce, 'reauth_password' => 'x', 'reauth_totp' => '000000'], $preview['session']);
    }
    foreach ($blogs as $b) if ($b['proc']) proc_terminate($b['proc']);
    return [
        'preview' => fl_text($preview['html']), 'nonce' => $nonce, 'confirm' => fl_text($confirm['html']),
        'hub_slug' => fl_hub_slug($dir . '/hub'), 'blogs' => $blogs,
        'slugs' => array_map('fl_blog_slug', $blogs), 'requests' => array_map(static fn($b) => fl_log_lines($b['dir']), $blogs),
    ];
}

$slug = 'k7m2p9x4q8w3z5n1b6v2c4d8';
$real = static fn(string $n) => ['kind' => 'real', 'name' => $n];
// One result line names the blog, prints its address beside it, then the outcome.
$says = static fn(array $r, int $i, string $text): bool =>
    str_contains($r['confirm'], $r['blogs'][$i]['name'] . ' ' . $r['blogs'][$i]['url'] . ' — ' . $text);
try {
    // 1. Two eligible blogs, both ticked: hub and both blogs change.
    $r = fl_run($root, $work, 't1', [$real('Blog one'), $real('Blog two')], [1, 2], $slug);
    $check('two eligible blogs: the hub and both blogs store the new address',
        $r['hub_slug'] === $slug && $r['slugs'] === [$slug, $slug] && $says($r, 0, 'Updated') && $says($r, 1, 'Updated'));
    $check('the preview says the hub changes too', str_contains($r['preview'], 'This hub changes too'));
    $check('the result lines do not print the new address', !str_contains($r['confirm'], '— Updated ' . $slug));

    // 2. Selected only: blog two is not ticked, gets no request and keeps no new address.
    $r = fl_run($root, $work, 't2', [$real('Blog one'), $real('Blog two')], [1], $slug);
    $check('selected only: the ticked blog changes, the unticked blog does not',
        $r['hub_slug'] === $slug && $r['slugs'][0] === $slug && $r['slugs'][1] === '');
    $check('selected only: the unticked blog received no request at all', $r['requests'][1] === []);
    $check('selected only: the preview names the unticked blog as not sent', str_contains($r['preview'], 'Not ticked, so not sent'));

    // 3. Zero selection: explicit no-change, no preview, no requests, nothing stored.
    $r = fl_run($root, $work, 't3', [$real('Blog one'), $real('Blog two')], [], $slug);
    $check('zero selection: no preview is offered and the page says nothing changed',
        $r['nonce'] === '' && str_contains($r['preview'], 'No blogs are ticked, so nothing was changed'));
    $check('zero selection: no blog received a request and nothing was stored',
        $r['requests'] === [[], []] && $r['hub_slug'] === '' && $r['slugs'] === ['', '']);

    // 4. Offline: the others still change; the offline blog is named.
    $r = fl_run($root, $work, 't4', [$real('Blog one'), ['kind' => 'offline', 'name' => 'Offline blog']], [1, 2], $slug);
    $check('offline: the other blog and the hub change, the offline blog is named',
        $r['hub_slug'] === $slug && $r['slugs'][0] === $slug && $says($r, 1, 'Offline — still using the old address'));

    // 5. Unsupported (older blog, 404): reported as unsupported endpoint; the others still change.
    $r = fl_run($root, $work, 't5', [$real('Blog one'), ['kind' => 'old', 'name' => 'Old blog']], [1, 2], $slug);
    $check('unsupported: the old blog is named and reported as an unsupported endpoint',
        $says($r, 1, 'Not sent — unsupported endpoint'));
    $check('unsupported: the advice is to update the blog for a future rotation, with no promise of a resend',
        str_contains($r['confirm'], 'Update the blog before including it in a future rotation.') && !str_contains($r['confirm'], 'send again'));
    $check('unsupported: one old blog no longer stops the others (hub and blog one change)',
        $r['hub_slug'] === $slug && $r['slugs'][0] === $slug);
    $check('unsupported: the old blog was asked to check only, never to commit',
        $r['requests'][1] === ['multisite/login-address/check']);

    // 6. Collision: a blog with a page at the address refuses with its reason; the other still changes.
    $r = fl_run($root, $work, 't6', [$real('Blog one'), ['kind' => 'collide', 'name' => 'Blog two']], [1, 2], $slug);
    $check('collision: the refusing blog is named with its reason, the other blog and the hub change',
        $says($r, 1, 'Not sent — refused: A page, post or photograph already uses that address') && $says($r, 0, 'Updated')
        && $r['hub_slug'] === $slug && $r['slugs'] === [$slug, '']);

    // 6b. Every ticked blog refuses: nothing changes, not even the hub.
    $r = fl_run($root, $work, 't6b', [['kind' => 'old', 'name' => 'Old blog']], [1], $slug);
    $check('every ticked blog refuses: nothing changes, not even the hub',
        $r['hub_slug'] === '' && str_contains($r['confirm'], 'Nothing was changed, on the hub or on any blog')
        && $says($r, 0, 'Not sent — unsupported endpoint'));

    // 7. Rollback: the hub's own save fails, so no blog is told to commit.
    $r = fl_run($root, $work, 't7', [$real('Blog one'), $real('Blog two')], [1, 2], $slug, true);
    $check('rollback: the hub save fails, the page says no blog rotation was sent',
        str_contains($r['confirm'], 'Could not save the hub login address. No blog rotation was sent.'));
    $check('rollback: no blog received a commit and no blog stored the address',
        !in_array('multisite/login-address/commit', array_merge(...$r['requests']), true) && $r['slugs'] === ['', '']);
    $check('rollback: every ticked blog still gets its own named line',
        $says($r, 0, 'Not sent — the hub could not save its own new address') && $says($r, 1, 'Not sent — the hub could not save its own new address'));

    // 7b. Mixed rollback: one blog refused at the check, then the hub save fails.
    $r = fl_run($root, $work, 't7b', [$real('Blog one'), ['kind' => 'old', 'name' => 'Old blog']], [1, 2], $slug, true);
    $check('mixed rollback: the check refusal is kept and the passing blog is reported as not sent',
        str_contains($r['confirm'], 'Could not save the hub login address. No blog rotation was sent.')
        && $says($r, 1, 'Not sent — unsupported endpoint') && $says($r, 0, 'Not sent — the hub could not save its own new address')
        && $r['hub_slug'] === '' && $r['slugs'] === ['', '']);

    // 8. Commit timeout: the blog passed the check but never confirmed.
    $r = fl_run($root, $work, 't8', [$real('Blog one'), ['kind' => 'slow', 'name' => 'Slow blog']], [1, 2], $slug);
    $check('commit timeout: reported as could not confirm, kept apart from a refusal',
        $says($r, 1, 'Could not confirm') && !$says($r, 1, 'Not sent'));
    $check('commit timeout: the other blog and the hub still change',
        $r['hub_slug'] === $slug && $r['slugs'][0] === $slug);

    // 9. Tampered or stale preview: ticks changed after Preview, so Confirm refuses and nothing is sent.
    $r = fl_run($root, $work, 't9', [$real('Blog one'), $real('Blog two')], [1], $slug, false, [1, 2]);
    $check('tampered preview: Confirm with different ticks refuses and asks for a fresh preview',
        str_contains($r['confirm'], 'The preview expired or the blogs changed. Preview the rotation again.'));
    $check('tampered preview: no blog received a commit and nothing was stored',
        !in_array('multisite/login-address/commit', array_merge(...$r['requests']), true)
        && $r['hub_slug'] === '' && $r['slugs'] === ['', '']);
} finally {
    fl_rm($work);
}

echo "\nfleet-login-choose-blogs-regression: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
// ===== SNAPSMACK EOF =====
