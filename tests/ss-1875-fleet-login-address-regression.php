<?php
/**
 * SS-1875: Fleet private login address from the hub — regression checks.
 */

$root = dirname(__DIR__);
require_once $root . '/core/login-address.php';

$passed = 0;
$failed = 0;
$check = function (string $label, bool $cond) use (&$passed, &$failed): void {
    if ($cond) {
        echo "  ok    {$label}\n";
        $passed++;
    } else {
        echo "  FAIL  {$label}\n";
        $failed++;
    }
};

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");

$good = 'a7k9m2p4x8q3w5z1n6b8c4v2';
$check('accepts 24-char random fleet slug', snapsmack_login_fleet_problem($good, $root, $pdo, []) === '');
$check('refuses common word administrator', snapsmack_login_fleet_problem('administrator', $root, $pdo, []) !== '');
$check('refuses short <12 non-hyphen slug', snapsmack_login_fleet_problem('ab-cd-ef-gh', $root, $pdo, []) !== '');

$now = 1796800000;
snapsmack_login_fleet_apply($pdo, $good, 2, 'https://hub.example', 'Main Hub', $now);
$s = snapsmack_login_settings($pdo);
$check('fleet_apply sets login_slug and chosen_at', snapsmack_login_slug_chosen($s) && snapsmack_login_slug($s) === $good);
$check('fleet_apply enables fleet mode and 2-month due_at', snapsmack_login_fleet_enabled($s) && snapsmack_login_fleet_due_at($s) > $now);
$check('overdue is false before due_at and true at due_at', !snapsmack_login_fleet_overdue($s, $now + 60) && snapsmack_login_fleet_overdue($s, snapsmack_login_fleet_due_at($s)));
$check('refuses reusing most recent fleet slug (SHA-256 history)', snapsmack_login_fleet_problem($good, $root, $pdo, $s) !== '');

// Push 12 more distinct slugs so the 1st falls out of last-12 window
for ($i = 1; $i <= 12; $i++) {
    $next = sprintf('k%02dxxxxxxxxxxxxxxxxxxxxx', $i);
    snapsmack_login_fleet_apply($pdo, $next, 1, 'https://hub.example', 'Main Hub', $now + $i);
}
$s13 = snapsmack_login_settings($pdo);
$check('history caps at 12 SHA-256 hashes', count(snapsmack_login_fleet_hashes($s13)) === 12);
$check('13th-oldest slug is no longer blocked once evicted from last 12', snapsmack_login_fleet_problem($good, $root, $pdo, $s13) === '');

// Spoke expiry + opt-out
snapsmack_login_upsert_setting($pdo, 'multisite_role', 'spoke');
$sSpoke = snapsmack_login_settings($pdo);
$due = snapsmack_login_fleet_due_at($sSpoke);
$check('spoke_expired true when spoke is overdue (if checked at due)',
    ($sSpoke['multisite_role'] ?? '') === 'spoke' && snapsmack_login_fleet_overdue($sSpoke, $due));
$check('fleet_warning_days returns null >7 days out, 7 at 7d, 1 at <1d, null when overdue',
    snapsmack_login_fleet_warning_days($sSpoke, $due - (8 * 86400)) === null
    && snapsmack_login_fleet_warning_days($sSpoke, $due - (7 * 86400)) === 7
    && snapsmack_login_fleet_warning_days($sSpoke, $due - 3600) === 1
    && snapsmack_login_fleet_warning_days($sSpoke, $due) === null);
snapsmack_login_fleet_opt_out($pdo);
$sOut = snapsmack_login_settings($pdo);
$check('opt_out clears fleet_login_enabled and due_at', !snapsmack_login_fleet_enabled($sOut) && snapsmack_login_fleet_due_at($sOut) === 0);

// Source / structural checks across API, login, 2FA, break-glass, and settings
$api = (string)file_get_contents($root . '/core/multisite-api.php');
$check('multisite/login-address GET, check, commit, rotate exist',
    str_contains($api, "\$resource === 'login-address' && \$sub_action === '' && \$method === 'GET'")
    && str_contains($api, "\$resource === 'login-address' && \$sub_action === 'check' && \$method === 'POST'")
    && str_contains($api, "\$resource === 'login-address' && \$sub_action === 'commit' && \$method === 'POST'")
    && str_contains($api, "\$resource === 'login-address' && \$sub_action === 'rotate' && \$method === 'POST'"));
$check('commit owner email explicitly omits old and new addresses',
    str_contains($api, 'neither the old nor the new address is included in this email'));
$rotateBlock = substr($api, (int)strpos($api, "\$resource === 'login-address' && \$sub_action === 'rotate'"));
$check('rotate selects and presents api_key_local (hub->spoke), never api_key_remote',
    str_contains($rotateBlock, 'SELECT id, site_url, site_name, api_key_local')
    && str_contains($rotateBlock, "\$sp['api_key_local']")
    && !str_contains($rotateBlock, 'api_key_remote'));

$snapIn = (string)file_get_contents($root . '/snap-in.php');
$twoFa  = (string)file_get_contents($root . '/smack-2fa-verify.php');
$bg     = (string)file_get_contents($root . '/break-glass.php');
$recPos = (int)strpos($twoFa, "\$verify_type === 'recovery'");
$recBlock = substr($twoFa, $recPos);
$expInRec = strpos($recBlock, 'snapsmack_login_fleet_spoke_expired($pdo)');
$burnInRec = strpos($recBlock, 'UPDATE snap_users SET totp_recovery_json');
$check('snap-in and 2fa-verify (TOTP + recovery) enforce spoke expiry before burning recovery code',
    str_contains($snapIn, 'snapsmack_login_fleet_spoke_expired($pdo)')
    && str_contains($twoFa, 'snapsmack_login_fleet_spoke_expired($pdo)')
    && $expInRec !== false && $burnInRec !== false && $expInRec < $burnInRec
    && str_contains($snapIn, "This site's login address has expired. Log in to your hub and rotate it."));
$check('break-glass clears fleet opt-in on consume and shows path only when verified',
    str_contains($bg, 'snapsmack_login_fleet_opt_out($pdo)')
    && str_contains($bg, 'Current login path:'));

$header = (string)file_get_contents($root . '/core/admin-header.php');
$check('admin-header renders 7-day fleet login warning using existing admin-top-notice banner',
    str_contains($header, 'snapsmack_fleet_login_warning_days')
    && str_contains($header, '<div class="alert alert-warning admin-top-notice" role="status">')
    && str_contains($header, "This site's login address expires in"));

echo "\nss-1875-fleet-login-address-regression: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
// ===== SNAPSMACK EOF =====
