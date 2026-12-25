<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.
//
// SS-2070 F3: the hub can send its CURRENT fleet login address again to a
// blog that missed the current rotation. Sean said yes to this on 2026-12-19
// (PM, room 19044). It must be bound to the rotation the blog missed, active
// blogs only, only the hub's own address (never a value from the form),
// password + 2FA, and "Already has it" only from a fresh read of the blog's
// own address. Nothing changes on the hub.
//
// The hub is the real smack-fleet-settings.php in its own PHP process with
// sign-in and the password/2FA check stubbed. "Real" blogs run the real
// api.php and core on local ports with their own sqlite databases and log
// every request they receive. Nothing here reaches a live site.

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/snap-fleet-resend-' . bin2hex(random_bytes(6));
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
        $router = "<?php\nfile_put_contents('{$log}', (\$_GET['route'] ?? '') . \"\\n\", FILE_APPEND);\nif (is_file(__DIR__ . '/hook.php')) { require __DIR__ . '/hook.php'; }\nchdir(__DIR__);\nrequire __DIR__ . '/api.php';\n";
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
    fl_hub_page($root, $dir, $db);
}
/** The real Fleet Settings page in $dir, signed in, with the password/2FA check stubbed, on the hub database $db. */
function fl_hub_page(string $root, string $dir, string $db): void {
    @mkdir($dir . '/core', 0777, true);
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

function rs_slug_ok(string $hub, string $slug): bool { return fl_hub_slug($hub) === $slug; }

/** Rotate with $tick, leaving the blogs running. Returns [hubDir, blogs]. */
function rs_rotate(string $root, string $work, string $name, array $specs, array $tick, string $slug): array {
    $dir = $work . '/' . $name;
    $blogs = [];
    foreach ($specs as $i => $spec) $blogs[] = fl_blog($root, $dir . '/blog' . ($i + 1), $spec, $slug);
    fl_hub($root, $dir . '/hub', $blogs, false);
    $session = ['csrf_token' => 'fixture-csrf'];
    $form = ['csrf' => 'fixture-csrf', 'fleet_login_slug' => $slug, 'fleet_login_interval' => '1', 'fleet_spoke_ids' => array_map('strval', $tick)];
    $preview = fl_post($dir . '/hub', $form + ['step' => 'preview_login'], $session);
    $nonce = preg_match('/name="fleet_nonce" value="([^"]+)"/', $preview['html'], $m) ? $m[1] : '';
    fl_post($dir . '/hub', $form + ['step' => 'confirm_login', 'fleet_nonce' => $nonce, 'reauth_password' => 'x', 'reauth_totp' => '000000'], $preview['session']);
    return [$dir . '/hub', $blogs];
}
function rs_stop(array $blogs): void { foreach ($blogs as $b) if ($b['proc']) proc_terminate($b['proc']); }
function rs_db(string $hub): PDO { return new PDO('sqlite:' . str_replace('\\', '/', $hub . '/hub.sqlite'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
function rs_setting(string $hub, string $key): string {
    $q = rs_db($hub)->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = ?");
    $q->execute([$key]);
    return (string)$q->fetchColumn();
}
function rs_pending(string $hub): array { $p = json_decode(rs_setting($hub, 'fleet_login_pending_spokes'), true); return is_array($p) ? $p : []; }
function rs_pending_ids(string $hub): array { $ids = array_map(static fn($e) => (int)$e['id'], rs_pending($hub)); sort($ids); return $ids; }
function rs_set_pending(string $hub, array $pending): void {
    rs_db($hub)->prepare("INSERT OR REPLACE INTO snap_settings VALUES ('fleet_login_pending_spokes', ?)")->execute([json_encode($pending)]);
}
function rs_blog_setting(array $b, string $key): string {
    $q = (new PDO('sqlite:' . str_replace('\\', '/', $b['dir'] . '/blog.sqlite')))->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = ?");
    $q->execute([$key]);
    return (string)$q->fetchColumn();
}
/** Requests a blog received after $before lines were already logged. */
function rs_new(array $b, int $before): array { return array_slice(fl_log_lines($b['dir']), $before); }
/** Preview the resend with $tick, then Confirm (with $tamper ticks if given). */
function rs_resend(string $hub, array $tick, ?array $tamper = null, array $extra = []): array {
    $session = ['csrf_token' => 'fixture-csrf'];
    $form = ['csrf' => 'fixture-csrf', 'fleet_resend_ids' => array_map('strval', $tick)] + $extra;
    $preview = fl_post($hub, $form + ['step' => 'preview_resend'], $session);
    $nonce = preg_match('/name="fleet_resend_nonce" value="([^"]+)"/', $preview['html'], $m) ? $m[1] : '';
    $confirm = ['html' => ''];
    if ($nonce !== '') {
        $confirmForm = $form;
        if ($tamper !== null) $confirmForm['fleet_resend_ids'] = array_map('strval', $tamper);
        $confirm = fl_post($hub, $confirmForm + ['step' => 'confirm_resend', 'fleet_resend_nonce' => $nonce, 'reauth_password' => 'x', 'reauth_totp' => '000000'], $preview['session']);
    }
    return ['preview' => fl_text($preview['html']), 'nonce' => $nonce, 'confirm' => fl_text($confirm['html'])];
}
/**
 * Once, when $blog receives $route, run $php with $h = the hub's database.
 * This is how a second writer is made to act in the middle of a request.
 */
function rs_hook(array $blog, string $hub, string $route, string $php): void {
    $db = str_replace('\\', '/', $hub . '/hub.sqlite');
    file_put_contents($blog['dir'] . '/hook.php', "<?php\nif ((\$_GET['route'] ?? '') === " . var_export($route, true)
        . " && !is_file(__DIR__ . '/hook.done')) {\n    touch(__DIR__ . '/hook.done');\n    \$h = new PDO('sqlite:{$db}');\n    {$php}\n}\n");
}
/** PHP for a hook: the hub finishes a NEWER rotation and writes its own pending list. */
function rs_newer_rotation(string $newSlug, array $newList): string {
    return "\$h->exec(\"UPDATE snap_settings SET setting_val = '2000000000' WHERE setting_key = 'fleet_login_set_at'\"); "
        . "\$h->prepare(\"UPDATE snap_settings SET setting_val = ? WHERE setting_key = 'login_slug'\")->execute([" . var_export($newSlug, true) . "]); "
        . "\$h->prepare(\"INSERT OR REPLACE INTO snap_settings (setting_key, setting_val) VALUES ('fleet_login_pending_spokes', ?)\")->execute([" . var_export(json_encode($newList), true) . "]);";
}
function rs_page(string $hub): string { return fl_post($hub, ['csrf' => 'fixture-csrf'], ['csrf_token' => 'fixture-csrf'])['html']; }

$slug = 'r4t8y2u6i0o3p7a1s5d9f2g6';
$real = static fn(string $n) => ['kind' => 'real', 'name' => $n];
$says = static fn(string $text, array $b, string $outcome): bool => str_contains($text, $b['name'] . ' ' . $b['url'] . ' — ' . $outcome);
$heading = 'Send the current address to blogs that missed it';
$all = [];
try {
    // HUB 1: three real blogs; the rotation ticks blog one only.
    [$hub, $b] = rs_rotate($root, $work, 'h1', [$real('Blog one'), $real('Blog two'), $real('Blog three')], [1], $slug);
    $all = array_merge($all, $b);
    $rotation = rs_setting($hub, 'fleet_login_set_at');
    $stamps = [];
    foreach (rs_pending($hub) as $e) $stamps[(int)$e['id']] = [(string)($e['rotation'] ?? ''), (string)($e['address'] ?? ''), (string)($e['site_url'] ?? '')];
    ksort($stamps);
    $stamps = array_values($stamps);
    $check('a rotation stamps every pending blog with the rotation it missed, the address identity and its own address',
        rs_slug_ok($hub, $slug) && rs_pending_ids($hub) === [2, 3] && $rotation !== ''
        && $stamps === [[$rotation, hash('sha256', $slug), $b[1]['url']], [$rotation, hash('sha256', $slug), $b[2]['url']]]
        && !str_contains(rs_setting($hub, 'fleet_login_pending_spokes'), $slug));
    $page = rs_page($hub);
    $check('the page offers the resend for the blogs that missed it, and only those',
        str_contains($page, $heading) && str_contains($page, 'Send the current login address to Blog two')
        && str_contains($page, 'Send the current login address to Blog three') && !str_contains($page, 'Send the current login address to Blog one'));

    // Tampered ticks between Preview and Confirm.
    $n = array_map(static fn($x) => count(fl_log_lines($x['dir'])), $b);
    $r = rs_resend($hub, [2], [2, 3]);
    $check('the preview says plainly that the existing private address is sent again and the hub does not change',
        str_contains($r['preview'], "This sends the hub's existing private login address again") && str_contains($r['preview'], 'Nothing changes on the hub'));
    $check('changed ticks at Confirm refuse, and no blog receives anything',
        str_contains($r['confirm'], 'The preview expired or the blogs changed. Preview the resend again.')
        && rs_new($b[1], $n[1]) === [] && rs_new($b[2], $n[2]) === []);

    // Password or 2FA refused.
    file_put_contents($hub . '/core/reauth.php', "<?php\nfunction reauth_site_name(): string { return 'fixture hub'; }\nfunction reauth_verify(PDO \$p, string \$a, string \$b): array { return ['ok' => false, 'error' => 'fixture: wrong code']; }\n");
    $r = rs_resend($hub, [2, 3]);
    $check('a refused password or 2FA code sends nothing and changes nothing',
        str_contains($r['confirm'], 'Resend blocked — fixture: wrong code') && rs_new($b[1], $n[1]) === [] && rs_new($b[2], $n[2]) === []
        && rs_blog_setting($b[1], 'login_slug') === '' && rs_pending_ids($hub) === [2, 3]);
    file_put_contents($hub . '/core/reauth.php', "<?php\nfunction reauth_site_name(): string { return 'fixture hub'; }\nfunction reauth_verify(PDO \$p, string \$a, string \$b): array { return ['ok' => true, 'error' => '']; }\n");

    // Zero ticks.
    $r = rs_resend($hub, []);
    $check('no ticks: no preview and nothing sent',
        $r['nonce'] === '' && str_contains($r['preview'], 'No blogs are ticked, so nothing was sent') && rs_new($b[1], $n[1]) === [] && rs_new($b[2], $n[2]) === []);

    // The real resend to blog two only, with a different address planted in the form.
    $hubDue = rs_setting($hub, 'fleet_login_due_at');
    $r = rs_resend($hub, [2], null, ['fleet_login_slug' => 'plantedaddressfromtheform99']);
    $check('the ticked blog takes the hub\'s current address (the one in the form is ignored)',
        $says($r['confirm'], $b[1], 'Updated') && rs_blog_setting($b[1], 'login_slug') === $slug);
    $check('the ticked blog was read first, then checked, then told to commit',
        rs_new($b[1], $n[1]) === ['multisite/login-address', 'multisite/login-address/check', 'multisite/login-address/commit']);
    $check('blogs not ticked receive nothing (blog one and blog three)',
        rs_new($b[0], $n[0]) === [] && rs_new($b[2], $n[2]) === []);
    $check('nothing changes on the hub: same address, same rotation, same due date',
        rs_slug_ok($hub, $slug) && rs_setting($hub, 'fleet_login_set_at') === $rotation && rs_setting($hub, 'fleet_login_due_at') === $hubDue);
    $check('the updated blog leaves the pending list; the unticked one stays',
        rs_pending_ids($hub) === [3]);
    $check('the late blog\'s due date is counted from its own commit, never before the hub\'s',
        (int)rs_blog_setting($b[1], 'fleet_login_due_at') >= (int)$hubDue);
    $check('the result lines do not print the address', !str_contains($r['confirm'], $slug));

    // "Already has it": blog one holds the address; list it as pending by hand.
    rs_set_pending($hub, array_merge(rs_pending($hub), [['id' => 1, 'site_url' => $b[0]['url'], 'site_name' => 'Blog one', 'reason' => 'commit_failed', 'rotation' => $rotation, 'address' => hash('sha256', $slug)]]));
    $n0 = count(fl_log_lines($b[0]['dir']));
    $r = rs_resend($hub, [1]);
    $check('"Already has it" comes from a fresh read of the blog\'s address; nothing else is sent',
        $says($r['confirm'], $b[0], 'Already has it') && rs_new($b[0], $n0) === ['multisite/login-address']);
    $check('a blog that already has it leaves the pending list', rs_pending_ids($hub) === [3]);
    rs_stop($b);

    // HUB 2: a blog too old to have the feature, so its address cannot be read.
    [$hub, $b] = rs_rotate($root, $work, 'h2', [$real('Blog one'), ['kind' => 'old', 'name' => 'Old blog']], [1, 2], $slug);
    $all = array_merge($all, $b);
    $n1 = count(fl_log_lines($b[1]['dir']));
    $r = rs_resend($hub, [2]);
    $check('a blog whose address cannot be read is reported Refused, never "Already has it"',
        $says($r['confirm'], $b[1], 'Refused — could not read the blog\'s current address (HTTP 404)') && !str_contains($r['confirm'], 'Already has it'));
    $check('after a failed read nothing more is sent and the blog stays pending',
        rs_new($b[1], $n1) === ['multisite/login-address'] && rs_pending_ids($hub) === [2]);

    // Stale or unstamped entries are never offered.
    $entry = rs_pending($hub)[0];
    rs_set_pending($hub, [array_replace($entry, ['rotation' => '12345'])]);
    $n1 = count(fl_log_lines($b[1]['dir']));
    $r = rs_resend($hub, [2]);
    $check('a blog that missed an OLDER rotation is not offered and gets nothing',
        !str_contains(rs_page($hub), $heading) && str_contains($r['preview'], 'No blog is waiting for the current address') && rs_new($b[1], $n1) === []);
    rs_set_pending($hub, [array_replace($entry, ['site_url' => 'http://moved.example.test'])]);
    $r = rs_resend($hub, [2]);
    $check('an entry recorded for a different blog address is not offered and gets nothing',
        !str_contains(rs_page($hub), $heading) && str_contains($r['preview'], 'No blog is waiting for the current address') && rs_new($b[1], $n1) === []);
    unset($entry['rotation'], $entry['address']);
    rs_set_pending($hub, [$entry]);
    $r = rs_resend($hub, [2]);
    $check('an entry written before rotations were stamped is not offered and gets nothing',
        !str_contains(rs_page($hub), $heading) && str_contains($r['preview'], 'No blog is waiting for the current address') && rs_new($b[1], $n1) === []);
    rs_stop($b);

    // HUB 3: a blog with a page at the address refuses at the check.
    [$hub, $b] = rs_rotate($root, $work, 'h3', [$real('Blog one'), ['kind' => 'collide', 'name' => 'Blog two']], [1, 2], $slug);
    $all = array_merge($all, $b);
    $n1 = count(fl_log_lines($b[1]['dir']));
    $r = rs_resend($hub, [2]);
    $check('a blog that refuses at the check is named with its reason and never told to commit',
        $says($r['confirm'], $b[1], 'Refused: A page, post or photograph already uses that address')
        && rs_new($b[1], $n1) === ['multisite/login-address', 'multisite/login-address/check'] && rs_pending_ids($hub) === [2]);

    // An inactive blog is never offered.
    rs_db($hub)->exec("UPDATE snap_multisite_nodes SET status = 'inactive' WHERE id = 2");
    $n1 = count(fl_log_lines($b[1]['dir']));
    $r = rs_resend($hub, [2]);
    $check('an inactive blog is not offered and gets nothing',
        !str_contains(rs_page($hub), $heading) && str_contains($r['preview'], 'No blog is waiting for the current address') && rs_new($b[1], $n1) === []);
    rs_stop($b);

    // HUB 4: a NEWER rotation finishes while this rotation waits on a blog.
    $dir4 = $work . '/h4';
    $newer = [['id' => 9, 'site_url' => 'http://newer.example.test', 'site_name' => 'Newer', 'reason' => 'offline', 'rotation' => '2000000000', 'address' => hash('sha256', 'newerrotationaddress0001')]];
    $b = [fl_blog($root, $dir4 . '/blog1', $real('Blog one'), $slug), fl_blog($root, $dir4 . '/blog2', $real('Blog two'), $slug)];
    $all = array_merge($all, $b);
    fl_hub($root, $dir4 . '/hub', $b, false);
    rs_hook($b[0], $dir4 . '/hub', 'multisite/login-address/commit', rs_newer_rotation('newerrotationaddress0001', $newer));
    $session = ['csrf_token' => 'fixture-csrf'];
    $form = ['csrf' => 'fixture-csrf', 'fleet_login_slug' => $slug, 'fleet_login_interval' => '1', 'fleet_spoke_ids' => ['1']];
    $p = fl_post($dir4 . '/hub', $form + ['step' => 'preview_login'], $session);
    $nonce = preg_match('/name="fleet_nonce" value="([^"]+)"/', $p['html'], $m) ? $m[1] : '';
    $c = fl_text(fl_post($dir4 . '/hub', $form + ['step' => 'confirm_login', 'fleet_nonce' => $nonce, 'reauth_password' => 'x', 'reauth_totp' => '000000'], $p['session'])['html']);
    $check('a rotation that is overtaken mid-request keeps the newer rotation\'s pending list',
        rs_pending($dir4 . '/hub') === $newer && str_contains($c, 'A newer rotation finished while this one ran, so its pending-blog list was kept'));
    rs_stop($b);

    // HUB 5: the hub's rotation changes while a resend is running.
    // Names sort in blog order, so the hub reaches blog 2 before blog 3.
    [$hub, $b] = rs_rotate($root, $work, 'h5', [$real('Blog 1'), $real('Blog 2'), $real('Blog 3')], [1], $slug);
    $all = array_merge($all, $b);
    $newer = [['id' => 9, 'site_url' => 'http://newer.example.test', 'site_name' => 'Newer', 'reason' => 'offline', 'rotation' => '2000000000', 'address' => hash('sha256', 'newerrotationaddress0001')]];
    rs_hook($b[1], $hub, 'multisite/login-address', rs_newer_rotation('newerrotationaddress0001', $newer));
    $n = array_map(static fn($x) => count(fl_log_lines($x['dir'])), $b);
    $r = rs_resend($hub, [2, 3]);
    $check('rotation changed mid-resend: nothing more is sent to any blog after the change',
        rs_new($b[1], $n[1]) === ['multisite/login-address'] && rs_new($b[2], $n[2]) === []
        && rs_blog_setting($b[1], 'login_slug') === '' && rs_blog_setting($b[2], 'login_slug') === '');
    $check('rotation changed mid-resend: each blog says why, and the newer list stands untouched',
        $says($r['confirm'], $b[1], "Not sent — the hub's login address changed while this ran") && $says($r['confirm'], $b[2], "Not sent — the hub's login address changed while this ran")
        && rs_pending($hub) === $newer);
    rs_stop($b);

    // HUB 6: two resolvers update the same list; neither undoes the other.
    [$hub, $b] = rs_rotate($root, $work, 'h6', [$real('Blog one'), $real('Blog two'), $real('Blog three')], [1], $slug);
    $all = array_merge($all, $b);
    // While blog two commits, another resend resolves blog three.
    rs_hook($b[1], $hub, 'multisite/login-address/commit',
        "\$l = json_decode((string)\$h->query(\"SELECT setting_val FROM snap_settings WHERE setting_key = 'fleet_login_pending_spokes'\")->fetchColumn(), true); "
        . "\$l = array_values(array_filter(\$l, static fn(\$e) => (int)\$e['id'] !== 3)); "
        . "\$h->prepare(\"UPDATE snap_settings SET setting_val = ? WHERE setting_key = 'fleet_login_pending_spokes'\")->execute([json_encode(\$l)]);");
    $n2 = count(fl_log_lines($b[2]['dir']));
    $r = rs_resend($hub, [2]);
    $check('two resolvers: blog two is removed AND the other resolver\'s removal of blog three is kept',
        $says($r['confirm'], $b[1], 'Updated') && rs_pending_ids($hub) === [] && rs_new($b[2], $n2) === []);
    rs_stop($b);

    // HUB 7: the approved blog is disconnected, or its key changes, mid-resend.
    [$hub, $b] = rs_rotate($root, $work, 'h7', [$real('Blog 1'), $real('Blog 2'), $real('Blog 3')], [1], $slug);
    $all = array_merge($all, $b);
    rs_hook($b[1], $hub, 'multisite/login-address/check', "\$h->exec(\"UPDATE snap_multisite_nodes SET status = 'inactive' WHERE id = 2\");");
    rs_hook($b[2], $hub, 'multisite/login-address', "\$h->exec(\"UPDATE snap_multisite_nodes SET api_key_local = 'rotated-key' WHERE id = 3\");");
    $n = array_map(static fn($x) => count(fl_log_lines($x['dir'])), $b);
    $r = rs_resend($hub, [2, 3]);
    $check('a blog disconnected between check and commit is never told to commit',
        rs_new($b[1], $n[1]) === ['multisite/login-address', 'multisite/login-address/check'] && rs_blog_setting($b[1], 'login_slug') === ''
        && $says($r['confirm'], $b[1], 'Not sent — this blog was disconnected or its connection changed while this ran'));
    $check('a blog whose key changed after the read gets nothing more, and is not sent with the old key',
        rs_new($b[2], $n[2]) === ['multisite/login-address'] && rs_blog_setting($b[2], 'login_slug') === ''
        && $says($r['confirm'], $b[2], 'Not sent — this blog was disconnected or its connection changed while this ran'));
    $check('both stay on the pending list', rs_pending_ids($hub) === [2, 3]);
    rs_stop($b);

    // HUB 8: the owner turns fleet login off on the hub while a resend runs.
    [$hub, $b] = rs_rotate($root, $work, 'h8', [$real('Blog 1'), $real('Blog 2'), $real('Blog 3')], [1], $slug);
    $all = array_merge($all, $b);
    rs_hook($b[1], $hub, 'multisite/login-address/check', "\$h->exec(\"UPDATE snap_settings SET setting_val = '0' WHERE setting_key = 'fleet_login_enabled'\");");
    $n = array_map(static fn($x) => count(fl_log_lines($x['dir'])), $b);
    $r = rs_resend($hub, [2, 3]);
    $check('fleet login turned off mid-resend: no commit goes out, to this blog or the next',
        rs_new($b[1], $n[1]) === ['multisite/login-address', 'multisite/login-address/check'] && rs_new($b[2], $n[2]) === []
        && rs_blog_setting($b[1], 'login_slug') === '' && rs_blog_setting($b[2], 'login_slug') === '');
    $check('fleet login turned off mid-resend: each blog says why',
        $says($r['confirm'], $b[1], 'Not sent — fleet login was turned off on this hub while this ran')
        && $says($r['confirm'], $b[2], 'Not sent — fleet login was turned off on this hub while this ran'));
    rs_stop($b);

    // HUB 9: the ROTATION (not the resend) re-checks each blog's connection too.
    // While blog 1 answers its check, blog 2 is disconnected; while blog 3
    // answers its check, blog 3's key is replaced.
    $dir9 = $work . '/h9';
    $b = [fl_blog($root, $dir9 . '/blog1', $real('Blog 1'), $slug), fl_blog($root, $dir9 . '/blog2', $real('Blog 2'), $slug), fl_blog($root, $dir9 . '/blog3', $real('Blog 3'), $slug)];
    $all = array_merge($all, $b);
    fl_hub($root, $dir9 . '/hub', $b, false);
    rs_hook($b[0], $dir9 . '/hub', 'multisite/login-address/check', "\$h->exec(\"UPDATE snap_multisite_nodes SET status = 'inactive' WHERE id = 2\");");
    rs_hook($b[2], $dir9 . '/hub', 'multisite/login-address/check', "\$h->exec(\"UPDATE snap_multisite_nodes SET api_key_local = 'rotated-key' WHERE id = 3\");");
    $session = ['csrf_token' => 'fixture-csrf'];
    $form = ['csrf' => 'fixture-csrf', 'fleet_login_slug' => $slug, 'fleet_login_interval' => '1', 'fleet_spoke_ids' => ['1', '2', '3']];
    $p = fl_post($dir9 . '/hub', $form + ['step' => 'preview_login'], $session);
    $nonce = preg_match('/name="fleet_nonce" value="([^"]+)"/', $p['html'], $m) ? $m[1] : '';
    $c = fl_text(fl_post($dir9 . '/hub', $form + ['step' => 'confirm_login', 'fleet_nonce' => $nonce, 'reauth_password' => 'x', 'reauth_totp' => '000000'], $p['session'])['html']);
    $check('rotation: a blog disconnected before its check gets no request at all',
        fl_log_lines($b[1]['dir']) === [] && $says($c, $b[1], 'Not sent — this blog was disconnected or its connection changed while this ran'));
    $check('rotation: a blog re-keyed after its check is never told to commit',
        fl_log_lines($b[2]['dir']) === ['multisite/login-address/check'] && rs_blog_setting($b[2], 'login_slug') === ''
        && $says($c, $b[2], 'Not sent — this blog was disconnected or its connection changed while this ran'));
    $check('rotation: the unchanged blog and the hub still change, and both others are pending',
        fl_hub_slug($dir9 . '/hub') === $slug && rs_blog_setting($b[0], 'login_slug') === $slug && rs_pending_ids($dir9 . '/hub') === [2, 3]);
    rs_stop($b);

    // HUB 10 (SS-1905): the KEYS PLEASE rotation (api.php multisite/login-address/rotate,
    // the route OH SNAP KEYS PLEASE calls) must leave the same stamped list as
    // Fleet Settings, so the blogs it missed are offered the resend. The hub's
    // api.php runs the real core with a real password and 2FA code; Fleet
    // Settings then reads the same hub database.
    $dir10 = $work . '/h10';
    $b = [fl_blog($root, $dir10 . '/blog1', $real('Blog one'), $slug), fl_blog($root, $dir10 . '/blog2', $real('Blog two'), $slug), fl_blog($root, $dir10 . '/blog3', $real('Blog three'), $slug)];
    $all = array_merge($all, $b);
    $hub = $dir10 . '/hub';
    $api = $dir10 . '/api';
    fl_rm($hub);
    fl_rm($api);
    mkdir($api . '/core', 0777, true);
    mkdir($api . '/data/sessions', 0777, true);
    $db = str_replace('\\', '/', $hub . '/hub.sqlite');
    @mkdir($hub, 0777, true);
    foreach (glob($root . '/core/*.php') as $f) { if (basename($f) !== 'db.php') copy($f, $api . '/core/' . basename($f)); }
    copy($root . '/api.php', $api . '/api.php');
    file_put_contents($api . '/core/db.php', "<?php\n\$pdo = new PDO('sqlite:{$db}');\n\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n@\$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));\n");
    require_once $root . '/core/totp.php';
    $hp = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $hp->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
        INSERT INTO snap_settings VALUES ('multisite_role','hub'),('site_url','http://127.0.0.1/'),('site_name','Test hub');
        CREATE TABLE snap_users (id INTEGER PRIMARY KEY, username TEXT, user_role TEXT, password_hash TEXT, preferred_skin TEXT, force_password_change INTEGER DEFAULT 0, totp_enabled INTEGER DEFAULT 0, totp_secret TEXT, totp_recovery_json TEXT, email TEXT);
        CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, role TEXT, site_url TEXT, site_name TEXT, api_key_local TEXT, api_key_remote TEXT, api_key_backup TEXT, status TEXT, connected_at TEXT, last_seen_at TEXT);
        CREATE TABLE snap_totp_trusted_devices (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, expires_at TEXT);
        CREATE TABLE snap_totp_attempts (id INTEGER PRIMARY KEY, user_id INTEGER, ip TEXT, attempted_at INTEGER);
        CREATE TABLE snap_rate_limits (ip TEXT, action TEXT, count INTEGER, window_start TEXT);");
    $totpSecret = 'JBSWY3DPEHPK3PXP';
    $hp->prepare("INSERT INTO snap_users (id, username, user_role, password_hash, totp_enabled, totp_secret, email) VALUES (1, 'admin', 'admin', ?, 1, ?, '')")
        ->execute([password_hash('fixture-password-10', PASSWORD_DEFAULT), $totpSecret]);
    // Node 1 is the caller (the hub's own KEYS PLEASE key); blogs are nodes 2, 3 and 4.
    $callKey = bin2hex(random_bytes(16));
    $hp->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status) VALUES (1, 'hub', 'http://127.0.0.1/', 'Caller', ?, '', '', 'active')")->execute([$callKey]);
    foreach ($b as $i => $x) {
        $hp->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status) VALUES (?, 'spoke', ?, ?, ?, '', '', 'active')")->execute([$i + 2, $x['url'], $x['name'], $x['key']]);
    }
    $hp = null;
    fl_hub_page($root, $hub, $db);
    file_put_contents($api . '/router.php', "<?php\nreturn false;\n");
    $apiPort = fl_port();
    $apiProc = fl_serve($api, $apiPort, $api . '/router.php');
    // Blog two is offline for the rotation; blog three passes the check, then refuses the commit once.
    $port2 = (int)substr($b[1]['url'], strrpos($b[1]['url'], ':') + 1);
    proc_terminate($b[1]['proc']);
    for ($end = microtime(true) + 5; microtime(true) < $end; usleep(50000)) {
        $c = @fsockopen('127.0.0.1', $port2, $e1, $e2, 0.2);
        if (!$c) break;
        fclose($c);
    }
    rs_hook($b[2], $hub, 'multisite/login-address/commit', "http_response_code(500); header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => 'fixture: commit refused']); exit;");
    $ch = curl_init("http://127.0.0.1:{$apiPort}/api.php?route=multisite/login-address/rotate");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$callKey}", 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['slug' => $slug, 'interval_months' => 1, 'reauth_password' => 'fixture-password-10', 'reauth_totp' => totp_code($totpSecret)]),
    ]);
    $rotResp = (string)curl_exec($ch);
    $rotCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($apiProc) { proc_terminate($apiProc); proc_close($apiProc); }
    $rot = json_decode($rotResp, true);
    $rotation = rs_setting($hub, 'fleet_login_set_at');
    $byId = [];
    foreach (rs_pending($hub) as $e) $byId[(int)$e['id']] = $e;
    ksort($byId);
    $stamps = array_map(static fn($e) => [(string)($e['reason'] ?? ''), (string)($e['site_url'] ?? ''), (string)($e['rotation'] ?? ''), (string)($e['address'] ?? '')], $byId);
    if ($rotCode !== 200) echo "    [debug KEYS PLEASE rotate] code={$rotCode} resp=" . substr($rotResp, 0, 400) . "\n";
    $check('KEYS PLEASE rotation: the hub and blog one change; the offline blog and the refused commit are pending',
        $rotCode === 200 && !empty($rot['rotated']) && rs_slug_ok($hub, $slug) && rs_blog_setting($b[0], 'login_slug') === $slug
        && rs_blog_setting($b[2], 'login_slug') === '' && array_keys($byId) === [3, 4]);
    $check('KEYS PLEASE rotation: each pending blog is stamped with the hub\'s current rotation, address identity and its own address',
        $rotation !== '' && $stamps === [
            3 => ['offline', $b[1]['url'], $rotation, hash('sha256', $slug)],
            4 => ['commit_failed', $b[2]['url'], $rotation, hash('sha256', $slug)],
        ] && !str_contains(rs_setting($hub, 'fleet_login_pending_spokes'), $slug));
    // The KEYS PLEASE caller's answer keeps its 0.7.1052D shape (4600315ca):
    // the same three fields, and pending entries with only id, site_url,
    // site_name and reason -- no rotation stamp and no address hash.
    $replyEntries = is_array($rot['pending_spokes'] ?? null) ? $rot['pending_spokes'] : [];
    $entryKeys = array_map(static fn($e) => is_array($e) ? array_keys($e) : [], $replyEntries);
    $check('KEYS PLEASE rotation: the answer to the caller has exactly the 0.7.1052D shape',
        is_array($rot) && array_keys($rot) === ['ok', 'rotated', 'fleet_due_at', 'pending_spokes']
        && count($replyEntries) === 2
        && $entryKeys === [['id', 'site_url', 'site_name', 'reason'], ['id', 'site_url', 'site_name', 'reason']]
        && !str_contains($rotResp, hash('sha256', $slug)));
    // Blog two comes back online on the same address.
    $b[1]['proc'] = fl_serve($b[1]['dir'], $port2, $b[1]['dir'] . '/router.php');
    $all[] = $b[1];
    $page = rs_page($hub);
    $check('KEYS PLEASE rotation: Fleet Settings offers the resend to both blogs it missed, and not to blog one',
        str_contains($page, $heading) && str_contains($page, 'Send the current login address to Blog two')
        && str_contains($page, 'Send the current login address to Blog three') && !str_contains($page, 'Send the current login address to Blog one'));
    // The same entries stamped for an older rotation, or not stamped at all, are never offered.
    $stamped = rs_pending($hub);
    $n = array_map(static fn($x) => count(fl_log_lines($x['dir'])), $b);
    rs_set_pending($hub, array_map(static fn($e) => array_replace($e, ['rotation' => '12345']), $stamped));
    $r = rs_resend($hub, [3, 4]);
    $check('KEYS PLEASE rotation: entries stamped for an older rotation are not offered and get nothing',
        !str_contains(rs_page($hub), $heading) && str_contains($r['preview'], 'No blog is waiting for the current address')
        && rs_new($b[1], $n[1]) === [] && rs_new($b[2], $n[2]) === []);
    rs_set_pending($hub, array_map(static function ($e) { unset($e['rotation'], $e['address']); return $e; }, $stamped));
    $r = rs_resend($hub, [3, 4]);
    $check('KEYS PLEASE rotation: unstamped entries are still not offered and get nothing',
        !str_contains(rs_page($hub), $heading) && str_contains($r['preview'], 'No blog is waiting for the current address')
        && rs_new($b[1], $n[1]) === [] && rs_new($b[2], $n[2]) === []);
    rs_set_pending($hub, $stamped);
    $hubDue = rs_setting($hub, 'fleet_login_due_at');
    $r = rs_resend($hub, [3, 4]);
    $check('KEYS PLEASE rotation: the resend (password and 2FA) brings both blogs to the current address',
        $says($r['confirm'], $b[1], 'Updated') && $says($r['confirm'], $b[2], 'Updated')
        && rs_blog_setting($b[1], 'login_slug') === $slug && rs_blog_setting($b[2], 'login_slug') === $slug);
    $check('KEYS PLEASE rotation: the pending list is empty after the resend, and the hub is unchanged',
        rs_pending_ids($hub) === [] && rs_slug_ok($hub, $slug)
        && rs_setting($hub, 'fleet_login_set_at') === $rotation && rs_setting($hub, 'fleet_login_due_at') === $hubDue);
    rs_stop($b);

    // The list write itself: a rotation saved while a writer holds the list
    // must wait until that write is finished (no gap between check and write).
    require_once $root . '/core/fleet-login-pending.php';
    $db = str_replace('\\', '/', $work . '/lock.sqlite');
    $lp = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $lp->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
        INSERT INTO snap_settings VALUES ('login_slug', 'lockfixtureaddress0001'), ('login_slug_chosen_at', '2026-12-19 00:00:00'),
            ('fleet_login_enabled', '1'), ('fleet_login_set_at', '100'), ('fleet_login_pending_spokes', '[]');");
    $other = null;
    $seen = '';
    $result = fleet_settings_update_pending($lp, static function (array $list, array $ls) use ($db, &$other, &$seen): ?array {
        // Another admin saves a newer rotation right now.
        $code = '$p = new PDO("sqlite:' . $db . '"); $p->setAttribute(PDO::ATTR_TIMEOUT, 20); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);'
            . ' $p->beginTransaction(); $p->exec("UPDATE snap_settings SET setting_val = \'200\' WHERE setting_key = \'fleet_login_set_at\'"); $p->commit();';
        $other = proc_open([PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        usleep(1500000);
        $seen = (string)(new PDO('sqlite:' . $db))->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'fleet_login_set_at'")->fetchColumn();
        return $ls['fleet_login_set_at'] === '100' ? [['id' => 1, 'rotation' => '100']] : null;
    });
    $otherExit = is_resource($other) ? proc_close($other) : -1;
    $after = $lp->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $check('while a writer holds the list, a rotation cannot be saved; it waits and lands after',
        $result === true && $seen === '100' && $otherExit === 0 && $after['fleet_login_set_at'] === '200'
        && $after['fleet_login_pending_spokes'] === '[{"id":1,"rotation":"100"}]');

    // Called inside a caller's open transaction: it refuses and leaves the caller's work alone.
    $lp->beginTransaction();
    $lp->exec("INSERT INTO snap_settings VALUES ('caller_marker', 'kept')");
    $before = (string)$lp->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'fleet_login_pending_spokes'")->fetchColumn();
    $result = fleet_settings_update_pending($lp, static fn(array $list, array $ls): array => [['id' => 7]]);
    $stillOpen = $lp->inTransaction();
    if ($stillOpen) $lp->commit();
    $check('inside a caller\'s transaction it refuses, and the caller\'s transaction and work survive',
        $result === false && $stillOpen
        && (string)$lp->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'caller_marker'")->fetchColumn() === 'kept'
        && (string)$lp->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'fleet_login_pending_spokes'")->fetchColumn() === $before);
    $lp = null;

    // The list row cannot be created: that is a failure, never a reported write.
    $db2 = str_replace('\\', '/', $work . '/norow.sqlite');
    $np = new PDO('sqlite:' . $db2, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $np->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
        INSERT INTO snap_settings VALUES ('login_slug', 'lockfixtureaddress0001'), ('login_slug_chosen_at', '2026-12-19 00:00:00'), ('fleet_login_set_at', '100');
        CREATE TRIGGER no_pending_row BEFORE INSERT ON snap_settings WHEN NEW.setting_key = 'fleet_login_pending_spokes' BEGIN SELECT RAISE(IGNORE); END;");
    $result = fleet_settings_update_pending($np, static fn(array $list, array $ls): array => [['id' => 7]]);
    $check('a missing list row is reported as not written',
        $result === false && $np->query("SELECT COUNT(*) FROM snap_settings WHERE setting_key = 'fleet_login_pending_spokes'")->fetchColumn() == 0);
    $np = null;
} finally {
    rs_stop($all);
    fl_rm($work);
}

echo "\nfleet-login-resend-current-regression: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
// ===== SNAPSMACK EOF =====
