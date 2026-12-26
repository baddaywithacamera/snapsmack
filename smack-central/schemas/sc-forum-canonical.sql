-- SMACK CENTRAL FORUM — Canonical Schema
-- Database: squir871_smackforum (isolated from smackcent and enemy)
--
-- This file is the source of truth Schema Check (sc-schema.php) diffs the
-- live forum DB against, and it can apply missing tables and columns. Safe
-- to re-run: every statement uses IF NOT EXISTS guards.
--
-- SS-2182: every table here is copied verbatim from the forum server's own
-- schema, projects/forum-server/forum-schema.sql, which creates the forum
-- database. This file had fallen behind it: it lacked ss_forum_attachments,
-- which sc-forum.php reads to show a thread, and newer columns of the other
-- tables, so a forum database built from it could not open a thread in
-- SMACK CENTRAL's forum page. tests/smack-central-forum-canonical-schema-real-install-
-- regression.php keeps the two in step for every table SMACK CENTRAL reads.
--
-- Tables (in dependency order):
--   ss_forum_installs    — registered SnapSmack installs (forum API auth)
--   ss_forum_categories  — board definitions (slugs, names, counters)
--   ss_forum_threads     — threads posted by installs or the hub (PGSB)
--   ss_forum_replies     — replies within threads
--   ss_forum_attachments — images attached to threads and replies

CREATE TABLE IF NOT EXISTS ss_forum_installs (
    id              INT            NOT NULL AUTO_INCREMENT,
    api_key         VARCHAR(64)    NOT NULL,
    domain          VARCHAR(255)   NOT NULL,
    display_name    VARCHAR(100)   NOT NULL DEFAULT '',
    -- The blog's own avatar, so a post carries the face the blog already uses.
    -- Held as a URL on the blog itself, never a copy: the forum stores no
    -- images. Writing it is restricted to an https address on the install's
    -- own domain -- every reader's browser fetches this, so an install that
    -- could point it anywhere could log the IP of everyone reading the forum.
    avatar_url      VARCHAR(500)   NOT NULL DEFAULT '',
    ss_version      VARCHAR(20)    NOT NULL DEFAULT '',
    registered_at   TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at    TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    is_banned       TINYINT(1)     NOT NULL DEFAULT 0,
    is_moderator    TINYINT(1)     NOT NULL DEFAULT 0,
    role            TINYINT        NOT NULL DEFAULT 0,   -- 0 user, 1 power, 2 mod, 3 admin (God = FORUM_MOD_KEY, out-of-band)
    PRIMARY KEY (id),
    UNIQUE KEY uq_api_key (api_key),
    UNIQUE KEY uq_domain  (domain)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ss_forum_categories (
    id              INT            NOT NULL AUTO_INCREMENT,
    slug            VARCHAR(50)    NOT NULL,
    name            VARCHAR(100)   NOT NULL,
    description     TEXT,
    sort_order      INT            NOT NULL DEFAULT 0,
    is_active       TINYINT(1)     NOT NULL DEFAULT 1,
    thread_count    INT            NOT NULL DEFAULT 0,
    reply_count     INT            NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ss_forum_threads (
    id                      INT            NOT NULL AUTO_INCREMENT,
    category_id             INT            NOT NULL,
    install_id              INT            NOT NULL,
    display_name            VARCHAR(100)   NOT NULL DEFAULT '',
    title                   VARCHAR(200)   NOT NULL,
    body                    TEXT           NOT NULL,
    excerpt                 VARCHAR(400)   NOT NULL DEFAULT '',
    is_pinned               TINYINT(1)     NOT NULL DEFAULT 0,
    is_locked               TINYINT(1)     NOT NULL DEFAULT 0,
    is_deleted              TINYINT(1)     NOT NULL DEFAULT 0,
    is_solved               TINYINT(1)     NOT NULL DEFAULT 0,
    solved_reply_id         INT                     DEFAULT NULL,
    view_count              INT            NOT NULL DEFAULT 0,
    reply_count             INT            NOT NULL DEFAULT 0,
    reaction_count          INT            NOT NULL DEFAULT 0,
    last_reply_at           TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_reply_display_name VARCHAR(100)   NOT NULL DEFAULT '',
    last_reply_domain       VARCHAR(255)   NOT NULL DEFAULT '',
    tag_cache               VARCHAR(500)   NOT NULL DEFAULT '',
    flag                    ENUM('none','chat','support','question','brag') NOT NULL DEFAULT 'none',
    created_at              TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_edited               TINYINT(1)     NOT NULL DEFAULT 0,
    edited_at               TIMESTAMP               DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_category_last_reply (category_id, last_reply_at),
    KEY idx_install             (install_id),
    KEY idx_flag                (flag),
    FULLTEXT KEY ft_thread_search (title, body),
    CONSTRAINT fk_thread_category FOREIGN KEY (category_id) REFERENCES ss_forum_categories (id),
    CONSTRAINT fk_thread_install  FOREIGN KEY (install_id)  REFERENCES ss_forum_installs  (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ss_forum_replies (
    id              INT            NOT NULL AUTO_INCREMENT,
    thread_id       INT            NOT NULL,
    install_id      INT            NOT NULL,
    display_name    VARCHAR(100)   NOT NULL DEFAULT '',
    body            TEXT           NOT NULL,
    is_deleted      TINYINT(1)     NOT NULL DEFAULT 0,
    is_edited       TINYINT(1)     NOT NULL DEFAULT 0,
    edited_at       TIMESTAMP               DEFAULT NULL,
    reaction_count  INT            NOT NULL DEFAULT 0,
    created_at      TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_thread  (thread_id),
    KEY idx_install (install_id),
    FULLTEXT KEY ft_reply_search (body),
    CONSTRAINT fk_reply_thread  FOREIGN KEY (thread_id)  REFERENCES ss_forum_threads  (id),
    CONSTRAINT fk_reply_install FOREIGN KEY (install_id) REFERENCES ss_forum_installs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ss_forum_attachments (
    id              INT            NOT NULL AUTO_INCREMENT,
    target_type     ENUM('thread','reply') NOT NULL,
    target_id       INT            NOT NULL,
    install_id      INT            NOT NULL,
    stored_name     VARCHAR(96)    NOT NULL,
    orig_name       VARCHAR(255)   NOT NULL DEFAULT '',
    mime            VARCHAR(40)    NOT NULL,
    byte_size       INT            NOT NULL DEFAULT 0,
    width           INT            NOT NULL DEFAULT 0,
    height          INT            NOT NULL DEFAULT 0,
    is_deleted      TINYINT(1)     NOT NULL DEFAULT 0,
    created_at      TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stored (stored_name),
    KEY idx_target (target_type, target_id),
    KEY idx_install (install_id),
    CONSTRAINT fk_attach_install FOREIGN KEY (install_id) REFERENCES ss_forum_installs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
