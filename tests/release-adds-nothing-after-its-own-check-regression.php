<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2043. The packager refuses a package holding anything from smack-central/, and then,
 * after that check, put smack-central/sc-version.php in itself. Every site got the folder,
 * and SMACKBACK told its owner it did not belong there.
 *
 * Nothing new may be added once the check has run. Only files already in the package may
 * be replaced.
 */
$root = dirname(__DIR__);
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$web = (string)file_get_contents($root . '/smack-central/sc-release.php');
$at = strpos($web, '$dev_dir_tripwire = [');
$check($at !== false, 'the web packager still checks for development folders');
preg_match_all("/addFromString\\(\\s*'([^']+)'/", substr($web, (int)$at), $added);
$allowed = ['smackback-manifest.json', 'core/constants.php', 'core/fedistructure-package.php', 'setup.php'];
$check($added[1] !== [] && array_diff($added[1], $allowed) === [],
    'after that check it only replaces: ' . implode(', ', array_unique($added[1])));
preg_match('/\$dev_dir_tripwire = \[(.*?)\];/s', $web, $list);
foreach (['smack-central/', 'claude/', 'tests/', 'opaudits/'] as $dir) {
    $check(str_contains($list[1] ?? '', "'{$dir}'"), "a package holding {$dir} is refused");
    $check(substr_count($web, "'{$dir}',") >= 1, "{$dir} is left out to begin with");
}

$desktop = (string)file_get_contents($root . '/tools/protect-the-package/ptp_packager.py');
$check(!str_contains($desktop, 'writestr("smack-central/'), 'the desktop packager does not add the folder either');
$check(substr_count($desktop, '"claude/",') === 2, 'and it leaves out and refuses claude/');

echo $fail === 0 ? "PASS the package holds what was checked.\n" : "{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
