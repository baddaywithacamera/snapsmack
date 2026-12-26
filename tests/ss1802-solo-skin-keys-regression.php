<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1802: Solo Image Appearance must save skin-owned ($solo_manifest_opts)
 * keys under <active_skin>__<key> so snapsmack_apply_skin_settings() reads them,
 * while global solo keys (EXIF, downloads, drop caps, pull quotes) stay bare.
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-settings.php';

$pass = 0;
$fail = 0;

function s1802_test(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  [ok] $what\n";
    } else {
        $fail++;
        echo "  [FAIL] $what\n";
    }
}

$src = file_get_contents($root . '/smack-appearance-solo.php');
s1802_test($src !== false, 'reads smack-appearance-solo.php');
s1802_test(strpos($src, "\$active_skin . '__' . \$k") !== false, 'writes skin-owned solo keys with <active_skin>__ prefix');
s1802_test(strpos($src, "snapsmack_apply_skin_settings(\$settings, \$active_skin)") !== false, 'overlays skin-scoped settings before rendering form');

// Verify overlay precedence: scoped key wins over bare key, global key stays bare, bare-only fallback still shows
$settings = [
    'photogram__pg_solo_bg' => '#111111',
    'pg_solo_bg' => '#ffffff',
    'pg_bare_only' => '#222222',
    'exif_display_enabled' => '0',
];
snapsmack_apply_skin_settings($settings, 'photogram');
s1802_test(($settings['pg_solo_bg'] ?? '') === '#111111', 'snapsmack_apply_skin_settings resolves <active_skin>__<key> over bare key');
s1802_test(($settings['pg_bare_only'] ?? '') === '#222222', 'bare-only pre-change value still shows via fallback');
s1802_test(($settings['exif_display_enabled'] ?? '') === '0', 'global solo key exif_display_enabled stays intact');

// Behavioural test: execute the real POST handler save slice against an isolated SQLite store
class SoloTestPDO extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $query = str_replace('ON DUPLICATE KEY UPDATE setting_val = ?', 'ON CONFLICT(setting_key) DO UPDATE SET setting_val = ?', $query);
        return parent::prepare($query, $options);
    }
}
function skin_registry_verify_installed_provenance(PDO $pdo, string $skin, ?string &$reason = null): bool {
    $reason = 'test unsigned package';
    return $GLOBALS['solo_test_provenance'];
}

$start = strpos($src, '        $solo_skin_keys = [];');
$end = strpos($src, '        // Skin option values just landed', $start);
s1802_test($start !== false && $end !== false, 'extracts real POST save slice from smack-appearance-solo.php');
$saveSlice = substr($src, $start, $end - $start);

$pdo = new SoloTestPDO('sqlite::memory:');
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$pdo->exec("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('pg_solo_bg', '#aaaaaa')");

$solo_manifest_opts = [
    'pg_solo_bg'   => ['type' => 'color'],
    'pg_solo_font' => ['type' => 'select', 'is_font' => true, 'property' => 'font-family'],
];
$active_skin = 'photogram';
$_SESSION = [];
$GLOBALS['solo_test_provenance'] = false;
$_POST = ['settings' => [
    'pg_solo_bg'           => '#999999',
    'pg_solo_font'         => 'Roboto',
    'pg_solo_font_size'    => '2.0',
    'exif_display_enabled' => '1',
]];
eval($saveSlice);

$refusedRows = $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
s1802_test(!isset($refusedRows['photogram__pg_solo_bg']) && !isset($refusedRows['photogram__pg_solo_font_size']), 'provenance refusal skips skin-owned solo keys');
s1802_test(($refusedRows['exif_display_enabled'] ?? '') === '1', 'provenance refusal still saves site-wide keys');
s1802_test(str_contains($_SESSION['solo_appearance_flash'] ?? '', 'test unsigned package'), 'provenance refusal sets solo_appearance_flash with reason');

$GLOBALS['solo_test_provenance'] = true;
$_SESSION = [];
$_POST = ['settings' => [
    'pg_solo_bg'           => '#121212',
    'pg_solo_font'         => 'Inter',
    'pg_solo_font_size'    => '1.25',
    'exif_display_enabled' => '0',
]];
eval($saveSlice);

$rows = $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
s1802_test(($rows['photogram__pg_solo_bg'] ?? '') === '#121212', 'behavioural save writes scoped key photogram__pg_solo_bg');
s1802_test(($rows['photogram__pg_solo_font_size'] ?? '') === '1.25', 'behavioural save scopes font *_size key photogram__pg_solo_font_size');
s1802_test(($rows['exif_display_enabled'] ?? '') === '0' && !isset($rows['photogram__exif_display_enabled']), 'behavioural save keeps global key exif_display_enabled bare');
s1802_test(($rows['pg_solo_bg'] ?? '') === '#aaaaaa', 'behavioural save preserves pre-existing bare value as fallback');

$reloaded = $rows;
snapsmack_apply_skin_settings($reloaded, 'photogram');
s1802_test(($reloaded['pg_solo_bg'] ?? '') === '#121212', 'reloaded scoped value beats preserved bare value');

// Empty active_skin writes bare
$active_skin = '';
$_POST = ['settings' => ['pg_solo_bg' => '#333333']];
eval($saveSlice);
$rows2 = $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
s1802_test(($rows2['pg_solo_bg'] ?? '') === '#333333', 'empty active_skin writes bare key');

// Render the real GET in a fresh process so the test's own require_once
// cannot accidentally provide a dependency missing from the endpoint.
$getFixture = sys_get_temp_dir() . '/ss1802-get-' . bin2hex(random_bytes(8));
mkdir($getFixture . '/core', 0700, true);
$getFiles = [
    'smack-appearance-solo.php' => $src,
    'core/skin-settings.php' => file_get_contents($root . '/core/skin-settings.php'),
    'core/auth-smack.php' => <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE snap_settings (setting_key TEXT, setting_val TEXT)");
$pdo->exec("INSERT INTO snap_settings VALUES ('active_skin', 'photogram')");
function skin_manifest_exists(string $skin): bool { return false; }
PHP,
    'core/admin-header.php' => '<?php $settings = [];',
    'core/sidebar.php' => '',
    'core/admin-footer.php' => '',
];
try {
    foreach ($getFiles as $name => $contents) {
        file_put_contents($getFixture . '/' . $name, $contents);
    }
    $worker = proc_open(
        [PHP_BINARY, '-d', 'display_errors=1', '-r', '$_SERVER["REQUEST_METHOD"] = "GET"; require "smack-appearance-solo.php";'],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $getFixture
    );
    $page = is_resource($worker) ? stream_get_contents($pipes[1]) : '';
    if (is_resource($worker)) {
        fclose($pipes[1]);
        $status = proc_close($worker);
    } else {
        $status = -1;
    }
    s1802_test($status === 0
        && str_contains($page, '<h2>SOLO IMAGE APPEARANCE</h2>')
        && str_contains($page, 'name="save_solo_appearance"')
        && !str_contains($page, 'Fatal error:'),
        'fresh GET loads the actual appearance form without a fatal');
} finally {
    foreach (array_keys($getFiles) as $name) {
        unlink($getFixture . '/' . $name);
    }
    rmdir($getFixture . '/core');
    rmdir($getFixture);
}

echo ($fail === 0 ? "PASS" : "FAIL") . ": SS-1802 Solo Image Appearance skin keys ($pass ok, $fail fail).\n";
exit($fail === 0 ? 0 : 1);
// ===== SNAPSMACK EOF =====
