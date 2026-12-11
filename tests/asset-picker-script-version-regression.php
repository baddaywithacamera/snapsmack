<?php
// SS-1731: every admin page that loads the Media Library picker script must
// carry the release version in its URL, as its neighbouring admin scripts do.
// Without it a browser keeps the old picker after a core update. Longform and
// Static Pages loaded it bare.

$root = dirname(__DIR__);
$failures = [];
$found = 0;
$needle = 'assets/js/smack-asset-picker' . '.js';

foreach (glob($root . '/smack-*.php') as $file) {
    $src = file_get_contents($file);
    if ($src === false) {
        $failures[] = 'Could not read ' . basename($file);
        continue;
    }
    if (!preg_match_all('/<script\b[^>]*\bsrc="([^"]*)"/i', $src, $m)) {
        continue;
    }
    foreach ($m[1] as $url) {
        if (!str_contains($url, $needle)) {
            continue;
        }
        $found++;
        if (!str_contains($url, '?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>')) {
            $failures[] = basename($file) . ' loads the picker without the release version: ' . $url;
        }
    }
}

foreach (['smack-pages.php', 'smack-post-long.php'] as $page) {
    if (!str_contains((string)file_get_contents($root . '/' . $page), $needle)) {
        $failures[] = $page . ' no longer loads the picker; update this test';
    }
}
if ($found < 5) {
    $failures[] = "Expected at least 5 picker script tags, found $found";
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo "asset-picker-script-version-regression: OK ($found script tags)\n";
// ===== SNAPSMACK EOF =====
