<?php
// SS-1186: the differential release builder (tools/_build/build-release.php)
// must not ship changed test sources or other non-site files. Before this, a
// changed tests/*.php passed the protected-path, projects/ and extension gates.

require_once __DIR__ . '/../tools/_build/release-file-filter.php';

$failures = [];
$ships = [
    'core/updater.php', 'index.php', 'assets/js/ss-engine-lightbox.js',
    'assets/css/admin-theme-geometry-master.css', 'migrations/migrate-0.7.1039.sql',
    'database/schema/snapsmack_canonical.sql', 'core/htaccess-template',
];
$refused = [
    'tests/presentation-dimensions-unknown-regression.php', 'tests/some.test.js',
    'core/tests/helper.php', 'tools/hub/main.py', 'tools/_build/build-release.php',
    'smack-central/sc-release.php', 'projects/snapsmack-ca/tools.php',
    'opaudits/evidence/x.php', 'wip/scratch.php', 'docs/x.js', '_spec/x.php',
];
foreach ($ships as $f) {
    if (build_release_skip_reason($f) !== null) $failures[] = "runtime file must ship: $f";
}
foreach ($refused as $f) {
    if (build_release_skip_reason($f) === null) $failures[] = "non-site file must be skipped: $f";
}

$builder = (string)file_get_contents(__DIR__ . '/../tools/_build/build-release.php');
if (!str_contains($builder, "require_once __DIR__ . '/release-file-filter.php';")
    || !str_contains($builder, 'build_release_skip_reason($file)')) {
    $failures[] = 'build-release.php must load release-file-filter.php and apply it to every changed file';
}
$gate = strpos($builder, 'build_release_skip_reason($file)');
$zipAdd = strpos($builder, '->addFromString(');
if ($gate === false || $zipAdd === false || $gate > $zipAdd) {
    $failures[] = 'the skip gate must run before files are added to the zip';
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "release-builder-skips-test-files-regression: OK\n";
// ===== SNAPSMACK EOF =====
