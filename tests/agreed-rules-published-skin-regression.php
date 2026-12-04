<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

require_once __DIR__ . '/fixtures/published-skin-content.inc';

$dir = sys_get_temp_dir() . '/snap-published-skin-' . bin2hex(random_bytes(8));
mkdir($dir);
$failures = 0;
$check = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    if (!$ok) $failures++;
};

try {
    $manifest = '{"version":"0.7.37"}';
    $css = 'body { color: #111; }';
    file_put_contents($dir . '/manifest.json', $manifest);
    file_put_contents($dir . '/style.css', $css);
    $receipt = [
        'version' => '0.7.37',
        'source_commit' => str_repeat('a', 40),
        'package_sha256' => str_repeat('b', 64),
        'files' => [
            'manifest.json' => hash('sha256', $manifest),
            'style.css' => hash('sha256', $css),
        ],
    ];
    $check(agreed_rules_matches_published_skin($dir, $receipt),
        'Already-published source with a matching manifest version passes without a bump.');
    file_put_contents($dir . '/style.css', str_replace('#111', '#112', $css));
    $check(!agreed_rules_matches_published_skin($dir, $receipt),
        'A one-byte content change at the same manifest version is refused.');
    file_put_contents($dir . '/style.css', $css);
    file_put_contents($dir . '/extra.css', $css);
    $check(!agreed_rules_matches_published_skin($dir, $receipt),
        'An extra source file is refused even when all recorded files match.');
    unlink($dir . '/extra.css');
    $check(!agreed_rules_matches_published_skin($dir, array_replace($receipt, ['version' => '0.7.38'])),
        'A receipt for another published version is refused.');
} finally {
    foreach (glob($dir . '/*') ?: [] as $path) unlink($path);
    rmdir($dir);
}

exit($failures > 0 ? 1 : 0);

// ===== SNAPSMACK EOF =====
