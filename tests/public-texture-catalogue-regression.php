<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * The public texture catalogue switch (Sean, 2026-12-04: the found textures
 * are "a gift to my tribe" -- every SNAP SLAPPER user, no key, no limit).
 *
 * The REAL core/gyss-api.php is RUN, in a child PHP process, against a SQLite
 * database through a stand-in core/db.php in a scratch copy of core/. (core/db.php
 * is written by the installer and is not in the repository.) What it proves:
 *   - switch OFF (every site by default): a keyless read is refused, as before;
 *   - switch ON: a keyless GET of photos returns the published catalogue, with
 *     thumbnail, full and high-res URLs, and no unpublished photograph;
 *   - switch ON: every OTHER route still refuses a keyless request, and a
 *     request carrying a BAD key is still refused (it is checked as a key);
 *   - a keyless read touches no key row.
 * NOT CHECKED here: MySQL, Apache, the live site.
 */

$root = dirname(__DIR__);
require_once $root . '/core/texture-catalogue.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

// --- the switch itself ------------------------------------------------------
$check(!snap_texture_catalogue_is_public([]) && !snap_texture_catalogue_is_public(['texture_catalogue_public' => '0'])
    && !snap_texture_catalogue_is_public(['texture_catalogue_public' => 'yes'])
    && snap_texture_catalogue_is_public(['texture_catalogue_public' => '1']),
    'the switch is off unless the setting is exactly "1" (absent = off)');
$check(snap_texture_catalogue_sanitise('1') === '1' && snap_texture_catalogue_sanitise('yes') === '0'
    && snap_texture_catalogue_sanitise('') === '0' && snap_texture_catalogue_sanitise(['1']) === '0',
    'the Configuration save stores only "1" or "0"');
$on = ['texture_catalogue_public' => '1'];
$check(snap_gyss_keyless_catalogue_read('GET', 'photos', '', $on)
    && !snap_gyss_keyless_catalogue_read('POST', 'photos', '', $on)
    && !snap_gyss_keyless_catalogue_read('GET', 'meta', '', $on)
    && !snap_gyss_keyless_catalogue_read('GET', 'photos', 'abc', $on)
    && !snap_gyss_keyless_catalogue_read('GET', 'photos', '', []),
    'only a keyless GET of photos, on a switched-on site, skips the key');

// --- run the real handler ---------------------------------------------------
$scratch = sys_get_temp_dir() . '/snap-texcat-' . bin2hex(random_bytes(4));
mkdir($scratch . '/core', 0777, true);
foreach (glob($root . '/core/*.php') as $f) { copy($f, $scratch . '/core/' . basename($f)); }
$dbfile = $scratch . '/site.sqlite';
file_put_contents($scratch . '/core/db.php', '<?php
$pdo = class_exists("Pdo\Sqlite") ? Pdo\Sqlite::connect("sqlite:" . ' . var_export($dbfile, true) . ') : new PDO("sqlite:" . ' . var_export($dbfile, true) . ');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
if ($pdo instanceof Pdo\Sqlite) { $pdo->createFunction("NOW", fn() => date("Y-m-d H:i:s"), 0); }
else { $pdo->sqliteCreateFunction("NOW", fn() => date("Y-m-d H:i:s"), 0); }
');
$db = new PDO('sqlite:' . $dbfile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
$db->exec("CREATE TABLE snap_ohsnap_keys (id INTEGER PRIMARY KEY, key_hash TEXT, key_type TEXT, user_id INTEGER,
    is_active INTEGER, expires_at TEXT, last_used_at TEXT)");
$db->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_title TEXT, img_description TEXT, img_file TEXT,
    img_slug TEXT, download_url TEXT, img_date TEXT, img_status TEXT)");
$db->exec("CREATE TABLE snap_image_tags (image_id INTEGER, tag_id INTEGER)");
$db->exec("CREATE TABLE snap_tags (id INTEGER PRIMARY KEY, slug TEXT)");
$db->exec("INSERT INTO snap_images VALUES
    (1, 'Rough grey stone', 'slate', 'img_uploads/2026/12/stone.png', 'rough-grey-stone', 'https://drive.google.com/file/d/ABC123/view', '2026-12-01 10:00:00', 'published'),
    (2, 'Draft rust', '', 'img_uploads/2026/12/rust.png', 'draft-rust', '', '2026-12-02 10:00:00', 'draft')");
$db->exec("INSERT INTO snap_ohsnap_keys (id, key_hash, key_type, user_id, is_active) VALUES (1, '" . hash('sha256', 'good-key') . "', 'gyss', 1, 1)");

$run = static function (string $route, string $method, ?string $key) use ($scratch): array {
    $code = '$_SERVER["HTTP_HOST"]="foundtextures.test"; $_SERVER["REQUEST_METHOD"]=' . var_export($method, true) . ';'
          . ($key !== null ? '$_SERVER["HTTP_AUTHORIZATION"]="Bearer ' . $key . '";' : '')
          . '$_GET=["route"=>' . var_export($route, true) . ',"limit"=>"40"]; $GLOBALS["route"]=' . var_export($route, true) . ';'
          . 'chdir(' . var_export($scratch, true) . '); require ' . var_export($scratch . '/core/gyss-api.php', true) . ';';
    // A script file rather than -r: Windows argument quoting mangles code.
    $script = $scratch . '/run-' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($script, '<?php ' . $code);
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($script) . ' 2>&1');
    @unlink($script);
    // The response is the last line; warnings, if any, come before it.
    $lines = preg_split('/\R/', trim((string)$out));
    $json = json_decode((string)end($lines), true);
    return is_array($json) ? $json : ['_raw' => (string)$out];
};
$set = static function (?string $val) use ($db): void {
    $db->exec("DELETE FROM snap_settings");
    if ($val !== null) $db->prepare("INSERT INTO snap_settings VALUES ('texture_catalogue_public', ?)")->execute([$val]);
};

$set(null);
$r = $run('gyss/photos', 'GET', null);
$check(($r['ok'] ?? null) === false && ($r['error'] ?? '') === 'Authorization header required',
    'SWITCH OFF (the default): a keyless catalogue read is refused, exactly as before');
$r = $run('gyss/photos', 'GET', 'good-key');
$check(($r['ok'] ?? null) === true && (int)($r['total'] ?? -1) === 1, 'switch off: the owner\'s key still reads it');

$set('1');
$db->exec("UPDATE snap_ohsnap_keys SET last_used_at = NULL");
$r = $run('gyss/photos', 'GET', null);
$p = $r['photos'][0] ?? [];
$check(($r['ok'] ?? null) === true && (int)($r['total'] ?? -1) === 1 && count($r['photos'] ?? []) === 1,
    'SWITCH ON: a keyless GET of photos returns the catalogue' . (isset($r['_raw']) ? ' -- got: ' . substr($r['_raw'], 0, 300) : ''));
$check(($p['title'] ?? '') === 'Rough grey stone' && str_ends_with((string)($p['thumb_url'] ?? ''), 'stone.png')   // no thumb file in the fixture: the handler falls back to the full image
    && str_ends_with((string)($p['full_url'] ?? ''), 'img_uploads/2026/12/stone.png')
    && ($p['highres_download_url'] ?? '') === 'https://drive.google.com/file/d/ABC123/view',
    'with the thumbnail, full image and high-res original links SNAP SLAPPER downloads');
$check(!str_contains(json_encode($r), 'Draft rust'), 'and only PUBLISHED photographs: the draft is not listed');
$check($db->query("SELECT last_used_at FROM snap_ohsnap_keys WHERE id = 1")->fetchColumn() === null,
    'a keyless read touches no key row');
foreach ([['gyss/meta', 'GET'], ['gyss/ping', 'GET'], ['gyss/prompt', 'GET'], ['gyss/batch-update', 'POST'], ['gyss/photos', 'POST']] as [$rt, $m]) {
    $r = $run($rt, $m, null);
    $check(($r['ok'] ?? null) === false && ($r['error'] ?? '') === 'Authorization header required',
        "switch on: keyless {$m} {$rt} is still refused");
}
$r = $run('gyss/photos', 'GET', 'wrong-key');
$check(($r['ok'] ?? null) === false && str_contains((string)($r['error'] ?? ''), 'Invalid or revoked'),
    'switch on: a request carrying a BAD key is still checked and refused, not waved through');

// --- the Configuration control, from source ---------------------------------
$strip = static fn(string $f): string => (string)preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string)file_get_contents($root . '/' . $f));
$settings_src = $strip('smack-settings.php');
$check(str_contains($settings_src, '<select name="settings[texture_catalogue_public]">')
    && str_contains($settings_src, "snap_texture_catalogue_sanitise(\$_POST['settings'][SNAP_TEXTURE_CATALOGUE_PUBLIC_KEY])"),
    'SOURCE: Configuration offers the switch and stores it through the sanitiser, admin only');

// clean up (every handle on the SQLite file must go first, or Windows keeps it locked)
unset($set, $run); $db = null; gc_collect_cycles();
foreach (glob($scratch . '/core/*') as $f) { @unlink($f); }
@rmdir($scratch . '/core'); @unlink($dbfile); @rmdir($scratch);

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
