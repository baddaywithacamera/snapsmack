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
$sc_active_nav = 'sc-network-alert.php';
$sc_page_title = 'Network Alert';

$db  = sc_db();
$msg = '';

// ─── ACTIONS ──────────────────────────────────────────────────────────────────

if ($sc_network_alert_post) {

    // Set alert level + message
    if (isset($_POST['set_level'])) {
        $level   = $_POST['level']   ?? 'green';
        $message = substr(trim($_POST['message'] ?? ''), 0, 500);

        if (!in_array($level, ['green', 'yellow_slow', 'yellow_fast'], true)) {
            $level = 'green';
        }

        $db->prepare(
            "UPDATE sc_network_alert_state SET level = ?, message = ?, set_by = 'manual' WHERE id = 1"
        )->execute([$level, $message]);

        // Fan-out immediately to all push subscribers
        $set_at = $db->query("SELECT set_at FROM sc_network_alert_state WHERE id = 1")->fetchColumn();
        na_fanout($db, $level, $message, (string)$set_at);

        $sub_count = (int)$db->query("SELECT COUNT(*) FROM sc_push_subscribers WHERE push_failures < 5")->fetchColumn();
        $msg = 'Alert level set to ' . strtoupper($level) . '.'
             . ($sub_count > 0 ? " Push sent to {$sub_count} subscriber(s)." : '');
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

    // Manual auto-escalation check
    if (isset($_POST['run_auto_check'])) {
        $distinct_stmt = $db->prepare(
            "SELECT COUNT(DISTINCT request_ip) FROM sc_network_alert_reports
             WHERE received_at > DATE_SUB(NOW(), INTERVAL 2 HOUR)"
        );
        $distinct_stmt->execute();
        $distinct_ips = (int)$distinct_stmt->fetchColumn();
        $msg = "Auto-check: {$distinct_ips} distinct IP(s) reported in last 2 hours.";
    }

    // Clear old reports
    if (isset($_POST['clear_old'])) {
        $days = max(1, (int)($_POST['clear_days'] ?? 30));
        $db->prepare(
            "DELETE FROM sc_network_alert_reports WHERE received_at < DATE_SUB(NOW(), INTERVAL ? DAY)"
        )->execute([$days]);
        $msg = "Reports older than {$days} days cleared.";
    }
}

// ─── LOAD DATA ─────────────────────────────────────────────────────────────────

// Current state (seed if missing)
$state = $db->query("SELECT * FROM sc_network_alert_state WHERE id = 1")->fetch();
if (!$state) {
    $db->exec("INSERT IGNORE INTO sc_network_alert_state (id,level,message,set_by) VALUES (1,'green','','init')");
    $state = ['id' => 1, 'level' => 'green', 'message' => '', 'set_at' => date('Y-m-d H:i:s'), 'set_by' => 'init'];
}

// Recent reports
$reports = $db->query(
    "SELECT * FROM sc_network_alert_reports ORDER BY received_at DESC LIMIT 100"
)->fetchAll();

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
$di_stmt = $db->prepare(
    "SELECT COUNT(DISTINCT request_ip) FROM sc_network_alert_reports
     WHERE received_at > DATE_SUB(NOW(), INTERVAL 2 HOUR)"
);
$di_stmt->execute();
$distinct_2h = (int)$di_stmt->fetchColumn();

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
        <div class="sc-stat__val" style="<?php echo $distinct_2h >= 5 ? 'color:#ffcc00' : ($distinct_2h >= 2 ? 'color:#cc9900' : ''); ?>"><?php echo $distinct_2h; ?></div>
        <div class="sc-stat__label">Distinct IPs (2h)</div>
      </div>
      <div class="sc-stat">
        <div class="sc-stat__val scq-network-alert-n51"><?php echo $push_sub_count; ?></div>
        <div class="sc-stat__label">Push Subscribers</div>
      </div>
    </div>

    <?php if ($distinct_2h >= 2 && $state['level'] !== 'yellow_fast'): ?>
    <div class="sc-alert sc-alert--warn scq-network-alert-n02">
      &#9888; <?php echo $distinct_2h; ?> distinct IP(s) have reported in the last 2 hours.
      <?php if ($distinct_2h >= 5): ?>
        Auto-escalation threshold (5) reached &mdash; consider confirming yellow_fast.
      <?php else: ?>
        Auto-escalation threshold (5) not yet reached.
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</div>

<!-- ── SET LEVEL ──────────────────────────────────────────────────────────── -->
<div class="sc-box">
  <div class="sc-box-header"><span class="sc-box-title">Set Alert Level</span></div>
  <div class="sc-box-body">
    <form method="post">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
      <div class="scq-network-alert-n03">
        <button type="submit" name="set_level" value="1"
                onclick="this.form.querySelector('[name=level]').value='green'"
                class="sc-btn scq-network-alert-n04">
          &#9679; Set GREEN
        </button>
        <button type="submit" name="set_level" value="1"
                onclick="this.form.querySelector('[name=level]').value='yellow_slow'"
                class="sc-btn scq-network-alert-n05">
          &#9679; Set YELLOW (slow)
        </button>
        <button type="submit" name="set_level" value="1"
                onclick="this.form.querySelector('[name=level]').value='yellow_fast'"
                class="sc-btn scq-network-alert-n06">
          &#9679; Set YELLOW (fast)
        </button>
      </div>
      <input type="hidden" name="level" value="<?php echo htmlspecialchars($state['level']); ?>">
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

    <form method="post" class="scq-network-alert-n10">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
      <button type="submit" name="run_auto_check" value="1" class="sc-btn">Run Auto-Escalation Check</button>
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
            <td class="scq-network-alert-n54"><?php echo htmlspecialchars($r['received_at']); ?></td>
            <td class="scq-network-alert-n23">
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

<!-- ── MAINTENANCE ────────────────────────────────────────────────────────── -->
<div class="sc-box">
  <div class="sc-box-header"><span class="sc-box-title">Maintenance</span></div>
  <div class="sc-box-body">
    <form method="post" class="scq-network-alert-n45"
          onsubmit="return confirm('Delete old reports?');">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_network_alert_csrf, ENT_QUOTES, 'UTF-8'); ?>">
      <label class="scq-network-alert-n46">Clear reports older than</label>
      <input type="number" name="clear_days" value="30" min="1" max="365" class="scq-network-alert-n47">
      <label class="scq-network-alert-n48">days</label>
      <button type="submit" name="clear_old" value="1" class="sc-btn">Clear Old Reports</button>
    </form>
  </div>
</div>

<?php require __DIR__ . '/sc-layout-bottom.php'; ?>
<?php // ===== SNAPSMACK EOF =====
