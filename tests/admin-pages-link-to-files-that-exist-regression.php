<?php
declare(strict_types=1);
/**
 * SS-2000. Changing a password sent the owner to smack-dashboard.php, which does not
 * exist. Every smack-*.php named in a link or a redirect must be in the package.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
$missing = [];
$seen = 0;
foreach (array_merge(glob($root . '/*.php') ?: [], glob($root . '/core/*.php') ?: []) as $file) {
    $code = (string)file_get_contents($file);
    preg_match_all('~(?:Location:\s*|href=["\']|action=["\']|[?:]\s*["\'])/?(smack-[a-z0-9-]+\.php)~i', $code, $found);
    foreach (array_unique($found[1]) as $target) {
        $seen++;
        if (!is_file($root . '/' . $target)) $missing[] = basename($file) . ' -> ' . $target;
    }
}
if ($seen < 100) { echo "FAIL only {$seen} links were read; the pattern has stopped matching\n"; exit(1); }
if ($missing) { echo "FAIL these go to a page that does not exist:\n  " . implode("\n  ", $missing) . "\n"; exit(1); }
echo "PASS {$seen} links and redirects between admin pages all go to a page that exists\n";
// ===== SNAPSMACK EOF =====
