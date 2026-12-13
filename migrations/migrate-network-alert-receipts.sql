-- SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
-- Durable push receipts, independent of local SMACKBACK breach history.

CREATE TABLE IF NOT EXISTS `snap_network_alert_receipts` (
  `delivery_key`    char(64)       NOT NULL,
  `level`           varchar(16)    NOT NULL,
  `central_since`   varchar(50)    NOT NULL DEFAULT '',
  `request_ip`      varchar(45)    NOT NULL DEFAULT '',
  `received_at_utc` datetime(6)    NOT NULL,
  `applied_at_utc`  datetime(6)    DEFAULT NULL,
  PRIMARY KEY (`delivery_key`),
  KEY `idx_alert_receipt_ip_time` (`request_ip`, `received_at_utc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== SNAPSMACK EOF =====
