<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/** Match the complete source inventory of an independently published skin. */
function agreed_rules_matches_published_skin(string $dir, array $receipt): bool
{
    // Receipts are checked into the release review after verifying the signed ZIP
    // and its registry source. The gate itself needs no network access.
    if (!preg_match('/^[0-9a-f]{40}$/D', $receipt['source_commit'] ?? '')
        || !preg_match('/^[0-9a-f]{64}$/D', $receipt['package_sha256'] ?? '')
        || !is_array($receipt['files'] ?? null)) {
        return false;
    }
    $dir = rtrim(str_replace('\\', '/', $dir), '/');
    $manifest = json_decode((string)file_get_contents($dir . '/manifest.json'), true);
    if (!is_string($manifest['version'] ?? null) || $manifest['version'] !== ($receipt['version'] ?? null)) {
        return false;
    }

    $actual = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink()) return false;
        $path = str_replace('\\', '/', $file->getPathname());
        $hash = hash_file('sha256', $path);
        if ($hash === false) return false;
        $actual[substr($path, strlen($dir) + 1)] = $hash;
    }
    $expected = $receipt['files'];
    ksort($actual, SORT_STRING);
    ksort($expected, SORT_STRING);
    return $actual === $expected;
}

// ===== SNAPSMACK EOF =====
