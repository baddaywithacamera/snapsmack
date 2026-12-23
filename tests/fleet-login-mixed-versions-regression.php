<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.
//
// SS-2094 review (Codex): a fleet that mixes older and current core. SS-2094
// lowers the fleet login-address minimum to 6 characters; a blog on older
// core still refuses anything under 12 non-hyphen characters. The two ways
// to rotate behave differently on such a fleet, and this test pins both so
// the rollout has an explicit expectation:
//
//   Fleet Settings (web): if at least one selected blog accepts, the hub and
//   the selected blogs that accepted change; the older
//   blog keeps its old address and is listed as refused, by name.
//   KEYS PLEASE (multisite/login-address/rotate): one reachable blog refusing
//   stops the whole rotation before the hub saves; nothing changes anywhere.
//
// This documents behaviour already in the rotation code; it does not change
// it. The web hub is the real smack-fleet-settings.php in its own PHP process
// with only sign-in and the password/2FA check stubbed (the harness of
// fleet-login-choose-blogs-regression.php). The API hub is the real api.php
// and core on a local port with a real password + TOTP step-up (the harness of
// ss-1875-fleet-login-address-regression.php). A current blog is the real
// api.php and core with its own sqlite database. The older blog is a stub that
// answers the check and commit exactly as core before SS-2094 did, and keeps
// its address in a file. Nothing here reaches a live site.

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/snap-fleet-mixed-' . bin2hex(random_bytes(6));
@mkdir($work, 0777, true);
$passed = 0;
$failed = 0;
$check = function (string $label, bool $ok) use (&$passed, &$failed): void {
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . "\n";
    $ok ? $passed++ : $failed++;
};

// The refusal older core gives for a fleet address under 12 non-hyphen
// characters, word for word (core/login-address.php before SS-2094).
const MX_OLD_REFUSAL = 'Fleet login addresses must be at least 12 non-hyphen characters and must not be a common word.';
const MX_OLD_SLUG = 'old-fleet-address-k7m2p9x4';   // every site's address before the rotation
const MX_NEW_SLUG = 'cup-oak-07';                   // 10 characters, 8 non-hyphen: current core accepts, older refuses

function mx_rm(string $d): void {
    if (!is_dir($d)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($d);
}
function mx_port(): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $n = stream_socket_get_name($s, false); fclose($s); return (int)substr($n, strrpos($n, ':') + 1); }
function mx_serve(string $doc, int $port, ?string $router) {
    $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $doc];
    if ($router !== null) $cmd[] = $router;
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $doc . '/server.log', 'a'], 2 => ['file', $doc . '/server.log', 'a']], $pipes);
    fclose($pipes[0]);
    $end = microtime(true) + 8;
    while (microtime(true) < $end) { $c = @fsockopen('127.0.0.1', $port, $a, $b, 0.2); if ($c) { fclose($c); return $p; } usleep(50000); }
    proc_terminate($p);
    return null;
}
function mx_log_lines(string $dir): array {
    $f = $dir . '/requests.log';
    return is_file($f) ? array_values(array_filter(explode("\n", (string)file_get_contents($f)))) : [];
}
function mx_copy_core(string $root, string $dir): void {
    foreach (glob($root . '/core/*.php') as $f) { if (basename($f) !== 'db.php') copy($f, $dir . '/core/' . basename($f)); }
    copy($root . '/api.php', $dir . '/api.php');
}
function mx_db_file(string $dir, string $name): string {
    $db = str_replace('\\', '/', $dir . '/' . $name);
    file_put_contents($dir . '/core/db.php', "<?php\n\$pdo = new PDO('sqlite:{$db}');\n\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n@\$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));\n");
    return $db;
}

/** kind: current (real api.php + core) | older (answers as core before SS-2094). Both start on MX_OLD_SLUG. */
function mx_blog(string $root, string $dir, string $kind, string $name): array {
    mx_rm($dir);
    mkdir($dir . '/core', 0777, true);
    $key = bin2hex(random_bytes(32));
    $log = str_replace('\\', '/', $dir . '/requests.log');
    if ($kind === 'current') {
        mx_copy_core($root, $dir);
        $db = mx_db_file($dir, 'blog.sqlite');
        $pdo = new PDO("sqlite:{$db}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
            CREATE TABLE snap_users (id INTEGER PRIMARY KEY, username TEXT, user_role TEXT, password_hash TEXT, email TEXT);
            CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, role TEXT, site_url TEXT, site_name TEXT, api_key_local TEXT, api_key_remote TEXT, api_key_backup TEXT, status TEXT, connected_at TEXT, last_seen_at TEXT);");
        $pdo->prepare("INSERT INTO snap_settings VALUES ('multisite_role','spoke'),('site_name',?),('admin_email',''),('login_slug',?)")->execute([$name, MX_OLD_SLUG]);
        $pdo->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status) VALUES (1,'hub','http://127.0.0.1/','Test hub',?,'','','active')")->execute([$key]);
        $router = "<?php\nfile_put_contents('{$log}', (\$_GET['route'] ?? '') . \"\\n\", FILE_APPEND);\nchdir(__DIR__);\nrequire __DIR__ . '/api.php';\n";
    } else {
        // Older core: the same check and commit routes, the 12 non-hyphen
        // minimum, and its stored address in slug.txt (changed only by a commit
        // that passes the old rule).
        $store = str_replace('\\', '/', $dir . '/slug.txt');
        file_put_contents($store, MX_OLD_SLUG);
        $refusal = var_export(MX_OLD_REFUSAL, true);
        $router = "<?php\n\$r = \$_GET['route'] ?? '';\nfile_put_contents('{$log}', \$r . \"\\n\", FILE_APPEND);\nheader('Content-Type: application/json');\n"
            . "if (!in_array(\$r, ['multisite/login-address/check', 'multisite/login-address/commit'], true)) { http_response_code(404); echo json_encode(['ok' => false, 'error' => 'Unknown multisite endpoint']); exit; }\n"
            . "if ((\$_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer {$key}') { http_response_code(401); echo json_encode(['ok' => false, 'error' => 'Unauthorized']); exit; }\n"
            . "\$b = json_decode(file_get_contents('php://input') ?: '', true);\n\$slug = strtolower(trim((string)(\$b['slug'] ?? ''), \" /\\t\\n\\r\"));\n"
            . "if (strlen(str_replace('-', '', \$slug)) < 12) { http_response_code(422); echo json_encode(['ok' => false, 'error' => {$refusal}]); exit; }\n"
            . "if (str_ends_with(\$r, '/commit')) { file_put_contents('{$store}', \$slug); echo json_encode(['ok' => true, 'applied' => true]); exit; }\n"
            . "echo json_encode(['ok' => true, 'available' => true]);\n";
    }
    file_put_contents($dir . '/router.php', $router);
    $port = mx_port();
    $proc = mx_serve($dir, $port, $dir . '/router.php');
    return ['url' => "http://127.0.0.1:{$port}", 'name' => $name, 'key' => $key, 'dir' => $dir, 'kind' => $kind, 'proc' => $proc];
}
function mx_blog_slug(array $b): string {
    if ($b['kind'] === 'older') return (string)file_get_contents($b['dir'] . '/slug.txt');
    $pdo = new PDO('sqlite:' . str_replace('\\', '/', $b['dir'] . '/blog.sqlite'));
    return (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='login_slug'")->fetchColumn();
}
function mx_setting(string $db, string $key): string {
    $pdo = new PDO('sqlite:' . str_replace('\\', '/', $db));
    return (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key=" . $pdo->quote($key))->fetchColumn();
}
function mx_stop(array $blogs): void { foreach ($blogs as $b) if ($b['proc']) proc_terminate($b['proc']); }

// ── Web: the Fleet Settings page (harness of fleet-login-choose-blogs) ──
function mx_web_hub(string $root, string $dir, array $blogs): void {
    mx_rm($dir);
    mkdir($dir . '/core', 0777, true);
    $db = str_replace('\\', '/', $dir . '/hub.sqlite');
    $pdo = new PDO("sqlite:{$db}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
        INSERT INTO snap_settings VALUES ('multisite_role','hub'),('site_url','http://127.0.0.1/'),('site_name','Test hub');
        CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, site_url TEXT, site_name TEXT, api_key_local TEXT, role TEXT, status TEXT);");
    $pdo->prepare("INSERT INTO snap_settings VALUES ('login_slug', ?)")->execute([MX_OLD_SLUG]);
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
function mx_post(string $dir, array $post, array $session): array {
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
function mx_text(string $html): string {
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
}

// ── API: KEYS PLEASE's route (harness of ss-1875) ──
/** Starts a hub running the real api.php; returns [proc, url, caller key, db path, password, totp secret]. */
function mx_api_hub(string $root, string $dir, array $blogs): array {
    mx_rm($dir);
    mkdir($dir . '/core', 0777, true);
    mkdir($dir . '/data/sessions', 0700, true);
    mx_copy_core($root, $dir);
    $db = mx_db_file($dir, 'hub.sqlite');
    $pdo = new PDO("sqlite:{$db}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
    $pdo->exec("CREATE TABLE snap_users (id INTEGER PRIMARY KEY, username TEXT, user_role TEXT, password_hash TEXT, preferred_skin TEXT, force_password_change INTEGER DEFAULT 0, totp_enabled INTEGER DEFAULT 0, totp_secret TEXT, totp_recovery_json TEXT, email TEXT)");
    $pdo->exec("CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, role TEXT, site_url TEXT, site_name TEXT, api_key_local TEXT, api_key_remote TEXT, api_key_backup TEXT, status TEXT, connected_at TEXT, last_seen_at TEXT)");
    $pdo->exec("CREATE TABLE snap_totp_trusted_devices (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, expires_at TEXT)");
    $pdo->exec("CREATE TABLE snap_totp_attempts (id INTEGER PRIMARY KEY, user_id INTEGER, ip TEXT, attempted_at INTEGER)");
    $secret = 'JBSWY3DPEHPK3PXP';
    $password = 'correct-horse-battery';
    $pdo->prepare("INSERT INTO snap_users (id, username, user_role, password_hash, totp_enabled, totp_secret, email) VALUES (1, 'admin', 'admin', ?, 1, ?, 'owner@example.test')")
        ->execute([password_hash($password, PASSWORD_DEFAULT), $secret]);
    $port = mx_port();
    $callerKey = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status) VALUES (1, 'hub', ?, 'HubCaller', ?, '', '', 'active')")
        ->execute(["http://127.0.0.1:{$port}", $callerKey]);
    foreach ($blogs as $i => $b) {
        $pdo->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status) VALUES (?, 'spoke', ?, ?, ?, '', '', 'active')")
            ->execute([$i + 2, $b['url'], $b['name'], $b['key']]);
    }
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('multisite_role', 'hub'), ('site_name', 'Hub'), ('login_slug', ?), ('fleet_login_pending_spokes', '[]')")
        ->execute([MX_OLD_SLUG]);
    $proc = mx_serve($dir, $port, null);
    return ['proc' => $proc, 'url' => "http://127.0.0.1:{$port}", 'key' => $callerKey, 'db' => $db, 'password' => $password, 'secret' => $secret];
}
function mx_api_rotate(array $hub, string $slug): array {
    $ch = curl_init($hub['url'] . '/api.php?route=multisite/login-address/rotate');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $hub['key'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'slug' => $slug,
            'interval_months' => 1,
            'reauth_password' => $hub['password'],
            'reauth_totp' => totp_code($hub['secret']),
        ]),
    ]);
    $resp = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $data = json_decode($resp, true);
    return ['code' => $code, 'data' => is_array($data) ? $data : [], 'raw' => $resp];
}

require_once $root . '/core/totp.php';
$check('fixture: current core accepts the short address, older core\'s rule refuses it',
    (function () use ($root): bool {
        require_once $root . '/core/login-address.php';
        $p = new PDO('sqlite::memory:');
        $p->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
        return snapsmack_login_fleet_problem(MX_NEW_SLUG, $root, $p, []) === ''
            && strlen(str_replace('-', '', MX_NEW_SLUG)) < 12;
    })());

try {
    // ── 1. Web: Fleet Settings, both blogs ticked, Preview then Confirm ──
    $dir = $work . '/web';
    $blogs = [mx_blog($root, $dir . '/blog1', 'current', 'Current blog'), mx_blog($root, $dir . '/blog2', 'older', 'Older blog')];
    mx_web_hub($root, $dir . '/hub', $blogs);
    $session = ['csrf_token' => 'fixture-csrf'];
    $form = ['csrf' => 'fixture-csrf', 'fleet_login_slug' => MX_NEW_SLUG, 'fleet_login_interval' => '1', 'fleet_spoke_ids' => ['1', '2']];
    $preview = mx_post($dir . '/hub', $form + ['step' => 'preview_login'], $session);
    $nonce = preg_match('/name="fleet_nonce" value="([^"]+)"/', $preview['html'], $m) ? $m[1] : '';
    $check('web: the preview is offered for both ticked blogs', $nonce !== '');
    $confirm = $nonce === '' ? ['html' => ''] : mx_post($dir . '/hub', $form + ['step' => 'confirm_login', 'fleet_nonce' => $nonce, 'reauth_password' => 'x', 'reauth_totp' => '000000'], $preview['session']);
    mx_stop($blogs);
    $page = mx_text($confirm['html']);
    $hubDb = $dir . '/hub/hub.sqlite';
    $requests = array_map(static fn($b) => mx_log_lines($b['dir']), $blogs);

    $check('web: the hub changes to the new address', mx_setting($hubDb, 'login_slug') === MX_NEW_SLUG);
    $check('web: the current blog changes to the new address', mx_blog_slug($blogs[0]) === MX_NEW_SLUG
        && str_contains($page, 'Current blog ' . $blogs[0]['url'] . ' — Updated'));
    $check('web: the older blog keeps its old address and was never asked to commit',
        mx_blog_slug($blogs[1]) === MX_OLD_SLUG && $requests[1] === ['multisite/login-address/check']);
    $pending = json_decode(mx_setting($hubDb, 'fleet_login_pending_spokes'), true);
    $check('web: the older blog is recorded as refused in the pending-blog list',
        is_array($pending) && count($pending) === 1 && (int)($pending[0]['id'] ?? 0) === 2 && ($pending[0]['reason'] ?? '') === 'refused');
    $check('web: the page names the older blog, says it was refused, and gives its reason',
        str_contains($page, 'Older blog ' . $blogs[1]['url'] . ' — Not sent — refused: ' . MX_OLD_REFUSAL));
    $check('web: the page lists the older blog under pending blogs', (bool)preg_match('/Pending blogs may still use their previous address\. Older blog/', $page));
    $check('web: the rendered page tells the owner to update older blogs before a short address, and what each route does',
        str_contains($page, 'Update those blogs before you rotate to a shorter address.')
        && str_contains($page, 'at least one selected blog accepts, this page changes the hub and the selected blogs that accepted')
        && !str_contains($page, 'every current blog')
        && str_contains($page, 'leaves each older blog on its old address, listed as refused')
        && str_contains($page, 'KEYS PLEASE refuses the whole rotation instead and changes nothing.'));

    // ── 2. API: KEYS PLEASE's rotate route, same mixed fleet ──
    $dir = $work . '/api';
    $blogs = [mx_blog($root, $dir . '/blog1', 'current', 'Current blog'), mx_blog($root, $dir . '/blog2', 'older', 'Older blog')];
    $hub = mx_api_hub($root, $dir . '/hub', $blogs);
    $res = $hub['proc'] ? mx_api_rotate($hub, MX_NEW_SLUG) : ['code' => 0, 'data' => [], 'raw' => 'hub did not start'];
    if ($hub['proc']) proc_terminate($hub['proc']);
    mx_stop($blogs);
    $requests = array_map(static fn($b) => mx_log_lines($b['dir']), $blogs);
    if ($res['code'] !== 422) echo "    [api] code={$res['code']} resp=" . substr($res['raw'], 0, 400) . "\n";
    $check('api: the rotation is refused (HTTP 422) and the error names the older blog and its reason',
        $res['code'] === 422 && ($res['data']['ok'] ?? null) === false
        && ($res['data']['error'] ?? '') === 'Spoke Older blog: ' . MX_OLD_REFUSAL);
    $check('api: the hub keeps its old address and its pending-blog list',
        mx_setting($hub['db'], 'login_slug') === MX_OLD_SLUG && mx_setting($hub['db'], 'fleet_login_pending_spokes') === '[]'
        && mx_setting($hub['db'], 'fleet_login_enabled') === '');
    $check('api: every blog keeps its old address', mx_blog_slug($blogs[0]) === MX_OLD_SLUG && mx_blog_slug($blogs[1]) === MX_OLD_SLUG);
    $check('api: each blog was asked to check only; no blog was asked to commit',
        $requests[0] === ['multisite/login-address/check'] && $requests[1] === ['multisite/login-address/check']);

    // ── 3. API control: without the older blog, the same address goes through ──
    // Proves the refusal above comes from the older blog and not the harness.
    $dir = $work . '/api-control';
    $blogs = [mx_blog($root, $dir . '/blog1', 'current', 'Current blog')];
    $hub = mx_api_hub($root, $dir . '/hub', $blogs);
    $res = $hub['proc'] ? mx_api_rotate($hub, MX_NEW_SLUG) : ['code' => 0, 'data' => [], 'raw' => 'hub did not start'];
    if ($hub['proc']) proc_terminate($hub['proc']);
    mx_stop($blogs);
    if ($res['code'] !== 200) echo "    [api control] code={$res['code']} resp=" . substr($res['raw'], 0, 400) . "\n";
    $check('api control: with only current blogs the rotation succeeds and the hub and blog change',
        $res['code'] === 200 && !empty($res['data']['rotated'])
        && mx_setting($hub['db'], 'login_slug') === MX_NEW_SLUG && mx_blog_slug($blogs[0]) === MX_NEW_SLUG);
} finally {
    mx_rm($work);
}

echo "\nfleet-login-mixed-versions-regression: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
// ===== SNAPSMACK EOF =====
