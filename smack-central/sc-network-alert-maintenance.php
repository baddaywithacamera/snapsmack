<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/sc-config.php';
require_once __DIR__ . '/sc-db.php';
require_once __DIR__ . '/sc-network-signed-reports.php';
require_once __DIR__ . '/sc-network-delivery.php';
require_once __DIR__ . '/sc-network-fanout.php';

$db = sc_db();
$failed = false;

// Recheck authenticated votes for configured repeats and recover a reaction
// that could not be queued at receipt time. Never remove or reclassify votes.
try {
    $db->beginTransaction();
    if (!na_queue_automatic_clear($db)) {
        na_queue_verified_alert($db);
    }
    $db->commit();
} catch (Throwable $error) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "Could not evaluate the Network Alert window.\n");
    $failed = true;
}

try {
    $sent = na_deliver_queued_alerts($db);
    fwrite(STDOUT, "Processed {$sent} queued Network Alert broadcasts.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Could not process queued Network Alert broadcasts. Pending items were retained.\n");
    $failed = true;
}

try {
    $archived = na_archive_old_receipts($db);
    fwrite(STDOUT, "Archived {$archived} Network Alert receipts.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Could not archive receipts. Source rows were preserved.\n");
    $failed = true;
}

exit($failed ? 1 : 0);

// ===== SNAPSMACK EOF =====
