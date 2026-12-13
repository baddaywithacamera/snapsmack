<?php
/**
 * SNAPSMACK - SMACKBACK File Integrity Monitor
 *
 * Admin interface for SMACKBACK: status dashboard, breach management,
 * manual verification, incident log, and settings.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';
require_once 'core/smackback.php';

// ─── LOAD SETTINGS ──────────────────────────────────────────────────────────

if (!isset($settings)) {
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")
                    ->fetchAll(PDO::FETCH_KEY_PAIR);
}

$smack_enabled    = ($settings['smackback_enabled']       ?? '0') === '1';
$smack_mode       = $settings['smackback_mode']            ?? 'lockout';
$smack_status     = $settings['smackback_status']          ?? 'clean';
$smack_breach_at  = $settings['smackback_breach_at']       ?? '';
$smack_breach_files_json = $settings['smackback_breach_files'] ?? '[]';
$smack_breach_files = json_decode($smack_breach_files_json, true) ?? [];
$smack_last_verify = $settings['smackback_last_full_verify'] ?? '';
$smack_alert_email = $settings['smackback_alert_email']    ?? '';
$smack_pageload   = ($settings['smackback_pageload_check'] ?? '0') === '1';
$smack_interval   = max(1, min(24, (int)($settings['smackback_verify_interval_hours'] ?? 6)));
$smack_hub_pending_disable = ($settings['smackback_hub_pending_disable'] ?? '0') === '1';
$smack_hub_pending_mode    = $settings['smackback_hub_pending_mode'] ?? '';

$is_breach = ($smack_status === 'breach');

// ─── ACTION: AJAX / POST ────────────────────────────────────────────────────

$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$wants_json = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
           && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// RESTORE SINGLE FILE
if ($action === 'restore' && isset($_GET['restore'])) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') csrf_verify(); // SECAUDIT 047 — GET restore must carry the token
    $path   = trim($_GET['restore']);
    $result = smackback_restore_file($path);

    $remaining = $pdo->query(
        "SELECT COUNT(*) FROM snap_file_manifest WHERE last_status IN ('tampered','truncated','corrupted','missing')"
    )->fetchColumn();

    if ((int)$remaining === 0 && $is_breach) {
        smackback_resolve_breach('restore');
    }

    if ($wants_json) {
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }
    header('Location: smack-back.php?msg=' . urlencode($result['message']));
    exit;
}

// RESTORE ALL
if ($action === 'restore_all' || isset($_GET['restore_all'])) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') csrf_verify(); // SECAUDIT 047 — GET restore-all must carry the token
    $result = smackback_restore_all_breached();

    if ($wants_json) {
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }
    $msg = $result['all_clear']
        ? 'All files restored. Breach cleared.'
        : 'Partial restore: ' . count($result['restored']) . ' restored, ' . count($result['failed']) . ' failed.';
    header('Location: smack-back.php?msg=' . urlencode($msg));
    exit;
}

// AUTHORIZE FILE ACTIONS — step-up (password + 2FA) grants a 10-min window in
// which Re-bless / Remove work, so you clear many files without re-auth each one.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['smackback_stepup'] ?? '') === '1') {
    require_once 'core/reauth.php';
    $re = reauth_verify($pdo, $_POST['reauth_password'] ?? '', $_POST['reauth_totp'] ?? '');
    if ($re['ok']) {
        reauth_grant_window('smackback_files', 10);
        $m = 'File actions authorized for 10 minutes.';
    } else {
        $m = 'Authorization failed: ' . $re['error'];
    }
    header('Location: smack-back.php?msg=' . urlencode($m));
    exit;
}

// RE-BLESS ONE FILE — trust its current on-disk contents (legit install/config).
// Requires the step-up window. Never automatic. (secaudit 029: authorized fine.)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['rebless_file'] ?? '') !== '') {
    require_once 'core/reauth.php';
    if (!reauth_window_active('smackback_files')) {
        header('Location: smack-back.php?msg=' . urlencode('Authorize with password + 2FA first.'));
        exit;
    }
    $result = smackback_rebless_file(trim($_POST['rebless_file']));
    smackback_verify_all('admin-rebless'); // recompute; clears the breach if nothing is left
    header('Location: smack-back.php?msg=' . urlencode($result['message']));
    exit;
}

// REMOVE ONE UNEXPECTED FILE — authorized delete of a leaked/dropped file.
// Requires the step-up window. Refuses baselined files (use Restore/Re-bless).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['remove_file'] ?? '') !== '') {
    require_once 'core/reauth.php';
    if (!reauth_window_active('smackback_files')) {
        header('Location: smack-back.php?msg=' . urlencode('Authorize with password + 2FA first.'));
        exit;
    }
    $result = smackback_remove_file(trim($_POST['remove_file']));
    smackback_verify_all('admin-remove-file');
    header('Location: smack-back.php?msg=' . urlencode($result['message']));
    exit;
}

// RUN FULL VERIFY
if ($action === 'run_verify' || ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['run_verify'] ?? '') === '1')) {
    $result = smackback_verify_all('admin-run-verify');

    if ($result['status'] === 'breach') {
        smackback_handle_breach(
            $result['tampered'],
            $result['missing'],
            $result['truncated'] ?? [],
            $result['corrupted'] ?? [],
            $result['unexpected'] ?? [],
            'admin-run-verify'
        );
    } else {
        $pdo->prepare(
            "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('smackback_last_full_verify', ?)
             ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
        )->execute([date('Y-m-d H:i:s')]);
        // A clean full verify means any prior breach is resolved. Clear the flag so the
        // admin isn't left locked out — previously only RESTORE cleared a breach, and
        // RESTORE reverts files to the old baseline (undoing legitimate changes).
        if ($is_breach) {
            smackback_resolve_breach('manual');
        }
    }

    if ($wants_json) {
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }

    if ($result['status'] === 'breach') {
        $parts = [];
        if (count($result['tampered']))             $parts[] = count($result['tampered'])   . ' tampered';
        if (count($result['truncated'] ?? []))      $parts[] = count($result['truncated'])  . ' truncated';
        if (count($result['corrupted'] ?? []))      $parts[] = count($result['corrupted'])  . ' corrupted';
        if (count($result['missing']))              $parts[] = count($result['missing'])    . ' missing';
        if (count($result['unexpected'] ?? []))     $parts[] = count($result['unexpected']) . ' unexpected';
        $msg = 'BREACH DETECTED: ' . implode(', ', $parts) . '.';
        if (count($result['dev_dirs'] ?? [])) {
            $msg .= ' Plus ' . count($result['dev_dirs']) . ' file(s) in dev directories (tests/, wip/, smack-central/) that should not be on this install — see DEV DIRECTORIES below.';
        }
    } elseif (count($result['dev_dirs'] ?? [])) {
        $msg = "{$result['ok']} files verified clean in {$result['duration']}s — but "
             . count($result['dev_dirs'])
             . ' file(s) sit in dev directories (tests/, wip/, smack-central/) that should not be on this install. They are NOT trusted and should be removed — see DEV DIRECTORIES below.';
    } else {
        $msg = "{$result['ok']} files verified clean in {$result['duration']}s.";
    }
    header('Location: smack-back.php?msg=' . urlencode($msg));
    exit;
}

// RUN SKIN JS SCAN
if ($action === 'run_skin_js_scan' || ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['run_skin_js_scan'] ?? '') === '1')) {
    $result = smackback_run_skin_js_scan();

    if ($wants_json) {
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }

    $summary = "Skin JS scan complete: {$result['violations']} violation(s), {$result['warnings']} warning(s).";
    header('Location: smack-back.php?msg=' . urlencode($summary));
    exit;
}


// DISMISS ONE INCIDENT (remove a single resolved-incident row from the log)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['dismiss_incident'] ?? '') !== '') {
    $iid = (int)$_POST['dismiss_incident'];
    if ($iid > 0) {
        $pdo->prepare("DELETE FROM snap_smackback_log WHERE id = ?")->execute([$iid]);
    }
    header('Location: smack-back.php?msg=' . urlencode('Incident dismissed.'));
    exit;
}

// CLEAR ENTIRE INCIDENT LOG
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['clear_incident_log'] ?? '') === '1') {
    try { $pdo->exec("DELETE FROM snap_smackback_log"); } catch (PDOException $e) { /* table absent — nothing to clear */ }
    header('Location: smack-back.php?msg=' . urlencode('Incident log cleared.'));
    exit;
}

// RE-INITIALISE BASELINE FROM DISK
// Requires the step-up window, exactly as RE-BLESS ONE FILE and REMOVE ONE FILE
// above do. SECAUDIT 017 hardening.
//
// THE ASYMMETRY THIS CLOSES: re-blessing ONE file demanded a password and 2FA.
// Re-blessing EVERY file demanded a click. This control takes whatever is on
// disk right now and declares it trustworthy for all 500-odd monitored files at
// once, which is the single most powerful thing an attacker who reached the
// admin could press: it launders tampered files into the trusted baseline
// permanently, and unlike disabling the monitor it leaves the dashboard
// looking green afterwards. It was the cheapest door in the room and the
// quietest one to walk through.
//
// The panel already warned "Do not use this if a breach is active — it would
// bless the tampered files", while the code below had a dedicated branch for
// exactly that case. A sentence of advice is not a control.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['reinit_baseline'] ?? '') === '1') {
    require_once 'core/reauth.php';
    if (!reauth_window_active('smackback_files')) {
        header('Location: smack-back.php?msg=' . urlencode('Authorize with password + 2FA first.'));
        exit;
    }

    // Record WHAT is about to be trusted, before it is trusted. Until now the
    // only trace of a re-init was the resolution word on the breach row, so a
    // baseline that absorbed tampered files left nothing saying which files
    // those were. Written first and deliberately not conditional on success:
    // an attempt that fails halfway is the one worth being able to read back.
    try {
        $pending = $pdo->query(
            "SELECT file_path FROM snap_file_manifest WHERE last_status IN ('tampered','truncated','corrupted','missing')"
        )->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $pdo->prepare(
            'INSERT INTO snap_smackback_log (detected_at, affected_files, file_count, resolution) VALUES (?, ?, ?, ?)'
        )->execute([
            date('Y-m-d H:i:s'),
            json_encode(array_values($pending)),
            count($pending),
            $is_breach ? 'reinit_during_breach' : 'reinit_clean',
        ]);
    } catch (PDOException $e) {
        // The manifest or the log table may not exist on a schema-behind spoke.
        // Never block the owner's recovery path on the audit write — but say so.
        error_log('SMACKBACK: could not record the re-initialise audit row — ' . $e->getMessage());
    }

    $ok = smackback_init_from_disk();
    if ($ok && $is_breach) {
        // Re-baselining accepts the current disk as authoritative, so the breach is
        // resolved. Clear it here — re-init alone never cleared smackback_status before,
        // which left the admin stuck on the breach screen with RESTORE (a code revert)
        // as the only exit. This path is distinct from RESTORE: no files are reverted.
        smackback_resolve_breach('reinit');
    }
    $msg = $ok ? 'Baseline re-initialised from disk. All files re-hashed.' : 'Re-init failed — check error log.';
    header('Location: smack-back.php?msg=' . urlencode($msg));
    exit;
}

// CONFIRM HUB-REQUESTED SMACKBACK DISABLE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['smackback_hub_confirm_disable'] ?? '') === '1') {
    // Same step-up auth as a local disable — confirming a hub-requested disable
    // is the same destructive transition and must not be one-click.
    require_once 'core/reauth.php';
    $re = reauth_verify($pdo, $_POST['reauth_password'] ?? '', $_POST['reauth_totp'] ?? '');
    if (!$re['ok']) {
        header('Location: smack-back.php?msg=' . urlencode('Hub disable confirm blocked — re-auth failed: ' . $re['error']));
        exit;
    }
    $upsert = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
    $upsert->execute(['smackback_enabled',            '0']);
    $upsert->execute(['smackback_hub_pending_disable', '0']);
    header('Location: smack-back.php?msg=SMACKBACK+disabled+as+requested+by+hub.');
    exit;
}

// REJECT HUB-REQUESTED SMACKBACK DISABLE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['smackback_hub_reject_disable'] ?? '') === '1') {
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
        ->execute(['smackback_hub_pending_disable', '0']);
    header('Location: smack-back.php?msg=Hub+disable+request+rejected.+SMACKBACK+remains+active.');
    exit;
}

// CONFIRM HUB-REQUESTED SMACKBACK MODE DOWNGRADE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['smackback_hub_confirm_mode'] ?? '') === '1') {
    $upsert = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
    $upsert->execute(['smackback_mode',            'alert']);
    $upsert->execute(['smackback_hub_pending_mode', '']);
    header('Location: smack-back.php?msg=SMACKBACK+mode+changed+to+alert+as+requested+by+hub.');
    exit;
}

// REJECT HUB-REQUESTED SMACKBACK MODE DOWNGRADE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['smackback_hub_reject_mode'] ?? '') === '1') {
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
        ->execute(['smackback_hub_pending_mode', '']);
    header('Location: smack-back.php?msg=Hub+mode+change+rejected.+SMACKBACK+remains+in+lockout+mode.');
    exit;
}

// SAVE SETTINGS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['save_settings'] ?? '') === '1') {
    $new_enabled    = ($_POST['smackback_enabled']       ?? '0') === '1' ? '1' : '0';
    $new_mode       = in_array($_POST['smackback_mode'] ?? '', ['alert','lockout','paranoid'], true)
                    ? $_POST['smackback_mode'] : 'lockout';
    $new_pageload   = ($_POST['smackback_pageload_check'] ?? '0') === '1' ? '1' : '0';
    $new_email      = trim($_POST['smackback_alert_email'] ?? '');

    // STEP-UP AUTH ON DISABLE (enabled -> disabled). Disabling file-integrity
    // monitoring is destructive, so it requires the admin to re-enter their
    // password (+ TOTP code when enrolled). Enabling / mode / email stay one-click.
    $was_enabled = ($settings['smackback_enabled'] ?? '0') === '1';
    if ($was_enabled && $new_enabled === '0') {
        require_once 'core/reauth.php';
        $re = reauth_verify($pdo, $_POST['reauth_password'] ?? '', $_POST['reauth_totp'] ?? '');
        if (!$re['ok']) {
            header('Location: smack-back.php?msg=' . urlencode('Disable blocked — re-auth failed: ' . $re['error']));
            exit;
        }
    }

    $upsert = $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
    );
    // Verify interval: mandatory cadence, clamped 1–24h. There is no "off".
    $new_interval = (int)($_POST['smackback_verify_interval_hours'] ?? 6);
    if ($new_interval < 1)  $new_interval = 1;
    if ($new_interval > 24) $new_interval = 24;

    $upsert->execute(['smackback_enabled',         $new_enabled]);
    $upsert->execute(['smackback_mode',             $new_mode]);
    $upsert->execute(['smackback_pageload_check',   $new_pageload]);
    $upsert->execute(['smackback_alert_email',      $new_email]);
    $upsert->execute(['smackback_verify_interval_hours', (string)$new_interval]);

    header('Location: smack-back.php?msg=Settings+saved.');
    exit;
}

// CREATE OR ROTATE A REPORTING KEY. Central approval is separate.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['create_nalert_reporting_key'] ?? '') === '1') {
    csrf_verify();
    require_once 'core/reauth.php';
    require_once 'core/network-alert-reporting-key.php';
    $authorization = reauth_verify($pdo, $_POST['reauth_password'] ?? '', $_POST['reauth_totp'] ?? '');
    $message = $authorization['error'] ?? '';
    if ($authorization['ok']) {
        try {
            $key = nalert_new_reporting_key($settings['site_url'] ?? '');
            $pdo->prepare(
                "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('network_alert_reporting_key', ?)
                 ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
            )->execute([$key]);
            $message = 'Reporting key created. Approve the public key in Smack Central before reports can count.';
        } catch (Throwable $error) {
            error_log('Network Alert: unable to create the local reporting key.');
            $message = 'The reporting key could not be saved. Check that the site URL and libsodium are available.';
        }
    }
    header('Location: smack-back.php?msg=' . urlencode($message) . '#network-alert');
    exit;
}

// SAVE NETWORK ALERT SETTINGS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['save_nalert'] ?? '') === '1') {
    require_once 'core/network-alert.php';
    $hub_owns_netalert = ($settings['hub_controls_netalert'] ?? '0') === '1';
    $na_push_enable = ($_POST['network_alert_push_enabled'] ?? '0') === '1';
    $na_up = $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
    );

    // Only write send/receive if hub doesn't own them — otherwise it would wipe hub-set values
    if (!$hub_owns_netalert) {
        $na_send    = ($_POST['network_alert_send']    ?? '0') === '1' ? '1' : '0';
        $na_receive = ($_POST['network_alert_receive'] ?? '0') === '1' ? '1' : '0';
        $na_up->execute(['network_alert_send',    $na_send]);
        $na_up->execute(['network_alert_receive', $na_receive]);
    }

    // ── Push subscription ─────────────────────────────────────────────────────
    // Load current push state to detect a change
    $cur_push_rows = $pdo->query(
        "SELECT setting_key, setting_val FROM snap_settings
         WHERE setting_key IN ('network_alert_push_enabled','network_alert_push_registered')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    $was_push_enabled    = ($cur_push_rows['network_alert_push_enabled'] ?? '0') === '1';
    $is_push_registered  = ($cur_push_rows['network_alert_push_registered'] ?? '0') === '1';

    if ($na_push_enable && !$was_push_enabled) {
        // Turning on: save enabled flag, then register with SC
        $na_up->execute(['network_alert_push_enabled', '1']);
        $na_up->execute(['network_alert_push_unregister_pending', '0']);
        nalert_register_push(NALERT_SC_URL);
    } elseif (!$na_push_enable && $was_push_enabled) {
        // Turning off: mark unregister pending, attempt now, clear if successful
        $na_up->execute(['network_alert_push_enabled',            '0']);
        $na_up->execute(['network_alert_push_unregister_pending', '1']);
        if ($is_push_registered) {
            nalert_unregister_push(NALERT_SC_URL);
        }
    }
    // No change — leave push state alone

    header('Location: smack-back.php?msg=Network+alert+settings+saved.');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['nalert_check_now'] ?? '') === '1') {
    require_once 'core/network-alert.php';
    $polled    = nalert_poll_sc(NALERT_SC_URL);
    $msg       = $polled ? "Checked — status: {$polled}" : 'Check failed (SC unreachable or not opted in to receive).';
    header('Location: smack-back.php?msg=' . urlencode($msg));
    exit;
}

// ─── LOAD PAGE DATA ─────────────────────────────────────────────────────────

$manifest_count = 0;
$skin_breakdown = [];
try {
    $manifest_count = (int) $pdo->query("SELECT COUNT(*) FROM snap_file_manifest")->fetchColumn();
    $rows = $pdo->query(
        "SELECT COALESCE(skin_id, '[core]') AS skin, COUNT(*) AS cnt
         FROM snap_file_manifest GROUP BY skin_id ORDER BY skin_id IS NULL DESC, skin_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $skin_breakdown[] = $r['skin'] . ': ' . $r['cnt'];
    }
} catch (PDOException $e) { }

$incidents = [];
try {
    $incidents = $pdo->query(
        "SELECT * FROM snap_smackback_log ORDER BY detected_at DESC LIMIT 20"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { }

$skin_js_findings_json   = $settings['skin_js_violations_json']  ?? '[]';
$skin_js_scan_at         = $settings['skin_js_scan_at']           ?? '';
$skin_js_violation_count = (int)($settings['skin_js_violation_count'] ?? 0);
$skin_js_findings        = json_decode($skin_js_findings_json, true) ?? [];
$skin_allow_custom_js    = false;

require_once 'core/network-alert.php';
$na = nalert_get_local();

// Push subscription state
$na_push_rows = [];
try {
    $na_push_rows = $pdo->query(
        "SELECT setting_key, setting_val FROM snap_settings
         WHERE setting_key IN (
             'network_alert_push_enabled',
             'network_alert_push_registered',
             'network_alert_push_unregister_pending'
         )"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (PDOException $e) { }
$na_push_enabled    = ($na_push_rows['network_alert_push_enabled']            ?? '0') === '1';
$na_push_registered = ($na_push_rows['network_alert_push_registered']         ?? '0') === '1';
$na_push_unregpend  = ($na_push_rows['network_alert_push_unregister_pending'] ?? '0') === '1';

$na_status_labels = [
    'green'       => '<span style="color:var(--success,#5a9a5a)">&#9679; Green — no advisory</span>',
    'yellow_slow' => '<span style="color:var(--warning, #cc9900)">&#9679; YELLOW (advisory) — network-wide alert active</span>',
    'yellow_fast' => '<span style="color:var(--warning, #ffcc00);font-weight:700;">&#9679; YELLOW FAST — coordinated threat detected</span>',
];
$na_status_display = $na_status_labels[$na['status']] ?? htmlspecialchars($na['status']);

$flash_msg = $_GET['msg'] ?? '';

// ─── PAGE RENDER ─────────────────────────────────────────────────────────────

$page_title = 'SMACKBACK';
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <h2>SMACKBACK — FILE INTEGRITY MONITOR</h2>
    <?php require_once __DIR__ . '/core/installer-cleanup.php'; snapsmack_render_installer_warning(); ?>

    <?php if ($flash_msg): ?>
        <div class="alert alert-success">> <?php echo htmlspecialchars($flash_msg); ?></div>
    <?php endif; ?>

    <!-- ── STATUS ──────────────────────────────────────────────────────────── -->
    <div class="box">
        <h3><?php
            if ($is_breach)        echo '⚠ BREACH DETECTED';
            elseif ($smack_enabled) echo 'STATUS';
            else                    echo 'STATUS';
        ?></h3>
        <div class="dash-grid">
            <div class="stat-box">
                <div class="stat-val"><?php
                    if (!$smack_enabled)  echo '<span class="dim">DISABLED</span>';
                    elseif ($is_breach)   echo '<span style="color:var(--danger, #cc2200)">BREACH</span>';
                    else                  echo 'CLEAN';
                ?></div>
                <div class="stat-label">SMACKBACK STATUS</div>
            </div>
            <div class="stat-box">
                <div class="stat-val"><?php echo htmlspecialchars(strtoupper($smack_mode)); ?></div>
                <div class="stat-label">RESPONSE MODE</div>
            </div>
            <div class="stat-box">
                <div class="stat-val"><?php echo number_format($manifest_count); ?></div>
                <div class="stat-label">FILES MONITORED<?php if (!empty($skin_breakdown)): ?> <span class="dim smackback-skin-breakdown">(<?php echo implode(', ', $skin_breakdown); ?>)</span><?php endif; ?></div>
            </div>
            <div class="stat-box">
                <div class="stat-val text-0-9"><?php echo $smack_last_verify ? htmlspecialchars($smack_last_verify) : '<span class="dim">Never</span>'; ?></div>
                <div class="stat-label">LAST FULL VERIFY</div>
            </div>
        </div>
    </div>

    <?php
    // ── DEV DIRECTORIES (SECAUDIT 055) ─────────────────────────────────────
    // Directories that should never exist on a live install. They are never
    // trusted by the baseline; presence is surfaced here (not a lockout — see
    // smackback_dev_dir_prefixes()).
    $sb_dev_present = [];
    foreach (smackback_dev_dir_prefixes() as $sb_dev_prefix) {
        if (is_dir(SNAPSMACK_ROOT . '/' . rtrim($sb_dev_prefix, '/'))) {
            $sb_dev_present[] = rtrim($sb_dev_prefix, '/') . '/';
        }
    }
    if ($sb_dev_present): ?>
    <div class="box smackback-danger-box">
        <h3 class="smackback-danger-text">DEV DIRECTORIES ON THIS INSTALL</h3>
        <p class="mb-16">These development directories are sitting on this install:
            <strong><?php echo htmlspecialchars(implode('  ', $sb_dev_present)); ?></strong></p>
        <p class="dim mb-16">They are not part of a release, SMACKBACK does not trust or protect them,
            and they should be deleted from the server. Deleting them is safe — they are excluded from
            the integrity baseline, so removal will not trigger a breach. They keep reappearing only if
            an old release package put them back; updating to 0.7.641D or later stops that and removes
            them automatically on the next update.</p>
    </div>
    <?php endif; ?>

    <?php if ($is_breach): ?>
    <!-- ── BREACH DETAIL ─────────────────────────────────────────────────── -->
    <div class="box smackback-danger-box">
        <h3 class="smackback-danger-text">BREACH DETAIL</h3>
        <p class="dim mb-16">Detected: <strong class="smackback-inherit-colour"><?php echo htmlspecialchars($smack_breach_at ?: 'Unknown'); ?></strong></p>
        <?php if (($settings['multisite_role'] ?? '') === 'hub'): ?>
        <p class="mb-16"><a href="smack-multisite-breaches.php">VIEW FLEET BREACH STATUS</a> <span class="dim">— last reported by each spoke; available during lockout.</span></p>
        <?php endif; ?>

        <?php require_once 'core/reauth.php'; $stepup_active = reauth_window_active('smackback_files'); ?>

        <?php if (!$stepup_active): ?>
        <form method="post" action="smack-back.php" class="smackback-authorize-form">
            <input type="hidden" name="smackback_stepup" value="1">
            <p class="dim smackback-authorize-hint">Authorize file actions (Re-bless / Remove) with your password and 2FA — valid 10 minutes.</p>
            <div class="sb-stepup-row">
                <div class="sb-stepup-field">
                    <label for="sb-reauth-password">Your password</label>
                    <input type="password" id="sb-reauth-password" name="reauth_password" placeholder="Password" autocomplete="off">
                </div>
                <div class="sb-stepup-field sb-stepup-field--code">
                    <label for="sb-reauth-totp">2FA code</label>
                    <input type="text" id="sb-reauth-totp" name="reauth_totp" placeholder="123456" inputmode="numeric" autocomplete="off">
                </div>
                <button type="submit" class="btn-smack">AUTHORIZE</button>
            </div>
        </form>
        <?php else: ?>
        <p class="smackback-authorized-note">&#10003; File actions authorized — Re-bless / Remove enabled.</p>
        <?php endif; ?>

        <?php
        $breach_status_colours = [
            'TAMPERED'   => '#cc2200',
            'MISSING'    => '#ff6600',
            'TRUNCATED'  => '#e07800',
            'CORRUPTED'  => '#cc9900',
            'UNEXPECTED' => '#ff6600',
        ];
        foreach ($smack_breach_files as $entry):
            $bp   = htmlspecialchars($entry['path'] ?? '');
            $bst  = strtoupper($entry['status'] ?? 'UNKNOWN');
            $bcol = $breach_status_colours[$bst] ?? '#cc2200';
            $is_unexpected = ($bst === 'UNEXPECTED');
        ?>
        <div class="stat-row smackback-baseline-row">
            <span class="smackback-baseline-path"><?php echo $bp; ?></span>
            <span style="color:<?php echo $bcol; ?>;font-weight:700;"><?php echo $bst; ?></span>
            <div class="sb-file-actions">
                <?php if (!$is_unexpected): ?>
                <a href="smack-back.php?action=restore&restore=<?php echo urlencode($entry['path'] ?? ''); ?>&t=<?php echo urlencode(csrf_token()); ?>"
                   class="btn-smack btn-warning mt-0"
                   onclick="return confirm('Restore <?php echo $bp; ?> from update server?');">RESTORE</a>
                <?php endif; ?>
                <form method="post" action="smack-back.php" class="m-0"
                      onsubmit="return confirm('Re-bless <?php echo $bp; ?>? Its current contents become the trusted baseline.');">
                    <input type="hidden" name="rebless_file" value="<?php echo $bp; ?>">
                    <button type="submit" class="btn-smack mt-0"<?php echo $stepup_active ? '' : ' disabled'; ?>>RE-BLESS</button>
                </form>
                <?php if ($is_unexpected): ?>
                <form method="post" action="smack-back.php" class="m-0"
                      onsubmit="return confirm('Permanently delete <?php echo $bp; ?> from this site? This cannot be undone.');">
                    <input type="hidden" name="remove_file" value="<?php echo $bp; ?>">
                    <button type="submit" class="btn-smack btn-danger mt-0"<?php echo $stepup_active ? '' : ' disabled'; ?>>REMOVE</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <div class="sb-action-row">
            <a href="smack-back.php?restore_all=1&t=<?php echo urlencode(csrf_token()); ?>"
               class="btn-smack btn-danger"
               onclick="return confirm('Restore all tampered files from the update server?');">
                RESTORE ALL TAMPERED FILES
            </a>
            <a href="smack-update.php" class="btn-smack">RUN FULL UPDATE INSTEAD</a>
        </div>
        <p class="dim smackback-section-note">
            <strong>Re-bless</strong> trusts a file's current contents (legit install/config files). <strong>Remove</strong> deletes an unexpected file (leaked or dropped). Both need password + 2FA. After resolving, change your FTP credentials and check access logs.
        </p>
    </div>
    <?php endif; ?>

    <!-- ── MANUAL VERIFICATION ───────────────────────────────────────────── -->
    <div class="box">
        <h3>MANUAL VERIFICATION</h3>
        <p class="dim mb-20">Hash all monitored files and compare against the stored baseline. Takes a fraction of a second on typical installs.</p>
        <form method="post">
            <?php csrf_field(); ?>
            <input type="hidden" name="run_verify" value="1">
            <button type="submit" class="master-update-btn">RUN FULL VERIFICATION NOW</button>
        </form>
    </div>

    <!-- ── INCIDENT LOG ──────────────────────────────────────────────────── -->
    <div class="box">
        <div class="smackback-heading-row">
            <h3 class="m-0">INCIDENT LOG</h3>
            <?php if (!empty($incidents)): ?>
            <form method="post" class="m-0"
                  onsubmit="return confirm('Clear the entire incident log? This permanently removes the recorded history of resolved integrity incidents.');">
                <?php csrf_field(); ?>
                <input type="hidden" name="clear_incident_log" value="1">
                <button type="submit" class="btn-smack btn-danger smackback-small-button">CLEAR LOG</button>
            </form>
            <?php endif; ?>
        </div>
        <?php if (empty($incidents)): ?>
            <p class="dim">No incidents recorded.</p>
        <?php else: ?>
            <p class="dim smackback-incident-intro">Each entry is a detected-then-resolved integrity incident. Expand a row to read exactly which files were affected.</p>
            <?php foreach ($incidents as $inc):
                $aff = json_decode($inc['affected_files'] ?? '[]', true);
                if (!is_array($aff)) $aff = [];
            ?>
            <details class="incident-entry smackback-incident-entry">
                <summary class="smackback-incident-summary">
                    <span title="Detected"><?php echo htmlspecialchars($inc['detected_at']); ?></span>
                    <span title="Resolved"><?php echo $inc['resolved_at'] ? htmlspecialchars($inc['resolved_at']) : '<span class="dim">Open</span>'; ?></span>
                    <span><?php echo (int)$inc['file_count']; ?> files</span>
                    <span class="dim"><?php echo $inc['resolution'] ? htmlspecialchars($inc['resolution']) : '—'; ?></span>
                    <span class="dim smackback-incident-details-label">details ▾</span>
                </summary>
                <div class="smackback-incident-body">
                    <?php if (empty($aff)): ?>
                        <p class="dim m-0 mb-10">No file list was recorded for this incident.</p>
                    <?php else: ?>
                        <ul class="input-code smackback-incident-files">
                            <?php foreach ($aff as $f): ?>
                            <li><?php echo htmlspecialchars(is_array($f) ? ($f['path'] ?? json_encode($f)) : (string)$f); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <form method="post" class="m-0">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="dismiss_incident" value="<?php echo (int)$inc['id']; ?>">
                        <button type="submit" class="btn-smack smackback-small-button">DISMISS</button>
                    </form>
                </div>
            </details>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- ── HUB PENDING DISABLE ───────────────────────────────────────────── -->
    <?php if ($smack_hub_pending_disable): ?>
    <div class="box smackback-hub-request-box">
        <h3 class="smackback-hub-request-title">⚠ HUB HAS REQUESTED SMACKBACK BE DISABLED</h3>
        <p class="smackback-hub-request-text">
            Your network hub has pushed a request to turn off file integrity monitoring on this site.
            This was held for your confirmation because disabling SMACKBACK is a high-risk action —
            a compromised hub could use it to silence tamper detection before attacking a spoke.<br><br>
            <strong>Only approve if you made this change yourself from your own hub.</strong>
        </p>
        <div class="smackback-hub-request-actions">
            <form method="post" onsubmit="return confirm('Disable SMACKBACK on this site as requested by hub?');">
                <?php csrf_field(); ?>
                <input type="hidden" name="smackback_hub_confirm_disable" value="1">
                <div class="dash-grid mb-10">
                    <div class="lens-input-wrapper">
                        <label>PASSWORD</label>
                        <input type="password" name="reauth_password" autocomplete="current-password" required>
                    </div>
                    <div class="lens-input-wrapper">
                        <label>2FA CODE <span class="dim text-0-75">(if enrolled)</span></label>
                        <input type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code" maxlength="10" placeholder="000000">
                    </div>
                </div>
                <button type="submit" class="btn-smack btn-danger">APPROVE — DISABLE SMACKBACK</button>
            </form>
            <form method="post">
                <?php csrf_field(); ?>
                <input type="hidden" name="smackback_hub_reject_disable" value="1">
                <button type="submit" class="btn-smack">REJECT — KEEP SMACKBACK ACTIVE</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── HUB PENDING MODE DOWNGRADE ───────────────────────────────────── -->
    <?php if ($smack_hub_pending_mode !== ''): ?>
    <div class="box smackback-hub-request-box">
        <h3 class="smackback-hub-request-title">⚠ HUB HAS REQUESTED SMACKBACK MODE CHANGE</h3>
        <p class="smackback-hub-request-text">
            Your network hub has pushed a request to change SMACKBACK protection mode from
            <strong>LOCKOUT</strong> to <strong><?php echo strtoupper(htmlspecialchars($smack_hub_pending_mode)); ?></strong>.
            This was held for your confirmation because downgrading protection mode is high-risk —
            a compromised hub could weaken tamper detection before attacking a spoke.<br><br>
            <strong>Only approve if you made this change yourself from your own hub.</strong>
        </p>
        <div class="smackback-hub-request-actions">
            <form method="post" onsubmit="return confirm('Change SMACKBACK mode as requested by hub?');">
                <?php csrf_field(); ?>
                <input type="hidden" name="smackback_hub_confirm_mode" value="1">
                <button type="submit" class="btn-smack btn-danger">APPROVE — CHANGE TO <?php echo strtoupper(htmlspecialchars($smack_hub_pending_mode)); ?></button>
            </form>
            <form method="post">
                <?php csrf_field(); ?>
                <input type="hidden" name="smackback_hub_reject_mode" value="1">
                <button type="submit" class="btn-smack">REJECT — KEEP LOCKOUT MODE</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── SETTINGS ─────────────────────────────────────────────────────── -->
    <div class="box">
        <h3>SETTINGS</h3>
        <?php if (($settings['hub_controls_smackback'] ?? '0') === '1'): ?>
        <div class="dash-grid">
            <div class="lens-input-wrapper">
                <label>ENABLED</label>
                <div class="read-only-display"><?php echo $smack_enabled ? 'YES' : 'NO'; ?></div>
                <span class="dim text-0-75 mt-4 d-block">⊘ MANAGED BY NETWORK HUB</span>
            </div>
            <div class="lens-input-wrapper">
                <label>RESPONSE MODE</label>
                <div class="read-only-display"><?php echo htmlspecialchars(strtoupper($smack_mode)); ?></div>
            </div>
        </div>
        <p class="dim smackback-hub-control-note">Enabled state and response mode are controlled by the network hub. Pageload check and alert email are yours to set.</p>
        <form method="post" class="mt-16">
            <?php csrf_field(); ?>
            <input type="hidden" name="save_settings" value="1">
            <input type="hidden" name="smackback_enabled" value="<?php echo $smack_enabled ? '1' : '0'; ?>">
            <input type="hidden" name="smackback_mode" value="<?php echo htmlspecialchars($smack_mode); ?>">
            <div class="dash-grid">
                <div class="lens-input-wrapper">
                    <label>
                        <input type="checkbox" name="smackback_pageload_check" value="1"<?php echo $smack_pageload ? ' checked' : ''; ?>>
                        PAGELOAD STAT CHECK
                    </label>
                    <span class="dim text-0-82">Check file mtimes on public page loads (very fast — no file reads unless mtime changed)</span>
                </div>
                <div class="lens-input-wrapper">
                    <label>ALERT EMAIL <span class="field-tip" data-tip="Leave blank to use the site admin email.">ⓘ</span></label>
                    <input type="email" name="smackback_alert_email"
                           value="<?php echo htmlspecialchars($smack_alert_email); ?>"
                           placeholder="<?php echo htmlspecialchars($settings['admin_email'] ?? $settings['site_email'] ?? ''); ?>">
                </div>
            </div>
            <div class="form-action-row">
                <button type="submit" class="master-update-btn">SAVE SETTINGS</button>
            </div>
        </form>
        <?php else: ?>
        <form method="post">
            <?php csrf_field(); ?>
            <input type="hidden" name="save_settings" value="1">

            <!-- ── MASTER SWITCH ── -->
            <div class="smackback-enable-row">
                <label class="toggle-switch smackback-enable-toggle">
                    <input type="checkbox" id="smackback_enabled_toggle" name="smackback_enabled" value="1"<?php echo $smack_enabled ? ' checked' : ''; ?>>
                    <span class="toggle-slider"></span>
                </label>
                <div>
                    <div class="smackback-enable-title">ENABLE SMACKBACK</div>
                    <div class="dim smackback-enable-hint">File integrity monitoring. Hashes PHP, JS, and CSS at baseline; re-verifies on schedule and every admin login.</div>
                </div>
            </div>

            <!-- ── DEPENDENT SETTINGS ── -->
            <div id="smackback-sub-settings"<?php echo $smack_enabled ? '' : ' style="opacity:0.38;pointer-events:none;"'; ?>>
                <div class="dash-grid">
                    <div class="lens-input-wrapper">
                        <label>RESPONSE MODE</label>
                        <label class="radio-option mb-8">
                            <input type="radio" name="smackback_mode" value="alert"<?php echo $smack_mode === 'alert' ? ' checked' : ''; ?>>
                            <strong>ALERT</strong> — banner in admin, no lockout
                        </label>
                        <label class="radio-option mb-8">
                            <input type="radio" name="smackback_mode" value="lockout"<?php echo $smack_mode === 'lockout' ? ' checked' : ''; ?>>
                            <strong>LOCKOUT</strong> (recommended) — all admin pages redirect here until resolved
                        </label>
                        <label class="radio-option">
                            <input type="radio" name="smackback_mode" value="paranoid"<?php echo $smack_mode === 'paranoid' ? ' checked' : ''; ?>>
                            <strong>PARANOID</strong> — lockout + hub breach reporting (Phase 2)
                        </label>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>PAGELOAD STAT CHECK</label>
                        <label class="toggle-switch smackback-mode-toggle">
                            <input type="checkbox" name="smackback_pageload_check" value="1"<?php echo $smack_pageload ? ' checked' : ''; ?>>
                            <span class="toggle-slider"></span>
                        </label>
                        <span class="dim text-0-82">Check file mtimes on public page loads (very fast — no file reads unless mtime changed)</span>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>VERIFY INTERVAL <span class="field-tip" data-tip="How often the full integrity scan runs. Mandatory — there is no off switch.">ⓘ</span></label>
                        <select name="smackback_verify_interval_hours">
                            <?php for ($h = 1; $h <= 24; $h++): ?>
                            <option value="<?php echo $h; ?>"<?php echo $smack_interval === $h ? ' selected' : ''; ?>><?php echo $h; ?> hour<?php echo $h === 1 ? '' : 's'; ?></option>
                            <?php endfor; ?>
                        </select>
                        <span class="dim text-0-82">Full scan runs at least this often — on admin page loads and via cron. Mandatory: integrity checks cannot be switched off, only scheduled.</span>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ALERT EMAIL <span class="field-tip" data-tip="Leave blank to use the site admin email.">ⓘ</span></label>
                        <input type="email" name="smackback_alert_email"
                               value="<?php echo htmlspecialchars($smack_alert_email); ?>"
                               placeholder="<?php echo htmlspecialchars($settings['admin_email'] ?? $settings['site_email'] ?? ''); ?>">
                    </div>
                </div>
            </div>

            <!-- ── STEP-UP AUTH (required only when DISABLING) ── -->
            <div id="smackback-reauth"<?php echo $smack_enabled ? '' : ' style="display:none;"'; ?>
                 style="border:1px solid var(--border,#333);border-radius:4px;padding:14px 16px;margin:8px 0 20px;">
                <div class="smackback-confirm-title">CONFIRM IDENTITY TO DISABLE</div>
                <div class="dim smackback-confirm-hint">
                    Turning SMACKBACK off is destructive. Enter your password (and 2FA code, if enrolled).
                    Leave blank if you're not disabling.
                </div>
                <div class="dash-grid">
                    <div class="lens-input-wrapper">
                        <label>PASSWORD</label>
                        <input type="password" name="reauth_password" autocomplete="current-password">
                    </div>
                    <div class="lens-input-wrapper">
                        <label>2FA CODE <span class="dim text-0-75">(if enrolled)</span></label>
                        <input type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code" maxlength="10" placeholder="000000">
                    </div>
                </div>
            </div>

            <div class="form-action-row">
                <button type="submit" class="master-update-btn">SAVE SETTINGS</button>
            </div>
        </form>
        <script>
        // Show the step-up auth fields only when the admin is moving the toggle
        // toward OFF (it starts visible when currently enabled).
        (function () {
            var tog = document.getElementById('smackback_enabled_toggle');
            var box = document.getElementById('smackback-reauth');
            if (tog && box) {
                tog.addEventListener('change', function () {
                    box.style.display = tog.checked ? 'none' : 'block';
                });
            }
        }());
        </script>
        <script>
        (function(){
            var tog = document.getElementById('smackback_enabled_toggle');
            var sub = document.getElementById('smackback-sub-settings');
            if (!tog || !sub) return;
            tog.addEventListener('change', function(){
                sub.style.opacity       = this.checked ? '' : '0.38';
                sub.style.pointerEvents = this.checked ? '' : 'none';
            });
        })();
        </script>
        <?php endif; // hub_controls_smackback ?>
    </div>

    <!-- ── NETWORK ALERT ─────────────────────────────────────────────────── -->
    <div class="box" id="network-alert">
        <h3>NETWORK ALERT <span class="dim smackback-layer-label">(Layer 2 — Smack Central global)</span></h3>
        <p class="dim smackback-layer-intro">
            Opt-in to the SNAPSMACK network alert system. If Smack Central detects a coordinated
            breach affecting multiple installs, it broadcasts a YELLOW alert to all opted-in sites.
            Entirely separate from your local SMACKBACK RED alerts — those never leave your server.
        </p>

        <div class="dash-grid mb-20">
            <div class="stat-box">
                <div class="stat-val text-0-9"><?php echo $na_status_display; ?><?php if ($na['since']): ?> <span class="dim text-0-75">since <?php echo htmlspecialchars($na['since']); ?></span><?php endif; ?></div>
                <div class="stat-label">CURRENT NETWORK STATUS</div>
            </div>
            <div class="stat-box">
                <div class="stat-val text-0-9"><?php echo $na['last_checked'] ? htmlspecialchars($na['last_checked']) : '<span class="dim">Never</span>'; ?></div>
                <div class="stat-label">LAST CHECKED
                    <form method="post" class="smackback-inline-form">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="nalert_check_now" value="1">
                        <button type="submit" class="btn-smack smackback-tiny-button">CHECK NOW</button>
                    </form>
                </div>
            </div>
            <?php if ($na['message']): ?>
            <div class="stat-box">
                <div class="stat-val text-0-9"><?php echo htmlspecialchars($na['message']); ?></div>
                <div class="stat-label">SC MESSAGE</div>
            </div>
            <?php endif; ?>
        </div>

        <form method="post">
            <?php csrf_field(); ?>
            <input type="hidden" name="save_nalert" value="1">
            <?php if (($settings['hub_controls_netalert'] ?? '0') === '1'): ?>
            <div class="dash-grid">
                <div class="lens-input-wrapper">
                    <label>CONTRIBUTE BREACH REPORTS</label>
                    <div class="read-only-display"><?php echo $na['send'] ? 'YES' : 'NO'; ?></div>
                    <span class="dim text-0-75 mt-4 d-block">⊘ MANAGED BY NETWORK HUB</span>
                </div>
                <div class="lens-input-wrapper">
                    <label>RECEIVE YELLOW ALERTS</label>
                    <div class="read-only-display"><?php echo $na['receive'] ? 'YES' : 'NO'; ?></div>
                </div>
            </div>
            <p class="dim smackback-hub-control-note">Send and receive settings are controlled by the network hub. Push subscription below is yours to manage.</p>
            <?php else: ?>
            <div class="dash-grid">
                <div class="lens-input-wrapper">
                    <label>
                        <input type="checkbox" name="network_alert_send" value="1"<?php echo $na['send'] ? ' checked' : ''; ?>>
                        CONTRIBUTE BREACH REPORTS TO THE NETWORK
                    </label>
                    <span class="dim text-0-82">Reports contain: site name, server IP, affected file paths, timestamps, and SHA-256 hashes. No visitor data, no content.</span>
                </div>
                <div class="lens-input-wrapper">
                    <label>
                        <input type="checkbox" name="network_alert_receive" value="1"<?php echo $na['receive'] ? ' checked' : ''; ?>>
                        RECEIVE YELLOW ALERTS
                    </label>
                    <span class="dim text-0-82">Show SC network alerts in the admin panel. You can receive without sending (courtesy opt-in).</span>
                </div>
            </div>
            <?php endif; // hub_controls_netalert ?>

            <!-- ── PUSH NOTIFICATIONS ──────────────────────────────────────── -->
            <div class="smackback-alert-section">
                <div class="smackback-alert-row">
                    <label class="toggle-switch smackback-alert-toggle">
                        <input type="checkbox" name="network_alert_push_enabled" value="1"<?php echo $na_push_enabled ? ' checked' : ''; ?> id="nalert-push-toggle">
                        <span class="toggle-slider"></span>
                    </label>
                    <div>
                        <div class="smackback-alert-title">
                            IMMEDIATE BREACH PUSH NOTIFICATIONS
                            <?php if ($na_push_enabled && $na_push_registered): ?>
                                <span class="smackback-alert-registered">&#10003; Registered with SC</span>
                            <?php elseif ($na_push_enabled && !$na_push_registered): ?>
                                <span class="smackback-alert-pending">&#9888; Registration pending</span>
                            <?php elseif ($na_push_unregpend): ?>
                                <span class="smackback-alert-pending">&#9888; Removal pending SC confirmation</span>
                            <?php endif; ?>
                        </div>
                        <div class="smackback-alert-text">
                            When enabled, Smack Central will push an alert directly to this site the moment
                            a coordinated breach is detected across the network — instead of waiting up to
                            30 minutes for the next poll.
                        </div>
                        <div class="smackback-privacy-box">
                            <strong class="smackback-privacy-title">&#9432; Privacy disclosure — read before enabling</strong>
                            Enabling this transmits your <strong>site URL</strong> and <strong>site name</strong> to Smack Central,
                            where they are stored to enable delivery. A unique push token (generated locally on your server,
                            never derived from your URL) is also stored — SC uses it to authenticate pushes so no other party
                            can spoof a network alert to your site.<br><br>
                            This is the <strong>only</strong> information retained. No visitor data, no post content, no admin credentials.<br><br>
                            <strong>To opt out:</strong> turn this off and save. Your site will send a deletion request to SC on every admin
                            page load until SC confirms the record has been removed. You can verify removal by contacting
                            <a href="mailto:privacy@snapsmack.ca" class="smackback-privacy-link">privacy@snapsmack.ca</a>.
                        </div>
                    </div>
                </div>
            </div>

            <div class="form-action-row">
                <button type="submit" class="master-update-btn">SAVE NETWORK ALERT SETTINGS</button>
            </div>
        </form>
    </div>

    <div class="box">
        <h3>REPORT SIGNING</h3>
        <?php $reportingPublicKey = nalert_reporting_public_key(
            $settings['site_url'] ?? '', $settings['network_alert_reporting_key'] ?? ''
        ); ?>
        <?php if ($reportingPublicKey !== null): ?>
        <p>Approve this public key for <?php echo htmlspecialchars($settings['site_url']); ?> in Smack Central.</p>
        <p><code><?php echo htmlspecialchars($reportingPublicKey); ?></code></p>
        <?php else: ?>
        <p>Create a key and approve its public half in Smack Central so reports can count toward Yellow Alert.</p>
        <?php endif; ?>
        <form method="post" action="smack-back.php#network-alert">
            <?php csrf_field(); ?>
            <label for="reporting-password">Password</label>
            <input id="reporting-password" type="password" name="reauth_password" autocomplete="current-password" required>
            <label for="reporting-totp">Authenticator code</label>
            <input id="reporting-totp" type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code" required>
            <button type="submit" name="create_nalert_reporting_key" value="1" class="btn-smack">
                <?php echo $reportingPublicKey === null ? 'Create reporting key' : 'Rotate reporting key'; ?>
            </button>
        </form>
    </div>

    <!-- ── SKIN JS SECURITY SCAN ────────────────────────────────────────── -->
    <div class="box">
        <h3>SKIN JS SECURITY SCAN</h3>
        <p class="dim smackback-scan-intro">
            Scans all non-base installed skins for inline JavaScript, <code>eval()</code> calls,
            <code>atob()</code>, <code>document.write()</code>, and external scripts loaded from
            untrusted domains. Base skins are always trusted.
            <strong>Violations</strong> indicate active risk. <strong>Warnings</strong> are suspicious but may be legitimate.
        </p>

        <div class="dash-grid mb-20">
            <div class="stat-box">
                <div class="stat-val text-0-9">
                    <?php if ($skin_js_scan_at): ?>
                        <?php echo htmlspecialchars($skin_js_scan_at); ?>
                        —
                        <?php if ($skin_js_violation_count > 0): ?>
                            <span class="smackback-danger-text"><?php echo $skin_js_violation_count; ?> violation(s)</span>
                        <?php else: ?>
                            <span class="msg">No violations</span>
                        <?php endif; ?>
                        <span class="dim">(<?php
                            $wc = count(array_filter($skin_js_findings, fn($f) => $f['severity'] === 'warning'));
                            echo $wc . ' warning' . ($wc !== 1 ? 's' : '');
                        ?>)</span>
                    <?php else: ?>
                        <span class="dim">Never scanned</span>
                    <?php endif; ?>
                </div>
                <div class="stat-label">LAST SCAN
                    <form method="post" class="smackback-inline-form">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="run_skin_js_scan" value="1">
                        <button type="submit" class="btn-smack smackback-tiny-button">SCAN NOW</button>
                    </form>
                </div>
            </div>
        </div>

        <?php if (!empty($skin_js_findings)):
            $by_skin = [];
            foreach ($skin_js_findings as $f) { $by_skin[$f['skin']][] = $f; }
            foreach ($by_skin as $slug => $skin_findings):
                $sv = count(array_filter($skin_findings, fn($f) => $f['severity'] === 'violation'));
                $sw = count(array_filter($skin_findings, fn($f) => $f['severity'] === 'warning'));
                $si = count(array_filter($skin_findings, fn($f) => $f['severity'] === 'info'));
        ?>
            <details class="mb-12" <?php echo $sv > 0 ? 'open' : ''; ?>>
                <summary class="smackback-skin-summary">
                    <?php echo htmlspecialchars($slug); ?>
                    <?php if ($sv > 0): ?><span class="smackback-count-violation"><?php echo $sv; ?> VIOLATION<?php echo $sv !== 1 ? 'S' : ''; ?></span><?php endif; ?>
                    <?php if ($sw > 0): ?><span class="smackback-count-warning"><?php echo $sw; ?> WARNING<?php echo $sw !== 1 ? 'S' : ''; ?></span><?php endif; ?>
                    <?php if ($si > 0 && $sv === 0 && $sw === 0): ?><span class="smackback-count-info"><?php echo $si; ?> INFO</span><?php endif; ?>
                </summary>
                <?php foreach ($skin_findings as $f):
                    $sev_color = match($f['severity']) {
                        'violation' => '#cc2200',
                        'warning'   => '#cc9900',
                        default     => '#888',
                    };
                ?>
                <div class="stat-row smackback-finding-row">
                    <span style="color:<?php echo $sev_color; ?>;font-weight:700;text-transform:uppercase;"><?php echo htmlspecialchars($f['severity']); ?></span>
                    <span class="mono"><?php echo htmlspecialchars($f['type']); ?></span>
                    <span class="smackback-finding-file"><?php echo htmlspecialchars($f['file']); ?></span>
                    <span class="text-center"><?php echo (int)$f['line']; ?></span>
                    <span class="dim"><?php echo htmlspecialchars($f['detail']); ?></span>
                </div>
                <?php endforeach; ?>
            </details>
        <?php endforeach;
        elseif ($skin_js_scan_at): ?>
            <p class="msg mb-16">✓ No findings — all installed skins are clean.</p>
        <?php endif; ?>

        <p class="dim mt-16">Skins cannot carry or enable JavaScript. Owner-authorized custom code is controlled separately in SMACK YOUR SCRIPTS UP and never weakens package validation.</p>
    </div>

    <!-- ── RE-INITIALISE BASELINE ────────────────────────────────────────── -->
    <div class="box">
        <h3>RE-INITIALISE BASELINE</h3>
        <p class="dim smackback-page-intro">
            <strong>Try a signed update first.</strong> If this breach followed a release,
            the update path re-builds the baseline itself and is the fix that was used to
            clear curbappeal.photoblogs.fyi on 11 November. Use this control only when that
            has been tried and has not worked.
            <br><br>
            Re-hash all monitored files from disk and update the baseline.
            Use this after a legitimate manual file edit.
            <strong>Do not use this if a breach is active</strong> — it would bless the tampered files.
            Requires password + 2FA, like re-blessing a single file, and the attempt is
            recorded with the list of files that were flagged at the time.
        </p>
        <form method="post"
              onsubmit="return confirm('Re-initialise from disk? Only do this after a verified legitimate change. Do NOT use during an active breach.');">
            <?php csrf_field(); ?>
            <input type="hidden" name="reinit_baseline" value="1">
            <button type="submit" class="btn-smack btn-danger">RE-INITIALISE BASELINE FROM DISK</button>
        </form>
    </div>

</div><!-- .main -->

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
