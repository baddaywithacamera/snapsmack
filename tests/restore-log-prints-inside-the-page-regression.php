<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * SS-1956 -- after a Recovery Kit import on Backup & Recovery, the restore
 * progress log sat behind the admin sidebar.
 *
 * CAUSE. smack-backup.php runs the import BEFORE it includes
 * core/admin-header.php, and SnapSmackRecovery::streamProgress() echoes each
 * log line the moment it is written. So the log was the first thing in the
 * response: ahead of <html>, outside .main, under the fixed sidebar, at every
 * width. The old smack-disaster.php had the same order; this predates the
 * SS-1945 move.
 *
 * FIX. The handler holds the engine's output in a buffer and prints it,
 * unchanged, inside the import result box.
 *
 * WHAT THIS FILE CAN AND CANNOT DO. smack-backup.php is an admin page and
 * cannot be included here and driven (see
 * restore-requires-step-up-and-typed-target-regression.php, which says the
 * same). So this EXECUTES the engine's real streamProgress() under the same
 * buffering the handler uses, which is the part that could silently fail
 * (streamProgress calls flush()), and reads the handler's SOURCE for the
 * order: buffer opened before the import, closed in a finally, printed after
 * the admin header. The rendered page at 1920/1440/1024 is measured
 * separately; this file is not that measurement.
 *
 * Run: php tests/restore-log-prints-inside-the-page-regression.php
 */
$root = dirname(__DIR__);
$failures = [];
function check(string $label, bool $ok, array &$failures): void {
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$ok) $failures[] = $label;
}

echo "SS-1956 - the restore log prints inside the page\n";

// 1. EXECUTED: the engine's real progress printer, under a buffer.
require_once $root . '/core/recovery-engine.php';
$engine = (new ReflectionClass('SnapSmackRecovery'))->newInstanceWithoutConstructor();
$outer = ob_get_level();
ob_start();
$engine->streamProgress('Copy written: backups/pre-restore_fixture.sql (90 KB).', 'ok');
$engine->streamProgress('Importing database...', 'info');
$captured = (string)ob_get_clean();
check('flush() inside streamProgress does not escape the handler\'s buffer',
    str_contains($captured, 'Copy written: backups/pre-restore_fixture.sql') && str_contains($captured, 'Importing database...'), $failures);
check('the captured log keeps the engine\'s own markup unchanged',
    str_contains($captured, "<span class='success'>OK:</span> Copy written:"), $failures);
check('the buffer level is back where it started', ob_get_level() === $outer, $failures);

// 2. SOURCE: the order in the handler and in the page.
$src = (string)file_get_contents($root . '/smack-backup.php');
$call   = strpos($src, '->importRecoveryKit(');
$open   = strrpos(substr($src, 0, $call === false ? 0 : $call), 'ob_start();');
$close  = strpos($src, '$import_log = (string)ob_get_clean();');
$final  = $close === false ? false : strrpos(substr($src, 0, $close), 'finally');
$header = strpos($src, "include 'core/admin-header.php';");
$print  = strpos($src, '<?php echo $import_log; ?>');
check('the import call exists', $call !== false, $failures);
check('a buffer is opened before the import call', $open !== false && $open < $call, $failures);
check('the buffer is closed in a finally after the call, so a thrown import still releases it',
    $close !== false && $close > $call && $final !== false && $final > $call, $failures);
check('the held log is printed after the admin header, inside the page', $print !== false && $header !== false && $print > $header, $failures);
// Single quotes throughout: a double-quoted needle would interpolate $import_log.
$boxStart = strpos($src, 'isset($import_result) && is_array($import_result)): ?>');
$nextSection = strpos($src, 'RECOVERY KIT & BREAK-GLASS');
check('the log is printed inside the import result box, before the next section',
    $print !== false && $boxStart !== false && $nextSection !== false
    && $print > $boxStart && $print < $nextSection, $failures);

// 3. The installer streams inside its own body and must not be buffered away.
$installer = (string)file_get_contents($root . '/install.php');
check('the installer recovery path is untouched (no buffer around its engine)',
    !str_contains($installer, '$import_log'), $failures);

echo $failures ? "\nFAILED: " . count($failures) . "\n" : "\nALL PASS\n";
exit($failures ? 1 : 0);
// ===== SNAPSMACK EOF =====
