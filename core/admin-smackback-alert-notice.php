<?php
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: <?php // ===== SNAPSMACK EOF =====

$alert_failed = (int) ($settings['smackback_last_alert_failed'] ?? 0);
$alert_no_recipients = ($settings['smackback_last_alert_note'] ?? '') === 'no recipients configured';
$alert_attempt_at = $settings['smackback_last_alert_at'] ?? '';
?>
<?php if ($alert_failed > 0 || $alert_no_recipients): ?>
    <div class="alert alert-warning" role="status">
        <strong>SMACKBACK breach alert delivery</strong>
        <?php if ($alert_attempt_at !== ''): ?>
            <span>Last attempt <?= htmlspecialchars($alert_attempt_at, ENT_QUOTES, 'UTF-8') ?>.</span>
        <?php endif; ?>
        <?php if ($alert_no_recipients): ?>
            <span>No alert email was sent because no recipients are configured. Set an alert address in SMACKBACK.</span>
        <?php else: ?>
            <span>The mailer failed for <?= $alert_failed ?> of
                <?= $alert_failed + max(0, (int) ($settings['smackback_last_alert_sent'] ?? 0)) ?>
                recipients. Check the alert addresses and the mail delivery log.</span>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php // ===== SNAPSMACK EOF =====
