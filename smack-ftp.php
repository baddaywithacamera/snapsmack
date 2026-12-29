<?php
/**
 * SNAPSMACK - FTP Configuration & Backup
 *
 * Provides web UI for configuring FTP server settings and managing remote backups.
 * Tests FTP connectivity, pushes recovery kits and image directories to remote storage.
 * Tracks last push timestamp and status in the snap_settings table.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';
require_once 'core/ftp-engine.php';

// Load all settings
$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

// SECAUDIT 047: heal the per-install download_salt before touching FTP creds.
// The heal re-encrypts any stored ftp_pass under the new salt, so re-read the
// settings snapshot afterwards to pick up the fresh ciphertext + real salt.
require_once 'core/secret-store.php';
$ftp_salt = snap_ensure_download_salt($pdo);
$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

// --- AJAX ENDPOINTS (processed before HTML output) ---

// TEST FTP CONNECTION
if (isset($_GET['action']) && $_GET['action'] === 'test_connection') {
    csrf_verify(); // SECAUDIT 047 — GET action must carry the CSRF token
    header('Content-Type: application/json');

    $config = [
        'host'       => $settings['ftp_host'] ?? '',
        'port'       => (int)($settings['ftp_port'] ?? 21),
        'user'       => $settings['ftp_user'] ?? '',
        'pass'       => !empty($settings['ftp_pass']) ? SnapSmackFTP::decryptPassword($settings['ftp_pass'], $ftp_salt) : '', // SECAUDIT 047
        'remote_dir' => $settings['ftp_remote_dir'] ?? '/',
        'use_ssl'    => (bool)($settings['ftp_use_ssl'] ?? false),
        'passive'    => (bool)($settings['ftp_passive'] ?? true),
    ];

    $ftp = new SnapSmackFTP($config);
    $result = $ftp->testConnection();

    echo json_encode($result);
    exit;
}

// PUSH TO REMOTE (recovery kit, images, or full)
if (isset($_GET['action']) && $_GET['action'] === 'push_now') {
    csrf_verify(); // SECAUDIT 047 — GET action must carry the CSRF token
    header('Content-Type: text/plain; charset=utf-8');

    // Get scope from query parameter
    $scope = $_GET['scope'] ?? 'recovery';
    if (!in_array($scope, ['recovery', 'images', 'full'])) {
        echo "ERROR: Invalid scope parameter.\n";
        exit;
    }

    // Prepare FTP configuration
    $config = [
        'host'       => $settings['ftp_host'] ?? '',
        'port'       => (int)($settings['ftp_port'] ?? 21),
        'user'       => $settings['ftp_user'] ?? '',
        'pass'       => !empty($settings['ftp_pass']) ? SnapSmackFTP::decryptPassword($settings['ftp_pass'], $ftp_salt) : '', // SECAUDIT 047
        'remote_dir' => $settings['ftp_remote_dir'] ?? '/',
        'use_ssl'    => (bool)($settings['ftp_use_ssl'] ?? false),
        'passive'    => (bool)($settings['ftp_passive'] ?? true),
    ];

    $ftp = new SnapSmackFTP($config);

    // Connect to FTP
    $conn = $ftp->connect();
    if (!$conn['success']) {
        echo "ERROR: " . $conn['message'] . "\n";
        exit;
    }

    echo "FTP Connection established.\n";
    echo "────────────────────────────────────────\n\n";

    $push_issues = [];
    $recovery_aborted = false;

    // Include export engine if we need recovery kit
    if ($scope === 'recovery' || $scope === 'full') {
        require_once 'core/export-engine.php';
        $exporter = new SnapSmackExport($pdo, __DIR__);
    }

    // Push recovery kit
    if ($scope === 'recovery' || $scope === 'full') {
        echo "STEP 1: Generating recovery kit...\n";
        ob_flush();
        flush();

        $recovery_path = null;
        try {
            $recovery_path = $exporter->exportRecoveryKit();
            echo "Recovery kit generated: " . basename($recovery_path) . "\n\n";

            echo "STEP 2: Uploading recovery kit to remote...\n";
            ob_flush();
            flush();

            $uploaded = $ftp->pushRecoveryKit($recovery_path, function($msg, $status) {
                echo "[$status] " . $msg . "\n";
                ob_flush();
                flush();
            });

            if (!$uploaded) {
                $push_issues[] = "recovery kit upload failed";
            }
        } catch (Exception $e) {
            echo "ERROR processing recovery kit: " . $e->getMessage() . "\n";
            $push_issues[] = "recovery kit backup stopped";
            $recovery_aborted = true;
        } finally {
            if ($recovery_path !== null) {
                @unlink($recovery_path);
            }
        }
        echo "\n";
    }

    // Push image directories
    if (!$recovery_aborted && ($scope === 'images' || $scope === 'full')) {
        if ($scope === 'full') {
            echo "STEP 3: Uploading image library...\n";
        } else {
            echo "STEP 1: Uploading image library...\n";
        }
        ob_flush();
        flush();

        $img_dir = __DIR__ . '/img_uploads';
        $remoteImgDir = rtrim($settings['ftp_remote_dir'] ?? '/', '/') . '/img_uploads';
        if (is_dir($img_dir)) {
            $stats = $ftp->pushDirectory($img_dir, $remoteImgDir, function($msg, $status) {
                echo "[$status] " . $msg . "\n";
                ob_flush();
                flush();
            });

            echo "\n" . str_repeat("─", 40) . "\n";
            echo "Image upload summary:\n";
            echo "  Uploaded: " . $stats['uploaded'] . "\n";
            echo "  Skipped:  " . $stats['skipped'] . "\n";
            echo "  Failed:   " . $stats['failed'] . "\n";
            echo "  Total:    " . ($stats['bytes'] / 1048576) . " MB\n";
            echo str_repeat("─", 40) . "\n\n";

            if ($stats['failed'] > 0) {
                $push_issues[] = $stats['failed'] . " image file(s) failed to upload";
            }
        } else {
            echo "No img_uploads directory found. Skipping image library.\n\n";
            $push_issues[] = "image library skipped because the upload directory is missing";
        }
    }

    // Update last push timestamp and status in settings
    $push_result = $push_issues
        ? "Push incomplete: " . implode("; ", $push_issues)
        : "Push completed";
    $push_status = $push_result . " at " . date('Y-m-d H:i:s');
    $push_time = date('c');
    $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?");
    $stmt->execute(['ftp_last_push', $push_time, $push_time]);
    $stmt->execute(['ftp_last_status', $push_status, $push_status]);

    echo $push_result . ". Result logged.\n";
    exit;
}

// --- FORM SUBMISSION HANDLER (POST) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_ftp_settings'])) {
    // Validate and save FTP settings
    $ftp_host = trim($_POST['ftp_host'] ?? '');
    $ftp_port = (int)($_POST['ftp_port'] ?? 21);
    $ftp_user = trim($_POST['ftp_user'] ?? '');
    $ftp_pass = trim($_POST['ftp_pass'] ?? '');
    $ftp_remote_dir = trim($_POST['ftp_remote_dir'] ?? '/');
    $ftp_use_ssl = isset($_POST['ftp_use_ssl']) ? (int)$_POST['ftp_use_ssl'] : 0;
    $ftp_passive = isset($_POST['ftp_passive']) ? (int)$_POST['ftp_passive'] : 1;

    // Encrypt password if provided
    if (!empty($ftp_pass)) {
        $ftp_pass = SnapSmackFTP::encryptPassword($ftp_pass, $ftp_salt); // SECAUDIT 047 — real per-install salt
    } else {
        // If password is empty, check if there's an existing one
        $ftp_pass = $settings['ftp_pass'] ?? '';
    }

    // Upsert all FTP settings
    $settings_to_save = [
        'ftp_host'       => $ftp_host,
        'ftp_port'       => $ftp_port,
        'ftp_user'       => $ftp_user,
        'ftp_pass'       => $ftp_pass,
        'ftp_remote_dir' => $ftp_remote_dir,
        'ftp_use_ssl'    => $ftp_use_ssl,
        'ftp_passive'    => $ftp_passive,
    ];

    foreach ($settings_to_save as $key => $val) {
        $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?");
        $stmt->execute([$key, $val, $val]);
    }

    $msg = "FTP settings saved successfully.";

    // Reload settings from database
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
}

$page_title = "FTP Backup";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <div class="header-row">
        <h2>FTP BACKUP</h2>
    </div>

    <?php if (isset($msg)): ?>
        <div class="alert">> <?php echo htmlspecialchars($msg); ?></div>
    <?php endif; ?>

    <!-- ================================================================
         FTP SERVER CONFIGURATION
         ================================================================ -->
    <div class="box">
        <h3>FTP SERVER CONFIGURATION</h3>

        <?php if (!SnapSmackFTP::isAvailable()): ?>
            <div class="alert alert-warning">⚠ FTP EXTENSION NOT AVAILABLE ON THIS SERVER</div>
        <?php endif; ?>

        <?php if (!SnapSmackFTP::isSslAvailable()): ?>
            <div class="dim mb-20">
                ⚠ FTPS NOT AVAILABLE — SERVER LACKS OPENSSL EXTENSION
            </div>
        <?php endif; ?>

        <form method="POST">
            <div class="post-layout-grid">
                <div class="post-col-left">
                    <label>FTP HOST</label>
                    <input type="text" name="ftp_host" value="<?php echo htmlspecialchars($settings['ftp_host'] ?? ''); ?>" placeholder="ftp.example.com">

                    <label>FTP PORT</label>
                    <input type="number" name="ftp_port" value="<?php echo htmlspecialchars($settings['ftp_port'] ?? '21'); ?>" min="1" max="65535">

                    <label>FTP USERNAME</label>
                    <input type="text" name="ftp_user" value="<?php echo htmlspecialchars($settings['ftp_user'] ?? ''); ?>" placeholder="username">
                </div>

                <div class="post-col-right">
                    <label>FTP PASSWORD <span class="field-tip" data-tip="Leave blank to keep the existing stored password.">ⓘ</span></label>
                    <input type="password" name="ftp_pass" placeholder="<?php echo !empty($settings['ftp_pass']) ? '••••••••••••••••' : 'password'; ?>">

                    <label>REMOTE DIRECTORY</label>
                    <input type="text" name="ftp_remote_dir" value="<?php echo htmlspecialchars($settings['ftp_remote_dir'] ?? '/'); ?>" placeholder="/">

                    <label>USE SECURE CONNECTION (FTPS)</label>
                    <select name="ftp_use_ssl" <?php echo !SnapSmackFTP::isSslAvailable() ? 'disabled' : ''; ?>>
                        <option value="0" <?php echo (($settings['ftp_use_ssl'] ?? 0) == 0) ? 'selected' : ''; ?>>NO</option>
                        <option value="1" <?php echo (($settings['ftp_use_ssl'] ?? 0) == 1) ? 'selected' : ''; ?>>YES (RECOMMENDED)</option>
                    </select>

                    <label>PASSIVE MODE</label>
                    <select name="ftp_passive">
                        <option value="0" <?php echo (($settings['ftp_passive'] ?? 1) == 0) ? 'selected' : ''; ?>>NO</option>
                        <option value="1" <?php echo (($settings['ftp_passive'] ?? 1) == 1) ? 'selected' : ''; ?>>YES (RECOMMENDED)</option>
                    </select>
                </div>
            </div>

            <button type="submit" name="save_ftp_settings" class="btn-smack mt-20">SAVE FTP CONFIGURATION</button>
        </form>
    </div>

    <!-- ================================================================
         CONNECTION TEST
         ================================================================ -->
    <div class="box">
        <h3>CONNECTION TEST</h3>
        <p class="skin-desc-text">Verify that the FTP server is accessible with the current settings.</p>

        <button type="button" id="test-connection-btn" class="btn-smack">TEST CONNECTION</button>

        <div id="ftp-test-result" class="mt-15"></div>
    </div>

    <!-- ================================================================
         PUSH TO REMOTE
         ================================================================ -->
    <div class="box">
        <h3>PUSH TO REMOTE</h3>
        <p class="skin-desc-text">Send backups to your remote FTP server. Choose what to push: just the recovery kit, the image library, or everything.</p>

        <div class="dash-grid">
            <div class="box box-flex">
                <h4 class="mt-0">RECOVERY KIT</h4>
                <p class="skin-desc-text">Database, branding, and core files packaged as .tar.gz. Portable fallback for system restoration.</p>
                <button type="button" class="btn-smack btn-block push-btn" data-scope="recovery" disabled>PUSH RECOVERY KIT</button>
            </div>

            <div class="box box-flex">
                <h4 class="mt-0">IMAGE LIBRARY</h4>
                <p class="skin-desc-text">Complete img_uploads/ directory with all user-uploaded images and thumbnails.</p>
                <button type="button" class="btn-smack btn-block push-btn" data-scope="images" disabled>PUSH IMAGES</button>
            </div>

            <div class="box box-flex">
                <h4 class="mt-0">FULL BACKUP</h4>
                <p class="skin-desc-text">Everything: recovery kit AND image library. Most comprehensive option.</p>
                <button type="button" class="btn-smack btn-block push-btn" data-scope="full" disabled>PUSH FULL BACKUP</button>
            </div>
        </div>

        <div id="ftp-push-progress" class="mt-20"></div>
    </div>

    <!-- ================================================================
         LAST PUSH STATUS
         ================================================================ -->
    <div class="box">
        <h3>LAST PUSH STATUS</h3>

        <?php
        $last_push = $settings['ftp_last_push'] ?? null;
        $last_status = $settings['ftp_last_status'] ?? null;
        ?>

        <?php if ($last_push): ?>
            <div class="mb-10">
                <strong>Timestamp:</strong> <?php echo htmlspecialchars($last_push); ?>
            </div>
            <div>
                <strong>Status:</strong> <?php echo htmlspecialchars($last_status ?? 'Unknown'); ?>
            </div>
        <?php else: ?>
            <p class="dim">NO PUSH HISTORY</p>
        <?php endif; ?>
    </div>
</div>

<script>
// --- TEST CONNECTION ---
document.getElementById('test-connection-btn').addEventListener('click', function() {
    const btn = this;
    const resultDiv = document.getElementById('ftp-test-result');

    btn.disabled = true;
    resultDiv.innerHTML = '<p class="dim">Testing connection...</p>';

    fetch('smack-ftp.php?action=test_connection&t=<?php echo urlencode(csrf_token()); ?>')
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                resultDiv.innerHTML = '<div class="alert alert-success">' +
                    '✓ ' + htmlEncode(data.message) + '</div>';
                // Enable push buttons on success
                document.querySelectorAll('.push-btn').forEach(btn => btn.disabled = false);
            } else {
                resultDiv.innerHTML = '<div class="alert alert-warning">' +
                    '✗ ' + htmlEncode(data.message) + '</div>';
            }
        })
        .catch(e => {
            resultDiv.innerHTML = '<div class="alert alert-warning">ERROR: ' + htmlEncode(e.message) + '</div>';
        })
        .finally(() => {
            btn.disabled = false;
        });
});

// --- PUSH TO REMOTE ---
document.querySelectorAll('.push-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        const scope = this.dataset.scope;
        const progressDiv = document.getElementById('ftp-push-progress');
        const testBtn = document.getElementById('test-connection-btn');

        // Disable all buttons during push
        document.querySelectorAll('.push-btn').forEach(b => b.disabled = true);
        testBtn.disabled = true;

        progressDiv.innerHTML = '<pre class="quota-ftp-q01"></pre>';
        const preEl = progressDiv.querySelector('pre');

        const url = 'smack-ftp.php?action=push_now&scope=' + encodeURIComponent(scope) + '&t=<?php echo urlencode(csrf_token()); ?>';

        fetch(url)
            .then(response => response.body.getReader())
            .then(reader => {
                const decoder = new TextDecoder();

                return reader.read().then(function process({done, value}) {
                    if (done) return;

                    const chunk = decoder.decode(value, {stream: true});
                    preEl.textContent += chunk;

                    // Auto-scroll to bottom
                    preEl.parentElement.scrollTop = preEl.parentElement.scrollHeight;

                    return reader.read().then(process);
                });
            })
            .catch(e => {
                preEl.textContent += '\nERROR: ' + e.message;
            })
            .finally(() => {
                // Re-enable all buttons
                document.querySelectorAll('.push-btn').forEach(b => b.disabled = false);
                testBtn.disabled = false;
            });
    });
});

// Helper to encode HTML entities
function htmlEncode(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}
</script>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
