-- SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.

ALTER TABLE `snap_network_alert_receipts`
  ADD COLUMN IF NOT EXISTS `message` VARCHAR(500) NOT NULL DEFAULT '' AFTER `central_since`;

-- ===== SNAPSMACK EOF =====
