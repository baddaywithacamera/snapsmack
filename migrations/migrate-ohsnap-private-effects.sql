-- SNAPSMACK_EOF_HEADER
-- Owner-private effect source. Never served as an asset or included in skin packages.
CREATE TABLE IF NOT EXISTS snap_ohsnap_private_effects (
    owner_id INT UNSIGNED NOT NULL,
    effect_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    effect_source LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (owner_id, effect_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== SNAPSMACK EOF =====
