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


// SS-1414 (consolidated from smack-disaster.php in SS-1945). NO API KEY
// REACHES THIS PAGE. SESSION ADMINS ONLY.
//
// smack-disaster.php used to accept the 'suyb' backup key as a Bearer token,
// because core/api-auth.php takes an accepted key type and returns before
// session auth ever runs. That made the KEY PATH MORE PERMISSIVE THAN THE
// BROWSER PATH: a browser needed an admin session (smack-backup.php and
// smack-disaster.php are in the admin-only list, core/auth-smack.php:321),
// while a key needed nothing but the key. With it, an active backup key could
// pull a full Recovery Kit -- the whole database including snap_users password
// hashes and any 2FA secrets, plus media and skin -- and could drive
// import_recovery, which RESTORES over the live site. No role check, and
// csrf_exempt() removed the CSRF token from the import for the key path's sake.
//
// A backup key is now backup-only, which is what its name always promised.
// Backups do not go through this page: SUYB builds its Recovery Kit
// CLIENT-SIDE (tools/smack-up-your-backup/backup_engine.py:1147, "Recovery
// kit built client-side") from the SQL dumps and media it fetches through
// suyb-data.php.
//
// csrf_exempt() IS GONE WITH IT. It existed only so the keyed export could
// work without a session token; with no key path there is nothing to exempt,
// and both the export and the import now carry the token like every other
// admin POST.
require_once 'core/auth-smack.php';

// SS-1945 (C2): smack-backup.php is in core/auth-smack.php's $_smack_exempt
// breach-lockdown allowlist so routine exports stay reachable during a breach.
// Recovery Kit export and import previously lived on smack-disaster.php (not
// exempt), so keep them unavailable during an active SMACKBACK breach lockdown.
$_recovery_kit_breach_locked = false;
try {
    $_sb_breach = $pdo->query(
        "SELECT setting_key, setting_val FROM snap_settings
         WHERE setting_key IN ('smackback_enabled', 'smackback_mode', 'smackback_status')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    if (($_sb_breach['smackback_enabled'] ?? '0') === '1'
        && ($_sb_breach['smackback_status'] ?? 'clean') === 'breach'
        && ($_sb_breach['smackback_mode'] ?? 'lockout') !== 'alert') {
        $_recovery_kit_breach_locked = true;
    }
} catch (PDOException $e) { /* non-fatal */ }

// --- EXPORT & RECOVERY HANDLERS ---
if (isset($_POST['action']) && $_POST['action'] === 'export') {
    $type = $_POST['type'] ?? '';

    // RECOVERY KIT EXPORT: Complete site backup with database, branding, media, and skin.
    if ($type === 'recovery_kit') {
        if ($_recovery_kit_breach_locked) {
            $_export_breach_error = 'Recovery Kit export is unavailable while a SMACKBACK breach lockdown is active. It will return when the breach is cleared.';
        } else {
            require_once 'core/export-engine.php';
            try {
                $exporter = new SnapSmackExport($pdo, __DIR__);
                $kitPath  = $exporter->exportRecoveryKit();

                header('Content-Type: application/x-gzip');
                header('Content-Disposition: attachment; filename="' . basename($kitPath) . '"');
                header('Content-Length: ' . filesize($kitPath));
                readfile($kitPath);
                unlink($kitPath);
                exit;
            } catch (Exception $e) {
                die("RECOVERY_KIT_ERROR: " . $e->getMessage());
            }
        }
    }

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

// --- RECOVERY KIT IMPORT ---
if (isset($_POST['action']) && $_POST['action'] === 'import_recovery') {
    // SECAUDIT 047 wanted the CSRF token on a session import, and had to make it
    // conditional because the keyed export path could not supply one. SS-1414
    // removed that path, so the condition is gone and the token is simply
    // required -- of the export too, via core/auth-smack.php. (The recovery
    // engine also blocks executable and traversal restore targets, so a forged
    // import could not reach RCE even before this.)
    csrf_verify();

    // SS-1430. THE MOST DESTRUCTIVE ACTION IN THE PRODUCT HAD THE WEAKEST GATE.
    // This overwrites the database and the files, and it cannot be undone from
    // here. Until now it asked for a CSRF token -- which every form on this
    // page carries -- and a browser confirm() dialog, which is a line of
    // JavaScript that any client can simply not run. A POST from a script,
    // or a mis-clicked button on a page left open, reached the SQL.
    //
    // Two controls, both enforced HERE on the server, because a control that
    // lives in the form is a suggestion:
    //
    //  1. PASSWORD PLUS TOTP, through the same reauth_verify() every other
    //     consequential action uses (smack-api-keys.php, the fediverse admin
    //     actions, schema sync). Not a new mechanism -- the shared one, so it
    //     inherits the SS-1399 attempt budget and lockout rather than needing
    //     its own.
    //
    //  2. A TYPED CONFIRMATION NAMING THIS SITE. Step-up proves who you are;
    //     it does not prove you meant THIS site. An owner with several
    //     installs open has the same password and the same authenticator for
    //     all of them, so step-up alone cannot stop a kit going into the
    //     wrong one -- and restoring site A's kit over site B is the exact
    //     accident that has no undo. site_url is used rather than site_name
    //     because two installs can share a name and cannot share a URL.
    //
    // Compared with hash_equals on the trimmed value: this is not a secret,
    // but the comparison costs nothing and keeps one habit for all of them.
    require_once 'core/reauth.php';

    // Three-key outcome contract (SS-1427 / SS-1430):
    //   success  bool   true ONLY for a completed import with no errors
    //   refused  bool   true when nothing was attempted (gate/breach/preflight refusal)
    //   errors   array  every reason, printed by both failure branches
    $refuse = static function (string $why): array {
        return [
            'success' => false,
            'refused' => true,
            'errors'  => ['NOTHING WAS RESTORED — ' . $why],
        ];
    };

    if ($_recovery_kit_breach_locked) {
        $import_result = $refuse('Recovery Kit import is unavailable while a SMACKBACK breach lockdown is active. It will return when the breach is cleared.');
    } else {
        $restore_target = '';
        try {
            $target_stmt = $pdo->prepare(
                "SELECT setting_val FROM snap_settings WHERE setting_key = 'site_url' LIMIT 1"
            );
            $target_stmt->execute();
            $restore_target = trim((string)($target_stmt->fetchColumn() ?: ''));
        } catch (PDOException $e) {
            error_log('SnapSmack restore: site_url lookup failed - ' . $e->getMessage());
        }
        $typed_target = trim((string)($_POST['confirm_target'] ?? ''));
        $ra = reauth_verify(
            $pdo,
            (string)($_POST['reauth_password'] ?? ''),
            (string)($_POST['reauth_totp'] ?? '')
        );

        if (!$ra['ok']) {
            $import_result = $refuse($ra['error']);
        } elseif ($restore_target === '') {
            $import_result = $refuse('this install has no site address recorded, so '
                . 'the restore target cannot be confirmed. Set the site address in '
                . 'settings first.');
        } elseif (!hash_equals($restore_target, $typed_target)) {
            $import_result = $refuse('the confirmation did not match this site '
                . 'address exactly. Type it as it appears above.');
        } elseif (empty($_FILES['recovery_file']['tmp_name'])) {
            $import_result = $refuse('no recovery kit was uploaded.');
        } else {
            require_once 'core/recovery-engine.php';
            // SS-1956. The engine prints its progress log as it goes
            // (SnapSmackRecovery::streamProgress). This handler runs before
            // admin-header.php, so those lines used to be the first bytes of
            // the response -- ahead of <html>, outside .main, under the fixed
            // sidebar. Hold them here and print them, unchanged, inside the
            // import result box below. The installer streams inside its own
            // page body and is not affected.
            ob_start();
            try {
                $recovery      = new SnapSmackRecovery($pdo, __DIR__);
                $import_result = $recovery->importRecoveryKit($_FILES['recovery_file']['tmp_name']);
                // SS-1427. Success is COMPLETENESS, not the absence of errors. A
                // missing photograph is not an error, so `empty($errors)` called a
                // restore that left four hundred photographs behind a success.
                // The engine decides this at its step 5 and says so; the page does
                // not re-derive it, and a result that does not claim completeness
                // is not complete.
                $import_result['success'] = (($import_result['complete'] ?? false) === true);
                $import_result['refused'] = !empty($import_result['refused']);
            } catch (Throwable $e) {
                $import_result = $refuse('the import failed: ' . $e->getMessage());
            } finally {
                $import_log = (string)ob_get_clean();
            }
        }
    }
}

$restore_target_display = '';
try {
    $rt = $pdo->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = 'site_url' LIMIT 1");
    $rt->execute();
    $restore_target_display = trim((string)($rt->fetchColumn() ?: ''));
} catch (PDOException $e) {
    $restore_target_display = '';
}

// Load FTP settings for last push information.
$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

$page_title = "Backup & Recovery";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <h2>BACKUP & RECOVERY</h2>

    <?php if (!empty($_export_breach_error)): ?>
    <div class="box">
        <div class="alert">> <?php echo htmlspecialchars($_export_breach_error); ?></div>
    </div>
    <?php endif; ?>

    <?php if (isset($import_result) && is_array($import_result)): ?>
    <div class="box">
        <?php
        // SS-1427 adds a FOURTH outcome, and the wording is the point of it.
        //
        // "The database is back and your photographs are not here yet" is not
        // an error and must not be printed as one. The ordinary kit
        // inventories media rather than carrying it, so on a rebuilt site that
        // is the NORMAL outcome -- and "COMPLETED WITH ERRORS" would teach the
        // owner that the word error means nothing. It is also not a success,
        // which is what it used to render as.
        //
        // So: refused, complete, partial, failed. The partial branch names
        // what is outstanding rather than leaving four counters to be read.
        $__ok      = (($import_result['success'] ?? false) === true);
        $__refused = !empty($import_result['refused']);
        $__remaining = array_values(array_filter((array)($import_result['remaining'] ?? [])));
        // SS-1427, SECOND PASS. Codex's FAIL, and it is the fault this ticket
        // was written to remove, reappearing in the state added to remove it.
        //
        // This used to be (!$__ok && !$__refused && empty($errors)). An
        // unrecognised result -- ['sql_imported' => 0], a shape nobody planned
        // for -- has no success, no refusal and no errors, so it satisfied
        // every term and the page printed SOME FILES ARE NOT HERE YET above
        // the words "Your database is restored. Nothing failed." for an import
        // that reported nothing at all.
        //
        // PARTIAL NOW REQUIRES THE ENGINE TO HAVE SAID WHAT IS OUTSTANDING. An
        // empty remaining list is not a partial recovery; it is an answer
        // nobody gave. The reassuring branch is the one that must be hardest
        // to reach, and it was the easiest.
        $__partial = (!$__ok && !$__refused
                      && empty($import_result['errors'])
                      && $__remaining !== []);
        ?>
        <?php if ($__refused): ?>
            <div class="alert">> NOTHING WAS RESTORED — THIS SITE IS UNCHANGED<br>
                <?php foreach (($import_result['errors'] ?? []) as $err): ?>
                    <?php echo htmlspecialchars($err); ?><br>
                <?php endforeach; ?>
            </div>
        <?php elseif ($__ok): ?>
            <div class="alert">> RECOVERY KIT IMPORTED SUCCESSFULLY<br>
                SQL statements: <?php echo $import_result['sql_imported'] ?? 0; ?><br>
                Files restored: <?php echo $import_result['files_restored'] ?? 0; ?><br>
                Checksums verified: <?php echo $import_result['checksum_ok'] ?? 0; ?><br>
                <?php if (($import_result['checksum_fail'] ?? 0) > 0): ?>
                    Checksum failures: <?php echo $import_result['checksum_fail']; ?><br>
                <?php endif; ?>
                <?php if (($import_result['not_bundled'] ?? 0) > 0): ?>
                    Not bundled (restore via FTP/Cloud): <?php echo $import_result['not_bundled']; ?><br>
                <?php endif; ?>
                <?php if (($import_result['missing'] ?? 0) > 0): ?>
                    Missing files: <?php echo $import_result['missing']; ?><br>
                <?php endif; ?>
            </div>
        <?php elseif ($__partial): ?>
            <div class="alert">> RECOVERY KIT IMPORTED — SOME FILES ARE NOT HERE YET<br>
                Your database is restored. Nothing failed.<br>
                SQL statements: <?php echo $import_result['sql_imported'] ?? 0; ?><br>
                Files restored: <?php echo $import_result['files_restored'] ?? 0; ?><br>
                <?php foreach ($__remaining as $what): ?>
                    STILL TO DO: <?php echo htmlspecialchars($what); ?><br>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="alert">> RECOVERY KIT IMPORT COMPLETED WITH ERRORS<br>
                SQL statements: <?php echo $import_result['sql_imported'] ?? 0; ?><br>
                Files restored: <?php echo $import_result['files_restored'] ?? 0; ?><br>
                <?php if (empty($import_result['errors'])): ?>
                    <?php /* SS-1427: the fail-closed landing place. Reached when
                             the result claims no success, no refusal, no errors
                             and nothing outstanding -- which is not an outcome,
                             it is a missing answer. Saying "nothing failed"
                             here would be inventing reassurance out of
                             silence. */ ?>
                    The import did not report what it did. That is not the same
                    as it having worked.<br>
                    Check this site before you trust it, and keep the
                    pre-restore copy of your database until you have.<br>
                <?php endif; ?>
                <?php foreach (($import_result['errors'] ?? []) as $err): ?>
                    ERROR: <?php echo htmlspecialchars($err); ?><br>
                <?php endforeach; ?>
                <?php foreach ($__remaining as $what): ?>
                    STILL TO DO: <?php echo htmlspecialchars($what); ?><br>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (($import_log ?? '') !== ''): ?>
            <div class="restore-log"><?php echo $import_log; ?></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ============================================================
         RECOVERY KIT & BREAK-GLASS — consolidated from smack-disaster.php
         ============================================================ -->
    <div class="dash-grid mt-30">

        <div class="box box-flex">
            <h3>BREAK-GLASS CARD</h3>
            <p class="skin-desc-text">
                The signed, site-bound, one-use recovery hatch for losing your password,
                authenticator, and recovery codes together. Creating a replacement revokes
                the previous card and requires password-plus-TOTP confirmation.
            </p>
            <a href="smack-break-glass.php" class="btn-smack btn-block">MANAGE BREAK-GLASS CARD</a>
        </div>

        <div class="box box-flex">
            <h3>EXPORT RECOVERY KIT</h3>
            <p class="skin-desc-text">
                Full SQL dump plus a complete file manifest with SHA-256 checksums
                for every media file, branding asset, and skin file. Media files are
                inventoried (path, size, hash) but not bundled — use FTP or Cloud
                Backup to push actual files separately.
            </p>
            <?php if ($_recovery_kit_breach_locked): ?>
                <p class="skin-desc-text"><strong>Unavailable while a SMACKBACK breach lockdown is active.</strong> Returns when the breach is cleared.</p>
            <?php endif; ?>
            <form method="POST">
                <input type="hidden" name="action" value="export">
                <input type="hidden" name="type"   value="recovery_kit">
                <button type="submit" class="btn-smack btn-block">DOWNLOAD RECOVERY KIT</button>
            </form>
        </div>

        <div class="box box-flex">
            <h3>IMPORT RECOVERY KIT</h3>
            <p class="skin-desc-text">
                Upload a previously exported .tar.gz to restore your database
                and verify your file inventory. The SQL dump is imported directly;
                media files listed in the manifest must be restored separately
                via FTP or Cloud Backup.
            </p>
            <?php if ($_recovery_kit_breach_locked): ?>
                <p class="skin-desc-text"><strong>Unavailable while a SMACKBACK breach lockdown is active.</strong> Returns when the breach is cleared.</p>
            <?php endif; ?>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="import_recovery">
                <div class="file-upload-wrapper" onclick="document.getElementById('recovery-input').click()">
                    <div class="file-custom-btn">SELECT FILE</div>
                    <div class="file-name-display" id="recovery-name">SELECT .TAR.GZ FILE</div>
                    <input type="file" name="recovery_file" id="recovery-input" accept=".tar.gz,.gz"
                           class="file-input-hidden"
                           onchange="document.getElementById('recovery-name').innerText = this.files[0].name;">
                </div>
                <label class="skin-desc-text" for="restore-target">
                    TYPE THIS SITE'S ADDRESS TO CONFIRM THE TARGET:
                    <strong><?php echo htmlspecialchars($restore_target_display, ENT_QUOTES); ?></strong>
                </label>
                <input type="text" name="confirm_target" id="restore-target"
                       autocomplete="off" spellcheck="false" required
                       placeholder="<?php echo htmlspecialchars($restore_target_display, ENT_QUOTES); ?>">

                <label class="skin-desc-text" for="restore-pass">ACCOUNT PASSWORD</label>
                <input type="password" name="reauth_password" id="restore-pass"
                       autocomplete="current-password" required>

                <label class="skin-desc-text" for="restore-totp">6-DIGIT AUTHENTICATOR CODE</label>
                <input type="text" name="reauth_totp" id="restore-totp"
                       inputmode="numeric" autocomplete="one-time-code"
                       pattern="[0-9]{6}" maxlength="6" required>

                <button type="submit" class="btn-smack btn-block"
                        onclick="return confirm('This will overwrite your database and files. It cannot be undone from this page. Continue?');">
                    IMPORT RECOVERY KIT
                </button>
            </form>
        </div>

    </div>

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
                <p class="quota-backup-n01">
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
