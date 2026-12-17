<?php
/**
 * SNAPSMACK - SUYB Export Endpoint
 *
 * Serves database dumps, schema exports, and recovery kits to Smack Up
 * Your Backup over an authenticated admin session. SUYB calls this
 * endpoint instead of needing direct database access.
 *
 * Authentication: standard session cookie (same as all admin pages).
 * Method: GET
 *
 * Query parameters:
 *   type=schema   — DDL only (CREATE TABLE statements for all snap_* tables)
 *   type=full     — Full SQL dump (schema + all data)  [default]
 *   type=kit      — Recovery kit (.tar.gz with manifest + SQL dump)
 *   type=inventory — File inventory JSON (paths + sizes, NO hashing) for SUYB
 *                    client-side manifest/kit generation (Windows/Linux path)
 *   type=file      — Stream ONE inventoried media/asset file (param: path=) so SUYB
 *                    can pull the media library over HTTP with NO FTP/SFTP creds.
 *                    Path-safe: only files under media_assets/, img_uploads/, uploads/, skins/,
 *                    assets/img/ are served (string + realpath containment checks).
 *
 * Response:
 *   type=schema|full      → Content-Type: application/sql, streamed as download
 *   type=kit              → Content-Type: application/x-gzip, streamed as download
 *   type=file             → Content-Type: application/octet-stream, streamed
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// CSRF: this endpoint legitimately accepts POST without a session-tied
// CSRF token (pre-auth flow / tool API authentication). Mark exempt
// before auth.php's auto-validator fires.
require_once __DIR__ . '/core/csrf.php';
csrf_exempt();

// SUYB scoped key (see suyb-data.php). Additive — legacy auth still works.
$GLOBALS['SNAP_API_KEY_TYPES'] = ['suyb'];
require_once 'core/api-auth.php';
require_once 'core/export-engine.php';

$type = $_GET['type'] ?? 'full';

if (!in_array($type, ['schema', 'full', 'kit', 'inventory', 'file'], true)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Invalid type. Use: schema, full, kit, inventory, or file']);
    exit;
}

// type=file — stream ONE inventoried media/asset file over HTTP, so SUYB can pull
// the media library without FTP/SFTP credentials (the friction on a 24-site fleet).
// Authenticated above by the 'suyb' scoped key. Path-safe: only files under the
// inventory roots may be served, checked BOTH as a string prefix (fast reject) AND by
// realpath containment (defends against `..` and symlinks). Served as octet-stream so a
// planted .html/.svg can never execute in a browser.
if ($type === 'file') {
    $rel = (string)($_GET['path'] ?? '');
    $rel = str_replace('\\', '/', $rel);
    // Fast structural rejects: empty, null byte, traversal, or an absolute/drive/UNC path.
    if ($rel === '' || strpos($rel, "\0") !== false || strpos($rel, '..') !== false
        || preg_match('#^([A-Za-z]:|/|//)#', $rel)) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Invalid path']);
        exit;
    }
    // The only roots the inventory exposes (see core/export-engine.php).
    $allowed = ['media_assets', 'img_uploads', 'uploads', 'skins', 'assets/img'];
    $prefixOk = false;
    foreach ($allowed as $root) {
        if ($rel === $root || strpos($rel, $root . '/') === 0) { $prefixOk = true; break; }
    }
    if (!$prefixOk) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Path is not inside a backup directory']);
        exit;
    }
    $full = realpath(__DIR__ . '/' . $rel);
    if ($full === false || !is_file($full)) {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'File not found']);
        exit;
    }
    // realpath containment: the resolved file must still sit under an allowed root
    // (a symlink could otherwise point out of the backup tree).
    $inside = false;
    foreach ($allowed as $root) {
        $rootReal = realpath(__DIR__ . '/' . $root);
        if ($rootReal !== false && strpos($full, $rootReal . DIRECTORY_SEPARATOR) === 0) {
            $inside = true; break;
        }
    }
    if (!$inside) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Path escapes the backup root']);
        exit;
    }
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($full));
    @set_time_limit(0);
    while (ob_get_level() > 0) { ob_end_flush(); }
    readfile($full);
    exit;
}

$exporter = new SnapSmackExport($pdo, __DIR__);

// Load settings for filename
$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")
                ->fetchAll(PDO::FETCH_KEY_PAIR);
$siteName = $settings['site_name'] ?? '';
$siteSlug = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim($siteName));
$siteSlug = trim($siteSlug, '_') ?: 'snapsmack';
$timestamp = date('Y-m-d_H-i');

if ($type === 'inventory') {
    // Lightweight manifest for SUYB client-side kit generation: file list with
    // restore paths + sizes (NO server-side hashing), plus metadata, stats, and
    // the database image map. The client computes checksums as it downloads each
    // file over FTP and builds the manifest/kit itself. This keeps the hashing
    // load off the server — the whole point of the tool.
    try {
        $manifest = $exporter->exportInventory();
    } catch (Exception $e) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Inventory failed: ' . $e->getMessage()]);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'manifest' => $manifest], JSON_UNESCAPED_SLASHES);
    exit;
}

if ($type === 'kit') {
    // SS-1414. A BACKUP KEY DOES NOT GET THE SERVER-BUILT RECOVERY KIT.
    //
    // Muse's finding named smack-disaster.php, and that page now takes no key
    // at all. Sweeping every keyed endpoint for the same two entry points --
    // which is the rule for a shared fault -- turned this one up as well, and
    // it was not in the report.
    //
    // BE PRECISE ABOUT WHAT THIS DOES AND DOES NOT CLOSE. type=full on this
    // same endpoint hands a backup key the entire database, snap_users
    // password hashes included, and it MUST: that dump IS the backup, and
    // removing it would stop the fleet backing up. So a backup key can still
    // read everything. What it no longer gets is a second, server-assembled
    // route to the same data plus media and skin in one file -- and SUYB never
    // used this one: it asks for type=full, schema, inventory and file, and
    // builds the kit itself (backup_engine.py, "Recovery kit built
    // client-side"). An admin in a browser still gets type=kit.
    //
    // The boundary that actually matters for a backup key is that it cannot
    // RESTORE. That was the keyed import on smack-disaster.php, and it is gone.
    if (defined('SNAP_API_AUTH')) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' =>
            'A backup key cannot request a server-built recovery kit. '
            . 'Use type=full with type=inventory and type=file, which is what '
            . 'the backup tool does, or sign in as an administrator.']);
        exit;
    }

    // Full recovery kit — .tar.gz with manifest + SQL
    try {
        $kitPath = $exporter->exportRecoveryKit();
    } catch (Exception $e) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Kit generation failed: ' . $e->getMessage()]);
        exit;
    }

    $filename = "{$siteSlug}_{$timestamp}.tar.gz";
    header('Content-Type: application/x-gzip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($kitPath));
    readfile($kitPath);
    @unlink($kitPath);
    exit;
}

// SQL dump — schema or full. STREAMED so a large DB never has to fit in
// memory at once (building the whole dump into a string 500'd/OOM'd on big sites).
$filename = "{$siteSlug}_{$type}_{$timestamp}.sql";
header('Content-Type: application/sql; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
@set_time_limit(0);
while (ob_get_level() > 0) { ob_end_flush(); }
$exporter->streamSqlDump($type);
exit;
// ===== SNAPSMACK EOF =====
