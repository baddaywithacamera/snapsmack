<?php
/**
 * SNAPSMACK - Recovery Engine
 *
 * Handles site restoration from a SQL dump and image files. Used by the
 * installer's recovery mode. Can relocate images from a flat recovery
 * directory to the correct img_uploads/YYYY/MM/ structure, regenerate
 * missing thumbnails, compute checksums, and restore branding assets.
 *
 * No external dependencies — vanilla PHP 8.3+ with GD.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


class SnapSmackRecovery {

    private PDO $pdo;
    private string $baseDir;

    public function __construct(PDO $pdo, string $baseDir) {
        $this->pdo = $pdo;
        $this->baseDir = rtrim($baseDir, '/');
    }

    // =================================================================
    // PRE-RESTORE SNAPSHOT (SS-1425)
    // =================================================================

    /**
     * Take a snapshot of the live database before anything is overwritten.
     *
     * WHY THERE IS NO TRANSACTION HERE, so nobody adds one later thinking it
     * was an oversight. The obvious fix for "a failed restore leaves a mixed
     * old-and-new database" is to wrap importSqlDump() in beginTransaction()
     * and rollBack(). It would roll back NOTHING. The kit's dump carries DDL
     * -- core/export-engine.php:458 writes DROP TABLE IF EXISTS and the output
     * of SHOW CREATE TABLE for every table -- and in MySQL and MariaDB a DDL
     * statement causes an IMPLICIT COMMIT. Every DROP TABLE in that dump
     * commits the transaction out from under you, so a failure half way
     * through leaves exactly the mixed state the ticket describes, while the
     * code reads as if it were protected. That is worse than the honest
     * position, which is: there is no rollback, so take a copy first.
     *
     * A staged swap -- import into a temp schema and rename the tables in -- is
     * the genuinely atomic option. It is a much larger change, it is not this
     * ticket, and it is filed as a WANTED follow-up.
     *
     * FAIL CLOSED. The caller must refuse the restore if this returns an
     * error. A restore with no way back is the fault being repaired, so "could
     * not take a copy" has to stop the operation, not sit as a warning above
     * it.
     *
     * @return array{file: ?string, bytes: int, pruned: int, error: ?string}
     */
    public function snapshotBeforeRestore(): array {
        $out = ['file' => null, 'bytes' => 0, 'pruned' => 0, 'error' => null];

        require_once __DIR__ . '/db-dump.php';
        if (!function_exists('snap_dump_database')) {
            $out['error'] = 'The database dumper is unavailable, so no pre-restore '
                . 'copy can be taken. Refusing to overwrite this site with no way back.';
            return $out;
        }

        // The same directory the updater's pre-update dumps go to, so there is
        // one place an owner looks for "the copy from before", and one deny
        // rule covering both.
        $dir = defined('UPDATER_BACKUP_DIR')
            ? UPDATER_BACKUP_DIR
            : $this->baseDir . '/backups';

        $secure = snap_backup_dir_secure($dir);
        if ($secure === null) {
            $out['error'] = 'Could not create or write to ' . $dir . ', so no '
                . 'pre-restore copy can be taken. Refusing to overwrite this site '
                . 'with no way back.';
            return $out;
        }

        // .sql ON PURPOSE. The root .htaccess install.php:1723 writes denies
        // *.sql by extension, and that is what has been protecting the
        // updater's unredacted pre-update dumps all along. A snapshot named
        // anything else would sit in the webroot uncovered.
        $version = defined('SNAPSMACK_VERSION_SHORT') ? (string)SNAPSMACK_VERSION_SHORT : 'unknown';
        $safe    = preg_replace('/[^a-zA-Z0-9._-]/', '', $version);
        $file    = $secure . '/pre-restore_' . $safe . '_' . date('Y-m-d_H-i-s') . '.sql';

        $error = '';
        $bytes = snap_dump_database($this->pdo, $file, 'pre-restore DB snapshot', $error);
        if ($bytes === false) {
            $out['error'] = 'The pre-restore copy of this database could not be '
                . 'written: ' . $error . '. Refusing to overwrite this site with no '
                . 'way back.';
            return $out;
        }

        $out['file']   = $file;
        $out['bytes']  = $bytes;
        $out['pruned'] = snap_prune_dumps($secure, 'pre-restore_', 3);
        return $out;
    }

    // =================================================================
    // SQL DUMP IMPORT
    // =================================================================

    /**
     * Imports a SQL dump file line-by-line, executing each statement.
     * Handles multi-line statements terminated by semicolons.
     *
     * @return array{imported: int, errors: string[]}
     */
    public function importSqlDump(string $filePath): array {
        $imported = 0;
        $errors = [];
        $buffer = '';
        $in_block_comment = false;

        $handle = fopen($filePath, 'r');
        if (!$handle) {
            return ['imported' => 0, 'errors' => ['Could not open SQL file.']];
        }

        try {
            $this->invalidateAlertReportingKey();
        } catch (PDOException $e) {
            fclose($handle);
            return ['imported' => 0, 'errors' => ['Could not invalidate the alert reporting key before recovery.']];
        }

        while (($line = fgets($handle)) !== false) {
            $trimmed = trim($line);

            // Handle multi-line block comments
            if ($in_block_comment) {
                if (str_contains($trimmed, '*/')) {
                    $in_block_comment = false;
                }
                continue;
            }

            // Skip single-line comments and empty lines
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }

            // Start of block comment
            if (str_starts_with($trimmed, '/*')) {
                if (!str_contains($trimmed, '*/')) {
                    $in_block_comment = true;
                }
                continue;
            }

            $buffer .= $line;

            // Execute when we hit a semicolon at the end of a line
            if (str_ends_with($trimmed, ';')) {
                try {
                    $this->pdo->exec($buffer);
                    $imported++;
                } catch (PDOException $e) {
                    // Skip "table already exists" errors during recovery
                    if (strpos($e->getMessage(), 'already exists') === false) {
                        $errors[] = substr($buffer, 0, 80) . '... → ' . $e->getMessage();
                    }
                }
                $buffer = '';
            }
        }

        fclose($handle);

        // SS-1417: a dump written by an older build carries the public literal
        // __REDACTED__ in the fleet key columns, and importSqlDump() execs the
        // dump verbatim, so the literal lands in an active node row. Fixing the
        // export side does nothing for dumps already written to disk, and those
        // are exactly the ones a recovery restores. Clear them here.
        $cleared = $this->clearRedactedCredentials();
        $this->invalidateAlertReportingKey();

        return ['imported' => $imported, 'errors' => $errors, 'cleared_placeholders' => $cleared];
    }

    /** A restored installation needs a newly approved reporting key. */
    private function invalidateAlertReportingKey(): void {
        try {
            $this->pdo->exec("DELETE FROM snap_settings WHERE setting_key = 'network_alert_reporting_key'");
        } catch (PDOException $e) {
            // A fresh or partial database can legitimately have no settings table.
            if ($e->getCode() !== '42S02' && !str_contains($e->getMessage(), 'no such table: snap_settings')) {
                throw $e;
            }
        }
    }

    /**
     * Replace restored redaction placeholders with empty values.
     *
     * Empty is the honest state: the credential was stripped at export and has
     * not been re-provisioned yet. The literal is NOT honest — it reads as a
     * configured key and, before SS-1417 hardened the gates, authenticated as
     * one. Returns the number of rows cleared, per table, for the restore log.
     *
     * Each statement is guarded: a partially migrated site may not have every
     * column, and a recovery must not abort because one is absent.
     */
    private function clearRedactedCredentials(): array {
        // Upper-cased here because the statements below compare UPPER(col)
        // against it. Writing the literal in upper case would work today
        // and break silently the first time somebody re-cases it.
        $marker  = strtoupper('__REDACTED__');
        $cleared = [];

        foreach (['api_key_local', 'api_key_remote', 'api_key_backup'] as $col) {
            try {
                // UPPER() on both sides: SS-1424. A dump can carry any
                // casing of the marker, and SQLite compares case-sensitively
                // where MariaDB does not, so an exact match would clear the
                // variants on a live site and leave them on a restore run
                // anywhere else. Normalise and the two behave alike.
                $st = $this->pdo->prepare(
                    "UPDATE snap_multisite_nodes SET {$col} = '' WHERE UPPER({$col}) = ?"
                );
                $st->execute([$marker]);
                if ($st->rowCount() > 0) $cleared['snap_multisite_nodes.' . $col] = $st->rowCount();
            } catch (PDOException $e) {
                // Column or table absent on this install — nothing to clear.
            }
        }

        try {
            $st = $this->pdo->prepare(
                "UPDATE snap_settings SET setting_val = '' WHERE UPPER(setting_val) = ?"
            );
            $st->execute([$marker]);
            if ($st->rowCount() > 0) $cleared['snap_settings.setting_val'] = $st->rowCount();
        } catch (PDOException $e) {
            // Table absent — nothing to clear.
        }

        return $cleared;
    }

    // =================================================================
    // PATH CONTAINMENT -- SECAUDIT 047, SS-1426/1431
    //
    // SPLIT OUT OF claude/ss1433-kit-account-credentials FOR 1009D on the PM's
    // instruction. That branch also changes what a recovery kit CONTAINS, which
    // is waiting on an owner decision about second factors; this carries only
    // the containment repair, which waits on nothing.
    //
    // WHAT WAS WRONG ON THIS LINE OF DEVELOPMENT, measured on dev before any
    // change and worse than the audit finding said:
    //
    //   restoreImages()    took img_file straight from the database onto
    //                      baseDir with NO check of any kind -- no "..", no
    //                      absolute path, no NUL, no containment -- then
    //                      mkdir -p and copy. On the admin kit-import path
    //                      those rows come from the kit's own SQL dump, so the
    //                      value is attacker controlled.
    //   restoreBranding()  the same, for three settings values.
    //   the manifest phase HAD a containment check and it FAILED OPEN: it was
    //                      wrapped in `if (realpath(dirname(...)) !== false)`,
    //                      and realpath() returns false for a directory that
    //                      does not exist yet, so restoring into a directory
    //                      the kit is about to create skipped the check
    //                      entirely. Codex proved the escape on 63fb53d1.
    //
    // ONE IMPLEMENTATION, THREE CALLERS. The hole existed twice over because
    // the second guard was written by copying the first, so repairing one left
    // the other holding it. Everything now walks through pathStaysInsideBase().
    // =================================================================

    /**
     * Is this database-supplied relative path safe to write inside baseDir?
     *
     * CODEX'S SS-1426/1431 FAIL, AND THE FAULT IS MINE. restoreImages(),
     * restoreMediaAssets() and restoreBranding() have always joined
     * baseDir . '/' . <value from the database> and copied, with no
     * containment check. That was survivable while their ONLY caller was
     * install.php, where the rows come from a fresh install.
     *
     * I wired all three into the kit-import path. The rows then come from the
     * KIT'S OWN SQL DUMP, which is attacker-controlled. Codex proved it: a
     * snap_images.img_file of "../escaped.php" plus a matching file beside the
     * manifest writes a PHP file OUTSIDE the site root and reports
     * restored: 1 with no errors. I reproduced it before changing anything.
     *
     * I took a helper that was safe in its context and made it unsafe by
     * handing it hostile input -- and I did it four lines from the manifest
     * phase's own SECAUDIT 047 containment check, which I had read and quoted
     * while studying that code. Seeing a guard is not the same as noticing it
     * is missing next door.
     *
     * THE RULES ARE THE MANIFEST PHASE'S, deliberately, rather than a second
     * opinion about what is dangerous: no empty value, no NUL, no "..", no
     * absolute or drive-lettered path, no dotfile, no executable extension in
     * ANY dot-separated token, and the resolved parent directory must sit
     * under baseDir -- which is what catches a symlink the string tests miss.
     *
     * @param string $rel the stored relative path
     * @param string $why set to a reason when the answer is false
     */
    private function safeRelativeTarget(string $rel, string &$why = ''): bool {
        $why = '';
        $norm = str_replace('\\', '/', trim($rel));
        if ($norm === '') { $why = 'empty path'; return false; }
        if (strpos($norm, "\0") !== false) { $why = 'NUL byte in path'; return false; }
        if (strpos($norm, '..') !== false) { $why = 'parent-directory traversal'; return false; }
        if ($norm[0] === '/' || preg_match('#^[a-zA-Z]:#', $norm)) {
            $why = 'absolute path'; return false;
        }

        $baseName = strtolower(basename($norm));
        if ($baseName === '' || $baseName[0] === '.') { $why = 'dotfile'; return false; }

        // EVERY dot-separated token, not just the final extension: Apache's
        // AddHandler matches ".php" anywhere in the name, so "shell.php.jpg"
        // would otherwise execute. Same list as the manifest phase.
        $blockedExt = ['php','php3','php4','php5','php7','php8','phtml','pht',
                       'phar','phps','cgi','pl','asp','aspx','jsp','sh','htaccess'];
        if (array_intersect(explode('.', $baseName), $blockedExt)) {
            $why = 'executable file extension'; return false;
        }

        // Defence in depth, and the part with the teeth. None of the string
        // tests above can see a symbolic link or a Windows junction: an
        // ancestor directory inside the site can point anywhere on the disk,
        // and "link/new/proof.jpg" escapes without containing one "..".
        //
        // THE COMMENT THAT USED TO BE HERE WAS WRONG, and Codex proved it on
        // 63fb53d1. It said a path whose parent does not exist yet cannot
        // escape because ".." is refused. With "link" an existing junction to
        // a sibling directory and "link/new" not yet created,
        // realpath(dirname(...)) returned false, so the whole check was
        // SKIPPED, restoreImages() created "new" THROUGH the junction and
        // copied the file outside the site: restored 1, blocked 0, errors
        // none. I reproduced that before changing anything, and the
        // reproduction is in the regression.
        //
        // The repair is to stop asking about the parent and walk the path:
        // every component that already exists must resolve back inside
        // baseDir. The first component that does not exist ends the walk,
        // because nothing beneath a directory that is not there can exist.
        //
        // The walk itself is in pathStaysInsideBase(), because the manifest
        // phase needs the identical check and HAVING TWO COPIES IS WHAT CAUSED
        // THIS. I wrote this helper by copying the manifest phase's guard, so
        // I copied its bug too, and repairing one left the other holding the
        // same hole. One implementation, SEVEN callers on this line of
        // development: restoreImages(), restoreMediaAssets(), restoreBranding(),
        // restoreSkinImages() (SS-2042), regenerateAndChecksum() and the kit
        // import's read-only inventory check (step 4b, SS-1426/1427) through
        // safeRelativeTarget(), plus the manifest phase calling
        // pathStaysInsideBase() directly.
        //
        // THIS COMMENT HAS NOW BEEN WRONG TWICE, WHICH IS THE POINT OF IT. The
        // branch this was split out of said TWO, because its media phase was
        // one function. I corrected it to THREE, then added the guards to
        // restoreMediaAssets() and regenerateAndChecksum() and did not come
        // back to it -- so it shipped naming three of five, in the very commit
        // whose message says a comment that miscounts its own callers is how
        // the second copy got missed. Muse caught it on review. It went from
        // six to seven with restoreSkinImages() (SS-2042), and Muse caught that
        // this line had not moved with it. If you add an eighth caller, change
        // this line in the same edit, and the count in
        // tests/recovery-restore-paths-cannot-escape-regression.php.
        return $this->pathStaysInsideBase($norm, $why);
    }

    /**
     * Is this relative path contained inside baseDir once the filesystem has
     * had its say?
     *
     * THE ONLY CONTAINMENT CHECK IN THIS FILE. Both the media phase
     * (safeRelativeTarget) and the manifest phase call it. It assumes the
     * caller has already run the string tests -- no "..", no absolute path, no
     * NUL -- and answers the one question those cannot: where does this
     * actually land.
     *
     * None of the string tests can see a symbolic link or a Windows junction.
     * An ancestor directory inside the site can point anywhere on the disk,
     * and "link/new/proof.jpg" escapes without containing one "..". That is
     * not hypothetical for a host either: moving a media directory onto a
     * bigger volume with a link is an ordinary hosting arrangement.
     *
     * WHAT THE OLD CHECK DID, in both copies: realpath(dirname($target)),
     * skipped when that returned false. With "link" an existing junction and
     * "link/new" not yet created, realpath() returns false, so the check was
     * SKIPPED -- not failed, skipped -- and the copy then created the missing
     * directory THROUGH the link and wrote outside the site. Measured both
     * times before changing anything: the media phase reported restored 1,
     * blocked 0, errors none; the manifest phase reported files_restored 1
     * with nothing blocked. Codex found the first; I found the second while
     * auditing my own repair.
     *
     * SO IT WALKS. Every component that already exists must resolve back
     * inside baseDir. The first component that does not exist ends the walk,
     * because nothing beneath a directory that is not there can exist -- and
     * ending the walk rather than refusing is what keeps an ordinary new
     * photograph four directories deep working.
     *
     * is_link() is deliberately NOT the test. On Windows it returns false for
     * a junction -- measured, with is_link() and is_dir() both false while
     * realpath() pointed straight out of the site. A guard written on is_link()
     * passes on Linux and ships the hole on Windows. Resolution is the only
     * test that sees symlink, junction and directory-symlink alike.
     *
     * @param string $norm  forward-slashed relative path, string tests passed
     * @param string $why   set to a reason when the answer is false
     */
    private function pathStaysInsideBase(string $norm, string &$why = ''): bool {
        $baseReal = realpath($this->baseDir);
        if ($baseReal === false) {
            $why = 'site directory cannot be resolved';
            return false;
        }
        $needle = rtrim($baseReal, '/\\') . DIRECTORY_SEPARATOR;
        $walked = rtrim($baseReal, '/\\');

        foreach (explode('/', $norm) as $piece) {
            if ($piece === '' || $piece === '.') { continue; }
            $walked .= DIRECTORY_SEPARATOR . $piece;

            // Nothing here yet, so nothing below it either. A link whose
            // target is gone is caught by the next test, not this one:
            // file_exists() is false for a broken link but is_link() is true.
            if (!file_exists($walked) && !is_link($walked)) { break; }

            $pieceReal = realpath($walked);
            if ($pieceReal === false) {
                // It exists but resolves nowhere -- a broken link, or a name
                // the filesystem will not resolve. Refuse rather than guess.
                //
                // NOT EXERCISED ON WINDOWS, and measured rather than assumed:
                // after its target is removed a junction reports file_exists
                // false, is_link false and realpath false, so the break above
                // takes it and this line is unreachable. It is reachable with
                // a real symlink, which is what a Linux or macOS host has.
                $why = 'path component cannot be resolved';
                return false;
            }
            if (strncmp($pieceReal . DIRECTORY_SEPARATOR, $needle, strlen($needle)) !== 0) {
                $why = 'resolves outside the site directory';
                return false;
            }
        }
        return true;
    }

    // =================================================================
    // IMAGE FILE RESTORATION
    // =================================================================

    /**
     * Processes all snap_images records, locating files either in-place
     * or in a flat recovery directory, moving them to the correct location.
     *
     * @param string|null $flatDir Path to flat recovery directory (null = files already in place)
     * @return array{restored: int, in_place: int, missing: int, errors: string[]}
     */
    public function restoreImages(?string $flatDir = null): array {
        $restored = 0;
        $in_place = 0;
        $missing  = 0;
        $blocked  = 0;
        $refused  = 0;   // SS-1806: real path, but not an admissible image
        $errors   = [];

        $images = $this->pdo->query("SELECT id, img_file FROM snap_images ORDER BY id")->fetchAll();

        foreach ($images as $img) {
            $rel_path = $img['img_file'];

            // SECAUDIT 047 / SS-1426/1431. These rows come from the kit's own
            // SQL dump on the admin import path, so the value is attacker
            // controlled. Checked BEFORE any join, mkdir, file_exists or copy:
            // a check after the concatenation is a check after the damage.
            $why = '';
            if (!$this->safeRelativeTarget((string)$rel_path, $why)) {
                $blocked++;
                $this->streamProgress('BLOCKED unsafe image path (' . $why . '): '
                    . $rel_path, 'error');
                continue;
            }

            $abs_path = $this->baseDir . '/' . $rel_path;

            // Already in the correct location?
            if (file_exists($abs_path)) {
                $in_place++;
                $this->streamProgress("IN PLACE: " . basename($rel_path), 'ok');
                continue;
            }

            // Try to find it in the flat recovery directory
            if ($flatDir) {
                $basename = basename($rel_path);
                $flat_file = rtrim($flatDir, '/') . '/' . $basename;

                if (file_exists($flat_file)) {
                    // Create target directory structure
                    $target_dir = dirname($abs_path);
                    if (!is_dir($target_dir)) {
                        if (!@mkdir($target_dir, 0755, true)) {
                            $errors[] = "Cannot create directory: {$target_dir}";
                            continue;
                        }
                    }

                    // SS-1806: a restored photo passes the same admission check
                    // as an upload (content type, header size, 16 MP) BEFORE it
                    // is copied. A refused file is listed with its reason and
                    // the run carries on.
                    $admit = $this->admitImage($flat_file);
                    if (empty($admit['ok'])) {
                        $refused++;
                        $errors[] = "Refused {$basename}: " . $admit['error'];
                        $this->streamProgress('REFUSED: ' . $basename . ' (' . $admit['error'] . ')', 'error');
                        continue;
                    }

                    // Copy file to correct location (copy, not move — preserve source)
                    if (copy($flat_file, $abs_path)) {
                        $restored++;
                        $this->streamProgress("RESTORED: " . basename($rel_path) . " → " . dirname($rel_path), 'ok');
                    } else {
                        $errors[] = "Failed to copy: {$basename}";
                    }
                    continue;
                }
            }

            $missing++;
            $this->streamProgress("MISSING: {$rel_path} (id:{$img['id']})", 'warn');
        }

        // 'blocked' IS REPORTED, not swallowed. A restore that refused to write
        // something must say so: a silent refusal looks identical to a file
        // that was never in the kit, and the owner needs to know the difference.
        return compact('restored', 'in_place', 'missing', 'blocked', 'refused', 'errors');
    }

    // =================================================================
    // THUMBNAIL REGENERATION
    // =================================================================

    /**
     * Regenerates missing thumbnails for all images and updates DB records
     * with thumb paths and checksums.
     *
     * @return array{generated: int, skipped: int, errors: string[], generated_paths: string[]}
     */
    public function regenerateAndChecksum(): array {
        $generated = 0;
        $skipped   = 0;
        $errors    = [];
        // SS-1427 review: the relative path of every thumbnail file THIS CALL
        // wrote, so the kit import can tell a thumbnail it made (expected to
        // differ from the kit's checksum) from a stale one that was already
        // on disk (outstanding). The installer reads only the counts.
        $generated_paths = [];
        $batch_counter = 0;
        $batch_size    = 25; // Throttle: pause after every N GD operations

        $images = $this->pdo->query("SELECT id, img_file FROM snap_images ORDER BY id")->fetchAll();
        $total  = count($images);
        $update = $this->pdo->prepare("UPDATE snap_images SET img_thumb_square = ?, img_thumb_aspect = ?, img_checksum = ? WHERE id = ?");

        $this->streamProgress("Processing {$total} images in batches of {$batch_size}...", 'info');

        foreach ($images as $idx => $img) {
            // SECAUDIT 047, AND THIS SITE IS BEYOND WHAT THE SOURCE BRANCH
            // GUARDED. I am adding it rather than leaving it, and saying so.
            //
            // Blocking a path in restoreImages() does not remove the row: the
            // unsafe img_file is still in snap_images afterwards. This function
            // then builds a thumbs directory beside it and WRITES TWO FILES
            // there, so the escape stays reachable through the thumbnail
            // regenerator even once the restore refuses it. It needs the source
            // file to exist, which makes it narrower than the restore paths and
            // not narrow enough to leave.
            $why = '';
            if (!$this->safeRelativeTarget((string)$img['img_file'], $why)) {
                $skipped++;
                $this->streamProgress('SKIPPED unsafe image path (' . $why . '): '
                    . $img['img_file'], 'error');
                continue;
            }

            $file = $this->baseDir . '/' . $img['img_file'];

            if (!file_exists($file)) {
                $skipped++;
                continue;
            }

            $pi = pathinfo($img['img_file']);
            $thumb_dir_rel  = $pi['dirname'] . '/thumbs';
            $thumb_dir_abs  = $this->baseDir . '/' . $thumb_dir_rel;
            $sq_rel  = $thumb_dir_rel . '/t_' . $pi['basename'];
            $asp_rel = $thumb_dir_rel . '/a_' . $pi['basename'];
            $sq_abs  = $this->baseDir . '/' . $sq_rel;
            $asp_abs = $this->baseDir . '/' . $asp_rel;

            $needs_gen = !file_exists($sq_abs) || !file_exists($asp_abs);

            if ($needs_gen) {
                if (!is_dir($thumb_dir_abs)) {
                    @mkdir($thumb_dir_abs, 0755, true);
                }

                $dimensions = @getimagesize($file);
                if (!is_array($dimensions) || $dimensions[0] <= 0 || $dimensions[1] <= 0) {
                    $errors[] = "Cannot read dimensions: " . basename($file);
                    $skipped++;
                    continue;
                }
                list($w, $h) = $dimensions;

                // getimagesize() already read the type from the header; the
                // fileinfo function is not on every host (SS-1806).
                $mime = (string)($dimensions['mime'] ?? '');
                $src = $this->loadImage($file, $mime);
                if (!$src) {
                    $errors[] = "Unsupported format: " . basename($file);
                    $skipped++;
                    continue;
                }

                // --- Square thumbnail (t_) ---
                if (!file_exists($sq_abs)) {
                    $sq_size = 400;
                    $min_dim = min($w, $h);
                    $off_x = ($w - $min_dim) / 2;
                    $off_y = ($h - $min_dim) / 2;

                    $t_dst = imagecreatetruecolor($sq_size, $sq_size);
                    $this->prepAlpha($t_dst, $mime);
                    imagecopyresampled($t_dst, $src, 0, 0, $off_x, $off_y, $sq_size, $sq_size, $min_dim, $min_dim);
                    $this->saveImage($t_dst, $sq_abs, $mime);
                    if (is_file($sq_abs)) {
                        $generated_paths[] = str_replace('\\', '/', $sq_rel);
                    }
                }

                // --- Aspect-preserved thumbnail (a_) ---
                if (!file_exists($asp_abs)) {
                    $long = 400;
                    if ($w >= $h) {
                        $a_w = $long;
                        $a_h = round($h * ($long / $w));
                    } else {
                        $a_h = $long;
                        $a_w = round($w * ($long / $h));
                    }
                    if ($w < $long && $h < $long) {
                        $a_w = $w;
                        $a_h = $h;
                    }

                    $a_dst = imagecreatetruecolor($a_w, $a_h);
                    $this->prepAlpha($a_dst, $mime);
                    imagecopyresampled($a_dst, $src, 0, 0, 0, 0, $a_w, $a_h, $w, $h);
                    $this->saveImage($a_dst, $asp_abs, $mime);
                    if (is_file($asp_abs)) {
                        $generated_paths[] = str_replace('\\', '/', $asp_rel);
                    }
                }

                $generated++;
                $batch_counter++;
                $this->streamProgress("REGENERATED: t_ + a_ → " . $pi['basename'] . " [" . ($idx + 1) . "/{$total}]", 'ok');

                // Throttle: let the server breathe after every batch
                if ($batch_counter >= $batch_size) {
                    $this->streamProgress("Cooling down (1s pause)...", 'info');
                    flush();
                    sleep(1);
                    $batch_counter = 0;
                }
            }

            // Compute checksum and update DB
            $checksum = hash_file('sha256', $file);
            $db_sq  = file_exists($sq_abs)  ? $sq_rel  : null;
            $db_asp = file_exists($asp_abs) ? $asp_rel : null;
            $update->execute([$db_sq, $db_asp, $checksum, $img['id']]);

            flush();
        }

        return compact('generated', 'skipped', 'errors', 'generated_paths');
    }

    // =================================================================
    // MEDIA ASSET RESTORATION
    // =================================================================

    /**
     * Restores media library assets from a flat directory.
     *
     * @return array{restored: int, in_place: int, missing: int}
     */
    public function restoreMediaAssets(?string $flatDir = null): array {
        $restored = 0;
        $in_place = 0;
        $missing  = 0;
        $blocked  = 0;
        $refused  = 0;   // SS-1806: real path, but not an admissible image
        $errors   = [];

        try {
            $assets = $this->pdo->query("SELECT id, asset_path FROM snap_assets ORDER BY id")->fetchAll();
        } catch (PDOException $e) {
            $this->streamProgress("snap_assets table not found — skipping media assets.", 'warn');
            return compact('restored', 'in_place', 'missing', 'blocked', 'refused', 'errors');
        }
        // The Sound Library's songs are assets too, listed in the settings.
        require_once __DIR__ . '/sound-library.php';
        try {
            foreach (snap_sound_songs(snap_sound_settings($this->pdo)) ?? [] as $song) {
                if (isset($song['file'])) $assets[] = ['id' => 0, 'asset_path' => SNAP_SOUND_DIR . '/' . $song['file']];
            }
        } catch (PDOException $e) {
            $this->streamProgress('Settings could not be read: songs not checked.', 'warn');
        }

        foreach ($assets as $asset) {
            // SECAUDIT 047. snap_assets comes out of the kit's SQL dump just as
            // snap_images does, so asset_path is attacker controlled on the
            // admin import path. Checked before the join, as everywhere else.
            $why = '';
            if (!$this->safeRelativeTarget((string)$asset['asset_path'], $why)) {
                $blocked++;
                $this->streamProgress('BLOCKED unsafe asset path (' . $why . '): '
                    . $asset['asset_path'], 'error');
                continue;
            }

            $abs_path = $this->baseDir . '/' . $asset['asset_path'];

            if (file_exists($abs_path)) {
                $in_place++;
                continue;
            }

            if ($flatDir) {
                $flat_file = rtrim($flatDir, '/') . '/' . basename($asset['asset_path']);
                if (file_exists($flat_file)) {
                    // SS-1806: same admission check as a Media Library upload.
                    $admit = $this->admitFile($flat_file, (string)$asset['asset_path']);
                    if (empty($admit['ok'])) {
                        $refused++;
                        $errors[] = 'Refused ' . basename($asset['asset_path']) . ': ' . $admit['error'];
                        $this->streamProgress('REFUSED ASSET: ' . basename($asset['asset_path']) . ' (' . $admit['error'] . ')', 'error');
                        continue;
                    }
                    $target_dir = dirname($abs_path);
                    if (!is_dir($target_dir)) { @mkdir($target_dir, 0755, true); }
                    if (copy($flat_file, $abs_path)) {
                        $restored++;
                        $this->streamProgress("RESTORED ASSET: " . basename($asset['asset_path']), 'ok');
                        continue;
                    }
                }
            }

            $missing++;
            $this->streamProgress("MISSING ASSET: " . $asset['asset_path'], 'warn');
        }

        // Backfill checksums for restored assets
        if ($restored > 0) {
            try {
                $assets = $this->pdo->query("SELECT id, asset_path FROM snap_assets WHERE asset_checksum IS NULL")->fetchAll();
                $upd = $this->pdo->prepare("UPDATE snap_assets SET asset_checksum = ? WHERE id = ?");
                foreach ($assets as $a) {
                    if (file_exists($this->baseDir . '/' . $a['asset_path'])) {
                        $upd->execute([hash_file('sha256', $this->baseDir . '/' . $a['asset_path']), $a['id']]);
                    }
                }
            } catch (PDOException $e) {
                // asset_checksum column may not exist on old schemas
            }
        }

        return compact('restored', 'in_place', 'missing', 'blocked', 'refused', 'errors');
    }

    // =================================================================
    // BRANDING RESTORATION
    // =================================================================

    /**
     * Checks and restores branding assets (logo, favicon, site logo).
     *
     * @return array{restored: int, in_place: int, missing: int}
     */
    public function restoreBranding(?string $flatDir = null): array {
        require_once __DIR__ . '/image-admit.php';
        $restored = 0;
        $in_place = 0;
        $missing  = 0;
        $blocked  = 0;
        $refused  = 0;   // SS-1806: real path, but not an admissible image
        $errors   = [];

        $keys = ['header_logo_url', 'favicon_url', 'site_logo'];

        foreach ($keys as $key) {
            $val = $this->pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = " . $this->pdo->quote($key))->fetchColumn();
            if (empty($val)) continue;

            $rel_path = ltrim($val, '/');

            // SECAUDIT 047. A restored SETTING value, equally kit-controlled:
            // the kit's SQL dump carries snap_settings, so these three keys are
            // as attacker-controlled as img_file. The ltrim() above strips a
            // leading slash, which makes an absolute path LOOK relative; it is
            // not a containment check and never was.
            $why = '';
            if (!$this->safeRelativeTarget($rel_path, $why)) {
                $blocked++;
                $this->streamProgress('BLOCKED unsafe branding path for ' . $key
                    . ' (' . $why . '): ' . $rel_path, 'error');
                continue;
            }

            $abs_path = $this->baseDir . '/' . $rel_path;

            if (file_exists($abs_path)) {
                $in_place++;
                continue;
            }

            if ($flatDir) {
                $flat_file = rtrim($flatDir, '/') . '/' . basename($rel_path);
                if (file_exists($flat_file)) {
                    // SS-1806: exactly what Global Vibe would accept for this
                    // setting today, no wider and no narrower. An SVG is
                    // restored as its sanitised text, never copied raw.
                    $admit = snapsmack_branding_admit($flat_file, $key);
                    if (empty($admit['ok'])) {
                        $refused++;
                        $errors[] = "Refused branding {$key}: " . $admit['error'];
                        $this->streamProgress("REFUSED BRANDING: {$key} (" . $admit['error'] . ')', 'error');
                        continue;
                    }
                    $target_dir = dirname($abs_path);
                    if (!is_dir($target_dir)) { @mkdir($target_dir, 0755, true); }
                    $written = $admit['svg'] !== null
                        ? (@file_put_contents($abs_path, $admit['svg'], LOCK_EX) !== false)
                        : copy($flat_file, $abs_path);
                    if ($written) {
                        $restored++;
                        $this->streamProgress("RESTORED BRANDING: {$key} → " . basename($rel_path), 'ok');
                        continue;
                    }
                }
            }

            $missing++;
            $this->streamProgress("MISSING BRANDING: {$key} → {$rel_path}", 'warn');
        }

        return compact('restored', 'in_place', 'missing', 'blocked', 'refused', 'errors');
    }

    /**
     * SS-2042. Puts back the images uploaded in a skin's settings (a profile
     * picture, a background), which smack-skin.php saves in
     * uploads/skin-avatars/ and records as a setting whose value is that path.
     * The kit has listed them since 9e84f8f1f, but nothing put them back from a
     * kit's flat directory, so a site rebuilt that way pointed at a picture it
     * no longer had (measured 28 December 2026 on the kit round trip).
     *
     * Driven by the restored settings, as restoreBranding() is: every setting
     * whose value is a file directly inside uploads/skin-avatars/. The same
     * path containment and the same upload admission check as every other
     * restored image.
     *
     * @return array{restored: int, in_place: int, missing: int, blocked: int, refused: int, errors: list<string>}
     */
    public function restoreSkinImages(?string $flatDir = null): array {
        $restored = 0;
        $in_place = 0;
        $missing  = 0;
        $blocked  = 0;
        $refused  = 0;
        $errors   = [];

        $rows = $this->pdo->query("SELECT setting_key, setting_val FROM snap_settings "
            . "WHERE setting_val LIKE 'uploads/skin-avatars/%' OR setting_val LIKE '/uploads/skin-avatars/%'")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        $seen = [];
        foreach ($rows as $key => $val) {
            $rel_path = ltrim((string)$val, '/');
            // Only a file directly in the folder, the only place a skin save writes.
            if (!preg_match('#^uploads/skin-avatars/[^/]+$#D', $rel_path) || isset($seen[$rel_path])) continue;
            $seen[$rel_path] = true;

            // The setting came from the kit's SQL dump, so it is as
            // kit-controlled as img_file (SECAUDIT 047).
            $why = '';
            if (!$this->safeRelativeTarget($rel_path, $why)) {
                $blocked++;
                $this->streamProgress('BLOCKED unsafe skin image path for ' . $key
                    . ' (' . $why . '): ' . $rel_path, 'error');
                continue;
            }

            $abs_path = $this->baseDir . '/' . $rel_path;
            if (file_exists($abs_path)) {
                $in_place++;
                continue;
            }

            if ($flatDir) {
                $flat_file = rtrim($flatDir, '/') . '/' . basename($rel_path);
                if (file_exists($flat_file)) {
                    // SS-1806: the check an upload of this file would have had.
                    $admit = $this->admitImage($flat_file);
                    if (empty($admit['ok'])) {
                        $refused++;
                        $errors[] = "Refused skin image {$key}: " . $admit['error'];
                        $this->streamProgress("REFUSED SKIN IMAGE: {$key} (" . $admit['error'] . ')', 'error');
                        continue;
                    }
                    $target_dir = dirname($abs_path);
                    if (!is_dir($target_dir)) { @mkdir($target_dir, 0755, true); }
                    if (copy($flat_file, $abs_path)) {
                        $restored++;
                        $this->streamProgress("RESTORED SKIN IMAGE: {$key} → " . basename($rel_path), 'ok');
                        continue;
                    }
                }
            }

            $missing++;
            $this->streamProgress("MISSING SKIN IMAGE: {$key} → {$rel_path}", 'warn');
        }

        return compact('restored', 'in_place', 'missing', 'blocked', 'refused', 'errors');
    }

    // =================================================================
    // DIRECTORY STRUCTURE
    // =================================================================

    /**
     * Ensures the essential upload directory structure exists.
     */
    public function ensureDirectories(): void {
        $dirs = [
            $this->baseDir . '/img_uploads',
            $this->baseDir . '/assets/img',
            $this->baseDir . '/media_assets',
        ];

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
        }

        // Block PHP execution in uploads. SS-1154: the bare Apache 2.2
        // "Order Deny,Allow" block this used to write is a FATAL .htaccess error
        // where mod_access_compat is not loaded, so after a restore onto such a
        // host every photo answered 500. Write the canonical guard, which wraps
        // both forms in IfModule. Still only when the file is missing.
        $htaccess = $this->baseDir . '/img_uploads/.htaccess';
        if (!file_exists($htaccess)) {
            require_once __DIR__ . '/upload-execution-guard.php';
            snapsmack_write_upload_execution_guard($this->baseDir . '/img_uploads');
        }
        // The same guard where a skin's uploaded images were restored (SS-2042).
        if (is_dir($this->baseDir . '/uploads') && !file_exists($this->baseDir . '/uploads/.htaccess')) {
            require_once __DIR__ . '/upload-execution-guard.php';
            snapsmack_write_upload_execution_guard($this->baseDir . '/uploads');
        }
        // The same guard where the Sound Library's songs were restored.
        if (is_dir($this->baseDir . '/media_assets/music') && !file_exists($this->baseDir . '/media_assets/music/.htaccess')) {
            require_once __DIR__ . '/upload-execution-guard.php';
            snapsmack_write_upload_execution_guard($this->baseDir . '/media_assets/music');
        }
    }

    // =================================================================
    // RECOVERY KIT IMPORT (eats our own dog food)
    // =================================================================

    /**
     * Imports a SnapSmack Recovery Kit archive.
     * Reads manifest.json, imports SQL, restores all files to their
     * documented locations. Full round-trip with the export engine.
     *
     * @param string $archivePath  Path to .tar.gz file OR extracted directory
     * @return array{sql_imported: int, files_restored: int, checksum_ok: int, checksum_fail: int, missing: int, not_bundled: int, errors: string[]}
     */
    public function importRecoveryKit(string $archivePath): array {
        // SS-2224: the unpacked kit is removed on every way out, a refusal and
        // an exception included.
        $extractDir = null;
        try {
            return $this->applyRecoveryKit($archivePath, $extractDir);
        } finally {
            if ($extractDir !== null) $this->recursiveDelete($extractDir);
        }
    }

    /** The import itself. $ownDir is set to the folder a packed kit was unpacked into. */
    private function applyRecoveryKit(string $archivePath, ?string &$ownDir): array {
        $result = [
            'sql_imported'   => 0,
            'files_restored' => 0,
            'checksum_ok'    => 0,
            'checksum_fail'  => 0,
            'missing'        => 0,
            'not_bundled'    => 0,
            'errors'         => [],
            'warnings'       => [],
            'schema_sync'    => null,
            'snapshot'       => null,
            'media'          => null,   // SS-1426/1431, filled at step 3c
            'thumbs_generated' => 0,
            // SS-1426/1427: the kit's inventory-only entries, checked against
            // this site's disk at step 5 once every phase has run.
            // verified = on disk with the kit's SHA-256. regenerated = a
            // thumbnail THIS import wrote, which differs from the kit by
            // nature. present = on disk, but the kit recorded no checksum, so
            // only presence was checked. None of those three is outstanding.
            'inventory_verified'    => 0,
            'inventory_regenerated' => 0,
            'inventory_present'     => 0,
            'inventory_absent'   => 0,
            'inventory_changed'  => 0,
            'remaining'      => [],     // SS-1427, what is still outstanding
            'complete'       => false,  // SS-1427, refused until step 5 says otherwise
            // REFUSED UNTIL PROVEN OTHERWISE. Every `return $result` above the
            // SQL import happens before a single destructive statement, so
            // every one of them is a refusal: this site is unchanged. Starting
            // at true and clearing it at the point the overwriting begins means
            // a NEW early return is a refusal without anybody remembering to
            // say so, which is the opposite of how the SS-1430 fault worked.
            'refused'        => true,
        ];

        // If it's a .tar.gz, extract it first
        $extractDir = $archivePath;

        if (is_file($archivePath)) {
            // SS-2224: a folder of its own. It used to be named by the second
            // and reused if it was there, so two imports could mix their files.
            // mkdir() fails on a name that exists, so a folder is never shared.
            $extractDir = sys_get_temp_dir() . '/snapsmack_recovery_' . bin2hex(random_bytes(16));
            if (!@mkdir($extractDir, 0700)) {
                $result['errors'][] = 'Could not make a temporary folder to unpack the kit in. '
                    . 'Nothing was changed.';
                return $result;
            }
            $ownDir = $extractDir;

            try {
                $phar = new PharData($archivePath);
                $phar->extractTo($extractDir, null, true);
                $this->streamProgress("Archive extracted to temp directory.", 'ok');
            } catch (Exception $e) {
                $result['errors'][] = 'Failed to extract archive: ' . $e->getMessage();
                return $result;
            }
        }

        // Find the manifest — it may be in a subdirectory (the archive prefix)
        $manifestPath = $this->findFileInTree($extractDir, 'manifest.json');
        if (!$manifestPath) {
            $result['errors'][] = 'manifest.json not found in archive.';
            return $result;
        }

        $kitRoot = dirname($manifestPath);
        $manifest = json_decode(file_get_contents($manifestPath), true);
        if (!$manifest || !isset($manifest['export_type'])) {
            $result['errors'][] = 'Invalid or corrupt manifest.json.';
            return $result;
        }

        $this->streamProgress("Recovery Kit: {$manifest['site_name']} — exported {$manifest['export_date']}", 'info');
        $this->streamProgress("SNAPSMACK version: {$manifest['snapsmack_version']}", 'info');

        // --- 0. PREFLIGHT, BEFORE ANYTHING IS OVERWRITTEN ---
        // SS-1428 + SS-1429. Until now the two lines above were the whole of
        // it: the kit's version and site were PRINTED and never checked, and
        // validateManifest() had no caller anywhere in the codebase.
        $here = [];
        try {
            $here = $this->pdo->query(
                "SELECT setting_key, setting_val FROM snap_settings
                  WHERE setting_key IN ('installed_version','site_mode','site_url','site_uuid')"
            )->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        } catch (PDOException $e) {
            // A site with no readable settings cannot be compared against. Say
            // so rather than treating unknown as compatible.
            $result['errors'][] = 'Could not read this site settings to check kit '
                . 'compatibility: ' . $e->getMessage();
            return $result;
        }

        $pre = $this->preflightKit($manifest, $here);
        foreach ($pre['warnings'] as $w) {
            $this->streamProgress($w, 'warn');
            $result['warnings'][] = $w;
        }
        if (!empty($pre['refusals'])) {
            foreach ($pre['refusals'] as $r) {
                $result['errors'][] = $r;
                $this->streamProgress($r, 'error');
            }
            $this->streamProgress('NOTHING WAS CHANGED. The kit was not applied.', 'error');
            return $result;
        }

        // --- 0b. SNAPSHOT, BEFORE ANY DESTRUCTIVE STATEMENT (SS-1425) ---
        //
        // This is the last point at which this site is still itself. The next
        // step runs DROP TABLE. See snapshotBeforeRestore() for why there is
        // no transaction wrapping that, and why this fails closed.
        $this->streamProgress('Taking a copy of this database before anything is '
            . 'overwritten...', 'info');
        $snapshot = $this->snapshotBeforeRestore();
        $result['snapshot'] = $snapshot;
        if ($snapshot['error'] !== null) {
            $result['errors'][] = $snapshot['error'];
            $this->streamProgress($snapshot['error'], 'error');
            $this->streamProgress('NOTHING WAS CHANGED. The kit was not applied.', 'error');
            return $result;
        }
        $kb = (int)round($snapshot['bytes'] / 1024);
        $this->streamProgress('Copy written: ' . $snapshot['file'] . ' (' . $kb
            . ' KB). If this restore goes wrong, that file is the way back.', 'ok');
        $result['warnings'][] = 'A copy of this database as it was before the restore '
            . 'is at ' . $snapshot['file'] . ' (' . $kb . ' KB). There is no automatic '
            . 'rollback: restoring it is a deliberate act.';

        // FROM HERE ON, THIS SITE IS BEING CHANGED. Anything that goes wrong
        // below is a half-done restore, not a refusal, and the owner must be
        // told the difference: the snapshot above is their way back.
        $result['refused'] = false;

        // --- 1. IMPORT SQL DUMP ---
        $sqlPath = $kitRoot . '/database.sql';
        if (file_exists($sqlPath)) {
            $this->streamProgress("Importing database...", 'info');
            $sqlResult = $this->importSqlDump($sqlPath);
            $result['sql_imported'] = $sqlResult['imported'];
            if (!empty($sqlResult['errors'])) {
                foreach ($sqlResult['errors'] as $err) {
                    $result['errors'][] = "SQL: {$err}";
                }
            }
            $this->streamProgress("SQL: {$sqlResult['imported']} statements imported.", 'ok');
        } else {
            $this->streamProgress("No database.sql found — skipping SQL import.", 'warn');
        }

        // --- 2. RESTORE FILES FROM MANIFEST ---
        $files = $manifest['files'] ?? [];
        $inventoryOnly = [];   // restores_to => recorded checksum, for step 5
        foreach ($files as $manifestKey => $meta) {
            // Skip the SQL dump — already handled
            if ($manifestKey === 'database.sql') continue;

            $restoreTo = $meta['restores_to'] ?? null;
            if (!$restoreTo) continue;

            // Manifest-only entries: files inventoried but not bundled in the
            // archive (media, branding, skins). These need to be restored via
            // FTP, Cloud Backup, or manual upload — not from this kit.
            if (isset($meta['bundled']) && $meta['bundled'] === false) {
                $result['not_bundled']++;
                $inventoryOnly[(string)$restoreTo] = (string)($meta['checksum'] ?? '');
                continue;
            }

            // --- SECAUDIT 047: constrain the restore target ---
            // A recovery kit's manifest is fully attacker-controllable, and the
            // only file a legitimate kit bundles is database.sql (handled above).
            // Without this guard a crafted kit could set restores_to to "pwn.php"
            // (or "../../x") and drop executable code into the web root => RCE.
            // Block traversal, absolute/drive paths, NUL, executable extensions,
            // and dotfiles; then confine the resolved parent under baseDir.
            $relTarget = str_replace('\\', '/', (string)$restoreTo);
            $relSource = str_replace('\\', '/', (string)$manifestKey);
            $baseName  = strtolower(basename($relTarget));
            $blockedExt = ['php','php3','php4','php5','php7','php8','phtml','pht',
                           'phar','phps','cgi','pl','asp','aspx','jsp','sh','htaccess'];
            // Inspect EVERY dot-separated token, not just the final extension:
            // Apache's AddHandler matches ".php" anywhere in the name, so a
            // double extension like "shell.php.jpg" would otherwise execute.
            $nameTokens = explode('.', $baseName);
            if (str_starts_with($relTarget, 'skins/') || str_starts_with($relSource, 'skins/')) {
                $result['errors'][] = "Rejected skin code in recovery archive: {$restoreTo}";
                $this->streamProgress("BLOCKED skin code restore: {$restoreTo}", 'warn');
                continue;
            }
            if ($relTarget === '' || $relSource === ''
                || strpos($relTarget, "\0") !== false || strpos($relSource, "\0") !== false
                || strpos($relTarget, '..') !== false || strpos($relSource, '..') !== false
                || $relTarget[0] === '/' || preg_match('#^[a-zA-Z]:#', $relTarget)
                || strpos($relSource, '/') === 0
                || array_intersect($nameTokens, $blockedExt)
                || $baseName === '' || $baseName[0] === '.') {
                $result['errors'][] = "Rejected unsafe restore target: {$restoreTo}";
                $this->streamProgress("BLOCKED unsafe restore target: {$restoreTo}", 'warn');
                continue;
            }

            $sourcePath = $kitRoot . '/' . $manifestKey;
            $targetPath = $this->baseDir . '/' . $restoreTo;

            // SECAUDIT 047. THIS IS THE CHECK THAT FAILED OPEN, and it is the
            // whole reason this branch exists. It used to read:
            //
            //   $parentReal = realpath(dirname($targetPath));
            //   if ($baseReal !== false && $parentReal !== false) { ...check... }
            //
            // realpath() returns false for a directory that does not exist yet,
            // so restoring into a directory the kit is about to create skipped
            // the check ENTIRELY, and the comment above it asserted that could
            // not happen because ".." is refused. With "link" an existing
            // junction pointing outside the site and "link/new" not yet
            // created, mkdir -p created "new" THROUGH the junction and the copy
            // landed outside: restored 1, blocked 0, no errors. Codex proved it
            // on 63fb53d1.
            //
            // It no longer asks about the parent. pathStaysInsideBase() walks
            // every component that exists and stops at the first that does not,
            // because nothing beneath a directory that is not there can exist.
            // Same function as the six other callers (listed at
            // safeRelativeTarget()), so a repair here cannot drift from a
            // repair there.
            $escapeWhy = '';
            if (!$this->pathStaysInsideBase($relTarget, $escapeWhy)) {
                $result['errors'][] = "Restore target escapes base dir ({$escapeWhy}): {$restoreTo}";
                $this->streamProgress("BLOCKED path escape ({$escapeWhy}): {$restoreTo}", 'warn');
                continue;
            }

            if (!file_exists($sourcePath)) {
                $result['missing']++;
                $this->streamProgress("MISSING IN KIT: {$manifestKey}", 'warn');
                continue;
            }

            // Create target directory
            $targetDir = dirname($targetPath);
            if (!is_dir($targetDir)) {
                if (!@mkdir($targetDir, 0755, true)) {
                    $result['errors'][] = "Cannot create directory: {$targetDir}";
                    continue;
                }
            }

            // SS-1806: a photo or media file in a kit passes the upload
            // admission check before it is copied, as an upload would.
            if (str_starts_with($relTarget, 'img_uploads/') || str_starts_with($relTarget, 'media_assets/')
                || in_array(strtolower(pathinfo($relTarget, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                $admit = $this->admitFile($sourcePath, $relTarget);
                if (empty($admit['ok'])) {
                    $result['errors'][] = "Refused {$restoreTo}: " . $admit['error'];
                    $this->streamProgress('REFUSED: ' . $restoreTo . ' (' . $admit['error'] . ')', 'warn');
                    continue;
                }
            }

            // Copy file
            if (copy($sourcePath, $targetPath)) {
                $result['files_restored']++;

                // Verify checksum
                $expectedChecksum = $meta['checksum'] ?? '';
                if (str_starts_with($expectedChecksum, 'sha256:')) {
                    $expected = substr($expectedChecksum, 7);
                    $actual = hash_file('sha256', $targetPath);
                    if ($actual === $expected) {
                        $result['checksum_ok']++;
                    } else {
                        $result['checksum_fail']++;
                        $this->streamProgress("CHECKSUM MISMATCH: {$restoreTo}", 'warn');
                    }
                }

                $this->streamProgress("RESTORED: {$restoreTo}", 'ok');
            } else {
                $result['errors'][] = "Failed to copy: {$manifestKey} → {$restoreTo}";
            }
        }

        // --- 3. ENSURE DIRECTORIES ---
        $this->ensureDirectories();

        // --- 3b. BRING THE SCHEMA UP TO THIS BUILD ---
        // SS-1429, the other half. A kit from an older build carries an older
        // schema, and the preflight above deliberately ALLOWS that because it
        // is the ordinary recovery case: the dump is the data you still have.
        // What made it dangerous was that nothing afterwards closed the gap,
        // so the site came back running this build's code over last month's
        // tables -- missing columns, missing indexes, and every guarded reader
        // in core/ quietly degrading because that is what they are built to
        // do. The restore looked like it worked.
        //
        // snap_schema_sync() is the same function the updater runs at
        // core/updater.php:1618, which is the one place this has always been
        // done properly. Borrowed rather than reimplemented.
        //
        // It runs AFTER the SQL and BEFORE the caller is told this succeeded,
        // and a failure here is an error on the result rather than an
        // exception: the data is already in: telling the owner the restore
        // exploded would be less true than telling them the schema still
        // needs a pass.
        try {
            require_once __DIR__ . '/schema-sync.php';
            if (function_exists('snap_schema_sync')) {
                $this->streamProgress('Synchronising the database schema to this build...', 'info');
                $sync = snap_schema_sync($this->pdo);
                $result['schema_sync'] = $sync;
                $added = count($sync['columns_added'] ?? []);
                $syncErrors = $sync['errors'] ?? [];
                $this->streamProgress("Schema sync: {$added} change(s) applied, "
                    . count($syncErrors) . ' error(s).', $syncErrors ? 'warn' : 'ok');
                foreach ($syncErrors as $se) {
                    $result['errors'][] = "Schema sync: {$se}";
                }
            } else {
                $result['errors'][] = 'Schema sync unavailable: the restored data may '
                    . 'be on an older schema than this build expects.';
            }
        } catch (Throwable $e) {
            $result['errors'][] = 'Schema sync failed after the data was restored: '
                . $e->getMessage() . '. The data is in; the schema still needs a pass.';
        }

        // --- 3c. THE MEDIA, WHICH THE KIT PATH NEVER RECONCILED (SS-1426 + SS-1431) ---
        //
        // THE DIAGNOSIS, CORRECTED. I had this down as "three helpers with no
        // callers". They have callers: install.php:3146-3179 runs
        // ensureDirectories, restoreImages, regenerateAndChecksum,
        // restoreMediaAssets and restoreBranding as five numbered phases, and
        // that path works. What was missing is that the ADMIN kit-import path
        // never called any of it. A kit import restored the database and the
        // bundled files, synced the schema, and left every photograph,
        // thumbnail, asset and branding file unreconciled -- so snap_images
        // rows pointed at files that may not be on disk, and nothing counted
        // them. SS-1431 says it plainly: reuse the established installer path.
        //
        // So this is the installer's sequence, copied, not a second
        // implementation of it. The helpers are unchanged.
        //
        // ONE DELIBERATE DEVIATION FROM THE INSTALLER'S ORDER, and the reason
        // matters. The installer regenerates thumbnails at its phase 3, before
        // assets and branding. Here the whole media phase runs AFTER the
        // schema sync above, because regenerateAndChecksum() writes
        // img_thumb_square, img_thumb_aspect and img_checksum -- columns a kit
        // from an older build may not have until snap_schema_sync() adds them.
        // The installer never meets that case: its schema is this build's.
        // Running it before the sync would fail on exactly the kits this
        // ticket is about.
        //
        // THE FLAT DIRECTORY IS THE KIT ROOT, and what that does and does not
        // reach is worth stating. The helpers look for basename() in ONE
        // directory, so media sitting beside manifest.json is found and media
        // nested deeper is not. A kit that only INVENTORIES its media (the
        // ordinary case -- see not_bundled above) therefore restores nothing
        // here and reports an honest missing count instead, which is the
        // combined result SS-1426 asks for. Making the search recursive is a
        // change to the helpers and to the installer's behaviour with them,
        // and it is not this ticket.
        $this->streamProgress('Reconciling photographs, thumbnails, assets and '
            . 'branding against the restored database...', 'info');

        // EACH PHASE'S COUNTS FOLD IN AS IT FINISHES, not all four at the end.
        //
        // My first version did them at the end, inside one try. Writing the
        // test found what that costs: regenerateAndChecksum() reaches
        // imagecreatefromjpeg() through loadImage(), which is a FATAL Error on
        // a box without the GD extension rather than a handled failure. So on
        // such a box the photographs were copied to disk and then the throw
        // skipped the accounting, and the owner was told 0 files restored
        // while the files were sitting there. Reporting less than happened is
        // the same class of lie as reporting more.
        $media = ['images' => null, 'thumbs' => null, 'assets' => null, 'branding' => null, 'skin_images' => null];
        $regeneratedHere = [];   // normalised relative path => true, for step 4b
        $phases = [
            'images'   => fn(): array => $this->restoreImages($kitRoot),
            'thumbs'   => fn(): array => $this->regenerateAndChecksum(),
            'assets'   => fn(): array => $this->restoreMediaAssets($kitRoot),
            'branding' => fn(): array => $this->restoreBranding($kitRoot),
            'skin_images' => fn(): array => $this->restoreSkinImages($kitRoot),
        ];
        $labels = ['images' => 'Images', 'thumbs' => 'Thumbnails',
                   'assets' => 'Assets', 'branding' => 'Branding', 'skin_images' => 'Skin images'];

        foreach ($phases as $name => $run) {
            try {
                $r = $run();
            } catch (Throwable $e) {
                // The data is already in, and so is whatever earlier phases
                // restored. Name the phase that failed instead of reporting
                // the whole restore as exploded.
                $result['errors'][] = $labels[$name] . ' could not be reconciled after '
                    . 'the data was restored: ' . $e->getMessage() . '. The database is '
                    . 'in, and so is anything listed as restored above; this part still '
                    . 'needs a pass.';
                $this->streamProgress($labels[$name] . ' FAILED: ' . $e->getMessage(), 'error');
                continue;
            }

            $media[$name] = $r;
            foreach (($r['errors'] ?? []) as $e) {
                $result['errors'][] = $labels[$name] . ": {$e}";
            }
            // THE COUNTS THE OWNER READS. files_restored and missing are what
            // the page already prints, so the media totals fold into them
            // rather than hiding in a key nothing renders.
            $result['files_restored'] += (int)($r['restored'] ?? 0);
            $result['missing']        += (int)($r['missing'] ?? 0);
            // SECAUDIT 047 / SS-1426/1431, from 63fb53d19 on the archived
            // branch: a BLOCKED row is not missing and not restored. It is a
            // kit trying to write outside the site, and it is an error rather
            // than a count, because the owner needs to know the kit attempted
            // it -- not merely that a file did not arrive. (A REFUSED file,
            // SS-1806, already arrives as an error from the helper.)
            $blocked = (int)($r['blocked'] ?? 0);
            if ($blocked > 0) {
                $result['errors'][] = $labels[$name] . ': ' . $blocked . ' path(s) in this '
                    . 'kit pointed outside your site and were refused. A kit should never '
                    . 'do that; treat this kit as untrustworthy and check where it came '
                    . 'from.';
            }
            if ($name === 'thumbs') {
                $result['thumbs_generated'] = (int)($r['generated'] ?? 0);
                foreach ((array)($r['generated_paths'] ?? []) as $gp) {
                    $regeneratedHere[$this->normaliseInventoryPath((string)$gp)] = true;
                }
            }
            $this->streamProgress($labels[$name] . ': ' . (int)($r['restored'] ?? 0)
                . ' restored, ' . (int)($r['in_place'] ?? 0) . ' already in place, '
                . (int)($r['missing'] ?? 0) . ' missing'
                . ($name === 'thumbs' ? ', ' . (int)($r['generated'] ?? 0) . ' generated' : ''),
                ((int)($r['missing'] ?? 0) > 0) ? 'warn' : 'ok');
        }
        $result['media'] = $media;

        $this->streamProgress("Recovery complete. Files: {$result['files_restored']} restored, "
            . "{$result['checksum_ok']} verified, {$result['checksum_fail']} checksum failures, "
            . "{$result['missing']} missing.", 'info');

        // --- 4b. THE KIT'S INVENTORY, CHECKED AGAINST THIS SITE'S DISK ---
        //
        // A kit lists every photograph, thumbnail, media and branding file with
        // its SHA-256 and does not carry them (core/export-engine.php,
        // inventoryDirectory). The archived SS-1427 change counted every one of
        // those entries as outstanding, so ANY kit from a site with photographs
        // could never report a complete recovery -- not even onto the same site
        // with every file still in place -- and the page told the owner to
        // fetch files that were already there.
        //
        // So each inventory entry is looked for at its own path, AFTER the media
        // phase above has had its chance to put it there:
        //   on disk, same SHA-256      verified, nothing outstanding;
        //   on disk, different SHA-256 outstanding: not the file the kit recorded
        //                              -- UNLESS it is a thumbnail (thumbs/t_*
        //                              or thumbs/a_*) that THIS import wrote at
        //                              step 3c. That one is expected to differ
        //                              and is counted regenerated, not outstanding.
        //                              A thumbnail that was already on disk and
        //                              differs is outstanding like any other file:
        //                              a stale thumbnail is not a recovered one
        //                              (SS-1427 review finding);
        //   on disk, no SHA-256        present: presence only, never "matching".
        //                              Not outstanding, as before -- the kit gave
        //                              nothing to compare against;
        //   not on disk                outstanding.
        // A path that fails the same containment rules as the media phase is
        // not looked at and counts as not on disk. Read-only: nothing is
        // written here.
        foreach ($inventoryOnly as $rel => $sum) {
            $why = '';
            $abs = $this->baseDir . '/' . $rel;
            if (!$this->safeRelativeTarget((string)$rel, $why) || !is_file($abs)) {
                $result['inventory_absent']++;
                continue;
            }
            if (!str_starts_with($sum, 'sha256:')) {
                // No checksum recorded (SUYB fills these in client-side): the
                // file is here, which is all that can be said. PRESENT, not
                // matching -- there was nothing to match against.
                $result['inventory_present']++;
                continue;
            }
            $norm = $this->normaliseInventoryPath((string)$rel);
            if (hash_equals(substr($sum, 7), (string)hash_file('sha256', $abs))) {
                $result['inventory_verified']++;
            } elseif (isset($regeneratedHere[$norm])
                      && preg_match('#(^|/)thumbs/[ta]_[^/]+$#', $norm)) {
                $result['inventory_regenerated']++;
                $this->streamProgress('REGENERATED BY THIS IMPORT (a new thumbnail, so it '
                    . 'differs from the kit\'s record; not outstanding): '
                    . htmlspecialchars((string)$rel), 'info');
            } else {
                $result['inventory_changed']++;
                $this->streamProgress('OUTSTANDING: DIFFERS FROM KIT: ' . htmlspecialchars((string)$rel), 'warn');
            }
        }

        if ($result['not_bundled'] > 0) {
            $this->streamProgress("{$result['not_bundled']} files listed in the kit's inventory: "
                . "{$result['inventory_verified']} on this site and matching, "
                . "{$result['inventory_regenerated']} thumbnail(s) regenerated by this import "
                . "(differ from the kit by nature), "
                . "{$result['inventory_present']} present (the kit recorded no checksum, so "
                . "only presence was checked), "
                . "{$result['inventory_absent']} not here, "
                . "{$result['inventory_changed']} outstanding: different from the kit's record.",
                ($result['inventory_absent'] + $result['inventory_changed']) > 0 ? 'warn' : 'ok');
        }

        // --- 5. IS THIS A COMPLETE RECOVERY? (SS-1427) ---
        //
        // "Success must require the full declared recovery result, and partial
        // completion must name what remains missing."
        //
        // Until now the page decided success as empty($errors), and a missing
        // photograph is not an error. So a kit that brought the database back
        // and left four hundred photographs behind rendered RECOVERY KIT
        // IMPORTED SUCCESSFULLY, which is the last member of the family this
        // week's tickets have been working through: a restore reporting
        // something it did not do.
        //
        // THE ENGINE DECIDES, for the same reason it decides 'refused': the
        // page cannot tell a complete recovery from a partial one by looking
        // at an error list, because a partial one has no errors in it.
        //
        // A PARTIAL RECOVERY IS NOT A FAILURE AND MUST NOT READ AS ONE. The
        // ordinary kit inventories its media rather than bundling it -- see
        // not_bundled above -- so on a rebuilt site the ordinary outcome is
        // "the database is back, the photographs are not here yet, fetch them
        // from your backup". Calling that "COMPLETED WITH ERRORS" would be a
        // lie in the other direction and would teach the owner to ignore the
        // word error. So this is its own outcome with its own words, and
        // 'remaining' says what is outstanding in the owner's terms rather
        // than leaving them to read four counters.
        $remaining = [];
        if ($result['missing'] > 0) {
            $remaining[] = $result['missing'] . ' file(s) the database expects are not on '
                . 'disk and were not in the kit. Photographs, media and branding come back '
                . 'from your own backup -- FTP, Cloud Backup or a manual upload -- not from '
                . 'this kit.';
        }
        if ($result['inventory_absent'] > 0) {
            $remaining[] = $result['inventory_absent'] . ' file(s) were listed in the kit but not '
                . 'carried inside it, which is normal for a kit: it inventories your media '
                . 'rather than copying it. They are not on this site yet. Restore those the '
                . 'same way.';
        }
        if ($result['inventory_changed'] > 0) {
            $remaining[] = $result['inventory_changed'] . ' file(s) on this site are not the '
                . 'files the kit recorded (the checksum differs). This includes any thumbnail '
                . 'that was already on this site rather than made by this import; a thumbnail '
                . 'this import made itself is expected to differ and is not counted here. '
                . 'Check them against your own backup.';
        }
        if ($result['checksum_fail'] > 0) {
            $remaining[] = $result['checksum_fail'] . ' restored file(s) did not match the '
                . 'checksum the kit recorded. They are on disk and they are not the files '
                . 'the kit described; treat them as suspect.';
        }

        $result['remaining'] = $remaining;
        $result['complete']  = empty($result['errors']) && $remaining === [];

        if (!$result['complete'] && empty($result['errors'])) {
            $this->streamProgress('The database is restored. Some files are not here yet '
                . '-- see the list above.', 'warn');
        }

        return $result;
    }

    /**
     * Validates a recovery kit manifest. Returns array of issues (empty = valid).
     */
    /**
     * EVERYTHING THAT MUST BE TRUE BEFORE ANY DESTRUCTIVE WORK.
     *
     * SS-1428 and SS-1429. validateManifest() existed as a public method with
     * no caller anywhere -- a validator nobody ran -- and the import printed
     * the kit's version and site name without ever comparing them to this
     * install. A kit from a different site, a different mode, or a newer
     * build was applied exactly like the right one.
     *
     * WHAT IS REFUSED, and why only these:
     *
     *   A NEWER KIT. A kit from a later SnapSmack carries a later schema.
     *   Applying it to an older install leaves tables this build does not
     *   understand and columns its queries do not know about. The reverse --
     *   an older kit into this build -- is the ordinary recovery case and
     *   must keep working, which is what the schema sync below is for.
     *
     *   A MODE MISMATCH. A SMACKTALK kit into a photoblog install, or the
     *   reverse, produces a site whose content and whose renderer disagree
     *   about what it is. Nothing downstream reconciles that.
     *
     * WHAT IS REPORTED BUT NOT REFUSED, and this is the part worth reading:
     *
     *   A DIFFERENT site_uuid OR site_url. My first instinct was to refuse
     *   these and it would have broken the product's whole purpose. In a real
     *   disaster recovery the database is GONE: you install fresh, which
     *   mints a NEW site_uuid, and then import the kit. The kit's identity
     *   never matches the install's -- that is the normal path, not the
     *   exception, and refusing it would mean the recovery tool refuses to
     *   recover.
     *
     *   The thing that distinguishes the right target from the wrong one is
     *   the operator's intent, and that is captured a layer up: SS-1430 makes
     *   smack-disaster.php require this site's own address typed out before
     *   it calls in here. So a mismatch is surfaced loudly and the import
     *   proceeds. What happens to identity AFTER the restore -- a clone
     *   inheriting the original's uuid and joining the fleet as it -- is
     *   SS-1434 and is not settled here.
     *
     * @return array{refusals:string[],warnings:string[]}
     */
    public function preflightKit(array $manifest, array $settings): array {
        $refusals = $this->validateManifest($manifest);
        $warnings = [];

        // snap_version_compare() is LOADED, not hoped for. My first version
        // wrote `function_exists('snap_version_compare') && ...`, which means
        // that in any context where constants.php has not been included the
        // version guard silently passes everything -- a check that does
        // nothing when its dependency is missing, which is precisely the
        // SS-1428 fault this method exists to fix. If the comparator cannot
        // be loaded the kit is refused, because an unanswerable question
        // about schema compatibility is not a yes.
        if (!function_exists('snap_version_compare')) {
            @require_once __DIR__ . '/constants.php';
        }
        $kitVersion = trim((string)($manifest['snapsmack_version'] ?? ''));

        // WHICH VERSION THIS SITE IS, AND WHAT IF WE CANNOT TELL.
        //
        // Codex's SS-1428/1429 review FAIL. My first version read only
        // $settings['installed_version'] and then wrote
        // `$here !== '' && snap_version_compare(...)`, so on a site where
        // that row is absent or blank the whole version comparison was
        // skipped and a NEWER kit sailed through. He reproduced it: kit
        // 0.7.1000D, matching mode and identity, no installed_version, and
        // the result was {"refusals":[],"warnings":[]}.
        //
        // That contradicted the rule written four lines below it in the same
        // method -- an unanswerable compatibility question is not a yes. I
        // had guarded the case where the COMPARATOR is missing and left the
        // case where its INPUT is missing wide open: half a fail-closed
        // check, which reads as a whole one.
        //
        // WHICH SOURCE IS AUTHORITATIVE. Ruled by the PM, and it is the right
        // way round: the question here is whether the kit carries a schema
        // newer than the CODE that will query it, so the truth is the code's
        // own version, SNAPSMACK_VERSION_SHORT. The snap_settings row is a
        // record of what was installed and can lag -- mid-update, or after a
        // file-level restore that moved the code and not the database. My
        // first version read the row first and fell back to the constant,
        // which gets this backwards on exactly the sites that need the check
        // most.
        //
        // The stored value is still read, for one purpose: when the two
        // disagree, say so. That disagreement is itself worth knowing before
        // a destructive operation.
        $here = defined('SNAPSMACK_VERSION_SHORT')
            ? trim((string)SNAPSMACK_VERSION_SHORT) : '';
        $recorded = trim((string)($settings['installed_version'] ?? ''));
        if ($here === '') {
            $here = $recorded;          // no constant: the record is all there is
        } elseif ($recorded !== '' && $recorded !== $here) {
            $warnings[] = "This site runs SNAPSMACK {$here} but its settings still "
                . "record {$recorded}. The running code decides whether a kit's schema "
                . 'can be read, so the check below uses ' . $here . '.';
        }
        if ($here === '') {
            $refusals[] = 'This site does not report which SNAPSMACK version it '
                . 'runs, so the kit cannot be checked for schema compatibility. '
                . 'Refusing rather than guessing.';
        }

        if (!function_exists('snap_version_compare')) {
            $refusals[] = 'The version comparator is unavailable, so this kit cannot '
                . 'be checked against this build. Refusing rather than guessing.';
        } elseif ($kitVersion === '') {
            $refusals[] = 'The kit does not say which SNAPSMACK version produced it.';
        } elseif ($here !== '' && snap_version_compare($kitVersion, $here, '>')) {
            // $here !== '' is kept only so this branch is skipped when the
            // refusal above has already fired; it is no longer the thing
            // deciding whether the check runs at all.
            $refusals[] = "This kit was made by SNAPSMACK {$kitVersion} and this site runs "
                . "{$here}. A kit cannot be restored into an older build: it carries a "
                . 'schema this one does not understand. Update this site first.';
        }

        $kitMode = trim((string)($manifest['site_mode'] ?? ''));
        $hereMode = trim((string)($settings['site_mode'] ?? ''));
        if ($kitMode === '') {
            $refusals[] = 'The kit does not say which site mode it came from.';
        } elseif ($hereMode !== '' && $kitMode !== $hereMode) {
            $refusals[] = "This kit is from a '{$kitMode}' site and this install is "
                . "'{$hereMode}'. Restoring it would leave the content and the renderer "
                . 'disagreeing about what this site is.';
        }

        // Identity: reported, never refused. See the note above.
        $kitUuid  = trim((string)($manifest['site_uuid'] ?? ''));
        $hereUuid = trim((string)($settings['site_uuid'] ?? ''));
        if ($kitUuid !== '' && $hereUuid !== '' && $kitUuid !== $hereUuid) {
            $warnings[] = 'This kit came from a DIFFERENT installation. That is normal '
                . 'for a rebuild after a failure, and wrong if you meant to restore this '
                . "site's own kit. After the restore this site will carry the original "
                . "site's identity.";
        }
        $kitUrl  = rtrim(trim((string)($manifest['site_url'] ?? '')), '/');
        $hereUrl = rtrim(trim((string)($settings['site_url'] ?? '')), '/');
        if ($kitUrl !== '' && $hereUrl !== '' && $kitUrl !== $hereUrl) {
            $warnings[] = "This kit was exported from {$kitUrl} and this site is "
                . "{$hereUrl}.";
        }

        return ['refusals' => $refusals, 'warnings' => $warnings];
    }

    public function validateManifest(array $manifest): array {
        $issues = [];

        if (empty($manifest['export_type'])) {
            $issues[] = 'Missing export_type field.';
        } elseif ($manifest['export_type'] !== 'recovery-kit') {
            $issues[] = "Unexpected export_type: {$manifest['export_type']}";
        }

        if (empty($manifest['export_date'])) {
            $issues[] = 'Missing export_date field.';
        }

        if (empty($manifest['files'])) {
            $issues[] = 'No files listed in manifest.';
        }

        if (!isset($manifest['files']['database.sql'])) {
            $issues[] = 'No database.sql in file manifest (SQL dump missing).';
        }

        // SS-1428. core/export-engine.php writes every one of these into the
        // manifest of a recovery kit, unconditionally. A kit missing any of
        // them was not produced by this product, or was edited by hand, and
        // either way the compatibility checks in preflightKit() cannot be
        // made. Absent is refused rather than skipped: a guard that quietly
        // does nothing when its input is missing is the shape of SS-1428
        // itself.
        foreach (['snapsmack_version', 'site_mode', 'site_url', 'site_uuid'] as $field) {
            if (!array_key_exists($field, $manifest)) {
                $issues[] = "Manifest has no {$field}, so this kit cannot be checked "
                    . 'for compatibility with this site.';
            }
        }

        return $issues;
    }

    /**
     * Searches a directory tree for a specific filename.
     */
    private function findFileInTree(string $dir, string $filename): ?string {
        // Check current directory first
        if (file_exists($dir . '/' . $filename)) {
            return $dir . '/' . $filename;
        }

        // Check one level of subdirectories (archive prefix creates one level)
        $entries = @scandir($dir);
        if ($entries) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                $path = $dir . '/' . $entry;
                if (is_dir($path) && file_exists($path . '/' . $filename)) {
                    return $path . '/' . $filename;
                }
            }
        }

        return null;
    }

    /**
     * Recursively deletes a directory and its contents.
     */
    private function recursiveDelete(string $dir): void {
        if (!is_dir($dir)) return;
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getRealPath());
            } else {
                @unlink($item->getRealPath());
            }
        }
        @rmdir($dir);
    }

    // =================================================================
    // HELPERS
    // =================================================================

    /** SS-1806: the shared upload admission check, for files about to be restored. */
    private function admitImage(string $path): array {
        require_once __DIR__ . '/image-admit.php';
        return snapsmack_image_admit($path);
    }

    /** The check an upload of this file would have had: the Sound Library's for its songs, else the image one. */
    private function admitFile(string $path, string $target): array {
        require_once __DIR__ . '/sound-library.php';
        return preg_match('~^' . preg_quote(SNAP_SOUND_DIR, '~') . '/[a-f0-9]{32}\.mp3$~D', $target)
            ? snap_sound_check_mp3($path) : $this->admitImage($path);
    }

    private function loadImage(string $path, string $mime) {
        // SS-1151: never hand GD an image over the 16 MP ceiling.
        require_once __DIR__ . '/image-admit.php';
        if (!snapsmack_image_pixels_ok($path)) return false;
        // A host without GD reports "Unsupported format" for the file rather
        // than dying on an undefined function part-way through a restore.
        if (!function_exists('imagecreatefromjpeg')) return false;
        return match($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png'  => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default      => false,
        };
    }

    private function prepAlpha($resource, string $mime): void {
        if ($mime !== 'image/jpeg') {
            imagealphablending($resource, false);
            imagesavealpha($resource, true);
        }
    }

    /**
     * SS-1427 review: one spelling for a relative path, so the kit's
     * restores_to and the thumbnail regenerator's path compare equal.
     */
    private function normaliseInventoryPath(string $rel): string {
        $rel = str_replace('\\', '/', $rel);
        while (str_starts_with($rel, './')) {
            $rel = substr($rel, 2);
        }
        return ltrim($rel, '/');
    }

    private function saveImage($resource, string $path, string $mime): void {
        match($mime) {
            'image/jpeg' => imagejpeg($resource, $path, 82),
            'image/png'  => imagepng($resource, $path, 8),
            'image/webp' => imagewebp($resource, $path, 78),
            default      => imagejpeg($resource, $path, 82),
        };
    }

    /**
     * Outputs plain progress text inside the shared HTML log and flushes the buffer.
     */
    public function streamProgress(string $message, string $status = 'info'): void {
        $class = match($status) {
            'ok'    => 'success',
            'warn'  => 'warn',
            'error' => 'error',
            default => 'info',
        };
        $label = htmlspecialchars(strtoupper($status), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $text = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo "<span class='{$class}'>{$label}:</span> {$text}<br>";
        flush();
    }
}
// ===== SNAPSMACK EOF =====
