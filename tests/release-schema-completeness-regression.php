<?php
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
declare(strict_types=1);

$root = dirname(__DIR__);
$source = file_get_contents($root . '/smack-central/sc-release.php');
$start = strpos($source, 'function sc_audit_schema_completeness(');
$end = strpos($source, "\n}\n", $start);
if ($start === false || $end === false) {
    throw new RuntimeException('Could not extract the Central release audit.');
}
// Load the actual audit without starting the authenticated release page.
eval(substr($source, $start, $end - $start + 2));

$path = tempnam(sys_get_temp_dir(), 'ss1866-');
try {
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not open the audit fixture ZIP.');
    }
    $zip->addFromString('core/example.php', <<<'PHP'
<?php
// Consume the display state from snap_community_block().
/** Fake SQL: SELECT id FROM snap_docblock. */
# Fake SQL: UPDATE snap_line_comment.
$delete = 'DELETE FROM snap_referenced_only_by_delete WHERE id=?';
$query = "SELECT t.id FROM snap_directory_listings t JOIN snap_directory_feed_items f ON f.listing_id=t.id";
$notAnException = "SELECT id FROM snap_directory_other";
$schemaTable = "SELECT id FROM snap_ap_boosts WHERE id=$id";
$here = <<<SQL
SELECT id FROM snap_live_heredoc
SQL;
PHP);
    $zip->addFromString('smack-central/example.php', '<?php $sql = "SELECT id FROM snap_web_packager";');
    if (!$zip->close()) {
        throw new RuntimeException('Could not finish the audit fixture ZIP.');
    }
    $schema = file_get_contents($root . '/database/schema/snapsmack_canonical.sql');
    $audit = sc_audit_schema_completeness($schema, $path);
    $expected = ['snap_directory_other', 'snap_live_heredoc', 'snap_referenced_only_by_delete'];
    if ($audit['missing'] !== $expected) {
        throw new RuntimeException('Unexpected missing tables: ' . json_encode($audit['missing']));
    }
    foreach (['snap_directory_listings', 'snap_directory_feed_items'] as $name) {
        if (preg_match('/CREATE\s+TABLE[^\r\n]+\b' . $name . '\b/i', $schema)) {
            throw new RuntimeException($name . ' must remain directory-role provisioned.');
        }
    }
    echo "PASS: Central detects real SQL references and excludes PHP comments and the two directory-role tables.\n";
} finally {
    unlink($path);
}

// ===== SNAPSMACK EOF =====
