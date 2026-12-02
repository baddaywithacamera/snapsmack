<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * READ-ONLY. Lists posts and pages holding a raw image URL as text, or a plain
 * [img:N] that both the Media Library and the Gallery have. Writes nothing.
 * See finder.php for why these exist.
 *
 *   php tools/raw-image-url-finder/find.php --root=/path/to/install [--json]
 *       uses that install's own core/db.php for the connection
 *   php tools/raw-image-url-finder/find.php --dsn="mysql:host=...;dbname=..." --user=U [--pass=P] [--json]
 *
 * Output lists each affected post, what was found, and a PROPOSED replacement.
 * Nothing is applied. Applying is a separate step, signed off per post.
 */

require __DIR__ . '/finder.php';

$opts = getopt('', ['root:', 'dsn:', 'user:', 'pass:', 'json', 'help']);
if (isset($opts['help']) || (!isset($opts['root']) && !isset($opts['dsn']))) {
    fwrite(STDERR, "usage: php find.php --root=/path/to/install [--json]\n"
        . "       php find.php --dsn=DSN --user=USER [--pass=PASS] [--json]\n"
        . "Read-only. Writes nothing.\n");
    exit(2);
}

if (isset($opts['root'])) {
    $db = rtrim((string)$opts['root'], '/\\') . '/core/db.php';
    if (!is_file($db)) {
        fwrite(STDERR, "No core/db.php under the given root.\n");
        exit(2);
    }
    $pdo = null;
    require $db;                       // an install's db.php defines $pdo
    if (!($pdo instanceof PDO)) {
        fwrite(STDERR, "core/db.php did not provide a PDO connection.\n");
        exit(2);
    }
} else {
    $pdo = new PDO((string)$opts['dsn'], (string)($opts['user'] ?? ''), (string)($opts['pass'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

$result = raw_image_finder_scan_read_only($pdo);

if (isset($opts['json'])) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

$scanned = [];
foreach ($result['scanned'] as $table => $n) $scanned[] = "$n $table";
echo "READ-ONLY scan. Nothing was changed.\n";
echo "Scanned: " . implode(', ', $scanned) . "\n";
echo "Findings: " . count($result['findings']) . "\n\n";
foreach ($result['findings'] as $f) {
    echo strtoupper(str_replace('_', ' ', $f['kind'])) . "  {$f['table']} #{$f['id']}  \"{$f['title']}\"  ({$f['field']})\n";
    echo "  found:    {$f['found']}\n";
    echo "  proposed: " . ($f['proposed'] ?? '(none — a person must decide)') . "\n";
    echo "  note:     {$f['note']}\n\n";
}

// ===== SNAPSMACK EOF =====
