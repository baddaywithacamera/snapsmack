-- SMACK CENTRAL — Canonical Schema
-- Database: squir871_smackcent (the main SC admin database)
--
-- This file is the source of truth for the smackcent DB schema.
-- sc-schema.php diffs the live DB against this file and can apply
-- missing tables and columns. Safe to re-run: all statements use
-- IF NOT EXISTS guards.
--
-- Tables:
--   sc_admin_users  — SC admin login accounts
--   sc_settings     — key-value configuration store
--   sc_releases     — packaged stable release history
--   sc_dev_builds   — packaged dev (BITCHIN' track) build history
--   sc_assets       — font/script/CSS asset repository
--   sc_rss_cache    — RSS feed health cache (one row per registered install)

CREATE TABLE IF NOT EXISTS `sc_admin_users` (
    `id`            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `username`      VARCHAR(50)   NOT NULL,
    `password_hash` VARCHAR(255)  NOT NULL,
    `last_login_at` TIMESTAMP     NULL     DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_settings` (
    `setting_key` VARCHAR(100) NOT NULL,
    `setting_val` TEXT         NOT NULL DEFAULT '',
    `updated_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_admin_totp` (
    `admin_id` INT UNSIGNED NOT NULL,
    `secret` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `recovery_codes` JSON NOT NULL,
    `last_step` BIGINT NOT NULL,
    `enrolled_at` DATETIME(6) NOT NULL,
    PRIMARY KEY (`admin_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_releases` (
    `id`              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `version`         VARCHAR(20)   NOT NULL COMMENT 'Short version string e.g. 0.7.18',
    `version_full`    VARCHAR(50)   NOT NULL COMMENT 'Full display string e.g. Alpha 0.7.18',
    `git_tag`         VARCHAR(100)  NOT NULL COMMENT 'Git tag checked out for this release',
    `checksum_sha256` VARCHAR(64)   NOT NULL,
    `signature`       VARCHAR(128)  NOT NULL COMMENT 'Hex Ed25519 signature of the SHA-256 checksum',
    `download_url`    VARCHAR(500)  NOT NULL,
    `download_size`   INT UNSIGNED  NOT NULL DEFAULT 0  COMMENT 'Zip file size in bytes',
    `schema_changes`  TINYINT(1)    NOT NULL DEFAULT 0,
    `requires_php`    VARCHAR(10)   NOT NULL DEFAULT '8.0',
    `requires_mysql`  VARCHAR(10)   NOT NULL DEFAULT '5.7',
    `changelog`       TEXT          NOT NULL,
    `file_changes`    TEXT          NULL COMMENT 'JSON: {added:[],modified:[],removed:[]}',
    `released_at`     DATE          NOT NULL,
    `is_latest`       TINYINT(1)    NOT NULL DEFAULT 0,
    `created_at`      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_released_at` (`released_at`),
    KEY `idx_is_latest`   (`is_latest`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_assets` (
    `id`           INT UNSIGNED   NOT NULL AUTO_INCREMENT,
    `asset_type`   ENUM('font','script','css') NOT NULL,
    `family`       VARCHAR(100)   NOT NULL DEFAULT '' COMMENT 'Font family folder name — empty for scripts',
    `filename`     VARCHAR(200)   NOT NULL,
    `rel_path`     VARCHAR(300)   NOT NULL COMMENT 'Path relative to CMS root e.g. assets/fonts/Foo/foo.ttf',
    `file_path`    VARCHAR(500)   NOT NULL COMMENT 'Absolute path on this server',
    `download_url` VARCHAR(500)   NOT NULL,
    `file_size`    INT UNSIGNED   NOT NULL DEFAULT 0,
    `sha256`       CHAR(64)       NOT NULL DEFAULT '',
    `created_at`   TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rel_path` (`rel_path`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Network Alert: current broadcast state (single row, Sean controls via sc-network-alert.php)
CREATE TABLE IF NOT EXISTS `sc_network_alert_state` (
    `id`      INT UNSIGNED  NOT NULL DEFAULT 1,
    `level`   ENUM('green','yellow_slow','yellow_fast') NOT NULL DEFAULT 'green',
    `message` VARCHAR(500)  NOT NULL DEFAULT '',
    `set_at`  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `set_by`  VARCHAR(20)   NOT NULL DEFAULT 'manual' COMMENT 'manual | auto',
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed the single state row (safe on re-run: INSERT IGNORE)
INSERT IGNORE INTO `sc_network_alert_state` (`id`, `level`, `message`, `set_by`)
VALUES (1, 'green', '', 'init');

-- Network Alert: breach reports received from SnapSmack installs
CREATE TABLE IF NOT EXISTS `sc_network_alert_reports` (
    `id`             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `site_name`      VARCHAR(255)  NOT NULL DEFAULT '',
    `site_url`       VARCHAR(500)  NOT NULL DEFAULT '',
    `request_ip`     VARCHAR(45)   NOT NULL DEFAULT '',
    `affected_files` JSON          NULL,
    `file_hashes`    JSON          NULL,
    `file_count`     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `received_at`    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reviewed`       TINYINT(1)    NOT NULL DEFAULT 0,
    `reported_at`    VARCHAR(64)  NULL,
    `arrival_utc`    DATETIME(6)  NULL,
    `receipt_status` ENUM('unsigned','unverified','verified','replay') NOT NULL DEFAULT 'unsigned',
    `report_id`      CHAR(32)     NULL,
    `reporting_site_id` BIGINT UNSIGNED NULL,
    PRIMARY KEY (`id`),
    KEY `idx_request_ip_received` (`request_ip`, `received_at`),
    KEY `idx_received_at`         (`received_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Upgrade an existing receipt table without changing its legacy columns.
ALTER TABLE `sc_network_alert_reports`
    ADD COLUMN IF NOT EXISTS `reported_at` VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS `arrival_utc` DATETIME(6) NULL,
    ADD COLUMN IF NOT EXISTS `receipt_status` ENUM('unsigned','unverified','verified','replay') NOT NULL DEFAULT 'unsigned',
    ADD COLUMN IF NOT EXISTS `report_id` CHAR(32) NULL,
    ADD COLUMN IF NOT EXISTS `reporting_site_id` BIGINT UNSIGNED NULL;

-- Central approves reporting identities separately from the public push registry.
CREATE TABLE IF NOT EXISTS `sc_network_alert_reporting_sites` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `site_url` VARCHAR(500) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `site_identity` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `public_key` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `key_epoch` BIGINT UNSIGNED NOT NULL DEFAULT 1,
    `approved_by` INT UNSIGNED NOT NULL,
    `approved_at` DATETIME(6) NOT NULL,
    `revoked_at` DATETIME(6) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_alert_reporting_url` (`site_url`),
    UNIQUE KEY `uq_alert_reporting_identity` (`site_identity`),
    UNIQUE KEY `uq_alert_reporting_public_key` (`public_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_network_alert_approved_keys` (
    `public_key` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `site_id` BIGINT UNSIGNED NOT NULL,
    `approved_by` INT UNSIGNED NOT NULL,
    `approved_at` DATETIME(6) NOT NULL,
    PRIMARY KEY (`public_key`),
    KEY `idx_alert_key_history_site` (`site_id`, `approved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A verified report ID remains seen after its full receipt moves to the archive.
CREATE TABLE IF NOT EXISTS `sc_network_alert_report_votes` (
    `site_id` BIGINT UNSIGNED NOT NULL,
    `report_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `key_epoch` BIGINT UNSIGNED NOT NULL,
    `receipt_id` BIGINT UNSIGNED NOT NULL,
    `arrived_at` DATETIME(6) NOT NULL,
    PRIMARY KEY (`site_id`, `report_id`),
    KEY `idx_alert_votes_arrival` (`arrived_at`, `site_id`, `receipt_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Network Alert: preferred reaction settings and the manual clear watermark.
CREATE TABLE IF NOT EXISTS `sc_network_alert_control` (
    `id` TINYINT UNSIGNED NOT NULL,
    `slow_threshold` INT UNSIGNED NOT NULL DEFAULT 2,
    `fast_threshold` INT UNSIGNED NOT NULL DEFAULT 5,
    `window_minutes` INT UNSIGNED NOT NULL DEFAULT 120,
    `repeat_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `owner_weighting` TINYINT(1) NOT NULL DEFAULT 0,
    `auto_clear_hours` INT UNSIGNED NOT NULL DEFAULT 24,
    `yellow_started_at` DATETIME NULL,
    `auto_cleared_through_receipt` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `cleared_through_receipt` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `cleared_at` DATETIME(6) NULL,
    `last_reaction_at` DATETIME(6) NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_network_alert_settings_history` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `actor_id` INT UNSIGNED NOT NULL,
    `changed_at` DATETIME(6) NOT NULL,
    `old_values` JSON NOT NULL,
    `new_values` JSON NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_network_alert_outbox` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `delivery_key` CHAR(64) NOT NULL,
    `delivery_mode` ENUM('automatic','manual_clear') NOT NULL DEFAULT 'automatic',
    `level` VARCHAR(16) NOT NULL,
    `message` VARCHAR(500) NOT NULL,
    `central_since` VARCHAR(50) NOT NULL,
    `queued_at` DATETIME(6) NOT NULL,
    `finished_at` DATETIME(6) NULL,
    `finish_reason` VARCHAR(64) NULL,
    `last_attempt_at` DATETIME(6) NULL,
    `last_error` VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_alert_outbox_delivery` (`delivery_key`),
    KEY `idx_alert_outbox_pending` (`finished_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_network_alert_receipt_archive` (
    `id` BIGINT UNSIGNED NOT NULL,
    `site_name` VARCHAR(255) NOT NULL,
    `site_url` VARCHAR(500) NOT NULL,
    `request_ip` VARCHAR(45) NOT NULL,
    `affected_files` JSON NULL,
    `file_hashes` JSON NULL,
    `file_count` SMALLINT UNSIGNED NOT NULL,
    `received_at` TIMESTAMP NOT NULL,
    `reviewed` TINYINT(1) NOT NULL,
    `reported_at` VARCHAR(64) NULL,
    `arrival_utc` DATETIME(6) NULL,
    `receipt_status` ENUM('unsigned','unverified','verified','replay') NOT NULL,
    `report_id` CHAR(32) NULL,
    `reporting_site_id` BIGINT UNSIGNED NULL,
    PRIMARY KEY (`id`),
    KEY `idx_alert_archive_received` (`received_at`, `id`),
    KEY `idx_alert_archive_site` (`site_url`(191), `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_network_alert_archive_state` (
    `id` TINYINT UNSIGNED NOT NULL,
    `last_run_at` DATETIME(6) NULL,
    `last_error` VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Network Alert: installs opted in to receive SC push notifications on breach
CREATE TABLE IF NOT EXISTS `sc_push_subscribers` (
    `id`            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(32)      NOT NULL DEFAULT '' COMMENT 'Anonymous install uid — for correlation only',
    `site_url`      VARCHAR(500)  NOT NULL DEFAULT '',
    `site_name`     VARCHAR(255)  NOT NULL DEFAULT '',
    `push_token`    CHAR(64)      NOT NULL DEFAULT '' COMMENT '64-char hex secret — SC must include in push, spoke validates',
    `push_url`      VARCHAR(600)  NOT NULL DEFAULT '' COMMENT 'site_url + /network-alert-push.php',
    `registered_at` TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_push_at`  TIMESTAMP     NULL DEFAULT NULL,
    `push_failures` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Consecutive delivery failures — auto-pruned at 5',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_site_url` (`site_url`(255)),
    KEY `idx_push_failures` (`push_failures`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only issuance and push outcomes; subscriber deletion does not erase the timeline.
CREATE TABLE IF NOT EXISTS `sc_network_alert_delivery_history` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `delivery_key`    CHAR(64)        NOT NULL,
    `level`           VARCHAR(16)     NOT NULL,
    `central_since`   VARCHAR(50)     NOT NULL DEFAULT '',
    `subscriber_id`   INT UNSIGNED    DEFAULT NULL,
    `outcome`         ENUM('issued','delivered','failed') NOT NULL,
    `http_code`       SMALLINT UNSIGNED DEFAULT NULL,
    `recorded_at_utc` DATETIME(6)     NOT NULL,
    `attempts`        INT UNSIGNED    NOT NULL DEFAULT 1,
    `last_recorded_at_utc` DATETIME(6) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_network_alert_delivery_key` (`delivery_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Repeated tries add to the row they repeat; rows from before this keep their own times.
ALTER TABLE `sc_network_alert_delivery_history`
    ADD COLUMN IF NOT EXISTS `attempts` INT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS `last_recorded_at_utc` DATETIME(6) NULL;

CREATE TABLE IF NOT EXISTS `sc_dev_builds` (
    `id`              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `version`         VARCHAR(20)   NOT NULL COMMENT 'Short version string e.g. 0.7.184D',
    `version_full`    VARCHAR(50)   NOT NULL COMMENT 'Full display string e.g. Alpha 0.7.184D',
    `git_tag`         VARCHAR(100)  NOT NULL COMMENT 'Git tag checked out for this build',
    `checksum_sha256` VARCHAR(64)   NOT NULL,
    `download_url`    VARCHAR(500)  NOT NULL,
    `download_size`   INT UNSIGNED  NOT NULL DEFAULT 0 COMMENT 'Zip file size in bytes',
    `built_at`        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_built_at` (`built_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sc_rss_cache` (
    `install_id`      INT UNSIGNED   NOT NULL,
    `feed_url`        VARCHAR(500)   NOT NULL DEFAULT '',
    `last_fetched_at` TIMESTAMP      NULL     DEFAULT NULL,
    `last_status`     VARCHAR(20)    NOT NULL DEFAULT 'unknown' COMMENT 'live | dead | error | unknown',
    `last_http_code`  SMALLINT       NOT NULL DEFAULT 0,
    `item_count`      SMALLINT       NOT NULL DEFAULT 0,
    `latest_title`    VARCHAR(255)   NOT NULL DEFAULT '',
    `latest_pub_date` TIMESTAMP      NULL     DEFAULT NULL,
    `error_message`   TEXT           NULL,
    PRIMARY KEY (`install_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Phone-home ping log (written by snapsmack.ca/releases/ping.php)
-- role=hub: standalone or hub install (counted in fleet total)
-- role=spoke: slim ping from a spoke; hub already counts it via spoke_count
CREATE TABLE IF NOT EXISTS `sc_phone_home` (
    `id`          INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    `uid`         CHAR(32)          NOT NULL,
    `version`     VARCHAR(20)       NOT NULL DEFAULT '',
    `track`       VARCHAR(10)       NOT NULL DEFAULT 'stable',
    `spoke_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `role`        VARCHAR(10)       NOT NULL DEFAULT 'hub',
    `hub_uid`     CHAR(32)          NULL     DEFAULT NULL COMMENT 'For spoke rows: the hub uid they belong to',
    `first_seen`  DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_seen`   DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_uid`     (`uid`),
    KEY           `idx_hub_uid` (`hub_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== SNAPSMACK EOF =====
