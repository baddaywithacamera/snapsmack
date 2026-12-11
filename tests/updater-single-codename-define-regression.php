<?php
// SS-1127: after a self-update constants.php must hold exactly one codename
// define. The updater replaced EVERY match, so a file that already had two
// kept two identical defines forever; PHP 9 makes a redefinition fatal.

// Never require core/updater.php in a test: it self-heals files on load.
require_once __DIR__ . '/../core/updater-codename.php';

$updater = (string)file_get_contents(__DIR__ . '/../core/updater.php');

$failures = [];
$count = static fn(string $src): int => preg_match_all('/SNAPSMACK_VERSION_CODENAME/', $src);
$base = "<?php\ndefine('SNAPSMACK_VERSION', '0.7.1039D');\ndefine('SNAPSMACK_VERSION_SHORT', '0.7.1039');\n";

// Two defines in, one out, carrying the new name, with the rest untouched.
$two = $base . "define('SNAPSMACK_VERSION_CODENAME', 'Old One');\n// keep me\ndefine(\"SNAPSMACK_VERSION_CODENAME\", \"Old Two\");\n";
$out = updater_set_codename_define($two, 'New Name');
if ($count($out) !== 1) $failures[] = 'two defines must become one, got ' . $count($out);
if (!str_contains($out, "define('SNAPSMACK_VERSION_CODENAME', 'New Name');")) $failures[] = 'the remaining define must carry the new codename';
if (!str_contains($out, '// keep me') || !str_contains($out, "define('SNAPSMACK_VERSION', '0.7.1039D');")) $failures[] = 'other lines must survive';

// One define in place stays one.
$one = $base . "define('SNAPSMACK_VERSION_CODENAME', 'Old');\n";
$out = updater_set_codename_define($one, 'New');
if ($count($out) !== 1 || !str_contains($out, "'New'")) $failures[] = 'a single define must be updated in place';

// None: added once after VERSION_SHORT; empty codename adds nothing.
$out = updater_set_codename_define($base, 'Added');
if ($count($out) !== 1 || !str_contains($out, "define('SNAPSMACK_VERSION_SHORT', '0.7.1039');\ndefine('SNAPSMACK_VERSION_CODENAME', 'Added');")) $failures[] = 'a missing define must be added after VERSION_SHORT';
if (updater_set_codename_define($base, '') !== $base) $failures[] = 'an empty codename must not add a define';

// The result must actually load: define each constant in a child PHP.
$tmp = tempnam(sys_get_temp_dir(), 'ss1127');
file_put_contents($tmp, updater_set_codename_define($two, 'New Name') . "echo SNAPSMACK_VERSION_CODENAME;\n");
$run = shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=1 ' . escapeshellarg($tmp) . ' 2>&1');
unlink($tmp);
if (trim((string)$run) !== 'New Name') $failures[] = 'rewritten constants file must load cleanly, got: ' . trim((string)$run);

if (!str_contains($updater, "require_once __DIR__ . '/updater-codename.php';") || !str_contains($updater, 'updater_set_codename_define($content, $safe_codename)')) {
    $failures[] = 'core/updater.php must load updater-codename.php and use it for the codename';
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "updater-single-codename-define-regression: OK\n";
// ===== SNAPSMACK EOF =====
