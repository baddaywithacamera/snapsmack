<?php
declare(strict_types=1);
/**
 * SS-2020. A form that asks for another site's address or token, and then for
 * a password and 2FA code, says whose password and code it wants. Sean entered
 * the new site's code on the hub's form, which said only "YOUR 2FA CODE".
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};

// EXECUTED, each in its own process, because BASE_URL is a constant.
foreach (['https://foundtextures.ca/' => 'foundtextures.ca', 'https://example.test/blog/' => 'example.test/blog',
          'https://127.0.0.1:18443/' => '127.0.0.1:18443', '' => 'this site'] as $base => $want) {
    $code = 'define("BASE_URL", ' . var_export($base, true) . '); require ' . var_export($root . '/core/reauth.php', true) . '; echo reauth_site_name();';
    $said = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(str_replace('"', "'", $code)));
    $check("'{$base}' is named {$want}", $said === $want);
}

// The part of each page between its own marker and the button that submits it.
foreach ([
    ['smack-multisite.php', '<h3>REGISTER NEW SPOKE</h3>', 'name="register_spoke"'],
    ['smack-multisite.php', 'id="enrollment-hub"', 'name="gen_reg_token"'],
    ['smack-fediverse-portal.php', 'value="add_search_account"', 'ADD SEARCH ACCOUNT'],
    ['smack-fleet-settings.php', 'Recipient blogs', 'Confirm push'],
    ['smack-fleet-settings.php', 'for="rotation-password"', 'confirm_login'],
    ['smack-photochallenge.php', 'value="block_domain"', 'BLOCK</button>'],
    ['smack-back.php', 'name="smackback_hub_confirm_disable"', 'APPROVE'],
] as [$file, $from, $to]) {
    $source = (string)file_get_contents("{$root}/{$file}");
    $start = strpos($source, $from);
    $end = $start === false ? false : strpos($source, $to, $start);
    $form = $end === false ? '' : substr($source, $start, $end - $start);
    $check("{$file}, {$to}: the password and the code both name the site",
        str_contains($form, 'reauth_totp') && preg_match_all('/(?:password|code)[^<\n]{0,40}<\?php echo \$reauth_site; \?>/i', $form) >= 2);
}
$source = (string)file_get_contents($root . '/smack-multisite.php');
foreach (['Spoke registration blocked: ', 'Token generation blocked: '] as $message) {
    $check("\"{$message}\" names the site it checked",
        preg_match('/' . preg_quote($message, '/') . "'[^;]*reauth_site_name\(\)/", $source) === 1);
}

if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "SS-2020: a step-up beside another site's details names this site\n";
// ===== SNAPSMACK EOF =====
