<?php
// SNAPSMACK_EOF_HEADER: preserve the final EOF marker.
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/skin-settings.php';
// SS-1965. When the active skin's package has no provenance record, Archive
// Appearance refuses the whole save (deliberately: c51286ed3,
// archive-skin-control-routing-regression.php). The refusal was put in
// $_SESSION['gallery_flash'], which only Skin Admin printed, so the owner who
// pressed SAVE here saw the page come back with nothing changed and no reason.
//
// EXECUTED, not grepped: the real POST handler runs with a refusing provenance
// double, then the page's real flash pick-up and its real alert markup run
// against the session that handler left behind.

$src = (string)file_get_contents(dirname(__DIR__) . '/smack-appearance-archive.php');
$manifest = json_decode((string)file_get_contents(dirname(__DIR__) . '/skins/new-horizon/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$archive_manifest_opts = array_filter($manifest['options'], static fn($m) => ($m['admin_page'] ?? '') === 'archive');
$pass = 0;
function rf_check(bool $ok, string $message): void {
    global $pass;
    if (!$ok) throw new RuntimeException('FAIL ' . $message);
    $pass++;
    echo "PASS {$message}\n";
}
function rf_slice(string $src, string $from, string $to): string {
    $a = strpos($src, $from);
    if ($a === false) throw new RuntimeException("FAIL anchor not found: {$from}");
    $b = strpos($src, $to, $a + strlen($from));
    if ($b === false) throw new RuntimeException("FAIL anchor not found: {$to}");
    return substr($src, $a, $b - $a);
}

// Doubles for the boundaries only, as in archive-skin-control-routing-regression.php.
class RefusalTestPDO extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace('ON DUPLICATE KEY UPDATE setting_val = ?', 'ON CONFLICT(setting_key) DO UPDATE SET setting_val = ?', $query), $options);
    }
}
function skin_registry_verify_installed_provenance(PDO $pdo, string $skin, ?string &$reason = null): bool {
    // A hostile-looking reason proves the message is escaped where it is printed.
    $reason = 'no signed-package integrity record exists <b>x</b>';
    return false;
}
function snapsmack_recompile_public_skin_css(PDO $pdo, string $skin): void {}
function rf_header(string $h): void { $GLOBALS['rf_redirect'] = $h; }

$pdo = new RefusalTestPDO('sqlite::memory:');
$pdo->exec('CREATE TABLE snap_settings(setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$active_skin = 'new-horizon';
$_SERVER['REQUEST_METHOD'] = 'POST';
// A message Skin Admin left for itself. This page must not touch it.
$skin_admin_message = 'Skin Admin message, not for this page';
$_SESSION = ['gallery_flash' => $skin_admin_message];
$_GET = [];
$_POST = ['save_archive_appearance' => '1', 'archive_skin_opt' => ['archive_thumb_size' => '275'], 'settings' => ['archive_thumb_frame' => 'dbl_grey']];

// 1. The real handler, refused.
$handler = rf_slice($src, "if (\$_SERVER['REQUEST_METHOD'] === 'POST'", '// SS-1965: pick up');
$handler = str_replace(['header(', 'exit;'], ['rf_header(', "throw new RuntimeException('rf redirect');"], $handler);
try { eval($handler); } catch (RuntimeException $e) { if ($e->getMessage() !== 'rf redirect') throw $e; }
rf_check(($GLOBALS['rf_redirect'] ?? '') === 'Location: smack-appearance-archive.php', 'a refused save redirects back to Archive Appearance, not to SAVED');
rf_check($pdo->query('SELECT COUNT(*) FROM snap_settings')->fetchColumn() == 0, 'a refused save writes nothing, global settings included (c51286ed3 behaviour unchanged)');
$flash = (string)($_SESSION['archive_appearance_flash'] ?? '');
rf_check($_SESSION['gallery_flash'] === $skin_admin_message, 'a refused save does not overwrite a message waiting for Skin Admin');
rf_check(str_contains($flash, 'No archive setting was changed') && str_contains($flash, 'RECOVER THE INTEGRITY RECORD'), 'the refusal says nothing changed and names the recovery route');

// 2. The redirected GET: the page's real pick-up, then its real alert markup.
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
eval(rf_slice($src, '// SS-1965: pick up', '$page_title ='));
rf_check(!isset($_SESSION['archive_appearance_flash']), 'the page consumes its own refusal, so it is not shown again later');
rf_check(($_SESSION['gallery_flash'] ?? null) === $skin_admin_message, 'the page leaves a message waiting for Skin Admin in place');
$alert = rf_slice($src, '    <?php if ($archive_flash', '    <form method="POST">');
ob_start(); eval('?>' . $alert); $html = (string)ob_get_clean();
rf_check(str_contains($html, 'role="alert"') && str_contains($html, 'No archive setting was changed'), 'the refusal is printed on the page that refused, as an alert');
rf_check(str_contains($html, '&lt;b&gt;x&lt;/b&gt;') && !str_contains($html, '<b>x</b>'), 'the reason is escaped');
rf_check(str_contains($html, 'href="smack-skin.php"'), 'the alert links to Skin Admin, where RECOVER THE INTEGRITY RECORD is');
rf_check(!str_contains($html, 'ARCHIVE APPEARANCE SAVED'), 'a refused save does not also say SAVED');
rf_check(!str_contains($html, $skin_admin_message), 'a Skin Admin message is not printed on this page');
// With only a Skin Admin message waiting, a visit to this page prints no alert.
eval(rf_slice($src, '// SS-1965: pick up', '$page_title ='));
ob_start(); eval('?>' . $alert); $visit = (string)ob_get_clean();
rf_check(!str_contains($visit, 'role="alert"') && $_SESSION['gallery_flash'] === $skin_admin_message, 'visiting with only a Skin Admin message waiting shows nothing and clears nothing');

// 3. A normal successful save still says SAVED and shows no alert.
$archive_flash = '';
$_GET = ['msg' => 'SAVED'];
ob_start(); eval('?>' . $alert); $ok = (string)ob_get_clean();
rf_check(str_contains($ok, 'ARCHIVE APPEARANCE SAVED') && !str_contains($ok, 'role="alert"'), 'a successful save still shows SAVED and no refusal');

// 4. The orphan line that printed "Undefined variable" on every visit is gone.
$orphan = '$' . 'collections_rows';
rf_check(!str_contains($src, $orphan), 'no reference to an unset collections-rows variable remains');

echo "SS-1965: Archive Appearance shows its own refusal ({$pass} checks)\n";
// ===== SNAPSMACK EOF =====
