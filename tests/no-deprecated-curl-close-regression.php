<?php
// SNAPSMACK_EOF_HEADER
// ===== SNAPSMACK EOF ===== follows the last assertion.

declare(strict_types=1);

// SnapSmack requires PHP 8.3. curl_close() has no effect on PHP 8 and
// emits a deprecation warning on PHP 8.5, including inside HTTP responses.
$root = dirname(__DIR__);
$files = glob($root . '/*.php') ?: [];
foreach (['assets', 'core', 'skins', 'smack-central'] as $directory) {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($entries as $entry) {
        if ($entry->isFile() && $entry->getExtension() === 'php') {
            $files[] = $entry->getPathname();
        }
    }
}

$failures = [];
foreach ($files as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Cannot read ' . $file);
    }
    foreach (PhpToken::tokenize($source) as $token) {
        if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && strcasecmp(ltrim($token->text, "\\"), 'curl_close') === 0) {
            $failures[] = substr($file, strlen($root) + 1) . ':' . $token->line;
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, "Deprecated curl_close() in shipped PHP:\n" . implode("\n", $failures) . "\n");
    exit(1);
}
echo 'PASS: no deprecated curl_close() in ' . count($files) . " shipped PHP files.\n";
// ===== SNAPSMACK EOF =====
