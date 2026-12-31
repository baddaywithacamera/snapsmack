<?php
/**
 * SNAPSMACK - System Update Manager
 *
 * Admin interface for the self-update system. Displays current version info,
 * checks for updates, shows changelogs and file changes, forces a backup
 * before applying updates, runs schema migrations, and provides rollback
 * capability on failure.
 *
 * Also shows skin registry notifications (new skins available, skin updates).
 *
 * FLOW (staged — each stage is a separate HTTP request to avoid timeouts):
 * 1. CHECK         — Fetch latest release info from update server
 * 2. REVIEW        — Display changelog, file changes, migration warnings
 * 3. STAGE: download  — Download zip to temp dir
 * 4. STAGE: verify    — Checksum + Ed25519 signature check
 * 5. STAGE: backup      — Forced pre-update backup
 * 6. STAGE: premigrate — Extract migrations/ from zip, run against DB BEFORE files go live
 * 7. STAGE: extract    — Extract all remaining files (DB already patched)
 * 8. STAGE: migrate    — Finalize: version bump, deprecated cleanup, asset sync
 * 9. DONE              — Success screen, or rollback on failure
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




// Bypass the maintenance lock check in core/constants.php — the updater's
// own chunk requests must not be blocked by the lock they created.
define('SNAPSMACK_IS_UPDATER', true);

// smack-update.php manages its own CSRF token (update_csrf) separately
// from the global csrf_token. Exempt from the auto-validator in auth-smack.php
// so the global check doesn't fire before our own check runs.
define('SNAPSMACK_CSRF_EXEMPT', true);
require_once 'core/auth-smack.php';
require_once 'core/updater.php';
require_once 'core/skin-registry.php';

// Fallback for sites upgrading from < 0.7.4 where constants.php
// doesn't yet define snap_version_compare().
if (!function_exists('snap_version_compare')) {
    function snap_version_compare(string $v1, string $v2, string $op = '>'): bool {
        $normalise = function (string $v): string {
            if (preg_match('/^(\d+(?:\.\d+)*)([a-z])$/i', $v, $m)) {
                return $m[1] . '.' . (ord(strtolower($m[2])) - ord('a') + 1);
            }
            return $v . '.0';
        };
        return version_compare($normalise($v1), $normalise($v2), $op);
    }
}

// ── AUTO-REPAIR MISSING MOBILE SKIN ──────────────────────────────────────────
// Repair the mobile renderer required by this site's content model:
// TELEGRAM for SMACKTALK, PHOTOGRAM for SMACKONEOUT/GRAMOFSMACK, and none for
// SMACKTHEMUP. Failure is logged but does not block the update page.
try {
    $mobile_site_mode = (string)($pdo->query(
        "SELECT setting_val FROM snap_settings WHERE setting_key='site_mode' LIMIT 1"
    )->fetchColumn() ?: 'photoblog');
} catch (Throwable $e) {
    $mobile_site_mode = 'photoblog';
}
$mobile_slug = match ($mobile_site_mode) {
    'smacktalk'             => 'telegram',
    'photoblog', 'carousel' => 'photogram',
    default                 => '',
};
if ($mobile_slug !== '' && !is_dir(__DIR__ . '/skins/' . $mobile_slug)) {
    // This site's feed. On a dev-track site that includes the dev feed, so
    // this repair can install a dev package of the mobile skin unasked.
    $mobile_remote  = skin_registry_fetch_for_site($pdo);
    if (!empty($mobile_remote['notice']) || !empty($mobile_remote['error'])) {
        // A silent path: say it in the error log (Muse 20485 #3, 20498).
        error_log('SnapSmack mobile skin repair: skin feed: ' . (string)(($mobile_remote['notice'] ?? '') ?: ($mobile_remote['error'] ?? '')));
    }
    $mobile_entry   = $mobile_remote['skins'][$mobile_slug] ?? null;
    if ($mobile_entry && !empty($mobile_entry['download_url'])) {
        skin_registry_install(
            $mobile_slug,
            $mobile_entry['download_url'],
            $mobile_entry['signature'] ?? '',
            // Skin packages and core releases are signed by the same release key.
            // Use the installed, protected key file; no database mirror is created.
            defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : ''
        );
    }
}

// --- EARLY CRON DETECTION ---
if (!isset($cron_supported)) {
    $cron_supported = false;
    $php_cli_path   = '';
    if (function_exists('exec')) {
        exec('crontab -l 2>&1', $_ct_out, $_ct_code);
        $cron_supported = ($_ct_code === 0);
        $php_cli_path   = trim(exec('which php 2>&1'));
        if (strpos($php_cli_path, '/') !== 0) $php_cli_path = '';
    }
}

// --- CSRF TOKEN ---
if (empty($_SESSION['update_csrf'])) {
    $_SESSION['update_csrf'] = bin2hex(random_bytes(32));
}
$csrf       = $_SESSION['update_csrf'];
$auto_check = false; // set true when check is triggered automatically on page load

// --- CURRENT VERSION ---
$installed_version  = SNAPSMACK_VERSION_SHORT ?? '0.0';
$installed_full     = SNAPSMACK_VERSION ?? 'Unknown';
$installed_checksum = '';

$update_track = 'stable';
try {
    $stmt = $pdo->prepare("SELECT setting_key, setting_val FROM snap_settings WHERE setting_key IN ('installed_version','installed_checksum','update_track')");
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
        if ($k === 'installed_version' && snap_version_compare($v, $installed_version, '>')) {
            $installed_version = $v;
        } elseif ($k === 'installed_checksum') {
            $installed_checksum = $v;
        } elseif ($k === 'update_track' && in_array($v, ['stable', 'dev'], true)) {
            $update_track = $v;
        }
    }
} catch (PDOException $e) {}

// --- CACHED CHECK RESULT ---
$cached_result = null;
$last_check    = null;
try {
    $stmt = $pdo->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = 'update_check_result'");
    $stmt->execute();
    $json = $stmt->fetchColumn();
    if ($json) $cached_result = json_decode($json, true);

    $stmt = $pdo->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = 'last_update_check'");
    $stmt->execute();
    $last_check = $stmt->fetchColumn();
} catch (PDOException $e) {}

// Normalise cached result — stale JSON from older versions may be missing keys
// added in later releases.  Backfill with safe defaults so the rest of the page
// never hits an undefined-key fatal.
if (is_array($cached_result)) {
    $cached_result += [
        'checked_at'          => '',
        'installed_version'   => '',
        'core_status'         => '',
        'core_update'         => null,
        'new_skins'           => [],
        'updated_skins'       => [],
        'skin_notifications'  => 0,
        'total_notifications' => 0,
        'canonical_schema_url' => '',
        'canonical_schema_sig' => '',
    ];
    if (is_array($cached_result['core_update'])) {
        $cached_result['core_update'] = _normalise_update_array($cached_result['core_update']);
    }
    // New skins are optional discoveries, not pending system updates. Strip
    // old cached gallery counts immediately so upgrading sites do not keep an
    // obsolete "26 new skins" warning until their next scheduled check.
    $cached_result['new_skins'] = [];
    $cached_result['skin_notifications'] = count($cached_result['updated_skins']);
    $cached_result['total_notifications'] = (!empty($cached_result['core_update']) ? 1 : 0)
        + count($cached_result['updated_skins']);
}

// ── STALE-CACHE GUARD ─────────────────────────────────────────────────────────
// The status card renders straight from $cached_result['core_update'] without
// re-checking it against the running version. So a cached row that advertises a
// build we've already passed — e.g. the spoke was updated out-of-band via a hub
// push while the cached check still pointed at an older version, or a "reset
// state" kept the old row — paints "UPDATE AVAILABLE" for a version OLDER than
// what's installed. Drop any cached update that isn't strictly newer than the
// running version, and persist the cleaned row so it doesn't keep resurfacing.
if (is_array($cached_result) && !empty($cached_result['core_update']['version'])
    && !snap_version_compare($cached_result['core_update']['version'], $installed_version, '>')) {
    $cached_result['core_update'] = null;
    $cached_result['core_status'] = 'up_to_date';
    try {
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('update_check_result', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([json_encode($cached_result, JSON_UNESCAPED_SLASHES)]);
    } catch (PDOException $e) {}
}

/**
 * Backfill safe defaults into an update array so no key is ever undefined.
 * Uses += (union) — existing keys are never overwritten.
 */
function _normalise_update_array(array $u): array {
    return $u + [
        'version'         => '',
        'version_full'    => '',
        'codename'        => '',
        'released'        => '',
        'changelog'       => [],
        'file_changes'    => [],
        'schema_changes'  => false,
        'download_size'   => 0,
        'requires_php'    => '8.3',
        'download_url'    => '',
        'checksum_sha256' => '',
        'signature'       => '',
    ];
}

// --- STAGED UPDATE STATE ---
// Persists between stages via session.
$stage_state = $_SESSION['update_state'] ?? null;
if (is_array($stage_state) && is_array($stage_state['update'] ?? null)) {
    $stage_state['update'] = _normalise_update_array($stage_state['update']);
    $_SESSION['update_state'] = $stage_state;
}

// --- JSON OUTPUT DETECTION ---
// When triggered by the updater modal, all responses are JSON.
// The HTML path is completely unchanged — full-page still works.
$wants_json = (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])
           && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
           || !empty($_GET['json']) || !empty($_POST['json']);

// --- ACTION HANDLER ---
$action     = $_POST['action'] ?? $_GET['action'] ?? '';
$flash_msg  = '';
$flash_type = 'info';

// CSRF validation for POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action) {
    if (!isset($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'stage' => $action, 'message' => 'CSRF validation failed. Refresh and try again.']);
            exit;
        }
        $flash_msg  = 'CSRF VALIDATION FAILED. REFRESH AND TRY AGAIN.';
        $flash_type = 'error';
        $action     = '';
    }
}

// SECURITY: `check` is state-changing — it writes the update cache and fires a
// phone-home ping — so it must arrive as POST + CSRF, exactly like the CHECK NOW
// / FORCE CHECK buttons. A GET carrying action=check (the legacy bare URL, or a
// cross-site CSRF probe via <img src=...?action=check>) is downgraded to a plain
// page load: it neither refreshes the cache nor mis-renders, closing the GET
// CSRF vector. The only state-changing actions permitted on GET are the
// session-gated stage_extract_chunk / stage_migrate_upload redirect flows below.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'check') {
    $action = '';
}

// ── PICK UP SESSION FLASH (set by chunked extract redirect) ──────────────────
if (empty($flash_msg) && !empty($_SESSION['stage_flash_msg'])) {
    $flash_msg  = $_SESSION['stage_flash_msg'];
    $flash_type = $_SESSION['stage_flash_type'] ?? 'error';
    unset($_SESSION['stage_flash_msg'], $_SESSION['stage_flash_type']);
}

// ── STAGED EXTRACT: CHUNK HANDLER (GET — outputs standalone page, then exits) ─
//
// Each call processes up to ~12 seconds of zip extraction, saves progress to
// session, and outputs a self-refreshing progress page.  When the zip is fully
// extracted it redirects back to the main update page (stage advances to
// 'extracted').  No JS required — meta-refresh only.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'stage_extract_chunk') {
    $chunk_state = $_SESSION['update_chunk_state'] ?? null;

    // Guard: if either state is gone, something went wrong — bail to main page
    if (!$chunk_state || empty($_SESSION['update_state'])) {
        header('Location: smack-update.php');
        exit;
    }

    $zip_path = $chunk_state['zip_path'];
    $offset   = (int)($chunk_state['offset'] ?? 0);

    // Sanity-check the zip still exists (temp files can vanish on shared hosts)
    if (!file_exists($zip_path)) {
        $_SESSION['stage_flash_msg']  = 'EXTRACTION FAILED: Update package not found on disk. Please start over.';
        $_SESSION['stage_flash_type'] = 'error';
        unset($_SESSION['update_state'], $_SESSION['update_chunk_state']);
        header('Location: smack-update.php');
        exit;
    }

    // Persist session to disk BEFORE starting extraction.
    // If PHP is killed mid-extraction (OOM / server timeout), the session
    // survives intact so the next meta-refresh can retry from the same offset.
    session_write_close();
    @set_time_limit(60); // ask for more time; shared host may ignore this

    $chunk = updater_extract_chunk($zip_path, $offset);

    // Re-open session to record results
    session_start();

    // Accumulate running totals
    $chunk_state['files_updated'] += $chunk['files_updated'];
    $chunk_state['files_skipped'] += $chunk['files_skipped'];
    $chunk_state['errors']         = array_merge($chunk_state['errors'], $chunk['errors']);
    $chunk_state['total']          = $chunk['total'] ?: ($chunk_state['total'] ?? 1);
    $chunk_state['offset']         = $chunk['next_offset'];
    $_SESSION['update_chunk_state'] = $chunk_state;

    if (!$chunk['success']) {
        // Fatal write error — release lock before surfacing error to admin.
        updater_release_lock();
        $_SESSION['update_state']['log'][] = [
            'label'  => 'Extraction failed',
            'status' => 'fail',
            'detail' => implode('; ', $chunk_state['errors']),
        ];
        $_SESSION['stage_flash_msg']  = 'EXTRACTION FAILED: ' . implode('; ', $chunk_state['errors']);
        $_SESSION['stage_flash_type'] = 'error';
        unset($_SESSION['update_chunk_state']);
        header('Location: smack-update.php');
        exit;
    }

    if ($chunk['done']) {
        // All entries processed — release maintenance lock, site is live again.
        updater_release_lock();
        $_SESSION['update_state']['stage'] = 'extracted';
        $_SESSION['update_state']['log'][] = [
            'label'  => 'Files extracted',
            'status' => 'ok',
            'detail' => "{$chunk_state['files_updated']} updated, {$chunk_state['files_skipped']} protected",
        ];
        unset($_SESSION['update_chunk_state']);
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode([
                'status'   => 'ok',
                'stage'    => 'extract',
                'done'     => true,
                'progress' => 100,
                'data'     => [
                    'files_written'     => $chunk_state['files_updated'],
                    'files_skipped'     => $chunk_state['files_skipped'],
                    'protected_skipped' => $chunk_state['files_skipped'],
                ],
            ]);
            exit;
        }
        header('Location: smack-update.php');
        exit;
    }

    if ($wants_json) {
        header('Content-Type: application/json');
        echo json_encode([
            'status'   => 'ok',
            'stage'    => 'extract',
            'done'     => false,
            'progress' => $pct,
            'data'     => [
                'files_written' => $chunk_state['files_updated'],
                'files_skipped' => $chunk_state['files_skipped'],
                'total'         => $total,
            ],
        ]);
        exit;
    }

    // Still extracting — render a self-refreshing progress page
    $total      = $chunk_state['total'] ?: 1;
    $done_count = $chunk_state['offset'];
    $pct        = min(99, (int)(($done_count / $total) * 100)); // cap at 99 until truly done
    $updated    = $chunk_state['files_updated'];
    $skipped    = $chunk_state['files_skipped'];

    header('Content-Type: text/html; charset=UTF-8');
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta http-equiv="refresh" content="1;url=smack-update.php?action=stage_extract_chunk">
<title>SNAPSMACK ― Extracting Update</title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body {
    background: #111; color: #ccc; font-family: 'Courier New', monospace;
    display: flex; flex-direction: column; align-items: center;
    justify-content: center; min-height: 100vh;
}
h2 { color: #39FF14; letter-spacing: 3px; font-size: 0.85rem; margin-bottom: 30px; text-transform: uppercase; }
.wrap { width: 440px; max-width: 90vw; }
.pct  { font-size: 1.6rem; color: #39FF14; text-align: center; margin-bottom: 10px; font-weight: bold; }
.bar-bg {
    background: #1a1a1a; border: 1px solid #333; border-radius: 3px;
    height: 22px; overflow: hidden; margin-bottom: 14px;
}
.bar-fill { background: #39FF14; height: 100%; width: <?php echo $pct; ?>%; }
.stats { font-size: 0.75rem; color: #777; text-align: center; line-height: 2; }
.blink { animation: bl 1.2s step-end infinite; }
@keyframes bl { 50% { opacity: 0; } }
</style>
</head>
<body>
<h2>EXTRACTING UPDATE<span class="blink"> _</span></h2>
<div class="wrap">
    <div class="pct"><?php echo $pct; ?>%</div>
    <div class="bar-bg"><div class="bar-fill"></div></div>
    <div class="stats">
        <?php echo number_format($done_count); ?> of <?php echo number_format($total); ?> entries<br>
        <?php echo number_format($updated); ?> written &nbsp;&middot;&nbsp; <?php echo number_format($skipped); ?> protected
    </div>
</div>
</body>
</html>
<?php
    exit;
}

// ── ACTION: LIVE CHECK ────────────────────────────────────────────────────────
// --- REAPPLY CURRENT VERSION ---
// Re-download and re-extract the currently installed version (useful if a release was packaged
// incorrectly and files were missing). Fetches release info for the installed version and
// begins the download stage.
if ($action === 'reapply') {
    $release_info = updater_fetch_release_info($installed_version);

    if ($release_info === false) {
        $flash_msg  = 'REAPPLY FAILED: Could not fetch release info for v' . htmlspecialchars($installed_version) . '.';
        $flash_type = 'error';
    } else {
        // Reset update state and prepare for re-download
        $_SESSION['update_state'] = [
            'stage'   => 'review',
            'update'  => [
                'version'         => $release_info['version']         ?? $installed_version,
                'version_full'    => $release_info['version_full']    ?? '',
                'codename'        => $release_info['codename']        ?? '',
                'released'        => $release_info['released']        ?? '',
                'changelog'       => $release_info['changelog']       ?? [],
                'file_changes'    => $release_info['file_changes']    ?? [],
                'schema_changes'  => $release_info['schema_changes']  ?? false,
                'download_size'   => $release_info['download_size']   ?? 0,
                'requires_php'    => $release_info['requires_php']    ?? '8.3',
                'download_url'    => $release_info['download_url']    ?? '',
                'checksum_sha256' => $release_info['checksum_sha256'] ?? '',
                'signature'       => $release_info['signature']       ?? '',
            ]
        ];
        $stage_state = $_SESSION['update_state'];
        $flash_msg  = 'Reapplying v' . htmlspecialchars($installed_version) . '. Click APPLY to download and re-extract.';
        $flash_type = 'info';
    }
}

// ── SKIN UPDATE ──────────────────────────────────────────────────────────────
if ($action === 'skin_update') {
    $slug         = $_POST['skin_slug']    ?? '';
    $download_url = $_POST['download_url'] ?? '';
    $signature    = $_POST['signature']    ?? '';
    // Skin packages and core releases are signed by the same release key.
    // release-pubkey.php is protected across updates and loaded by core/updater.php.
    $public_key   = defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : '';

    if (empty($slug) || empty($download_url)) {
        $flash_msg  = 'SKIN UPDATE FAILED: MISSING DATA. TRY CHECKING FOR UPDATES AGAIN.';
        $flash_type = 'error';
    } else {
        $result = skin_registry_install($slug, $download_url, $signature, $public_key);
        if ($result['success']) {
            skin_registry_clear_cache();
            $flash_msg  = strtoupper($result['message']);
            $flash_type = 'success';
        } else {
            $flash_msg  = 'SKIN UPDATE FAILED: ' . strtoupper($result['message']);
            $flash_type = 'error';
        }
    }
    // Re-run check so the page reflects the new skin state
    $action     = 'check';
    $auto_check = true;
}

// Safe defaults — may be overwritten by the check block below.
$core_status = 'up_to_date';
$core_update = null;
$skin_info   = $skin_info ?? ['new_skins' => [], 'updated_skins' => [], 'total_notifications' => 0];

// ── AUTO-CHECK ON PAGE LOAD ───────────────────────────────────────────────────
// Fires on every normal GET so the user sees a fresh result the moment they
// land on the page — no manual "Check" button needed.
// Exception: if we just completed an update, skip the live check. The update
// pipeline already confirmed this is the latest version — hitting the server
// again immediately often fails while PHP/opcache is still settling, producing
// a false "COULD NOT REACH UPDATE SERVER" error. Write up_to_date to cache
// instead and let the next natural check (or RETRY CHECK) hit the server.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$stage_state && !$action) {
    if (!empty($_SESSION['update_complete_log'])) {
        // Just finished an update — mark up_to_date from cache, skip live check.
        $cached_result = [
            'checked_at'          => date('c'),
            'installed_version'   => $installed_version,
            'core_status'         => 'up_to_date',
            'core_update'         => null,
            'new_skins'           => [],
            'updated_skins'       => [],
            'skin_notifications'  => 0,
            'total_notifications' => 0,
        ];
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('update_check_result', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([json_encode($cached_result, JSON_UNESCAPED_SLASHES)]);
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('last_update_check', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([date('Y-m-d H:i:s')]);
        $last_check  = date('Y-m-d H:i:s');
        $core_status = 'up_to_date';
        $core_update = null;
        $skin_info   = ['new_skins' => [], 'updated_skins' => [], 'total_notifications' => 0];
    } else {
        // Only fire a live check if the cache is stale (>6 h) or was an error.
        // Fresh non-error cache: hydrate page vars directly — no server round-trip.
        $cache_age_secs = $last_check ? (time() - strtotime($last_check)) : PHP_INT_MAX;
        $cached_ok = is_array($cached_result)
                  && ($cached_result['core_status'] ?? '') !== ''
                  && ($cached_result['core_status'] ?? '') !== 'error'
                  // A cached result computed for a different installed_version is
                  // not trustworthy — e.g. after a reset, a partial update, or a
                  // manual version bump. Don't hydrate it; fall through so the JS
                  // auto-check fetches a fresh result instead of showing a stale
                  // "up to date" that hides a newly-available version.
                  && ($cached_result['installed_version'] ?? null) === $installed_version;
        if ($cache_age_secs < 21600 && $cached_ok) {
            $core_status = $cached_result['core_status'];
            $core_update = $cached_result['core_update'] ?? null;
            $skin_info   = [
                'new_skins'           => $cached_result['new_skins']    ?? [],
                'updated_skins'       => $cached_result['updated_skins'] ?? [],
                'total_notifications' => $cached_result['skin_notifications'] ?? 0,
            ];
        } else {
            // Cache stale or missing — show current version, no auto-check.
            // User clicks CHECK NOW or the cron notifies. The spinner was flaky
            // and caused more confusion than it prevented.
            if ($cached_ok) {
                // Reuse stale cache rather than triggering a live check.
                $core_status = $cached_result['core_status'];
                $core_update = $cached_result['core_update'] ?? null;
                $skin_info   = [
                    'new_skins'           => $cached_result['new_skins']    ?? [],
                    'updated_skins'       => $cached_result['updated_skins'] ?? [],
                    'total_notifications' => $cached_result['skin_notifications'] ?? 0,
                ];
            } else {
                $core_status = 'up_to_date'; // no cache at all — safe default
            }
        }
    }
}

// ── AJAX CHECK ENDPOINT — unused; JS auto-check removed 2026-05-24.
// TODO: SECAUDIT — remove check_ajax action and dead JS in a future release.
//       Keeping for now to avoid a 404 if any cached page still posts to it.
if ($action === 'check_ajax') {
    header('Content-Type: application/json');
    // Fast mode: short timeout, single attempt, no skin registry fetch.
    // The JS retry loop drives retries; PHP must fail fast so the next
    // retry fires promptly rather than blocking for 40+ seconds per attempt.
    // Skin notifications are picked up on the full page reload after ok:true.
    $release_info_ax = updater_fetch_release_info(true);
    $skin_info_ax    = updater_check_skin_registry($pdo, true);
    $status_ax       = updater_check_status($installed_version, $release_info_ax, $installed_checksum);
    if ($status_ax !== 'error') {
        $core_upd_ax = null;
        if ($status_ax === 'update_available') {
            $core_upd_ax = [
                'version'         => $release_info_ax['version']         ?? '',
                'version_full'    => $release_info_ax['version_full']    ?? '',
                'codename'        => $release_info_ax['codename']        ?? '',
                'released'        => $release_info_ax['released']        ?? '',
                'changelog'       => $release_info_ax['changelog']       ?? [],
                'file_changes'    => $release_info_ax['file_changes']    ?? [],
                'schema_changes'  => $release_info_ax['schema_changes']  ?? false,
                'download_size'   => $release_info_ax['download_size']   ?? 0,
                'requires_php'    => $release_info_ax['requires_php']    ?? '8.3',
                'download_url'    => $release_info_ax['download_url']    ?? '',
                'checksum_sha256' => $release_info_ax['checksum_sha256'] ?? '',
                'signature'       => $release_info_ax['signature']       ?? '',
            ];
        }
        $cache_ax = [
            'checked_at'          => date('c'),
            'installed_version'   => $installed_version,
            'core_status'         => $status_ax,
            'core_update'         => $core_upd_ax,
            'new_skins'           => $skin_info_ax['new_skins']    ?? [],
            'updated_skins'       => $skin_info_ax['updated_skins'] ?? [],
            'skin_notifications'  => $skin_info_ax['total_notifications'] ?? 0,
            'total_notifications' => ($core_upd_ax ? 1 : 0) + ($skin_info_ax['total_notifications'] ?? 0),
        ];
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('update_check_result', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([json_encode($cache_ax, JSON_UNESCAPED_SLASHES)]);
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('last_update_check', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([date('Y-m-d H:i:s')]);
        echo json_encode(['ok' => true]);
    } else {
        // Cache the failure so page reloads within the next 5 minutes skip the
        // auto-check spinner and show the error state directly instead of
        // triggering another 80-second JS retry loop.
        // We deliberately DON'T clobber a previously good cache here — the
        // update_check_result write uses ON DUPLICATE KEY so it only fires when
        // there is no existing row, or we overwrite an existing error entry.
        $err_cache_ax = [
            'checked_at'          => date('c'),
            'installed_version'   => $installed_version,
            'core_status'         => 'error',
            'core_update'         => null,
            'new_skins'           => [],
            'updated_skins'       => [],
            'skin_notifications'  => 0,
            'total_notifications' => 0,
        ];
        // Only write if there is no existing non-error cache (preserve a good
        // cached result across a transient connectivity blip).
        if (!is_array($cached_result) || ($cached_result['core_status'] ?? '') === 'error') {
            try {
                $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('update_check_result', ?)
                               ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
                    ->execute([json_encode($err_cache_ax, JSON_UNESCAPED_SLASHES)]);
            } catch (PDOException $e) {}
        }
        try {
            $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('last_update_check', ?)
                           ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
                ->execute([date('Y-m-d H:i:s')]);
        } catch (PDOException $e) {}
        echo json_encode(['ok' => false]);
    }
    exit;
}

if ($action === 'check') {
    $release_info = updater_fetch_release_info();
    $skin_info    = updater_check_skin_registry($pdo);
    $core_status  = updater_check_status($installed_version, $release_info, $installed_checksum);

    $core_update = null;
    if ($core_status === 'update_available') {
        $core_update = [
            'version'         => $release_info['version']         ?? '',
            'version_full'    => $release_info['version_full']    ?? '',
            'codename'        => $release_info['codename']        ?? '',
            'released'        => $release_info['released']        ?? '',
            'changelog'       => $release_info['changelog']       ?? [],
            'file_changes'    => $release_info['file_changes']    ?? [],
            'schema_changes'  => $release_info['schema_changes']  ?? false,
            'download_size'   => $release_info['download_size']   ?? 0,
            'requires_php'    => $release_info['requires_php']    ?? '8.3',
            'download_url'    => $release_info['download_url']    ?? '',
            'checksum_sha256' => $release_info['checksum_sha256'] ?? '',
            'signature'       => $release_info['signature']       ?? '',
        ];
    }

    if ($core_status === 'error') {
        // Don't clobber a good cache with a transient network failure.
        // Update the check timestamp so we don't retry on the very next page load,
        // then fall back to the last known-good cache if one exists.
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('last_update_check', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([date('Y-m-d H:i:s')]);
        $last_check = date('Y-m-d H:i:s');

        $prev_ok = is_array($cached_result)
               && ($cached_result['core_status'] ?? '') !== ''
               && ($cached_result['core_status'] ?? '') !== 'error';
        if ($prev_ok) {
            // Restore page vars from last good cache; show a soft warning on manual check.
            $core_status = $cached_result['core_status'];
            $core_update = $cached_result['core_update'] ?? null;
            $skin_info   = [
                'new_skins'           => $cached_result['new_skins']    ?? [],
                'updated_skins'       => $cached_result['updated_skins'] ?? [],
                'total_notifications' => $cached_result['skin_notifications'] ?? 0,
            ];
            if (!$auto_check) {
                $checked_date = date('M j', strtotime($cached_result['checked_at'] ?? 'now'));
                $flash_msg  = 'COULD NOT REACH UPDATE SERVER — SHOWING LAST KNOWN STATE FROM ' . strtoupper($checked_date) . '.';
                $flash_type = 'warning';
            }
        } else {
            $flash_msg  = 'COULD NOT REACH UPDATE SERVER. CHECK YOUR CONNECTION.';
            $flash_type = 'error';
        }
    } else {
        // Successful check — write to cache.
        $cached_result = [
            'checked_at'          => date('c'),
            'installed_version'   => $installed_version,
            'core_status'         => $core_status,
            'core_update'         => $core_update,
            'new_skins'           => $skin_info['new_skins'],
            'updated_skins'       => $skin_info['updated_skins'],
            'skin_notifications'  => $skin_info['total_notifications'],
            'total_notifications' => ($core_update ? 1 : 0) + $skin_info['total_notifications'],
        ];
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('update_check_result', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([json_encode($cached_result, JSON_UNESCAPED_SLASHES)]);
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('last_update_check', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([date('Y-m-d H:i:s')]);
        $last_check = date('Y-m-d H:i:s');

        if (!$auto_check) {
            if ($core_status === 'up_to_date' && $skin_info['total_notifications'] === 0) {
                $flash_msg  = 'SYSTEM IS UP TO DATE.';
                $flash_type = 'success';
            } else {
                $notifications = [];
                if ($core_update) $notifications[] = "Core update available: v{$core_update['version']}";
                if (count($skin_info['updated_skins']) > 0) $notifications[] = count($skin_info['updated_skins']) . " skin update(s) available";
                $flash_msg  = strtoupper(implode(' / ', $notifications));
                $flash_type = 'warning';
            }
        }
    }

    if ($wants_json) {
        header('Content-Type: application/json');
        $up_to_date = ($core_status === 'up_to_date' && $skin_info['total_notifications'] === 0);
        echo json_encode([
            'status'  => ($core_status === 'error') ? 'error' : 'ok',
            'stage'   => $up_to_date ? 'up_to_date' : 'review',
            'message' => $flash_msg,
            'data'    => [
                'up_to_date'     => $up_to_date,
                'version'        => $core_update['version']       ?? null,
                'version_full'   => $core_update['version_full']  ?? null,
                'codename'       => $core_update['codename']      ?? null,
                'released'       => $core_update['released']      ?? null,
                'changelog'      => $core_update['changelog']     ?? [],
                'file_changes'   => $core_update['file_changes']  ?? [],
                'schema_changes' => $core_update['schema_changes'] ?? false,
                'download_size'  => $core_update['download_size'] ?? 0,
                'csrf_token'     => $csrf,
            ],
        ]);
        exit;
    }
}

// ── STAGED UPDATE: CANCEL ─────────────────────────────────────────────────────
if ($action === 'cancel_update') {
    if (!empty($stage_state['zip_path'])) @unlink($stage_state['zip_path']);
    updater_release_lock(); // no-op if lock doesn't exist; safe to call always
    unset($_SESSION['update_state'], $_SESSION['update_complete_log'], $_SESSION['update_chunk_state']);
    $stage_state = null;
    $flash_msg   = 'UPDATE CANCELLED.';
    $flash_type  = 'info';
}

// ── RESET UPDATE STATE ────────────────────────────────────────────────────────
// Clears all cached update state from session and snap_settings so the update
// check runs fresh. Resets installed_version to match the running constants.php
// value, which is the ground truth on shared hosts where the update can fail
// after file extraction but before finalisation.
// ── REPAIR SIGNING KEY ────────────────────────────────────────────────────────
// ── ACCEPT ROOT-KEY-SIGNED KEY ROTATION ───────────────────────────────────────────
if ($action === 'accept_key_rotation') {
    $rotation     = $_SESSION['pending_key_rotation'] ?? null;
    $repair_error = '';
    if ($rotation && !empty($rotation['new_pubkey']) && updater_repair_pubkey($rotation['new_pubkey'], $repair_error)) {
        unset($_SESSION['pending_key_rotation'],
              $_SESSION['update_state'], $_SESSION['update_complete_log'],
              $_SESSION['update_chunk_state']);
        $stage_state = null;
        $flash_msg  = 'SIGNING KEY UPDATED VIA ROOT-KEY-SIGNED ROTATION. RESET STATE AND CHECK FOR UPDATES TO CONTINUE.';
        $flash_type = 'success';
    } else {
        $flash_msg  = 'KEY ROTATION FAILED: ' . strtoupper($repair_error ?: 'NO VALID ROTATION DATA IN SESSION.');
        $flash_type = 'error';
    }
}

if ($action === 'repair_pubkey') {
    $new_key = trim($_POST['new_pubkey'] ?? '');
    $repair_error = '';
    if (updater_repair_pubkey($new_key, $repair_error)) {
        // Reset update state so the page re-downloads and verifies with new key
        unset($_SESSION['update_state'], $_SESSION['update_complete_log'],
              $_SESSION['update_chunk_state']);
        $stage_state = null;
        $flash_msg  = 'SIGNING KEY UPDATED. RESET UPDATE STATE AND TRY AGAIN.';
        $flash_type = 'success';
    } else {
        $flash_msg  = 'KEY UPDATE FAILED: ' . strtoupper($repair_error);
        $flash_type = 'error';
    }
}

if ($action === 'reset_update_state') {
    // Clear session
    unset($_SESSION['update_state'], $_SESSION['update_complete_log'],
          $_SESSION['update_chunk_state'], $_SESSION['update_backup_file']);
    $stage_state = null;

    // Force a fresh check WITHOUT discarding the last-known-good cache.
    // Previously this DELETE'd update_check_result too, which removed the only
    // fallback — so the very next check (a single fast attempt on a slow
    // outbound link) hard-failed with "COULD NOT REACH UPDATE SERVER" instead
    // of falling back to last-known-good. Keep the cached result as a fallback;
    // just age out last_update_check so a fresh check fires, and drop the
    // checksum so a same-version rebuild is re-detected.
    $pdo->exec("DELETE FROM snap_settings WHERE setting_key = 'installed_checksum'");
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('last_update_check', '2000-01-01 00:00:00')
                   ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")->execute();

    // Reset installed_version to what constants.php says — the protected file
    // is the reliable source of truth when an update has partially applied.
    $canonical = SNAPSMACK_VERSION_SHORT;
    $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('installed_version', ?)
                           ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
    $stmt->execute([$canonical]);
    $installed_version = $canonical;

    $flash_msg  = 'UPDATE STATE RESET. INSTALLED VERSION SET TO ' . $canonical . '.';
    $flash_type = 'success';
}

// ── STAGED UPDATE: STAGE 1 — DOWNLOAD ────────────────────────────────────────
// Prefer the cached check result (normal update flow). Fall back to the session
// update data set by the reapply action so the APPLY button works after reapply
// even when no update notification is cached in snap_settings.
$_stage_download_update = $cached_result['core_update'] ?? null;
if (empty($_stage_download_update) && !empty($_SESSION['update_state']['update'])) {
    $_stage_download_update = $_SESSION['update_state']['update'];
}
if ($action === 'stage_download' && !empty($_stage_download_update)) {
    $update       = $_stage_download_update;
    $required_php = $update['requires_php'] ?? '8.3';

    if (version_compare(PHP_VERSION, $required_php, '<')) {
        $flash_msg  = "UPDATE REQUIRES PHP {$required_php}+. YOU ARE RUNNING " . PHP_VERSION . ".";
        $flash_type = 'error';
    } else {
        $dl_error     = '';
        $download_url = $update['download_url'] ?? '';
        if ($download_url === '') {
            $flash_msg  = 'NO DOWNLOAD URL — RUN "CHECK FOR UPDATES" AGAIN.';
            $flash_type = 'error';
        } else {
            $zip_path = updater_download($download_url, $dl_error);
            if ($zip_path === false) {
                $flash_msg  = "DOWNLOAD FAILED: {$dl_error}";
                $flash_type = 'error';
                if ($wants_json) {
                    header('Content-Type: application/json');
                    echo json_encode(['status' => 'error', 'stage' => 'download', 'message' => $flash_msg]);
                    exit;
                }
            } else {
                $size_mb = number_format(filesize($zip_path) / 1048576, 1);
                $_SESSION['update_state'] = [
                    'stage'    => 'downloaded',
                    'zip_path' => $zip_path,
                    'update'   => $update,
                    'log'      => [['label' => 'Package downloaded', 'status' => 'ok', 'detail' => "{$size_mb} MB"]],
                ];
                $stage_state = $_SESSION['update_state'];
                if ($wants_json) {
                    header('Content-Type: application/json');
                    echo json_encode([
                        'status'  => 'ok',
                        'stage'   => 'download',
                        'message' => 'Package downloaded.',
                        'data'    => ['bytes' => filesize($zip_path), 'filename' => basename($zip_path)],
                    ]);
                    exit;
                }
            }
        }
    }
}

// ── STAGED UPDATE: STAGE 2 — VERIFY ──────────────────────────────────────────
if ($action === 'stage_verify'
    && !empty($stage_state)
    && ($stage_state['stage'] ?? '') === 'downloaded'
) {
    $update   = $stage_state['update'];
    $zip_path = $stage_state['zip_path'];
    $verify_error = '';

    if (!updater_verify_package($zip_path, $update['checksum_sha256'] ?? '', $update['signature'] ?? '', $verify_error)) {
        $flash_msg  = "VERIFICATION FAILED: {$verify_error}";
        $flash_type = 'error';
        @unlink($zip_path);
        unset($_SESSION['update_state']);
        $stage_state = null;
        // If signature failed, check for a root-key-signed rotation announcement
        if (stripos($verify_error, 'signature') !== false) {
            $rotation = updater_fetch_key_rotation();
            if ($rotation) {
                $_SESSION['pending_key_rotation'] = $rotation;
            } else {
                unset($_SESSION['pending_key_rotation']);
            }
        }
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'stage' => 'verify', 'message' => $flash_msg]);
            exit;
        }
    } else {
        $_SESSION['update_state']['stage'] = 'verified';
        $_SESSION['update_state']['log'][] = ['label' => 'Signature verified', 'status' => 'ok', 'detail' => 'SHA-256 + Ed25519 OK'];
        $stage_state = $_SESSION['update_state'];
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode([
                'status'  => 'ok',
                'stage'   => 'verify',
                'message' => 'Signature verified.',
                'data'    => ['checksum_ok' => true, 'signature_ok' => true],
            ]);
            exit;
        }
    }
}

// ── STAGED UPDATE: STAGE 3 — BACKUP ──────────────────────────────────────────
if ($action === 'stage_backup'
    && !empty($stage_state)
    && ($stage_state['stage'] ?? '') === 'verified'
) {
    $backup_error = '';
    if (!isset($_SESSION['update_state']['backup_progress'])) {
        $_SESSION['update_state']['backup_progress'] = [];
    }
    $backup_file = updater_backup_step($_SESSION['update_state']['backup_progress'], $backup_error);

    if ($backup_file === false) {
        $flash_msg  = "BACKUP FAILED: {$backup_error}. UPDATE ABORTED.";
        $flash_type = 'error';
        @unlink($stage_state['zip_path'] ?? '');
        unset($_SESSION['update_state']);
        $stage_state = null;
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'stage' => 'backup', 'message' => $flash_msg]);
            exit;
        }
    } elseif ($backup_file === null) {
        $progress = $_SESSION['update_state']['backup_progress'];
        $done = (int)($progress['table'] ?? 0);
        $total = count($progress['tables'] ?? []);
        $_SESSION['update_state']['log'] = array_values(array_filter(
            $_SESSION['update_state']['log'] ?? [],
            static fn($row) => ($row['label'] ?? '') !== 'Backup in progress'
        ));
        $_SESSION['update_state']['log'][] = [
            'label' => 'Backup in progress', 'status' => 'warn',
            'detail' => $done . ' of ' . $total . ' tables complete',
        ];
        $stage_state = $_SESSION['update_state'];
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'progress', 'stage' => 'backup', 'message' => 'Backup continuing.']);
            exit;
        }
    } else {
        unset($_SESSION['update_state']['backup_progress']);
        $_SESSION['update_state']['stage']       = 'backed_up';
        $_SESSION['update_state']['backup_file'] = $backup_file;
        $_SESSION['update_backup_file']          = $backup_file; // keep for rollback button
        $_SESSION['update_state']['log'][]       = ['label' => 'Backup created', 'status' => 'ok', 'detail' => basename($backup_file)];
        $stage_state = $_SESSION['update_state'];
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode([
                'status'  => 'ok',
                'stage'   => 'backup',
                'message' => 'Backup created.',
                'data'    => ['backup_path' => basename($backup_file)],
            ]);
            exit;
        }
    }
}

// ── STAGED UPDATE: STAGE 5 — PRE-MIGRATE ────────────────────────────────────
//
// Extract migrations/ from the zip and run pending migrations against the live
// DB BEFORE any PHP files are overwritten. This prevents PDO 500 errors when
// new code references tables or columns that the migration would have added.
if ($action === 'stage_premigrate'
    && !empty($stage_state)
    && ($stage_state['stage'] ?? '') === 'backed_up'
) {
    $zip_path    = $stage_state['zip_path'] ?? '';
    $mig_extract = updater_extract_migrations_only($zip_path);

    foreach ($mig_extract['errors'] as $e) {
        $_SESSION['update_state']['log'][] = ['label' => 'Migration extract warning', 'status' => 'warn', 'detail' => $e];
    }

    if (!$mig_extract['success']) {
        $flash_msg  = 'FAILED TO STAGE MIGRATION FILES. NOTHING WAS ROLLED BACK AUTOMATICALLY. '
                    . updater_recovery_steps($stage_state['backup_file'] ?? '');
        $flash_type = 'error';
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'stage' => 'premigrate', 'message' => $flash_msg, 'data' => ['rolled_back' => false]]);
            exit;
        }
    } else {
        $_SESSION['update_state']['log'][] = [
            'label'  => 'Migration files staged',
            'status' => 'ok',
            'detail' => $mig_extract['count'] . ' file(s) extracted from package',
        ];

        $migrations     = updater_find_migrations($pdo);
        $_premig_update = $stage_state['update'] ?? [];
        $migrate_result = updater_run_migrations(
            $pdo,
            $migrations,
            (string)($_premig_update['canonical_schema_url'] ?? ''),
            (string)($_premig_update['canonical_schema_sig'] ?? '')
        );

        if (!$migrate_result['success']) {
            $flash_msg  = 'PRE-MIGRATION FAILED. NOTHING WAS ROLLED BACK AUTOMATICALLY. Errors: ' . implode('; ', $migrate_result['errors'])
                        . '. ' . updater_recovery_steps($stage_state['backup_file'] ?? '');
            $flash_type = 'error';
            $_SESSION['update_state']['log'][] = ['label' => 'Pre-migration failed — not rolled back', 'status' => 'fail', 'detail' => implode('; ', $migrate_result['errors'])];
            $stage_state = $_SESSION['update_state'];
            if ($wants_json) {
                header('Content-Type: application/json');
                echo json_encode(['status' => 'error', 'stage' => 'premigrate', 'message' => $flash_msg, 'data' => ['rolled_back' => false]]);
                exit;
            }
        } else {
            $mig_detail = !empty($migrate_result['applied'])
                ? implode(', ', $migrate_result['applied'])
                : 'none pending';
            $_SESSION['update_state']['log'][] = [
                'label'  => 'Schema + migrations (pre-extract)',
                'status' => 'ok',
                'detail' => $mig_detail,
            ];
            $_SESSION['update_state']['stage'] = 'premigrated';
            $stage_state = $_SESSION['update_state'];
            if ($wants_json) {
                header('Content-Type: application/json');
                echo json_encode([
                    'status'  => 'ok',
                    'stage'   => 'premigrate',
                    'message' => 'Database patched. Ready to extract files.',
                    'data'    => ['migrations_applied' => count($migrate_result['applied'] ?? [])],
                ]);
                exit;
            }
        }
    }
}

// ── STAGED UPDATE: STAGE 4 — EXTRACT (initialises chunked extraction) ─────────
//
// Rather than extracting the entire zip in one request (which times out on
// shared hosts with large font files), we initialise chunk state here and
// immediately redirect to the GET chunk handler.  The chunk handler processes
// the zip in ≤12-second bursts, auto-continuing via meta-refresh, until all
// files are extracted — then it redirects back here with stage = 'extracted'.
if ($action === 'stage_extract'
    && !empty($stage_state)
    && ($stage_state['stage'] ?? '') === 'premigrated'
) {
    // Acquire maintenance lock before first extraction chunk.
    // Public requests will 503 until updater_release_lock() is called.
    updater_acquire_lock($pdo);

    $_SESSION['update_chunk_state'] = [
        'zip_path'      => $stage_state['zip_path'],
        'offset'        => 0,
        'files_updated' => 0,
        'files_skipped' => 0,
        'errors'        => [],
        'total'         => 0,
    ];
    if ($wants_json) {
        // XHR path: don't redirect — JS will poll stage_extract_chunk itself
        header('Content-Type: application/json');
        echo json_encode(['status' => 'ok', 'stage' => 'extract', 'message' => 'Extraction initialised.', 'data' => ['polling' => true]]);
        exit;
    }
    header('Location: smack-update.php?action=stage_extract_chunk');
    exit;
}

// ── STAGED UPDATE: STAGE 5 — MIGRATE + FINALIZE ──────────────────────────────
if ($action === 'stage_migrate'
    && !empty($stage_state)
    && ($stage_state['stage'] ?? '') === 'extracted'
) {
    $update     = $stage_state['update'];
    $migrations = updater_find_migrations($pdo);

    // Always run migrations — even with no .sql files, updater_run_migrations()
    // opens with a canonical schema diff that creates any missing tables or columns.
    // Skipping this when $migrations is empty was causing new tables (e.g.
    // snap_ohsnap_keys) to never be created on installs that had no pending SQL files.
    // Pass the remote canonical schema URL so the updater fetches the authoritative
    // schema from snapsmack.ca rather than relying solely on the on-disk copy.
    $migrate_result = updater_run_migrations(
        $pdo,
        $migrations,
        (string)($update['canonical_schema_url'] ?? ''),
        (string)($update['canonical_schema_sig']  ?? '')
    );

    if (!$migrate_result['success']) {
        $flash_msg  = 'MIGRATION FAILED. NOTHING WAS ROLLED BACK AUTOMATICALLY. Errors: ' . implode('; ', $migrate_result['errors'])
                    . '. ' . updater_recovery_steps($stage_state['backup_file'] ?? '');
        $flash_type = 'error';
        $_SESSION['update_state']['log'][] = ['label' => 'Migrations failed — not rolled back', 'status' => 'fail', 'detail' => implode('; ', $migrate_result['errors'])];
        $stage_state = $_SESSION['update_state'];
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode([
                'status'  => 'error',
                'stage'   => 'migrate',
                'message' => $flash_msg,
                'data'    => ['rollback_available' => false, 'rolled_back' => false],
            ]);
            exit;
        }
    } else {
        $schema_detail = !empty($migrate_result['schema']['created'])
            ? 'Tables created: ' . implode(', ', $migrate_result['schema']['created'])
            : '';
        $mig_detail = !empty($migrate_result['applied'])
            ? implode(', ', $migrate_result['applied'])
            : 'none';
        $_SESSION['update_state']['log'][] = [
            'label'  => 'Schema sync + migrations',
            'status' => 'ok',
            'detail' => trim("Schema: {$schema_detail} | SQL files: {$mig_detail}", ' |'),
        ];
    }

    if ($flash_type !== 'error') {
        updater_set_version($pdo, $update['version'], $update['version_full'] ?? "Alpha {$update['version']}", $update['codename'] ?? '', $update['checksum_sha256'] ?? '');
        $_SESSION['update_state']['log'][] = ['label' => 'Version updated', 'status' => 'ok', 'detail' => "v{$installed_version} → v{$update['version']}"];

        // Auto-remove files renamed/removed upstream that still linger — the updater
        // picking up after itself. Whitelist-only (UPDATER_DEPRECATED_FILES), never a
        // tree scan or user files, and only after Ed25519 verification (secaudit 029
        // intent preserved). SMACKBACK re-baselines below so they don't re-flag.
        $dep_result = updater_remove_known_orphans($update['version']);
        if (!empty($dep_result['removed'])) {
            $_SESSION['update_state']['log'][] = ['label' => 'Orphaned files', 'status' => 'ok', 'detail' => 'Cleaned up ' . count($dep_result['removed']) . ' known orphan(s): ' . implode(', ', $dep_result['removed'])];
        }
        if (!empty($dep_result['failed'])) {
            $_SESSION['update_state']['log'][] = ['label' => 'Orphaned files', 'status' => 'warn', 'detail' => 'Could not remove (check file permissions): ' . implode(', ', $dep_result['failed'])];
        }

        $pdo->exec("DELETE FROM snap_settings WHERE setting_key = 'update_check_result'");

        // SMACKBACK: refresh the file-integrity manifest.
        //
        // SS-1284: this used to be gated on `file_exists($smack_zip)`. The
        // re-baseline does not READ the package — it hashes the freshly-extracted
        // files on disk — so that guard only ever meant "an update just ran".
        // When the shared temp directory let another vhost's cleanup delete the
        // package first (strathmore.pics, 2026-11-11, 03:57:05), the guard went
        // false, this ENTIRE BLOCK was skipped without a single log line, the
        // version was still stamped, the update reported success, and the next
        // cron verify flagged the six files the update had rewritten: false
        // BREACH -> LOCKOUT on a live site. Never gate integrity bookkeeping on a
        // file it does not use, and never skip it silently.
        $smack_zip         = $stage_state['zip_path'] ?? '';
        $smack_zip_missing = ($smack_zip === '' || !file_exists($smack_zip));
        if ($smack_zip_missing) {
            // HARD FAILURE, not a skip. The re-baseline still runs (disk is the
            // trusted source), but a package that vanished mid-update means we
            // cannot vouch for what happened, so an existing breach is NOT
            // auto-cleared and the operator is told in the update log.
            error_log('SnapSmack updater: update package missing at finalize ('
                . ($smack_zip !== '' ? $smack_zip : 'no path in stage state')
                . ') — shared temp dir or premature cleanup. See SS-1284.');
            $_SESSION['update_state']['log'][] = [
                'label'  => 'Update package',
                'status' => 'fail',
                'detail' => 'Package was gone before finalize. Re-baselining from disk anyway; '
                          . 'an existing breach will NOT be auto-cleared. See SS-1284.',
            ];
        }

        require_once __DIR__ . '/core/smackback.php';
        // Re-baseline from the freshly-extracted, Ed25519-verified disk — NOT the
        // in-zip manifest. The signed manifest can't enumerate per-install files
        // (db.php, sc-config.php, release-pubkey.php), so baselining from it left
        // those reading as UNEXPECTED under PARANOID → fleet-wide false-breach
        // LOCKOUT on every update. Disk == the signed release here (verified before
        // staging), the same trust basis the installer uses (install.php uses
        // init_from_disk too); it captures the full monitored state and prunes
        // orphans so nothing false-trips. (See project_smackback_false_breach_lockout.)
        $smack_ok     = smackback_init_from_disk();
        $smack_detail = $smack_ok
            ? 'Baseline rebuilt from verified on-disk files'
            : 'Re-baseline failed — check error log';
        // Auto-clear a stale breach after a successful re-baseline by EITHER method.
        // The update reaching this point was Ed25519-verified before staging, so the
        // freshly-extracted disk shares the same trust basis as the in-zip signed
        // manifest (0.7.263 posture: a signed update is trusted to re-baseline + clear,
        // never LOCKOUT). The prune in smackback_init_from_disk() guarantees no orphaned
        // row survives to re-trip the breach on the next verify.
        // SS-1284: withheld when the package vanished — see above.
        if ($smack_ok && !$smack_zip_missing && function_exists('smackback_resolve_breach')) {
            $smack_prev_status = $pdo->query(
                "SELECT setting_val FROM snap_settings WHERE setting_key = 'smackback_status'"
            )->fetchColumn();
            if ($smack_prev_status === 'breach') {
                smackback_resolve_breach('update');
            }
        }
        if (!$smack_ok) {
            error_log('SnapSmack updater: SMACKBACK re-baseline FAILED at finalize — '
                . 'the manifest still describes the PRE-UPDATE files and the next '
                . 'verify will false-breach. See SS-1284.');
        }
        $_SESSION['update_state']['log'][] = [
            'label'  => 'SMACKBACK manifest',
            'status' => $smack_ok ? 'ok' : 'fail',
            'detail' => $smack_detail,
        ];

        updater_cleanup();
        updater_prune_backups(3);

        // Asset sync: fetch any fonts or JS engines missing after the update.
        require_once __DIR__ . '/core/asset-sync.php';
        asset_sync_bust_cache(); // discard cached manifest — new release may add assets
        $sync_msg = asset_sync_run();
        if ($sync_msg !== null) {
            $_SESSION['update_state']['log'][] = ['label' => 'Asset sync', 'status' => 'ok', 'detail' => $sync_msg];
        }

        // Backfill color_family for any pre-existing hex-colour tags.
        require_once __DIR__ . '/core/snap-tags.php';
        $backfilled = snap_backfill_color_families($pdo);
        if ($backfilled > 0) {
            $_SESSION['update_state']['log'][] = ['label' => 'Colour tag backfill', 'status' => 'ok', 'detail' => "{$backfilled} hex tag(s) classified"];
        }

        // Reconcile public routing plus CMS-owned robots.txt, llms.txt,
        // security.txt, and sitemap cache. The same helper is used by local,
        // uploaded-package, and fleet update paths.
        $public_reconcile = updater_reconcile_public_site($pdo);
        $_SESSION['update_state']['log'][] = [
            'label'  => 'Public site files',
            'status' => $public_reconcile['errors'] ? 'warn' : 'ok',
            'detail' => $public_reconcile['errors']
                ? implode('; ', $public_reconcile['errors'])
                : 'Routes and crawler files reconciled; sitemap cache cleared',
        ];

        // A release may change the install's absolute path (for example when a
        // deployment swaps a versioned directory). Refresh only cron jobs that
        // were already enabled so their tagged commands follow the live files.
        require_once __DIR__ . '/core/cron-register.php';
        $cron_refresh = cron_refresh_enabled_jobs(__DIR__);
        cron_stamp_deploy_finalized($pdo);   // post-deploy gate: every job must fire again within 15 min
        if ($cron_refresh) {
            $cron_failures = array_values(array_filter($cron_refresh, static fn($row) => empty($row['ok'])));
            $_SESSION['update_state']['log'][] = [
                'label'  => 'Cron command paths',
                'status' => $cron_failures ? 'warn' : 'ok',
                'detail' => $cron_failures
                    ? count($cron_failures) . ' enabled job(s) could not be refreshed — open Cron & Jobs'
                    : count($cron_refresh) . ' enabled job command(s) refreshed to this install',
            ];
        }

        // Store log for display after session clear
        $_SESSION['update_complete_log'] = $_SESSION['update_state']['log'];
        unset($_SESSION['update_state']);
        $stage_state = null;

        $flash_msg  = "UPDATE COMPLETE. NOW RUNNING v{$update['version']}.";
        $flash_type = 'success';

        // Write up_to_date to DB cache and hydrate page vars now, on this POST render.
        // The GET-only block at line ~424 can't fire on this same request, so we do it here.
        // Without this, $cached_result = null causes the render to show "COULD NOT REACH
        // UPDATE SERVER" even though the update succeeded — the bug Sean reported 14 times.
        $cached_result = [
            'checked_at'          => date('c'),
            'installed_version'   => $update['version'],
            'core_status'         => 'up_to_date',
            'core_update'         => null,
            'new_skins'           => [],
            'updated_skins'       => [],
            'skin_notifications'  => 0,
            'total_notifications' => 0,
        ];
        try {
            $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('update_check_result', ?)
                           ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
                ->execute([json_encode($cached_result, JSON_UNESCAPED_SLASHES)]);
            $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('last_update_check', ?)
                           ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
                ->execute([date('Y-m-d H:i:s')]);
            $last_check  = date('Y-m-d H:i:s');
        } catch (PDOException $e) { /* non-fatal — page still renders correctly */ }
        $core_status = 'up_to_date';
        $core_update = null;
        $skin_info   = ['new_skins' => [], 'updated_skins' => [], 'total_notifications' => 0];

        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode([
                'status'  => 'ok',
                'stage'   => 'done',
                'message' => $flash_msg,
                'data'    => [
                    'new_version'      => $update['version'],
                    'new_version_full' => $update['version_full'] ?? "Alpha {$update['version']}",
                    'migrations_run'   => count($migrate_result['applied'] ?? []),
                    'migrations_skipped' => count($migrate_result['skipped'] ?? []),
                ],
            ]);
            exit;
        }
    }
}

// ── ACTION: MANUAL ZIP UPLOAD ─────────────────────────────────────────────────
$update_result = null;
if ($action === 'upload_zip' && !empty($_FILES['update_zip']['tmp_name'])) {
    $upload_steps = [];
    $upload_file  = $_FILES['update_zip']['tmp_name'];
    $upload_name  = $_FILES['update_zip']['name'] ?? 'unknown.zip';

    if (!preg_match('/\.zip$/i', $upload_name)) {
        $flash_msg  = 'UPLOADED FILE IS NOT A ZIP ARCHIVE.';
        $flash_type = 'error';
    } else {
        if (!is_dir(UPDATER_TEMP_DIR)) mkdir(UPDATER_TEMP_DIR, 0700, true);
        $dest = UPDATER_TEMP_DIR . '/snapsmack-upload.zip';
        move_uploaded_file($upload_file, $dest);
        $upload_steps[] = ['label' => 'Upload received', 'status' => 'ok', 'detail' => $upload_name];

        // SS-1594: a manual upload is ALWAYS checked against a signed release
        // record -- the cached one, or one fetched now. With neither, refuse.
        $expected = updater_manual_upload_expectation(
            is_array($cached_result['core_update'] ?? null) ? $cached_result['core_update'] : null,
            static fn() => updater_fetch_release_info(true)
        );
        $target_version      = $expected['version']      ?? '';
        $target_version_full = $expected['version_full'] ?? '';

        $verified = true;
        if (isset($expected['error'])) {
            $verified       = false;
            $upload_steps[] = ['label' => 'Verification', 'status' => 'fail', 'detail' => $expected['error']];
            $flash_msg      = 'NOT INSTALLED: ' . $expected['error'];
            $flash_type     = 'error';
            updater_cleanup();
        } else {
            $verify_error = '';
            if (!updater_verify_package($dest, $expected['checksum'], $expected['signature'], $verify_error)) {
                $verified       = false;
                $upload_steps[] = ['label' => 'Verification', 'status' => 'fail', 'detail' => $verify_error];
                $flash_msg      = "VERIFICATION FAILED: {$verify_error}";
                $flash_type     = 'error';
                updater_cleanup();
            } else {
                $upload_steps[] = ['label' => 'Verification passed', 'status' => 'ok',
                                   'detail' => 'Checksum + signature OK (' . $expected['source'] . ')'];
            }
        }

        if ($verified) {
            $backup_error = '';
            $backup_file  = updater_create_backup($backup_error);
            if ($backup_file === false) {
                $flash_msg      = "BACKUP FAILED: {$backup_error}. UPDATE ABORTED.";
                $flash_type     = 'error';
                $upload_steps[] = ['label' => 'Backup', 'status' => 'fail', 'detail' => $backup_error];
                updater_cleanup();
            } else {
                $upload_steps[]                  = ['label' => 'Backup created', 'status' => 'ok', 'detail' => basename($backup_file)];
                $_SESSION['update_backup_file']  = $backup_file;

                $extract        = updater_extract($dest);
                $upload_steps[] = [
                    'label'  => 'Extraction',
                    'status' => $extract['success'] ? 'ok' : 'fail',
                    'detail' => "{$extract['files_updated']} updated, {$extract['files_skipped']} protected"
                ];

                if (!$extract['success']) {
                    $flash_msg  = 'EXTRACTION FAILED. ERRORS: ' . implode('; ', $extract['errors']);
                    $flash_type = 'error';
                } else {
                    // Files are on disk. Save pending state and redirect so that
                    // the migration step runs in a fresh request — loading the
                    // newly extracted updater code rather than the old copy that
                    // is still in memory for this request.
                    $_SESSION['upload_migrate_pending'] = [
                        'target_version'      => $target_version,
                        'target_version_full' => $target_version_full,
                        'target_codename'     => $expected['codename'] ?? '',
                        'backup_file'         => $backup_file,
                        'installed_version'   => $installed_version,
                        'log'                 => $upload_steps,
                    ];
                    header('Location: smack-update.php?action=stage_migrate_upload');
                    exit;
                }
            }
        }
    }
    $update_result = $upload_steps;
}

// ── ACTION: MIGRATE + FINALIZE AFTER MANUAL ZIP UPLOAD ───────────────────────
// Runs in a fresh request AFTER upload_zip has extracted the package, so the
// newly written updater code is loaded rather than the pre-update copy.
if ($action === 'stage_migrate_upload' && !empty($_SESSION['upload_migrate_pending'])) {
    $pending             = $_SESSION['upload_migrate_pending'];
    unset($_SESSION['upload_migrate_pending']);
    $target_version      = $pending['target_version']      ?? '';
    $target_version_full = $pending['target_version_full'] ?? '';
    $target_codename     = $pending['target_codename']     ?? '';
    $backup_file         = $pending['backup_file']         ?? '';
    $installed_version   = $pending['installed_version']   ?? '';
    $upload_steps        = $pending['log']                 ?? [];

    $migration_ok = true;

    $migrations = updater_find_migrations($pdo);
    if (!empty($migrations)) {
        $migrate_result = updater_run_migrations($pdo, $migrations);
        $upload_steps[] = [
            'label'  => 'Schema migrations',
            'status' => $migrate_result['success'] ? 'ok' : 'fail',
            'detail' => implode(', ', $migrate_result['applied']),
        ];
        if (!$migrate_result['success']) {
            $migration_ok = false;
            $flash_msg  = 'MIGRATION FAILED. NOTHING WAS ROLLED BACK AUTOMATICALLY. ' . updater_recovery_steps($backup_file);
            $flash_type = 'error';
            $upload_steps[] = ['label' => 'Rollback', 'status' => 'fail', 'detail' => 'Not available: see the steps above'];
            updater_cleanup();
        }
    }

    if ($migration_ok) {
        if ($target_version) {
            updater_set_version($pdo, $target_version, $target_version_full ?: "Alpha {$target_version}", $target_codename);
            $upload_steps[] = ['label' => 'Version updated', 'status' => 'ok', 'detail' => "v{$installed_version} → v{$target_version}"];
        }

        // Auto-remove files renamed/removed upstream that still linger — the updater
        // picking up after itself. Whitelist-only (UPDATER_DEPRECATED_FILES), never a
        // tree scan or user files, and only after Ed25519 verification (secaudit 029
        // intent preserved).
        if ($target_version) {
            $dep_result = updater_remove_known_orphans($target_version);
            if (!empty($dep_result['removed'])) {
                $upload_steps[] = ['label' => 'Orphaned files', 'status' => 'ok', 'detail' => 'Cleaned up ' . count($dep_result['removed']) . ' known orphan(s): ' . implode(', ', $dep_result['removed'])];
            }
            if (!empty($dep_result['failed'])) {
                $upload_steps[] = ['label' => 'Orphaned files', 'status' => 'warn', 'detail' => 'Could not remove (check file permissions): ' . implode(', ', $dep_result['failed'])];
            }
        }

        $pdo->exec("DELETE FROM snap_settings WHERE setting_key = 'update_check_result'");

        // SMACKBACK: refresh file integrity manifest before cleanup (upload path)
        // SS-1284: the upload path had the same shape as the auto path — the
        // re-baseline gated on a package it does not read, and a failure recorded
        // as a mere warning. Files are already extracted by the time we get here,
        // so the manifest MUST be refreshed whether or not the upload zip is
        // still on disk; otherwise this path leaves the same stale manifest that
        // put strathmore.pics into LOCKOUT.
        $smack_upload_zip     = UPDATER_TEMP_DIR . '/snapsmack-upload.zip';
        $smack_upload_missing = !file_exists($smack_upload_zip);
        if (!function_exists('smackback_init_from_disk')) {
            require_once __DIR__ . '/core/smackback.php';
        }
        // Re-baseline from the verified on-disk files, not the in-zip manifest, so
        // per-install files don't read as UNEXPECTED → false-breach lockout. Same
        // fix and trust basis as the auto-update path above.
        $smack_ok = smackback_init_from_disk();
        if ($smack_upload_missing) {
            error_log('SnapSmack updater: uploaded package missing at finalize ('
                . $smack_upload_zip . ') — see SS-1284.');
        }
        if (!$smack_ok) {
            error_log('SnapSmack updater: SMACKBACK re-baseline FAILED on the upload path — '
                . 'the manifest still describes the PRE-UPDATE files. See SS-1284.');
        }
        // SS-1284 (Codex verify, blocker 2): a missing package must be VISIBLE to
        // the operator, not just in error_log, and it must stay visible even when
        // the re-baseline itself succeeded. A package that vanished mid-update is
        // the signature of the shared-temp-dir race; the operator needs to see it
        // on the site where it happened, not reconstruct it from logs afterwards.
        if ($smack_upload_missing) {
            $upload_steps[] = [
                'label'  => 'Update package',
                'status' => 'fail',
                'detail' => 'Package was gone before finalize. Another process removed it mid-update. '
                          . 'Re-baselined from disk anyway; verify this site before trusting the result. See SS-1284.',
            ];
        }
        $upload_steps[] = [
            'label'  => 'SMACKBACK baseline',
            'status' => $smack_ok ? 'ok' : 'fail',
            'detail' => $smack_ok
                ? 'Baseline rebuilt from verified on-disk files'
                : 'Re-baseline failed — check error log. The next verify will false-breach.',
        ];

        updater_cleanup();
        updater_prune_backups(3);

        require_once __DIR__ . '/core/asset-sync.php';
        asset_sync_bust_cache();
        $sync_msg = asset_sync_run();
        if ($sync_msg !== null) {
            $upload_steps[] = ['label' => 'Asset sync', 'status' => 'ok', 'detail' => $sync_msg];
        }

        require_once __DIR__ . '/core/snap-tags.php';
        $backfilled = snap_backfill_color_families($pdo);
        if ($backfilled > 0) {
            $upload_steps[] = ['label' => 'Colour tag backfill', 'status' => 'ok', 'detail' => "{$backfilled} hex tag(s) classified"];
        }

        $public_reconcile = updater_reconcile_public_site($pdo);
        $upload_steps[] = [
            'label'  => 'Public site files',
            'status' => $public_reconcile['errors'] ? 'warn' : 'ok',
            'detail' => $public_reconcile['errors']
                ? implode('; ', $public_reconcile['errors'])
                : 'Routes and crawler files reconciled; sitemap cache cleared',
        ];

        // Manual package installs need the same post-deploy cron path repair as
        // the signed automatic updater. Preserve disabled jobs as disabled.
        require_once __DIR__ . '/core/cron-register.php';
        $cron_refresh = cron_refresh_enabled_jobs(__DIR__);
        cron_stamp_deploy_finalized($pdo);   // post-deploy gate: every job must fire again within 15 min
        if ($cron_refresh) {
            $cron_failures = array_values(array_filter($cron_refresh, static fn($row) => empty($row['ok'])));
            $upload_steps[] = [
                'label'  => 'Cron command paths',
                'status' => $cron_failures ? 'warn' : 'ok',
                'detail' => $cron_failures
                    ? count($cron_failures) . ' enabled job(s) could not be refreshed — open Cron & Jobs'
                    : count($cron_refresh) . ' enabled job command(s) refreshed to this install',
            ];
        }

        $flash_msg  = $target_version ? "UPDATE COMPLETE VIA UPLOAD. NOW RUNNING v{$target_version}." : "PACKAGE EXTRACTED SUCCESSFULLY.";
        $flash_type = 'success';
    }

    $update_result = $upload_steps;
}

// ── ACTION: CRON REGISTRATION ─────────────────────────────────────────────────
// One code path for every crontab write (core/cron-register.php): per-site
// lines, so this site's REGISTER/REMOVE never touches another site's job on a
// shared box (OPAUDIT 014).
require_once __DIR__ . '/core/cron-register.php';
$vc_cron_script = realpath(__DIR__ . '/cron-version-check.php') ?: (__DIR__ . '/cron-version-check.php');
if (($action === 'cron_register' || $action === 'cron_remove') && $cron_supported) {
    if ($action === 'cron_register') {
        [$ok, $msg] = cron_register_job('0 */6 * * *', $vc_cron_script, '# snapsmack-version-check');
        $flash_msg  = $ok ? 'VERSION CHECK JOB REGISTERED. RUNS EVERY 6 HOURS. (Cron & Jobs shows when it actually fires.)' : 'FAILED TO REGISTER: ' . $msg;
        $flash_type = $ok ? 'success' : 'error';
    } else {
        [$ok, $msg] = cron_remove_job('# snapsmack-version-check', $vc_cron_script);
        $flash_msg  = $ok ? 'VERSION CHECK JOB REMOVED.' : 'FAILED TO REMOVE: ' . $msg;
        $flash_type = $ok ? 'success' : 'error';
    }
}

$version_job_registered = $cron_supported && cron_job_registered('# snapsmack-version-check', $vc_cron_script);

// ── ACTION: ROLLBACK ──────────────────────────────────────────────────────────
// The button is gone (SS-1162); a form posted from an old page still gets the
// real steps instead of a rollback that cannot work.
if ($action === 'rollback') {
    $flash_msg  = 'AUTOMATIC ROLLBACK IS NOT AVAILABLE. ' . updater_recovery_steps((string)($_SESSION['update_backup_file'] ?? ''));
    $flash_type = 'error';
}

// ── ACTION: SCHEMA RESYNC ─────────────────────────────────────────────────────
// Diffs the live database against snapsmack_canonical.sql and applies anything
// missing. Uses the same canonical-diff pipeline as the auto-updater.
if ($action === 'schema_resync') {
    $diff  = updater_canonical_diff($pdo);
    $apply = isset($diff['error']) ? ['created' => [], 'columns_added' => [], 'errors' => [$diff['error']]] : updater_apply_canonical_diff($pdo, $diff);
    $summary = [];
    if (!empty($apply['created']))       $summary[] = count($apply['created'])       . ' table(s) created';
    if (!empty($apply['columns_added'])) $summary[] = count($apply['columns_added']) . ' column(s) added';
    if (!empty($apply['errors']))        $summary[] = count($apply['errors'])         . ' error(s)';
    $_SESSION['schema_resync_result'] = $apply;
    $flash_msg  = 'SCHEMA SYNC COMPLETE: ' . (implode(', ', $summary) ?: 'nothing to do') . '.';
    $flash_type = empty($apply['errors']) ? 'success' : 'warning';
}

// ── ACTION: CANONICAL SCHEMA DIFF ────────────────────────────────────────────
// Fetches the canonical SQL from the release server (or falls back to on-disk)
// and diffs it against the live database. Results stored in session for display.
if ($action === 'canonical_diff') {
    // If the cached update check pre-dates canonical_schema_url being added to
    // latest.json (or there is no cached check at all), fetch latest.json now
    // rather than forcing the user to run a check-for-updates first.
    if (empty($cached_result['canonical_schema_url'])) {
        $fresh_manifest = _updater_http_get(UPDATER_API_URL);
        if ($fresh_manifest !== false) {
            $decoded = json_decode($fresh_manifest, true);
            if (is_array($decoded)) {
                $cached_result = $decoded;
            }
        }
    }
    $canonical_url     = $cached_result['canonical_schema_url'] ?? '';
    $canonical_sig_url = $cached_result['canonical_schema_sig'] ?? '';
    $diff = updater_canonical_diff($pdo, $canonical_url, $canonical_sig_url);
    if (!empty($diff['error'])) {
        $flash_msg  = 'CANONICAL DIFF FAILED: ' . strtoupper($diff['error']);
        $flash_type = 'error';
    } else {
        unset($diff['raw_sql']); // Don't bloat the session — re-fetched on apply
        $_SESSION['canonical_diff_result'] = $diff;
        $missing = count($diff['missing_tables']) + count($diff['missing_columns']);
        $flash_msg  = $diff['all_ok']
            ? 'CANONICAL DIFF: DATABASE IS IN SYNC WITH ' . strtoupper($diff['source']) . ' SCHEMA. NOTHING MISSING.'
            : "CANONICAL DIFF: {$missing} ITEM(S) MISSING — SEE BELOW.";
        $flash_type = $diff['all_ok'] ? 'success' : 'warning';
    }
}

// ── ACTION: APPLY CANONICAL DIFF ─────────────────────────────────────────────
if ($action === 'apply_canonical_diff') {
    $stored_diff = $_SESSION['canonical_diff_result'] ?? null;
    if (!$stored_diff) {
        $flash_msg  = 'NO DIFF RESULT IN SESSION — RUN CHECK FIRST.';
        $flash_type = 'error';
    } else {
        // Re-fetch canonical SQL for the apply step (not stored in session).
        // Also resolve URL from latest.json if the cached result is stale.
        if (empty($cached_result['canonical_schema_url'])) {
            $fresh_manifest = _updater_http_get(UPDATER_API_URL);
            if ($fresh_manifest !== false) {
                $decoded = json_decode($fresh_manifest, true);
                if (is_array($decoded)) {
                    $cached_result = $decoded;
                }
            }
        }
        $canonical_url     = $cached_result['canonical_schema_url'] ?? '';
        $canonical_sig_url = $cached_result['canonical_schema_sig'] ?? '';
        $fresh_diff        = updater_canonical_diff($pdo, $canonical_url, $canonical_sig_url);
        if (!empty($fresh_diff['error'])) {
            $flash_msg  = 'COULD NOT FETCH CANONICAL SQL FOR APPLY: ' . strtoupper($fresh_diff['error']);
            $flash_type = 'error';
        } else {
            // Merge stored diff structure with fresh raw_sql
            $stored_diff['raw_sql'] = $fresh_diff['raw_sql'];
            $apply = updater_apply_canonical_diff($pdo, $stored_diff);
            unset($_SESSION['canonical_diff_result']);
            $parts = [];
            if (!empty($apply['created']))       $parts[] = count($apply['created'])       . ' table(s) created';
            if (!empty($apply['columns_added'])) $parts[] = count($apply['columns_added']) . ' column(s) added';
            if (!empty($apply['errors']))        $parts[] = count($apply['errors'])        . ' error(s)';
            $_SESSION['canonical_apply_result'] = $apply;
            $flash_msg  = 'CANONICAL SCHEMA APPLIED: ' . (implode(', ', $parts) ?: 'nothing to do') . '.';
            $flash_type = empty($apply['errors']) ? 'success' : 'warning';
        }
    }
}

// ── ACTION: MARK ALL MIGRATIONS APPLIED ──────────────────────────────────────
// Records every known migration in snap_migrations without executing its SQL.
// Use after manually applying a recovery SQL file so the updater sees a clean
// migration state.
if ($action === 'mark_migrations_applied') {
    try {
        $ps = $pdo->query("
            CREATE TABLE IF NOT EXISTS snap_migrations (
                migration  VARCHAR(100) NOT NULL,
                applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (migration)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        if ($ps !== false) $ps->closeCursor();

        $stmt = $pdo->prepare(
            "INSERT IGNORE INTO snap_migrations (migration, applied_at) VALUES (?, NOW())"
        );
        $marked = 0;
        foreach (UPDATER_KNOWN_MIGRATIONS as $name) {
            if (updater_migration_is_retired($name)) continue;   // SS-2116
            $stmt->execute([$name]);
            if ($stmt->rowCount() > 0) $marked++;
        }
        $flash_msg  = $marked > 0
            ? "MARKED {$marked} MIGRATION(S) AS APPLIED. DATABASE STATE IS NOW CLEAN."
            : 'ALL MIGRATIONS WERE ALREADY RECORDED AS APPLIED. NOTHING CHANGED.';
        $flash_type = 'success';
    } catch (\PDOException $e) {
        $flash_msg  = 'FAILED TO MARK MIGRATIONS: ' . $e->getMessage();
        $flash_type = 'error';
    }
}

// ── ACTION: PURGE GHOST MIGRATION FILES ──────────────────────────────────────
// Deletes any .sql files in /migrations/ that are not in UPDATER_KNOWN_MIGRATIONS
// and have not been recorded in snap_migrations. Safe to run at any time.
if ($action === 'purge_ghosts') {
    $status  = updater_migration_status($pdo);
    $ghosts  = $status['ghosts'] ?? [];
    $deleted = 0;
    $failed  = [];
    foreach ($ghosts as $name) {
        $path = UPDATER_MIGRATIONS_DIR . '/' . $name;
        if (file_exists($path)) {
            if (@unlink($path)) {
                $deleted++;
            } else {
                $failed[] = $name;
            }
        }
    }
    if (!empty($failed)) {
        $flash_msg  = "PURGE INCOMPLETE: could not delete " . implode(', ', $failed) . ". Check file permissions.";
        $flash_type = 'warning';
    } else {
        $flash_msg  = $deleted > 0
            ? "PURGED {$deleted} GHOST FILE(S). MIGRATIONS DIRECTORY IS CLEAN."
            : 'NO GHOST FILES FOUND ON DISK. NOTHING TO DELETE.';
        $flash_type = 'success';
    }
}

// ── ACTION: SAVE UPDATE TRACK ───────────────────────────────────────────────
if ($action === 'save_update_track') {
    $raw_track = $_POST['update_track'] ?? '';
    if (!in_array($raw_track, ['stable', 'dev'], true)) {
        $flash_msg  = 'Invalid Update Track selected. No changes saved.';
        $flash_type = 'error';
    } else {
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('update_track', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([$raw_track]);
        $update_track = $raw_track;
        $flash_msg    = 'Update Track saved.';
        $flash_type   = 'success';
    }
}

// Retrieve completed update log (if we just finalized)
$complete_log = null;
if (!empty($_SESSION['update_complete_log'])) {
    $complete_log = $_SESSION['update_complete_log'];
    unset($_SESSION['update_complete_log']);
}

// --- PAGE RENDER ---
$page_title = "System Updates";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<style>
    .update-section { margin-bottom: 30px; }
    .version-badge {
        display: inline-block;
        padding: 4px 12px;
        border-radius: 3px;
        font-family: monospace;
        font-size: 0.9rem;
        font-weight: bold;
    }
    .version-current   { background: rgba(128,128,128,0.1); color: inherit; border: 1px solid rgba(128,128,128,0.3); }
    .version-available { background: rgba(128,128,128,0.08); color: inherit; opacity: 0.8; border: 1px solid rgba(128,128,128,0.25); }

    .changelog-list { margin: 15px 0; padding-left: 20px; list-style: disc; }
    .changelog-list li { margin-bottom: 6px; color: inherit; opacity: 0.85; }

    .file-changes { margin: 15px 0; }
    .file-changes h4 { margin-bottom: 8px; font-size: 0.8rem; letter-spacing: 1px; }
    .file-changes code { display: block; font-size: 0.75rem; padding: 2px 0; opacity: 0.75; }
    .file-added    { color: inherit; opacity: 0.9; }
    .file-modified { color: inherit; opacity: 0.7; }
    .file-removed  { color: inherit; opacity: 0.5; text-decoration: line-through; }

    .step-log { margin: 20px 0; }
    .step-row {
        display: flex; align-items: center; gap: 12px;
        padding: 8px 12px; margin-bottom: 4px;
        border-radius: 3px; font-family: monospace; font-size: 0.8rem;
    }
    .step-ok   { background: rgba(40, 120, 40, 0.15); }
    .step-warn { background: rgba(120, 100, 40, 0.15); }
    .step-fail { background: rgba(180, 40, 40, 0.15); }
    .step-icon  { font-size: 1.1rem; }
    .step-detail { opacity: 0.75; margin-left: auto; }

    .stage-box {
        border: 2px solid #39FF14;
        border-radius: 4px;
        padding: 20px;
        margin-bottom: 24px;
        background: rgba(57, 255, 20, 0.03);
    }
    .stage-box h3 { margin-bottom: 16px; }
    .stage-actions { display: flex; align-items: flex-start; gap: 12px; margin-top: 16px; }
    .stage-next-btn { display: block; }
    .stage-cancel { display: block; }

    .skin-notify-card {
        display: flex; justify-content: space-between; align-items: center;
        padding: 10px 15px; margin-bottom: 8px; border-radius: 3px;
        border-left: 3px solid #4a90d9; background: rgba(74, 144, 217, 0.08); font-size: 0.85rem;
    }
    .skin-notify-new    { border-left-color: rgba(128,128,128,0.5); background: rgba(128,128,128,0.06); }
    .skin-notify-update { border-left-color: #860; background: rgba(200,160,0,0.06); }
    .skin-notify-version { font-family: monospace; opacity: 0.75; }

    .update-warning {
        padding: 12px 18px; margin: 15px 0; border-radius: 3px;
        border-left: 4px solid #d94a4a; background: rgba(217, 74, 74, 0.08); font-size: 0.85rem;
    }
    .confirm-box {
        padding: 20px; margin: 20px 0; border: 2px solid #da4;
        border-radius: 4px; background: rgba(221, 170, 68, 0.05);
    }
    .confirm-box p { margin-bottom: 15px; }
    .confirm-box form { display: inline-block; margin-right: 12px; }
    .cron-info {
        margin-top: 20px; padding: 12px 18px; border-radius: 3px;
        background: rgba(255,255,255,0.03); font-family: monospace; font-size: 0.75rem; line-height: 1.6;
    }

    /* Schema Recovery panel */
    .recovery-table { width: 100%; border-collapse: collapse; font-family: monospace; font-size: 0.8rem; margin: 12px 0; }
    .recovery-table th { text-align: left; padding: 6px 10px; opacity: 0.5; font-size: 0.7rem; letter-spacing: 1px; border-bottom: 1px solid rgba(255,255,255,0.08); }
    .recovery-table td { padding: 5px 10px; border-bottom: 1px solid rgba(255,255,255,0.04); }
    .recovery-table tr:last-child td { border-bottom: none; }
    .migration-ok    { color: #5a5; }
    .migration-pending { opacity: 0.6; }
    .migration-ghost { color: #c74; }
    .recovery-actions { display: flex; gap: 12px; margin-top: 16px; flex-wrap: wrap; align-items: center; }
    .update-action-row { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
    .update-action-row form { flex: 1; min-width: 180px; }
    .update-action-row .btn-smack { margin-top: 0; width: 100%; }

    /* Status badge */
    .update-status-badge {
        font-size: 1rem; font-weight: bold; letter-spacing: 0.06em;
        padding: 14px 18px; border-radius: 4px; border-left: 4px solid;
    }
    .status-ok        { background: rgba(40,120,40,0.12);  color: #5c5; border-color: #5c5; }
    .status-available { background: rgba(200,160,0,0.1);   color: #da4; border-color: #da4; }
    .status-error     { background: rgba(180,40,40,0.12);  color: #d55; border-color: #d55; }

    /* Skin update button layout */
    .skin-update-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    .skin-update-row form { margin: 0; }
    .btn-sm { padding: 6px 16px !important; font-size: 0.78rem !important; margin-top: 0 !important; }
    .skin-new-notice { font-size: 0.85rem; opacity: 0.75; display: flex; align-items: center; flex-wrap: wrap; gap: 12px; }

    /* File picker button */
    .file-pick-btn {
        display: inline-flex; align-items: center; cursor: pointer;
        padding: 8px 18px; border: 1px solid rgba(255,255,255,0.2);
        border-radius: 3px; font-size: 0.78rem; letter-spacing: 0.08em;
        background: rgba(255,255,255,0.05); transition: background 0.15s, border-color 0.15s;
        user-select: none;
    }
    .file-pick-btn:hover { background: rgba(255,255,255,0.1); border-color: rgba(255,255,255,0.35); }
    .file-pick-btn.has-file { border-color: rgba(100,200,100,0.5); color: #8d8; }

    /* Advanced panel */
    .update-advanced { margin-top: 0; }
    .update-advanced > summary {
        cursor: pointer; padding: 13px 20px;
        background: rgba(255,255,255,0.03); border: 1px dashed rgba(255,255,255,0.15);
        border-radius: 4px; font-size: 0.78rem; letter-spacing: 0.12em;
        opacity: 0.5; list-style: none; user-select: none; margin-bottom: 0;
        display: flex; align-items: center; gap: 10px;
    }
    .update-advanced > summary::-webkit-details-marker { display: none; }
    .update-advanced > summary::before { content: '\25B6'; font-size: 0.6rem; transition: transform 0.2s; }
    .update-advanced[open] > summary::before { content: '\25BC'; }
    .update-advanced > summary { gap: 8px; }
    .update-advanced > summary:hover { opacity: 0.8; background: rgba(255,255,255,0.05); }
    .update-advanced[open] > summary {
        margin-bottom: 0; border-radius: 4px 4px 0 0; opacity: 0.7;
        border-bottom-style: solid; border-bottom-color: rgba(255,255,255,0.08);
    }
</style>

<div class="main">
    <div class="header-row">
        <h2>SYSTEM UPDATES</h2>
    </div>

    <?php if ($flash_msg): ?>
    <div class="alert alert-<?php echo $flash_type === 'error' ? 'danger' : ($flash_type === 'warning' ? 'warning' : 'success'); ?> mb-25">
        &gt; <?php echo htmlspecialchars($flash_msg); ?>
    </div>
    <?php endif; ?>

    <?php
    // ── Pre-compute all values needed in this section ────────────────────────
    $sig_failure      = !empty($flash_msg) && stripos($flash_msg, 'signature') !== false && stripos($flash_msg, 'failed') !== false;
    $pending_rotation = $_SESSION['pending_key_rotation'] ?? null;

    $migration_status     = updater_migration_status($pdo);
    $schema_resync_result = null;
    if (!empty($_SESSION['schema_resync_result'])) {
        $schema_resync_result = $_SESSION['schema_resync_result'];
        unset($_SESSION['schema_resync_result']);
    }
    $has_ghosts  = !empty($migration_status['ghosts']);
    $has_pending = !empty($migration_status['pending']);
    $applied_map = [];
    foreach ($migration_status['applied'] as $row) {
        $applied_map[$row['migration']] = $row['applied_at'];
    }
    $pending_rows         = array_filter(UPDATER_KNOWN_MIGRATIONS, fn($n) => !isset($applied_map[$n]));
    $show_migration_table = !empty($pending_rows) || !empty($migration_status['ghosts']);

    $canonical_diff  = null;
    $canonical_apply = null;
    if (!empty($_SESSION['canonical_diff_result'])) {
        $canonical_diff = $_SESSION['canonical_diff_result'];
    }
    if (!empty($_SESSION['canonical_apply_result'])) {
        $canonical_apply = $_SESSION['canonical_apply_result'];
        unset($_SESSION['canonical_apply_result']);
    }
    $has_canonical_url = !empty($cached_result['canonical_schema_url']);
    $has_canonical_sig = !empty($cached_result['canonical_schema_sig']);
    ?>

    <!-- EMERGENCY: REPAIR SIGNING KEY — always outside Advanced when triggered -->
    <?php
    if ($sig_failure || $pending_rotation || isset($_GET['repair_key'])):
    ?>
    <div class="box update-section update-s01" id="repair-key-panel">

        <?php if ($pending_rotation): ?>
        <h3 class="update-s02">&#9888; KEY ROTATION DETECTED</h3>
        <p class="dim update-s03">
            A key rotation announcement was fetched from <code>snapsmack.ca</code> and verified
            against the hardcoded root key. The new release signing key is shown below.
            Accept to update this install and continue.
        </p>
        <table class="update-s04">
            <tr><td class="update-s05">Issued</td>
                <td class="mono"><?php echo htmlspecialchars($pending_rotation['issued_at']); ?></td></tr>
            <?php if (!empty($pending_rotation['reason'])): ?>
            <tr><td class="dim-pad2">Reason</td>
                <td><?php echo htmlspecialchars($pending_rotation['reason']); ?></td></tr>
            <?php endif; ?>
            <tr><td class="dim-pad2">Old key</td>
                <td class="update-s06"><?php echo htmlspecialchars($pending_rotation['old_pubkey']); ?></td></tr>
            <tr><td class="dim-pad2">New key</td>
                <td class="update-s07"><?php echo htmlspecialchars($pending_rotation['new_pubkey']); ?></td></tr>
        </table>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
            <button type="submit" name="action" value="accept_key_rotation" class="btn-smack update-s08"
                   
                    onclick="return confirm('Accept this key rotation? It was verified against the root key.');">
                &#10003; ACCEPT KEY ROTATION
            </button>
        </form>

        <?php else: ?>
        <h3 class="update-s09">&#9888; REPAIR SIGNING KEY</h3>
        <p class="dim text-sm mb-16">
            The installed public key does not match the key used to sign this release.
            No root-key-signed rotation file was found on the server. Paste the new
            64-character hex public key manually (from Smack Central &rarr; Release Packager
            &rarr; Signing Key, or <code>core/release-pubkey.php</code> in the repo).
        </p>
        <p class="update-s10">
            Current key: <code><?php echo htmlspecialchars(SNAPSMACK_RELEASE_PUBKEY); ?></code>
        </p>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
            <input type="text" name="new_pubkey" placeholder="64-char hex Ed25519 public key"
                   class="update-s11"
                   maxlength="64" autocomplete="off" spellcheck="false">
            <button type="submit" name="action" value="repair_pubkey" class="btn-smack update-s12"
                   
                    onclick="return confirm('Update the signing public key? Only do this if you rotated the keypair.');">
                UPDATE SIGNING KEY
            </button>
        </form>
        <?php endif; ?>

    </div>
    <?php endif; ?>

    <!-- COMPLETED UPDATE LOG -->
    <?php if ($complete_log): ?>
    <div class="box update-section">
        <h3>UPDATE LOG</h3>
        <div class="step-log">
            <?php foreach ($complete_log as $step): ?>
            <div class="step-row step-<?php echo $step['status']; ?>">
                <span class="step-icon"><?php echo $step['status'] === 'ok' ? '&#10003;' : ($step['status'] === 'warn' ? '&mdash;' : '&#10007;'); ?></span>
                <span><?php echo htmlspecialchars($step['label']); ?></span>
                <?php if ($step['detail']): ?>
                    <span class="step-detail"><?php echo htmlspecialchars($step['detail']); ?></span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- UPLOAD RESULT LOG -->
    <?php if ($update_result): ?>
    <div class="box update-section" id="upload-result-log">
        <h3>UPDATE LOG</h3>
        <div class="step-log">
            <?php foreach ($update_result as $step): ?>
            <div class="step-row step-<?php echo $step['status']; ?>">
                <span class="step-icon"><?php echo $step['status'] === 'ok' ? '&#10003;' : ($step['status'] === 'warn' ? '&mdash;' : '&#10007;'); ?></span>
                <span><?php echo htmlspecialchars($step['label']); ?></span>
                <?php if ($step['detail']): ?>
                    <span class="step-detail"><?php echo htmlspecialchars($step['detail']); ?></span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if ($flash_type === 'error' && !empty($_SESSION['update_backup_file'])): ?>
        <div class="update-warning">THE UPDATE DID NOT COMPLETE. <?php echo htmlspecialchars(updater_recovery_steps((string)$_SESSION['update_backup_file'])); ?></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- UPDATE IN PROGRESS (staged pipeline) -->
    <?php if ($stage_state): ?>
    <?php $stage = $stage_state['stage'] ?? ''; ?>
    <div class="stage-box" id="stage-box">
        <h3>UPDATE IN PROGRESS &mdash; <?php echo strtoupper($stage); ?></h3>

        <div class="step-log">
            <?php foreach (($stage_state['log'] ?? []) as $step): ?>
            <div class="step-row step-<?php echo $step['status']; ?>">
                <span class="step-icon"><?php echo $step['status'] === 'ok' ? '&#10003;' : ($step['status'] === 'warn' ? '&mdash;' : '&#10007;'); ?></span>
                <span><?php echo htmlspecialchars($step['label']); ?></span>
                <?php if ($step['detail']): ?>
                    <span class="step-detail"><?php echo htmlspecialchars($step['detail']); ?></span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="stage-actions">
        <?php if ($flash_type !== 'error'): ?>
        <form method="POST" class="stage-next-btn">
            <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
            <?php if ($stage === 'review'): ?>
                <button type="submit" name="action" value="stage_download" class="btn-smack">APPLY &rarr;</button>
            <?php elseif ($stage === 'downloaded'): ?>
                <button type="submit" name="action" value="stage_verify" class="btn-smack">VERIFY PACKAGE &rarr;</button>
            <?php elseif ($stage === 'verified'): ?>
                <button type="submit" name="action" value="stage_backup" class="btn-smack">CREATE BACKUP &rarr;</button>
            <?php elseif ($stage === 'backed_up'): ?>
                <button type="submit" name="action" value="stage_premigrate" class="btn-smack">PATCH DATABASE &rarr;</button>
            <?php elseif ($stage === 'premigrated'): ?>
                <button type="submit" name="action" value="stage_extract" class="btn-smack">EXTRACT FILES &rarr;</button>
            <?php elseif ($stage === 'extracted'): ?>
                <button type="submit" name="action" value="stage_migrate" class="btn-smack">RUN MIGRATIONS &amp; FINALIZE &rarr;</button>
            <?php endif; ?>
        </form>
        <?php else: ?>
        <div class="update-warning">The update encountered an error at this stage. Cancel to start over.</div>
        <?php endif; ?>

        <form method="POST" class="stage-cancel">
            <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
            <button type="submit" name="action" value="cancel_update" class="btn-smack o-50"
                    onclick="return confirm('Cancel this update and discard the downloaded package?');"
                   >
                CANCEL UPDATE
            </button>
        </form>
        </div>
    </div>

    <?php else: ?>
    <!-- ── PRIMARY STATUS CARD ── -->
    <div class="box update-section">
        <?php if ($core_status === 'checking'): ?>
        <div class="update-status-badge update-s13" id="check-status-badge">&#8943; CHECKING FOR UPDATES&hellip;</div>
        <p class="dim update-s14" id="check-status-msg">Hold on&hellip;</p>
        <style>
        @keyframes chk-pulse { 0%,100%{opacity:.5} 50%{opacity:1} }
        #check-status-badge.checking { animation: chk-pulse 1.4s ease-in-out infinite; }
        #check-actions { margin-top:14px; display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
        </style>
        <script>
        (function() {
            var csrf        = <?php echo json_encode($csrf); ?>;
            var badge       = document.getElementById('check-status-badge');
            var msg         = document.getElementById('check-status-msg');
            var maxAttempts = 4;
            var attempt     = 0;
            var retryDelay  = [0, 5000, 10000, 20000]; // ms before each attempt
            var cancelled   = false;
            var retryTimer  = null;
            var ctrl        = null;
            var justUpdated = <?php echo !empty($complete_log) ? 'true' : 'false'; ?>;

            // Action bar inserted below the status message
            var actions = document.createElement('div');
            actions.id  = 'check-actions';
            msg.insertAdjacentElement('afterend', actions);

            function setActions(html) { actions.innerHTML = html; }

            function showRetry() {
                setActions('<button class="btn-smack quota-update-q01" id="chk-retry">RETRY CHECK</button>');
                document.getElementById('chk-retry').onclick = function() {
                    cancelled = false; attempt = 0;
                    msg.textContent = 'Hold on…';
                    doCheck();
                };
            }

            function wireCancel() {
                var el = document.getElementById('chk-cancel');
                if (!el) return;
                el.onclick = function() {
                    cancelled = true;
                    if (ctrl)       ctrl.abort();
                    if (retryTimer) clearTimeout(retryTimer);
                    badge.className  = 'update-status-badge';
                    badge.textContent = '— CHECK CANCELLED';
                    msg.textContent   = 'Update check was cancelled.';
                    showRetry();
                };
                var el2 = document.getElementById('chk-cancel2');
                if (el2) el2.onclick = el.onclick;
            }

            function wireNow(id) {
                var el = document.getElementById(id);
                if (!el) return;
                el.onclick = function() { clearTimeout(retryTimer); attempt--; doCheck(); };
            }

            function showChecking(label) {
                badge.className   = 'update-status-badge checking';
                badge.textContent = label || '⋯ CHECKING FOR UPDATES…';
                setActions('<button class="btn-clear quota-update-q02" id="chk-cancel">CANCEL</button>');
                wireCancel();
            }

            function showWaiting(badgeText, msgText) {
                badge.className   = 'update-status-badge';
                badge.textContent = badgeText;
                msg.textContent   = msgText;
                setActions('<button class="btn-clear quota-update-q02" id="chk-now">CHECK NOW</button>'
                         + '<button class="btn-clear quota-update-q02" id="chk-cancel2">CANCEL</button>');
                wireNow('chk-now'); wireCancel();
            }

            function doCheck() {
                if (cancelled) return;
                attempt++;
                var label = attempt > 1 ? '⋯ CHECKING… (' + attempt + ' of ' + maxAttempts + ')' : null;
                showChecking(label);
                if (attempt > 1) msg.textContent = 'Retrying…';

                ctrl  = new AbortController();
                var timer = setTimeout(function() { ctrl.abort(); }, 15000);

                fetch(window.location.pathname, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'action=check_ajax&csrf=' + encodeURIComponent(csrf),
                    signal: ctrl.signal
                }).then(function(r) {
                    clearTimeout(timer);
                    return r.json();
                }).then(function(d) {
                    if (cancelled) return;
                    if (d.ok) {
                        window.location.reload();
                    } else if (attempt < maxAttempts) {
                        showWaiting('— CHECK FAILED', 'Retrying in ' + (retryDelay[attempt] / 1000) + 's…');
                        retryTimer = setTimeout(doCheck, retryDelay[attempt]);
                    } else {
                        badge.className   = ‘update-status-badge ‘ + (justUpdated ? ‘status-warn’ : ‘status-error’);
                        badge.textContent = justUpdated ? ‘— UPDATE SERVER UNREACHABLE’ : ‘✗ COULD NOT REACH UPDATE SERVER’;
                        msg.textContent   = justUpdated
                            ? ‘Your installation was updated successfully. The post-update connectivity check failed — this is harmless. Click Retry Check when your connection settles.’
                            : ‘Check your server\’s outbound HTTPS connection to snapsmack.ca.’;
                        showRetry();
                    }
                }).catch(function() {
                    clearTimeout(timer);
                    if (cancelled) return;
                    if (attempt < maxAttempts) {
                        showWaiting(‘— TIMED OUT’, ‘No response — retrying in ‘ + (retryDelay[attempt] / 1000) + ‘s…’);
                        retryTimer = setTimeout(doCheck, retryDelay[attempt]);
                    } else {
                        badge.className   = ‘update-status-badge ‘ + (justUpdated ? ‘status-warn’ : ‘status-error’);
                        badge.textContent = justUpdated ? ‘— UPDATE SERVER UNREACHABLE’ : ‘✗ CHECK TIMED OUT’;
                        msg.textContent   = justUpdated
                            ? ‘Your installation was updated successfully. The post-update connectivity check failed — this is harmless. Click Retry Check when your connection settles.’
                            : ‘No response after ‘ + maxAttempts + ‘ attempts.’;
                        showRetry();
                    }
                });
            }

            doCheck();
        })();
        </script>

        <?php elseif (!$cached_result || $cached_result['core_status'] === 'error'): ?>
        <div class="update-status-badge status-error">&#10007; COULD NOT REACH UPDATE SERVER</div>
        <p class="dim update-s15">Check your server&rsquo;s outbound HTTPS connection to snapsmack.ca.</p>
        <form method="POST" class="mt-20">
            <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
            <button type="submit" name="action" value="check" class="btn-smack">RETRY CHECK</button>
        </form>

        <?php elseif (!empty($cached_result['core_update'])): ?>
        <?php $upd = $cached_result['core_update']; ?>
        <div class="update-status-badge status-available">&#9888; UPDATE AVAILABLE</div>
        <div class="stat-row mt-20">
            <span class="label">NEW VERSION:</span>
            <span class="version-badge version-available">
                <?php echo htmlspecialchars($upd['version_full'] ?? "v{$upd['version']}"); ?>
            </span>
            <?php if (!empty($upd['codename'])): ?>
                <span class="dim ml-10">&ldquo;<?php echo htmlspecialchars($upd['codename']); ?>&rdquo;</span>
            <?php endif; ?>
        </div>
        <?php if (!empty($upd['changelog'])): ?>
        <ul class="changelog-list mt-20">
            <?php foreach (array_slice($upd['changelog'], 0, 5) as $entry): ?>
                <li><?php echo htmlspecialchars($entry); ?></li>
            <?php endforeach; ?>
            <?php if (count($upd['changelog']) > 5): ?>
                <li class="update-s16">... and <?php echo count($upd['changelog']) - 5; ?> more</li>
            <?php endif; ?>
        </ul>
        <?php endif; ?>
        <?php if (!empty($upd['schema_changes'])): ?>
        <div class="update-warning mt-15">THIS UPDATE INCLUDES DATABASE SCHEMA CHANGES. Migrations run automatically during apply.</div>
        <?php endif; ?>
        <div class="update-action-row mt-25">
            <form method="POST">
                <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                <button type="submit" name="action" value="stage_download" class="btn-smack">APPLY UPDATE &rarr;</button>
            </form>
            <!-- Re-poll the release server even while an update is showing, so a stale
                 cached manifest can never strand the install on the wrong version. -->
            <form method="POST">
                <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                <button type="submit" name="action" value="check" class="btn-smack btn-secondary">FORCE CHECK</button>
            </form>
        </div>

        <?php else: ?>
        <div class="update-status-badge status-ok">&#10003; UP TO DATE</div>
        <div class="stat-row mt-20">
            <span class="label">RUNNING:</span>
            <span class="version-badge version-current"><?php echo htmlspecialchars($installed_full); ?></span>
            <?php if (defined('SNAPSMACK_VERSION_CODENAME') && SNAPSMACK_VERSION_CODENAME): ?>
                <span class="dim ml-10">&ldquo;<?php echo htmlspecialchars(SNAPSMACK_VERSION_CODENAME); ?>&rdquo;</span>
            <?php endif; ?>
        </div>
        <form method="POST" class="mt-20">
            <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
            <button type="submit" name="action" value="check" class="btn-smack update-s17">CHECK NOW</button>
        </form>
        <?php endif; ?>
        <?php if ($last_check): ?>
        <p class="dim update-s18">Checked: <?php echo date('M j, Y g:ia', strtotime($last_check)); ?></p>
        <?php endif; ?>
    </div>
    <?php endif; // $stage_state ?>

    <!-- UPDATE TRACK -->
    <div class="box update-section" id="update-track-panel">
        <h3>UPDATE TRACK</h3>
        <p class="dim text-sm mb-16">
            Controls which update stream this site receives (same setting as Configuration).
            <strong>Boring</strong> is the default &mdash; stable tagged releases only, recommended for production.
            <strong>Bitchin'</strong> is opt-in &mdash; receives dev builds (D-suffixed versions) in addition to stable releases.
            Changing this does not modify any installed files; it only affects what the updater offers next time it checks.
        </p>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
            <div class="lens-input-wrapper">
                <label for="update_track">TRACK</label>
                <select id="update_track" name="update_track">
                    <option value="stable" <?php echo $update_track === 'stable' ? 'selected' : ''; ?>>BORING &mdash; Stable releases only (default)</option>
                    <option value="dev"    <?php echo $update_track === 'dev'    ? 'selected' : ''; ?>>BITCHIN' &mdash; Dev + stable releases (opt-in)</option>
                </select>
                <?php if ($update_track === 'dev'): ?>
                <p class="dim mt-10">
                    &#9888; This site is on the dev track. It may receive builds with known issues. Flip back to Boring any time.
                </p>
                <?php endif; ?>
            </div>
            <button type="submit" name="action" value="save_update_track" class="btn-smack mt-15">SAVE UPDATE TRACK</button>
        </form>
    </div>

    <!-- SKIN UPDATES -->
    <?php if (!empty($cached_result['updated_skins'])): ?>
    <div class="box update-section">
        <h3>SKIN UPDATES</h3>
        <?php foreach ($cached_result['updated_skins'] as $skin): ?>
        <div class="skin-notify-card skin-notify-update skin-update-row">
            <div>
                <strong><?php echo htmlspecialchars($skin['name']); ?></strong>
                <span class="skin-notify-version ml-10">v<?php echo htmlspecialchars($skin['from']); ?> &rarr; v<?php echo htmlspecialchars($skin['to']); ?></span>
            </div>
            <?php if (!empty($skin['download_url'])): ?>
            <form method="POST" class="m-0">
                <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($skin['slug']); ?>">
                <input type="hidden" name="download_url" value="<?php echo htmlspecialchars($skin['download_url']); ?>">
                <input type="hidden" name="signature" value="<?php echo htmlspecialchars($skin['signature'] ?? ''); ?>">
                <?php $skin_confirm = 'Update ' . htmlspecialchars(addslashes($skin['name'])) . ' to v' . htmlspecialchars($skin['to']) . '?'; ?>
                <button type="submit" name="action" value="skin_update" class="btn-smack btn-sm"
                        onclick="return confirm('<?php echo $skin_confirm; ?>');">UPDATE</button>
            </form>
            <?php else: ?>
            <a href="smack-skin.php?tab=gallery" class="btn-smack btn-sm update-s19">VIEW IN GALLERY</a>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- SCHEMA RECOVERY — always visible; border-highlights when action needed -->
    <?php if (true): ?>
    <div class="box update-section<?php echo ($has_pending || $has_ghosts) ? ' quota-update-n01' : ''; ?>">
        <h3>SCHEMA RECOVERY</h3>
        <?php if ($schema_resync_result): ?>
        <div class="mb-16">
            <?php if (!empty($schema_resync_result['created'])): ?>
                <div class="update-s20">TABLES CREATED:</div>
                <?php foreach ($schema_resync_result['created'] as $t): ?>
                    <code class="quota-update-s01">+ <?php echo htmlspecialchars($t); ?></code>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if (!empty($schema_resync_result['columns_added'])): ?>
                <div class="update-s21">COLUMNS ADDED:</div>
                <?php foreach ($schema_resync_result['columns_added'] as $c): ?>
                    <code class="quota-update-s01">+ <?php echo htmlspecialchars($c); ?></code>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if (!empty($schema_resync_result['errors'])): ?>
                <div class="update-s22">ERRORS:</div>
                <?php foreach ($schema_resync_result['errors'] as $e): ?>
                    <code class="quota-update-s02">&#10007; <?php echo htmlspecialchars($e); ?></code>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($has_ghosts): ?>
        <div class="update-warning mb-16">
            <strong>GHOST FILES DETECTED</strong> &mdash; Migration files on disk not part of any release.
            The updater skips them automatically, but they should be removed.<br><br>
            <?php foreach ($migration_status['ghosts'] as $g): ?>
                <code class="migration-ghost quota-update-s03">&#9888; <?php echo htmlspecialchars($g); ?></code>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if ($show_migration_table): ?>
        <table class="recovery-table">
            <thead><tr><th>MIGRATION</th><th>STATUS</th><th>APPLIED AT</th></tr></thead>
            <tbody>
            <?php foreach ($pending_rows as $name): ?>
                <tr><td><?php echo htmlspecialchars($name); ?></td><td class="migration-pending">&mdash; PENDING</td><td>&mdash;</td></tr>
            <?php endforeach; ?>
            <?php foreach ($migration_status['ghosts'] as $name): ?>
                <tr><td><?php echo htmlspecialchars($name); ?></td><td class="migration-ghost">&#9888; GHOST</td><td>&mdash;</td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <p class="migration-ok update-s23">&#10003; No pending migrations.</p>
        <?php endif; ?>
        <div class="recovery-actions">
            <form method="POST">
                <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                <button type="submit" name="action" value="schema_resync" class="btn-smack">RUN SCHEMA SYNC</button>
            </form>
            <?php if ($has_pending): ?>
            <form method="POST">
                <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                <button type="submit" name="action" value="mark_migrations_applied" class="btn-smack btn-secondary text-0-75"
                        onclick="return confirm('Mark all known migrations as applied without running them?\n\nOnly do this if you have already applied the schema changes manually (e.g. via cPanel SQL).');"
                       >MARK ALL MIGRATIONS APPLIED</button>
            </form>
            <?php endif; ?>
            <?php if ($has_ghosts): $ghost_count = count($migration_status['ghosts']); ?>
            <form method="POST">
                <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                <button type="submit" name="action" value="purge_ghosts" class="btn-smack btn-secondary text-0-75"
                        onclick="return confirm('Permanently delete <?php echo $ghost_count; ?> ghost migration file(s) from disk?\n\nThese files are not part of any official release and will never be run by the updater.');"
                       >PURGE GHOST FILES</button>
            </form>
            <?php endif; ?>
        </div>
        <?php if ($has_pending): ?>
        <p class="dim update-s24">
            &ldquo;Mark All Applied&rdquo; records all known migrations without running their SQL.
            Use this after running a manual recovery SQL file in cPanel.
        </p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ── ADVANCED OPTIONS (collapsed) ── -->
    <details class="update-advanced">
        <summary>ADVANCED OPTIONS</summary>

        <!-- CURRENT INSTALLATION -->
        <div class="box update-section">
            <h3>CURRENT INSTALLATION</h3>
            <div class="stat-row">
                <span class="label">VERSION:</span>
                <span class="version-badge version-current"><?php echo htmlspecialchars($installed_full); ?></span>
                <?php if (defined('SNAPSMACK_VERSION_CODENAME') && SNAPSMACK_VERSION_CODENAME): ?>
                    <span class="dim ml-10">&ldquo;<?php echo htmlspecialchars(SNAPSMACK_VERSION_CODENAME); ?>&rdquo;</span>
                <?php endif; ?>
            </div>
            <div class="stat-row mt-20">
                <span class="label">LAST CHECK:</span>
                <span class="value"><?php echo $last_check ? date('M j, Y g:ia', strtotime($last_check)) : 'NEVER'; ?></span>
            </div>
            <div class="stat-row mt-20">
                <span class="label">SIGNING:</span>
                <span class="value"><?php echo (defined('SNAPSMACK_SIGNING_ENFORCED') && SNAPSMACK_SIGNING_ENFORCED) ? 'ENFORCED' : 'ADVISORY (PLACEHOLDER KEY)'; ?></span>
            </div>
            <div class="update-action-row mt-25">
                <form method="POST">
                    <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                    <button type="submit" name="action" value="reapply" class="btn-smack quota-update-m01"
                            onclick="return confirm('Reapply v<?php echo htmlspecialchars($installed_version); ?>? This will re-download and re-extract all files.\n\nUse this if a release was packaged incorrectly or files were missed.');">REAPPLY CURRENT VERSION</button>
                </form>
                <form method="POST">
                    <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                    <button type="submit" name="action" value="reset_update_state" class="btn-smack btn-secondary update-s25"
                            onclick="return confirm('Reset all update state and re-sync installed version from constants.php?');"
                           >RESET UPDATE STATE</button>
                </form>
            </div>
        </div>

        <!-- SCHEMA RECOVERY (routine access — only shown here when no urgent issues) -->
        <?php if (!$schema_resync_result && !$has_pending && !$has_ghosts): ?>
        <div class="box update-section">
            <h3>SCHEMA RECOVERY</h3>
            <p class="dim text-sm mb-16">
                Run a schema sync or inspect migration state without running a full update.
                Use these tools after a failed update or when bringing an older install current manually.
            </p>
            <p class="migration-ok update-s23">&#10003; No pending migrations.</p>
            <div class="recovery-actions">
                <form method="POST">
                    <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                    <button type="submit" name="action" value="schema_resync" class="btn-smack">RUN SCHEMA SYNC</button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <!-- CANONICAL SCHEMA DIFF -->
        <div class="box update-section">
            <h3>CANONICAL SCHEMA DIFF</h3>
            <p class="dim text-sm mb-16">
                Fetches <em>snapsmack_canonical.sql</em> from the release server and
                compares it against your live database. Catches missing tables or columns
                including cases where an update failed before the on-disk copy was replaced.
                <?php if ($has_canonical_url && $has_canonical_sig): ?>
                    <span class="update-s26"> &mdash; Remote URL + signature available.</span>
                <?php elseif ($has_canonical_url): ?>
                    <span class="update-s02"> &mdash; Remote URL available (no signature).</span>
                <?php else: ?>
                    <span class="o-50"> &mdash; No remote URL in manifest; will use on-disk copy.</span>
                <?php endif; ?>
            </p>
            <?php if ($canonical_apply): ?>
            <div class="mb-16">
                <?php if (!empty($canonical_apply['created'])): ?>
                    <div class="update-s20">TABLES CREATED:</div>
                    <?php foreach ($canonical_apply['created'] as $t): ?>
                        <code class="quota-update-s04">+ <?php echo htmlspecialchars($t); ?></code>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if (!empty($canonical_apply['columns_added'])): ?>
                    <div class="update-s21">COLUMNS ADDED:</div>
                    <?php foreach ($canonical_apply['columns_added'] as $c): ?>
                        <code class="quota-update-s04">+ <?php echo htmlspecialchars($c); ?></code>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if (!empty($canonical_apply['errors'])): ?>
                    <div class="update-s22">ERRORS:</div>
                    <?php foreach ($canonical_apply['errors'] as $e): ?>
                        <code class="quota-update-s02">&#10007; <?php echo htmlspecialchars($e); ?></code>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($canonical_diff && !$canonical_diff['all_ok']): ?>
            <div class="mb-16">
                <div class="update-s27">
                    SOURCE: <?php echo strtoupper(htmlspecialchars($canonical_diff['source'])); ?>
                    &nbsp;&mdash;&nbsp;
                    <?php echo (int)$canonical_diff['canonical_tables']; ?> TABLE(S) IN CANONICAL SCHEMA
                </div>
                <?php if (!empty($canonical_diff['missing_tables'])): ?>
                    <div class="update-s28">MISSING TABLES:</div>
                    <?php foreach ($canonical_diff['missing_tables'] as $t): ?>
                        <code class="quota-update-s05">&#10007; <?php echo htmlspecialchars($t); ?></code>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if (!empty($canonical_diff['missing_columns'])): ?>
                    <div class="update-s29">MISSING COLUMNS:</div>
                    <?php foreach ($canonical_diff['missing_columns'] as $item): ?>
                        <code class="quota-update-s05">
                            &#10007; <?php echo htmlspecialchars($item['table'] . '.' . $item['column']); ?>
                        </code>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <?php elseif ($canonical_diff && $canonical_diff['all_ok']): ?>
            <div class="update-s30">
                &#10003; DATABASE MATCHES CANONICAL SCHEMA
                (<?php echo (int)$canonical_diff['canonical_tables']; ?> tables,
                source: <?php echo strtoupper(htmlspecialchars($canonical_diff['source'])); ?>)
            </div>
            <?php endif; ?>
            <div class="recovery-actions">
                <form method="POST">
                    <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                    <button type="submit" name="action" value="canonical_diff" class="btn-smack">CHECK CANONICAL SCHEMA</button>
                </form>
                <?php if ($canonical_diff && !$canonical_diff['all_ok']): ?>
                <form method="POST">
                    <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                    <button type="submit" name="action" value="apply_canonical_diff" class="btn-smack"
                            onclick="return confirm('Apply all missing tables and columns from the canonical schema?\nThis is safe — operations are idempotent.');">
                        APPLY ALL MISSING
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- MANUAL UPDATE (UPLOAD) -->
        <div class="box update-section" id="manual-upload">
            <h3>MANUAL UPDATE (UPLOAD)</h3>
            <p class="dim text-sm mb-16">
                If this server cannot reach snapsmack.ca, download the update package
                on your own machine and upload it here. The same backup, verification,
                and extraction pipeline will run.
            </p>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                <div class="mb-14">
                    <label class="quota-update-upload-s01">UPDATE PACKAGE (.ZIP)</label>
                    <label class="file-pick-btn" id="file-pick-label">
                        <input type="file" name="update_zip" accept=".zip" required id="upload-zip-input" class="update-s31">
                        <span id="file-pick-text">CHOOSE FILE</span>
                    </label>
                    <span id="file-pick-name" class="quota-update-upload-s02">No file chosen</span>
                </div>
                <button type="submit" name="action" value="upload_zip" class="btn-smack mt-15"
                        onclick="return confirm('Apply update from uploaded zip? A backup will be created first.');">
                    UPLOAD &amp; APPLY
                </button>
            </form>
        </div>

        <!-- AUTOMATED CHECKS -->
        <div class="box update-section" id="automated-checks">
            <h3>AUTOMATED CHECKS</h3>
            <?php if ($cron_supported): ?>
                <label>VERSION CHECK JOB</label>
                <div class="read-only-display"><?php echo $version_job_registered ? 'REGISTERED — RUNS EVERY 6 HOURS' : 'NOT REGISTERED'; ?></div>
                <div class="recovery-actions mt-25">
                    <form method="POST">
                        <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                        <button type="submit" name="action" value="cron_register" class="btn-smack"
                                <?php echo $version_job_registered ? 'disabled' : ''; ?>>REGISTER VERSION CHECK</button>
                    </form>
                    <form method="POST">
                        <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
                        <button type="submit" name="action" value="cron_remove" class="btn-smack"
                                <?php echo !$version_job_registered ? 'disabled' : ''; ?>
                                onclick="return confirm('Remove the automatic version check cron job?');">REMOVE VERSION CHECK</button>
                    </form>
                </div>
                <p class="dim mt-25 text-sm">Without cron, the dashboard falls back to a 24-hour on-load check.</p>
            <?php else: ?>
                <label>CRON ENGINE</label>
                <div class="read-only-display">NOT SUPPORTED ON THIS HOST</div>
                <p class="dim mt-10 text-sm">The dashboard will fall back to checking every 24 hours on page load.</p>
            <?php endif; ?>
        </div>

    </details>

</div>


<script>
(function () {
    var log = document.querySelector('.step-log');
    if (log) { log.scrollIntoView({ behavior: 'smooth', block: 'start' }); }

    // File picker label feedback
    var inp   = document.getElementById('upload-zip-input');
    var lbl   = document.getElementById('file-pick-label');
    var fname = document.getElementById('file-pick-name');
    if (inp && lbl && fname) {
        inp.addEventListener('change', function () {
            if (inp.files && inp.files.length > 0) {
                fname.textContent = inp.files[0].name;
                lbl.classList.add('has-file');
            } else {
                fname.textContent = 'No file chosen';
                lbl.classList.remove('has-file');
            }
        });
    }

    // Auto-advance the staged update pipeline.
    // Once the user clicks APPLY UPDATE on the status card, every subsequent
    // stage (download → verify → backup → premigrate → extract → migrate)
    // runs automatically. The only manual step is the initial Apply click.
    // Does not fire when there is an error (alert-danger is on the page).
    var stageBox = document.getElementById('stage-box');
    if (stageBox && !document.querySelector('.alert-danger')) {
        var nextBtn = stageBox.querySelector('.stage-next-btn button[type="submit"]');
        if (nextBtn && !nextBtn.disabled) {
            nextBtn.style.opacity = '0.35';
            var note = document.createElement('p');
            note.style.cssText  = 'font-size:0.72rem;opacity:0.4;margin-top:8px;font-family:monospace;letter-spacing:0.05em;';
            note.textContent    = 'AUTO-CONTINUING...';
            nextBtn.parentNode.appendChild(note);
            // Use click() not form.submit() — form.submit() omits the button
            // name/value so PHP receives no action and the pipeline stalls.
            setTimeout(function () { nextBtn.click(); }, 800);
        }
    }
})();
</script>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
