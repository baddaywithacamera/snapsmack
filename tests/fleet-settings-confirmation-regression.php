<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

// Exercise the actual Fleet Settings entrypoint against a read-only database.
// This fixture cannot send spoke requests, even if a guard regresses.
$root = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/snap-fleet-confirmation-' . bin2hex(random_bytes(8));
mkdir($fixture);
mkdir($fixture . '/core');

$auth = <<<'PHP'
<?php
function smack_require_admin(): void {}
define('SNAPSMACK_VERSION_SHORT', 'fixture');
define('BASE_URL', 'http://127.0.0.1/');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("
    CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
    INSERT INTO snap_settings VALUES
        ('multisite_role', 'hub'), ('site_url', 'http://127.0.0.1/'),
        ('download_link_required', '1'), ('download_default_mode', 'all_posts'),
        ('hub_controls_footer', '1');
    CREATE TABLE snap_multisite_nodes (id INTEGER, site_url TEXT, site_name TEXT, api_key_local TEXT, role TEXT, status TEXT);
    INSERT INTO snap_multisite_nodes VALUES
        (7, 'http://127.0.0.1:9/first', 'First blog', 'fixture-key', 'spoke', 'active'),
        (9, 'http://127.0.0.1:9/second', 'Second blog', 'fixture-key', 'spoke', 'active');
    PRAGMA query_only=ON;
");
PHP;
$runner = <<<'PHP'
<?php
$request = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $request['post'];
$_SESSION = $request['session'];
ob_start();
require __DIR__ . '/smack-fleet-settings.php';
echo json_encode(['html' => ob_get_clean(), 'session' => $_SESSION], JSON_THROW_ON_ERROR);
PHP;
$reauth = <<<'PHP'
<?php
function reauth_site_name(): string { return 'hub.example.test'; }
function reauth_verify(PDO $pdo, string $password, string $totp): array {
    $_SESSION['fixture_reauth_calls'] = ($_SESSION['fixture_reauth_calls'] ?? 0) + 1;
    return ['ok' => false, 'error' => 'Fixture reauthentication denied'];
}
PHP;
$files = [
    'request.php' => $runner,
    'core/auth-smack.php' => $auth,
    'core/reauth.php' => $reauth,
    'core/admin-header.php' => '',
    'core/admin-footer.php' => '',
    'core/sidebar.php' => '',
    'core/ai-provider.php' => '',
    'core/login-address.php' => file_get_contents($root . '/core/login-address.php'),
    'core/fleet-login-pending.php' => file_get_contents($root . '/core/fleet-login-pending.php'),
    'smack-fleet-settings.php' => file_get_contents($root . '/smack-fleet-settings.php'),
];

function fleet_fixture_post(string $fixture, array $form, array $session): array {
    $process = proc_open(
        [PHP_BINARY, '-d', 'disable_functions=curl_init', 'request.php'],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
        $fixture
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start Fleet Settings fixture.');
    }
    fwrite($pipes[0], json_encode(['post' => $form, 'session' => $session], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $result = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $errors !== '') {
        throw new RuntimeException('Fleet Settings fixture failed: ' . $errors);
    }
    return json_decode($result, true, 512, JSON_THROW_ON_ERROR);
}

function fleet_expect(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS {$message}\n";
}

try {
    foreach ($files as $name => $contents) {
        file_put_contents($fixture . '/' . $name, $contents);
    }
    $session = ['csrf_token' => 'fixture-csrf'];
    $paths = [
        [
            'preview' => 'preview', 'confirm' => 'confirm', 'label' => 'Preview push',
            'key' => 'fleet_settings_preview', 'nonce' => 'plan_nonce',
            'form' => ['choice' => 'selected', 'groups' => ['downloads'], 'spoke_ids' => ['9']],
        ],
        [
            'preview' => 'preview_login', 'confirm' => 'confirm_login', 'label' => 'Preview login address rotation',
            'key' => 'fleet_login_preview', 'nonce' => 'fleet_nonce',
            // SS-2070: the login address goes only to ticked blogs, never to all by default.
            'form' => ['fleet_login_slug' => 'examplegate582304', 'fleet_login_interval' => '2', 'fleet_spoke_ids' => ['7', '9']],
        ],
    ];
    foreach ($paths as $path) {
        $previewForm = $path['form'] + ['step' => $path['preview'], 'csrf' => 'fixture-csrf'];
        $preview = fleet_fixture_post($fixture, $previewForm, $session);
        $pending = $preview['session'][$path['key']] ?? [];
        fleet_expect(
            !empty($pending['nonce']) && count($preview['session']) === 2
                && str_contains($preview['html'], $path['label']),
            $path['preview'] . ' renders with no database writes, spoke calls or reauthentication'
        );

        $confirmation = $path['form'] + [
            'step' => $path['confirm'], 'csrf' => 'wrong-token', $path['nonce'] => $pending['nonce'],
            'reauth_password' => 'fixture-password', 'reauth_totp' => '123456',
        ];
        $invalid = fleet_fixture_post($fixture, $confirmation, $preview['session']);
        fleet_expect(
            $invalid['session'] === $preview['session'] && str_contains($invalid['html'], 'This form expired'),
            $path['confirm'] . ' with invalid CSRF stops before reauthentication or writes'
        );

        $confirmation['csrf'] = 'fixture-csrf';
        $denied = fleet_fixture_post($fixture, $confirmation, $preview['session']);
        fleet_expect(
            ($denied['session']['fixture_reauth_calls'] ?? 0) === 1
                && ($denied['session'][$path['key']] ?? null) === $pending
                && str_contains($denied['html'], 'Fixture reauthentication denied'),
            $path['confirm'] . ' with denied reauthentication does not write or consume the preview'
        );
    }
} finally {
    foreach (array_keys($files) as $file) {
        if (is_file($fixture . '/' . $file)) {
            unlink($fixture . '/' . $file);
        }
    }
    rmdir($fixture . '/core');
    rmdir($fixture);
}
// ===== SNAPSMACK EOF =====
