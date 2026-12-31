-- SNAPSMACK_EOF_HEADER
--     -- ===== SNAPSMACK EOF =====
-- Last non-empty line of this file MUST match the line above.
-- Missing or different = truncated/corrupted. Restore before saving.

CREATE TABLE IF NOT EXISTS `snap_oauth_apps` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `client_id` char(64) NOT NULL,
  `client_secret_hash` char(64) NOT NULL,
  `name` varchar(150) NOT NULL,
  `redirect_uri` varchar(1000) NOT NULL,
  `scopes` varchar(255) NOT NULL DEFAULT 'read write',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`), UNIQUE KEY `uq_client_id` (`client_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Durable importer idempotency. The desktop checkpoint is convenient; this
-- destination-side receipt is what prevents duplicates after a workstation or
-- job database is lost.
CREATE TABLE IF NOT EXISTS `snap_import_map` (
  `id`               bigint unsigned NOT NULL AUTO_INCREMENT,
  `tool_type`        varchar(32)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_site_id`   varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_type`      varchar(32)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_id`        varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_checksum`  char(64)     COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `destination_type` varchar(32)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `destination_id`   bigint unsigned NOT NULL,
  `imported_at`      datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `verified_at`      datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_import_source` (`tool_type`,`source_site_id`(100),`source_type`,`source_id`(191)),
  KEY `idx_import_destination` (`destination_type`,`destination_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_oauth_tokens` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `app_id` int unsigned NOT NULL,
  `user_id` int unsigned DEFAULT NULL,
  `token_hash` char(64) DEFAULT NULL,
  `refresh_token_hash` char(64) DEFAULT NULL,
  `authorization_code_hash` char(64) DEFAULT NULL,
  `redirect_uri` varchar(1000) NOT NULL,
  `scopes` varchar(255) NOT NULL DEFAULT 'read write',
  `code_expires_at` datetime DEFAULT NULL,
  `token_expires_at` datetime DEFAULT NULL,
  `refresh_expires_at` datetime DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`), KEY `idx_token` (`token_hash`), KEY `idx_refresh` (`refresh_token_hash`), KEY `idx_code` (`authorization_code_hash`), KEY `idx_app` (`app_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_oauth_media` (
  `image_id` int NOT NULL,
  `token_id` int unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`image_id`), KEY `idx_oauth_media_token` (`token_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_oauth_rate_limits` (
  `bucket_key` char(64) NOT NULL,
  `window_started_at` datetime NOT NULL,
  `request_count` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`bucket_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────────────────────────────────────
-- SNAPSMACK — Canonical Schema
-- Alpha v0.7.213 "Courtesy Wipe"
--
-- AUTHORITATIVE source of truth for the intended database structure at the
-- current release. updater_canonical_diff() reads this file and creates any
-- missing tables or columns idempotently against a live database.
--
-- Rules:
--   • ONE definition per table — no duplicates.
--   • No DROP TABLE — this is additive, not destructive.
--   • No AUTO_INCREMENT values — those are install-specific.
--   • CREATE TABLE IF NOT EXISTS throughout — safe to apply against any install.
--   • New columns added since the initial table definition are marked with a
--     version comment so the history is readable as a diff.
-- ─────────────────────────────────────────────────────────────────────────────


-- ─── CORE IMAGE STORE ────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_images` (
  `id`                  int            NOT NULL AUTO_INCREMENT,
  `img_title`           varchar(255)   COLLATE utf8mb4_unicode_ci NOT NULL,
  `img_slug`            varchar(255)   COLLATE utf8mb4_unicode_ci NOT NULL,
  `img_description`     text           COLLATE utf8mb4_unicode_ci,
  `img_alt`             varchar(500)   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'Accessibility ALT text — plain screen-reader description of the image. Distinct from caption/title. Render paths fall back to img_title when NULL/blank. Added 0.7.512.',
  `img_film`            varchar(100)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `img_license`         varchar(100)   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'Rights/licence label (e.g. Flickr import: "All Rights Reserved", CC BY 2.0). Optional; surfaced per-image.',
  `img_date`            datetime       NOT NULL,
  `img_date_posted`     datetime                      DEFAULT NULL
                        COMMENT 'SS-1643: the date the photograph was PUBLISHED AT ITS ORIGINAL SOURCE (Flickr date_imported), as distinct from img_date, which is when it was TAKEN. The Flickr importer used to collapse the two with taken winning, so the posted date was destroyed on import for every photograph that carried EXIF; album 191 then ordered by a 1980 camera clock. NULL means unknown, never "same as img_date" — a reader must not substitute one for the other.',
  `img_file`            varchar(255)   COLLATE utf8mb4_unicode_ci NOT NULL,
  `img_source_file`     varchar(255)   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'Original filename on the posting machine at upload time',
  `img_exif`            text           COLLATE utf8mb4_unicode_ci,
  `img_download_url`    varchar(500)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `img_download_count`  int unsigned   NOT NULL DEFAULT '0',
  `img_like_seed`       int unsigned   NOT NULL DEFAULT '0'
                        COMMENT 'Imported like tally (e.g. Flickr fave count). Live snap_likes add on top.',
  `img_view_seed`       int unsigned   NOT NULL DEFAULT '0'
                        COMMENT 'Imported view tally (e.g. Flickr count_views). Powers the Most Viewed collection.',
  `img_source_url`      varchar(500)   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'Original source page (e.g. Flickr photopage) — provenance backlink.',
  `img_width`           int            DEFAULT '0',
  `img_height`          int            DEFAULT '0',
  `img_status`          enum('published','draft') COLLATE utf8mb4_unicode_ci DEFAULT 'published',
  `img_orientation`     int            DEFAULT '0',
  `img_auto_orient`     tinyint(1)     NOT NULL DEFAULT '0'
                        COMMENT '1 = orientation auto-detected, 0 = set by hand (added 0.7.474)',
  `allow_comments`      tinyint(1)     DEFAULT '1',
  `allow_download`      tinyint(1)     NOT NULL DEFAULT '1',
  `download_url`        varchar(512)   COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `img_thumb_square`    varchar(255)   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'Relative path to 400x400 square thumbnail (t_ prefix)',
  `img_thumb_aspect`    varchar(255)   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'Relative path to aspect-ratio thumbnail (a_ prefix)',
  `img_thumb_medium`    varchar(255)   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'Relative path to ~600px aspect-ratio thumbnail (m_ prefix, SS-1386). NULL = not generated yet; grids fall back to img_thumb_aspect.',
  `img_checksum`        varchar(64)    COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'SHA-256 hash of main image file for recovery verification',
  `img_display_options` text           COLLATE utf8mb4_unicode_ci
                        COMMENT 'JSON: per-image frame/mat/bevel overrides and extracted colour palette',
  `img_color_mode`      varchar(10)    COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''
                        COMMENT 'Editorial classification: color, bw, or blank when not yet classified.',
  `post_id`             int            DEFAULT NULL
                        COMMENT 'FK to snap_posts — populated when image is wrapped in a post',
  `sort_order`          int            NOT NULL DEFAULT '0'
                        COMMENT 'Manual display order. Lower = earlier in feed. 0 = unset (falls back to img_date DESC).',
  `modified_at`         datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                        COMMENT 'Auto-updated on any row change. Used by GYSS for conflict detection.',
  `blurhash`            varchar(50)    COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'FEDIVERSE (0.7.393): Blurhash placeholder for federated media; filled lazily on first federation.',
  `is_sensitive`        tinyint(1)     NOT NULL DEFAULT 0
                        COMMENT 'FEDIVERSE (0.7.393): 1 = mark the federated Note sensitive (blurred behind a CW).',
  `content_warning`     varchar(255)   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'FEDIVERSE (0.7.393): Note.summary content-warning text shown before a sensitive image.',
  `fedi_published_at`   datetime       DEFAULT NULL
                        COMMENT 'FEDIVERSE (0.7.403): fediverse date LABEL override for a standalone SMACKONEOUT image (Note published ts). NULL = use img_date. Stamped by IMPRINT ORDER FOR FEDIVERSE, at parity with snap_posts.',
  -- SS-1407 A1. WHO TOOK THE PHOTOGRAPH. snap_posts has carried user_id since
  -- the canonical schema; snap_images never did, and TWO PLACES ALREADY QUERY
  -- IT -- archive.php's author filter and core/skin-view-model.php's
  -- photographer filter. Both are guarded and degrade quietly, so nothing is
  -- broken today, but the feature was started and left half done: the column
  -- existed only where an owner happened to have run the Flickr importer,
  -- which adds it ad hoc (core/flkrfckr-api.php). Declaring it here means the
  -- updater's schema sync gives it to every site instead.
  --
  -- NULLABLE, AND NOTHING BACKFILLS IT. NULL means "not recorded", which is
  -- the truth on every existing row. Writing every unattributed photograph to
  -- one account would be a false authorship claim baked into the database with
  -- no way afterwards to tell which rows were guessed, and there is no
  -- "primary admin" in the code to guess with. Attribution is Sean's decision;
  -- this is only the column it will need.
  --
  -- NO FOREIGN KEY, deliberately: deleting a user must not cascade away their
  -- photographs, and an install whose snap_users predates this cannot be
  -- forced into referential integrity by an updater.
  `user_id`             int unsigned   DEFAULT NULL
                        COMMENT 'Photographer - FK-by-convention to snap_users.id. NULL = not recorded. SS-1407 A1.',
  PRIMARY KEY (`id`),
  -- 0.7.469: the feed query is
  --   WHERE img_status='published' AND img_date <= ? ORDER BY sort_order ASC, id DESC
  -- and this table carried NO secondary index at all, so every feed render was a
  -- full table scan plus a filesort. idx_images_status_sort lets the optimiser
  -- filter on status and read straight out in display order (killing the
  -- filesort); idx_images_status_date serves the date-range filter and the
  -- published-count query.
  KEY `idx_images_status_sort` (`img_status`, `sort_order`, `id`),
  KEY `idx_images_status_date` (`img_status`, `img_date`),
  -- 0.7.989D (SQL audit): post_id drives the cover/stats LEFT JOIN probes and
  -- img_checksum the RSS orphan NOT EXISTS; both were unindexed and scanned.
  KEY `idx_images_post_id` (`post_id`),
  KEY `idx_images_checksum` (`img_checksum`),
  -- 0.7.989D (SQL audit B3): img_slug drives photographBySlug on every public
  -- photo view and the import slug-uniqueness probes; it was unindexed.
  KEY `idx_images_slug` (`img_slug`),
  KEY `idx_images_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- SS-1239: regenerable cache for the exact derivative served by ActivityPub.
CREATE TABLE IF NOT EXISTS `snap_ap_derivative_metadata` (
  `image_id`      int NOT NULL,
  `variant`       enum('bake','frame') NOT NULL,
  `relative_path` varchar(512) NOT NULL,
  `file_digest`   char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `blurhash`      varchar(50) NOT NULL,
  `width`         int unsigned NOT NULL,
  `height`        int unsigned NOT NULL,
  PRIMARY KEY (`image_id`, `variant`),
  CONSTRAINT `fk_ap_derivative_image` FOREIGN KEY (`image_id`) REFERENCES `snap_images` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── POSTS (image wrappers for carousels, panoramas, longform) ───────────────

CREATE TABLE IF NOT EXISTS `snap_posts` (
  `id`                int            NOT NULL AUTO_INCREMENT,
  `title`             text           COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug`              varchar(600)   COLLATE utf8mb4_unicode_ci NOT NULL,
  `description`       text           COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `post_type`         enum('single','carousel','panorama','longform') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'single',
  `status`            varchar(20)    COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'published',
  `created_at`        datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `allow_comments`    tinyint(1)     NOT NULL DEFAULT 1,
  `allow_download`    tinyint(1)     NOT NULL DEFAULT 0,
  `download_url`      varchar(500)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `download_count`    int            NOT NULL DEFAULT 0,
  `panorama_rows`     tinyint        NOT NULL DEFAULT 1,
  `import_source`     varchar(50)    COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `import_id`         varchar(200)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `post_img_size_pct` tinyint unsigned NOT NULL DEFAULT 100,
  `post_border_px`    tinyint unsigned NOT NULL DEFAULT 0,
  `post_border_color` char(7)        COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '#000000',
  `post_bg_color`     char(7)        COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '#ffffff',
  `post_shadow`       tinyint unsigned NOT NULL DEFAULT 0,
  `content`           longtext       COLLATE utf8mb4_unicode_ci DEFAULT NULL
                      COMMENT 'Body content for longform (SmackTalk) posts — migration 041',
  `colophon`          longtext       COLLATE utf8mb4_unicode_ci DEFAULT NULL
                      COMMENT 'Optional post ephemera such as camera, materials, or production notes.',
  `signature_image_id` int unsigned  DEFAULT NULL
                      COMMENT 'Optional closing signature image — FK to snap_images.id. LEGACY/back-compat: follows the light surface. NULL keeps its original meaning here — no signature on this post — so nothing already published moves.',
  `signature_light_image_id` int unsigned DEFAULT NULL
                      COMMENT 'Closing signature for the LIGHT surface — FK to snap_images.id. Four states: NULL inherits the blog default, 0 is an explicit opt-out, an id selects that image, and an omitted field preserves whatever is stored. Added for the two-variant signature contract.',
  `signature_dark_image_id` int unsigned DEFAULT NULL
                      COMMENT 'Closing signature for the DARK surface — FK to snap_images.id. Same four states as signature_light_image_id. Added for the two-variant signature contract.',
  `featured_asset_id` int unsigned   DEFAULT NULL
                      COMMENT 'Legacy hero image for longform posts — FK to snap_assets.id (Library). Superseded by featured_image_id (Gallery) as the cover source — migration 041',
  `featured_image_id` int unsigned   DEFAULT NULL
                      COMMENT 'Cover/featured image for longform posts — FK to snap_images.id (the Gallery). Drives the post banner + listing thumbnail (0.7.393). Gallery-sourced, like a GRAMOFSMACK cover.',
  `show_featured_image` tinyint(1) NOT NULL DEFAULT 1
                      COMMENT 'Whether the featured image is rendered inside the single post. It remains available to listings and social previews when hidden.',
  `trigram_id`        int unsigned   DEFAULT NULL
                      COMMENT 'FK to snap_trigrams.id — NULL = normal post cover',
  `cover_pos_x`       tinyint unsigned  NOT NULL DEFAULT 50
                      COMMENT 'SMACKTALK cover pan, horizontal %, 0-100 (50=centre). Non-destructive: object-position at render. Cover frame shape is per-skin (manifest cover_aspect).',
  `cover_pos_y`       tinyint unsigned  NOT NULL DEFAULT 50
                      COMMENT 'SMACKTALK cover pan, vertical %, 0-100 (50=centre).',
  `cover_zoom`        smallint unsigned NOT NULL DEFAULT 100
                      COMMENT 'SMACKTALK cover zoom %, 100-300 (100=no zoom). Applied as transform:scale at render.',
  `sort_order`        int            NOT NULL DEFAULT 0
                      COMMENT 'Manual feed order. 0 = unset (falls back to created_at DESC).',
  `user_id`           int unsigned   DEFAULT NULL
                      COMMENT 'FK to snap_users — post author/owner (multi-user attribution). NULL = legacy/unattributed. Web-admin wiring pending.',
  `fedi_enabled`      tinyint(1)     NOT NULL DEFAULT 1
                      COMMENT 'FEDIVERSE (0.7.367): 1 = eligible to federate; 0 = never push this post to the fediverse.',
  `fedi_pushed_at`    datetime       DEFAULT NULL
                      COMMENT 'FEDIVERSE (0.7.367): last time this post was pushed to the fediverse. NULL = staged, not yet pushed.',
  `fedi_published_at` datetime       DEFAULT NULL
                      COMMENT 'FEDIVERSE (0.7.367): fediverse date LABEL override (the Note published ts). NULL = use created_at. Does NOT change remote order — order is delivery order.',
  `is_pinned`         tinyint(1)     NOT NULL DEFAULT 0
                      COMMENT 'FEDIVERSE (0.7.393): 1 = pinned to the profile featured collection.',
  `is_sensitive`      tinyint(1)     NOT NULL DEFAULT 0
                      COMMENT 'FEDIVERSE (0.7.393): 1 = mark the federated Note sensitive (blurred behind a CW).',
  `content_warning`   varchar(255)   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                      COMMENT 'FEDIVERSE (0.7.393): Note.summary content-warning text shown before a sensitive post.',
  `portfolio_post`    tinyint(1)     NOT NULL DEFAULT 0
                      COMMENT 'PORTFOLIO: 1 = this post is a standing portfolio page rather than a dated entry. DESIGNATION ONLY — it hides nothing by itself. Visibility is the three exclude_* flags, so a page can be marked now and its visibility decided later without a schema change.',
  `exclude_from_archive` tinyint(1)  NOT NULL DEFAULT 0
                      COMMENT 'PORTFOLIO: 1 = keep out of archive and landing listings, and out of the photograph archive and taxonomy counts via snap_post_images. Never affects the post own URL.',
  `exclude_from_search` tinyint(1)   NOT NULL DEFAULT 0
                      COMMENT 'PORTFOLIO: 1 = keep out of both halves of site search.',
  `exclude_from_feed`  tinyint(1)    NOT NULL DEFAULT 0
                      COMMENT 'PORTFOLIO: 1 = keep out of the RSS feed and the public profile listing. FEDIVERSE IS NOT THIS FLAG — use fedi_enabled, which already gates delivery and every outbox listing. Two switches for one surface would drift.',
  `primary_album_id`  int unsigned   DEFAULT NULL
                      COMMENT 'PORTFOLIO: FK to snap_albums.id. The ONE album used to build this post canonical album/category/slug URL. A photograph may belong to many albums, so something must choose deterministically and SS-1185 requires that the choice be explicit — the owner picks it rather than the system guessing by id or alphabet, because an automatic choice changes a live URL by itself the moment a membership changes. NULL = not designated, and the post keeps its flat /slug.',
  `primary_category_id` int unsigned DEFAULT NULL
                      COMMENT 'PORTFOLIO: FK to snap_categories.id. The ONE category used in the canonical URL, for the same reason as primary_album_id. NULL = not designated.',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_slug` (`slug`),
  KEY `idx_status` (`status`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_post_type` (`post_type`),
  KEY `idx_trigram` (`trigram_id`),
  KEY `idx_posts_signature_image` (`signature_image_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── TRIGRAMS ─────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_trigrams` (
  `id`           INT UNSIGNED         NOT NULL AUTO_INCREMENT,
  `trigram_type` ENUM('slice','group') NOT NULL DEFAULT 'slice'
                 COMMENT 'slice=GD/Imagick cut in SnapSmack; group=pre-sliced external import',
  `source_path`  VARCHAR(500)         NULL COMMENT 'Original uploaded source image — NULL for group type',
  `orientation`  ENUM('h','v')        NOT NULL DEFAULT 'h' COMMENT 'h=horizontal L/M/R, v=vertical T/M/B',
  `cut_a`        SMALLINT UNSIGNED    NULL COMMENT 'First cut point px — NULL for group type',
  `cut_b`        SMALLINT UNSIGNED    NULL COMMENT 'Second cut point px — NULL for group type',
  `post_id_1`    INT UNSIGNED         NOT NULL COMMENT 'Post assigned slice 1 (L or T)',
  `post_id_2`    INT UNSIGNED         NOT NULL COMMENT 'Post assigned slice 2 (middle)',
  `post_id_3`    INT UNSIGNED         NOT NULL COMMENT 'Post assigned slice 3 (R or B)',
  `created_at`   DATETIME             NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_post_1` (`post_id_1`),
  KEY `idx_post_2` (`post_id_2`),
  KEY `idx_post_3` (`post_id_3`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── POST → IMAGE PIVOT ───────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_post_images` (
  `id`               int            NOT NULL AUTO_INCREMENT,
  `post_id`          int            NOT NULL,
  `image_id`         int            NOT NULL,
  `sort_position`    smallint       NOT NULL DEFAULT 0,
  `is_cover`         tinyint(1)     NOT NULL DEFAULT 0,
  `grid_col`         tinyint        DEFAULT NULL,
  `grid_row`         tinyint        DEFAULT NULL,
  `img_size_pct`     tinyint unsigned NOT NULL DEFAULT 100,
  `img_border_px`    tinyint unsigned NOT NULL DEFAULT 0,
  `img_border_color` char(7)        COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '#000000',
  `img_bg_color`     char(7)        COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '#ffffff',
  `img_shadow`       tinyint unsigned NOT NULL DEFAULT 0,
  `img_crop_mode`    enum('fit','fill') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'fit'
                     COMMENT 'fit = contain in 1:1 panel (optional frame); fill = IG square crop (cover). Per-image, set by the gram composer.',
  `img_focus_x`      tinyint unsigned NOT NULL DEFAULT 50
                     COMMENT 'Square-crop focal point, horizontal %, 0-100 (50=centre). Per-image, set by the crop/zoom widget.',
  `img_focus_y`      tinyint unsigned NOT NULL DEFAULT 50
                     COMMENT 'Square-crop focal point, vertical %, 0-100 (50=centre).',
  `img_zoom`         smallint unsigned NOT NULL DEFAULT 100
                     COMMENT 'Square-crop zoom %, 100-300 (100=no zoom). Crop dim = min(w,h)/(zoom/100).',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_image` (`image_id`),
  KEY `idx_post_id` (`post_id`),
  KEY `idx_sort` (`post_id`, `sort_position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── TAXONOMY ─────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_categories` (
  `id`              int   NOT NULL AUTO_INCREMENT,
  `cat_name`        varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cat_slug`        varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cat_description` text  COLLATE utf8mb4_unicode_ci,
  `cover_image_id`  int   DEFAULT NULL
                    COMMENT 'Optional manual cover override — FK to snap_images',
  `show_in_archive` tinyint(1) NOT NULL DEFAULT 1
                    COMMENT '1 = visible in public archive, 0 = hidden (added 0.7.9f)',
  `featured_post_id` int unsigned DEFAULT NULL
                    COMMENT 'Hero image source for category gallery views — migration 039',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_albums` (
  `id`                int  NOT NULL AUTO_INCREMENT,
  `album_name`        varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `album_description` text COLLATE utf8mb4_unicode_ci,
  `cover_image_id`    int  DEFAULT NULL
                      COMMENT 'Optional manual cover override — FK to snap_images',
  `featured_post_id`  int unsigned DEFAULT NULL
                      COMMENT 'Hero image source for album gallery views — migration 039',
  `view_count`        int NOT NULL DEFAULT 0
                      COMMENT 'Album page-view tally — incremented on archive.php?album=N',
  `album_slug`        varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''
                      COMMENT 'URL token for the album segment of /<album>/<category>/<slug>. Minted by snap_unique_slug() in core/slug.php — the ONE place slugs are made. Set once and never changed by a rename, so a shared link survives the album being retitled. Backfilled from album_name by core/schema-sync.php, which deduplicates with -2/-3 and never overwrites a slug the owner has set. DEFAULT is empty rather than NULL so the backfill can find unset rows with one predicate on either engine; an empty slug means not yet backfilled, and the album keeps its ?album=N address until it is.',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_tags` (
  `id`           int unsigned  NOT NULL AUTO_INCREMENT,
  `tag`          varchar(100)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug`         varchar(100)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `use_count`    int unsigned  DEFAULT 0,
  `color_family` varchar(20)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at`   timestamp     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tag_slug` (`slug`),
  KEY `idx_tags_color_family` (`color_family`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── PIVOT TABLES ─────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_image_cat_map` (
  `image_id` int NOT NULL,
  `cat_id`   int NOT NULL,
  PRIMARY KEY (`image_id`, `cat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_image_album_map` (
  `image_id` int NOT NULL,
  `album_id` int NOT NULL,
  PRIMARY KEY (`image_id`, `album_id`),
  KEY `idx_iam_album` (`album_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_image_tags` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `image_id`   int unsigned NOT NULL,
  `tag_id`     int unsigned NOT NULL,
  `created_at` timestamp    DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_image_tag` (`image_id`, `tag_id`),
  KEY `idx_image_tags_image_id` (`image_id`),
  KEY `idx_image_tags_tag_id`   (`tag_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_post_cat_map` (
  `post_id` int NOT NULL,
  `cat_id`  int NOT NULL,
  PRIMARY KEY (`post_id`, `cat_id`),
  KEY `idx_cat_id` (`cat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_post_album_map` (
  `post_id`  int NOT NULL,
  `album_id` int NOT NULL,
  PRIMARY KEY (`post_id`, `album_id`),
  KEY `idx_album_id` (`album_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── STATIC PAGES ─────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_pages` (
  `id`           int          NOT NULL AUTO_INCREMENT,
  `slug`         varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title`        varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `content`      longtext     COLLATE utf8mb4_unicode_ci,
  `image_asset`  varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `image_size`   varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'full',
  `image_align`  varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'center',
  `image_shadow` tinyint(1)   NOT NULL DEFAULT 0,
  `is_active`    tinyint(1)   DEFAULT '1',
  `menu_order`   int          DEFAULT '0',
  `created_at`   timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── SETTINGS ─────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_settings` (
  `setting_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `setting_val` longtext     COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── COMMENTS ─────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_comments` (
  `id`             int          NOT NULL AUTO_INCREMENT,
  `img_id`         int          NULL,
  `post_id`        int          DEFAULT NULL
                   COMMENT 'Longform federation: parent post when no image row exists.',
  `comment_author` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comment_url`    varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comment_email`  varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comment_text`   text         COLLATE utf8mb4_unicode_ci,
  `comment_date`   datetime     DEFAULT CURRENT_TIMESTAMP,
  `comment_ip`     varchar(45)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fp_hash`        varchar(64)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'SHA-256 browser fingerprint',
  `is_approved`    tinyint(1)   DEFAULT '0',
  `is_spam`        tinyint(1)   NOT NULL DEFAULT '0'
                   COMMENT 'SMACK YOUR MOUTH: non-destructive spam flag; approve clears it.',
  `ap_source`      enum('local','fediverse') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'local'
                   COMMENT 'FEDIVERSE (0.7.344): local blog comment vs a federated reply.',
  `ap_actor_url`   varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL
                   COMMENT 'Remote commenter actor id (fediverse comments only).',
  `ap_object_id`   varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL
                   COMMENT 'Remote Note id of an inbound comment — dedup key.',
  `ap_note_id`     varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL
                   COMMENT 'The Note id we assign a LOCAL comment when federating it out, so replies thread.',
  `ap_in_reply_to` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL
                   COMMENT 'The parent Note id this comment replies to (post Note or another comment Note).',
  PRIMARY KEY (`id`),
  KEY `img_id` (`img_id`),
  KEY `post_id` (`post_id`),
  KEY `idx_fp_hash` (`fp_hash`),
  UNIQUE KEY `uq_ap_object` (`ap_object_id`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── USERS ────────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_users` (
  `id`                    int          NOT NULL AUTO_INCREMENT,
  `username`              varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `display_name`          varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password_hash`         varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_role`             varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'editor',
  `email`                 varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `preferred_skin`        varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT 'default-dark',
  `ui_mode`               varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bigwheel',
  `default_signature_light_image_id` int unsigned DEFAULT NULL,
  `default_signature_dark_image_id`  int unsigned DEFAULT NULL,
  `recovery_code_hash`    varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `force_password_change` tinyint(1)   NOT NULL DEFAULT 0,
  `totp_secret`           varchar(32)  DEFAULT NULL,
  `totp_enabled`          tinyint(1)   NOT NULL DEFAULT 0,
  `totp_recovery_json`    text         DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── BLOGROLL ─────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_blogroll_cats` (
  `id`       int          NOT NULL AUTO_INCREMENT,
  `cat_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_blogroll` (
  `id`               int          NOT NULL AUTO_INCREMENT,
  `peer_name`        varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `peer_url`         varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cat_id`           int          DEFAULT NULL,
  `peer_rss`         varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `peer_desc`        text         COLLATE utf8mb4_unicode_ci,
  `sort_order`       int          NOT NULL DEFAULT '0',
  `rss_last_fetched` datetime     DEFAULT NULL,
  `rss_last_updated` datetime     DEFAULT NULL,
  `source_hub_url`   varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL
                     COMMENT 'Hub URL that synced this entry — NULL = locally added',
  PRIMARY KEY (`id`),
  KEY `idx_source_hub_url` (`source_hub_url`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── ASSETS / MIGRATIONS ──────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_assets` (
  `id`             int          NOT NULL AUTO_INCREMENT,
  `asset_name`     varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `asset_path`     varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `asset_alt`      varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL
                   COMMENT 'Accessibility ALT text for inline [img:ID] assets. Falls back to asset_name on render when NULL/blank. Added 0.7.512.',
  `asset_caption`  varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL
                   COMMENT 'Owner-written display caption shown in the media-image lightbox (SS-1216). Separate from asset_alt; empty = no caption, never a page/post title fallback.',
  `asset_checksum` varchar(64)  COLLATE utf8mb4_unicode_ci DEFAULT NULL
                   COMMENT 'SHA-256 hash for recovery verification',
  `asset_border_width` tinyint unsigned NOT NULL DEFAULT 0
                   COMMENT 'Global image border width in px (0-10, 0 = no border). Applied everywhere [img:ID] renders.',
  `asset_border_color` varchar(7)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '#000000'
                   COMMENT 'Global image border colour (hex). Paired with asset_border_width.',
  `created_at`     timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_migrations` (
  `migration`  varchar(100) NOT NULL,
  `applied_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`migration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── AUTH / SECURITY ──────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_password_resets` (
  `id`     int          NOT NULL AUTO_INCREMENT,
  `email`  varchar(255) NOT NULL,
  `token`  varchar(64)  NOT NULL,
  `expiry` datetime     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_password_resets_email` (`email`),
  KEY `idx_password_resets_token` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_rate_limits` (
  `id`           int unsigned NOT NULL AUTO_INCREMENT,
  `ip`           varchar(45)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `action`       varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `count`        int unsigned NOT NULL DEFAULT 1,
  `window_start` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ip_action` (`ip`, `action`),
  KEY `idx_window` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_ip_bans` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `ip`         varchar(45)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason`     varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'auto:brute_force',
  `banned_at`  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ip` (`ip`),
  KEY `idx_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_totp_devices` (
  `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `user_id`     INT UNSIGNED    NOT NULL,
  `token_hash`  CHAR(64)        NOT NULL COMMENT 'SHA-256 hex of the raw trust token',
  `device_hint` VARCHAR(120)    NOT NULL DEFAULT '' COMMENT 'Browser/OS hint stored at trust time',
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_token_hash` (`token_hash`),
  KEY `idx_user_expires` (`user_id`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── COMMUNITY (optional feature set) ────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_community_users` (
  `id`             int unsigned NOT NULL AUTO_INCREMENT,
  `username`       varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `display_name`   varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email`          varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password_hash`  varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `avatar_url`     varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `bio`            text         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status`         enum('active','unverified','suspended') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'unverified',
  `email_verified` tinyint(1)   NOT NULL DEFAULT 0,
  `last_seen_at`   datetime     DEFAULT NULL,
  `created_at`     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_username` (`username`),
  UNIQUE KEY `uq_email` (`email`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_community_sessions` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `user_id`    int unsigned NOT NULL,
  `token`      varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` datetime     NOT NULL,
  `ip`         varchar(45)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_token` (`token`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_community_tokens` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `user_id`    int unsigned NOT NULL,
  `token`      varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `type`       varchar(30)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` datetime     NOT NULL,
  `used_at`    datetime     DEFAULT NULL,
  `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_token` (`token`),
  KEY `idx_user_type` (`user_id`, `type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_community_comments` (
  `id`           int unsigned NOT NULL AUTO_INCREMENT,
  `post_id`      int unsigned NOT NULL,
  `user_id`      int unsigned NULL DEFAULT NULL,
  `guest_name`   varchar(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `guest_email`  varchar(200) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `guest_url`    varchar(500) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `comment_text` text         COLLATE utf8mb4_unicode_ci NOT NULL,
  `status`       enum('visible','hidden','deleted') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'visible',
  `ip`           varchar(45)  COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `fp_hash`      varchar(64)  COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL COMMENT 'SHA-256 browser fingerprint',
  `created_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `edited_at`    datetime     DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_post_status` (`post_id`, `status`),
  KEY `idx_fp_hash` (`fp_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_likes` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `post_id`    int unsigned NOT NULL,
  `user_id`    int unsigned NOT NULL,
  `guest_hash` varchar(64)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_post_user` (`post_id`, `user_id`),
  KEY `idx_post_id` (`post_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_likes_guest` (`post_id`, `guest_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_reactions` (
  `id`            int unsigned NOT NULL AUTO_INCREMENT,
  `post_id`       int unsigned NOT NULL,
  `user_id`       int unsigned NOT NULL,
  `guest_hash`    varchar(64)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reaction_code` varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_post_user` (`post_id`, `user_id`),
  KEY `idx_post_id` (`post_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_reactions_guest` (`post_id`, `guest_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── BAN LIST ─────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_ban_list` (
  `id`          int unsigned     NOT NULL AUTO_INCREMENT,
  `ban_type`    enum('fingerprint','ip','email_hash')
                COLLATE utf8mb4_unicode_ci NOT NULL,
  `ban_value`   varchar(255)     COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason`      varchar(500)     COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `banned_at`   datetime         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `banned_by`   int unsigned     DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY  `uq_ban`       (`ban_type`, `ban_value`),
  KEY         `idx_type_val` (`ban_type`, `ban_value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Centralised ban list: fingerprint, IP, and email-hash bans';


-- ─── SHIELD TIER 1 — HUB SHARED BAN REGISTRY ────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_hub_shared_bans` (
  `id`            int unsigned     NOT NULL AUTO_INCREMENT,
  `ban_type`      enum('fingerprint','ip','email_hash') COLLATE utf8mb4_unicode_ci NOT NULL,
  `ban_value`     char(64)         COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'SHA-256 hex. Never a raw IP or email.',
  `reason`        varchar(64)      COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `reported_by`   varchar(255)     COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'URL of the spoke that first reported this hash.',
  `first_seen`    datetime         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen`     datetime         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `report_count`  int unsigned     NOT NULL DEFAULT 1 COMMENT 'Number of distinct spokes that have reported this hash.',
  `removed`       tinyint(1)       NOT NULL DEFAULT 0 COMMENT '1 = manually cleared by hub admin, excluded from distribution.',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_type_val` (`ban_type`, `ban_value`),
  KEY `idx_last_seen` (`last_seen`),
  KEY `idx_removed`   (`removed`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Consolidated cross-spoke ban registry (SnapSmack Shield Tier 1)';

CREATE TABLE IF NOT EXISTS `snap_ste_scores` (
  `ban_type`     varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL
                 COMMENT 'ip, email, fingerprint',
  `ban_hash`     varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL
                 COMMENT 'SHA-256 hash of the raw value',
  `score`        float        NOT NULL DEFAULT 0,
  `colour_level` varchar(10)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'green'
                 COMMENT 'green, yellow, orange, red, black',
  `last_updated` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP
                 ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`ban_type`, `ban_hash`),
  KEY `idx_colour` (`colour_level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Local cache of SMACK THE ENEMY network reputation scores';


-- ─── SEMANTIC ANALYSIS ────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_comments_semantic` (
  `id`                int unsigned     NOT NULL AUTO_INCREMENT,
  `comment_id`        int unsigned     NOT NULL,
  `fingerprint_hash`  varchar(255)     COLLATE utf8mb4_unicode_ci NOT NULL,
  `comment_text`      longtext         COLLATE utf8mb4_unicode_ci NOT NULL,
  `tfidf_vector`      json             DEFAULT NULL
                      COMMENT '0.7.9L: TF-IDF vector for cosine similarity analysis',
  `created_at`        timestamp        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fingerprint` (`fingerprint_hash`),
  KEY `idx_created`     (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Comment text and TF-IDF vectors for semantic duplicate detection';

CREATE TABLE IF NOT EXISTS `snap_keywords` (
  `id`          int unsigned     NOT NULL AUTO_INCREMENT,
  `keyword`     varchar(500)     COLLATE utf8mb4_unicode_ci NOT NULL,
  `match_type`  enum('exact','substring','regex')
                COLLATE utf8mb4_unicode_ci DEFAULT 'substring',
  `severity`    enum('flag','reject')
                COLLATE utf8mb4_unicode_ci DEFAULT 'flag',
  `reason`      varchar(255)     COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `added_at`    timestamp        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `added_by`    varchar(100)     COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_keyword` (`keyword`),
  KEY `idx_keyword`   (`keyword`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Banned keywords and phrases for content-based troll blocking';


-- ─── STATS ────────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_stats` (
  `id`            int unsigned  NOT NULL AUTO_INCREMENT,
  `hit_at`        datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `page_type`     varchar(50)   COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'unknown',
  `page_slug`     varchar(600)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `image_id`      int unsigned  DEFAULT NULL,
  `referrer`      varchar(500)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `referrer_host` varchar(255)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent`    varchar(500)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `browser`       varchar(100)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `os`            varchar(100)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `country`       varchar(10)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip_hash`       varchar(64)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_bot`        tinyint(1)    NOT NULL DEFAULT 0,
  `search_term`   varchar(255)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dwell_ms`      int unsigned  DEFAULT NULL,
  `bot_reason`    varchar(32)   COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Why is_bot=1: NULL = user-agent match; single-direct = behavioural (0.7.713D)',
  PRIMARY KEY (`id`),
  KEY `idx_hit_at`   (`hit_at`),
  KEY `idx_is_bot`   (`is_bot`),
  KEY `idx_image_id` (`image_id`),
  KEY `idx_stats_enriched` (`is_bot`, `hit_at`, `image_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_stats_daily` (
  `id`              int unsigned NOT NULL AUTO_INCREMENT,
  `stat_date`       date         NOT NULL,
  `total_views`     int unsigned NOT NULL DEFAULT 0,
  `unique_visitors` int unsigned NOT NULL DEFAULT 0,
  `bot_views`       int unsigned NOT NULL DEFAULT 0,
  `top_image_id`    int unsigned DEFAULT NULL,
  `top_referrer`    varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stat_date` (`stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── PIMPOTRON ── REMOVED in 0.7.267 ─────────────────────────────────────────
-- KIOSK engine retired (secaudit 026). Tables snap_pimpotron_slideshows /
-- snap_pimpotron_slides dropped via migrations/migrate-drop-pimpotron.sql.
-- Removed from canonical so schema-sync does not recreate them.


-- ─── OH SNAP! / UNZUCKER API KEYS ────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_ohsnap_keys` (
  `id`           int            NOT NULL AUTO_INCREMENT,
  `label`        varchar(100)   COLLATE utf8mb4_unicode_ci NOT NULL
                 COMMENT 'Human-readable label assigned at creation',
  `key_type`     varchar(20)    COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ohsnap'
                 COMMENT 'ohsnap | smackpress | unzucker',
  `key_hash`     varchar(64)    COLLATE utf8mb4_unicode_ci NOT NULL
                 COMMENT 'SHA-256 hex digest of the raw key — key itself is never stored',
  `key_prefix`   varchar(8)     COLLATE utf8mb4_unicode_ci NOT NULL
                 COMMENT 'First 8 chars of raw key for identification in the UI',
  `is_active`    tinyint(1)     NOT NULL DEFAULT 1,
  `user_id`      int unsigned   DEFAULT NULL
                 COMMENT 'FK to snap_users — the user this key acts as. Import keys MUST be bound (per-user attribution); NULL = legacy key (reject imports, force regen).',
  `created_at`   datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` datetime       DEFAULT NULL,
  `expires_at`   datetime       DEFAULT NULL
                 COMMENT 'Mandatory key expiry (<=4 weeks) as of 0.7.263; NULL = legacy key, no expiry',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_key_hash` (`key_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS snap_ohsnap_private_effects (
    owner_id INT UNSIGNED NOT NULL,
    effect_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    effect_source LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (owner_id, effect_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SNAP HQ device licences are deliberately separate from tool API keys.  An
-- activation secret is single-use; after activation the desktop authenticates
-- with its own Ed25519 public key.  IP addresses are audit data, never identity.
CREATE TABLE IF NOT EXISTS `snap_desktop_activation_keys` (
  `id`                  bigint unsigned NOT NULL AUTO_INCREMENT,
  `key_hash`            char(64)         COLLATE utf8mb4_unicode_ci NOT NULL,
  `key_prefix`          varchar(12)      COLLATE utf8mb4_unicode_ci NOT NULL,
  `label`               varchar(100)     COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'SNAP HQ device',
  `created_by_user_id`  int unsigned     DEFAULT NULL,
  `created_at`          datetime         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at`          datetime         NOT NULL,
  `consumed_at`         datetime         DEFAULT NULL,
  `consumed_device_id`  char(36)         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_desktop_activation_hash` (`key_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_desktop_devices` (
  `id`                  char(36)         COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id`             int unsigned     DEFAULT NULL,
  `public_key`          varchar(100)     COLLATE utf8mb4_unicode_ci NOT NULL,
  `fingerprint`         char(64)         COLLATE utf8mb4_unicode_ci NOT NULL,
  `device_name`         varchar(120)     COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'SNAP HQ device',
  `locale_name`         varchar(40)      COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `timezone_name`       varchar(80)      COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `os_name`             varchar(160)     COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `hq_version`          varchar(40)      COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `first_ip`            varchar(45)      COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_ip`             varchar(45)      COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status`              enum('active','disabled','blocked') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `created_at`          datetime         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `first_used_at`       datetime         DEFAULT NULL,
  `last_used_at`        datetime         DEFAULT NULL,
  `term_started_at`     datetime         NOT NULL,
  `expires_at`          datetime         NOT NULL,
  `grace_ends_at`       datetime         NOT NULL,
  `disabled_at`         datetime         DEFAULT NULL,
  `blocked_at`          datetime         DEFAULT NULL,
  `token_version`       int unsigned     NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_desktop_device_fingerprint` (`fingerprint`),
  KEY `idx_desktop_device_status` (`status`),
  KEY `idx_desktop_device_last_used` (`last_used_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_desktop_nonces` (
  `device_id`  char(36)     COLLATE utf8mb4_unicode_ci NOT NULL,
  `nonce_hash` char(64)     COLLATE utf8mb4_unicode_ci NOT NULL,
  `seen_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`device_id`, `nonce_hash`),
  KEY `idx_desktop_nonce_seen` (`seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── MULTISITE MANAGEMENT ─────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_multisite_nodes` (
  `id`                  int unsigned   NOT NULL AUTO_INCREMENT,
  `role`                enum('hub','spoke') COLLATE utf8mb4_unicode_ci NOT NULL,
  `site_url`            varchar(500)   COLLATE utf8mb4_unicode_ci NOT NULL,
  `site_name`           varchar(255)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `site_tagline`        varchar(500)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `blogroll_desc`       varchar(500)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `api_key_local`       varchar(255)   COLLATE utf8mb4_unicode_ci NOT NULL
                        COMMENT 'Our key that the remote site uses to call us',
  `api_key_remote`      varchar(255)   COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''
                        COMMENT 'Key we use to call the remote site',
  `api_key_backup`      varchar(255)   COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''
                        COMMENT 'Least-privilege hub->spoke key valid ONLY on multisite/backup/* endpoints (0.7.261). Populated on (re)join; empty = use api_key_local fallback.',
  `software_version`    varchar(50)    COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_seen_at`        datetime       DEFAULT NULL,
  `ban_sync_cursor`     datetime       DEFAULT NULL
                        COMMENT 'Hub: timestamp of last successful ban sync with this spoke.',
  `post_count`          int unsigned   DEFAULT 0,
  `image_count`         int unsigned   DEFAULT 0,
  `pending_comments`    int unsigned   DEFAULT 0,
  `last_backup_at`      datetime       DEFAULT NULL,
  `last_backup_size`    bigint unsigned DEFAULT NULL,
  `last_backup_dest`    varchar(100)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_backup_status`  enum('ok','failed','unknown') COLLATE utf8mb4_unicode_ci DEFAULT 'unknown',
  `disk_usage_bytes`    bigint unsigned DEFAULT NULL,
  `maintenance_mode`    tinyint(1)     NOT NULL DEFAULT 0
                        COMMENT 'Cached from heartbeat: 1 = spoke is currently in maintenance mode',
  `smackback_status`    varchar(20)    NOT NULL DEFAULT 'unknown'
                        COMMENT 'Cached from heartbeat + push: clean|breach|unknown',
  `smackback_breach_at` datetime       DEFAULT NULL
                        COMMENT 'When breach was first detected on this spoke',
  `smackback_breach_files` mediumtext  COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'JSON: affected files from last breach report',
  `installed_skins`     text           COLLATE utf8mb4_unicode_ci DEFAULT NULL
                        COMMENT 'Cached from heartbeat (0.7.343): JSON map {slug: version} of skins installed on this spoke, so the hub only offers skin updates a spoke actually has.',
  `fediverse_enabled`  tinyint(1)     NOT NULL DEFAULT 0
                        COMMENT 'Cached from heartbeat (0.7.343): 1 = spoke has FEDIVERSE federation enabled.',
  `fedboard_sso_enabled` tinyint(1)    NOT NULL DEFAULT 0
                        COMMENT 'Heartbeat cache: spoke explicitly permits hub SSO/FEDBOARD entry.',
  `fediverse_followers` int unsigned  NOT NULL DEFAULT 0
                        COMMENT 'Cached from heartbeat (0.7.343): spoke fediverse follower count, for the fleet rollup.',
  `fediverse_following` int unsigned  NOT NULL DEFAULT 0
                        COMMENT 'Cached from heartbeat (0.7.391): spoke accepted-following count, for the fleet rollup.',
  `fediverse_likes`    int unsigned   NOT NULL DEFAULT 0
                        COMMENT 'Cached from heartbeat (0.7.391): spoke inbound fediverse like count, for the fleet rollup.',
  `fediverse_boosts`   int unsigned   NOT NULL DEFAULT 0
                        COMMENT 'Cached from heartbeat (0.7.391): spoke inbound boost count, for the fleet rollup.',
  `fediverse_replies`  int unsigned   NOT NULL DEFAULT 0
                        COMMENT 'Cached from heartbeat (0.7.391): spoke inbound reply+mention count, for the fleet rollup.',
  `active_skin`         varchar(64)    COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''
                        COMMENT 'Cached from heartbeat: slug of the active skin on this spoke, for the Fleet skin-status board. Empty until the spoke heartbeats a build that reports it.',
  `status`              enum('active','offline','disconnected') COLLATE utf8mb4_unicode_ci DEFAULT 'active',
  `connected_at`        datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_site_url` (`site_url`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_multisite_queue` (
  `id`           int unsigned   NOT NULL AUTO_INCREMENT,
  `node_id`      int unsigned   NOT NULL,
  `action`       varchar(50)    COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload`      text           COLLATE utf8mb4_unicode_ci,
  `status`       enum('pending','processing','completed','failed') COLLATE utf8mb4_unicode_ci DEFAULT 'pending',
  `attempts`     tinyint unsigned DEFAULT 0,
  `created_at`   datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `processed_at` datetime       DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_node_status` (`node_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_multisite_sso_tokens` (
  `id`             bigint unsigned NOT NULL AUTO_INCREMENT,
  `token_hash`     char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `destination`    enum('admin','fedboard') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'admin',
  `requested_by`   varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `expires_at`     datetime NOT NULL,
  `created_at`     datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sso_token_hash` (`token_hash`),
  KEY `ix_sso_token_expiry` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_multisite_sso_audit` (
  `id`             bigint unsigned NOT NULL AUTO_INCREMENT,
  `direction`      enum('hub','spoke') COLLATE utf8mb4_unicode_ci NOT NULL,
  `peer_url`       varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `destination`    enum('admin','fedboard') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'admin',
  `outcome`        varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `admin_user_id`  int unsigned DEFAULT NULL,
  `created_at`     datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_sso_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── MOSAICS ─────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_mosaics` (
  `id`         INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `title`      VARCHAR(150)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `asset_ids`  LONGTEXT      COLLATE utf8mb4_unicode_ci NOT NULL
               COMMENT 'JSON array of snap_assets IDs in display order',
  `focus_positions` LONGTEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL
               COMMENT 'JSON object keyed by image id: per-mosaic crop focal x/y percentages',
  `mosaic_weights` LONGTEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL
               COMMENT 'Optional JSON object keyed by snap_images ID with tile size adjustments (-1, 1, 2)',
  `mosaic_mirrors` LONGTEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL
               COMMENT 'Optional JSON array of ordered Gallery image ID groups to mirror horizontally',
  `gap`        TINYINT       NOT NULL DEFAULT 4
               COMMENT 'Gap in pixels between mosaic cells (0–20)',
  `emphasis`   VARCHAR(12)   COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'natural'
               COMMENT 'Block arrangement, sent to ss-engine-mosaic.js as data-emphasis: natural|balanced|landscape|portrait',
  `layout`     VARCHAR(12)   COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'asymmetric'
               COMMENT 'Which engine renders the block: asymmetric (ss-engine-mosaic) | columns, square (ss-engine-columns) | rows (ss-engine-rows). emphasis applies to asymmetric only',
  `gallery_shuffle` TINYINT(1)  NOT NULL DEFAULT 0
               COMMENT 'SS-1185: 1 = show this mosaic photographs in a random order on each view. PRESENTATION ONLY — asset_ids keeps the authored order and is never rewritten, so turning this off gives the arranged sequence back exactly. Lives here and not on snap_posts because a post may hold several mosaics and each is a separate gallery; one WordPress gallery maps to one mosaic. Default 0 so an import that says nothing keeps the authored order.',
  `created_at` TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── COLLECTIONS ──────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_collections` (
  `id`              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `title`           VARCHAR(150)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug`            VARCHAR(150)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `description`     TEXT          COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `default_display` ENUM('browse','slideshow') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'browse',
  `cover_image_id`  INT UNSIGNED  DEFAULT NULL
                    COMMENT 'Hero image — NULL falls back to first collection member',
  `sort_order`      INT           NOT NULL DEFAULT 0,
  `published`       TINYINT       NOT NULL DEFAULT 0
                    COMMENT '0=hidden from public, 1=live',
  `created_at`      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_collection_items` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `collection_id` INT UNSIGNED NOT NULL,
  `item_type`     ENUM('post','album','category','image') COLLATE utf8mb4_unicode_ci NOT NULL,
  `item_id`       INT UNSIGNED NOT NULL,
  `sort_order`    INT          NOT NULL DEFAULT 0,
  `added_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `image_id`      INT UNSIGNED NOT NULL DEFAULT 0
                  COMMENT 'v0.2 image-folio member — FK to snap_images.id',
  `position`      INT          NOT NULL DEFAULT 0,
  `caption`       TEXT         COLLATE utf8mb4_unicode_ci DEFAULT NULL
                  COMMENT 'Collection-specific caption; overrides post description in collection context',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_collection_item` (`collection_id`, `item_type`, `item_id`),
  KEY `idx_collection` (`collection_id`),
  KEY `idx_item` (`item_type`, `item_id`),
  CONSTRAINT `fk_ci_collection`
      FOREIGN KEY (`collection_id`) REFERENCES `snap_collections` (`id`)
      ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SMACKTHEMUP: GYSS may delete one photograph only after password + TOTP.
-- The authorization window and audit trail are administrative state, not a
-- second content model.
CREATE TABLE IF NOT EXISTS `snap_gyss_delete_windows` (
  `key_id`     INT UNSIGNED NOT NULL,
  `user_id`    INT UNSIGNED NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `opened_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`key_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_gyss_delete_audit` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key_id`     INT UNSIGNED NOT NULL,
  `user_id`    INT UNSIGNED NOT NULL,
  `image_id`   INT UNSIGNED NOT NULL,
  `deleted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_gyss_delete_image` (`image_id`),
  KEY `idx_gyss_delete_when` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SS-1070: GYSS scoped-key metadata edits -- who changed which photograph, and
-- what it was before. Also created on first use by core/gyss-metadata-audit.php.
CREATE TABLE IF NOT EXISTS `snap_gyss_metadata_audit` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `batch_id`    CHAR(32) NOT NULL,
  `key_id`      INT UNSIGNED NOT NULL,
  `user_id`     INT UNSIGNED NOT NULL,
  `image_id`    INT UNSIGNED NOT NULL,
  `before_json` MEDIUMTEXT NOT NULL,
  `after_json`  MEDIUMTEXT NOT NULL,
  `changed_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_gyss_meta_image` (`image_id`),
  KEY `idx_gyss_meta_when` (`changed_at`),
  KEY `idx_gyss_meta_batch` (`batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── BUCKETS ──────────────────────────────────────────────────────────────────
-- A post's working set of Gallery photos: "these are the photos I am writing
-- this essay from". Private and editorial — nothing here is published on its
-- own, which is what separates it from snap_collections (a public folio).
--
-- It exists so the MOSAIC picker has something to narrow by. Without it the
-- picker can only offer the whole Gallery in one endless scroll, and the only
-- way to work was to pre-sort photos into folders on the desktop first.
--
-- Deliberately NOT snap_post_images: that table's UNIQUE KEY is on image_id
-- alone, so a photo may belong to exactly one post forever. A bucket photo has
-- to be reusable across posts (a motif that recurs, a cover used twice), so the
-- uniqueness here is the PAIR.
CREATE TABLE IF NOT EXISTS `snap_bucket_items` (
  `id`       INT       NOT NULL AUTO_INCREMENT,
  `post_id`  INT       NOT NULL,
  `image_id` INT       NOT NULL
             COMMENT 'FK to snap_images.id — Gallery photo, same pile the mosaic picker reads',
  `position` INT       NOT NULL DEFAULT 0,
  `added_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bucket_post_image` (`post_id`, `image_id`),
  KEY `idx_bucket_post_position` (`post_id`, `position`),
  CONSTRAINT `fk_bucket_post`
      FOREIGN KEY (`post_id`) REFERENCES `snap_posts` (`id`)
      ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── GROUPS (self-hosted, Flickr-style) ───────────────────────────────────────
-- Reborn Flickr Groups: members (snap_community_users), a shared photo pool
-- (the snap_collections pattern), and local discussion (the snap_community_comments
-- pattern — NOT the remote forum). A federated Group actor is a later phase.

CREATE TABLE IF NOT EXISTS `snap_groups` (
  `id`             int unsigned NOT NULL AUTO_INCREMENT,
  `name`           varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug`           varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description`    text         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rules`          text         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cover_image_id` int unsigned DEFAULT NULL COMMENT 'snap_images.id — group hero',
  `privacy`        enum('public','members','invite') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'public',
  `join_policy`    enum('open','approval','closed')  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `pool_policy`    enum('members','moderated')       COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'members'
                   COMMENT 'members = any member adds live; moderated = adds queue as pending',
  `created_by`     int unsigned DEFAULT NULL COMMENT 'snap_community_users.id (owner)',
  `member_count`   int unsigned NOT NULL DEFAULT 0 COMMENT 'denormalized active-member count',
  `published`      tinyint(1)   NOT NULL DEFAULT 0 COMMENT '0=hidden, 1=live',
  `created_at`     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_group_slug` (`slug`),
  KEY `idx_group_pub` (`published`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_group_members` (
  `id`        int unsigned NOT NULL AUTO_INCREMENT,
  `group_id`  int unsigned NOT NULL,
  `user_id`   int unsigned NOT NULL COMMENT 'snap_community_users.id',
  `role`      enum('member','moderator','admin') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'member',
  `status`    enum('active','pending','banned')  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `joined_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_group_user` (`group_id`, `user_id`),
  KEY `idx_gm_user` (`user_id`),
  KEY `idx_gm_group_status` (`group_id`, `status`),
  CONSTRAINT `fk_gm_group` FOREIGN KEY (`group_id`) REFERENCES `snap_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_group_pool` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `group_id`   int unsigned NOT NULL,
  `image_id`   int unsigned NOT NULL COMMENT 'snap_images.id',
  `added_by`   int unsigned DEFAULT NULL COMMENT 'snap_community_users.id',
  `status`     enum('live','pending','removed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'live',
  `sort_order` int  NOT NULL DEFAULT 0,
  `caption`    text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `added_at`   datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_group_image` (`group_id`, `image_id`),
  KEY `idx_gp_group` (`group_id`, `status`, `sort_order`),
  CONSTRAINT `fk_gp_group` FOREIGN KEY (`group_id`) REFERENCES `snap_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_group_discussion` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `group_id`   int unsigned NOT NULL,
  `thread_id`  int unsigned DEFAULT NULL COMMENT 'NULL = a topic; else the topic id this reply belongs to',
  `user_id`    int unsigned DEFAULT NULL COMMENT 'snap_community_users.id (author)',
  `title`      varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'topics only',
  `body`       text         COLLATE utf8mb4_unicode_ci NOT NULL,
  `status`     enum('visible','hidden','deleted') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'visible',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `edited_at`  datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_gd_group_thread` (`group_id`, `thread_id`, `created_at`),
  CONSTRAINT `fk_gd_group` FOREIGN KEY (`group_id`) REFERENCES `snap_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── SKIN PRESETS ─────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_skin_presets` (
  `id`           int            NOT NULL AUTO_INCREMENT,
  `skin_slug`    varchar(80)    NOT NULL,
  `preset_name`  varchar(120)   NOT NULL,
  `preset_data`  json           NOT NULL,
  `created_at`   datetime       DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_skin` (`skin_slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── SMACKBACK FILE INTEGRITY ─────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_file_manifest` (
  `id`             int unsigned   NOT NULL AUTO_INCREMENT,
  `file_path`      varchar(500)   NOT NULL,
  `expected_hash`  char(64)       NOT NULL,
  `file_size`      int unsigned   NOT NULL,
  `expected_mtime` int unsigned   DEFAULT NULL,
  `eof_signature`  varchar(512)   DEFAULT NULL,
  `skin_id`        varchar(64)    DEFAULT NULL,
  `baseline_set`   datetime       NOT NULL,
  `last_verified`  datetime       DEFAULT NULL,
  `last_status`    enum('ok','tampered','truncated','corrupted','missing','pending') NOT NULL DEFAULT 'pending',
  `baseline_origin` enum('release','install','disk','rebless') NOT NULL DEFAULT 'release',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_path` (`file_path`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_smackback_log` (
  `id`             int unsigned   NOT NULL AUTO_INCREMENT,
  `detected_at`    datetime       NOT NULL,
  `resolved_at`    datetime       DEFAULT NULL,
  `affected_files` text           NOT NULL,
  `file_count`     smallint       NOT NULL DEFAULT '0',
  `resolution`     varchar(64)    DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS `snap_network_alert_receipts` (
  `delivery_key`    char(64)       NOT NULL,
  `level`           varchar(16)    NOT NULL,
  `central_since`   varchar(50)    NOT NULL DEFAULT '',
  `message`         varchar(500)   NOT NULL DEFAULT '',
  `request_ip`      varchar(45)    NOT NULL DEFAULT '',
  `received_at_utc` datetime(6)    NOT NULL,
  `applied_at_utc`  datetime(6)    DEFAULT NULL,
  PRIMARY KEY (`delivery_key`),
  KEY `idx_alert_receipt_ip_time` (`request_ip`, `received_at_utc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── SMACKPRESS CATEGORIES ───────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_cats` (
  `id`   int          NOT NULL AUTO_INCREMENT,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='SmackPress post categories (distinct from snap_categories / photo taxonomy)';


-- ─── BACKUP LOG ──────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `snap_backup_log` (
  `id`          int unsigned   NOT NULL AUTO_INCREMENT,
  `created_at`  datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status`      varchar(20)    COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ok',
  `size_bytes`  bigint unsigned DEFAULT NULL,
  `destination` varchar(100)   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `notes`       text           COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Audit trail for AI cost-responsibility acceptance. Enabling AI is a signing
-- event (password + TOTP step-up); each acceptance is recorded here with who/when.
CREATE TABLE IF NOT EXISTS `snap_ai_acceptance_audit` (
  `id`          int unsigned NOT NULL AUTO_INCREMENT,
  `user_id`     int unsigned DEFAULT NULL,
  `username`    varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `action`      varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'accepted',
  `ip_address`  varchar(45)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent`  varchar(512) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `accepted_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_accepted_at` (`accepted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Complete AI image-analysis bundles. The online CMS row is authoritative;
-- desktop catalog.sqlite mirrors it and uses revision/base_revision to expose
-- concurrent edits rather than silently choosing a winner.
CREATE TABLE IF NOT EXISTS `snap_ai_enrichment_cache` (
  `id`                bigint unsigned NOT NULL AUTO_INCREMENT,
  `cache_key`         char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `image_sha256`      char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `domain`            varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `model`             varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prompt_sha256`     char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prompt_version`    varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '1',
  `bundle_json`       longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `raw_response`      longtext COLLATE utf8mb4_unicode_ci,
  `accepted_json`     longtext COLLATE utf8mb4_unicode_ci,
  `revision`          int unsigned NOT NULL DEFAULT 1,
  `generated_at`      datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at`        datetime NOT NULL,
  `modified_at`       datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ai_enrichment_cache_key` (`cache_key`),
  KEY `idx_ai_enrichment_lookup` (`image_sha256`,`domain`,`model`,`prompt_sha256`,`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─── FEDIVERSE (ActivityPub federation, 0.7.341) ────────────────────────────

-- Remote actors following this blog. actor_url is the canonical remote id;
-- inbox/shared inbox are captured at Follow time and refreshed when re-fetched.
CREATE TABLE IF NOT EXISTS `snap_ap_followers` (
  `id`               int unsigned  NOT NULL AUTO_INCREMENT,
  `actor_url`        varchar(500)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_handle`     varchar(190)  COLLATE utf8mb4_unicode_ci DEFAULT NULL
                     COMMENT 'Display convenience: preferredUsername@host at Follow time',
  `inbox_url`        varchar(500)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `shared_inbox_url` varchar(500)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `followed_at`      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `is_active`        tinyint(1)    NOT NULL DEFAULT '1'
                     COMMENT '0 after Undo Follow — kept for history, excluded from delivery',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_actor` (`actor_url`(191)),
  KEY `idx_ap_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Accounts the BLOG ACTOR follows (0.7.356) — outbound Follow for reach:
-- following a photographer puts the blog in their notifications, which is
-- how follow-backs happen. Publisher-only: no content ingestion, no reader.
CREATE TABLE IF NOT EXISTS `snap_ap_following` (
  `id`           int unsigned  NOT NULL AUTO_INCREMENT,
  `actor_url`    varchar(500)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_handle` varchar(190)  COLLATE utf8mb4_unicode_ci DEFAULT NULL
                 COMMENT 'Display convenience: preferredUsername@host at Follow time',
  `inbox_url`    varchar(500)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `follow_id`    varchar(600)  COLLATE utf8mb4_unicode_ci NOT NULL
                 COMMENT 'Our Follow activity id — inbound Accept/Reject matches it; Undo wraps it.',
  `state`        enum('pending','accepted','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `followed_at`  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_following` (`actor_url`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Outbound activity delivery queue (Accepts, Creates). Processed by
-- cron-fediverse.php with exponential backoff; rows are deleted on success
-- and parked as status=failed after max attempts.
CREATE TABLE IF NOT EXISTS `snap_ap_deliveries` (
  `id`            int unsigned  NOT NULL AUTO_INCREMENT,
  `inbox_url`     varchar(500)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `activity_json` mediumtext    COLLATE utf8mb4_unicode_ci NOT NULL,
  `dedupe_key`    varchar(191)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `actor_role`    varchar(32)   COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'primary',
  `priority`      tinyint unsigned NOT NULL DEFAULT '10',
  `attempts`      int unsigned  NOT NULL DEFAULT '0',
  `next_try_at`   datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status`        enum('queued','failed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued',
  `last_error`    varchar(500)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at`    datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_delivery_dedupe` (`dedupe_key`),
  KEY `idx_ap_due` (`status`, `next_try_at`, `priority`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The duplicate-delivery tripwire's record of what has already gone out
-- (2026-11-20). A successful queue row is DELETED, so the queue cannot answer
-- "have we sent this before"; SS-1481 finding 10 found the relay re-delivering
-- the same posts every ten minutes and nothing anywhere counted it.
--
-- It is a DETECTOR, never a filter: no row here stops a send. Rows older than
-- seven days are pruned, so this is a short window, not an archive.
--
-- Declared here because a new table belongs in the canonical schema. It is
-- also created at runtime, which is NOT the same thing: on a host where the
-- CREATE cannot run the detector silently switches itself off, and that is
-- what Codex's review finding 6 is about.
-- Keyed on the ACTIVITY, not the object. Codex's review finding 5: keying on
-- (object, inbox) counted a Create and its later Update, and the relay Announce
-- and the deliberate refresh Announce, as duplicates -- so a non-zero counter
-- meant nothing. Those carry distinct activity ids (`#announce-` versus
-- `#announce-update-`), while the SS-1481 #10 repeat re-sent the identical
-- deterministic id, which is exactly the case this must still catch.
CREATE TABLE IF NOT EXISTS `snap_ap_delivered` (
  `activity_key` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `inbox_url`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `object_id`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `delivered_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_ap_delivered` (`activity_key`(170), `inbox_url`(170)),
  KEY `idx_ap_delivered_at` (`delivered_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_ap_replays` (
  `fingerprint` char(64) COLLATE ascii_bin NOT NULL,
  `seen_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`fingerprint`),
  KEY `idx_ap_replay_expiry` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin;

CREATE TABLE IF NOT EXISTS `snap_ap_blocks` (
  `kind` enum('actor','domain') COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_ap_block` (`kind`,`value`(190))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Federated likes (0.7.344). Kept separate from snap_likes because a remote
-- actor has no snap_users.user_id (snap_likes' UNIQUE(post_id,user_id) can't
-- hold it). The blog shows a COMBINED tally: native snap_likes + these.
CREATE TABLE IF NOT EXISTS `snap_ap_likes` (
  `id`          int unsigned NOT NULL AUTO_INCREMENT,
  `target_type` enum('image','post') COLLATE utf8mb4_unicode_ci NOT NULL,
  `target_id`   int unsigned NOT NULL,
  `actor_url`   varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_like` (`target_type`, `target_id`, `actor_url`(180)),
  KEY `idx_ap_like_target` (`target_type`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── FEDIVERSE reader / engagement (0.7.365) ────────────────────────────────
-- The fediverse client is a first-class feature, not a push-only broadcaster:
-- a blog that only publishes is a spambot. These tables back the READER and the
-- two-way engagement loop (see, be seen, reply back). GRAMOFSMACK-first; the
-- tables are mode-agnostic (harmless when the client is gated off).

-- Cache of remote actor docs so timelines/notifications render without
-- re-fetching every actor on every page load.
CREATE TABLE IF NOT EXISTS `snap_ap_actors` (
  `id`               int unsigned NOT NULL AUTO_INCREMENT,
  `actor_url`        varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `handle`           varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `name`             varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `avatar_url`       varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `inbox_url`        varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shared_inbox_url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `summary`          text         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `profile_url`      varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `moved_to`         varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `also_known_as_json` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fetched_at`       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_actor_cache` (`actor_url`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Inbound engagement aimed at the blog: the loop-closer. Populated by the
-- inbox handler on Follow / Like / reply Create / Mention / Announce.
CREATE TABLE IF NOT EXISTS `snap_ap_notifications` (
  `id`           int unsigned NOT NULL AUTO_INCREMENT,
  `ntype`        enum('follow','like','reply','mention','boost','dm') COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_url`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_handle` varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `object_id`    varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL
                 COMMENT 'reply Note id / liked / boosted object',
  `target_url`   varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL
                 COMMENT 'our post they engaged, when applicable',
  `content`      text         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_read`      tinyint(1)   NOT NULL DEFAULT '0',
  `created_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_notif` (`ntype`, `actor_url`(150), `object_id`(150)),
  KEY `idx_ap_notif_read` (`is_read`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Direct Messages (0.7.394): the blog's single-actor DM inbox — one thread per
-- remote actor. note_id dedups inbound + drives unsend/Delete. is_request flags
-- a DM from an account the blog does not follow (message-requests bucket).
CREATE TABLE IF NOT EXISTS `snap_ap_dms` (
  `id`               bigint unsigned NOT NULL AUTO_INCREMENT,
  `remote_actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `remote_handle`    varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `direction`        enum('in','out') COLLATE utf8mb4_unicode_ci NOT NULL,
  `note_id`          varchar(600) COLLATE utf8mb4_unicode_ci NOT NULL,
  `in_reply_to`      varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `context_uri`      varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `conversation_uri` varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `thread_key`       varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_group`         tinyint(1) NOT NULL DEFAULT 0,
  `recipients_json`  mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `body`             text         COLLATE utf8mb4_unicode_ci,
  `summary`          text         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sensitive`        tinyint(1)   NOT NULL DEFAULT 0,
  `media_url`        varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_request`       tinyint(1)   NOT NULL DEFAULT 0,
  `is_read`          tinyint(1)   NOT NULL DEFAULT 0,
  `is_deleted`       tinyint(1)   NOT NULL DEFAULT 0,
  `created_at`       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_dm_note` (`note_id`(191)),
  KEY `idx_dm_thread` (`remote_actor_url`(191), `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ingested inbound posts — the Home reader (Creates + Announces from accounts
-- the blog follows), and later cached Local/Global entries. De-duped on the
-- remote Note id.
CREATE TABLE IF NOT EXISTS `snap_ap_timeline` (
  `id`           int unsigned NOT NULL AUTO_INCREMENT,
  `object_id`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_url`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_handle` varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `content`      mediumtext   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `summary`      text         COLLATE utf8mb4_unicode_ci DEFAULT NULL
                 COMMENT 'ActivityStreams content warning / spoiler text',
  `visibility`   varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'public',
  `audience_json` mediumtext  COLLATE utf8mb4_unicode_ci DEFAULT NULL
                 COMMENT 'Bounded normalized to/cc/bto/bcc/audience URI list',
  `media_json`   mediumtext   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                 COMMENT 'JSON array of image URLs',
  `media_video_json` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL
                 COMMENT 'Inbound federated video: JSON array of {url,type} (consume-not-produce, 0.7.523)',
  `attachments_json` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL
                 COMMENT 'Canonical attachment metadata including alt text, dimensions, blurhash and focal point',
  `tags_json`    mediumtext   COLLATE utf8mb4_unicode_ci DEFAULT NULL
                 COMMENT 'JSON array of normalized ActivityPub Hashtag names',
  `url`          varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `in_reply_to`  varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sensitive`    tinyint(1)   NOT NULL DEFAULT '0',
  `is_boost`     tinyint(1)   NOT NULL DEFAULT '0',
  `boosted_by`   varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `source`       enum('home','local','global') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'home',
  `published`    datetime     DEFAULT NULL,
  `fetched_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_tl` (`object_id`(191)),
  KEY `idx_ap_tl_src` (`source`, `published`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One cached object may belong to more than one reader feed. This normalized
-- membership is authoritative for 0.7.545D+; source remains compatibility data.
-- Who is boosting a timeline object (2026-11-21). snap_ap_timeline is UNIQUE
-- on object_id and keeps only the FIRST booster in `boosted_by`, which
-- duplicate ingest never updates -- so the row cannot answer "is anyone still
-- boosting this", and an Undo could not tell the last withdrawal from one of
-- several. That is SS-1481 finding 2, and its first repair inferred the answer
-- from snap_ap_notifications, which only holds boosts of THIS site's own
-- posts; the ordinary case of a remote post boosted by followed accounts has
-- no notification at all.
--
-- One row per (object, booster), written by sv_ingest_timeline() on every
-- boost ingest and removed on Undo.
CREATE TABLE IF NOT EXISTS `snap_ap_timeline_boosts` (
  `object_id`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_url`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seen_at`    datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_ap_tl_boost` (`object_id`(170), `actor_url`(170)),
  KEY `idx_ap_tl_boost_obj` (`object_id`(170))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_ap_timeline_membership` (
  `timeline_id`          int unsigned NOT NULL,
  `feed`                 enum('home','local','global') COLLATE utf8mb4_unicode_ci NOT NULL,
  `discovered_via_actor` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `first_seen_at`        datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`timeline_id`, `feed`),
  KEY `idx_ap_membership_feed` (`feed`, `first_seen_at`),
  CONSTRAINT `fk_ap_membership_timeline` FOREIGN KEY (`timeline_id`)
    REFERENCES `snap_ap_timeline` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SMACKCAST HUB membership and moderation. Soft leave preserves audit identity.
CREATE TABLE IF NOT EXISTS `snap_relay_subscribers` (
  `id`               bigint unsigned NOT NULL AUTO_INCREMENT,
  `actor_url`        varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `domain`           varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `inbox_url`        varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `shared_inbox_url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `follow_id`        varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `state`            enum('pending','active','blocked','left') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `subscribed_at`    datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`     datetime DEFAULT NULL,
  `last_outbox_check_at` datetime DEFAULT NULL,
  `alias_handle`     varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_relay_sub_actor` (`actor_url`(191)),
  UNIQUE KEY `uq_relay_sub_alias` (`alias_handle`),
  KEY `idx_relay_sub_state` (`state`),
  KEY `idx_relay_sub_domain` (`domain`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_relay_allowlist` (
  `domain` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `added_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`domain`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_relay_blocklist` (
  `domain` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `blocked_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`domain`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_relay_intake` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `activity_id` varchar(600) COLLATE utf8mb4_unicode_ci NOT NULL,
  `object_id` varchar(600) COLLATE utf8mb4_unicode_ci NOT NULL,
  `origin_actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `accepted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_relay_activity` (`activity_id`(191)),
  UNIQUE KEY `uq_relay_object` (`object_id`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Receiver-side object fetch is separate from hub outbound delivery retry.
CREATE TABLE IF NOT EXISTS `snap_relay_ingest_jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `relay_actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `object_id` varchar(600) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempts` int unsigned NOT NULL DEFAULT 0,
  `status` enum('queued','shelved') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued',
  `next_try_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_error` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_relay_ingest` (`relay_actor_url`(150), `object_id`(191)),
  KEY `idx_relay_ingest_due` (`status`, `next_try_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Durable outbound replies to REMOTE objects: gives each reply a permalinked,
-- dereferenceable Note (/ap/note/r/<token>) so it threads and the other person
-- can reply back — retiring the fire-and-forget tokenised id.
CREATE TABLE IF NOT EXISTS `snap_ap_outbound_replies` (
  `id`           int unsigned NOT NULL AUTO_INCREMENT,
  `token`        varchar(40)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `in_reply_to`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `to_actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `to_handle`    varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `content`      text         COLLATE utf8mb4_unicode_ci NOT NULL,
  `published`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_reply_token` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What the blog has liked remotely — gives Like real state + Undo.
CREATE TABLE IF NOT EXISTS `snap_ap_outbound_likes` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `object_id`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `like_id`    varchar(600) COLLATE utf8mb4_unicode_ci NOT NULL
               COMMENT 'our Like activity id — the Undo wraps it',
  `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_out_like` (`object_id`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Piggyback search accounts — a read-only OAuth token on a trusted instance so
-- the blog can proxy that instance's authenticated /api/v2/search. token_enc =
-- AES-256-CBC keyed off download_salt; never sent to the browser.
CREATE TABLE IF NOT EXISTS `snap_ap_search_accounts` (
  `id`            int unsigned NOT NULL AUTO_INCREMENT,
  `instance_host` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL,
  `username`      varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `token_enc`     text         COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active`     tinyint(1)   NOT NULL DEFAULT '1',
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at`  datetime     DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_search_host` (`instance_host`),
  KEY `idx_search_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_ap_inbox_log` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `received_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `verb`        varchar(40)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `actor_url`   varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `object_ref`  varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `outcome`     varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_inbox_log_time` (`received_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FEDISTRUCTURE photo-challenge profile. Inert unless enabled.
CREATE TABLE IF NOT EXISTS `pc_participants` (
  `actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `handle` varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `joined_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `horsconcours` tinyint(1) NOT NULL DEFAULT '0',
  `follow_owned` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 only when PhotoFriday created the reciprocal follow',
  `state` enum('active','left','blocked') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  PRIMARY KEY (`actor_url`(191)),
  KEY `idx_pc_participant_state` (`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pc_hall_of_fame` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `week_key` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `place` tinyint unsigned NOT NULL,
  `actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `object_id` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `handle` varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `post_url` varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `caption` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `captured_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pc_hof_place` (`week_key`,`place`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pc_admissions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `week_key` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `object_id` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `admission_number` tinyint unsigned NOT NULL,
  `status` enum('active','withdrawn','deleted','moderated') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `horsconcours` tinyint(1) NOT NULL DEFAULT 0,
  `boost_state` enum('pending','sent','undone','failed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `boost_activity_id` varchar(600) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `admitted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_checked_at` datetime DEFAULT NULL,
  `check_failures` tinyint unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pc_admission_object` (`object_id`(191)),
  UNIQUE KEY `uq_pc_admission_slot` (`week_key`,`actor_url`(170),`admission_number`),
  UNIQUE KEY `uq_pc_boost_activity` (`boost_activity_id`(191)),
  KEY `idx_pc_admission_board` (`week_key`,`status`,`admitted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pc_rounds` (
  `week_key` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `window_start` datetime NOT NULL,
  `window_end` datetime NOT NULL,
  `finalized_at` datetime DEFAULT NULL,
  PRIMARY KEY (`week_key`),
  KEY `idx_pc_round_finalize` (`finalized_at`,`window_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pc_window_notices` (
  `actor_url` varchar(500) NOT NULL,
  `week_key` varchar(12) NOT NULL,
  `object_id` varchar(500) NOT NULL,
  `state` enum('pending','sent','failed') NOT NULL DEFAULT 'pending',
  `attempted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_error` varchar(500) NOT NULL DEFAULT '',
  UNIQUE KEY `uq_pc_window_notice` (`actor_url`(170),`week_key`),
  KEY `idx_pc_window_notice_state` (`state`,`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pc_entry_failures` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `object_id` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `post_url` varchar(600) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `actor_handle` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `published` datetime DEFAULT NULL,
  `reason` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `state` enum('open','recovered','notified') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `last_error` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `first_seen_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `notified_at` datetime DEFAULT NULL,
  `run_token` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pc_failure_object` (`object_id`(191)),
  KEY `idx_pc_failure_state` (`state`,`last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pc_blocklist` (
  `kind` enum('actor','domain') COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `blocked_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_pc_block` (`kind`,`value`(190))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pc_engagement` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `object_id` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `kind` enum('like','boost') COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pc_engagement` (`object_id`(150),`actor_url`(150),`kind`),
  KEY `idx_pc_engagement_object` (`object_id`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pc_outbound_boosts` (
  `object_id` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `state` enum('pending','sent') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `boosted_at` datetime DEFAULT NULL,
  `last_error` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  PRIMARY KEY (`object_id`(191)),
  KEY `idx_pc_boost_state` (`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Scheduled prompts (SCHEDULE A PROMPT): one row per Photo-Friday. The card post
-- is queued as a hidden draft; pc_activate_due_prompts publishes it and switches
-- the live qualifying hashtag when drop_at arrives. week_key ties to pc_rounds.
CREATE TABLE IF NOT EXISTS `pc_prompts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `week_key` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `friday` date NOT NULL,
  `submit_start` datetime NOT NULL,
  `submit_end` datetime NOT NULL,
  `prompt` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `caption` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `alt` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `tag` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tag_display` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `drop_at` datetime NOT NULL,
  `post_id` bigint unsigned DEFAULT NULL,
  `image_id` bigint unsigned DEFAULT NULL,
  `status` enum('queued','live','done','canceled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued',
  `dropped_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pc_prompt_week` (`week_key`),
  KEY `idx_pc_prompt_due` (`status`,`drop_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_game_on_scores` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `initials` char(3) COLLATE utf8mb4_unicode_ci NOT NULL,
  `best_ms` int unsigned NOT NULL,
  `solved_count` int unsigned NOT NULL DEFAULT 1,
  `score_date` date NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_go_fastest` (`best_ms`,`solved_count`),
  KEY `idx_go_most` (`solved_count`,`best_ms`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_game_scores` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `game_key` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `initials` char(3) COLLATE utf8mb4_unicode_ci NOT NULL,
  `metric_key` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `score_value` bigint unsigned NOT NULL,
  `score_meta` text COLLATE utf8mb4_unicode_ci NULL,
  `session_key` char(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `score_date` date NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_game_metric_period` (`game_key`,`metric_key`,`score_date`,`score_value`),
  KEY `idx_game_session` (`game_key`,`session_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SECAUDIT 061 finding C. Binds the two authorization events an enrollment
-- depends on -- the administrator's step-up and the handshake that consumed
-- its grant -- so after-the-fact review can tell a legitimate UI enrollment
-- from one constructed with database access. SECRET-FREE BY CONSTRUCTION:
-- there is no column for a grant, a token or an API key. grant_digest
-- identifies an attempt without being usable to perform one.
CREATE TABLE IF NOT EXISTS `snap_enrollment_audit` (
  `id`            int unsigned NOT NULL AUTO_INCREMENT,
  `event`         varchar(40)  COLLATE utf8mb4_unicode_ci NOT NULL
                  COMMENT 'issued | consumed | rejected | revoked',
  `reason`        varchar(40)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''
                  COMMENT 'machine-readable rejection reason; empty on success',
  `grant_digest`  varchar(80)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''
                  COMMENT 'sha256 of the grant. NOT the grant: identifies, cannot enroll.',
  `nonce`         varchar(32)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `spoke_origin`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `hub_origin`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `admin_id`      int unsigned NOT NULL DEFAULT 0,
  `stepup_at`     datetime     DEFAULT NULL,
  `remote_addr`   varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_enroll_digest` (`grant_digest`),
  KEY `idx_enroll_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1015D THE OTHER SIDE (core/alternates.php). Alternate text shown only to a
-- visitor who has crossed over on a crossover skin. Read ONLY by crossover.php
-- and the admin; never by a feed, Open Graph, federation, sitemap or search.
-- entity_key is a string because menu items are keyed by string ids.
CREATE TABLE IF NOT EXISTS `snap_alternates` (
  `id`          int unsigned NOT NULL AUTO_INCREMENT,
  `entity_type` varchar(16)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `entity_key`  varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `field`       varchar(32)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `alt_text`    mediumtext   COLLATE utf8mb4_unicode_ci NOT NULL,
  `source`      varchar(8)   COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'owner',
  `updated_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_alternate` (`entity_type`, `entity_key`, `field`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Long-form interactions use snap_posts IDs, independently of photograph IDs.
CREATE TABLE IF NOT EXISTS `snap_post_comments` (
  `id`           int unsigned NOT NULL AUTO_INCREMENT,
  `post_id`      int          NOT NULL,
  `user_id`      int unsigned NULL DEFAULT NULL,
  `guest_name`   varchar(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `guest_email`  varchar(200) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `guest_url`    varchar(500) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `comment_text` text         COLLATE utf8mb4_unicode_ci NOT NULL,
  `status`       enum('visible','hidden','deleted') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'visible',
  `ip`           varchar(45)  COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `fp_hash`      varchar(64)  COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL COMMENT 'SHA-256 browser fingerprint',
  `tfidf_vector` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `edited_at`    datetime     DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_post_status` (`post_id`, `status`),
  KEY `idx_fp_hash` (`fp_hash`),
  CONSTRAINT `fk_post_comments_post` FOREIGN KEY (`post_id`) REFERENCES `snap_posts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_post_likes` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `post_id`    int          NOT NULL,
  `user_id`    int unsigned DEFAULT NULL,
  `guest_hash` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_post_user` (`post_id`, `user_id`),
  UNIQUE KEY `uq_post_guest` (`post_id`, `guest_hash`),
  KEY `idx_user_id` (`user_id`),
  CONSTRAINT `fk_post_likes_post` FOREIGN KEY (`post_id`) REFERENCES `snap_posts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- General-feature tables also initialized by their runtime entry points.
CREATE TABLE IF NOT EXISTS `snap_ap_backfill_jobs` (
  `id`         int unsigned NOT NULL AUTO_INCREMENT,
  `actor_url`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `inbox_url`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_backfill_actor` (`actor_url`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_ap_boosts` (
  `id`          int unsigned NOT NULL AUTO_INCREMENT,
  `target_type` enum('image','post') COLLATE utf8mb4_unicode_ci NOT NULL,
  `target_id`   int unsigned NOT NULL,
  `actor_url`   varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ap_boost` (`target_type`, `target_id`, `actor_url`(180)),
  KEY `idx_ap_boost_target` (`target_type`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_curator_directory` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `source` varchar(80) NOT NULL DEFAULT 'fediverse.info:photography',
  `source_id` varchar(100) DEFAULT NULL,
  `acct` varchar(255) NOT NULL,
  `actor_url` varchar(500) DEFAULT NULL,
  `follow_row_id` int unsigned DEFAULT NULL,
  `state` varchar(32) NOT NULL DEFAULT 'discovered',
  `seen_generation` char(36) DEFAULT NULL,
  `first_seen_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `missing_since` datetime DEFAULT NULL,
  `last_checked_at` datetime DEFAULT NULL,
  `last_outbox_check_at` datetime DEFAULT NULL,
  `next_check_at` datetime DEFAULT NULL,
  `failure_count` int unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_curator_source_acct (source, acct),
  KEY idx_curator_work (state, next_check_at),
  KEY idx_curator_generation (source, seen_generation)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `snap_feed_items` (
  `id`         INT AUTO_INCREMENT PRIMARY KEY,
  `site_url`   VARCHAR(255) NOT NULL,
  `host`       VARCHAR(255) NOT NULL DEFAULT '',
  `blog_name`  VARCHAR(160) NOT NULL DEFAULT '',
  `post_url`   VARCHAR(600) NOT NULL,
  `image_url`  VARCHAR(600) NOT NULL,
  `title`      VARCHAR(300) NOT NULL DEFAULT '',
  `pub_date`   DATETIME NULL,
  `fetched_at` DATETIME NULL,
  UNIQUE KEY post_uk (post_url),
  KEY site_idx (site_url),
  KEY pub_idx (pub_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `snap_pocket_album_items` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `source_url`  VARCHAR(255) NOT NULL,
  `album_id`    INT UNSIGNED NOT NULL,
  `remote_id`   INT UNSIGNED NOT NULL,
  `album_name`  VARCHAR(190) NOT NULL DEFAULT '',
  `page_url`    VARCHAR(600) NOT NULL DEFAULT '',
  `image_url`   VARCHAR(600) NOT NULL DEFAULT '',
  `thumb_url`   VARCHAR(600) NOT NULL DEFAULT '',
  `title`       VARCHAR(300) NOT NULL DEFAULT '',
  `alt_text`    VARCHAR(500) NOT NULL DEFAULT '',
  `img_width`   INT UNSIGNED NOT NULL DEFAULT 0,
  `img_height`  INT UNSIGNED NOT NULL DEFAULT 0,
  `taken_on`    VARCHAR(40) NOT NULL DEFAULT '',
  `posted_on`   VARCHAR(40) NOT NULL DEFAULT '',
  `sort_rank`   INT UNSIGNED NOT NULL DEFAULT 0,
  `fetched_at`  DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_item (source_url, album_id, remote_id),
  KEY idx_album (source_url, album_id, sort_rank),
  KEY idx_album_posted (source_url, album_id, posted_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- SS-1974: what each photograph was before a larger original replaced it, so a
-- wrong match can be undone. The old files stay on the site.
CREATE TABLE IF NOT EXISTS `snap_photo_replacements` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `image_id`   INT UNSIGNED NOT NULL,
  `old_values` TEXT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `undone_at`  DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_image` (`image_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== SNAPSMACK EOF =====
