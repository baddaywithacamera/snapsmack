<?php
/**
 * SNAPSMACK - System backup and recovery
 *
 * Comprehensive backup & recovery system with Recovery Kit, SQL extractions,
 * source archival, and integration with FTP remote backup capabilities.
 *
 * This page is RECOVERY. Portable export (WordPress WXR / portable JSON) was
 * removed in 0.7.505 and now runs on the owner's computer via TAKE YOUR SHIT
 * WITH YOU — see core/tyswy-api.php and tools/take-your-shit-with-you/.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';

// --- EXPORT & RECOVERY HANDLERS ---
if (isset($_POST['action']) && $_POST['action'] === 'export') {
    $type = $_POST['type'];

    // SQL EXTRACTION: Processes Full Dumps, Schemas, or User Keys.
    if (in_array($type, ['full', 'schema'])) {
        $site_slug = preg_replace('#^https?://#', '', BASE_URL);
        $site_slug = trim($site_slug, '/');
        $site_slug = preg_replace('/[^a-z0-9\-\.]/i', '-', $site_slug);
        $filename  = "snapsmack_" . $type . "_" . $site_slug . "_" . date('Y-m-d_H-i') . ".sql";
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        // STREAM the dump — do NOT build it all in memory. Previously the whole SQL
        // was concatenated into $output and every table was fetchAll()'d into RAM,
        // then echoed at once: a large database blew the PHP memory_limit and the
        // download failed. Now we kill output buffering, echo straight to the client,
        // and read rows UNBUFFERED so only one row is in memory at a time — memory
        // stays flat no matter how big the database is.
        @set_time_limit(0);
        while (ob_get_level() > 0) { ob_end_clean(); }

        echo "-- SnapSmack Backup Service\n-- Type: " . strtoupper($type) . "\n-- Version: " . SNAPSMACK_VERSION . "\n-- Date: " . date('Y-m-d H:i:s') . "\n\n";
        flush();

        echo "SET FOREIGN_KEY_CHECKS=0;\n\n";

        // Discover all tables dynamically — no hardcoded list that goes stale.
        $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        sort($tables);

        $buffered_query = class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
        foreach ($tables as $table) {
            try {
                $res = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC);
                if (!$res) {
                    echo "-- SKIPPED `{$table}`: SHOW CREATE TABLE returned no result\n\n";
                    continue;
                }
            } catch (PDOException $e) {
                echo "-- SKIPPED `{$table}`: " . $e->getMessage() . "\n\n";
                continue;
            }
            echo "DROP TABLE IF EXISTS `{$table}`;\n" . $res['Create Table'] . ";\n\n";

            if ($type !== 'schema') {
                // Unbuffered result set: rows are pulled one at a time from the server
                // rather than fetchAll()'d into a PHP array. Must be fully consumed
                // before the next query on this connection, which the loop does.
                $pdo->setAttribute($buffered_query, false);
                $stmt = $pdo->query("SELECT * FROM `{$table}`");
                $n = 0;
                foreach ($stmt as $row) {
                    $keys = array_map(fn($k) => "`{$k}`", array_keys($row));
                    $vals = array_map(fn($v) => $v === null ? "NULL" : $pdo->quote($v), array_values($row));
                    echo "INSERT INTO `{$table}` (" . implode(', ', $keys) . ") VALUES (" . implode(', ', $vals) . ");\n";
                    if ((++$n % 1000) === 0) { flush(); }   // push to client, keep the output buffer from growing
                }
                $stmt->closeCursor();
                $pdo->setAttribute($buffered_query, true);
                echo "\n";
                flush();
            }
        }
        echo "SET FOREIGN_KEY_CHECKS=1;\n";
        exit;
    }

    // SOURCE ARCHIVE: Bundles logic and design files while excluding heavy media.
    if ($type === 'source') {
        $filename = "snapsmack_source_" . date('Y-m-d_H-i') . ".tar";
        $tempPath = sys_get_temp_dir() . '/' . $filename;

        try {
            $a = new PharData($tempPath);
            $rootPath = realpath(__DIR__);
            $media_dirs = ['assets/img', 'media', 'uploads', 'img_uploads', 'skins'];
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($rootPath, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($files as $name => $file) {
                if ($file->isDir()) continue;

                $filePath = $file->getRealPath();
                $relativePath = substr($filePath, strlen($rootPath) + 1);
                $relativePath = str_replace('\\', '/', $relativePath);

                $isMedia = false;
                foreach ($media_dirs as $dir) {
                    if (strpos($relativePath, $dir . '/') === 0) {
                        $isMedia = true;
                        break;
                    }
                }
                if (!$isMedia && !str_contains($relativePath, '.tar')) {
                    $a->addFile($filePath, $relativePath);
                }
            }

            // Compress to GZ format and finalize stream.
            $gzPath = $a->compress(Phar::GZ)->getPath();

            unset($a);
            unlink($tempPath);
            header('Content-Type: application/x-gzip');
            header('Content-Disposition: attachment; filename="' . basename($gzPath) . '"');
            header('Content-Length: ' . filesize($gzPath));
            readfile($gzPath);
            unlink($gzPath);
            exit;

        } catch (Exception $e) {
            die("RECOVERY_ENGINE_CRITICAL: " . $e->getMessage());
        }
    }

    // PORTABLE EXPORT ('wxr' / 'json_export') was REMOVED in 0.7.505.
    // Both built a whole-site export inside one PHP request. Portable export now
    // runs on your computer — TAKE YOUR SHIT WITH YOU, see the card below.
    // Anything still posting the old types falls through to the page rather than
    // downloading a truncated file that looks like a successful export.
}

// Load FTP settings for last push information.
$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

$page_title = "Backup & Recovery";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <h2>BACKUP & RECOVERY</h2>

    <!-- ============================================================
         ROUTINE BACKUPS — Full SQL dump + Schema only
         ============================================================ -->
    <div class="dash-grid dash-grid-2 mt-30">
        <div class="box box-flex">
            <h3>FULL SQL DUMP</h3>
            <p class="skin-desc-text">Complete database export — structure and all content. Standard backup for site migrations.</p>
            <form method="POST">
                <input type="hidden" name="action" value="export">
                <input type="hidden" name="type" value="full">
                <button type="submit" class="btn-smack btn-block">DOWNLOAD</button>
            </form>
        </div>
        <div class="box box-flex">
            <h3>SCHEMA ONLY</h3>
            <p class="skin-desc-text">Table structure with no data. Used for system updates, cloning the engine, or debugging.</p>
            <form method="POST">
                <input type="hidden" name="action" value="export">
                <input type="hidden" name="type" value="schema">
                <button type="submit" class="btn-smack btn-block">DOWNLOAD</button>
            </form>
        </div>
    </div>

    <!-- ============================================================
         PORTABLE EXPORT — moved off the server in 0.7.505
         ============================================================ -->
    <div class="box mt-30">
        <h3>TAKE YOUR SHIT WITH YOU</h3>
        <p class="skin-desc-text">
            Complete portable export now runs on your computer so a large archive
            cannot flatten your web server. It downloads every image and every
            scrap of portable data, writes readable JSON beside the photographs,
            checks that nothing went missing, and can build a WordPress import
            package on the way out. Free desktop tool.
        </p>
        <p class="skin-desc-text">
            You will need a read-only export key: make one in
            <a href="smack-api-keys.php">API Keys</a> and choose
            <strong>TYSWY</strong>. It cannot write anything to this site.
        </p>
        <a href="smack-tools.php" class="btn-smack btn-block">GET THE TOOL</a>
    </div>

    <!-- ============================================================
         SYSTEM TOOLS — Integrity check + Source archive
         ============================================================ -->
    <div class="dash-grid dash-grid-2 mt-30">
        <div class="box box-flex">
            <h3>VERIFY INTEGRITY</h3>
            <p class="skin-desc-text">Spot-checks files against stored SHA-256 checksums. Lightweight — no full filesystem walk.</p>
            <a href="smack-verify.php" class="btn-smack btn-block">RUN CHECK</a>
        </div>
        <div class="box box-flex">
            <h3>SOURCE ARCHIVE</h3>
            <p class="skin-desc-text">PHP and CSS logic only — no media. Lightweight code-only snapshot for version control.</p>
            <form method="POST">
                <input type="hidden" name="action" value="export">
                <input type="hidden" name="type" value="source">
                <button type="submit" class="btn-smack btn-block">DOWNLOAD</button>
            </form>
        </div>
    </div>

    <!-- ============================================================
         REMOTE PUSH — FTP + Cloud in one row
         ============================================================ -->
    <div class="dash-grid dash-grid-2 mt-30">
        <div class="box box-flex">
            <h3>FTP BACKUP</h3>
            <p class="skin-desc-text">Push recovery kits or images to a remote FTP server. Configure credentials, test connection, and push on demand.</p>
            <a href="smack-ftp.php" class="btn-smack btn-block">CONFIGURE FTP</a>
            <?php if (!empty($settings['ftp_last_push'])): ?>
                <p style="margin-top: 15px; font-size: 12px; color: var(--text-muted, #888);">
                    Last: <?php echo htmlspecialchars($settings['ftp_last_push']); ?>
                    <?php if (!empty($settings['ftp_last_status'])): ?>
                        — <?php echo htmlspecialchars($settings['ftp_last_status']); ?>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
        </div>

        <div class="box box-flex">
            <h3>CLOUD BACKUP</h3>
            <p class="skin-desc-text">Pushing backups to the cloud <em>from the web host</em> has been removed for security: a broad cloud permission (and its token) stored on a shared server is an attack surface a compromised host could use to wipe your backups. Push to your own Google Drive with the <strong>SUYB</strong> desktop tool instead — your credentials stay on your machine — or download / FTP the backup directly from the box above.</p>
        </div>
    </div>
</div>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
