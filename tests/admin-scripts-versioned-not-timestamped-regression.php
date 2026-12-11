<?php
// SS-1714: admin and public pages versioned scripts with time() (a PHP echo of the
// current second inside ?v=), which gives a new URL
// on every request, so the browser re-downloaded them on every page load and
// cached nothing. Assets are versioned with SNAPSMACK_VERSION_SHORT instead:
// one stable URL per installed build, a new one after every core update.

$root = dirname(__DIR__);
$failures = [];
$files = array_merge(glob($root . '/*.php') ?: [], glob($root . '/core/*.php') ?: []);
foreach ($files as $file) {
    $src = (string)file_get_contents($file);
    if (preg_match_all('/(?:src|href)="[^"]*\?v=<\?php echo time\(\); \?>/', $src, $m)) {
        $failures[] = basename($file) . ' versions ' . count($m[0]) . ' asset URL(s) with time()';
    }
}
// The two editors the ticket named must carry the build version.
foreach (['smack-edit.php' => 'ss-engine-admin-ui.js', 'smack-edit-carousel.php' => 'ss-engine-carousel-edit.js'] as $page => $asset) {
    $src = (string)file_get_contents("$root/$page");
    if (!str_contains($src, $asset . '?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>')) {
        $failures[] = "$page must load $asset with ?v=SNAPSMACK_VERSION_SHORT";
    }
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "admin-scripts-versioned-not-timestamped-regression: OK\n";
// ===== SNAPSMACK EOF =====
