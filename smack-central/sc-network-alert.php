<?php
/**
 * SMACK CENTRAL — Network Alert Console
 *
 * Sean's interface for managing the global network alert broadcast.
 * - View and set the current alert level (green / yellow_slow / yellow_fast)
 * - Write the alert message shown in opted-in installs' admin panels
 * - Review incoming breach reports from the install network
 * - Monitor auto-escalation status
 */

// SNAPSMACK_EOF_HEADER
//     <?php // ===== SNAPSMACK EOF =====
// Last non-empty line of this file MUST match the line above.
// Missing or different = truncated/corrupted. Restore before saving.

$sc_read_only_poll = $_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['live'] ?? '') === '1';
require_once __DIR__ . '/sc-auth.php';
$sc_network_alert_csrf = $_SESSION['sc_network_alert_csrf'] ??= bin2hex(random_bytes(32));
$sc_network_alert_post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($sc_network_alert_post) {
    $submitted_csrf = $_POST['csrf'] ?? null;
    if (!is_string($submitted_csrf) || !hash_equals($sc_network_alert_csrf, $submitted_csrf)) {
        http_response_code(403);
        exit('Reload the Network Alert page and try again.');
    }
}
require_once __DIR__ . '/sc-network-fanout.php';
require_once __DIR__ . '/sc-network-signed-reports.php';
require_once __DIR__ . '/sc-network-delivery.php';
$sc_active_nav = 'sc-network-alert.php';
$sc_page_title = 'Network Alert';

$db  = sc_db();
$msg = '';

if ($sc_read_only_poll) {
    $control = na_alert_control($db);
    $recent = $db->prepare(
        'SELECT COUNT(*) FROM sc_network_alert_reports
         WHERE received_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? MINUTE)'
    );
    $recent->execute([(int)$control['window_minutes']]);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'received' => (int)$recent->fetchColumn(),
        'window_minutes' => (int)$control['window_minutes'],
        'sites' => na_recent_verified_sites($db, $control),
    ], JSON_THROW_ON_ERROR);
    exit;
}

// ─── ACTIONS ──────────────────────────────────────────────────────────────────

if ($sc_network_alert_post) {
    if (isset($_POST['restore_reporting_site'])) {
        $actor = (int)$_SESSION['sc_admin_id'];
        $revokedAt = is_string($_POST['reporting_revoked_at'] ?? null) ? $_POST['reporting_revoked_at'] : '';
        $msg = na_restore_reporting_site(
            $db, (int)($_POST['reporting_site_id'] ?? 0), (int)($_POST['reporting_key_epoch'] ?? 0), $revokedAt, $actor
        ) ? 'Site reporting restored.' : 'The site changed since you opened the page. Check its current state.';
    }
    if (isset($_POST['save_alert_settings']) || isset($_POST['reset_alert_settings'])
        || isset($_POST['revoke_reporting_key'])) {
        $actor = (int)$_SESSION['sc_admin_id'];
        $password = is_string($_POST['stepup_password'] ?? null) ? $_POST['stepup_password'] : '';
        $code = is_string($_POST['stepup_totp'] ?? null) ? $_POST['stepup_totp'] : '';
        if (!sc_totp_stepup($db, $actor, $password, $code)) {
            $msg = 'Enter your current password and a fresh authenticator code to make that change.';
        } else {
            try {
                if (isset($_POST['revoke_reporting_key'])) {
                    $db->prepare('UPDATE sc_network_alert_reporting_sites SET revoked_at = UTC_TIMESTAMP(6) WHERE id = ? AND revoked_at IS NULL')
                        ->execute([(int)($_POST['reporting_site_id'] ?? 0)]);
                    $msg = 'Site reporting key revoked.';
                } else {
                    $settings = isset($_POST['reset_alert_settings']) ? na_preferred_settings() : [
                        'slow_threshold' => $_POST['slow_threshold'] ?? null,
                        'fast_threshold' => $_POST['fast_threshold'] ?? null,
                        'window_minutes' => $_POST['window_minutes'] ?? null,
                        'repeat_minutes' => $_POST['repeat_minutes'] ?? null,
                        'owner_weighting' => 0,
                        'auto_clear_hours' => $_POST['auto_clear_hours'] ?? null,
                    ];
                    na_save_alert_settings($db, $actor, $settings);
                    $msg = 'Automatic alert settings saved.';
                }
            } catch (InvalidArgumentException $error) {
                $msg = $error->getMessage();
            }
        }
    }

    // A Yellow rise is automatic. The operator can clear it explicitly.
    if (isset($_POST['set_level']) && ($_POST['level'] ?? '') === 'green') {
        $reason = is_string($_POST['message'] ?? null) ? $_POST['message'] : '';
        $message = na_manual_alert_message('green', $reason);
        na_set_manual_alert($db, 'green', $message, true);
        $msg = 'Alert level set to GREEN. The clear was queued for push delivery.';
        try {
            na_deliver_queued_alerts($db);
        } catch (Throwable $error) {
            error_log('Network Alert: Green is active. Queued pushes will retry.');
        }
    }

    // Manual push to all subscribers without changing level
    if (isset($_POST['manual_push'])) {
        $state = $db->query("SELECT * FROM sc_network_alert_state WHERE id = 1")->fetch();
        if ($state) {
            na_fanout($db, $state['level'], $state['message'], $state['set_at']);
            $sub_count = (int)$db->query("SELECT COUNT(*) FROM sc_push_subscribers WHERE push_failures < 5")->fetchColumn();
            $msg = "Manual push sent to {$sub_count} subscriber(s).";
        }
    }

    // Reset push failures for a subscriber
    if (isset($_POST['reset_sub_failures'])) {
        $sub_id = (int)($_POST['sub_id'] ?? 0);
        if ($sub_id > 0) {
            $db->prepare("UPDATE sc_push_subscribers SET push_failures = 0 WHERE id = ?")->execute([$sub_id]);
            $msg = "Push failures reset for subscriber #{$sub_id}.";
        }
    }

    // Delete a subscriber
    if (isset($_POST['delete_sub'])) {
        $sub_id = (int)($_POST['sub_id'] ?? 0);
        if ($sub_id > 0) {
            $db->prepare("DELETE FROM sc_push_subscribers WHERE id = ?")->execute([$sub_id]);
            $msg = "Subscriber #{$sub_id} removed.";
        }
    }

    // Mark a report reviewed
    if (isset($_POST['mark_reviewed'])) {
        $rid = (int)($_POST['report_id'] ?? 0);
        if ($rid > 0) {
            $db->prepare("UPDATE sc_network_alert_reports SET reviewed = 1 WHERE id = ?")->execute([$rid]);
            $msg = "Report #{$rid} marked reviewed.";
        }
    }

    // Mark all unreviewed as reviewed
    if (isset($_POST['mark_all_reviewed'])) {
        $db->exec("UPDATE sc_network_alert_reports SET reviewed = 1 WHERE reviewed = 0");
        $msg = 'All reports marked reviewed.';
    }

}

// ─── LOAD DATA ─────────────────────────────────────────────────────────────────

// Current state (seed if missing)
$state = $db->query("SELECT * FROM sc_network_alert_state WHERE id = 1")->fetch();
if (!$state) {
    $db->exec("INSERT IGNORE INTO sc_network_alert_state (id,level,message,set_by) VALUES (1,'green','','init')");
    $state = ['id' => 1, 'level' => 'green', 'message' => '', 'set_at' => date('Y-m-d H:i:s'), 'set_by' => 'init'];
}

// A burst of unverified receipts must not displace verified evidence in the console.
$verifiedReceipts = $db->query(
    'SELECT r.* FROM sc_network_alert_report_votes v
     JOIN sc_network_alert_reports r ON r.id = v.receipt_id
     WHERE v.arrived_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 90 DAY)
     ORDER BY v.arrived_at DESC, v.receipt_id DESC LIMIT 100'
)->fetchAll(PDO::FETCH_ASSOC);
$recentReceipts = $db->query(
    'SELECT * FROM sc_network_alert_reports ORDER BY received_at DESC, id DESC LIMIT 100'
)->fetchAll(PDO::FETCH_ASSOC);
$reports = array_slice(array_column($verifiedReceipts, null, 'id') + array_column($recentReceipts, null, 'id'), 0, 100);

// Push subscriber stats
$push_subs       = [];
$push_sub_count  = 0;
$push_fail_count = 0;
try {
    $push_subs       = $db->query("SELECT * FROM sc_push_subscribers ORDER BY push_failures ASC, registered_at DESC LIMIT 100")->fetchAll();
    $push_sub_count  = (int)$db->query("SELECT COUNT(*) FROM sc_push_subscribers WHERE push_failures < 5")->fetchColumn();
    $push_fail_count = (int)$db->query("SELECT COUNT(*) FROM sc_push_subscribers WHERE push_failures >= 5")->fetchColumn();
} catch (PDOException $e) { }

// Stats
$total_reports  = (int)$db->query("SELECT COUNT(*) FROM sc_network_alert_reports")->fetchColumn();
$unreviewed     = (int)$db->query("SELECT COUNT(*) FROM sc_network_alert_reports WHERE reviewed = 0")->fetchColumn();
$last_24h       = (int)$db->query(
    "SELECT COUNT(*) FROM sc_network_alert_reports WHERE received_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)"
)->fetchColumn();
$control = na_alert_control($db);
$preferred = na_preferred_settings();
$settingLabels = [
    'slow_threshold' => 'Slow Yellow threshold',
    'fast_threshold' => 'Fast Yellow threshold',
    'window_minutes' => 'Voting window (minutes)',
    'repeat_minutes' => 'Repeat interval (minutes)',
    'owner_weighting' => 'Owner weighting',
    'auto_clear_hours' => 'Clear after Yellow starts (hours)',
];
$settingChanges = $db->query(
    'SELECT actor_id, changed_at, old_values, new_values FROM sc_network_alert_settings_history ORDER BY id DESC LIMIT 25'
)->fetchAll(PDO::FETCH_ASSOC);
$beforeBroadcast = filter_var($_GET['before_broadcast'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: PHP_INT_MAX;
$broadcastHistory = $db->prepare(
    "SELECT o.id, o.level, o.delivery_mode, o.queued_at, o.finished_at, o.finish_reason, o.last_attempt_at, o.last_error,
         EXISTS(SELECT 1 FROM sc_network_alert_delivery_history d
                WHERE d.delivery_key = o.delivery_key AND d.outcome = 'delivered') AS accepted_push
     FROM sc_network_alert_outbox o WHERE o.id < ? ORDER BY o.id DESC LIMIT 41"
);
$broadcastHistory->execute([$beforeBroadcast]);
$recentPushes = $broadcastHistory->fetchAll(PDO::FETCH_ASSOC);
$hasOlderBroadcasts = count($recentPushes) > 40;
if ($hasOlderBroadcasts) {
    array_pop($recentPushes);
}
$pushFinishLabels = [
    'delivered' => 'Accepted by all registered recipients',
    'manual_attempted_without_delivery' => 'Manual clear attempted without delivery',
    'superseded_by_newer_level' => 'Superseded by a newer alert level',
    'superseded_by_manual_level' => 'Superseded by an owner-set level',
    'superseded_by_manual_clear' => 'Superseded by an owner clear',
];
$pendingPush = $db->query(
    'SELECT last_error FROM sc_network_alert_outbox WHERE finished_at IS NULL ORDER BY id LIMIT 1'
)->fetchColumn();
$reportingSites = $db->query('SELECT id, site_url, revoked_at, approved_at, key_epoch FROM sc_network_alert_reporting_sites ORDER BY site_url')
    ->fetchAll(PDO::FETCH_ASSOC);
$accountHasTotp = sc_totp_is_enrolled($db, (int)$_SESSION['sc_admin_id']);
$verifiedSites = na_recent_verified_sites($db, $control);
$recentReports = $db->prepare(
    'SELECT COUNT(*) FROM sc_network_alert_reports
     WHERE received_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? MINUTE)'
);
$recentReports->execute([(int)$control['window_minutes']]);
$recentCount = (int)$recentReports->fetchColumn();
$archiveState = $db->query('SELECT last_run_at, last_error FROM sc_network_alert_archive_state WHERE id = 1')
    ->fetch(PDO::FETCH_ASSOC);
$archiveSite = is_string($_GET['archive_site'] ?? null) ? trim($_GET['archive_site']) : '';
$beforeReceipt = filter_var($_GET['before_receipt'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: PHP_INT_MAX;
$archived = [];
$hasOlder = false;
if ($archiveSite !== '' && strlen($archiveSite) <= 500) {
    $archive = $db->prepare(
        'SELECT * FROM (
            SELECT id, site_name, request_ip, received_at, arrival_utc, receipt_status, reported_at, affected_files, file_hashes
            FROM sc_network_alert_reports WHERE site_url = ? AND id < ?
            UNION ALL
            SELECT id, site_name, request_ip, received_at, arrival_utc, receipt_status, reported_at, affected_files, file_hashes
            FROM sc_network_alert_receipt_archive WHERE site_url = ? AND id < ?
         ) AS receipts ORDER BY id DESC LIMIT 101'
    );
    $archive->execute([$archiveSite, $beforeReceipt, $archiveSite, $beforeReceipt]);
    $archived = $archive->fetchAll(PDO::FETCH_ASSOC);
    $hasOlder = count($archived) > 100;
    if ($hasOlder) {
        array_pop($archived);
    }
}

// Level display helpers
$level_labels = [
    'green'       => ['label' => 'GREEN',        'colour' => '#5a9a5a', 'desc' => 'No advisory'],
    'yellow_slow' => ['label' => 'YELLOW (slow)', 'colour' => '#cc9900', 'desc' => '4s pulse — advisory'],
    'yellow_fast' => ['label' => 'YELLOW (fast)', 'colour' => '#ffcc00', 'desc' => '2s pulse — coordinated threat'],
];
$current_info = $level_labels[$state['level']] ?? $level_labels['green'];

require __DIR__ . '/sc-layout-top.php';
?>

<div class="sc-page-header">
  <span class="sc-page-title">Network Alert</span>
  <span class="sc-dim">Layer 2 &mdash; SC broadcast to opted-in installs &mdash; YELLOW only</span>
</div>

<?php if ($msg): ?>
<div class="sc-alert sc-alert--info"><?php echo htmlspecialchars($msg); ?></div>
<?php endif; ?>

<!-- ── CURRENT STATE ──────────────────────────────────────────────────────── -->
<div class="sc-box" style="border-left:4px solid <?php echo $current_info['colour']; ?>;">
  <div class="sc-box-header">
    <span class="sc-box-title">Current Broadcast Level</span>
    <span class="sc-dim scq-network-alert-n49">set_by: <?php echo htmlspecialchars($state['set_by']); ?> &bull; <?php echo htmlspecialchars($state['set_at']); ?></span>
  </div>
  <div class="sc-box-body">
    <div style="font-size:1.8rem;font-weight:900;color:<?php echo $current_info['colour']; ?>;letter-spacing:2px;margin-bottom:4px;">
      <?php echo $current_info['label']; ?>
    </div>
    <div class="sc-dim scq-network-alert-n50"><?php echo $current_info['desc']; ?></div>
    <?php if ($state['message']): ?>
    <div style="background:#1e1e1e;border-left:3px solid <?php echo $current_info['colour']; ?>;padding:10px 16px;font-size:0.9rem;color:#ddd;margin-bottom:16px;">
      <?php echo htmlspecialchars($state['message']); ?>
    </div>
    <?php endif; ?>

    <div class="sc-stat-grid scq-network-alert-n01">
      <div class="sc-stat">
        <div class="sc-stat__val"><?php echo $total_reports; ?></div>
        <div class="sc-stat__label">Total Reports</div>
      </div>
      <div class="sc-stat">
        <div class="sc-stat__val" style="<?php echo $unreviewed > 0 ? 'color:#cc9900' : ''; ?>"><?php echo $unreviewed; ?></div>
        <div class="sc-stat__label">Unreviewed</div>
      </div>
      <div class="sc-stat">
        <div class="sc-stat__val"><?php echo $last_24h; ?></div>
        <div class="sc-stat__label">Last 24h</div>
      </div>
      <div class="sc-stat">
        <div class="sc-stat__val" id="network-alert-verified-count"><?php echo count($verifiedSites); ?></div>
        <div class="sc-stat__label">Verified sites in active window</div>
      </div>
      <div class="sc-stat">
        <div class="sc-stat__val scq-network-alert-n51"><?php echo $push_sub_count; ?></div>
        <div class="sc-stat__label">Push Subscribers</div>
      </div>
    </div>

    <h3>Recent reports</h3>
    <p id="network-alert-receipts"><?php echo $recentCount; ?> receipts in the last
      <?php echo (int)$control['window_minutes']; ?> minutes.</p>
    <ul id="network-alert-verified-sites">
      <?php foreach ($verifiedSites as $site): ?>
        <li><?php echo htmlspecialchars($site['site_url']); ?> · <?php echo (int)$site['reports']; ?> verified reports</li>
      <?php endforeach; ?>
    </ul>
    <p id="network-alert-live-status" class="sc-dim" role="status"></p>
  </div>
</div>

<!-- ── SET LEVEL ──────────────────────────────────────────────────────────── -->
<div class="sc-box">
  <div class="sc-box-header"><span class="sc-box-title">Clear Yellow Alert</span></div>
  <div class="sc-box-body">
    <form method="post">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
      <div class="scq-network-alert-n03">
        <button type="submit" name="set_level" value="1" class="sc-btn scq-network-alert-n04">
          &#9679; Set GREEN
        </button>
      </div>
      <input type="hidden" name="level" value="green">
      <div class="scq-network-alert-n07">
        <label class="scq-network-alert-n08">
          Message shown in opted-in admin panels (leave blank for default):
        </label>
        <input type="text" name="message"
               value="<?php echo htmlspecialchars($state['message']); ?>"
               placeholder="e.g. Coordinated breach activity detected. Check your file integrity."
               class="scq-network-alert-n09">
      </div>
    </form>

  </div>
</div>

<!-- ── BREACH REPORTS ─────────────────────────────────────────────────────── -->
<div class="sc-box">
  <div class="sc-box-header">
    <span class="sc-box-title">Breach Reports</span>
    <?php if ($unreviewed > 0): ?>
      <form method="post" class="scq-network-alert-n11">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
        <button type="submit" name="mark_all_reviewed" value="1" class="sc-btn sc-btn--sm">Mark All Reviewed</button>
      </form>
    <?php endif; ?>
  </div>
  <div class="sc-box-body scq-network-alert-n12">
    <?php if (empty($reports)): ?>
      <div class="scq-network-alert-n13">No breach reports received yet.</div>
    <?php else: ?>
      <table class="scq-network-alert-n14">
        <thead>
          <tr class="scq-network-alert-n15">
            <th class="scq-network-alert-n16">Site</th>
            <th class="scq-network-alert-n17">IP</th>
            <th class="scq-network-alert-n18">Files</th>
            <th class="scq-network-alert-n19">Received</th>
            <th class="scq-network-alert-n20">Status</th>
            <th class="scq-network-alert-n21"></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($reports as $r): ?>
          <tr style="border-bottom:1px solid #1e1e1e;<?php echo !$r['reviewed'] ? 'background:#1a1a12;' : ''; ?>">
            <td class="scq-network-alert-n22">
              <div style="font-weight:<?php echo $r['reviewed'] ? '400' : '600'; ?>;color:<?php echo $r['reviewed'] ? '#888' : '#ddd'; ?>;">
                <?php echo htmlspecialchars($r['site_name'] ?: '—'); ?>
              </div>
              <?php if ($r['site_url']): ?>
              <div class="scq-network-alert-n52"><?php echo htmlspecialchars($r['site_url']); ?></div>
              <?php endif; ?>
            </td>
            <td class="scq-network-alert-n53"><?php echo htmlspecialchars($r['request_ip']); ?></td>
            <td style="padding:8px 16px;color:<?php echo $r['file_count'] > 0 ? '#cc9900' : '#555'; ?>;">
              <?php echo (int)$r['file_count']; ?>
            </td>
            <td class="scq-network-alert-n54">
              <?php echo htmlspecialchars($r['received_at']); ?>
              <?php if ($r['reported_at'] !== null): ?>
              <br>Reported <?php echo htmlspecialchars($r['reported_at']); ?>
              <?php endif; ?>
            </td>
            <td class="scq-network-alert-n23">
              <?php echo htmlspecialchars($r['receipt_status']); ?> ·
              <?php if ($r['reviewed']): ?>
                <span class="scq-network-alert-n24">&#10003; reviewed</span>
              <?php else: ?>
                <span class="scq-network-alert-n25">NEW</span>
              <?php endif; ?>
            </td>
            <td class="scq-network-alert-n26">
              <?php if (!$r['reviewed']): ?>
              <form method="post" class="scq-network-alert-n27">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="report_id" value="<?php echo (int)$r['id']; ?>">
                <button type="submit" name="mark_reviewed" value="1" class="sc-btn sc-btn--sm">Review</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</div>

<!-- ── PUSH SUBSCRIBERS ───────────────────────────────────────────────────── -->
<div class="sc-box">
  <div class="sc-box-header">
    <span class="sc-box-title">Push Subscribers</span>
    <span class="sc-dim scq-network-alert-n55"><?php echo $push_sub_count; ?> active<?php echo $push_fail_count > 0 ? " &bull; <span style=\"color:#e45735;\">{$push_fail_count} failed</span> (reset failures to re-enable)" : ''; ?></span>
    <?php if ($push_sub_count > 0 || $push_fail_count > 0): ?>
    <form method="post" class="scq-network-alert-n28">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
      <button type="submit" name="manual_push" value="1" class="sc-btn"
              <?php echo $push_sub_count === 0 ? 'disabled title="No active subscribers — reset failures first"' : ''; ?>>
        &#9654; Push Current Level Now
      </button>
    </form>
    <?php endif; ?>
  </div>
  <div class="sc-box-body scq-network-alert-n29">
    <?php if (empty($push_subs)): ?>
      <div class="scq-network-alert-n30">No subscribers registered yet. Installs opt in via Admin → SMACKBACK → Network Alert.</div>
    <?php else: ?>
      <table class="scq-network-alert-n31">
        <thead>
          <tr class="scq-network-alert-n32">
            <th class="scq-network-alert-n33">Site</th>
            <th class="scq-network-alert-n34">Registered</th>
            <th class="scq-network-alert-n35">Last Push</th>
            <th class="scq-network-alert-n36">Failures</th>
            <th class="scq-network-alert-n37"></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($push_subs as $s): ?>
          <tr style="border-bottom:1px solid #1e1e1e;<?php echo $s['push_failures'] >= 5 ? 'background:#1a0000;' : ($s['push_failures'] >= 3 ? 'background:#140a00;' : ''); ?>">
            <td class="scq-network-alert-n38">
              <div class="scq-network-alert-n56"><?php echo htmlspecialchars($s['site_name'] ?: '—'); ?></div>
              <div class="scq-network-alert-n57"><?php echo htmlspecialchars($s['site_url']); ?></div>
              <?php if ($s['push_failures'] >= 5): ?>
                <div class="scq-network-alert-n39">&#9888; Inactive — 5+ failures</div>
              <?php endif; ?>
            </td>
            <td class="scq-network-alert-n58"><?php echo htmlspecialchars($s['registered_at']); ?></td>
            <td class="scq-network-alert-n59"><?php echo $s['last_push_at'] ? htmlspecialchars($s['last_push_at']) : '<span class="scq-network-alert-n60">Never</span>'; ?></td>
            <td class="scq-network-alert-n40">
              <?php if ($s['push_failures'] === 0): ?>
                <span class="scq-network-alert-n41">&#10003;</span>
              <?php elseif ($s['push_failures'] < 3): ?>
                <span class="scq-network-alert-n61"><?php echo (int)$s['push_failures']; ?></span>
              <?php else: ?>
                <span class="scq-network-alert-n62"><?php echo (int)$s['push_failures']; ?> &#9888;</span>
              <?php endif; ?>
            </td>
            <td class="scq-network-alert-n42">
              <?php if ($s['push_failures'] > 0): ?>
              <form method="post" class="scq-network-alert-n43">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="sub_id" value="<?php echo (int)$s['id']; ?>">
                <button type="submit" name="reset_sub_failures" value="1" class="sc-btn sc-btn--sm" title="Reset failure count to 0 — re-enables this subscriber">Reset</button>
              </form>
              <?php endif; ?>
              <form method="post" class="scq-network-alert-n44" onsubmit="return confirm('Remove this subscriber?');">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="sub_id" value="<?php echo (int)$s['id']; ?>">
                <button type="submit" name="delete_sub" value="1" class="sc-btn sc-btn--sm sc-btn--danger">Remove</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</div>

<div class="sc-box">
  <div class="sc-box-header"><span class="sc-box-title">Automatic alert settings</span></div>
  <div class="sc-box-body">
    <?php if (!$accountHasTotp): ?>
      <p>Set up an authenticator in <a href="sc-account-security.php">Account security</a> to change these settings.</p>
    <?php endif; ?>
    <form method="post">
    <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
    <table>
      <thead><tr><th>Setting</th><th>Current</th><th>Preferred default</th></tr></thead>
      <tbody>
        <?php foreach ($settingLabels as $field => $label): ?>
        <tr>
          <th scope="row"><?php echo htmlspecialchars($label); ?></th>
          <td>
            <?php if ($field === 'owner_weighting'): ?>
              <label><input type="checkbox" disabled> Off</label>
            <?php elseif ($accountHasTotp): ?>
              <input aria-label="<?php echo htmlspecialchars($label); ?>" type="number" name="<?php echo htmlspecialchars($field); ?>"
                     value="<?php echo (int)$control[$field]; ?>" min="<?php echo $field === 'repeat_minutes' ? 0 : 1; ?>" required>
            <?php else: ?>
              <?php echo (int)$control[$field]; ?>
            <?php endif; ?>
          </td>
          <td><?php echo $field === 'owner_weighting' ? 'Off' : (int)$preferred[$field]; ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($accountHasTotp): ?>
      <label>Password <input type="password" name="stepup_password" autocomplete="current-password" required></label>
      <label>Authenticator code <input name="stepup_totp" inputmode="numeric" autocomplete="one-time-code" required></label>
      <button type="submit" class="sc-btn" name="save_alert_settings" value="1">Save settings</button>
      <button type="submit" class="sc-btn" name="reset_alert_settings" value="1" formnovalidate>Reset to preferred defaults</button>
    <?php endif; ?>
    </form>
    <?php if ($pendingPush !== false && $pendingPush !== ''): ?>
      <p class="sc-alert sc-alert--warn" role="alert"><?php echo htmlspecialchars($pendingPush); ?></p>
    <?php elseif ($pendingPush !== false): ?>
      <p>Broadcast queued for delivery.</p>
    <?php endif; ?>
    <?php if ($recentPushes): ?>
      <details id="broadcast-record" <?php echo isset($_GET['before_broadcast']) ? 'open' : ''; ?>>
        <summary>Broadcast record</summary>
        <table>
          <thead><tr><th>Level</th><th>Queued (UTC)</th><th>Result</th><th>Finished (UTC)</th></tr></thead>
          <tbody>
          <?php foreach ($recentPushes as $entry): ?>
            <tr>
              <td><?php echo htmlspecialchars($level_labels[$entry['level']]['label'] ?? $entry['level']); ?></td>
              <td><?php echo htmlspecialchars($entry['queued_at']); ?></td>
              <td>
                <?php echo htmlspecialchars($pushFinishLabels[$entry['finish_reason']] ?? ($entry['finished_at'] ? 'Finished' : 'Pending')); ?>
                <?php if (str_starts_with($entry['finish_reason'] ?? '', 'superseded_')): ?>
                  <div><?php echo $entry['accepted_push']
                      ? 'A recipient accepted a push that was already in flight.'
                      : 'No accepted push recorded.'; ?></div>
                <?php endif; ?>
                <?php if ($entry['last_error'] !== ''): ?>
                  <div><?php echo htmlspecialchars($entry['last_error']); ?>
                    <?php if ($entry['last_attempt_at']): ?>
                      <?php echo htmlspecialchars($entry['last_attempt_at']); ?> UTC
                    <?php endif; ?>
                  </div>
                <?php endif; ?>
              </td>
              <td><?php echo htmlspecialchars($entry['finished_at'] ?? ''); ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php if ($hasOlderBroadcasts): ?>
          <a class="sc-btn" href="?before_broadcast=<?php echo (int)end($recentPushes)['id']; ?>#broadcast-record">
            Older broadcasts
          </a>
        <?php endif; ?>
      </details>
    <?php endif; ?>
    <?php if ($settingChanges): ?>
      <details>
        <summary>Settings history</summary>
        <?php foreach ($settingChanges as $change): ?>
        <h4><?php echo htmlspecialchars($change['changed_at']); ?> UTC · Administrator <?php echo (int)$change['actor_id']; ?></h4>
        <?php
        $oldValues = json_decode($change['old_values'], true) ?? [];
        $newValues = json_decode($change['new_values'], true) ?? [];
        ?>
        <ul>
          <?php foreach ($settingLabels as $field => $label): ?>
          <?php if (($oldValues[$field] ?? null) !== ($newValues[$field] ?? null)): ?>
          <li><?php echo htmlspecialchars($label); ?> · <?php echo (int)($oldValues[$field] ?? 0); ?>
              → <?php echo (int)($newValues[$field] ?? 0); ?></li>
          <?php endif; ?>
          <?php endforeach; ?>
        </ul>
        <?php endforeach; ?>
      </details>
    <?php endif; ?>
  </div>
</div>

<div class="sc-box">
  <div class="sc-box-header"><span class="sc-box-title">Reporting sites</span></div>
  <div class="sc-box-body">
    <p>Sites enroll their reporting keys automatically. Managed restores re-enroll at the same address. Copies at a new address enroll separately.</p>
    <?php if ($reportingSites): ?>
    <ul>
      <?php foreach ($reportingSites as $reporter): ?>
      <li>
        <?php echo htmlspecialchars($reporter['site_url']); ?> ·
        <?php if ($reporter['revoked_at'] === null): ?>
          Enrolled
        <?php else: ?>
          <?php echo $reporter['approved_at'] > $reporter['revoked_at'] ? 'Revoked, new key presented' : 'Revoked'; ?>
          <form method="post">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="reporting_site_id" value="<?php echo (int)$reporter['id']; ?>">
            <input type="hidden" name="reporting_key_epoch" value="<?php echo (int)$reporter['key_epoch']; ?>">
            <input type="hidden" name="reporting_revoked_at" value="<?php echo htmlspecialchars($reporter['revoked_at']); ?>">
            <button type="submit" class="sc-btn" name="restore_reporting_site" value="1">Restore reporting</button>
          </form>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($accountHasTotp): ?>
    <?php if (array_filter($reportingSites, static fn(array $site): bool => $site['revoked_at'] === null)): ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
      <label>Site to revoke
        <select name="reporting_site_id" required>
          <option value="">Choose a site</option>
          <?php foreach ($reportingSites as $reporter): ?>
          <?php if ($reporter['revoked_at'] === null): ?>
            <option value="<?php echo (int)$reporter['id']; ?>"><?php echo htmlspecialchars($reporter['site_url']); ?></option>
          <?php endif; ?>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Password <input type="password" name="stepup_password" autocomplete="current-password" required></label>
      <label>Authenticator code <input name="stepup_totp" inputmode="numeric" autocomplete="one-time-code" required></label>
      <button type="submit" class="sc-btn" name="revoke_reporting_key" value="1">Revoke reporting key</button>
    </form>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php if ($push_subs): ?>
<div class="sc-box">
  <div class="sc-box-header"><span class="sc-box-title">Registered push destinations</span></div>
  <div class="sc-box-body">
    <ul>
      <?php foreach ($push_subs as $target): ?>
        <?php $addressProblem = na_registered_push_problem($target['site_url'], $target['push_url']); ?>
        <li>
        <?php if ($addressProblem !== null): ?>
          <strong><?php echo htmlspecialchars((string)parse_url($target['site_url'], PHP_URL_HOST)
              ?: 'Registration #' . (int)$target['id']); ?></strong>
          · <?php echo htmlspecialchars($addressProblem); ?>
        <?php else: ?>
          <?php echo htmlspecialchars($target['push_url']); ?>
          · Last accepted push <?php echo htmlspecialchars($target['last_push_at'] ?? 'unrecorded'); ?>
        <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</div>
<?php endif; ?>

<div class="sc-box">
  <div class="sc-box-header"><span class="sc-box-title">Report history</span></div>
  <div class="sc-box-body">
    <?php if (!$archiveState || $archiveState['last_error'] !== ''): ?>
      <p class="sc-alert sc-alert--warn" role="alert">
        <?php echo htmlspecialchars($archiveState['last_error'] ?? 'The archive has not run yet. Source receipts are retained.'); ?>
      </p>
    <?php endif; ?>
    <form method="get">
      <label for="archive-site-url">Site address</label>
      <input id="archive-site-url" name="archive_site" value="<?php echo htmlspecialchars($archiveSite); ?>" maxlength="500" required>
      <button type="submit" class="sc-btn">Search reports</button>
    </form>
    <?php if ($archiveSite !== '' && !$archived): ?>
      <p>No receipts match that address.</p>
    <?php endif; ?>
    <?php foreach ($archived as $receipt): ?>
      <details>
        <summary><?php echo htmlspecialchars(($receipt['arrival_utc'] ? $receipt['arrival_utc'] . ' UTC'
          : $receipt['received_at']) . ' · ' . $receipt['receipt_status']); ?></summary>
        <p><?php echo htmlspecialchars($receipt['site_name']); ?></p>
        <p>Reported time <?php echo htmlspecialchars($receipt['reported_at'] ?? 'unavailable'); ?></p>
        <p>Address seen by Central <?php echo htmlspecialchars($receipt['request_ip']); ?></p>
        <pre><?php echo htmlspecialchars($receipt['affected_files'] ?? ''); ?></pre>
        <?php if ($receipt['file_hashes']): ?>
          <pre><?php echo htmlspecialchars($receipt['file_hashes']); ?></pre>
        <?php endif; ?>
      </details>
    <?php endforeach; ?>
    <?php if ($hasOlder): ?>
      <a class="sc-btn" href="?<?php echo htmlspecialchars(http_build_query([
          'archive_site' => $archiveSite, 'before_receipt' => end($archived)['id'],
      ])); ?>">Older results</a>
    <?php endif; ?>
  </div>
</div>

<script src="assets/js/sc-network-alert-live.js" defer></script>
<?php require __DIR__ . '/sc-layout-bottom.php'; ?>
<?php // ===== SNAPSMACK EOF =====
