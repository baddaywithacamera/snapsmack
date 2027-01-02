<?php
/**
 * SNAPSMACK — FEDIVERSE library (ActivityPub, v0.2 FOLLOW + DELIVER)
 *
 * Library for the FEDIVERSE federation endpoints (fediverse.php router)
 * and the delivery cron (cron-fediverse.php).
 * Spec: _spec/fediverse-activitypub-spec-v0_1.md (v0.2 section).
 *
 * v0.2 scope on top of the v0.1 discovery skeleton:
 *   - HTTP Signature verification (draft-cavage, what Mastodon speaks) on
 *     inbound inbox POSTs, incl. Digest + Date-window checks and an
 *     SSRF-guarded remote-actor fetch.
 *   - Follow → store follower (snap_ap_followers) → queue signed Accept.
 *     Undo Follow / actor Delete → deactivate follower.
 *   - Note builder: one published snap_image = one Note (mirrors rss.php:
 *     permalink = site_url + img_slug), attachments, hashtags from
 *     snap_image_tags. Dereferenceable Note JSON served at ?ap=note&id=N.
 *   - Outbound delivery queue (snap_ap_deliveries) with signed POSTs and
 *     exponential backoff, processed by cron-fediverse.php.
 *   - Publish sweep (PULL model — no posting-flow edits anywhere): the cron
 *     federates images published since the last-federated marker. First run
 *     initialises the marker to NOW so an existing library (e.g. 10k Flickr
 *     imports) is NEVER blasted to followers.
 *
 * EVERYTHING is gated on the fediverse_enabled setting (absent = OFF).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

// ─── Identity / config ──────────────────────────────────────────────────────

/** Is federation switched on for this install? Absent setting = OFF. */
if (is_file(__DIR__ . '/photochallenge.php')) require_once __DIR__ . '/photochallenge.php';  // FEDISTRUCTURE photo-challenge profile — inert unless enabled
if (is_file(__DIR__ . '/smackcast-relay.php')) require_once __DIR__ . '/smackcast-relay.php'; // FEDISTRUCTURE 4.0 hub policy — inert unless explicitly enabled
if (is_file(__DIR__ . '/curator-directory.php')) require_once __DIR__ . '/curator-directory.php'; // consent-directory curator — identity gated
require_once __DIR__ . '/site-list.php';       // SS-2263: one spelling for an account address
require_once __DIR__ . '/public-address.php';  // SS-2205: the one public-address check
require_once __DIR__ . '/client-ip.php';  // mandatory security boundary — SECAUDIT 035
require_once __DIR__ . '/alt-text.php';   // raw ALT resolver for JSON-LD attachments
require_once __DIR__ . '/fediverse-derivative-metadata.php';
require_once __DIR__ . '/shortcode-vocabulary.php';

function sv_enabled(array $settings): bool {
    // SMACKTHEMUP is a non-federated mode by design (spec §5.3). Federation-off
    // is a mode-level server rule, not a flippable setting — so this central gate
    // reports OFF for smackthemup regardless of fediverse_enabled. Every path that
    // checks sv_enabled() (the publish sweep, seed, delivery queue, and the public
    // actor/webfinger/outbox/inbox router) is therefore suppressed in one place,
    // so a reused publish pipeline can never federate a smackthemup post.
    if (($settings['site_mode'] ?? '') === 'smackthemup') {
        return false;
    }
    return ($settings['fediverse_enabled'] ?? '0') === '1';
}

/**
 * Canonical public base URL with trailing slash. Prefers the site_url
 * setting (what rss.php uses for permalinks) so federation ids stay stable
 * even if the request arrives on an alternate host; falls back to BASE_URL.
 */
function sv_base(array $settings): string {
    $u = trim($settings['site_url'] ?? '');
    if ($u === '') $u = BASE_URL;
    return rtrim($u, '/') . '/';
}

/** The domain this install answers WebFinger for. */
function sv_domain(array $settings): string {
    return parse_url(sv_base($settings), PHP_URL_HOST) ?: '';
}

/**
 * The part of a URL after one site's own address, or null when the URL is not
 * under that address. Independent sites can share a domain, one per folder, so
 * the folder is part of the address. "" means the address itself.
 */
function sv_site_relative(string $url, string $site_url): ?string {
    $u = parse_url($url) ?: [];
    $s = parse_url($site_url) ?: [];
    $host = strtolower((string)($u['host'] ?? ''));
    if ($host === '' || $host !== strtolower((string)($s['host'] ?? ''))) return null;
    // Another port is another site. A missing port means the usual one.
    $port = static fn(array $p): int => (int)($p['port'] ?? (strtolower((string)($p['scheme'] ?? '')) === 'http' ? 80 : 443));
    $usual = static fn(array $p): bool => in_array($port($p), [80, 443], true);
    if ($port($u) !== $port($s) && !($usual($u) && $usual($s))) return null;
    $base = rtrim((string)($s['path'] ?? ''), '/') . '/';
    $path = (string)($u['path'] ?? '');
    if ($path . '/' === $base) return '';
    return strncmp($path, $base, strlen($base)) === 0 ? substr($path, strlen($base)) : null;
}

/**
 * 718D: an object URL names one of OUR objects only when it is on OUR host.
 * Every SnapSmack site publishes the same id shapes (/ap/note/i/388), so a
 * pattern match alone says "image 388" on every site in the fleet. Inbound
 * likes, boosts, replies and deletes must pass this before resolving.
 */
function sv_url_is_ours(string $url, array $settings): bool {
    $rest = sv_site_relative($url, sv_base($settings));
    if ($rest === null) return false;
    // A site at the top of a domain can have neighbours in folders below it:
    // /blog/ap/note/i/388 is the neighbour's photograph, not ours. Our own
    // addresses are never that deep, apart from the ones under ap/.
    $rest = rtrim($rest, '/');
    return !str_contains($rest, '/') || str_starts_with($rest, 'ap/');
}

/**
 * The actor's preferredUsername. The explicit fediverse_handle setting is the
 * source of truth: enabling federation now REQUIRES one (see the enable handler
 * in fediverse-admin-shared.php), so every blog federated from 0.7.588 on has a
 * handle the owner deliberately chose.
 *
 * The site_name derivation below is a LEGACY SAFETY NET only — it keeps blogs
 * that federated before handles were mandatory answering WebFinger (which has no
 * DB handle to freeze the value itself) until the owner next opens the Fediverse
 * admin, which locks the live handle in as explicit. It must never be reached by
 * a newly-federated blog, and the admin freezes it out for legacy ones. Do not
 * lean on it as the normal path.
 */
function sv_handle(array $settings): string {
    $h = trim($settings['fediverse_handle'] ?? '');
    if ($h !== '') return $h;
    // Stranded pre-rename handle: on a blog where the smackverse_*->fediverse_*
    // rename migration has not run, the owner's real, deliberately-chosen handle
    // still sits under the OLD key. Prefer it over the site-name derivation below,
    // so we never answer as (or freeze) a name the owner never picked. This also
    // means the admin freeze (fediverse-admin-shared.php) locks in the REAL handle,
    // not the fallback — the exact bug that made blogs answer as their site name.
    $legacy = trim((string)($settings['smackverse_handle'] ?? ''));
    if ($legacy !== '') return $legacy;
    // Legacy fallback (see docblock): reproduce the exact handle a pre-0.7.588
    // blog is already answering under, so its followers are never stranded.
    $h = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', trim($settings['site_name'] ?? '')));
    $h = trim($h, '_');
    return $h !== '' ? $h : 'photoblog';
}

// AP endpoint/object URLs are PATH-STYLE (/ap/…, rewritten to fediverse.php
// by .htaccess) as of 0.7.350. They must stay query-string-free: Pixelfed
// HTML-encodes '&' when dereferencing object ids (?a=1&b=2 arrives as
// ?a=1&amp;b=2 → 404), which silently killed every delivered Note. The old
// ?ap= query routes still resolve for anything already federated.
function sv_actor_url(array $settings): string     { return $settings['_ap_actor_url'] ?? (sv_base($settings) . 'ap/actor'); }
function sv_inbox_url(array $settings): string     { return $settings['_ap_inbox_url'] ?? (sv_base($settings) . 'ap/inbox'); }
function sv_outbox_url(array $settings): string    { return $settings['_ap_outbox_url'] ?? (sv_base($settings) . 'ap/outbox'); }
function sv_followers_url(array $settings): string { return $settings['_ap_followers_url'] ?? (sv_base($settings) . 'ap/followers'); }
function sv_following_url(array $settings): string { return $settings['_ap_following_url'] ?? (sv_base($settings) . 'ap/following'); }
function sv_featured_url(array $settings): string      { return sv_base($settings) . 'ap/featured'; }
function sv_featured_tags_url(array $settings): string { return sv_base($settings) . 'ap/featured-tags'; }
function sv_key_id(array $settings): string        { return sv_actor_url($settings) . '#main-key'; }

/** Federation GENERATION suffix for Note ids. A RE-IMPRINT bumps the generation
 *  so every Note gets a brand-new id — the only way to make a remote that pinned
 *  the old dates re-ingest fresh. Gen 1 (default) = no suffix, so nothing changes
 *  until you deliberately re-imprint. Dereference is unaffected: (int)"861~2" === 861. */
function sv_gen_suffix(array $settings): string {
    $g = (int)($settings['fediverse_fedi_gen'] ?? 1);
    return $g > 1 ? '~' . $g : '';
}

/** Upsert a snap_settings row and mirror it into the in-memory array. */
function sv_set_setting(PDO $pdo, array &$settings, string $key, string $val): void {
    $ins = $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
    );
    $ins->execute([$key, $val]);
    $settings[$key] = $val;
}

// ─── Tables (defensive — canonical schema is the real delivery) ─────────────

/** Belt-and-suspenders CREATE IF NOT EXISTS for the two FEDIVERSE tables. */
function sv_ensure_tables(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_followers` (
        `id`               int unsigned  NOT NULL AUTO_INCREMENT,
        `actor_url`        varchar(500)  COLLATE utf8mb4_unicode_ci NOT NULL,
        `actor_handle`     varchar(190)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `inbox_url`        varchar(500)  COLLATE utf8mb4_unicode_ci NOT NULL,
        `shared_inbox_url` varchar(500)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `followed_at`      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `is_active`        tinyint(1)    NOT NULL DEFAULT '1',
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ap_actor` (`actor_url`(191)),
        KEY `idx_ap_active` (`is_active`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_deliveries` (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_replays` (
        `fingerprint` char(64) COLLATE ascii_bin NOT NULL,
        `seen_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `expires_at` datetime NOT NULL,
        PRIMARY KEY (`fingerprint`),
        KEY `idx_ap_replay_expiry` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_blocks` (
        `kind` enum('actor','domain') COLLATE utf8mb4_unicode_ci NOT NULL,
        `value` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_ap_block` (`kind`,`value`(190))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Updated installs may already have the queue table. Canonical sync should
    // add this column; keep the first writer safe if an edge-case sync lagged.
    try {
        $has_delivery_key = (bool)$pdo->query("SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='snap_ap_deliveries'
              AND COLUMN_NAME='dedupe_key' LIMIT 1")->fetchColumn();
        if (!$has_delivery_key) {
            $pdo->exec("ALTER TABLE snap_ap_deliveries ADD COLUMN dedupe_key varchar(191)
                COLLATE utf8mb4_unicode_ci DEFAULT NULL, ADD UNIQUE KEY uq_ap_delivery_dedupe (dedupe_key)");
        }
    } catch (Throwable $e) { /* canonical sync remains authoritative */ }
    try {
        $has_actor_role = (bool)$pdo->query("SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='snap_ap_deliveries'
              AND COLUMN_NAME='actor_role' LIMIT 1")->fetchColumn();
        if (!$has_actor_role) {
            $pdo->exec("ALTER TABLE snap_ap_deliveries ADD COLUMN actor_role varchar(32)
                COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'primary' AFTER dedupe_key");
        }
    } catch (Throwable $e) { /* canonical sync remains authoritative */ }
    try {
        $has_priority = (bool)$pdo->query("SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='snap_ap_deliveries'
              AND COLUMN_NAME='priority' LIMIT 1")->fetchColumn();
        if (!$has_priority) {
            $pdo->exec("ALTER TABLE snap_ap_deliveries ADD COLUMN priority tinyint unsigned
                NOT NULL DEFAULT 10 AFTER actor_role, ADD KEY idx_ap_priority (status,next_try_at,priority,id)");
            $pdo->exec("UPDATE snap_ap_deliveries SET priority=100 WHERE activity_json REGEXP
                '\"type\"[[:space:]]*:[[:space:]]*\"(Create|Update)\"'");
            $pdo->exec("UPDATE snap_ap_deliveries SET priority=5 WHERE activity_json REGEXP
                '\"type\"[[:space:]]*:[[:space:]]*\"Announce\"'");
            $pdo->exec("UPDATE snap_ap_deliveries SET priority=0 WHERE activity_json REGEXP
                '\"type\"[[:space:]]*:[[:space:]]*\"(Accept|Reject|Follow|Undo)\"'");
        }
        // Older builds queued routine profile Update(Actor) activities in the
        // same band as fresh Create(Note) publications. Repair those existing
        // rows so a profile refresh can never hold a new post behind it.
        $pdo->exec("UPDATE snap_ap_deliveries SET priority=20
            WHERE priority=10
              AND activity_json REGEXP '\"type\"[[:space:]]*:[[:space:]]*\"Update\"'
              AND activity_json REGEXP '\"object\"[[:space:]]*:[[:space:]]*\\{[^}]*\"type\"[[:space:]]*:[[:space:]]*\"(Person|Service|Application|Organization)\"'");
    } catch (Throwable $e) { /* canonical sync remains authoritative */ }
    // First-follow backfill jobs: a new/reactivated follower's catalogue backfill
    // is recorded here by the inbox Follow handler. A detached CLI worker builds
    // and paces it when available; a post-response FPM tail is the no-exec fallback.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_backfill_jobs` (
        `id`         int unsigned NOT NULL AUTO_INCREMENT,
        `actor_url`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `inbox_url`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ap_backfill_actor` (`actor_url`(191))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Outbound follows (0.7.356): who the BLOG ACTOR follows.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_following` (
        `id`           int unsigned NOT NULL AUTO_INCREMENT,
        `actor_url`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `actor_handle` varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `inbox_url`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `follow_id`    varchar(600) COLLATE utf8mb4_unicode_ci NOT NULL,
        `state`        enum('pending','accepted','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
        `followed_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ap_following` (`actor_url`(191))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // v0.3 interaction crossing: federated likes table + comment AP columns.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_likes` (
        `id`          int unsigned NOT NULL AUTO_INCREMENT,
        `target_type` enum('image','post') COLLATE utf8mb4_unicode_ci NOT NULL,
        `target_id`   int unsigned NOT NULL,
        `actor_url`   varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `created_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ap_like` (`target_type`, `target_id`, `actor_url`(180)),
        KEY `idx_ap_like_target` (`target_type`, `target_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Boost (reblog) tally (0.7.605D): the mirror of snap_ap_likes for Announce,
    // so boosts get a per-post count the same way likes do. Inbound Announce fills
    // it (Undo Announce empties it); sv_fedi_boost_count() and the stats pages read
    // it. Kept separate from the notification row so the tally survives even if the
    // notification is cleared, exactly as likes are independent of their notice.
    $boosts_is_new = false;
    try {
        $boosts_is_new = !(bool)$pdo->query("SELECT 1 FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'snap_ap_boosts' LIMIT 1")->fetchColumn();
    } catch (Throwable $e) { $boosts_is_new = false; }
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_boosts` (
        `id`          int unsigned NOT NULL AUTO_INCREMENT,
        `target_type` enum('image','post') COLLATE utf8mb4_unicode_ci NOT NULL,
        `target_id`   int unsigned NOT NULL,
        `actor_url`   varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `created_at`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ap_boost` (`target_type`, `target_id`, `actor_url`(180)),
        KEY `idx_ap_boost_target` (`target_type`, `target_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ($boosts_is_new) sv_seed_legacy_boost_tallies($pdo);
    // Piggyback search accounts (0.7.373): a read-only OAuth token on a trusted
    // instance, so the blog can proxy that instance's AUTHENTICATED
    // /api/v2/search (account + full-text discovery the public endpoints can't
    // give). token_enc = AES-256-CBC, keyed off the site download_salt; it never
    // leaves the server.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_search_accounts` (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Inbound activity diagnostic log (0.7.377): one row per inbox POST — verb,
    // actor, object ref, and outcome (sig-fail / handled code / like-resolve
    // result). Bounded ring (sv_inbox_log trims to the most recent rows). This
    // is how we SEE why a federated Like or reply did or didn't land instead of
    // guessing from empty tables — the inbox swallows errors by design.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_inbox_log` (
        `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
        `received_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `verb`        varchar(40)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `actor_url`   varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `object_ref`  varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `outcome`     varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_inbox_log_time` (`received_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Direct Messages (0.7.394): the blog's single-actor DM inbox — one thread
    // per remote actor. note_id dedups inbound + drives unsend/Delete. is_request
    // flags a DM from an account we don't follow (message-requests bucket).
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_dms` (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach ([
        "context_uri varchar(600) DEFAULT NULL",
        "conversation_uri varchar(600) DEFAULT NULL",
        "thread_key varchar(190) DEFAULT NULL",
        "is_group tinyint(1) NOT NULL DEFAULT 0",
        "recipients_json mediumtext DEFAULT NULL",
        "summary text DEFAULT NULL",
        "sensitive tinyint(1) NOT NULL DEFAULT 0",
    ] as $_col) {
        try { $pdo->exec("ALTER TABLE snap_ap_dms ADD COLUMN IF NOT EXISTS {$_col}"); }
        catch (Exception $e) { /* additive compatibility columns; old data remains valid */ }
    }
    // Notifications gain a 'dm' type (defensive MODIFY — CREATE IF NOT EXISTS
    // cannot widen an existing enum).
    try {
        $pdo->exec("ALTER TABLE snap_ap_notifications MODIFY `ntype`
            enum('follow','like','reply','mention','boost','dm')
            COLLATE utf8mb4_unicode_ci NOT NULL");
    } catch (Exception $e) {
        // Rolling-update fallback: old schema keeps the actor cache useful and
        // simply ignores migration metadata until the additive columns land.
        try {
            $pdo->prepare(
                "INSERT INTO snap_ap_actors
                    (actor_url, handle, name, avatar_url, inbox_url, shared_inbox_url, summary, profile_url, fetched_at)
                 VALUES (?,?,?,?,?,?,?,?,NOW())
                 ON DUPLICATE KEY UPDATE handle=VALUES(handle), name=VALUES(name), avatar_url=VALUES(avatar_url),
                     inbox_url=VALUES(inbox_url), shared_inbox_url=VALUES(shared_inbox_url),
                     summary=VALUES(summary), profile_url=VALUES(profile_url), fetched_at=NOW()"
            )->execute([
                substr($url, 0, 500), substr($handle, 0, 190),
                substr((string)($actor_doc['name'] ?? $user), 0, 255), substr($avatar, 0, 600),
                substr((string)($actor_doc['inbox'] ?? ''), 0, 500),
                $shared ? substr((string)$shared, 0, 500) : null,
                (string)($actor_doc['summary'] ?? ''), substr((string)($actor_doc['url'] ?? $url), 0, 600),
            ]);
        } catch (Exception $ignored) { /* table may lag on a fresh install */ }
    }
    foreach ([
        "ap_source enum('local','fediverse') NOT NULL DEFAULT 'local'",
        "ap_actor_url varchar(500) DEFAULT NULL",
        "ap_object_id varchar(500) DEFAULT NULL",
        "ap_note_id varchar(500) DEFAULT NULL",
        "ap_in_reply_to varchar(500) DEFAULT NULL",
        // Longform federation (FEDIVERSE longform): a fediverse reply to a
        // longform post has NO image row, so it attaches by post_id instead of
        // img_id. Nullable — existing image-keyed comments leave it NULL.
        "post_id int DEFAULT NULL",
        // SMACK YOUR MOUTH moderation: mark a comment as spam without deleting
        // it. Non-destructive — a mis-flag is reversible (approve clears it),
        // unlike a hard delete. Distinct from is_approved so the three states
        // (pending / approved / spam) are unambiguous.
        "is_spam tinyint(1) NOT NULL DEFAULT 0",
    ] as $_col) {
        try { $pdo->exec("ALTER TABLE snap_comments ADD COLUMN IF NOT EXISTS {$_col}"); }
        catch (Exception $e) { /* older MySQL without IF NOT EXISTS — ignore dup */ }
    }

    // snap_comments.img_id shipped NOT NULL. Longform (post-keyed) fediverse
    // comments store img_id NULL, so widen it - ONCE, only while still NOT NULL,
    // so we never run an ALTER (table lock) on a hot inbox request.
    try {
        $imgIdNullable = $pdo->query(
            "SELECT IS_NULLABLE FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'snap_comments'
                AND COLUMN_NAME = 'img_id'"
        )->fetchColumn();
        if ($imgIdNullable === 'NO') {
            $pdo->exec("ALTER TABLE snap_comments MODIFY `img_id` int NULL");
        }
    } catch (Exception $e) { /* non-fatal: one-time widen */ }


    // Per-post federation controls (0.7.367): PUSH-mode gate + staged/pushed
    // state + fediverse date-label override. Belt-and-suspenders so they exist
    // the instant FEDIVERSE runs, before the canonical schema sync lands them.
    foreach ([
        "fedi_enabled tinyint(1) NOT NULL DEFAULT 1",
        "fedi_pushed_at datetime DEFAULT NULL",
        "fedi_published_at datetime DEFAULT NULL",
        // Full-compat (0.7.393): profile pin + sensitive / content-warning.
        "is_pinned tinyint(1) NOT NULL DEFAULT 0",
        "is_sensitive tinyint(1) NOT NULL DEFAULT 0",
        "content_warning varchar(255) DEFAULT NULL",
    ] as $_col) {
        try { $pdo->exec("ALTER TABLE snap_posts ADD COLUMN IF NOT EXISTS {$_col}"); }
        catch (Exception $e) { /* older MySQL without IF NOT EXISTS — ignore dup */ }
    }
    // Full-compat (0.7.393): per-image blurhash placeholder + sensitive / CW.
    foreach ([
        "blurhash varchar(50) DEFAULT NULL",
        "is_sensitive tinyint(1) NOT NULL DEFAULT 0",
        "content_warning varchar(255) DEFAULT NULL",
        "fedi_published_at datetime DEFAULT NULL",
    ] as $_col) {
        try { $pdo->exec("ALTER TABLE snap_images ADD COLUMN IF NOT EXISTS {$_col}"); }
        catch (Exception $e) { /* older MySQL without IF NOT EXISTS — ignore dup */ }
    }

    // Reader / engagement (0.7.365): the two-way client. Mirrors of the
    // canonical tables so they exist the instant FEDIVERSE runs, before a
    // schema sync. See database/schema/snapsmack_canonical.sql for the notes.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_actors` (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach ([
        "moved_to varchar(600) DEFAULT NULL",
        "also_known_as_json mediumtext DEFAULT NULL",
    ] as $_col) {
        try { $pdo->exec("ALTER TABLE snap_ap_actors ADD COLUMN IF NOT EXISTS {$_col}"); }
        catch (Exception $e) { /* additive compatibility columns */ }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_notifications` (
        `id`           int unsigned NOT NULL AUTO_INCREMENT,
        `ntype`        enum('follow','like','reply','mention','boost') COLLATE utf8mb4_unicode_ci NOT NULL,
        `actor_url`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `actor_handle` varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `object_id`    varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `target_url`   varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `content`      text         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `is_read`      tinyint(1)   NOT NULL DEFAULT '0',
        `created_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ap_notif` (`ntype`, `actor_url`(150), `object_id`(150)),
        KEY `idx_ap_notif_read` (`is_read`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_timeline` (
        `id`           int unsigned NOT NULL AUTO_INCREMENT,
        `object_id`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `actor_url`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `actor_handle` varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `content`      mediumtext   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `summary`      text         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `visibility`   varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'public',
        `audience_json` mediumtext  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `media_json`   mediumtext   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `media_video_json` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `attachments_json` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `tags_json`    mediumtext   COLLATE utf8mb4_unicode_ci DEFAULT NULL,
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach ([
        "summary text DEFAULT NULL",
        "visibility varchar(20) NOT NULL DEFAULT 'public'",
        "audience_json mediumtext DEFAULT NULL",
        "attachments_json mediumtext DEFAULT NULL",
    ] as $_col) {
        try { $pdo->exec("ALTER TABLE snap_ap_timeline ADD COLUMN IF NOT EXISTS {$_col}"); }
        catch (Exception $e) { /* additive Pixelfed compatibility metadata */ }
    }
    try {
        $has_sensitive = (bool)$pdo->query("SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='snap_ap_timeline'
              AND COLUMN_NAME='sensitive' LIMIT 1")->fetchColumn();
        if (!$has_sensitive) {
            // 0.7.615D: `sensitive` backtick-quoted — this ALTER silently failed
            // for months on unzucked (column absent despite the guard running),
            // the signature of the word turning RESERVED on an upgraded server.
            $pdo->exec("ALTER TABLE snap_ap_timeline ADD COLUMN `sensitive` tinyint(1) NOT NULL DEFAULT 0 AFTER `in_reply_to`");
        }
    } catch (Throwable $e) { /* canonical sync remains authoritative */ }
    // Inbound federated VIDEO (consume-not-produce, 0.7.523). Existing installs
    // already have snap_ap_timeline, so CREATE IF NOT EXISTS above cannot add the
    // column — add it via information_schema (reliable on every MySQL, unlike
    // ADD COLUMN IF NOT EXISTS). Nullable; image ingest is untouched.
    try {
        $hasVid = $pdo->query(
            "SELECT 1 FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'snap_ap_timeline'
                AND COLUMN_NAME = 'media_video_json' LIMIT 1"
        )->fetchColumn();
        if (!$hasVid) {
            $pdo->exec("ALTER TABLE snap_ap_timeline ADD COLUMN media_video_json mediumtext DEFAULT NULL");
        }
    } catch (Exception $e) { /* non-fatal: ingest falls back to images-only */ }
    // 0.7.614D "TAG, YOU'RE IT" — THE fleet reader-blackout bug: the ingest
    // INSERT has written `tags_json` since the challenge work, but the column
    // was never added to the CREATE above and never got an ALTER guard like
    // `sensitive`/`media_video_json` did. Every install whose table predates
    // that build (i.e. ALL of them) threw Unknown-column on EVERY reader
    // ingest — silently until 611D's receipts. Add it the canonical way.
    try {
        $hasTags = $pdo->query(
            "SELECT 1 FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'snap_ap_timeline'
                AND COLUMN_NAME = 'tags_json' LIMIT 1"
        )->fetchColumn();
        if (!$hasTags) {
            $pdo->exec("ALTER TABLE snap_ap_timeline ADD COLUMN `tags_json` mediumtext DEFAULT NULL AFTER `media_video_json`");
        }
    } catch (Exception $e) { /* non-fatal; the ingest receipt will still name it */ }
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_outbound_replies` (
        `id`           int unsigned NOT NULL AUTO_INCREMENT,
        `token`        varchar(40)  COLLATE utf8mb4_unicode_ci NOT NULL,
        `in_reply_to`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `to_actor_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `to_handle`    varchar(190) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
        `content`      text         COLLATE utf8mb4_unicode_ci NOT NULL,
        `published`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ap_reply_token` (`token`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_outbound_likes` (
        `id`         int unsigned NOT NULL AUTO_INCREMENT,
        `object_id`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
        `like_id`    varchar(600) COLLATE utf8mb4_unicode_ci NOT NULL,
        `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ap_out_like` (`object_id`(191))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // One-time recovery (0.7.379): re-file the PIXELFED likes that the
    // pre-0.7.379 resolver dropped as UNRESOLVED. The INBOX LOG (0.7.378)
    // captured actor + object URL for every miss, so now that public permalinks
    // resolve we can replay them — map each logged permalink back to its post/
    // image via snap_images.img_slug and INSERT IGNORE the like. Runs once per
    // install (flag in snap_settings); INSERT IGNORE + the unique like key make
    // a re-run harmless regardless. Only the public-permalink form was missed,
    // so /ap/ object refs (id + reply forms) are skipped.
    try {
        $done = $pdo->query(
            "SELECT setting_val FROM snap_settings
             WHERE setting_key = 'fediverse_permalink_like_backfill' LIMIT 1"
        )->fetchColumn();
        if (!$done) {
            $pdo->exec(
                "INSERT IGNORE INTO snap_ap_likes (target_type, target_id, actor_url)
                 SELECT CASE WHEN i.post_id > 0 THEN 'post' ELSE 'image' END,
                        CASE WHEN i.post_id > 0 THEN i.post_id ELSE i.id END,
                        l.actor_url
                 FROM snap_ap_inbox_log l
                 JOIN snap_images i
                   ON i.img_slug = SUBSTRING_INDEX(l.object_ref, '/', -1)
                 WHERE l.verb = 'Like'
                   AND l.outcome LIKE 'UNRESOLVED%'
                   AND l.object_ref NOT LIKE '%/ap/%'"
            );
            $pdo->prepare(
                "INSERT INTO snap_settings (setting_key, setting_val)
                 VALUES ('fediverse_permalink_like_backfill', '1')
                 ON DUPLICATE KEY UPDATE setting_val = '1'"
            )->execute();
        }
    } catch (Exception $e) { /* log/tables may lag on a fresh install — skip */ }

    // One-time purge (0.7.391): before 0.7.381 taught the inbox to drop
    // unverifiable Delete tombstones quietly, every remote account-purge broadcast
    // was logged as a scary REJECTED row — burying real Likes/Follows in the
    // 500-row diagnostic ring and lingering for days on low-traffic spokes.
    // 0.7.381 stopped new ones; this clears the historical backlog once. Flag-
    // guarded; a re-run is a harmless no-op (nothing left to match).
    try {
        $done = $pdo->query(
            "SELECT setting_val FROM snap_settings
             WHERE setting_key = 'fediverse_delete_log_purge' LIMIT 1"
        )->fetchColumn();
        if (!$done) {
            $pdo->exec(
                "DELETE FROM snap_ap_inbox_log
                 WHERE verb = 'Delete' AND outcome LIKE 'REJECTED%'"
            );
            $pdo->prepare(
                "INSERT INTO snap_settings (setting_key, setting_val)
                 VALUES ('fediverse_delete_log_purge', '1')
                 ON DUPLICATE KEY UPDATE setting_val = '1'"
            )->execute();
        }
    } catch (Exception $e) { /* log/tables may lag on a fresh install — skip */ }
}

// ─── Keys ────────────────────────────────────────────────────────────────────

/**
 * Ensure the RSA-2048 keypair exists in snap_settings; return the public
 * key PEM. Returns '' if openssl is unavailable or generation fails — the
 * actor is then served without a publicKey block (discovery still works,
 * federation delivery will not).
 */
function sv_ensure_keys(PDO $pdo, array &$settings): string {
    $pub = $settings['fediverse_public_key'] ?? '';
    if ($pub !== '') return $pub;
    if (!function_exists('openssl_pkey_new')) return '';

    $res = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    if ($res === false) return '';
    if (!openssl_pkey_export($res, $priv)) return '';
    $det = openssl_pkey_get_details($res);
    $pub = $det['key'] ?? '';
    if ($pub === '') return '';

    try {
        $pub_key = (($settings['_ap_actor_role'] ?? 'primary') === 'curator') ? 'curator_public_key' : 'fediverse_public_key';
        $priv_key = (($settings['_ap_actor_role'] ?? 'primary') === 'curator') ? 'curator_private_key' : 'fediverse_private_key';
        sv_set_setting($pdo, $settings, $pub_key, $pub);
        sv_set_setting($pdo, $settings, $priv_key, $priv);
        $settings['fediverse_public_key'] = $pub;
        $settings['fediverse_private_key'] = $priv;
    } catch (Exception $e) {
        return ''; // don't serve a key we couldn't persist
    }
    return $pub;
}

// ─── SSRF-guarded remote fetch ───────────────────────────────────────────────

/**
 * Resolve a URL for outbound contact. Returns ['host','port','ip','pin']
 * when the target is public (http(s), resolvable, NOT private/reserved/
 * loopback), null otherwise. The caller MUST hand 'pin' to CURLOPT_RESOLVE
 * so cURL contacts the exact IP that passed this check — without the pin,
 * a hostile DNS server can answer the validation lookup with a public IP
 * and cURL's second lookup with a LAN address (DNS rebinding).
 */
function sv_resolve_public(string $url): ?array {
    $p = parse_url($url);
    if (!$p || !in_array($p['scheme'] ?? '', ['http', 'https'], true)) return null;
    $host = $p['host'] ?? '';
    if ($host === '') return null;
    $port = (int)($p['port'] ?? (($p['scheme'] === 'https') ? 443 : 80));
    $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : sv_resolve_host_bounded($host);
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return null; // did not resolve
    if (!snap_ip_is_public($ip)) return null; // SS-2205: shared range check
    return ['host' => $host, 'port' => $port, 'ip' => $ip,
            'pin' => [$host . ':' . $port . ':' . $ip]];
}

/**
 * Resolve an IPv4 host without allowing a CLI delivery worker to disappear
 * forever inside libc DNS. cURL's connect timeout starts only after resolution,
 * so the SSRF preflight needs its own wall-clock bound. SnapSmack-managed cron
 * hosts already expose exec(); use the OS timeout utility there. Web/shared-host
 * callers retain PHP's resolver fallback because they cannot spawn a helper.
 */
function sv_resolve_host_bounded(string $host): string {
    if (PHP_SAPI === 'cli' && function_exists('exec')) {
        $timeout = is_executable('/usr/bin/timeout') ? '/usr/bin/timeout'
                 : (is_executable('/bin/timeout') ? '/bin/timeout' : '');
        $getent  = is_executable('/usr/bin/getent') ? '/usr/bin/getent'
                 : (is_executable('/bin/getent') ? '/bin/getent' : '');
        if ($timeout !== '' && $getent !== '') {
            $out = []; $code = 1;
            @exec(escapeshellarg($timeout) . ' 5 ' . escapeshellarg($getent)
                . ' ahostsv4 ' . escapeshellarg($host) . ' 2>/dev/null', $out, $code);
            if ($code !== 0) return '';
            foreach ($out as $line) {
                $candidate = strtok(trim((string)$line), " \t");
                if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    return $candidate;
                }
            }
            return '';
        }
    }
    $resolved = @gethostbyname($host);
    return $resolved !== $host ? (string)$resolved : '';
}

/** Boolean convenience wrapper over sv_resolve_public() for validation-only checks. */
function sv_url_is_public(string $url): bool {
    return sv_resolve_public($url) !== null;
}

/** Signed same-origin URL for privacy-proxying already admitted remote media. */
function sv_media_proxy_url(string $url, ?array $settings = null, int $ttl = 86400): string {
    if ($url === '' || stripos($url, 'https://') !== 0) return $url;
    $cfg = $settings ?? ($GLOBALS['sv_settings'] ?? $GLOBALS['settings'] ?? []);
    $private = is_array($cfg) ? (string)($cfg['fediverse_private_key'] ?? '') : '';
    if ($private === '') return $url;
    $expires = time() + max(300, min(604800, $ttl));
    $encoded = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
    $secret = hash('sha256', "snapsmack-media-proxy\n" . $private, true);
    $sig = hash_hmac('sha256', $encoded . "\n" . $expires, $secret);
    return sv_base(is_array($cfg) ? $cfg : []) . 'smack-media-proxy.php?u=' . rawurlencode($encoded)
        . '&e=' . $expires . '&s=' . $sig;
}

/**
 * Suppress an already-verified inbox request. A duplicate is acknowledged but
 * never processed twice. The fingerprint contains no private material.
 */
function sv_inbox_replay_first_seen(PDO $pdo, string $raw_body): bool {
    $sig = sv_request_header('signature');
    $digest = sv_request_header('digest');
    $fp = hash('sha256', $sig . "\n" . $digest . "\n" . $raw_body);
    try {
        $pdo->prepare("DELETE FROM snap_ap_replays WHERE expires_at < NOW() LIMIT 200")->execute();
        $s = $pdo->prepare("INSERT IGNORE INTO snap_ap_replays (fingerprint,expires_at)
            VALUES (?,DATE_ADD(NOW(),INTERVAL 2 HOUR))");
        $s->execute([$fp]);
        return $s->rowCount() === 1;
    } catch (Throwable $e) {
        // The signed Date requirement still bounds replay if schema sync lags.
        return true;
    }
}

/**
 * Inbox flood guard — SHARED-IP SAFE (0.7.665D redesign).
 *
 * ActivityPub defines no inbox rate limit; this is SnapSmack's own anti-flood
 * protection. The old version counted EVERY inbox POST against the sender IP
 * (cap 60/10min, auto-ban >180). That is fatal on shared hosting: a whole fleet
 * of sites lives behind ONE shared IP (vhost-differentiated — the normal, real
 * deployment), so all fleet-to-fleet delivery pours into one IP bucket, trips
 * the cap instantly, and the auto-ban blacks out the ENTIRE fleet's federation
 * to that site for 24 hours. Giving each site its own IP is not a real setup, so
 * the guard must work with the shared IP, not around it.
 *
 * Redesign: the accountable identity in ActivityPub is the SIGNATURE, not the
 * IP. A signature-verified inbox POST is legitimate and NEVER counts here and
 * NEVER triggers a ban — so 1 or 28 verified sites behind one IP federate
 * freely. Only requests that FAIL verification (the real flood/abuse risk, and
 * the expensive ones) accrue against the sender IP, recorded by
 * sv_inbox_note_unverified(). This check is read-only: it just asks whether the
 * IP has blown its UNVERIFIED budget in the window. A flood is answered with a
 * cheap 429 + Retry-After — never a 24h IP ban, which would silence the fleet.
 *
 * Best-effort: a limiter hiccup never blocks legitimate federation.
 */
function sv_inbox_rate_ok(PDO $pdo, string $ip, array $settings = []): bool {
    $ip = snap_trusted_client_ip($pdo);
    try {
        // Honour a ban set by other subsystems — but SELF-HEAL the retired
        // 'auto:fediverse_inbox' reason on contact (0.7.669D). The pre-666D IP
        // limiter created those bans; 666D+ never does, so any that remains is
        // provably stale — a fleet that self-banned its own shared IP. Drop it
        // right here and let the request through. This is the enduring automatic
        // clear: it needs no cron, no DNS, no roster (all of which failed on a
        // quiet spoke / IPv6 host) — the blocked request heals its own block the
        // instant it knocks. A real ban (auto:probe, auth) still stands.
        $b = $pdo->prepare("SELECT id, reason FROM snap_ip_bans WHERE ip = ? AND expires_at > NOW()");
        $b->execute([$ip]);
        $real_ban = false;
        foreach ($b->fetchAll(PDO::FETCH_ASSOC) as $ban) {
            if (($ban['reason'] ?? '') === 'auto:fediverse_inbox') {
                $pdo->prepare("DELETE FROM snap_ip_bans WHERE id = ?")->execute([(int)$ban['id']]);
            } else {
                $real_ban = true;
            }
        }
        if ($real_ban) return false;

        // UNVERIFIED attempts per 10 min per IP. Legit (verified) traffic never
        // reaches this counter, so this is a generous ceiling on garbage only.
        $is_relay = ($settings['distribution_profile'] ?? '') === 'smackcast';
        $cap = $is_relay ? 1200 : 240;
        $q = $pdo->prepare(
            "SELECT count FROM snap_rate_limits
             WHERE ip = ? AND action = 'fediverse_inbox_unverified'
               AND window_start >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)"
        );
        $q->execute([$ip]);
        return (int)($q->fetchColumn() ?: 0) <= $cap;
    } catch (PDOException $e) {
        return true; // never block federation on a limiter hiccup
    }
}

/**
 * Record ONE unverified/failed inbox attempt against the sender IP. This is the
 * only thing that accrues toward the flood guard — a signature-verified POST
 * never calls this, so legitimate fleet traffic on a shared IP never counts.
 * Best-effort; never throws into the request path, never bans.
 */
function sv_inbox_note_unverified(PDO $pdo): void {
    try {
        $ip = snap_trusted_client_ip($pdo);
        $pdo->prepare(
            "INSERT INTO snap_rate_limits (ip, action, count, window_start)
             VALUES (?, 'fediverse_inbox_unverified', 1, NOW())
             ON DUPLICATE KEY UPDATE
               count        = IF(window_start < DATE_SUB(NOW(), INTERVAL 10 MINUTE), 1, count + 1),
               window_start = IF(window_start < DATE_SUB(NOW(), INTERVAL 10 MINUTE), NOW(), window_start)"
        )->execute([$ip]);
    } catch (PDOException $e) { /* best-effort */ }
}

/**
 * Per-SENDER limit for VERIFIED inbox traffic — the accountable, shared-IP-safe
 * cap (0.7.665D). Keyed on the signer's INSTANCE (actor host), NOT the client
 * IP: the 28-site fleet lives on ONE shared IP but is 28 distinct hosts, so each
 * site gets its own budget and legit backfills flow, while a single malicious
 * instance minting a thousand actors is still ONE host = ONE bounded budget
 * (actor rotation cannot walk around a per-instance limit). Only reached AFTER
 * signature verification succeeds, so it governs real, accountable senders. Over
 * cap → the caller answers 429 + Retry-After (never a ban — banning a shared IP
 * would silence the whole fleet). Cap is generous: a paced fleet backfill runs
 * ~60/10min from one sender; 300 leaves wide headroom yet bounds an instance.
 *
 * The instance key is stored HASHED in the `ip` column: that column is
 * varchar(45) and a hostname can exceed it, so a hash is the collision-free key.
 * Best-effort: a limiter hiccup never blocks legitimate federation.
 */
function sv_inbox_actor_rate_ok(PDO $pdo, string $actor_host, array $settings = []): bool {
    $actor_host = strtolower(trim($actor_host));
    if ($actor_host === '') return true;   // unkeyable — never block a verified send
    $key = substr('vhost:' . hash('sha256', $actor_host), 0, 45);
    try {
        $pdo->prepare(
            "INSERT INTO snap_rate_limits (ip, action, count, window_start)
             VALUES (?, 'fediverse_inbox_verified', 1, NOW())
             ON DUPLICATE KEY UPDATE
               count        = IF(window_start < DATE_SUB(NOW(), INTERVAL 10 MINUTE), 1, count + 1),
               window_start = IF(window_start < DATE_SUB(NOW(), INTERVAL 10 MINUTE), NOW(), window_start)"
        )->execute([$key]);
        $q = $pdo->prepare(
            "SELECT count FROM snap_rate_limits
             WHERE ip = ? AND action = 'fediverse_inbox_verified'
               AND window_start >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)"
        );
        $q->execute([$key]);
        $n = (int)($q->fetchColumn() ?: 0);
        $is_relay = ($settings['distribution_profile'] ?? '') === 'smackcast';
        $cap = $is_relay ? 3000 : 300;   // verified activities / 10 min / sending instance
        return $n <= $cap;
    } catch (PDOException $e) {
        return true; // never block legitimate federation on a limiter hiccup
    }
}

/**
 * GET a remote ActivityPub document (actor, mostly). No redirects, 8s
 * timeout, 512KB cap. Returns decoded array or null.
 */
/** The reason the last sv_fetch_ap() call returned null (transport error, HTTP
 *  status, SSRF block, non-JSON). Surfaced by callers (e.g. the inbox log's
 *  "could not fetch signer actor") so a fetch wall is diagnosable on-screen. */
function sv_last_fetch_error(?string $set = null): string {
    static $reason = '';
    if ($set !== null) $reason = $set;
    return $reason;
}

/**
 * The HTTP status of the last sv_fetch_ap() that got one, or 0.
 *
 * SS-1481 finding 7. sv_fetch_ap() returns null for every failure, so a caller
 * could not tell an actor that is GONE from a fetch that merely failed. The
 * difference matters exactly once: deciding whether an unverifiable Delete is
 * routine account-purge garbage or a forgery.
 *
 * Set on a non-2xx and reset by the caller before a fetch it intends to judge,
 * because a stale value is worse than none. Same shape as sv_last_sig_reject().
 */
function sv_last_fetch_status(?int $set = null): int {
    static $status = 0;
    if ($set !== null) $status = $set;
    return $status;
}

/**
 * The raw Retry-After the last fetch was given, or '' if none.
 *
 * SS-1481 finding 11. The OUTBOUND delivery queue has honoured Retry-After for
 * a long time; inbound fetching threw it away and retried on a fixed
 * 5min * 2^n schedule regardless of what the origin asked for. Ignoring a
 * server that is telling you to slow down is how a polite instance starts
 * rate-limiting you harder.
 *
 * Kept raw because the header has two legal forms, and the caller decides.
 */
function sv_last_retry_after(?string $set = null): string {
    static $value = '';
    if ($set !== null) $value = $set;
    return $value;
}

/**
 * Seconds to wait from a Retry-After header, or null when it says nothing usable.
 *
 * BOTH LEGAL FORMS, because servers send both: delta-seconds ("120") and an
 * HTTP-date ("Wed, 21 Oct 2026 07:28:00 GMT"). A date in the past, a negative
 * number, or anything unparseable returns null -- the caller then uses its own
 * backoff, which is the safe direction.
 *
 * Clamped to $max. A remote cannot park our queue for a week by asking.
 */
function sv_retry_after_seconds(string $header, int $max = 86400): ?int {
    $header = trim($header);
    if ($header === '') return null;
    if (preg_match('/^\d+$/', $header)) {
        $secs = (int)$header;
        return $secs > 0 ? min($secs, $max) : null;
    }
    // Only a value that LOOKS like an HTTP-date goes near strtotime(). Measured
    // before writing the test: strtotime('-5') returns a time 18000 seconds
    // ahead, because it reads it as the timezone offset -05:00 -- so a
    // nonsense "-5" became a five-hour wait. An HTTP-date always carries a
    // month name or GMT, so requiring a letter rejects every numeric-ish form
    // that is not a plain delta-seconds.
    if (!preg_match('/[A-Za-z]/', $header)) return null;
    $when = strtotime($header);
    if ($when === false) return null;
    $secs = $when - time();
    return $secs > 0 ? min($secs, $max) : null;
}

/**
 * An unverifiable Delete: act on it only if the actor really is gone.
 *
 * SS-1481 finding 7. The inbox answers 202 to a Delete whose signature cannot
 * be verified and takes no action, which is right in general and was wrong in
 * one specific way: a remote instance purging an account broadcasts a Delete
 * AFTER the actor and its signing key have gone, so verification can never
 * succeed. The retract path therefore never ran for exactly the accounts whose
 * posts should disappear, and no second Delete is ever coming.
 *
 * So ask the one question that separates routine garbage collection from a
 * forgery: does the actor still exist? 404 or 410 means gone, and the Delete is
 * almost certainly genuine. Anything else -- it resolves, it times out, it 500s
 * -- and nothing happens, exactly as before.
 *
 * THE TRADE-OFF, stated because this is the only place in the inbox that acts
 * on an unverified activity. What a forger gains is the power to retract the
 * posts of an account that no longer exists, by forging a Delete for an actor
 * they can also see is 404 -- the same outcome the real Delete would have had.
 * They cannot touch a live account: that fetch succeeds and nothing happens.
 * The alternative is what we had, which is dead accounts' posts sitting in the
 * fleet permanently.
 *
 * SELF-DELETE ONLY. object must equal actor. A Delete naming some other object
 * is ignored however gone the actor is, because an actor being unreachable says
 * nothing about who may delete a particular note.
 *
 * @return bool true when cleanup ran
 */
function sv_unverifiable_delete_cleanup(PDO $pdo, array $settings, array $activity): bool {
    $actor = is_array($activity['actor'] ?? null)
        ? (string)($activity['actor']['id'] ?? '') : (string)($activity['actor'] ?? '');
    $object = is_array($activity['object'] ?? null)
        ? (string)($activity['object']['id'] ?? '') : (string)($activity['object'] ?? '');
    if ($actor === '' || $object !== $actor) return false;

    sv_last_fetch_status(0);                    // never judge on a stale status
    $still_there = sv_fetch_ap($actor, $settings);
    $code = sv_last_fetch_status();
    if ($still_there !== null || ($code !== 404 && $code !== 410)) return false;

    try {
        if (function_exists('sc_relay_is_hub') && sc_relay_is_hub($settings)
            && function_exists('sc_relay_retract_actor')) {
            sc_relay_retract_actor($pdo, $settings, $actor, (string)($activity['id'] ?? $actor));
            if (function_exists('sc_relay_leave')) sc_relay_leave($pdo, $actor);
        }
        $pdo->prepare("UPDATE snap_ap_followers SET is_active = 0 WHERE actor_url = ?")
            ->execute([$actor]);
        if (function_exists('sv_inbox_log')) {
            sv_inbox_log($pdo, 'Delete', $actor, null,
                'unverifiable self-delete, actor gone (HTTP ' . $code
                . ') — retracted and deactivated');
        }
    } catch (Throwable $e) {
        error_log('SnapSmack: unverifiable-delete cleanup failed for '
            . $actor . ' — ' . $e->getMessage());
        return false;
    }
    return true;
}

function sv_fetch_ap(string $url, ?array $settings = null): ?array {
    sv_last_fetch_error('');   // reset for this attempt
    // SS-1481 review finding 3 (Codex). These two were reset INSIDE the curl
    // attempt, so every return before it -- no curl extension, an unresolvable
    // or SSRF-refused host -- left the PREVIOUS job's values standing in the
    // process. Reproduced: set Retry-After 7200, fetch 'not-a-url', and the
    // accessor still answered 7200, so the next ingest job could inherit a
    // two-hour delay it was never given. Reset at the door, before any return
    // can be taken, and again per attempt so the authorized-fetch retry does
    // not inherit the unsigned attempt's answer.
    sv_last_retry_after('');
    sv_last_fetch_status(0);
    // Every failure path logs a DISTINCT reason (HTTP code, curl errno,
    // resolver block, oversize, non-JSON) so the caller's blanket "could not
    // fetch signer actor" reject can be diagnosed: 401 = the remote wants an
    // authorized (signed) GET, 429 = we're being rate-limited (cache actors),
    // 404/410 = bogus/dead actor (correctly refused), transport = TLS/DNS/pin.
    if (!function_exists('curl_init')) {
        error_log('FEDIVERSE fetch: curl_init unavailable — ' . $url);
        return null;
    }
    $res = sv_resolve_public($url);
    if ($res === null) {
        error_log('FEDIVERSE fetch: blocked by SSRF guard / unresolvable host — ' . $url);
        return null;
    }
    // Authorized-fetch: sign the GET when a key is reachable (passed in, or the
    // page-level $settings global). Instances in secure mode 401 an unsigned GET,
    // so without this we can't fetch their actors/objects (can't follow/interact).
    // Falls back to the plain unsigned headers when no key is configured.
    $hdrs = [
        'Accept: application/activity+json, application/ld+json',
        'User-Agent: SnapSmack-FEDIVERSE/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0'),
    ];
    $base_hdrs   = $hdrs;   // unsigned form, kept for the authorized-fetch fallback
    $signed_used = false;
    $sv_settings = $settings ?? ($GLOBALS['settings'] ?? null);
    if (is_array($sv_settings)) {
        $signed = sv_signed_get_headers($sv_settings, $url);
        if ($signed !== null) { $hdrs = $signed; $signed_used = true; }
    }

    // One GET attempt with the given headers → [doc|null, reason].
    $attempt = function (array $req_hdrs) use ($url, $res): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RESOLVE        => $res['pin'], // pin the vetted IP — DNS-rebinding guard
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => $req_hdrs,
            // SS-1481 finding 11. The one response header worth reading. An
            // origin answering 429 or 503 tells us how long to wait, and we
            // were throwing that away and retrying on our own schedule --
            // which is how a polite instance ends up rate-limiting us harder.
            // Only Retry-After is kept; nothing else is collected.
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line): int {
                if (stripos($line, 'retry-after:') === 0) {
                    sv_last_retry_after(trim(substr($line, 12)));
                }
                return strlen($line);
            },
        ]);
        sv_last_retry_after('');     // this attempt's answer only
        $body  = curl_exec($ch);
        $code  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $cerr  = curl_errno($ch);
        $cmsg  = curl_error($ch);
        $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        if ($body === false || $cerr !== 0) {
            return [null, 'transport error curl_errno=' . $cerr . ' (' . ($cmsg !== '' ? $cmsg : 'none') . ') http=' . $code];
        }
        if ($code < 200 || $code >= 300) {
            // SS-1481 finding 7. The status is stashed so a CALLER can tell
            // "this actor is gone" (404/410) from "this fetch failed" --
            // everything here returned null for both, which is why the
            // unverifiable-Delete path had nothing to reason about. Same
            // pattern as sv_last_sig_reject() rather than a new mechanism.
            sv_last_fetch_status($code);
            return [null, 'HTTP ' . $code . ' ctype=' . ($ctype !== '' ? $ctype : '?') . ' bytes=' . strlen((string)$body)];
        }
        if (strlen($body) > 524288) {
            return [null, 'oversize body ' . strlen($body) . ' bytes'];
        }
        $doc = json_decode($body, true);
        if (!is_array($doc)) {
            return [null, 'non-JSON/non-object body (' . json_last_error_msg() . ') ctype=' . ($ctype !== '' ? $ctype : '?')];
        }
        return [snap_site_list_accounts($doc), ''];
    };

    list($doc, $why) = $attempt($hdrs);
    // AUTHORIZED-FETCH FALLBACK: a signed GET that fails — the remote has
    // authorized-fetch OFF and rejects a Signature it won't verify, or any
    // non-2xx / transport hiccup on the signed path — retries UNSIGNED, the
    // ActivityPub default. Most instances serve actors to a plain GET, so this
    // recovers the fetch (and thus inbound signature verification, which depends
    // on fetching the signer's key) for them. Only secure-mode instances that
    // REQUIRE a valid signed GET stay unfetchable, and the stashed reason says so.
    if ($doc === null && $signed_used) {
        list($doc2, $why2) = $attempt($base_hdrs);
        if (is_array($doc2)) { $doc = $doc2; $why = ''; }
        else { $why = 'signed:[' . $why . '] unsigned:[' . $why2 . ']'; }
    }
    if ($doc === null) {
        sv_last_fetch_error($why);
        error_log('FEDIVERSE fetch: ' . $why . ' — ' . $url);
        return null;
    }
    return $doc;
}

/* ── Piggyback authenticated search (0.7.373) ───────────────────────────────
 * A read-only account+token on a trusted instance lets the blog proxy that
 * instance's AUTHENTICATED /api/v2/search — real account + full-text discovery
 * the fediverse's public endpoints (hashtag timeline / outbox / webfinger)
 * cannot provide. The token is stored encrypted and is NEVER sent to the
 * browser. Params + response shape follow Pixelfed's SearchApiV2Service:
 * q, resolve, type(accounts|hashtags|statuses), limit → {accounts,hashtags,statuses}. */

/** Encryption key material for a stored search token: a DEDICATED per-install
 *  secret. Once set it is authoritative and stable (independent of download_salt,
 *  so rotating that never orphans a stored token). Generated random on first use
 *  and persisted — NEVER the shared public default salt, which would reduce
 *  "encrypted at rest" to mere obfuscation (audit 032, finding 1). */
function sv_search_salt(PDO $pdo, array $settings): string {
    $k = trim((string)($settings['fediverse_search_key'] ?? ''));
    if ($k !== '') return $k;
    try {
        $new = bin2hex(random_bytes(32));
        // Insert-if-absent; a concurrent request that won keeps its value.
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('fediverse_search_key', ?)
                       ON DUPLICATE KEY UPDATE setting_val = setting_val")->execute([$new]);
        $stored = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'fediverse_search_key' LIMIT 1")->fetchColumn();
        return ($stored !== false && $stored !== null && $stored !== '') ? (string)$stored : $new;
    } catch (Exception $e) {
        return $new; // in-memory fallback: still per-install random, not the public default
    }
}

function sv_search_token_encrypt(string $plaintext, string $salt): string {
    if ($salt === '' || $plaintext === '') return '';
    $key = hash('sha256', $salt, true);
    $iv  = openssl_random_pseudo_bytes(16);
    $enc = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return ($enc === false) ? '' : base64_encode($iv . $enc);
}

function sv_search_token_decrypt(string $ciphertext, string $salt): string {
    if ($salt === '' || $ciphertext === '') return '';
    $data = base64_decode($ciphertext, true);
    if ($data === false || strlen($data) < 17) return '';
    $key = hash('sha256', $salt, true);
    $iv  = substr($data, 0, 16);
    $enc = substr($data, 16);
    $dec = openssl_decrypt($enc, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return ($dec !== false) ? $dec : '';
}

/**
 * Verify a piggyback token against its instance's verify_credentials endpoint.
 * Single source of truth for "does this token authenticate on this host" —
 * reused by both add (verify-before-store) and the standalone TEST button, so
 * there is exactly one verify path, not two that can drift.
 * Returns ['ok'=>bool, 'handle'=>string, 'error'=>string].
 */
function sv_verify_search_credentials(string $host, string $token): array {
    $host  = strtolower(trim(preg_replace('#^https?://#i', '', trim($host)), " /\t\r\n"));
    $token = trim($token);
    if ($host === '' || !preg_match('/^[a-z0-9.\-]+\.[a-z]{2,}$/', $host)) {
        return ['ok' => false, 'handle' => '', 'error' => 'Enter a valid instance host, e.g. pixelfed.social.'];
    }
    if ($token === '') {
        return ['ok' => false, 'handle' => '', 'error' => 'Paste the access token from that instance.'];
    }
    // Standard Mastodon/Pixelfed "who am I": a valid token returns the account
    // object, an invalid/expired/wrong-instance one 401s (sv_authed_get → null).
    $who = sv_authed_get('https://' . $host . '/api/v1/accounts/verify_credentials', $token);
    if (!is_array($who) || empty($who['id'])) {
        return ['ok' => false, 'handle' => '', 'error' => 'That token did not authenticate on ' . $host . '. Check it is a valid, unexpired read-scope token for that exact instance.'];
    }
    return ['ok' => true, 'handle' => (string)($who['username'] ?? ''), 'error' => ''];
}

/** TEST a stored account by id: decrypt the token, re-verify it live. Returns
 *  ['ok'=>bool,'handle'=>string,'error'=>string]. Used by the TEST button. */
function sv_test_search_account(PDO $pdo, array $settings, int $id): array {
    try {
        $s = $pdo->prepare("SELECT instance_host, token_enc FROM snap_ap_search_accounts WHERE id = ? LIMIT 1");
        $s->execute([$id]);
        $acct = $s->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) { $acct = null; }
    if (!$acct) return ['ok' => false, 'handle' => '', 'error' => 'Account not found.'];
    $token = sv_search_token_decrypt((string)$acct['token_enc'], sv_search_salt($pdo, $settings));
    if ($token === '') return ['ok' => false, 'handle' => '', 'error' => 'Could not decrypt the stored token — re-add the account.'];
    return sv_verify_search_credentials((string)$acct['instance_host'], $token);
}

/** Add (or replace) a piggyback account. $host = bare host, e.g. pixelfed.social. */
function sv_add_search_account(PDO $pdo, array $settings, string $host, string $username, string $token): array {
    sv_ensure_tables($pdo);
    $host  = strtolower(trim(preg_replace('#^https?://#i', '', trim($host)), " /\t\r\n"));
    $token = trim($token);
    // Verify BEFORE storing so a bad/expired/wrong-instance token fails loudly
    // here instead of silently at search time. One shared verify path.
    $vr = sv_verify_search_credentials($host, $token);
    if (!$vr['ok']) return [false, $vr['error']];
    if ($username === '' && $vr['handle'] !== '') $username = $vr['handle'];
    $salt = sv_search_salt($pdo, $settings);
    $enc = sv_search_token_encrypt($token, $salt);
    if ($enc === '') return [false, 'Could not encrypt the token.'];
    $pdo->prepare("INSERT INTO snap_ap_search_accounts (instance_host, username, token_enc, is_active)
                   VALUES (?,?,?,1)
                   ON DUPLICATE KEY UPDATE username=VALUES(username), token_enc=VALUES(token_enc), is_active=1")
        ->execute([substr($host, 0, 190), substr($username, 0, 190), $enc]);
    return [true, 'Search account added for ' . $host . ($username !== '' ? ' — verified as @' . $username : '') . '.'];
}

function sv_delete_search_account(PDO $pdo, int $id): void {
    $pdo->prepare("DELETE FROM snap_ap_search_accounts WHERE id = ?")->execute([$id]);
}

/** UI-safe list: host/username/id ONLY — never the token. */
function sv_list_search_accounts(PDO $pdo): array {
    try {
        return $pdo->query("SELECT id, instance_host, username, is_active, last_used_at
                            FROM snap_ap_search_accounts ORDER BY instance_host")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { return []; }
}

/** Pick the active account to search through (first active). */
function sv_pick_search_account(PDO $pdo): ?array {
    try {
        $r = $pdo->query("SELECT * FROM snap_ap_search_accounts WHERE is_active = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Exception $e) { return null; }
}

/** Every active piggyback search account. Different instances see different
 *  slices of the network, so search fans out across all of them and merges. */
function sv_active_search_accounts(PDO $pdo): array {
    try {
        $r = $pdo->query("SELECT * FROM snap_ap_search_accounts WHERE is_active = 1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : [];
    } catch (Exception $e) { return []; }
}

/**
 * Spoke → hub search proxy (Option B / hub-proxied piggyback search).
 * When THIS install is a spoke with a connected hub, borrow the hub's
 * authenticated piggyback search instead of storing any OAuth token locally —
 * the token stays on the hub only. Reuses the canonical spoke→hub transport:
 * look up the hub node, present its api_key_remote as a Bearer (cf.
 * core/smackback.php). Returns the hub's mapped result rows, or NULL to signal
 * the caller to fall back to public unauthenticated search (no hub, not a
 * spoke, transport error, or the hub has no active accounts).
 *
 * @param string $kind  'hashtag' or 'query'
 */
function sv_hub_search(PDO $pdo, array $settings, string $kind, string $term, int $limit = 40): ?array {
    if (($settings['multisite_role'] ?? '') === 'hub') return null; // hub uses its own accounts directly
    if (!function_exists('curl_init')) return null;
    $kind = ($kind === 'hashtag') ? 'hashtag' : 'query';
    $term = trim($term);
    if ($term === '') return null;
    try {
        $hub = $pdo->query("SELECT site_url, api_key_remote FROM snap_multisite_nodes WHERE role = 'hub' LIMIT 1")
                   ->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) { $hub = null; }
    if (!$hub || empty($hub['site_url']) || empty($hub['api_key_remote'])) return null;

    $url  = rtrim((string)$hub['site_url'], '/') . '/api.php?route=multisite/search';
    $body = json_encode(['kind' => $kind, 'term' => $term, 'limit' => max(1, min(80, $limit))]);
    // SSRF guard + DNS-rebinding pin, for parity with every other outbound fetch.
    // The hub URL is admin-set, but a compromised/mis-entered row would otherwise
    // become a credentialed SSRF pivot (this POST carries the hub Bearer token).
    // secaudit 033 §3.3.
    $res = sv_resolve_public($url);
    if ($res === null) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE        => $res['pin'],
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $hub['api_key_remote'],
            'User-Agent: SnapSmack-FEDIVERSE/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0'),
        ],
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($resp === false || $code < 200 || $code >= 300) return null;
    if (strlen($resp) > 2097152) return null;
    $doc = json_decode($resp, true);
    // proxied=false → hub has no accounts / fediverse off → fall back to public.
    if (!is_array($doc) || empty($doc['ok']) || empty($doc['proxied'])) return null;
    return (isset($doc['results']) && is_array($doc['results'])) ? $doc['results'] : [];
}

/** Authenticated GET with a Bearer token, SSRF-guarded (pins the vetted IP). */
function sv_authed_get(string $url, string $token): ?array {
    if (!function_exists('curl_init')) return null;
    $res = sv_resolve_public($url);
    if ($res === null) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE        => $res['pin'],
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
            'User-Agent: SnapSmack-FEDIVERSE/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0'),
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false || $code < 200 || $code >= 300) return null;
    if (strlen($body) > 1048576) return null;
    $doc = json_decode($body, true);
    return is_array($doc) ? $doc : null;
}

/**
 * Fan a query out across EVERY active piggyback account's authenticated
 * /api/v2/search and merge the results — different instances index different
 * slices of the network, so more accounts = broader reach. $type = '' (all) |
 * 'accounts' | 'hashtags' | 'statuses'. Returns Pixelfed/Mastodon-shaped
 * ['accounts','hashtags','statuses'], de-duplicated, or null if no account is
 * configured / every call fails. Bounded by a wall-clock budget so a slow or
 * large account set can't tie up the FPM worker.
 */
function sv_authed_search(PDO $pdo, array $settings, string $q, string $type = ''): ?array {
    $q = trim($q);
    if ($q === '') return null;
    $accts = sv_active_search_accounts($pdo);
    if (!$accts) return null;
    $salt   = sv_search_salt($pdo, $settings);
    $params = ['q' => $q, 'resolve' => '1', 'limit' => '20'];
    if (in_array($type, ['accounts', 'hashtags', 'statuses'], true)) $params['type'] = $type;
    $qs = http_build_query($params);
    $deadline = microtime(true) + 20.0;
    $acc_out = []; $tag_out = []; $st_out = []; $got = false;
    foreach ($accts as $acct) {
        if (microtime(true) > $deadline) break;
        $token = sv_search_token_decrypt((string)$acct['token_enc'], $salt);
        if ($token === '') continue;
        $host = preg_replace('/[^a-z0-9.\-]/i', '', (string)$acct['instance_host']);
        if ($host === '') continue;
        $doc = sv_authed_get('https://' . $host . '/api/v2/search?' . $qs, $token);
        if (!is_array($doc)) continue;
        $got = true;
        try { $pdo->prepare("UPDATE snap_ap_search_accounts SET last_used_at = NOW() WHERE id = ?")->execute([(int)$acct['id']]); } catch (Exception $e) {}
        foreach (($doc['accounts'] ?? []) as $a) { if (is_array($a)) { $k = strtolower((string)($a['acct'] ?? ($a['id'] ?? ''))); if ($k !== '' && !isset($acc_out[$k])) $acc_out[$k] = $a; } }
        foreach (($doc['hashtags'] ?? []) as $h) { if (is_array($h)) { $k = strtolower((string)($h['name'] ?? '')); if ($k !== '' && !isset($tag_out[$k])) $tag_out[$k] = $h; } }
        foreach (($doc['statuses'] ?? []) as $s) { if (is_array($s)) { $k = (string)($s['uri'] ?? ($s['url'] ?? ($s['id'] ?? ''))); if ($k !== '' && !isset($st_out[$k])) $st_out[$k] = $s; } }
    }
    if (!$got) return null;
    return [
        'accounts' => array_values($acc_out),
        'hashtags' => array_values($tag_out),
        'statuses' => array_values($st_out),
    ];
}

// ─── HTTP Signatures (draft-cavage — Mastodon dialect) ──────────────────────

/** Parse the Signature header into its key="value" params. */
/**
 * Compact fingerprint of the current request's signature-related headers, for
 * the inbox log's REJECTED lines (0.7.612D "SHOW YOUR PAPERS"). Names the
 * scheme the sender used so an unparseable signature stops being a mystery:
 * a present Signature-Input header = RFC-9421 (modern Mastodon), which our
 * draft-cavage parser cannot read yet. Truncated; header metadata only —
 * signatures are public request data, never body content.
 */
function sv_sig_shape(): string {
    $sig   = sv_request_header('signature');
    $inp   = sv_request_header('signature-input');
    $cdig  = sv_request_header('content-digest');
    $dig   = sv_request_header('digest');
    $ua    = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    return ' [shape: sig=' . ($sig === '' ? 'absent' : '"' . mb_substr($sig, 0, 60) . '"')
         . '; 9421-input=' . ($inp === '' ? 'no' : '"' . mb_substr($inp, 0, 80) . '"')
         . '; content-digest=' . ($cdig !== '' ? 'yes' : 'no')
         . '; digest=' . ($dig !== '' ? 'yes' : 'no')
         . '; ua=' . mb_substr($ua, 0, 60) . ']';
}

function sv_parse_signature_header(string $header): array {
    $out = [];
    foreach (preg_split('/\s*,\s*/', trim($header)) as $part) {
        if (preg_match('/^(\w+)="(.*)"$/s', $part, $m)) $out[strtolower($m[1])] = $m[2];
    }
    return $out;
}

// ─── RFC-9421 HTTP Message Signatures (0.7.618D "NEW DIALECT") ────────────────
// Modern Mastodon (4.4+/4.7+) signs inbox POSTs with RFC-9421 instead of the
// old draft-cavage scheme, e.g.
//   Signature-Input: sig1=("@method" "@target-uri" "content-digest");created=..;keyid=".."
//   Signature:       sig1=:<base64>:
//   Content-Digest:  sha-256=:<base64>:
// Our cavage-only verifier 401'd every one of them — the door was shut on
// mainline Mastodon. These helpers add the 9421 path (RSA/rsa-v1_5-sha256, the
// live case; Ed25519 deferred until a real sender is observed, per Codex §4).

/** Parse a Signature-Input value into label, covered components, and params.
 *  `params_raw` is the exact value after "<label>=" — it IS the @signature-params
 *  line, so it must be preserved byte-for-byte (order + spacing included). */
function sv_9421_parse_input(string $header): ?array {
    $header = trim($header);
    if (!preg_match('/^([A-Za-z0-9_-]+)=\(/', $header, $lm)) return null;
    $label      = $lm[1];
    $params_raw = ltrim(substr($header, strlen($label) + 1)); // "(...)...;keyid=.."
    if (!preg_match('/^\((.*?)\)(.*)$/s', $params_raw, $m)) return null;
    $covered = [];
    foreach (preg_split('/\s+/', trim($m[1])) as $c) {
        $c = trim($c);
        if ($c !== '') $covered[] = trim($c, '"');
    }
    $params = [];
    if (preg_match_all('/;\s*([A-Za-z0-9_-]+)=("([^"]*)"|[^;]+)/', $m[2], $pm, PREG_SET_ORDER)) {
        foreach ($pm as $p) {
            $params[strtolower($p[1])] = ($p[2] !== '' && $p[2][0] === '"') ? $p[3] : trim($p[2]);
        }
    }
    return ['label' => $label, 'covered' => $covered, 'params_raw' => $params_raw, 'params' => $params];
}

/** Extract the raw signature bytes for `$label` from a Signature header
 *  (`sig1=:<base64>:`). Returns '' if not present. */
function sv_9421_parse_signature(string $header, string $label): string {
    if (preg_match('/(?:^|,)\s*' . preg_quote($label, '/') . '=:([^:]*):/', trim($header), $m)) {
        $raw = base64_decode($m[1], true);
        return $raw === false ? '' : $raw;
    }
    return '';
}

/** Build the RFC-9421 signature base for the covered components, given the
 *  scheme+authority to reconstruct derived (@) components. Returns null if a
 *  covered *header* component is absent from the request. */
function sv_9421_build_base(array $covered, string $sig_params_value, string $scheme, string $authority): ?string {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'POST');
    $uri    = $_SERVER['REQUEST_URI'] ?? '/';
    $path   = parse_url($uri, PHP_URL_PATH) ?: $uri;
    $query  = parse_url($uri, PHP_URL_QUERY);
    $lines  = [];
    foreach ($covered as $c) {
        $name = strtolower($c);
        switch ($name) {
            case '@method':         $v = $method; break;
            case '@target-uri':     $v = $scheme . '://' . $authority . $uri; break;
            case '@authority':      $v = strtolower($authority); break;
            case '@scheme':         $v = $scheme; break;
            case '@path':           $v = $path; break;
            case '@query':          $v = '?' . ($query ?? ''); break;
            case '@request-target': $v = strtolower($method) . ' ' . $uri; break;
            default:
                $hv = sv_request_header($name);
                if ($hv === '') return null;     // a signed header we don't have → can't verify
                $v = trim($hv);
                break;
        }
        $lines[] = '"' . $name . '": ' . $v;
    }
    $lines[] = '"@signature-params": ' . $sig_params_value;
    return implode("\n", $lines);
}

/** Pure RFC-9421 verification (NO network): given the raw body and the signer's
 *  publicKeyPem, verify Content-Digest binds the body, created/expires are in
 *  window, the required components are signed, and the signature matches the
 *  base. $reject logs the specific failure. Returns true on success. */
function sv_9421_verify_core(string $raw_body, string $pem, callable $reject): bool {
    if (!function_exists('openssl_verify')) { $reject('RFC-9421: openssl unavailable'); return false; }
    $inp   = sv_request_header('signature-input');
    $sig_h = sv_request_header('signature');
    if ($inp === '' || $sig_h === '') { $reject('RFC-9421: missing Signature-Input/Signature'); return false; }
    $parsed = sv_9421_parse_input($inp);
    if (!$parsed) { $reject('RFC-9421: unparseable Signature-Input'); return false; }
    $covered = array_map('strtolower', $parsed['covered']);

    // The body and the request line MUST be signed, or an attacker could swap
    // either without breaking the signature.
    if (!in_array('content-digest', $covered, true)) { $reject('RFC-9421: content-digest not signed'); return false; }
    if (!in_array('@method', $covered, true) || !in_array('@target-uri', $covered, true)) {
        $reject('RFC-9421: @method/@target-uri not signed'); return false;
    }
    // Content-Digest must match the body (sha-256=:base64:).
    $cd = sv_request_header('content-digest');
    if ($cd === '' || !preg_match('/sha-256=:([^:]+):/i', $cd, $dm)) { $reject('RFC-9421: no sha-256 Content-Digest'); return false; }
    if (!hash_equals(base64_encode(hash('sha256', $raw_body, true)), trim($dm[1]))) {
        $reject('RFC-9421: Content-Digest != body'); return false;
    }
    // Freshness (replay guard) — created within ±1h, expires not passed.
    $now = time();
    $created = isset($parsed['params']['created']) ? (int)$parsed['params']['created'] : 0;
    if ($created <= 0) { $reject('RFC-9421: no created param'); return false; }
    if (abs($now - $created) > 3600) { $reject('RFC-9421: created outside ±1h'); return false; }
    if (isset($parsed['params']['expires']) && (int)$parsed['params']['expires'] < $now) { $reject('RFC-9421: signature expired'); return false; }

    $sig_bytes = sv_9421_parse_signature($sig_h, $parsed['label']);
    if ($sig_bytes === '') { $reject('RFC-9421: no signature bytes for ' . $parsed['label']); return false; }
    $pub = openssl_pkey_get_public($pem);
    if ($pub === false) { $reject('RFC-9421: bad publicKeyPem'); return false; }

    // Reconstruct @target-uri/@authority the way the SENDER saw it. Behind a
    // proxy/CDN the public host+scheme differ from the origin's $_SERVER, so try
    // the plausible forms and accept the first that verifies — each is still
    // fully bound to key + body (Content-Digest) + freshness.
    $auth_cands   = array_values(array_unique(array_filter([
        (string)($_SERVER['HTTP_HOST'] ?? ''),
        sv_request_header('x-forwarded-host'),
    ])));
    if (!$auth_cands) $auth_cands = [''];
    foreach ($auth_cands as $auth) {
        foreach (['https', 'http'] as $sch) {
            $base = sv_9421_build_base($parsed['covered'], $parsed['params_raw'], $sch, $auth);
            if ($base === null) continue;
            if (openssl_verify($base, $sig_bytes, $pub, OPENSSL_ALGO_SHA256) === 1) return true;
        }
    }
    $reject('RFC-9421: verify=0 (signature/base/key mismatch)');
    return false;
}

/** Full RFC-9421 inbox verification: parse keyId, fetch the signer actor, apply
 *  the SAME actor↔key origin binding as the cavage path (SECAUDIT 047), then
 *  verify. Returns the actor doc on success, null (logged) on failure. */
function sv_verify_signature_9421(string $raw_body): ?array {
    $reject = function (string $why): void {
        error_log('FEDIVERSE sig: REJECT — ' . $why);
        sv_last_sig_reject($why);
    };
    $inp = sv_9421_parse_input(sv_request_header('signature-input'));
    if (!$inp || empty($inp['params']['keyid'])) { $reject('RFC-9421: no keyid' . sv_sig_shape()); return null; }
    $keyid     = (string)$inp['params']['keyid'];
    $actor_url = preg_replace('/#.*$/', '', $keyid);
    $actor     = sv_fetch_ap($actor_url);
    if (!$actor) {
        $fe = function_exists('sv_last_fetch_error') ? sv_last_fetch_error() : '';
        $reject('RFC-9421: could not fetch signer actor: ' . $actor_url . ($fe !== '' ? ' — ' . $fe : ''));
        return null;
    }
    $pem = $actor['publicKey']['publicKeyPem'] ?? '';
    if ($pem === '') { $reject('RFC-9421: signer actor has no publicKeyPem'); return null; }
    // SS-2205 (Sean, 29 Dec 2026: "do whatever is the most secure choice"):
    // the key must belong to the actor document that serves it, the same
    // check the cavage path makes. This path lacked it.
    $owner = $actor['publicKey']['owner'] ?? ($actor['id'] ?? '');
    if ($owner !== ($actor['id'] ?? '')) { $reject('RFC-9421: publicKey.owner != actor.id'); return null; }
    // SECAUDIT 047 — bind key origin to actor id origin (same as cavage path).
    $actor_id   = (string)($actor['id'] ?? '');
    $key_id     = (string)($actor['publicKey']['id'] ?? '');
    $key_host   = strtolower((string)parse_url($actor_url, PHP_URL_HOST));
    $actor_host = strtolower((string)parse_url($actor_id, PHP_URL_HOST));
    if ($actor_id === '' || $key_host === '' || $actor_host === '' || $key_host !== $actor_host) {
        $reject('RFC-9421: keyId origin != actor id origin'); return null;
    }
    if ($key_id !== '' && $key_id !== $keyid) { $reject('RFC-9421: actor publicKey.id != keyId'); return null; }

    return sv_9421_verify_core($raw_body, $pem, $reject) ? $actor : null;
}

/** Request header value by lowercase name, from $_SERVER. */
function sv_request_header(string $name): string {
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key])) return $_SERVER[$key];
    if ($name === 'content-type' && isset($_SERVER['CONTENT_TYPE']))     return $_SERVER['CONTENT_TYPE'];
    if ($name === 'content-length' && isset($_SERVER['CONTENT_LENGTH'])) return $_SERVER['CONTENT_LENGTH'];
    return '';
}

/**
 * Verify the inbound inbox POST: Digest matches the body, Date is within
 * ±1h, and the draft-cavage signature checks out against the publicKeyPem
 * of the actor named by keyId. Returns the remote ACTOR DOCUMENT on
 * success, null on any failure. The caller must additionally confirm the
 * actor id matches the activity's actor field.
 */
/** The reason the last sv_verify_signature() call rejected (or '' on success /
 *  no attempt). Lets the inbox endpoint show the SPECIFIC cause on the
 *  Interactions log — "digest mismatch" vs "could not fetch signer" vs "Date
 *  outside window" is the whole diagnosis — instead of a generic failure line. */
function sv_last_sig_reject(?string $set = null): string {
    static $reason = '';
    if ($set !== null) $reason = $set;
    return $reason;
}

function sv_verify_signature(string $raw_body): ?array {
    // Diagnostic: logs the exact rejection reason to the PHP error log with a
    // greppable prefix ("FEDIVERSE sig:") AND stashes it via sv_last_sig_reject()
    // so the on-screen inbox log can name the specific check that failed.
    sv_last_sig_reject('');   // reset for this attempt
    $reject = function (string $why): void {
        error_log('FEDIVERSE sig: REJECT — ' . $why);
        sv_last_sig_reject($why);
    };

    // RFC-9421 senders (modern Mastodon) carry a Signature-Input header and a
    // structured `sig1=:...:` Signature — a different scheme from draft-cavage.
    // Route them to the 9421 verifier (0.7.618D). Everything below stays the
    // cavage path, untouched, for the many instances still on the old scheme.
    if (sv_request_header('signature-input') !== '') {
        return sv_verify_signature_9421($raw_body);
    }

    $sig_header = sv_request_header('signature');
    if ($sig_header === '') { $reject('no Signature header' . sv_sig_shape()); return null; }
    $sig = sv_parse_signature_header($sig_header);
    if (empty($sig['keyid']) || empty($sig['signature']) || empty($sig['headers'])) {
        // 0.7.612D "SHOW YOUR PAPERS": the reject line carries a compact
        // fingerprint of the request's auth headers, so the inbox log tells us
        // exactly WHICH signature scheme the sender used (modern RFC-9421
        // senders land here — our parser only speaks draft-cavage). This is
        // the evidence the 9421 verifier build needs; all public metadata.
        $reject('Signature header missing keyId/signature/headers' . sv_sig_shape()); return null;
    }

    // Digest: required for POSTs; must match the raw body. Compare case-
    // insensitively on the algorithm token (SHA-256 vs sha-256) — only the
    // base64 payload is security-relevant and must match exactly.
    $digest_hdr = trim(sv_request_header('digest'));
    if ($digest_hdr === '') { $reject('no Digest header'); return null; }
    $want_b64 = base64_encode(hash('sha256', $raw_body, true));
    $got_b64  = preg_replace('/^sha-256=/i', '', $digest_hdr);
    if (!hash_equals($want_b64, $got_b64)) {
        $reject('digest mismatch (body hash != Digest header)'); return null;
    }

    // Date: within ±1 hour (replay guard).
    $date_hdr = sv_request_header('date');
    if ($date_hdr === '') { $reject('no Date header'); return null; }
    $ts = strtotime($date_hdr);
    if ($ts === false || abs(time() - $ts) > 3600) { $reject('Date outside ±1h window'); return null; }

    // Rebuild the signing string from the signed-header list. Require the
    // Require the timestamp itself to be signed. Merely checking an unsigned
    // Date lets an attacker replay a captured request forever while replacing
    // Date with a fresh value.
    $signed_names = preg_split('/\s+/', strtolower(trim($sig['headers'])));
    if (!in_array('(request-target)', $signed_names, true)
        || !in_array('digest', $signed_names, true)
        || !in_array('date', $signed_names, true)) {
        $reject('signed headers missing (request-target), digest, or date: ' . implode(' ', $signed_names)); return null;
    }
    // Assemble the signed header lines. (request-target) is deferred: it has two
    // legitimate constructions (below) and we resolve it per candidate.
    $fixed_lines = [];
    foreach ($signed_names as $name) {
        if ($name === '(request-target)') {
            $fixed_lines[] = null; // placeholder — filled per candidate below
        } elseif ($name === 'host') {
            $fixed_lines[] = 'host: ' . ($_SERVER['HTTP_HOST'] ?? '');
        } else {
            $fixed_lines[] = $name . ': ' . sv_request_header($name);
        }
    }

    // (request-target) has two legitimate forms in the wild. The draft-cavage
    // spec includes the full request path WITH its query string; Pixelfed (and
    // some others) sign the PATH ONLY, dropping the query. Our inbox URL carries
    // a ?ap=inbox routing param, so a query-dropping signer builds a different
    // string than the naive full-URI one — this is what made every Pixelfed
    // Follow 401 (confirmed: only the path-only form verifies). Accept BOTH.
    // Each is still cryptographically bound to the same key, the same body (via
    // Digest, already checked) and the same ±1h Date window, so tolerating the
    // two constructions costs no security.
    $method = strtolower($_SERVER['REQUEST_METHOD'] ?? 'post');
    $uri     = $_SERVER['REQUEST_URI'] ?? '/';
    $path    = parse_url($uri, PHP_URL_PATH) ?: $uri;
    $rt_candidates = array_values(array_unique([
        $method . ' ' . $uri,   // standards-strict: path + query
        $method . ' ' . $path,  // Pixelfed & friends: path only
    ]));
    $build = function (string $rt) use ($fixed_lines): string {
        $lines = $fixed_lines;
        foreach ($lines as $i => $l) {
            if ($l === null) { $lines[$i] = '(request-target): ' . $rt; }
        }
        return implode("\n", $lines);
    };

    // Fetch the key owner's actor document (keyId minus fragment).
    $actor_url = preg_replace('/#.*$/', '', $sig['keyid']);
    $actor = sv_fetch_ap($actor_url);
    if (!$actor) {
        $fe = function_exists('sv_last_fetch_error') ? sv_last_fetch_error() : '';
        $reject('could not fetch signer actor: ' . $actor_url . ($fe !== '' ? ' — ' . $fe : ''));
        return null;
    }
    $pem = $actor['publicKey']['publicKeyPem'] ?? '';
    if ($pem === '') { $reject('signer actor has no publicKeyPem'); return null; }
    // The key must belong to the actor document that serves it.
    $owner = $actor['publicKey']['owner'] ?? ($actor['id'] ?? '');
    if ($owner !== ($actor['id'] ?? '')) { $reject('publicKey.owner != actor.id'); return null; }

    // SECAUDIT 047 — bind the signing key to the actor it claims to be.
    // Without this, an attacker hosts an actor document at evil.example whose
    // "id" claims to be https://good.instance/users/alice, signs the request
    // with their OWN key, and sv_handle_inbox() (which only checks
    // activity.actor === actor.id, both attacker-set) then treats the activity
    // as coming from alice@good.instance => full actor spoofing / federation
    // takeover. Require the fetched keyId and the actor id to share an origin,
    // and — when the actor declares a key id — require it to equal the keyId
    // the signature was made with. In standard ActivityPub an actor and its key
    // always live on the same origin, so this rejects only the spoofing case.
    $actor_id   = (string)($actor['id'] ?? '');
    $key_id     = (string)($actor['publicKey']['id'] ?? '');
    $key_host   = strtolower((string)parse_url($actor_url, PHP_URL_HOST));
    $actor_host = strtolower((string)parse_url($actor_id, PHP_URL_HOST));
    if ($actor_id === '' || $key_host === '' || $actor_host === '' || $key_host !== $actor_host) {
        $reject('keyId origin does not match actor id origin'); return null;
    }
    if ($key_id !== '' && $key_id !== (string)$sig['keyid']) {
        $reject('actor publicKey.id != signature keyId'); return null;
    }

    $pubkey = openssl_pkey_get_public($pem);
    if ($pubkey === false) { $reject('openssl could not parse publicKeyPem'); return null; }
    $sig_bytes = base64_decode($sig['signature']);

    // Verify against each (request-target) form; accept on the first that matches.
    $signing_string = $build($rt_candidates[0]);
    $ok = 0;
    foreach ($rt_candidates as $rt) {
        if (openssl_verify($build($rt), $sig_bytes, $pubkey, OPENSSL_ALGO_SHA256) === 1) {
            $ok = 1; $signing_string = $build($rt); break;
        }
    }
    if ($ok !== 1) {
        // verify=0 for every form = signature doesn't match string+key.
        error_log('FEDIVERSE sig: verify=0'
            . ' openssl_err=' . (openssl_error_string() ?: 'none')
            . ' sig_bytes=' . strlen((string)$sig_bytes)
            . ' keyId=' . $sig['keyid']
            . ' fetched_actor=' . ($actor['id'] ?? '?')
            . ' pem_fp=' . substr(hash('sha256', $pem), 0, 16));
        foreach ($rt_candidates as $rt) {
            error_log('FEDIVERSE sig: tried [' . str_replace("\n", ' ⏎ ', $build($rt)) . ']');
        }
        error_log('FEDIVERSE sig: raw Signature header = [' . sv_request_header('signature') . ']');
        $reject('openssl_verify failed for all request-target forms. Signed: ' . implode(' ', $signed_names));
        return null;
    }
    return $actor;
}

/**
 * Signed headers for an outbound POST of $body to $url. Signs
 * (request-target) host date digest content-type with our private key.
 * Returns a curl-ready header array, or null without a key.
 */
function sv_signed_headers(array $settings, string $url, string $body): ?array {
    $priv = $settings['fediverse_private_key'] ?? '';
    if ($priv === '') return null;
    $pkey = openssl_pkey_get_private($priv);
    if ($pkey === false) return null;

    $p      = parse_url($url);
    $host   = $p['host'] ?? '';
    $path   = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    $date   = gmdate('D, d M Y H:i:s') . ' GMT';
    $digest = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
    $ctype  = 'application/activity+json';

    $signing_string = "(request-target): post {$path}\n"
                    . "host: {$host}\n"
                    . "date: {$date}\n"
                    . "digest: {$digest}\n"
                    . "content-type: {$ctype}";
    if (!openssl_sign($signing_string, $raw_sig, $pkey, OPENSSL_ALGO_SHA256)) return null;

    $sig_header = 'keyId="' . sv_key_id($settings) . '",'
                . 'algorithm="rsa-sha256",'
                . 'headers="(request-target) host date digest content-type",'
                . 'signature="' . base64_encode($raw_sig) . '"';
    return [
        'Host: ' . $host,
        'Date: ' . $date,
        'Digest: ' . $digest,
        'Content-Type: ' . $ctype,
        'Signature: ' . $sig_header,
        'Accept: application/activity+json',
        'User-Agent: SnapSmack-FEDIVERSE/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0'),
    ];
}

/**
 * Signed GET headers (draft-cavage) for authorized-fetch instances that refuse
 * unsigned object/actor fetches. Same key + keyId as the POST path; signs
 * `(request-target) host date` only — a GET has no body, so no digest or
 * content-type. Returns null when no key is configured (caller falls back to an
 * unsigned GET, unchanged behaviour).
 */
function sv_signed_get_headers(array $settings, string $url): ?array {
    $priv = $settings['fediverse_private_key'] ?? '';
    if ($priv === '') return null;
    $pkey = openssl_pkey_get_private($priv);
    if ($pkey === false) return null;

    $p    = parse_url($url);
    $host = $p['host'] ?? '';
    $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    $date = gmdate('D, d M Y H:i:s') . ' GMT';

    $signing_string = "(request-target): get {$path}\n"
                    . "host: {$host}\n"
                    . "date: {$date}";
    if (!openssl_sign($signing_string, $raw_sig, $pkey, OPENSSL_ALGO_SHA256)) return null;

    $sig_header = 'keyId="' . sv_key_id($settings) . '",'
                . 'algorithm="rsa-sha256",'
                . 'headers="(request-target) host date",'
                . 'signature="' . base64_encode($raw_sig) . '"';
    return [
        'Host: ' . $host,
        'Date: ' . $date,
        'Signature: ' . $sig_header,
        'Accept: application/activity+json, application/ld+json',
        'User-Agent: SnapSmack-FEDIVERSE/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0'),
    ];
}

/** POST a signed activity to a remote inbox. Returns [bool ok, string info]. */
function sv_deliver(array $settings, string $inbox_url, string $activity_json): array {
    if (!function_exists('curl_init')) return [false, 'curl missing'];
    $res = sv_resolve_public($inbox_url);
    if ($res === null) return [false, 'inbox url not public'];
    $headers = sv_signed_headers($settings, $inbox_url, $activity_json);
    if ($headers === null) return [false, 'no signing key'];

    $ch = curl_init($inbox_url);
    // Capture Retry-After on a 429 so the caller can back the whole HOST off for
    // exactly as long as the receiver asked, instead of hammering it row by row.
    $retry_after = 0;
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $activity_json,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE        => $res['pin'], // pin the vetted IP — DNS-rebinding guard
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$retry_after) {
            if (stripos($h, 'retry-after:') === 0) {
                $v = trim(substr($h, strlen('retry-after:')));
                if (is_numeric($v)) $retry_after = (int)$v;
                elseif (($t = strtotime($v)) !== false) $retry_after = max(0, $t - time());
            }
            return strlen($h);
        },
    ]);
    $body  = curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err   = curl_error($ch);
    if ($code >= 200 && $code < 300) {
        // A real AP inbox ACKs a POST with an empty/tiny body (200/202). A full
        // HTML page back means the activity landed on a WEB PAGE — a stale or
        // legacy inbox URL (e.g. /?ap=inbox renders the homepage with 200) that
        // swallows the post while the queue reports "delivered". Count it as a
        // failure so it shows on the Delivery Log instead of green silence, and
        // so sv_process_deliveries can self-heal the stored inbox URL.
        if (is_string($body) && strlen($body) > 1024 && stripos($ctype, 'text/html') === 0) {
            return [false, 'not an AP inbox (HTML page answered ' . $code . ') — stale inbox URL, self-repairing'];
        }
        return [true, (string)$code];
    }
    if ($err !== '') return [false, substr($err, 0, 200)];
    // Keep a small, plain-text receiver explanation. A bare "HTTP 500" made
    // fleet-wide receiver failures needlessly opaque in the delivery log.
    $detail = '';
    if (is_string($body) && trim($body) !== '') {
        $detail = trim((string)preg_replace('/\s+/', ' ', strip_tags($body)));
        if ($detail !== '') $detail = ' — ' . substr($detail, 0, 160);
    }
    // Third element = machine-readable meta so the caller can special-case a
    // rate limit (429) without string-sniffing. `retry_after` is seconds the
    // receiver asked us to wait (0 if it did not say).
    return [false, substr('HTTP ' . $code . $detail, 0, 200), ['code' => $code, 'retry_after' => $retry_after]];
}

/**
 * One-shot per installed version: re-resolve EVERY active follower's inbox
 * from their live actor doc (0.7.613D; made genuinely resumable in 0.7.615D
 * per Codex review — the first cut restarted at follower #1 every sweep and
 * could never pass 60). One PAGE per sweep (20 rows, ~20s time budget), a
 * cursor stored per version advances even when an actor fetch fails, and the
 * done-stamp is written only when a page comes back empty. Runs AFTER the
 * delivery drain, so it can never starve the queue. Never deactivates anyone.
 */
function sv_repair_follower_inboxes_once(PDO $pdo, array $settings): void {
    try {
        $ver   = defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0';
        $stamp = (string)($settings['fedi_inbox_repair_done'] ?? '');
        if ($stamp === $ver) return;
        // Cursor is "<version>:<last_id>" — a stale cursor from a previous
        // version restarts the walk for this one.
        $cursor  = 0;
        $cur_raw = (string)($settings['fedi_inbox_repair_cursor'] ?? '');
        if (preg_match('/^' . preg_quote($ver, '/') . ':(\d+)$/', $cur_raw, $m)) $cursor = (int)$m[1];
        $st = $pdo->prepare(
            "SELECT id, actor_url FROM snap_ap_followers
             WHERE is_active = 1 AND id > ? ORDER BY id ASC LIMIT 20"
        );
        $st->execute([$cursor]);
        $page = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$page) {
            $pdo->prepare(
                "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('fedi_inbox_repair_done', ?)
                 ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
            )->execute([$ver]);
            return;
        }
        $deadline = time() + 20; $repaired = 0;
        foreach ($page as $row) {
            $cursor = (int)$row['id'];          // advance PAST this row even on failure
            if (time() > $deadline) break;      // time budget: rest of page next sweep
            $doc = sv_fetch_ap((string)$row['actor_url']);
            if (!is_array($doc)) continue;
            $inbox  = trim((string)($doc['inbox'] ?? ''));
            $shared = trim((string)($doc['endpoints']['sharedInbox'] ?? ''));
            if ($inbox === '') continue;
            $upd = $pdo->prepare(
                "UPDATE snap_ap_followers SET inbox_url = ?, shared_inbox_url = ?
                 WHERE id = ? AND (inbox_url <> ? OR NOT (shared_inbox_url <=> ?))"
            );
            $upd->execute([$inbox, $shared !== '' ? $shared : null, (int)$row['id'],
                           $inbox, $shared !== '' ? $shared : null]);
            if ($upd->rowCount() > 0) $repaired++;
        }
        $pdo->prepare(
            "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('fedi_inbox_repair_cursor', ?)
             ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
        )->execute([$ver . ':' . $cursor]);
        if ($repaired > 0) error_log("FEDIVERSE inbox repair: rewrote {$repaired} follower delivery address(es)");
    } catch (Throwable $e) { /* repair must never break the sweep */ }
}

/**
 * One-shot per installed version: sweep away STALE inbox self-bans the pre-666D
 * limiter inflicted (reason 'auto:fediverse_inbox'). That reason is RETIRED —
 * 666D+ never creates it — so every such row is provably stale and safe to drop.
 * A genuine outside flooder is NOT set loose: 666D's inbox limiter re-throttles
 * with 429s instead of banning. Scoped strictly to the retired reason, so real
 * bans (auto:probe, auth) are never touched.
 *
 * This is the SECONDARY sweep. The primary, immediate clear lives in
 * sv_inbox_rate_ok(): it drops the same retired-reason ban on contact, needing no
 * cron, no DNS, no roster — the 0.7.667D/668D roster+DNS scoping failed exactly
 * there (a dormant spoke never ran the cron; the fleet's domains resolve to IPv6
 * while the ban was on the internal IPv4). Reason-scoped blanket delete has no
 * such dependency. Best-effort; never breaks the sweep.
 */
function sv_heal_stale_inbox_bans_once(PDO $pdo, array $settings): void {
    try {
        $ver = defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0';
        if ((string)($settings['fedi_inbox_ban_heal_done'] ?? '') === $ver) return;
        $n = $pdo->exec("DELETE FROM snap_ip_bans WHERE reason = 'auto:fediverse_inbox'");
        if ($n) error_log("FEDIVERSE: cleared " . (int)$n . " stale auto:fediverse_inbox self-ban(s).");
        sv_set_setting($pdo, $settings, 'fedi_inbox_ban_heal_done', $ver);
    } catch (Throwable $e) { /* the healer must never break the sweep */ }
}

/**
 * Re-resolve a follower's inbox from their LIVE actor doc after a queued
 * delivery bounced off a web page (a stale/legacy inbox URL captured at
 * Follow time, before the sender's blog advertised path-style endpoints).
 * Updates the follower row and returns the fresh delivery inbox using the
 * same sharedInbox-first preference as sv_follower_inboxes(), or null when
 * nothing could be repaired (unknown URL, actor unreachable).
 */
function sv_refresh_follower_inbox(PDO $pdo, string $bad_url): ?string {
    try {
        $st = $pdo->prepare(
            "SELECT actor_url FROM snap_ap_followers WHERE inbox_url = ? OR shared_inbox_url = ? LIMIT 1"
        );
        $st->execute([$bad_url, $bad_url]);
        $actor = (string)$st->fetchColumn();
        if ($actor === '') {
            // An earlier queue row may have already repaired the follower row,
            // erasing the stale URL match. Fall back to the host: any follower
            // whose actor lives on the bad URL's domain shares its inbox doc.
            $host = parse_url($bad_url, PHP_URL_HOST) ?: '';
            if ($host === '') return null;
            $st = $pdo->prepare(
                "SELECT actor_url FROM snap_ap_followers
                 WHERE actor_url LIKE ? AND is_active = 1 LIMIT 1"
            );
            $st->execute(['https://' . $host . '/%']);
            $actor = (string)$st->fetchColumn();
            if ($actor === '') return null;
        }
        $doc = sv_fetch_ap($actor);
        if (!is_array($doc)) return null;
        $inbox  = trim((string)($doc['inbox'] ?? ''));
        $shared = trim((string)($doc['endpoints']['sharedInbox'] ?? ''));
        if ($inbox === '') return null;
        $pdo->prepare(
            "UPDATE snap_ap_followers SET inbox_url = ?, shared_inbox_url = ? WHERE actor_url = ?"
        )->execute([$inbox, $shared !== '' ? $shared : null, $actor]);
        return $shared !== '' ? $shared : $inbox;
    } catch (Throwable $e) { return null; }
}

// ─── Delivery queue ──────────────────────────────────────────────────────────

/** Queue one activity JSON for a remote inbox and return its queue id. */
/**
 * The duplicate-delivery tripwire (Sean's order, 2026-11-20).
 *
 * A DETECTOR, NOT A FILTER. It never blocks a send. SS-1481 #10 found the relay
 * re-delivering already-sent posts every ten minutes, and the reason it went
 * unnoticed for so long is that nothing anywhere counted a second delivery of
 * the same object to the same inbox. A successful queue row is DELETED, so the
 * queue itself cannot answer "have we sent this before".
 *
 * So a small record of (object, inbox) pairs is kept, with a 7-day TTL matching
 * the recovery window, and the delivery worker asks it before each send. A hit
 * logs a warning naming the object, the inbox, the activity type and the caller,
 * and increments a counter the admin can show. Above zero means something is
 * re-sending, which is a bug worth finding rather than a condition to suppress.
 *
 * WHY NOT BLOCK IN v1: a filter that is wrong refuses a legitimate re-send --
 * and legitimate re-sends exist, which is why sv_queue_delivery's comment says
 * "a later deliberate re-send remains possible after the prior send lands". A
 * detector that is wrong costs a log line. Blocking can come after the counter
 * has sat at zero for a while and we know what trips it.
 */
function sv_delivery_tripwire_table(PDO $pdo): bool {
    // Cached PER PROCESS, not per connection. A web request has one handle, so
    // this is one CREATE TABLE IF NOT EXISTS per request instead of one per
    // send. Only a test driving two handles in one process sees the
    // difference, and it is noted here so that surprise costs a minute rather
    // than an hour.
    static $ready = null;
    if ($ready !== null) return $ready;
    // Declared in database/schema/snapsmack_canonical.sql as well, which is
    // where a new table belongs (Codex's review finding 6). This runtime CREATE
    // is not a substitute for that: where it cannot run, the detector switches
    // itself off, and a canonical declaration is what makes a fresh install
    // carry the table without depending on a send path to make it.
    $create = "CREATE TABLE IF NOT EXISTS `snap_ap_delivered` (
            `activity_key` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
            `inbox_url`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
            `object_id`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
            `delivered_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_ap_delivered` (`activity_key`(170), `inbox_url`(170)),
            KEY `idx_ap_delivered_at` (`delivered_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    try {
        $pdo->exec($create);
        // A table from this tripwire's FIRST shape (keyed on object+inbox, no
        // activity_key) is dropped and rebuilt rather than migrated. It holds
        // at most seven days of detector bookkeeping, nothing a site needs, and
        // a half-migrated unique key would make the detector answer wrongly.
        $cols = $pdo->query("SHOW COLUMNS FROM `snap_ap_delivered` LIKE 'activity_key'");
        if ($cols !== false && $cols->fetch() === false) {
            $pdo->exec("DROP TABLE `snap_ap_delivered`");
            $pdo->exec($create);
        }
        $ready = true;
    } catch (Throwable $e) {
        // A detector must never be the reason a post fails to go out.
        $ready = false;
    }
    return $ready;
}

/**
 * What makes this activity THIS activity, for tripwire purposes.
 *
 * Codex's review finding 5. The tripwire keyed on (object, inbox), so a Create
 * and the Update that followed it, and the relay Announce and the deliberate
 * refresh Announce, all read as the same delivery twice -- and a detector whose
 * non-zero number means nothing gets switched off.
 *
 * Those cases carry DISTINCT activity ids. sc_relay_fanout() builds
 * `#announce-<hash of object>` and sc_relay_refresh() builds
 * `#announce-update-<hash>`. Meanwhile the SS-1481 #10 repeat re-sent the
 * IDENTICAL deterministic id every ten minutes, which is the case this has to
 * keep catching. So the activity id is the right key, and the test that said
 * two Announces of the same post necessarily differ had it backwards.
 *
 * An activity with no id of its own is keyed by a hash of its JSON, so a
 * repeat of the same bytes is still a repeat.
 */
function sv_activity_identity(string $activity_json): string {
    $a = json_decode($activity_json, true);
    if (!is_array($a)) return '';
    $id = trim((string)($a['id'] ?? ''));
    return $id !== '' ? $id : 'sha256:' . hash('sha256', $activity_json);
}

/** The object id an activity is about, for tripwire purposes, or ''. */
function sv_activity_subject_id(string $activity_json): string {
    $a = json_decode($activity_json, true);
    if (!is_array($a)) return '';
    $o = $a['object'] ?? null;
    if (is_array($o)) return trim((string)($o['id'] ?? ''));
    if (is_string($o) && $o !== '') return trim($o);
    return trim((string)($a['id'] ?? ''));
}

/**
 * Has this exact object already gone to this exact inbox? Warn and count if so.
 *
 * Called BEFORE the send and never blocks it. Returns true when it tripped,
 * which is what the test asserts on.
 */
function sv_delivery_tripwire_check(PDO $pdo, string $inbox_url, string $activity_json,
                                    string $caller = 'delivery-worker'): bool {
    $activity_key = sv_activity_identity($activity_json);
    $object_id    = sv_activity_subject_id($activity_json);
    if ($activity_key === '' || $inbox_url === '') return false;
    if (!sv_delivery_tripwire_table($pdo)) return false;

    try {
        $q = $pdo->prepare("SELECT 1 FROM snap_ap_delivered
                             WHERE activity_key = ? AND inbox_url = ? LIMIT 1");
        $q->execute([$activity_key, $inbox_url]);
        if (!$q->fetchColumn()) return false;
    } catch (Throwable $e) {
        return false;
    }

    $a = json_decode($activity_json, true);
    $type = is_array($a) ? (string)($a['type'] ?? '?') : '?';
    error_log('SnapSmack DUPLICATE DELIVERY: ' . $type . ' ' . $activity_key
        . ' for object ' . $object_id
        . ' is being sent to ' . $inbox_url . ' again (caller: ' . $caller
        . '). The SAME activity already delivered successfully within the last '
        . '7 days. Not blocked.');

    try {
        $pdo->exec("INSERT INTO snap_settings (setting_key, setting_val)
                    VALUES ('fedi_duplicate_delivery_count', '1')
                    ON DUPLICATE KEY UPDATE setting_val = CAST(setting_val AS UNSIGNED) + 1");
    } catch (Throwable $e) { /* the warning is the signal; the counter is a convenience */ }

    return true;
}

/** Record a SUCCESSFUL delivery, and prune anything past the recovery window. */
function sv_delivery_tripwire_record(PDO $pdo, string $inbox_url, string $activity_json): void {
    $activity_key = sv_activity_identity($activity_json);
    $object_id    = sv_activity_subject_id($activity_json);
    if ($activity_key === '' || $inbox_url === '') return;
    if (!sv_delivery_tripwire_table($pdo)) return;
    try {
        $pdo->prepare("INSERT INTO snap_ap_delivered (activity_key, inbox_url, object_id, delivered_at)
                       VALUES (?, ?, ?, NOW())
                       ON DUPLICATE KEY UPDATE delivered_at = NOW()")
            ->execute([substr($activity_key, 0, 500), substr($inbox_url, 0, 500),
                       substr($object_id, 0, 500)]);
        // Pruned here rather than on a schedule: this table only grows when
        // deliveries happen, so the write path is the right place to bound it.
        // 1-in-50 so a busy fleet is not running a DELETE on every send.
        if (random_int(1, 50) === 1) {
            $pdo->exec("DELETE FROM snap_ap_delivered
                         WHERE delivered_at < DATE_SUB(NOW(), INTERVAL 7 DAY)");
        }
    } catch (Throwable $e) { /* never block a send over bookkeeping */ }
}

/** How many duplicate deliveries the tripwire has seen. For the admin. */
function sv_duplicate_delivery_count(PDO $pdo): int {
    try {
        $q = $pdo->query("SELECT setting_val FROM snap_settings
                           WHERE setting_key = 'fedi_duplicate_delivery_count' LIMIT 1");
        return (int)$q->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function sv_queue_delivery(PDO $pdo, string $inbox_url, string $activity_json, ?string $dedupe_key = null,
                           ?int $priority = null): int {
    // A delivery may be requested by publish, SEED, RE-IMPRINT and a manual
    // retry at nearly the same time.  Keep only one live queue row for the same
    // ActivityPub activity and destination.  Successful rows are deleted, so a
    // later deliberate re-send remains possible after the prior send lands.
    if ($dedupe_key === null) {
        $activity = json_decode($activity_json, true);
        $activity_id = is_array($activity) ? trim((string)($activity['id'] ?? '')) : '';
        $identity = $activity_id !== '' ? $activity_id : hash('sha256', $activity_json);
        $dedupe_key = 'delivery:' . hash('sha256', $inbox_url . "\n" . $identity);
    }
    $activity = isset($activity) && is_array($activity) ? $activity : json_decode($activity_json, true);
    $actor_role = is_array($activity) && str_contains((string)($activity['actor'] ?? ''), '/ap/curator')
        ? 'curator' : 'primary';
    if ($priority === null) {
        $type = is_array($activity) ? (string)($activity['type'] ?? '') : '';
        $priority = in_array($type, ['Accept','Reject','Follow','Undo'], true) ? 0
            : ($type === 'Announce' ? 5 : ($type === 'Update' ? 20 : 10));
    }
    $priority = max(0, min(255, $priority));
    $pdo->prepare("INSERT INTO snap_ap_deliveries
        (inbox_url, activity_json, dedupe_key, actor_role, priority) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            priority = LEAST(priority, VALUES(priority)),
            next_try_at = LEAST(next_try_at, NOW()),
            status = 'queued', attempts = 0, last_error = NULL")
        ->execute([$inbox_url, $activity_json, $dedupe_key, $actor_role, $priority]);
    return (int)$pdo->lastInsertId();
}

/** Base gap in seconds between consecutive POSTS in a paced drain (clamped
 *  1..120, default 10). The breathing room a remote gets to ingest one Note
 *  before the next lands — the cure for out-of-order posts on a burst. */
function sv_delivery_cadence(array $settings): int {
    return max(1, min(120, (int)($settings['fediverse_delivery_cadence_secs'] ?? 10)));
}

/** Extra seconds added per EXTRA carousel layer (clamped 0..30, default 2). A
 *  post with L attachments earns post_gap + layer_gap·(L−1) of settle time
 *  before the next send, so the remote finishes fetching every frame of a fat
 *  stack — the cure for cover-lands-but-stack-doesn't. A single image (L=1)
 *  pays nothing extra. */
function sv_layer_cadence(array $settings): int {
    return max(0, min(30, (int)($settings['fediverse_layer_cadence_secs'] ?? 2)));
}

/** Attachment (carousel layer) count carried by a queued activity's Note, so
 *  the paced drain can size the post-send settle gap. 0 for non-Note activities
 *  (Delete/Follow/Accept/Undo). */
function sv_activity_attachment_count(string $activity_json): int {
    $a   = json_decode($activity_json, true);
    $att = is_array($a) ? ($a['object']['attachment'] ?? null) : null;
    return is_array($att) ? count($att) : 0;
}

/** Normalized RECEIVING HOST for pacing (BUILD-ORDER throughput fix). Pacing is
 *  keyed on the host, NOT the per-actor inbox: two actors on one Pixelfed
 *  instance share that instance's ingestion workers, and the a447d362 in-order
 *  failure was per SERVER. Collapses a shared-inbox URL and every per-actor
 *  inbox on the same host to one key. Falls back to the full URL as its own key
 *  if the host can't be parsed, so a weird inbox still gets its own cooldown. */
function sv_normalize_delivery_host(string $inbox_url): string {
    $h = parse_url($inbox_url, PHP_URL_HOST);
    return (is_string($h) && $h !== '') ? strtolower($h) : $inbox_url;
}

/** Deliver ONE queued row and settle its queue state: DELETE on success, else
 *  backoff (5min · 2^attempts, capped 24h) and discard after 8
 *  tries; self-heal a stale inbox URL on a "not an AP inbox" bounce. Returns
 *  A 429 (rate limit) is treated specially: the receiver is busy, not broken, so
 *  the row is rescheduled after its Retry-After (default 15min) WITHOUT counting
 *  a failed attempt — a rate limit must never march a good post to the parked cliff
 *  — and the returned `cooldown` tells the paced drain to rest that whole host for
 *  the same window instead of poking it row by row. Returns
 *  ['sent'=>bool,'cooldown'=>int secs]. Shared verbatim by both drain paths. */
function sv_finish_delivery_row(PDO $pdo, array $primary_settings, array $row): array {
    $meta = [];
    try {
        $delivery_settings = $primary_settings;
        if (($row['actor_role'] ?? 'primary') === 'curator' && function_exists('sc_curator_settings')) {
            $delivery_settings = sc_curator_settings($pdo, $primary_settings, true);
        }
        // The tripwire asks its question BEFORE the send and never changes the
        // outcome. Sean's order: detect, do not filter.
        sv_delivery_tripwire_check($pdo, (string)$row['inbox_url'],
                                   (string)$row['activity_json'], 'delivery-worker');
        $r    = sv_deliver($delivery_settings, $row['inbox_url'], $row['activity_json']);
        $ok   = (bool)($r[0] ?? false);
        $info = (string)($r[1] ?? '');
        $meta = is_array($r[2] ?? null) ? $r[2] : [];
    } catch (Throwable $e) {
        $ok = false;
        $info = 'delivery worker error: ' . substr($e->getMessage(), 0, 176);
    }
    if ($ok) {
        // Record the SUCCESS before the queue row goes, because the queue row
        // going is precisely why nothing could answer "have we sent this".
        sv_delivery_tripwire_record($pdo, (string)$row['inbox_url'], (string)$row['activity_json']);
        $pdo->prepare("DELETE FROM snap_ap_deliveries WHERE id = ?")->execute([$row['id']]);
        return ['sent' => true, 'cooldown' => 0];
    }
    // Rate limited: reschedule after the receiver's own Retry-After (clamped
    // 1–60min, default 15) and DO NOT increment attempts — a busy receiver must
    // never drop a good post at the week-old cliff. Signal the host cooldown so the
    // paced drain rests this whole host instead of hammering it row by row.
    $is_429 = ((int)($meta['code'] ?? 0) === 429) || strncmp($info, 'HTTP 429', 8) === 0;
    if ($is_429) {
        $ra = (int)($meta['retry_after'] ?? 0);
        $cooldown = $ra > 0 ? max(60, min(3600, $ra)) : 900;
        $pdo->prepare(
            "UPDATE snap_ap_deliveries
             SET last_error=?, next_try_at=DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id=?"
        )->execute([$info, $cooldown, $row['id']]);
        return ['sent' => false, 'cooldown' => $cooldown];
    }
    $attempts = (int)$row['attempts'] + 1;
    // Self-heal a stale inbox URL: the POST landed on a web page, not an AP
    // inbox (see sv_deliver). Re-resolve the follower's live actor doc and
    // rewrite this queue row so the next attempt knocks on the right door.
    if (strpos($info, 'not an AP inbox') === 0) {
        $fresh = sv_refresh_follower_inbox($pdo, (string)$row['inbox_url']);
        if ($fresh !== null && $fresh !== $row['inbox_url']) {
            $pdo->prepare("UPDATE snap_ap_deliveries SET inbox_url = ? WHERE id = ?")
                ->execute([$fresh, $row['id']]);
        }
    }
    // 717D: a delivery is retried for a WEEK from the moment it was queued —
    // 10 min, 20, 40 … then daily — and then dropped. The old rule dropped
    // it after eight tries, which under that backoff was about eighteen
    // hours: a receiver down for a long weekend lost the post for good.
    // Sean, 2026-09-14: "after a week of retrying ditch it." The published
    // source post is untouched either way.
    $queued_age = time() - (int)strtotime((string)($row['created_at'] ?? 'now'));
    if ($queued_age >= 7 * 86400) {
        $pdo->prepare("DELETE FROM snap_ap_deliveries WHERE id=?")->execute([$row['id']]);
    } else {
        $delay = min(300 * (2 ** min($attempts, 9)), 86400);
        $pdo->prepare(
            "UPDATE snap_ap_deliveries
             SET attempts=?, last_error=?, next_try_at=DATE_ADD(NOW(), INTERVAL ? SECOND)
             WHERE id=?"
        )->execute([$attempts, $info, $delay, $row['id']]);
    }
    // Circuit-break this receiving host for a minute. A five-second timeout
    // must not be selected repeatedly while healthy hosts are waiting.
    return ['sent' => false, 'cooldown' => 60];
}

/** Distinct delivery inboxes for all active followers (sharedInbox preferred). */
function sv_follower_inboxes(PDO $pdo): array {
    $rows = $pdo->query(
        "SELECT inbox_url, shared_inbox_url FROM snap_ap_followers WHERE is_active = 1"
    )->fetchAll(PDO::FETCH_ASSOC);
    $inboxes = [];
    foreach ($rows as $r) {
        $u = trim($r['shared_inbox_url'] ?? '') !== '' ? $r['shared_inbox_url'] : $r['inbox_url'];
        if ($u) $inboxes[$u] = true;
    }
    return array_keys($inboxes);
}

/**
 * Active followers whose actor passes the Photo-Challenge testing whitelist.
 * Returns ['inboxes'=>[url,...], 'actors'=>[actor_url,...]] for targeted test
 * boosts that reach only whitelisted test accounts. Uses the direct inbox (not
 * the shared inbox) so a test boost lands on that one account, not a whole host.
 */
function sv_test_whitelist_recipients(PDO $pdo, array $settings): array {
    $inboxes = []; $actors = [];
    if (!function_exists('pc_test_allowed')) return ['inboxes' => [], 'actors' => []];
    $rows = $pdo->query(
        "SELECT actor_url, actor_handle, inbox_url FROM snap_ap_followers WHERE is_active = 1"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $actor = (string)($r['actor_url'] ?? '');
        if ($actor === '' || !pc_test_allowed($settings, $actor, (string)($r['actor_handle'] ?? ''))) continue;
        $inbox = trim((string)($r['inbox_url'] ?? ''));
        if ($inbox === '') continue;
        $inboxes[$inbox] = true;
        $actors[$actor] = true;
    }
    return ['inboxes' => array_keys($inboxes), 'actors' => array_keys($actors)];
}

/**
 * Process due queued deliveries. Success → row deleted; failure → backoff
 * (5min · 2^attempts, capped 24h); dropped a week after it was queued (717D).
 * Returns [sent, failed_now].
 *
 * PACED CADENCE ($cadence_secs > 0): spacing is enforced PER RECEIVING HOST,
 * not globally. Each host ingests one activity — and finishes fetching its
 * media — before the next arrives for THAT host (strict oldest-first within a
 * host, cadence + layer_gap·(layers−1) between its sends so a fat carousel
 * lands whole), while unrelated hosts deliver in parallel. This preserves the
 * a447d362 in-order-carousel protection (which was per SERVER) but lets a
 * backlog for many hosts drain concurrently instead of one-every-10s. The
 * worker idles only when every host with due work is still cooling, and only
 * until the soonest one frees — never past the runtime deadline. Only ever call
 * with a cadence from a detached context (CLI cron or a
 * post-fastcgi_finish_request web tail) — never inline before a response.
 */
function sv_process_deliveries(PDO $pdo, array $settings, int $limit = 30, int $cadence_secs = 0,
                               ?int $first_id = null, ?int $last_id = null,
                               ?string $inbox_url = null, int $max_runtime_secs = 0): array {
    // Pre-687D workers parked terminal failures forever. Retire those legacy
    // corpses before planning a run; only outbound copies are removed. 717D:
    // and anything queued more than a week ago, whatever its state.
    $pdo->exec("DELETE FROM snap_ap_deliveries WHERE status='failed' AND attempts>=8");
    $pdo->exec("DELETE FROM snap_ap_deliveries WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)");
    // A curator action may kick the shared queue. Never let that context sign
    // unrelated primary-actor rows: recover the site's ordinary settings once.
    $primary_settings = $settings;
    if (($settings['_ap_actor_role'] ?? 'primary') === 'curator') {
        $primary_settings = $pdo->query("SELECT setting_key,setting_val FROM snap_settings")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    // next_try_at is a database DATETIME (normally written with NOW()).  Compare
    // it with the database clock too.  Comparing it with PHP's date() made due
    // work disappear whenever PHP and MySQL used different time zones.
    $where = "status = 'queued' AND next_try_at <= NOW()";
    $args  = [];
    if ($first_id !== null) {
        $where .= " AND id >= ?";
        $args[] = $first_id;
    }
    if ($last_id !== null) {
        $where .= " AND id <= ?";
        $args[] = $last_id;
    }
    if ($inbox_url !== null) {
        $where .= " AND inbox_url = ?";
        $args[] = $inbox_url;
    }
    // First attempts go before retries, then service class and FIFO. A failed
    // remote must not keep a new delivery behind its old retry backlog.
    $order_by = "(attempts > 0 OR (last_error IS NOT NULL AND last_error <> '')) ASC, priority ASC, id ASC";
    $deadline = $max_runtime_secs > 0 ? microtime(true) + max(15, $max_runtime_secs) : 0.0;

    // ── UNPACED PATH (cadence_secs <= 0) ────────────────────────────────────
    // Interactive/targeted kicks (inbox handlers, mesh-follow, smack-fediverse).
    // Bounded drain up to $limit in oldest-first order, no per-host cooldown.
    // Behaviour unchanged from before the throughput fix.
    if ($cadence_secs <= 0) {
        $stmt = $pdo->prepare(
            "SELECT * FROM snap_ap_deliveries WHERE {$where}
             ORDER BY {$order_by} LIMIT " . max(1, (int)$limit)
        );
        $stmt->execute($args);
        $sent = 0; $failed = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($deadline > 0 && microtime(true) + 12 >= $deadline) break;
            $r = sv_finish_delivery_row($pdo, $primary_settings, $row);
            if ($r['sent']) $sent++; else $failed++;
        }
        return [$sent, $failed];
    }

    // ── PACED PATH (cadence_secs > 0) ───────────────────────────────────────
    // BUILD-ORDER: Delivery Worker Throughput Fix v1.1.
    // WAS: a global sleep($gap) fired before EVERY send, even across unrelated
    // hosts, so throughput was ~usable_budget/gap (~23/run) no matter the
    // backlog and rows sat hours behind older-due rows for other servers.
    // NOW: pace PER RECEIVING HOST. Each host keeps its original settle gap
    // (cadence + layer_gap·(layers−1)) — preserving the a447d362 in-order
    // carousel protection — while other hosts deliver in parallel. The worker
    // only idles when EVERY host with due work is still cooling, and only until
    // the soonest one frees, never past the deadline.
    $layer_gap = sv_layer_cadence($settings);

    // REFILL/PLAN: fetch lightweight routing fields for ALL currently-due rows,
    // first attempts ahead of retries. No 30-row cap here — every due row enters the working set, so
    // previously-buried rows for idle hosts are reachable this run. activity_json
    // is pulled per row at send time, not held for the whole plan (memory). The
    // 5000 ceiling is a runaway guard, not the governor — the deadline is.
    $plan = $pdo->prepare(
        "SELECT id, inbox_url, priority, attempts, last_error FROM snap_ap_deliveries WHERE {$where}
         ORDER BY {$order_by} LIMIT 5000"
    );
    $plan->execute($args);

    // Per-host service queue. Keep priority beside the id: after splitting the
    // globally ordered plan by host, choosing by id alone would let an ancient
    // backfill on one host jump ahead of a new post or boost on another host.
    $by_host = [];
    foreach ($plan->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $by_host[sv_normalize_delivery_host((string)$p['inbox_url'])][] = [
            'id' => (int)$p['id'],
            'priority' => (int)$p['priority'],
            'retry' => (int)$p['attempts'] > 0 || ($p['last_error'] !== null && $p['last_error'] !== ''),
        ];
    }

    $next_allowed = [];   // host => unix ts (microtime) the host may next receive
    $row_stmt = $pdo->prepare(
        "SELECT * FROM snap_ap_deliveries WHERE id = ? AND status = 'queued'"
    );
    $sent = 0; $failed = 0;

    while (($sent + $failed) < max(1, (int)$limit)) {
        if ($deadline > 0 && microtime(true) + 12 >= $deadline) break;

        // Hosts that STILL have work. A drained host drops out entirely, so it
        // can never gate the idle-sleep below — no busy-spin (§3.3).
        $hosts = [];
        foreach ($by_host as $h => $ids) { if ($ids) $hosts[] = $h; }
        if (!$hosts) break;                       // queue drained -> done

        $now_ts = microtime(true);
        $ready  = [];
        foreach ($hosts as $h) { if (($next_allowed[$h] ?? 0.0) <= $now_ts) $ready[] = $h; }

        if (!$ready) {
            // Every host with due work is cooling down: idle only until the
            // SOONEST one frees, scoped to hosts that actually have rows, and
            // never across the deadline. No sleep may cross the budget (§0).
            $wake = min(array_map(function ($h) use ($next_allowed) { return $next_allowed[$h]; }, $hosts));
            $nap  = $wake - microtime(true);
            if ($deadline > 0) $nap = min($nap, $deadline - microtime(true) - 12);
            if ($nap > 0) sleep((int)ceil($nap));
            continue;
        }

        // Among ready hosts, pick first attempts before retries, then service
        // class and FIFO, matching the SQL plan within each host.
        $pick = $ready[0];
        foreach ($ready as $h) {
            $candidate = $by_host[$h][0];
            $current = $by_host[$pick][0];
            if (($candidate['retry'] < $current['retry'])
                || ($candidate['retry'] === $current['retry']
                    && ($candidate['priority'] < $current['priority']
                        || ($candidate['priority'] === $current['priority'] && $candidate['id'] < $current['id'])))) {
                $pick = $h;
            }
        }
        $next = array_shift($by_host[$pick]);
        $id = $next['id'];

        $row_stmt->execute([$id]);
        $row = $row_stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) continue;                       // vanished / parked elsewhere

        $layers = sv_activity_attachment_count($row['activity_json']);
        $r = sv_finish_delivery_row($pdo, $primary_settings, $row);
        if ($r['sent']) $sent++; else $failed++;

        // Per-HOST settle gap, sized by the layer count of the post just sent —
        // a fat carousel earns proportionally longer to fully land on THAT host.
        // A 429 overrides that with the receiver's own back-off, so we rest this
        // whole host instead of feeding it another paced row every 10s.
        $next_allowed[$pick] = microtime(true) + ($r['cooldown'] > 0
            ? $r['cooldown']
            : $cadence_secs + $layer_gap * max(0, $layers - 1));
    }
    return [$sent, $failed];
}

// ─── Interaction crossing — target resolution ───────────────────────────────

/** Seed the first boost tally from older notifications, immediately after table creation. */
function sv_seed_legacy_boost_tallies(PDO $pdo): void {
    try {
        $seed = $pdo->prepare("INSERT IGNORE INTO snap_ap_boosts (target_type, target_id, actor_url) VALUES (?, ?, ?)");
        foreach ($pdo->query("SELECT DISTINCT actor_url, object_id FROM snap_ap_notifications WHERE ntype = 'boost'")
                     ->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $bt = sv_resolve_target((string)($b['object_id'] ?? ''), $pdo);
            if ($bt && ($bt['type'] === 'image' || $bt['type'] === 'post')) {
                $seed->execute([$bt['type'], (int)$bt['id'], (string)$b['actor_url']]);
            }
        }
    } catch (Throwable $e) { /* Backfill is best-effort. New boosts still count. */ }
}

/**
 * Resolve one of OUR Note URLs (the id we publish, ?ap=note&id=/&post=/&comment=)
 * to a target descriptor, or null if the URL isn't ours. Used to match an
 * inbound reply's inReplyTo / a Like's object back to the content it's about.
 */
function sv_resolve_target(string $url, ?PDO $pdo = null): ?array {
    // Path-style ids (0.7.350+): /ap/note/{p|i|c|l}/N — the Note `id` we publish.
    // 'l' = a LONGFORM post Note (the id maps to snap_posts.id, like 'p').
    if (preg_match('~/ap/note/([picl])/(\d+)~', $url, $m)) {
        $map = ['p' => 'post', 'i' => 'image', 'c' => 'comment', 'l' => 'longform'];
        return ['type' => $map[$m[1]], 'id' => (int)$m[2]];
    }
    // Reply notes we publish: /ap/note/r/<token> — the blog's OWN outbound reply.
    // A like/undo on one of these. Token → snap_ap_outbound_replies row id.
    if ($pdo !== null && preg_match('~/ap/note/r/([A-Za-z0-9]+)~', $url, $mr)) {
        try {
            $st = $pdo->prepare(
                "SELECT id FROM snap_ap_outbound_replies WHERE token = ? LIMIT 1");
            $st->execute([$mr[1]]);
            $rid = (int)$st->fetchColumn();
            if ($rid > 0) return ['type' => 'reply', 'id' => $rid];
        } catch (Exception $e) { /* table lag — fall through to null */ }
        return null;
    }
    // Legacy query-string ids (pre-0.7.350) — anything already federated.
    if (strpos($url, 'fediverse.php') !== false) {
        $q = parse_url($url, PHP_URL_QUERY) ?: '';
        parse_str($q, $p);
        if (($p['ap'] ?? '') === 'note') {
            if (isset($p['comment'])) return ['type' => 'comment', 'id' => (int)$p['comment']];
            if (isset($p['post']))    return ['type' => 'post',    'id' => (int)$p['post']];
            if (isset($p['id']))      return ['type' => 'image',   'id' => (int)$p['id']];
        }
        return null;
    }
    // Public permalink form (site_url + img_slug), e.g. /ig-20260624-061822-0705.
    // This is what PIXELFED likes reference: Pixelfed sends the Note's `url`
    // (the human permalink) as the Like object, NOT the AP `id`. Resolve the
    // slug against snap_images — a post's public URL is its cover image's slug,
    // so an image row carrying a post_id maps to the POST (matching how the
    // /ap/note/p/N id resolves), otherwise to the standalone image.
    if ($pdo !== null) {
        // The last segment: a site in a folder has the folder in front. Callers
        // have already checked that the address is ours (sv_url_is_ours).
        $slug = basename(trim((string)(parse_url($url, PHP_URL_PATH) ?? ''), '/'));
        if ($slug !== '' && !str_contains((string)parse_url($url, PHP_URL_PATH), '/ap/')) {
            try {
                $st = $pdo->prepare(
                    "SELECT id, post_id FROM snap_images WHERE img_slug = ? LIMIT 1");
                $st->execute([$slug]);
                if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                    $pid = (int)($row['post_id'] ?? 0);
                    return $pid > 0
                        ? ['type' => 'post',  'id' => $pid]
                        : ['type' => 'image', 'id' => (int)$row['id']];
                }
            } catch (Exception $e) { /* column/table lag — fall through to null */ }
        }
    }
    return null;
}

/** Map a target to the snap_comments.img_id it should attach to (0 if none). */
function sv_target_image_id(PDO $pdo, array $target): int {
    if ($target['type'] === 'image') return (int)$target['id'];
    if ($target['type'] === 'post') {
        $s = $pdo->prepare(
            "SELECT image_id FROM snap_post_images WHERE post_id = ?
             ORDER BY is_cover DESC, sort_position ASC LIMIT 1"
        );
        $s->execute([(int)$target['id']]);
        return (int)($s->fetchColumn() ?: 0);
    }
    if ($target['type'] === 'comment') {
        $s = $pdo->prepare("SELECT img_id FROM snap_comments WHERE id = ? LIMIT 1");
        $s->execute([(int)$target['id']]);
        return (int)($s->fetchColumn() ?: 0);
    }
    return 0;
}

/**
 * SS-2205 (Sean, 29 Dec 2026, room 22487): may a remote actor interact with
 * this target of ours? Only if we would serve it. An inbound Like, Announce or
 * reply aimed at a draft, a scheduled post, or one kept out of the fediverse
 * must not be recorded, notified or forwarded. The rule is the note endpoint's
 * own (fediverse.php, case 'note'), so what a remote server can interact with
 * is exactly what it can see.
 */
function sv_target_is_public(PDO $pdo, array $target, array $settings): bool {
    $type = (string)($target['type'] ?? '');
    $id   = (int)($target['id'] ?? 0);
    if ($id <= 0) return false;
    try {
        if ($type === 'reply') return true; // our own outbound reply: already public
        if ($type === 'post') return sv_federated_post_row($pdo, $id, $settings) !== null;
        if ($type === 'longform') {
            $row = sv_federated_post_row($pdo, $id, $settings);
            return $row !== null && ($row['post_type'] ?? '') === 'longform';
        }
        if ($type === 'image') {
            // An image inside a post is public only as part of its post.
            $st = $pdo->prepare("SELECT post_id FROM snap_images WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $pid = $st->fetchColumn();
            if ($pid === false) return false;
            if ((int)$pid > 0) return sv_federated_post_row($pdo, (int)$pid, $settings) !== null;
            return sv_image_row($pdo, $id) !== null;
        }
        if ($type === 'comment') {
            // A local comment is public when approved and its photograph or post is.
            // DELIBERATE (SS-2205, Muse 22513): unlike the note endpoint, which
            // serves only comments with ap_source <> 'fediverse', an APPROVED
            // comment that came from the fediverse also counts here. The owner
            // approved it and its photograph is public, so a reply to it leaks
            // nothing unpublished; refusing it would be a new refusal nobody asked
            // for. Do not "fix" the mismatch without deciding that on purpose.
            $st = $pdo->prepare("SELECT img_id, post_id FROM snap_comments WHERE id = ? AND is_approved = 1 LIMIT 1");
            $st->execute([$id]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if (!$c) return false;
            if ((int)($c['post_id'] ?? 0) > 0) return sv_target_is_public($pdo, ['type' => 'post', 'id' => (int)$c['post_id']], $settings)
                || sv_target_is_public($pdo, ['type' => 'longform', 'id' => (int)$c['post_id']], $settings);
            return sv_target_is_public($pdo, ['type' => 'image', 'id' => (int)($c['img_id'] ?? 0)], $settings);
        }
    } catch (Throwable $e) {
        return false; // cannot tell: treat as not public
    }
    return false;
}

// ─── Inbox handling ──────────────────────────────────────────────────────────

/**
 * Handle a signature-VERIFIED inbox activity. $actor_doc is the remote
 * actor returned by sv_verify_signature(); its id MUST equal the
 * activity's actor (checked here). Returns an HTTP status code.
 */
// ─── Reader / engagement ingest (0.7.365) ───────────────────────────────────

/** Upsert a remote actor doc into the render cache (avatar/name/handle/inbox). */
/**
 * Has this actor been seen, and confirmed to exist, within $ttl seconds?
 *
 * SS-1481 finding 9, the half of it that is real. snap_ap_actors is written on
 * every ingest and never read back, so paths that only need to know "does this
 * actor exist and is its id what it claims" re-fetched the actor document over
 * the network every time.
 *
 * DELIBERATELY NARROW. The cache stores a SUBSET of the actor document --
 * handle, name, avatar, inboxes, summary, profile url, migration metadata --
 * and NOT publicKey. It can therefore never stand in for a fetch whose result
 * is used for signature verification or for anything reading a field it does
 * not hold. The only question it can answer is the liveness one, and that is
 * the only thing it is used for.
 *
 * THE COST, stated: a cache hit skips a liveness check, so for up to $ttl a
 * just-deleted actor's post can still be ingested. That is why the TTL is
 * minutes rather than the row's lifetime, and why the caller passes it.
 *
 * Compared in PHP rather than with an INTERVAL in SQL so this is portable --
 * and so a test can exercise it without a MySQL server.
 */
function sv_actor_seen_recently(PDO $pdo, string $actor_url, int $ttl = 900): bool {
    if ($actor_url === '' || $ttl <= 0) return false;
    try {
        $q = $pdo->prepare("SELECT fetched_at FROM snap_ap_actors WHERE actor_url = ? LIMIT 1");
        $q->execute([$actor_url]);
        $seen = (string)$q->fetchColumn();
    } catch (Throwable $e) {
        return false;   // no cache, no shortcut: fetch as before
    }
    if ($seen === '') return false;
    $ts = strtotime($seen);
    return $ts !== false && (time() - $ts) <= $ttl;
}

function sv_cache_actor(PDO $pdo, array $actor_doc): void {
    $url = (string)($actor_doc['id'] ?? '');
    if ($url === '') return;
    $host   = parse_url($url, PHP_URL_HOST) ?: '';
    $user   = (string)($actor_doc['preferredUsername'] ?? '');
    $handle = ($user !== '' && $host !== '') ? $user . '@' . $host : '';
    $avatar = '';
    $icon = $actor_doc['icon'] ?? null;
    if (is_array($icon))      $avatar = (string)($icon['url'] ?? ($icon[0]['url'] ?? ''));
    elseif (is_string($icon)) $avatar = $icon;
    $shared = $actor_doc['endpoints']['sharedInbox'] ?? null;
    $moved_to = sv_activity_object_uri($actor_doc['movedTo'] ?? null);
    $aliases = $actor_doc['alsoKnownAs'] ?? [];
    if (is_string($aliases)) $aliases = [$aliases];
    if (!is_array($aliases)) $aliases = [];
    $aliases = array_values(array_slice(array_filter(array_map(
        static fn($alias) => sv_activity_object_uri($alias), $aliases
    )), 0, 50));
    try {
        $pdo->prepare(
            "INSERT INTO snap_ap_actors
                (actor_url, handle, name, avatar_url, inbox_url, shared_inbox_url, summary, profile_url,
                 moved_to, also_known_as_json, fetched_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE handle=VALUES(handle), name=VALUES(name), avatar_url=VALUES(avatar_url),
                 inbox_url=VALUES(inbox_url), shared_inbox_url=VALUES(shared_inbox_url),
                 summary=VALUES(summary), profile_url=VALUES(profile_url), moved_to=VALUES(moved_to),
                 also_known_as_json=VALUES(also_known_as_json), fetched_at=NOW()"
        )->execute([
            substr($url, 0, 500), substr($handle, 0, 190),
            substr((string)($actor_doc['name'] ?? $user), 0, 255), substr($avatar, 0, 600),
            substr((string)($actor_doc['inbox'] ?? ''), 0, 500),
            $shared ? substr((string)$shared, 0, 500) : null,
            (string)($actor_doc['summary'] ?? ''),
            substr((string)($actor_doc['url'] ?? $url), 0, 600),
            $moved_to !== '' ? substr($moved_to, 0, 600) : null,
            json_encode($aliases, JSON_UNESCAPED_SLASHES),
        ]);
    } catch (Exception $e) {
        // Rolling-update fallback: old schema keeps the actor cache useful and
        // simply ignores migration metadata until the additive columns land.
        try {
            $pdo->prepare(
                "INSERT INTO snap_ap_actors
                    (actor_url, handle, name, avatar_url, inbox_url, shared_inbox_url, summary, profile_url, fetched_at)
                 VALUES (?,?,?,?,?,?,?,?,NOW())
                 ON DUPLICATE KEY UPDATE handle=VALUES(handle), name=VALUES(name), avatar_url=VALUES(avatar_url),
                     inbox_url=VALUES(inbox_url), shared_inbox_url=VALUES(shared_inbox_url),
                     summary=VALUES(summary), profile_url=VALUES(profile_url), fetched_at=NOW()"
            )->execute([
                substr($url, 0, 500), substr($handle, 0, 190),
                substr((string)($actor_doc['name'] ?? $user), 0, 255), substr($avatar, 0, 600),
                substr((string)($actor_doc['inbox'] ?? ''), 0, 500),
                $shared ? substr((string)$shared, 0, 500) : null,
                (string)($actor_doc['summary'] ?? ''), substr((string)($actor_doc['url'] ?? $url), 0, 600),
            ]);
        } catch (Exception $ignored) { /* table may lag on a fresh install */ }
    }
}

/** Normalize the common ActivityPub object forms to one safe HTTP(S) URI. */
function sv_activity_object_uri($object): string {
    if (is_array($object)) $object = $object['id'] ?? '';
    if (!is_string($object)) return '';
    $uri = trim($object);
    if ($uri === '' || strlen($uri) > 2000 || filter_var($uri, FILTER_VALIDATE_URL) === false) return '';
    $scheme = strtolower((string)(parse_url($uri, PHP_URL_SCHEME) ?: ''));
    return in_array($scheme, ['http', 'https'], true) ? $uri : '';
}

/** Best truthful handle available when an old timeline row stored none. */
function sv_actor_handle_fallback(string $actor_url, string $stored = ''): string {
    $stored = ltrim(trim($stored), '@');
    if ($stored !== '') return $stored;
    $host = (string)(parse_url($actor_url, PHP_URL_HOST) ?: '');
    $path = trim((string)(parse_url($actor_url, PHP_URL_PATH) ?: ''), '/');
    $bits = $path === '' ? [] : explode('/', $path);
    $user = rawurldecode((string)(end($bits) ?: ''));
    return ($user !== '' && $host !== '') ? $user . '@' . $host : $actor_url;
}

/** Record an inbound engagement notification (deduped on type+actor+object). */
function sv_notify(PDO $pdo, string $ntype, string $actor_url, string $handle = '',
                   ?string $object_id = null, ?string $target_url = null, ?string $content = null): void {
    if ($actor_url === '') return;
    try {
        $pdo->prepare(
            "INSERT IGNORE INTO snap_ap_notifications
                (ntype, actor_url, actor_handle, object_id, target_url, content)
             VALUES (?,?,?,?,?,?)"
        )->execute([
            $ntype, substr($actor_url, 0, 500), substr($handle, 0, 190),
            $object_id !== null ? substr($object_id, 0, 500) : null,
            $target_url !== null ? substr($target_url, 0, 500) : null,
            $content !== null ? mb_substr($content, 0, 2000) : null,
        ]);
    } catch (Exception $e) { /* table may lag on a fresh install */ }
}

/**
 * Diagnostic: record one inbound inbox activity + its outcome. Best-effort and
 * never throws (a logging failure must not affect inbox handling). Trims the
 * table to the most recent ~500 rows so it can't grow unbounded. Read it on the
 * FEDIVERSE Interactions page to see why a federated Like/reply did or didn't
 * land — the inbox intentionally swallows errors, so without this the tables
 * just look mysteriously empty. See [[project_fediverse_single_actor]].
 */
function sv_inbox_log(PDO $pdo, string $verb, string $actor, ?string $object, string $outcome): void {
    try {
        $pdo->prepare(
            "INSERT INTO snap_ap_inbox_log (verb, actor_url, object_ref, outcome) VALUES (?,?,?,?)"
        )->execute([
            substr($verb, 0, 40),
            substr($actor, 0, 500),
            $object !== null ? substr($object, 0, 500) : null,
            substr($outcome, 0, 190),
        ]);
        // Cheap bounded ring: prune only occasionally (when we happen to land on
        // a round id) so we don't run a DELETE on every single inbox POST.
        if (random_int(1, 25) === 1) {
            $pdo->exec("DELETE FROM snap_ap_inbox_log WHERE id < (
                SELECT * FROM (SELECT MAX(id) - 500 FROM snap_ap_inbox_log) AS t
            )");
        }
    } catch (Exception $e) { /* table may lag on a fresh install — never fatal */ }
}

/** True when the blog follows this actor (accepted) — gates timeline ingest. */
function sv_is_following(PDO $pdo, string $actor_url): bool {
    if ($actor_url === '') return false;
    try {
        $s = $pdo->prepare("SELECT 1 FROM snap_ap_following WHERE actor_url = ? AND state = 'accepted' LIMIT 1");
        $s->execute([$actor_url]);
        return (bool)$s->fetchColumn();
    } catch (Exception $e) { return false; }
}

/** True when an inbound activity/object is DIRECT-addressed to us (a DM): no
 *  as:Public anywhere in to/cc, and our actor appears in to/cc or a Mention tag.
 *  The sender chose direct visibility → it is private, whatever it replies to. */
function sv_is_direct(array $activity, array $obj, array $settings): bool {
    $me     = sv_actor_url($settings);
    $public = 'https://www.w3.org/ns/activitystreams#Public';
    $aud = [];
    foreach ([$activity['to'] ?? [], $activity['cc'] ?? [], $obj['to'] ?? [], $obj['cc'] ?? []] as $set) {
        if (is_string($set)) { $aud[] = $set; }
        elseif (is_array($set)) { foreach ($set as $v) { if (is_string($v)) $aud[] = $v; } }
    }
    foreach ($aud as $a) {
        if ($a === $public || $a === 'Public' || $a === 'as:Public') return false; // public → not a DM
    }
    if (in_array($me, $aud, true)) return true;
    foreach (($obj['tag'] ?? []) as $tg) {
        if (is_array($tg) && ($tg['type'] ?? '') === 'Mention' && ($tg['href'] ?? '') === $me) return true;
    }
    return false;
}

/** An explicit public audience is required before publishing a remote reply.
 * Object addressing wins when supplied; a broader wrapper cannot promote a
 * followers-only object. Older peers may supply addressing on the wrapper only. */
function sv_reply_is_public(array $activity, array $obj): bool {
    $addressed = array_key_exists('to', $obj) || array_key_exists('cc', $obj) ? $obj : $activity;
    foreach ([$addressed['to'] ?? [], $addressed['cc'] ?? []] as $set) {
        if (is_string($set)) $set = [$set];
        if (!is_array($set)) continue;
        foreach ($set as $recipient) {
            if (in_array($recipient, ['https://www.w3.org/ns/activitystreams#Public', 'Public', 'as:Public'], true)) return true;
        }
    }
    return false;
}

/** Derive durable DM threading metadata without fetching an untrusted parent. */
function sv_dm_thread_metadata(PDO $pdo, array $obj, string $actor_id): array {
    $context = sv_activity_object_uri($obj['context'] ?? null);
    $conversation = sv_activity_object_uri($obj['conversation'] ?? null);
    $in_reply_to = sv_activity_object_uri($obj['inReplyTo'] ?? null);
    $thread_source = $context !== '' ? $context : $conversation;
    if ($thread_source === '' && $in_reply_to !== '') {
        try {
            $parent = $pdo->prepare(
                "SELECT thread_key FROM snap_ap_dms WHERE note_id = ? AND thread_key IS NOT NULL LIMIT 1"
            );
            $parent->execute([$in_reply_to]);
            $known = (string)($parent->fetchColumn() ?: '');
            if ($known !== '') return [$context, $conversation, $in_reply_to, $known];
        } catch (Exception $e) { /* old schema: actor fallback remains valid */ }
    }
    $thread_key = ($thread_source !== '' ? 'context:' : 'actor:')
        . hash('sha256', $thread_source !== '' ? $thread_source : $actor_id);
    return [$context, $conversation, $in_reply_to, $thread_key];
}

/** Return a bounded, normalized recipient set from an ActivityStreams Note. */
function sv_dm_recipients(array $obj): array {
    $recipients = [];
    foreach ([$obj['to'] ?? [], $obj['cc'] ?? [], $obj['bto'] ?? [], $obj['bcc'] ?? []] as $set) {
        if (is_string($set)) $set = [$set];
        if (!is_array($set)) continue;
        foreach ($set as $recipient) {
            $uri = sv_activity_object_uri($recipient);
            if ($uri !== '') $recipients[$uri] = true;
            if (count($recipients) >= 50) break 2;
        }
    }
    return array_keys($recipients);
}

/** Store an inbound DM (idempotent by note id), flag request-status, notify. */
function sv_capture_dm(PDO $pdo, array $settings, array $obj, string $actor_id, string $handle): void {
    $note_id = (string)($obj['id'] ?? '');
    if ($note_id === '') return;
    $text = trim(html_entity_decode(strip_tags((string)($obj['content'] ?? '')), ENT_QUOTES, 'UTF-8'));
    if (mb_strlen($text) > 5000) $text = mb_substr($text, 0, 5000);
    $summary = mb_substr(trim(html_entity_decode(strip_tags((string)($obj['summary'] ?? '')), ENT_QUOTES, 'UTF-8')), 0, 5000);
    $sensitive = !empty($obj['sensitive']) ? 1 : 0;
    // First image attachment, if any (media receive).
    $media = null;
    foreach (($obj['attachment'] ?? []) as $att) {
        if (is_array($att) && !empty($att['url']) && stripos((string)($att['mediaType'] ?? ''), 'image/') === 0) {
            $media = substr((string)$att['url'], 0, 600); break;
        }
    }
    [$context, $conversation, $in_reply, $thread_key] = sv_dm_thread_metadata($pdo, $obj, $actor_id);
    $recipients = sv_dm_recipients($obj);
    $other_recipients = array_values(array_diff($recipients, [$actor_id]));
    $is_group = count($other_recipients) > 1 ? 1 : 0;
    $is_request = sv_is_following($pdo, $actor_id) ? 0 : 1;
    try {
        $pdo->prepare(
            "INSERT INTO snap_ap_dms
                (remote_actor_url, remote_handle, direction, note_id, in_reply_to, context_uri,
                 conversation_uri, thread_key, is_group, recipients_json, body, summary, sensitive, media_url, is_request)
             VALUES (?, ?, 'in', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE body = VALUES(body), media_url = VALUES(media_url),
                 summary = VALUES(summary), sensitive = VALUES(sensitive),
                 context_uri = VALUES(context_uri), conversation_uri = VALUES(conversation_uri),
                 thread_key = VALUES(thread_key), is_group = VALUES(is_group),
                 recipients_json = VALUES(recipients_json)"
        )->execute([
            $actor_id, substr($handle, 0, 190), $note_id, $in_reply !== '' ? substr($in_reply, 0, 600) : null,
            $context !== '' ? substr($context, 0, 600) : null,
            $conversation !== '' ? substr($conversation, 0, 600) : null,
            substr($thread_key, 0, 190), $is_group, json_encode($recipients, JSON_UNESCAPED_SLASHES),
            $text, $summary, $sensitive, $media, $is_request,
        ]);
        sv_notify($pdo, 'dm', $actor_id, $handle, $note_id, sv_actor_url($settings), $text);
    } catch (Exception $e) {
        // Old-schema fallback keeps the private message; only the new thread
        // metadata waits for the additive migration.
        try {
            $pdo->prepare(
                "INSERT INTO snap_ap_dms
                    (remote_actor_url, remote_handle, direction, note_id, in_reply_to, body, media_url, is_request)
                 VALUES (?, ?, 'in', ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE body = VALUES(body), media_url = VALUES(media_url)"
            )->execute([$actor_id, substr($handle, 0, 190), $note_id,
                $in_reply !== '' ? substr($in_reply, 0, 600) : null, $text, $media, $is_request]);
            sv_notify($pdo, 'dm', $actor_id, $handle, $note_id, sv_actor_url($settings), $text);
        } catch (Exception $ignored) { /* table may lag on a fresh install */ }
    }
}

/** Apply a partial direct-message Update without clearing omitted fields. */
function sv_update_dm(PDO $pdo, array $obj, string $actor_id): void {
    $note_id = sv_activity_object_uri($obj['id'] ?? null);
    if ($note_id === '') return;
    $sets = [];
    $values = [];
    if (array_key_exists('content', $obj)) {
        $sets[] = '`body`=?';
        $values[] = mb_substr(trim(html_entity_decode(strip_tags((string)$obj['content']), ENT_QUOTES, 'UTF-8')), 0, 5000);
    }
    if (array_key_exists('summary', $obj)) {
        $sets[] = '`summary`=?';
        $values[] = mb_substr(trim(html_entity_decode(strip_tags((string)$obj['summary']), ENT_QUOTES, 'UTF-8')), 0, 5000);
    }
    if (array_key_exists('sensitive', $obj)) { $sets[] = '`sensitive`=?'; $values[] = !empty($obj['sensitive']) ? 1 : 0; }
    if (array_key_exists('inReplyTo', $obj)) {
        $parent = sv_activity_object_uri($obj['inReplyTo']);
        $sets[] = '`in_reply_to`=?'; $values[] = $parent !== '' ? substr($parent, 0, 600) : null;
    }
    if (!$sets) return;
    $values[] = $note_id;
    $values[] = $actor_id;
    try {
        $pdo->prepare('UPDATE snap_ap_dms SET ' . implode(',', $sets) . ' WHERE note_id=? AND remote_actor_url=?')
            ->execute($values);
    } catch (Exception $e) { /* old schema safely retains the prior DM */ }
}

/** Does snap_ap_timeline carry an additive compatibility column? */
function sv_timeline_has_col(PDO $pdo, string $column): bool {
    static $has = [];
    if (array_key_exists($column, $has)) return $has[$column];
    if (!preg_match('/^[a-z0-9_]+$/i', $column)) return false;
    try {
        $has[$column] = (bool)$pdo->query(
            "SELECT 1 FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'snap_ap_timeline'
                AND COLUMN_NAME = " . $pdo->quote($column) . " LIMIT 1"
        )->fetchColumn();
    } catch (Exception $e) { $has[$column] = false; }
    return $has[$column];
}

function sv_timeline_has_video_col(PDO $pdo): bool { return sv_timeline_has_col($pdo, 'media_video_json'); }

/** Normalize an ActivityStreams audience and derive Mastodon/Pixelfed visibility. */
function sv_timeline_audience(array $obj): array {
    $audience = [];
    $to = [];
    $cc = [];
    foreach (['to' => &$to, 'cc' => &$cc, 'bto' => &$audience, 'bcc' => &$audience, 'audience' => &$audience] as $key => &$bucket) {
        $set = $obj[$key] ?? [];
        if (is_string($set) || (is_array($set) && isset($set['id']))) $set = [$set];
        if (!is_array($set)) continue;
        foreach ($set as $recipient) {
            $uri = sv_activity_object_uri($recipient);
            if ($uri === '' && is_string($recipient) && in_array($recipient, ['Public','as:Public'], true)) $uri = $recipient;
            if ($uri === '') continue;
            $bucket[$uri] = true;
            $audience[$uri] = true;
            if (count($audience) >= 100) break 2;
        }
    }
    unset($bucket);
    $public = 'https://www.w3.org/ns/activitystreams#Public';
    $isPublic = static fn(array $set): bool => isset($set[$public]) || isset($set['Public']) || isset($set['as:Public']);
    if ($isPublic($to)) $visibility = 'public';
    elseif ($isPublic($cc)) $visibility = 'unlisted';
    else {
        $followers = false;
        foreach (array_keys($audience) as $uri) if (str_ends_with(rtrim($uri, '/'), '/followers')) { $followers = true; break; }
        $visibility = $followers ? 'private' : 'direct';
    }
    return [array_keys($audience), $visibility];
}

/** Ingest a remote Note into the home timeline (image + video posts, de-duped). */
/**
 * "I cannot tell whether anyone is still boosting this."
 *
 * A named constant because it is now returned from two places and read in
 * one, and Codex's FAIL 1 was an early return that answered '' instead of
 * this. A magic string repeated is a magic string one caller will get wrong.
 *
 * A PRINTABLE value, not a NUL byte. My first attempt at this constant wrote a
 * literal NUL into the source, which the pre-commit hook rejects and rightly:
 * a null byte in a PHP file is how truncation hides. No object id or actor URL
 * can collide with this, because neither may contain a space.
 */
const SV_BOOST_UNKNOWN = '[boost record unavailable]';

/**
 * Who is boosting a timeline object. Four functions, one table.
 *
 * WHY A TABLE AND NOT A QUERY. snap_ap_timeline is UNIQUE on object_id -- one
 * row serves every reason a post is present -- and keeps the FIRST booster in
 * `boosted_by`, which duplicate ingest never updates. So the row cannot answer
 * "is anyone still boosting this", and that is the whole of Codex's finding 2.
 * The first repair tried to infer it from the boost NOTIFICATIONS and was
 * wrong: those are written only for boosts of this site's own posts.
 *
 * Declared in database/schema/snapsmack_canonical.sql as well. Created at
 * runtime too, because a site upgrading into this build has no other chance to
 * get it, and the readiness answer is cached per process.
 */
function sv_timeline_boost_table(PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_ap_timeline_boosts` (
            `object_id`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
            `actor_url`  varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
            `seen_at`    datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_ap_tl_boost` (`object_id`(170), `actor_url`(170)),
            KEY `idx_ap_tl_boost_obj` (`object_id`(170))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ready = true;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** Record that this actor is boosting this object. */
function sv_timeline_boost_record(PDO $pdo, string $object_id, string $actor_url): void {
    if ($object_id === '' || $actor_url === '') return;
    if (!sv_timeline_boost_table($pdo)) return;
    $pdo->prepare("INSERT IGNORE INTO snap_ap_timeline_boosts (object_id, actor_url)
                   VALUES (?, ?)")
        ->execute([substr($object_id, 0, 500), substr($actor_url, 0, 500)]);
}

/**
 * Forget this actor's boost, and name another actor still boosting, or ''.
 *
 * Both halves in one call because the caller needs them together and in this
 * order: remove mine, then ask what is left. Two calls would invite a future
 * edit that asks first.
 */
function sv_timeline_boost_withdraw(PDO $pdo, string $object_id, string $actor_url): string {
    if ($object_id === '') return '';
    // TABLE UNAVAILABLE IS "I CANNOT TELL", NOT "NOBODY IS BOOSTING".
    //
    // Codex's second review, FAIL 1. This line returned '' when the table
    // could not be created or read, and the caller reads '' as "no booster
    // remains" and deletes the timeline row. So the exact fail-open I had
    // claimed to close was still here, one branch above the catch that closes
    // it. My own test missed it because it only drops the table AFTER the
    // per-process readiness flag is already true, which never exercises a
    // CREATE or readiness failure.
    if (!sv_timeline_boost_table($pdo)) return SV_BOOST_UNKNOWN;
    try {
        // DOES THE RECORD KNOW ABOUT THIS ACTOR'S BOOST AT ALL? That is what
        // separates "the last boost has been withdrawn" from "this record has
        // never seen this object" -- the upgraded-install case in Codex's
        // FAIL 1. Both end with zero rows for the object; only the first one
        // means nobody is boosting.
        $knew = $pdo->prepare("SELECT 1 FROM snap_ap_timeline_boosts
                                WHERE object_id = ? AND actor_url = ? LIMIT 1");
        $knew->execute([$object_id, $actor_url]);
        $recorded = (bool)$knew->fetchColumn();

        if ($actor_url !== '' && $recorded) {
            $pdo->prepare("DELETE FROM snap_ap_timeline_boosts
                            WHERE object_id = ? AND actor_url = ?")
                ->execute([$object_id, $actor_url]);
        }
        // The `<> ?` is REDUNDANT as this function stands, because this
        // actor's row has just been deleted, and no mutation of it can be
        // distinguished by any test — I tried. It stays as a guard against a
        // future edit that stops deleting, or deletes later, and it is noted
        // as redundant so nobody spends an afternoon writing the test that
        // cannot exist.
        $q = $pdo->prepare("SELECT actor_url FROM snap_ap_timeline_boosts
                             WHERE object_id = ? AND actor_url <> ? LIMIT 1");
        $q->execute([$object_id, $actor_url]);
        $other = (string)($q->fetchColumn() ?: '');
        if ($other !== '') return $other;
        // No other booster recorded. Say "nobody" only when this actor's boost
        // WAS in the record, so the record is demonstrably tracking this
        // object. Otherwise it is silent, not empty.
        return $recorded ? '' : SV_BOOST_UNKNOWN;
    } catch (Throwable $e) {
        // Unreadable means "I cannot tell". The caller treats that as "somebody
        // may still be boosting" and keeps the post, because leaving a post in
        // the reader is recoverable and removing one is not.
        return SV_BOOST_UNKNOWN;
    }
}

function sv_ingest_timeline(PDO $pdo, array $obj, string $actor_url, string $handle = '',
                            bool $is_boost = false, ?string $boosted_by = null,
                            string $feed = 'home', ?string $discovered_via = null): ?string {
    // 0.7.611D: returns null on success, or a short human-readable reason the
    // item was NOT stored (skip or DB error) so the caller can receipt it —
    // a swallowed insert failure used to be indistinguishable from success.
    $otype = $obj['type'] ?? '';
    if ($otype !== 'Note' && $otype !== 'Image') return 'skipped: object is ' . ($otype ?: 'untyped') . ', not Note/Image';
    $object_id = (string)($obj['id'] ?? '');
    if ($object_id === '') return 'skipped: object has no id';

    $images = [];
    $videos = [];
    $attachments = [];
    foreach (($obj['attachment'] ?? []) as $att) {
        if (!is_array($att)) continue;
        $mt = (string)($att['mediaType'] ?? '');
        $u  = $att['url'] ?? '';
        if (is_array($u)) $u = $u['href'] ?? ($u[0]['href'] ?? '');
        $u  = (string)$u;
        $scheme = strtolower((string)parse_url($u, PHP_URL_SCHEME));
        if ($u === '' || ($scheme !== 'http' && $scheme !== 'https')) continue;
        $meta = [
            'url' => substr($u, 0, 1200),
            'type' => substr($mt, 0, 100),
            'description' => mb_substr(trim((string)($att['name'] ?? $att['summary'] ?? '')), 0, 2000),
            'width' => max(0, min(100000, (int)($att['width'] ?? 0))),
            'height' => max(0, min(100000, (int)($att['height'] ?? 0))),
            'blurhash' => mb_substr((string)($att['blurhash'] ?? ''), 0, 200),
        ];
        $focus = $att['focalPoint'] ?? $att['focus'] ?? null;
        if (is_array($focus)) {
            $meta['focal_x'] = max(-1.0, min(1.0, (float)($focus['x'] ?? $focus[0] ?? 0)));
            $meta['focal_y'] = max(-1.0, min(1.0, (float)($focus['y'] ?? $focus[1] ?? 0)));
        }
        $attachments[] = $meta;
        if (stripos($mt, 'video/') === 0) {
            // Inbound federated video (consume-not-produce): capture URL + type;
            // the client renders it click-to-play. We never re-publish it.
            $videos[] = ['url' => $u, 'type' => $mt];
        } elseif ($mt === '' || stripos($mt, 'image/') === 0) {
            $images[] = $u;
        }
        if (count($attachments) >= 20) break;
    }
    $has_vid_col = sv_timeline_has_video_col($pdo);
    [$audience, $visibility] = sv_timeline_audience($obj);
    // Nothing renderable → skip (text-only, or video-only on a spoke whose schema
    // has no video column yet — exactly the pre-video behaviour, no regression).
    if (!$images && !($videos && $has_vid_col)) return 'skipped: nothing renderable (no image attachment)';

    $tags = [];
    foreach (($obj['tag'] ?? []) as $tag) {
        if (!is_array($tag) || strcasecmp((string)($tag['type'] ?? ''), 'Hashtag') !== 0) continue;
        $name = strtolower(ltrim(trim((string)($tag['name'] ?? '')), '#'));
        $name = preg_replace('/[^a-z0-9_]/', '', $name) ?? '';
        if ($name !== '') $tags[] = $name;
    }
    $tags = array_values(array_unique($tags));

    $pub = isset($obj['published']) ? date('Y-m-d H:i:s', strtotime((string)$obj['published'])) : null;

    // Build the column list dynamically so a spoke without the video column still
    // ingests images exactly as before (no schema dependency, no silent drop).
    $cols = ['object_id', 'actor_url', 'actor_handle', 'content', 'media_json'];
    $vals = [
        substr($object_id, 0, 500), substr($actor_url, 0, 500), substr($handle, 0, 190),
        // Decode entities as well as strip tags, so the stored plain text is not
        // double-escaped when the timeline re-encodes it for display (an apostrophe
        // must land as ' not &#039;). Matches the other content ingests in this file.
        mb_substr(trim(html_entity_decode(strip_tags((string)($obj['content'] ?? '')), ENT_QUOTES, 'UTF-8')), 0, 4000),
        json_encode($images, JSON_UNESCAPED_SLASHES),
    ];
    $optional = [
        'summary' => mb_substr(trim((string)($obj['summary'] ?? '')), 0, 5000),
        'visibility' => $visibility,
        'audience_json' => json_encode($audience, JSON_UNESCAPED_SLASHES),
        'attachments_json' => json_encode($attachments, JSON_UNESCAPED_SLASHES),
    ];
    foreach ($optional as $column => $value) {
        if (sv_timeline_has_col($pdo, $column)) { $cols[] = $column; $vals[] = $value; }
    }
    // 0.7.615D: the ON DUPLICATE KEY UPDATE clause uses BOUND PARAMS, not the
    // VALUES(col) function — newer MySQL/MariaDB servers reject that legacy
    // syntax with error 1064, which is exactly the "DB error … SQLSTATE[42000]
    // … 1064" receipt unzucked produced on every ingest. Bound params parse on
    // every MySQL and MariaDB version ever shipped. $dupe_vals mirrors $dupe's
    // column order and is appended after the insert values below.
    // Every identifier is also backtick-quoted: on the host's upgraded DB a
    // column word (evidence points at `sensitive` — its ALTER guard silently
    // failed for months while INSERTs naming it threw 1064) appears to have
    // become RESERVED. Quoting is legal on every MySQL/MariaDB ever shipped.
    // Partial Update objects are legal. Only overwrite fields the sender
    // actually supplied; omission means "leave the stored value alone", not
    // "erase the content warning/media/audience".
    $dupe_columns = [];
    if (array_key_exists('content', $obj)) $dupe_columns[] = 'content';
    if (array_key_exists('attachment', $obj)) $dupe_columns[] = 'media_json';
    foreach (array_keys($optional) as $column) {
        $sourceKey = match ($column) {
            'summary' => 'summary',
            'attachments_json' => 'attachment',
            'audience_json', 'visibility' => null,
            default => $column,
        };
        $present = $sourceKey !== null
            ? array_key_exists($sourceKey, $obj)
            : count(array_intersect(['to','cc','bto','bcc','audience'], array_keys($obj))) > 0;
        if ($present && in_array($column, $cols, true)) $dupe_columns[] = $column;
    }
    if ($has_vid_col) {
        $cols[] = 'media_video_json';
        $vals[] = json_encode($videos, JSON_UNESCAPED_SLASHES);
        if (array_key_exists('attachment', $obj)) $dupe_columns[] = 'media_video_json';
    }
    // SECAUDIT 047 — store only http(s) permalinks. A remote Note's `url` is
    // attacker-controlled; a `javascript:` value here becomes stored XSS on the
    // public Photo Challenge board/Hall of Fame when a visitor clicks the entry.
    $raw_url  = trim((string)($obj['url'] ?? $object_id));
    $url_sch  = strtolower((string)parse_url($raw_url, PHP_URL_SCHEME));
    $safe_url = ($url_sch === 'http' || $url_sch === 'https') ? substr($raw_url, 0, 600) : '';
    $cols = array_merge($cols, ['tags_json', 'url', 'in_reply_to', 'sensitive', 'is_boost', 'boosted_by', 'source', 'published']);
    $vals = array_merge($vals, [
        json_encode($tags, JSON_UNESCAPED_SLASHES),
        $safe_url,
        isset($obj['inReplyTo']) && is_string($obj['inReplyTo']) ? substr($obj['inReplyTo'], 0, 500) : null,
        !empty($obj['sensitive']) ? 1 : 0, $is_boost ? 1 : 0, $boosted_by ? substr($boosted_by, 0, 500) : null,
        in_array($feed, ['home','local','global'], true) ? $feed : 'home', $pub,
    ]);
    $ph = implode(',', array_fill(0, count($cols), '?'));
    // Bound values for the update clause, picked BY NAME so column-order
    // changes above can never silently misalign them.
    $byname    = array_combine($cols, $vals);
    if (array_key_exists('tag', $obj)) $dupe_columns[] = 'tags_json';
    if (array_key_exists('url', $obj)) $dupe_columns[] = 'url';
    if (array_key_exists('inReplyTo', $obj)) $dupe_columns[] = 'in_reply_to';
    if (array_key_exists('sensitive', $obj)) $dupe_columns[] = 'sensitive';
    $dupe_assignments = implode(', ', array_map(static fn(string $column): string => "`{$column}`=?", $dupe_columns));
    $dupe = ($dupe_assignments !== '' ? $dupe_assignments . ', ' : '') . '`fetched_at`=NOW()';
    $dupe_vals = array_map(static fn(string $column) => $byname[$column], $dupe_columns);
    try {
        $pdo->prepare(
            "INSERT INTO snap_ap_timeline (`" . implode('`,`', $cols) . "`) VALUES ($ph)
             ON DUPLICATE KEY UPDATE {$dupe}"
        )->execute(array_merge($vals, $dupe_vals));
    } catch (Exception $e) {
        // 0.7.611D: surface the failure so the inbox receipt says "INGEST
        // FAILED" instead of lying "fine". 0.7.614D: include the driver's
        // message (truncated) — "DB error: PDOException" alone forced a guess;
        // "Unknown column 'tags_json'" names the fix. PDO messages carry SQL
        // structure, not bound values, so no post content leaks.
        return 'DB error: ' . get_class($e) . ' — ' . mb_substr($e->getMessage(), 0, 400);
    }
    // WHO IS BOOSTING THIS, recorded rather than inferred.
    //
    // Codex's second review of finding 2. The first repair asked
    // snap_ap_notifications which other actors were boosting an object, and
    // those rows are written ONLY when somebody boosts one of THIS site's own
    // posts (sv_notify is inside the sv_url_is_ours branch of the Announce
    // handler). The ordinary reader case -- a remote post boosted by accounts
    // the owner follows -- lands here with no notification at all, so the
    // first Undo saw no other booster and deleted the row while another boost
    // was still live. My regression inserted those notification rows by hand,
    // so it passed around the fault instead of finding it. That is the second
    // time on this ticket that a fixture built the state production does not.
    //
    // The timeline is UNIQUE on object_id and keeps the first boosted_by, so
    // the row itself cannot hold a set of boosters. This table can. One row
    // per (object, booster), written on every boost ingest, removed on Undo.
    if ($is_boost && $boosted_by) {
        try {
            sv_timeline_boost_record($pdo, $object_id, (string)$boosted_by);
        } catch (Throwable $e) {
            // Bookkeeping must never turn a good post into an inbox 500.
            error_log('SnapSmack boost record skipped for ' . $object_id
                . ' — ' . $e->getMessage());
        }
    }

    // Relay membership is optional metadata, not part of accepting the Note.
    // The relay policy file ships on every site while its tables exist only on
    // a SMACKCAST hub.  A missing/lagging relay table must never turn a
    // successful timeline insert into HTTP 500 and make senders retry it.
    if (function_exists('sc_relay_add_membership')) {
        try {
            sc_relay_add_membership($pdo, $object_id, $feed, $discovered_via ?? $actor_url);
        } catch (Throwable $e) {
            error_log('SMACKCAST optional membership skipped: ' . $e->getMessage());
        }
    }
    return null;
}

/**
 * Verify a FORWARDED Create (signer ≠ actor) from its origin. Returns
 * [activity-with-origin-object, actor_doc] or null. The object id must live
 * on the claimed actor's host, fetch as a Note, and be attributedTo that actor.
 */
function sv_verify_forwarded_create(array $activity, string $act_actor, string $signer = ''): ?array {
    if (($activity['type'] ?? '') !== 'Create') return null;
    $obj = $activity['object'] ?? null;
    $oid = is_array($obj) ? (string)($obj['id'] ?? '') : (is_string($obj) ? $obj : '');
    if ($oid === '' || $act_actor === '' || stripos($oid, 'https://') !== 0) return null;
    $ahost = parse_url($act_actor, PHP_URL_HOST); $ohost = parse_url($oid, PHP_URL_HOST);
    if (!$ahost || !$ohost || strcasecmp($ahost, $ohost) !== 0) return null;
    $origin = sv_fetch_ap($oid);
    if (!is_array($origin) || !in_array((string)($origin['type'] ?? ''), ['Note', 'Image'], true)) return null;
    $attr = is_array($origin['attributedTo'] ?? null) ? (string)($origin['attributedTo']['id'] ?? '') : (string)($origin['attributedTo'] ?? '');
    if ($attr !== $act_actor) return null;
    $adoc = sv_fetch_ap($act_actor);
    if (!is_array($adoc) || (string)($adoc['id'] ?? '') !== $act_actor) return null;
    $adoc['_forwarded_by'] = $signer;
    $activity['object'] = $origin;
    return [$activity, $adoc];
}

/**
 * Forward an inbound activity, as received, to every follower inbox except
 * the sender's own (ActivityPub §7.1.2 inbox forwarding). A server with one
 * inbox for everybody on it is skipped through that shared inbox. A domain is
 * not a server: independent sites can share one, and each gets its copy.
 */
function sv_forward_to_followers(PDO $pdo, array $activity, string $from_actor, array $from_doc = []): int {
    $json = json_encode($activity, JSON_UNESCAPED_SLASHES);
    if ($json === false) return 0;
    $skip_host = strtolower((string)(parse_url($from_actor, PHP_URL_HOST) ?: ''));
    $skip = array_filter([(string)($from_doc['inbox'] ?? ''), (string)($from_doc['endpoints']['sharedInbox'] ?? '')]);
    // 718D: one forward per object per inbox, ever. The dedupe key makes a
    // repeat arrival of the same Note a no-op instead of another 25 rows.
    $obj_id = is_array($activity['object'] ?? null)
        ? (string)($activity['object']['id'] ?? '') : (string)($activity['object'] ?? '');
    $n = 0;
    foreach (sv_follower_inboxes($pdo) as $inbox) {
        $h = strtolower((string)(parse_url($inbox, PHP_URL_HOST) ?: ''));
        if ($h === '' || in_array($inbox, $skip, true)) continue;
        if (!$skip && $h === $skip_host) continue;   // sender's inbox unknown: skip its domain, as before
        $dedupe = $obj_id !== '' ? 'fwd:' . substr(hash('sha256', $obj_id . '|' . $inbox), 0, 60) : null;
        sv_queue_delivery($pdo, $inbox, $json, $dedupe);
        $n++;
    }
    return $n;
}

function sv_handle_inbox(PDO $pdo, array &$settings, array $activity, array $actor_doc): int {
    $actor_id = $actor_doc['id'] ?? '';
    // Who signed the POST (set by the inbox route; never part of the activity).
    $signed_by = (string)($activity['_signed_by'] ?? $actor_id);
    unset($activity['_signed_by']);
    $act_actor = is_array($activity['actor'] ?? null)
        ? ($activity['actor']['id'] ?? '') : ($activity['actor'] ?? '');
    if ($actor_id === '' || $act_actor !== $actor_id) {
        // INBOX FORWARDING (ActivityPub §7.1.2, 0.7.712D): the server that owns
        // a post forwards replies it receives to its own followers, so a thread
        // stays whole everywhere. The forwarder signs the POST; the activity's
        // actor is the original replier. We accept that ONLY when the object
        // verifies from its origin: fetch the Note by its id, and it must be
        // attributed to the claimed actor on the actor's own host. Anything
        // else is still the old 401 — an unverifiable claim changes nothing.
        $fwd = sv_verify_forwarded_create($activity, (string)$act_actor, $signed_by);
        if ($fwd === null) {
            sv_inbox_log($pdo, (string)($activity['type'] ?? 'Unknown'),
                (string)$act_actor, null,
                'REJECTED: activity actor does not match signing actor ' . (string)$actor_id);
            return 401;
        }
        [$activity, $actor_doc] = $fwd;
        $actor_id = (string)($actor_doc['id'] ?? '');
        sv_inbox_log($pdo, 'Create', $actor_id, (string)($activity['object']['id'] ?? ''),
            'forwarded by ' . (string)($actor_doc['_forwarded_by'] ?? '?') . ' — object verified from its origin');
    }

    $type = $activity['type'] ?? '';

    // SMACKCAST HUB JOIN is a Follow of as:Public, not a follow of the hub actor.
    if ($type === 'Follow' && function_exists('sc_relay_is_hub')
        && sc_relay_is_hub($settings) && sc_relay_follow_is_join($activity)) {
        $pdo->beginTransaction();
        try {
            $state = sc_relay_join($pdo, $settings, $activity, $actor_doc);
            if ($state === 'active') {
                $inbox = (string)($actor_doc['inbox'] ?? '');
                $follow_id = (string)($activity['id'] ?? '');
                $accept = ['@context'=>'https://www.w3.org/ns/activitystreams',
                    'id'=>sv_actor_url($settings).'#relay-accept-'.hash('sha256',$follow_id),
                    'type'=>'Accept','actor'=>sv_actor_url($settings),'object'=>$activity];
                sv_queue_delivery($pdo, $inbox, json_encode($accept, JSON_UNESCAPED_SLASHES),
                    'relay-accept:'.hash('sha256',$actor_id."\n".$follow_id));
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return 202;
    }

    if ($type === 'Follow') {
        $object = sv_activity_object_uri($activity['object'] ?? null);
        // GoToSocial's Mastodon-compatible account record can expose only the
        // human profile URL (no `uri` field), so its Follow object may be our
        // public profile URL rather than the AP actor id. Both URLs identify
        // this same local actor. Normalize a harmless trailing slash as well.
        $follow_object = rtrim((string)$object, '/');
        $our_actor_ids = [
            rtrim(sv_actor_url($settings), '/'),
            rtrim(sv_profile_url($settings), '/'),
        ];
        if (!in_array($follow_object, $our_actor_ids, true)) {
            sv_inbox_log($pdo, 'Follow', $actor_id, (string)$object,
                'IGNORED: Follow object is not this actor');
            return 202; // not us — ignore politely
        }

        $inbox  = $actor_doc['inbox'] ?? '';
        if ($inbox === '' || !sv_url_is_public($inbox)) {
            sv_inbox_log($pdo, 'Follow', $actor_id, (string)$object,
                $inbox === '' ? 'IGNORED: signing actor has no inbox'
                              : 'IGNORED: signing actor inbox is not a public URL');
            return 202;
        }
        $shared = $actor_doc['endpoints']['sharedInbox'] ?? null;
        if ($shared !== null && !sv_url_is_public($shared)) $shared = null;
        $handle = ($actor_doc['preferredUsername'] ?? '') . '@' . (parse_url($actor_id, PHP_URL_HOST) ?: '');

        // A transition from absent/inactive to active is a genuine new follow.
        // A duplicate delivery while already active must not manufacture
        // another full catalogue backfill.
        $was_active = false;
        $fst = $pdo->prepare(
            "SELECT is_active FROM snap_ap_followers WHERE actor_url = ? LIMIT 1"
        );
        $fst->execute([$actor_id]);
        $prior_active = $fst->fetchColumn();
        if ($prior_active !== false) $was_active = ((int)$prior_active === 1);

        $pdo->prepare(
            "INSERT INTO snap_ap_followers (actor_url, actor_handle, inbox_url, shared_inbox_url, is_active)
             VALUES (?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE actor_handle=VALUES(actor_handle), inbox_url=VALUES(inbox_url),
                                     shared_inbox_url=VALUES(shared_inbox_url), is_active=1"
        )->execute([$actor_id, substr($handle, 0, 190), $inbox, $shared]);

        // PHOTO CHALLENGE (FEDISTRUCTURE spoke): a Follow of this actor = JOIN.
        // Guarded: inert on every ordinary blog (module absent or disabled).
        if (function_exists('pc_on_follow')) {
            try { pc_on_follow($pdo, $settings, $actor_doc); } catch (Throwable $e) {}
        }

        // Send the Accept back to the follower's inbox NOW — in THIS request.
        // A Follow→Accept is a server-to-server handshake: the remote server is
        // POSTing to us, no human is waiting on a page, and the reply is a single
        // fast signed POST. It belongs here, not in a queue that only drains when
        // a system cron or exec-worker happens to fire (which never happens on a
        // no-exec / no-crontab host — the follower would sit un-Accepted forever).
        // Queue is the FALLBACK: if the live send fails (remote down / transient
        // network), drop it in the queue for the paced retry backstop.
        $accept = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id'       => sv_actor_url($settings) . '#accept-' . bin2hex(random_bytes(8)),
            'type'     => 'Accept',
            'actor'    => sv_actor_url($settings),
            'object'   => $activity,
        ];
        $accept_json = json_encode($accept, JSON_UNESCAPED_SLASHES);
        [$acc_ok, $acc_info] = sv_deliver($settings, $inbox, $accept_json);
        sv_inbox_log($pdo, 'Accept', $actor_id, $object,
            $acc_ok ? 'sent inline (' . $acc_info . ')'
                    : 'inline send failed (' . $acc_info . ') — queued for retry');
        if (!$acc_ok) {
            sv_queue_delivery($pdo, $inbox, $accept_json);
        }

        // Backfill: seed this new/reactivated follower with our recent catalogue.
        // We record a one-shot job here; a detached CLI worker owns it when
        // available, otherwise the router uses a post-response FPM fallback.
        $backfill = (int)($settings['fediverse_backfill_count'] ?? 5);
        if ($backfill > 0 && !$was_active) {
            $pdo->prepare(
                "INSERT INTO snap_ap_backfill_jobs (actor_url, inbox_url) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE inbox_url = VALUES(inbox_url), created_at = NOW()"
            )->execute([$actor_id, $inbox]);
        }
        // A pending job may pre-date this request. Mark only this actor for the
        // safe post-response fallback; replayed Follows find no job after it runs.
        if ($backfill > 0) {
            $bj = $pdo->prepare(
                "SELECT 1 FROM snap_ap_backfill_jobs WHERE actor_url = ? LIMIT 1"
            );
            $bj->execute([$actor_id]);
            if ($bj->fetchColumn()) {
                $settings['_sv_follow_backfill_actor'] = $actor_id;
                $settings['_sv_follow_backfill_inbox'] = $inbox;
            }
        }
        sv_cache_actor($pdo, $actor_doc);
        sv_notify($pdo, 'follow', $actor_id, $handle, null, sv_actor_url($settings), null);
        // Start the Accept + first-follow catalogue now. The detached CLI owns
        // pacing; this inbox request still returns immediately.
        require_once __DIR__ . '/fediverse-kick.php';
        $settings['_sv_delivery_kicked'] = sv_kick_delivery() ? '1' : '0';
        return 202;
    }

    if ($type === 'Accept' || $type === 'Reject') {
        // Response to OUR outbound Follow (sv_follow_actor). The sender is the
        // account we followed (signature already verified upstream); match on
        // our Follow activity id, fall back to the actor when servers echo a
        // bare object id instead of the full Follow.
        $obj = $activity['object'] ?? [];
        $fid = sv_activity_object_uri($obj);
        $new_state = ($type === 'Accept') ? 'accepted' : 'rejected';
        try {
            $upd = $pdo->prepare(
                "UPDATE snap_ap_following SET state = ? WHERE follow_id = ? AND actor_url = ?"
            );
            $upd->execute([$new_state, $fid, $actor_id]);
            if ($upd->rowCount() === 0) {
                // 0.7.611D: NO blind actor-only fallback — a delayed Accept for
                // an OLD Follow must not flip a newer re-follow to ACCEPTED (a
                // false ACCEPTED hides a real handshake failure). Only when the
                // server echoed no Follow id at all is there nothing to match:
                // then take the single pending row for this actor, and say so.
                if ($fid === '') {
                    $fb = $pdo->prepare(
                        "UPDATE snap_ap_following SET state = ? WHERE actor_url = ? AND state = 'pending'"
                    );
                    $fb->execute([$new_state, $actor_id]);
                    sv_inbox_log($pdo, $type, $actor_id, null,
                        $fb->rowCount() > 0
                            ? 'carried no Follow id — matched the pending follow by actor'
                            : 'IGNORED: no Follow id and no pending follow for this actor');
                } else {
                    sv_inbox_log($pdo, $type, $actor_id, $fid,
                        'IGNORED: does not match our current Follow for this actor (stale handshake?)');
                }
            }
        } catch (Exception $e) { /* table may lag on a fresh install */ }
        return 202;
    }

    if ($type === 'Block') {
        // A peer can withdraw only its own follower relationship, and only
        // when its signed Block names this actor. Never create a global block.
        $blocked = sv_activity_object_uri($activity['object'] ?? null);
        if ($blocked === sv_actor_url($settings)) {
            $pdo->prepare("UPDATE snap_ap_followers SET is_active = 0 WHERE actor_url = ?")
                ->execute([$actor_id]);
            sv_inbox_log($pdo, 'Block', $actor_id, $blocked, 'received — sender follower relationship deactivated');
        } else {
            sv_inbox_log($pdo, 'Block', $actor_id, null, 'IGNORED: Block does not target this actor');
        }
        return 202;
    }

    if ($type === 'Flag') {
        // Reports belong in the authenticated inbox receipt log, not as public
        // comments or an automatic moderation decision. Do not fetch targets.
        $objects = $activity['object'] ?? [];
        if (!is_array($objects) || isset($objects['id'])) $objects = [$objects];
        $localTargets = [];
        foreach (array_slice($objects, 0, 20) as $object) {
            $uri = sv_activity_object_uri($object);
            if ($uri !== '' && ($uri === sv_actor_url($settings) || sv_url_is_ours($uri, $settings))) $localTargets[$uri] = true;
        }
        if ($localTargets) {
            $reason = trim(html_entity_decode(strip_tags((string)($activity['content'] ?? '')), ENT_QUOTES, 'UTF-8'));
            $reason = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $reason) ?? '';
            sv_inbox_log($pdo, 'Flag', $actor_id, array_key_first($localTargets),
                'REPORT for owner review (' . count($localTargets) . ' local targets): ' . mb_strcut($reason, 0, 100, 'UTF-8'));
        } else {
            sv_inbox_log($pdo, 'Flag', $actor_id, null, 'IGNORED: report has no local target');
        }
        return 202;
    }

    if ($type === 'Undo') {
        $obj   = $activity['object'] ?? [];
        $otype = is_array($obj) ? ($obj['type'] ?? '') : '';
        if ($otype === 'Announce' && function_exists('sc_relay_remove_membership')
            && $actor_id === sv_relay_actor_url($settings) && sv_is_following($pdo, $actor_id)) {
            $relayed = is_array($obj['object'] ?? null)
                ? (string)($obj['object']['id'] ?? '') : (string)($obj['object'] ?? '');
            if ($relayed !== '') {
                // A relayed post lives in exactly one of these; clear whichever it was in.
                sc_relay_remove_membership($pdo, $relayed, 'local');
                sc_relay_remove_membership($pdo, $relayed, 'global');
            }
        } elseif ($otype === 'Follow') {
            if (function_exists('sc_relay_is_hub') && sc_relay_is_hub($settings)) {
                sc_relay_leave($pdo, $actor_id);
            }
            $pdo->prepare("UPDATE snap_ap_followers SET is_active = 0 WHERE actor_url = ?")
                ->execute([$actor_id]);
            if (function_exists('pc_on_leave')) {
                try { pc_on_leave($pdo, $settings, $actor_id); } catch (Throwable $e) {}
            }
        } elseif ($otype === 'Like') {
            // Un-like: drop the federated like on our target.
            $liked = sv_activity_object_uri($obj['object'] ?? null);
            $t = (is_string($liked) && sv_url_is_ours($liked, $settings)) ? sv_resolve_target($liked, $pdo) : null;
            // Only image/post likes are stored in snap_ap_likes; comment & reply
            // likes never got a row, so there's nothing to undo for them.
            if ($t && $t['type'] !== 'comment' && $t['type'] !== 'reply') {
                $pdo->prepare("DELETE FROM snap_ap_likes WHERE target_type = ? AND target_id = ? AND actor_url = ?")
                    ->execute([$t['type'], (int)$t['id'], $actor_id]);
            }
            if (is_string($liked) && function_exists('pc_remove_engagement')) {
                try { pc_remove_engagement($pdo, $settings, $liked, $actor_id, 'like'); } catch (Throwable $e) {}
            }
        } elseif ($otype === 'Announce') {
            // Un-boost: a remote retracted a boost of one of our posts. Drop the
            // boost notification so the tally decrements — mirrors Undo Like. The
            // Undo wraps the original Announce, whose `object` is the boosted Note.
            $boosted = sv_activity_object_uri($obj['object'] ?? null);
            if (is_string($boosted) && $boosted !== '') {
                // Guarded like its neighbours. Found while testing finding 2:
                // this was the one statement in the branch that was not, so an
                // Undo arriving at an install whose snap_ap_notifications had
                // not been created yet threw out of the whole handler.
                try {
                    $pdo->prepare(
                        "DELETE FROM snap_ap_notifications
                         WHERE ntype = 'boost' AND actor_url = ? AND object_id = ?"
                    )->execute([$actor_id, $boosted]);
                } catch (Exception $e) { /* table may lag on a fresh install */ }
                // Drop the per-post boost tally too, mirroring Undo Like, so the
                // count decrements in step with the notification. Guarded.
                try {
                    $bt = sv_url_is_ours($boosted, $settings) ? sv_resolve_target($boosted, $pdo) : null;
                    if ($bt && $bt['type'] !== 'comment') {
                        $pdo->prepare("DELETE FROM snap_ap_boosts WHERE target_type = ? AND target_id = ? AND actor_url = ?")
                            ->execute([$bt['type'], (int)$bt['id'], $actor_id]);
                    }
                } catch (Exception $e) { /* table may lag on a fresh install */ }
                if (function_exists('pc_remove_engagement')) {
                    try { pc_remove_engagement($pdo, $settings, $boosted, $actor_id, 'boost'); } catch (Throwable $e) {}
                }

                // SS-1481 finding 6. Un-boosting dropped the notification and
                // the tally and left the POST itself sitting in the reader. The
                // only reason it was there was the boost, so withdrawing the
                // boost should withdraw the post.
                //
                // BOUNDED TO THE ROW THE BOOST CREATED, deliberately. The
                // timeline is UNIQUE on object_id, so one row serves every
                // reason a post might be present. Deleting on object_id alone
                // would take out a post the owner follows the author of. The
                // conditions are therefore is_boost = 1 AND boosted_by = this
                // actor: a row ingested as this actor's boost and nothing else.
                // A post that arrived on its own merits has is_boost = 0,
                // because ingest keeps the first arrival's values, and is left
                // alone.
                //
                // Relay memberships are not touched here. A relayed post's
                // presence is recorded in snap_ap_timeline_membership and
                // removing that is sc_relay_remove_membership()'s job on a
                // relay retract, not this branch's.
                //
                // AND NOT WHILE ANOTHER BOOST IS STILL LIVE. Codex's review
                // finding 2: the timeline is UNIQUE on object_id and keeps the
                // FIRST boosted_by, and duplicate ingest does not update it. So
                // `is_boost = 1 AND boosted_by = <this actor>` cannot tell "the
                // last boost was withdrawn" from "one of several was".
                //
                // MY FIRST REPAIR ASKED THE WRONG TABLE. It read boost rows out
                // of snap_ap_notifications, and those exist only for boosts of
                // THIS site's own posts -- sv_notify() sits inside the
                // sv_url_is_ours branch of the Announce handler. The ordinary
                // reader case, a remote post boosted by accounts the owner
                // follows, has no notification at all, so the first Undo still
                // deleted the row. Codex caught it on the second review; my
                // fixture had inserted those rows by hand and passed around the
                // fault.
                //
                // snap_ap_timeline_boosts is the record, written by
                // sv_ingest_timeline() on every boost ingest, remote or local.
                //
                // When a boost remains and the row names THIS actor as its
                // booster, ownership is re-pointed at an actor who is still
                // boosting. Without that, the first booster's undo leaves the
                // row naming someone who has withdrawn, and the LAST undo then
                // matches nothing and the post stays in the reader for good --
                // which is the same fault one withdrawal later.
                try {
                    $still_boosting = sv_timeline_boost_withdraw($pdo, $boosted, $actor_id);
                    // SV_BOOST_UNKNOWN means the record could not be read or
                    // made, so TOUCH NOTHING: keep the post and leave boost
                    // ownership as it was. Leaving a post in the reader is
                    // recoverable; removing one, or writing a booster who may
                    // not exist, is not. An earlier draft of this wrote a
                    // placeholder into boosted_by, which would have corrupted
                    // the row to record a failure.
                    //
                    // AN UPGRADED INSTALL ANSWERS THE SAME WAY. Codex's FAIL 1,
                    // second half: a site upgrading into this build already has
                    // boosted timeline rows and an empty boost table, so an
                    // Undo would read that empty record as authoritative and
                    // delete a post somebody else is still boosting. The row's
                    // own is_boost/boosted_by is the only evidence those
                    // installs have, and it cannot answer "how many", so the
                    // honest answer is "I cannot tell" until the record has
                    // seen this object at least once.
                    if ($still_boosting === SV_BOOST_UNKNOWN) {
                        // nothing
                    } elseif ($still_boosting === '') {
                        $pdo->prepare(
                            "DELETE FROM snap_ap_timeline
                              WHERE object_id = ? AND is_boost = 1 AND boosted_by = ?"
                        )->execute([$boosted, $actor_id]);
                    } else {
                        $pdo->prepare(
                            "UPDATE snap_ap_timeline SET boosted_by = ?
                              WHERE object_id = ? AND is_boost = 1 AND boosted_by = ?"
                        )->execute([$still_boosting, $boosted, $actor_id]);
                    }
                } catch (Exception $e) { /* table may lag on a fresh install */ }

                // RESIDUAL, now narrower but still real. Two of them.
                //
                // A post that arrived as a boost FIRST, whose author the owner
                // also follows, still goes when the last boost is withdrawn,
                // and does not come back until that author posts again or a
                // refresh re-ingests it. is_boost records how the row arrived,
                // not every reason it should stay.
                //
                // And a boost this site never ingested is a boost this record
                // has not got. snap_ap_timeline_boosts is written by
                // sv_ingest_timeline() on every boost that reaches the reader,
                // so the gap is narrow: an Undo for a boost that arrived
                // before this build, or one whose ingest failed. Both answer
                // SV_BOOST_UNKNOWN and keep the post, which is the safe
                // direction.
                //
                // THIS PARAGRAPH USED TO SAY the logic reasons from the
                // notifications and still needed a remote-object boost record.
                // That was true of the first repair and false of this one, and
                // it sat here contradicting the code eight lines above it until
                // Codex read it. A comment that outlives its code is worse than
                // none, because the next reader believes it.
            }
        }
        return 202;
    }

    if ($type === 'Like') {
        // A remote actor liked one of our posts → federated like (combined tally).
        $obj = sv_activity_object_uri($activity['object'] ?? null);
        $obj_s = $obj;
        $t = (is_string($obj) && sv_url_is_ours($obj, $settings)) ? sv_resolve_target($obj, $pdo) : null;
        // SS-2205: a like on something we would not serve (draft, scheduled,
        // kept out of the fediverse) is acknowledged and changes nothing.
        if ($t && !sv_target_is_public($pdo, $t, $settings)) {
            sv_inbox_log($pdo, 'Like', $actor_id, $obj_s, 'ignored: the liked post is not public');
            return 202;
        }
        if ($t && $t['type'] === 'reply') {
            // Like on the blog's OWN outbound reply. There's no photo to add it
            // to (the like tally is per image/post), but it IS a real interaction
            // — surface it as a notification instead of dropping it silently.
            $handle = ($actor_doc['preferredUsername'] ?? 'someone') . '@' . (parse_url($actor_id, PHP_URL_HOST) ?: '');
            sv_cache_actor($pdo, $actor_doc);
            sv_notify($pdo, 'like', $actor_id, $handle, (string)$obj, (string)$obj, null);
            sv_inbox_log($pdo, 'Like', $actor_id, $obj_s, 'resolved reply:' . $t['id'] . ' — notified');
        } elseif ($t && $t['type'] !== 'comment') {
            $inserted = false;
            try {
                $st = $pdo->prepare("INSERT IGNORE INTO snap_ap_likes (target_type, target_id, actor_url) VALUES (?, ?, ?)");
                $st->execute([$t['type'], (int)$t['id'], $actor_id]);
                $inserted = $st->rowCount() > 0;
            } catch (Exception $e) { /* table may lag on a fresh install */ }
            $handle = ($actor_doc['preferredUsername'] ?? 'someone') . '@' . (parse_url($actor_id, PHP_URL_HOST) ?: '');
            sv_cache_actor($pdo, $actor_doc);
            sv_notify($pdo, 'like', $actor_id, $handle, (string)$obj, (string)$obj, null);
            sv_inbox_log($pdo, 'Like', $actor_id, $obj_s,
                'resolved ' . $t['type'] . ':' . $t['id'] . ($inserted ? ' — recorded' : ' — already had it'));
        } else {
            if ($t === null && function_exists('pc_has_entry') && function_exists('pc_record_like')) {
                try {
                    if (pc_has_entry($pdo, $settings, $obj_s)) {
                        pc_record_like($pdo, $settings, $obj_s, $actor_id);
                    }
                } catch (Throwable $e) {}
            }
            // The most likely silent-drop point: the liked object URL didn't map
            // to a local post. Log it with the exact object so we can see what
            // Pixelfed actually sent vs. what sv_resolve_target() expects.
            sv_inbox_log($pdo, 'Like', $actor_id, $obj_s,
                $t === null ? 'UNRESOLVED target — object URL did not map to a local post'
                            : 'skipped: like target is a comment');
        }
        return 202;
    }

    if ($type === 'Create') {
        $obj = $activity['object'] ?? [];
        if (!is_array($obj) || (($obj['type'] ?? '') !== 'Note' && ($obj['type'] ?? '') !== 'Image')) {
            // A verified unsupported object is acknowledged, but must leave a
            // diagnostic receipt. Never include its possibly private content.
            $objectType = is_array($obj) && is_string($obj['type'] ?? null) ? $obj['type'] : 'non-object';
            $objectType = preg_replace('/[^A-Za-z0-9_:-]/', '', $objectType) ?? '';
            sv_inbox_log($pdo, 'Create', $actor_id, null, 'IGNORED: unsupported object type ' . substr($objectType, 0, 80));
            return 202;
        }
        if (function_exists('sc_relay_is_hub') && sc_relay_is_hub($settings)) {
            sc_relay_fanout($pdo, $settings, $activity, $actor_id);
            return 202;
        }
        $handle   = ($actor_doc['preferredUsername'] ?? 'someone') . '@' . (parse_url($actor_id, PHP_URL_HOST) ?: '');
        $note_id  = (string)($obj['id'] ?? '');
        $in_reply = is_string($obj['inReplyTo'] ?? null) ? (string)$obj['inReplyTo'] : '';

        // (0) DM FIRST: a DIRECT-addressed Note (audience is not public) is a
        // private message. Capture it to the DM inbox and STOP — it must never
        // become a public comment or a home-timeline row, whatever it replies to.
        if (sv_is_direct($activity, $obj, $settings)) {
            sv_cache_actor($pdo, $actor_doc);
            sv_capture_dm($pdo, $settings, $obj, $actor_id, $handle);
            // RECEIPT (0.7.611D) — no object id and no content: it's private.
            sv_inbox_log($pdo, 'Create', $actor_id, null, 'received — private message captured');
            return 202;
        }

        // A non-DM reply may still be followers-only. Never convert that into
        // a public comment, notification or reader row. Do not log private ids.
        if ($in_reply !== '' && !sv_reply_is_public($activity, $obj)) {
            sv_inbox_log($pdo, 'Create', $actor_id, null, 'received — non-public reply not published');
            return 202;
        }

        // (a) A reply to one of OUR posts → moderation comment + a notification.
        // 718D: "OUR post" means the reply target lives on OUR host. The id
        // pattern (/ap/note/i/388) is the same on every SnapSmack site, so a
        // reply to usedcarparts' image 388 used to resolve as a reply to THIS
        // site's image 388 on every fleet site — filed as a comment on the
        // wrong photograph, then forwarded to every follower as "a reply to our
        // post", who did the same. One comment, 277,000 deliveries. FEEDBACK.
        $target = ($in_reply !== '' && sv_url_is_ours($in_reply, $settings))
            ? sv_resolve_target($in_reply, $pdo) : null;
        // SS-2205: a reply to something we would not serve is acknowledged and
        // changes nothing: not stored, not notified, not forwarded.
        if ($target && !sv_target_is_public($pdo, $target, $settings)) {
            sv_inbox_log($pdo, 'Create', $actor_id, $note_id !== '' ? $note_id : null,
                'ignored: the post replied to is not public');
            return 202;
        }
        $img_id = $target ? sv_target_image_id($pdo, $target) : 0;
        // Longform posts carry NO image row (sv_target_image_id → 0), so a reply
        // to one attaches by post_id instead. Same ap_* + approval logic; the
        // image path (img_id > 0) below is left untouched.
        $lf_post_id = ($target && ($target['type'] ?? '') === 'longform') ? (int)$target['id'] : 0;
        if ($img_id > 0 || $lf_post_id > 0) {
            if ($note_id !== '') {
                $text = trim(html_entity_decode(strip_tags((string)($obj['content'] ?? '')), ENT_QUOTES, 'UTF-8'));
                if ($text !== '') {
                    if (mb_strlen($text) > 5000) $text = mb_substr($text, 0, 5000);
                    // Auto-approve inbound fediverse replies by default so they
                    // land live on the post immediately (matches how the fediverse
                    // normally works — you TERMINATE the ones you don't want).
                    // Setting-gated: fedi_auto_approve_replies = '0' restores the
                    // AUTHORIZE moderation queue; absent/anything else = on.
                    $approved = (($settings['fedi_auto_approve_replies'] ?? '1') === '0') ? 0 : 1;
                    try {
                        if ($lf_post_id > 0) {
                            // Longform: key by post_id, img_id NULL.
                            $pdo->prepare(
                                "INSERT INTO snap_comments
                                    (post_id, comment_author, comment_url, comment_text, comment_date,
                                     is_approved, ap_source, ap_actor_url, ap_object_id, ap_in_reply_to)
                                 VALUES (?, ?, ?, ?, NOW(), ?, 'fediverse', ?, ?, ?)
                                 ON DUPLICATE KEY UPDATE comment_text =
                                     IF(ap_actor_url = VALUES(ap_actor_url), VALUES(comment_text), comment_text)"
                            )->execute([$lf_post_id, substr($handle, 0, 100), $actor_id, $text, $approved, $actor_id, $note_id, $in_reply]);
                        } else {
                            $pdo->prepare(
                                "INSERT INTO snap_comments
                                    (img_id, comment_author, comment_url, comment_text, comment_date,
                                     is_approved, ap_source, ap_actor_url, ap_object_id, ap_in_reply_to)
                                 VALUES (?, ?, ?, ?, NOW(), ?, 'fediverse', ?, ?, ?)
                                 ON DUPLICATE KEY UPDATE comment_text =
                                     IF(ap_actor_url = VALUES(ap_actor_url), VALUES(comment_text), comment_text)"
                            )->execute([$img_id, substr($handle, 0, 100), $actor_id, $text, $approved, $actor_id, $note_id, $in_reply]);
                        }
                    } catch (Exception $e) { /* dup or column lag — ignore */ }
                    sv_cache_actor($pdo, $actor_doc);
                    sv_notify($pdo, 'reply', $actor_id, $handle, $note_id, $in_reply, $text);
                }
            }
            // INBOX FORWARDING (§7.1.2, 0.7.712D): a public reply to OUR post
            // goes on to OUR followers, as received, so Pixelfed / Mastodon /
            // SnapSmack followers see the whole thread under the photograph,
            // not just the replies that happen to come from accounts they
            // follow. Never sent back to the replier's own server, and only
            // when we kept it (approved) — a reply held for moderation is not
            // amplified. Receivers verify the object from its origin.
            // 718D: and only the ORIGIN forwards. A copy that reached us as a
            // forward (signer ≠ actor) is never forwarded again — §7.1.2 is one
            // hop, from the server that owns the post, not a relay chain.
            if ($note_id !== '' && (($settings['fedi_auto_approve_replies'] ?? '1') !== '0')
                && empty($actor_doc['_forwarded_by'])) {
                sv_forward_to_followers($pdo, $activity, $actor_id, $actor_doc);
            }
            // RECEIPT (0.7.611D)
            sv_inbox_log($pdo, 'Create', $actor_id, $note_id !== '' ? $note_id : null,
                'received — reply routed to ' . ($lf_post_id > 0 ? 'post ' . $lf_post_id : 'image ' . $img_id));
            return 202;
        }

        // (b) Not a reply to us, but it @-mentions us → a mention notification.
        $mentions_us = false;
        foreach (($obj['tag'] ?? []) as $tg) {
            if (is_array($tg) && ($tg['type'] ?? '') === 'Mention' && ($tg['href'] ?? '') === sv_actor_url($settings)) {
                $mentions_us = true; break;
            }
        }
        if ($mentions_us && $note_id !== '') {
            sv_cache_actor($pdo, $actor_doc);
            sv_notify($pdo, 'mention', $actor_id, $handle, $note_id, sv_actor_url($settings),
                      trim(strip_tags((string)($obj['content'] ?? ''))));
        }

        // (c) A normal post from an account we FOLLOW → the home timeline (reader).
        // RECEIPT (0.7.611D): both forks leave an inbox-log row. A verified
        // Create that missed the following match used to 202 with no trace —
        // indistinguishable from "never delivered" when hunting a lost post.
        // SS-1481 finding 12. The gate above catches a followers-only REPLY,
        // because it is conditioned on $in_reply !== ''. A followers-only
        // TOP-LEVEL post from an account we follow had no gate at all and went
        // straight into the reader.
        //
        // Mitigated but still wrong: the reader is owner-only, so this never
        // published to the public web. It does put a post its author restricted
        // to their own followers into a timeline it can be boosted onward from.
        //
        // sv_reply_is_public() is the right test despite its name -- it asks
        // whether an explicit public audience is addressed in to or cc, with
        // object addressing winning over the wrapper. Public and unlisted both
        // pass (unlisted puts Public in cc); followers-only has neither, so it
        // does not. For a reply this is a second, harmless check: the gate
        // above already proved it.
        if (sv_is_following($pdo, $actor_id) && !sv_reply_is_public($activity, $obj)) {
            sv_inbox_log($pdo, 'Create', $actor_id, null,
                'received — non-public post not ingested to reader');
            return 202;
        }
        if (sv_is_following($pdo, $actor_id)) {
            sv_cache_actor($pdo, $actor_doc);
            $ing = sv_ingest_timeline($pdo, $obj, $actor_id, $handle);
            sv_inbox_log($pdo, 'Create', $actor_id, $note_id !== '' ? $note_id : null,
                $ing === null ? 'received — ingested to reader'
                              : 'received — NOT ingested: ' . $ing);
            // 0.7.614D: a DB-side ingest failure answers 500, NOT 202 — a 202
            // tells the sender "delivered" and the post is lost forever; a 500
            // keeps it in the sender's retry queue until the receiver is fixed
            // (exactly how the fleet recovers its missed prompt cards). Benign
            // skips (text-only, no id) still 202: retrying can't change those.
            if ($ing !== null && strpos($ing, 'DB error:') === 0) return 500;
            if (function_exists('pc_maybe_boost_entry')) {
                try {
                    pc_maybe_boost_entry($pdo, $settings, (string)($obj['id'] ?? ''));
                } catch (Throwable $e) {}
            }
        } else {
            sv_inbox_log($pdo, 'Create', $actor_id, $note_id !== '' ? $note_id : null,
                'received & verified — IGNORED: not in accepted following (actor ' . $actor_id . ')');
        }
        return 202;
    }

    if ($type === 'Update') {
        $obj   = $activity['object'] ?? [];
        $otype = is_array($obj) ? (string)($obj['type'] ?? '') : '';
        if (($otype === 'Note' || $otype === 'Image') && sv_is_direct($activity, $obj, $settings)) {
            sv_update_dm($pdo, $obj, $actor_id);
            return 202;
        }
        if (function_exists('sc_relay_is_hub') && sc_relay_is_hub($settings)
            && ($otype === 'Note' || $otype === 'Image')) {
            sc_relay_refresh($pdo, $settings, $activity, $actor_id);
            return 202;
        }
        // Remote edited their PROFILE → refresh our cached actor so their name,
        // avatar and handle update everywhere we render them. (0.7.404)
        if ($otype === 'Person' && (string)($obj['id'] ?? '') === $actor_id) {
            sv_cache_actor($pdo, $obj);
            return 202;
        }
        // Remote edited a Note/Image they sent → update the copy in place: the
        // moderation comment it produced, and the reader-timeline row if we follow
        // them (ON DUPLICATE KEY UPDATE rewrites content + media).
        if (($otype === 'Note' || $otype === 'Image') && $obj) {
            $oid = (string)($obj['id'] ?? '');
            if ($oid !== '') {
                $text = trim(html_entity_decode(strip_tags((string)($obj['content'] ?? '')), ENT_QUOTES, 'UTF-8'));
                if (mb_strlen($text) > 5000) $text = mb_substr($text, 0, 5000);
                try {
                    // SECAUDIT 047 — bind to the acting actor. ap_object_id is a
                    // public Note id; without ap_actor_url any signed remote actor
                    // could rewrite a DIFFERENT actor's federated comment.
                    $pdo->prepare("UPDATE snap_comments SET comment_text = ? WHERE ap_object_id = ? AND ap_source = 'fediverse' AND ap_actor_url = ?")
                        ->execute([$text, $oid, $actor_id]);
                } catch (Exception $e) { /* column lag */ }
                // SS-1481 finding 12, the Update half. An Update carries its own
                // addressing, so a post can be edited from public to
                // followers-only. Ingesting that would put the restricted
                // version into the reader by the same route the Create gate now
                // refuses.
                //
                // RESIDUAL, stated because it is a real gap and not this
                // finding: a post already in the reader that is later
                // restricted is left as it was rather than withdrawn. Removing
                // it is a retraction decision, not a visibility check, and it
                // belongs with the Undo/Delete work rather than here.
                if (sv_is_following($pdo, $actor_id) && !sv_reply_is_public($activity, $obj)) {
                    sv_inbox_log($pdo, 'Update', $actor_id, $oid,
                        'received — non-public update not ingested to reader');
                    return 202;
                }
                if (sv_is_following($pdo, $actor_id)) {
                    $handle = ($actor_doc['preferredUsername'] ?? 'someone') . '@' . (parse_url($actor_id, PHP_URL_HOST) ?: '');
                    $ing = sv_ingest_timeline($pdo, $obj, $actor_id, $handle);
                    // RECEIPT (0.7.611D) — Updates matter doubly: the Push &
                    // Tools "Refresh" remediation arrives as Update per post.
                    sv_inbox_log($pdo, 'Update', $actor_id, $oid,
                        $ing === null ? 'received — reader copy updated/ingested'
                                      : 'received — NOT ingested: ' . $ing);
                    // 0.7.614D: same retry semantics as the Create branch.
                    if ($ing !== null && strpos($ing, 'DB error:') === 0) return 500;
                    if (function_exists('pc_reconcile_object')) {
                        try { pc_reconcile_object($pdo, $settings, $oid); } catch (Throwable $e) {}
                    }
                }
            }
        }
        return 202;
    }

    if ($type === 'Delete') {
        // Remote actor deleting itself → drop from followers; deleting a Note →
        // remove the federated comment it produced.
        $obj = sv_activity_object_uri($activity['object'] ?? null);
        if (function_exists('sc_relay_is_hub') && sc_relay_is_hub($settings)) {
            if ($obj === $actor_id) {
                // SS-1481 finding 13. This was a flat LIMIT 500. An actor that
                // had relayed more than 500 objects kept the remainder in every
                // member's reader after deleting itself -- the posts of an
                // account that no longer exists, with no further Delete coming
                // to clean them up.
                //
                // sc_relay_retract_actor() pages through snap_relay_intake and
                // calls the same sc_relay_retract() this loop did, so the
                // behaviour per object is unchanged; only the ceiling is gone.
                // Written for finding 5's block retraction and reused here
                // rather than paging this loop separately.
                sc_relay_retract_actor($pdo, $settings, $actor_id,
                    (string)($activity['id'] ?? $actor_id));
                sc_relay_leave($pdo, $actor_id);
            } elseif (is_string($obj) && $obj !== '') {
                sc_relay_retract($pdo, $settings, $actor_id, $obj,
                    (string)($activity['id'] ?? $obj));
            }
            return 202;
        }
        if ($obj === $actor_id) {
            $pdo->prepare("UPDATE snap_ap_followers SET is_active = 0 WHERE actor_url = ?")
                ->execute([$actor_id]);
        } elseif (is_string($obj) && $obj !== '') {
            try {
                // SECAUDIT 047 — bind to the acting actor so a remote actor can
                // only delete its OWN federated comment, not anyone else's.
                $pdo->prepare("DELETE FROM snap_comments WHERE ap_object_id = ? AND ap_source = 'fediverse' AND ap_actor_url = ?")
                    ->execute([$obj, $actor_id]);
            } catch (Exception $e) { /* ignore */ }
            // Remote unsend of a DM they sent us → mark the thread row deleted.
            try {
                $pdo->prepare("UPDATE snap_ap_dms SET is_deleted = 1 WHERE note_id = ? AND remote_actor_url = ?")
                    ->execute([$obj, $actor_id]);
            } catch (Exception $e) { /* table may lag */ }
            // Deleted remote post → drop it from the reader timeline too. (0.7.404)
            try {
                if (function_exists('pc_withdraw_object')) {
                    try { pc_withdraw_object($pdo, $settings, $obj, 'deleted'); } catch (Throwable $e) {}
                }
                $pdo->prepare("DELETE FROM snap_ap_timeline WHERE object_id = ? AND actor_url = ?")
                    ->execute([$obj, $actor_id]);
            } catch (Exception $e) { /* table may lag */ }
        }
        return 202;
    }

    if ($type === 'Announce') {
        // A boost (reblog). $object is the boosted post (usually a URL).
        $obj    = $activity['object'] ?? '';
        $obj_id = sv_activity_object_uri($obj);
        if ($obj_id !== '') {
            if (function_exists('sc_relay_receive_announce')
                && sc_relay_receive_announce($pdo, $settings, $actor_id, $obj_id,
                    function_exists('sc_relay_announce_feed') ? sc_relay_announce_feed($activity) : 'local')) {
                return 202;
            }
            $handle = ($actor_doc['preferredUsername'] ?? 'someone') . '@' . (parse_url($actor_id, PHP_URL_HOST) ?: '');
            // Boost of OUR post → notification + counted tally.
            $t = sv_url_is_ours($obj_id, $settings) ? sv_resolve_target($obj_id, $pdo) : null;
            // SS-2205: a boost of something we would not serve is not counted or notified.
            if ($t && $t['type'] !== 'comment' && sv_target_is_public($pdo, $t, $settings)) {
                sv_cache_actor($pdo, $actor_doc);
                sv_notify($pdo, 'boost', $actor_id, $handle, $obj_id, $obj_id, null);
                // Record a per-post boost tally, mirroring the Like path, so
                // sv_fedi_boost_count() and the stats pages can show boost totals
                // the same way likes are shown. INSERT IGNORE dedupes a repeated
                // Announce from the same actor. Guarded: the tally must never
                // break inbox processing.
                try {
                    $pdo->prepare("INSERT IGNORE INTO snap_ap_boosts (target_type, target_id, actor_url) VALUES (?, ?, ?)")
                        ->execute([$t['type'], (int)$t['id'], $actor_id]);
                } catch (Exception $e) { /* table may lag on a fresh install */ }
            }
            // Boost BY someone we follow → surface the boosted post in home.
            if (sv_is_following($pdo, $actor_id) && stripos($obj_id, 'https://') === 0) {
                $boosted = sv_fetch_ap($obj_id);
                if (is_array($boosted)) {
                    $battr = is_array($boosted['attributedTo'] ?? null)
                        ? (string)($boosted['attributedTo']['id'] ?? '')
                        : (string)($boosted['attributedTo'] ?? '');
                    $original_actor = $battr !== '' ? $battr : $actor_id;
                    $original_handle = '';
                    if ($original_actor === $actor_id) {
                        $original_handle = $handle;
                    } elseif (stripos($original_actor, 'https://') === 0) {
                        $original_doc = sv_fetch_ap($original_actor, $settings);
                        if (is_array($original_doc) && (string)($original_doc['id'] ?? '') === $original_actor) {
                            sv_cache_actor($pdo, $original_doc);
                            $original_handle = ((string)($original_doc['preferredUsername'] ?? '')) . '@' . (parse_url($original_actor, PHP_URL_HOST) ?: '');
                        }
                    }
                    $original_handle = sv_actor_handle_fallback($original_actor, $original_handle);
                    sv_ingest_timeline($pdo, $boosted, $original_actor, $original_handle, true, $actor_id);
                }
            }
            if (function_exists('pc_has_entry') && function_exists('pc_record_boost')) {
                try {
                    if (pc_has_entry($pdo, $settings, $obj_id)) {
                        pc_record_boost($pdo, $settings, $obj_id, $actor_id);
                    }
                } catch (Throwable $e) {}
            }
        }
        return 202;
    }

    if ($type === 'Move') {
        // An account we follow migrated instances. Mastodon/Pixelfed send Move with
        // target = the new actor; re-follow the target and retire the old row, but
        // only if the target claims the old actor via alsoKnownAs (anti-hijack). (0.7.404)
        $target = is_array($activity['target'] ?? null)
            ? (string)($activity['target']['id'] ?? '') : (string)($activity['target'] ?? '');
        if ($target !== '' && stripos($target, 'https://') === 0 && sv_is_following($pdo, $actor_id)) {
            $tdoc = sv_fetch_ap($target);
            $aka  = [];
            if (is_array($tdoc)) {
                $raw = $tdoc['alsoKnownAs'] ?? [];
                $aka = is_array($raw) ? $raw : [(string)$raw];
            }
            if (in_array($actor_id, $aka, true)) {
                sv_follow_actor($pdo, $settings, $target);
                try {
                    $pdo->prepare("UPDATE snap_ap_following SET state = 'moved' WHERE actor_url = ?")
                        ->execute([$actor_id]);
                } catch (Exception $e) { /* column lag */ }
            }
        }
        return 202;
    }

    // Everything else: acknowledged, not stored.
    return 202;
}

// ─── Documents: webfinger / actor / outbox / followers ──────────────────────

/**
 * Bio → actor summary HTML. The fediverse renders summary as HTML, so we
 * escape the admin's plain-text bio (no raw-HTML injection) and then turn any
 * http(s):// URL into a real clickable link — the admin just types the full
 * URL (e.g. https://fauxlaroid.fyi) and it becomes a link in the fediverse bio.
 * rel="nofollow noopener me" — the "me" enables fediverse link verification if
 * the linked site links back.
 */
function sv_bio_html(string $raw): string {
    $esc = htmlspecialchars(trim($raw), ENT_QUOTES);
    $esc = preg_replace_callback('~\bhttps?://[^\s<]+~i', function ($m) {
        $u = rtrim($m[0], '.,;:)!?');   // don't swallow trailing punctuation
        return '<a href="' . $u . '" rel="nofollow noopener me">' . $u . '</a>';
    }, $esc);
    return nl2br($esc);
}

/**
 * The actor summary: the admin's bio (linkified) with an automatic
 * "See <blog> for more." link back to the blog appended — so the fediverse
 * profile always points home without the admin editing the description. The
 * link text is the blog's domain; rel="me" lets the blog verify the link if it
 * links back. Skipped only if the bio already contains the site URL.
 */
function sv_actor_summary(array $settings): string {
    $bio  = sv_bio_html($settings['site_description'] ?? '');
    $base = rtrim(sv_base($settings), '/');
    $host = parse_url($base, PHP_URL_HOST) ?: $base;

    if ($base !== '' && $host !== '' && stripos($bio, $host) === false) {
        // Point home unless the admin already linked the site in the bio.
        $link = 'See <a href="' . htmlspecialchars($base, ENT_QUOTES)
              . '" rel="nofollow noopener me">' . htmlspecialchars($host, ENT_QUOTES)
              . '</a> for more.';
        $bio = $bio === '' ? $link : $bio . '<br><br>' . $link;
    }

    // ROLL CALL: append the fediverse.info directory hashtags (#fedi22 + the
    // admin's topics) so directory crawlers reading the bio can list the blog.
    $rc = sv_rollcall_tags($settings);
    if ($rc) {
        $line = htmlspecialchars('#' . implode(' #', $rc), ENT_QUOTES);
        $bio  = $bio === '' ? $line : $bio . '<br><br>' . $line;
    }

    return $bio;
}

/**
 * ROLL CALL — fediverse.info people-directory opt-in (0.7.439).
 *
 * Returns the hashtag names (no '#') the actor bio carries when the admin has
 * flipped ROLL CALL on: always 'fedi22' (the directory's consent tag) plus
 * the admin's topic tags (default 'photography'). Empty array = OFF —
 * listing is a switch you flip, never a default we flip.
 */
function sv_rollcall_tags(array $settings): array {
    if (($settings['fediverse_rollcall'] ?? '0') !== '1') return [];
    $raw  = (string)($settings['fediverse_rollcall_topics'] ?? 'photography');
    $tags = ['fedi22'];
    foreach (preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) as $t) {
        $t = preg_replace('/[^A-Za-z0-9_]/', '', ltrim($t, '#'));
        if ($t !== '' && strcasecmp($t, 'fedi22') !== 0 && !in_array($t, $tags, true)) $tags[] = $t;
    }
    if (count($tags) === 1) $tags[] = 'photography';   // never list bare, topicless
    return $tags;
}

/**
 * ROLL CALL — submit (or withdraw) the blog's handle to the fediverse.info
 * people directory on the admin's behalf. One deliberate call per admin save —
 * never bulk, never automatic. The directory fetches our actor profile live and
 * verifies #fedi22 itself, so consent still lives in OUR bio, not this call.
 *
 * ⚠ Undocumented endpoint (their web form uses it; no published API). FAIL
 * SOFT: any error degrades to the manual ADD ME flow — it must never block
 * the settings save. Returns [bool ok, string message-for-the-admin].
 *
 * @param string $mode 'validate' = enroll, 'remove' = delist.
 */
function sv_rollcall_submit(array $settings, string $mode): array {
    $acct = '@' . sv_handle($settings) . '@' . sv_domain($settings);
    $url  = 'https://fediverse.info/api/_meta-api/explore/people/'
          . ($mode === 'remove' ? 'remove' : 'validate');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['acct' => $acct]),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json',
                                   'Accept: application/json',
                                   // This is the exact endpoint fediverse.info's own
                                   // /people "Add me" box posts to; send the same
                                   // same-origin Origin/Referer the browser form does.
                                   'Origin: https://fediverse.info',
                                   'Referer: https://fediverse.info/people'],
        CURLOPT_USERAGENT      => 'SnapSmack/' . SNAPSMACK_VERSION_SHORT . ' (+https://snapsmack.ca)',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);

    // Breadcrumb for post-mortem — same FEDIVERSE error_log convention used by
    // sv fetch/sig above. Captures the exact response so a "didn't take" save can
    // be diagnosed from the PHP error log (curl/SSL error vs HTTP code vs body).
    error_log('FEDIVERSE rollcall: mode=' . $mode . ' acct=' . $acct
              . ' http=' . $code . ($err !== '' ? ' curlerr=' . $err : '')
              . ' body=' . substr(is_string($body) ? $body : var_export($body, true), 0, 300));

    if ($body === false || $code === 0) {
        return [false, "couldn't reach fediverse.info (" . ($err ?: 'network error') . ')'];
    }
    $json = json_decode((string)$body, true);
    // Response shapes (captured live from their form, 0.7.440):
    //   success  → JSON ARRAY of the hashtags they read live from our bio,
    //              e.g. ["#fedi22","#photography"]. Stray "#039" entries are
    //              apostrophe HTML-entities their parser scrapes out — ignore.
    //   error    → {"message":"..."} object.
    $obj_msg = (is_array($json) && isset($json['message'])) ? (string)$json['message'] : '';
    $tags = [];
    if (is_array($json) && $obj_msg === '') {
        foreach ($json as $t) {
            $t = is_string($t) ? trim($t) : '';
            if ($t !== '' && $t[0] === '#' && stripos($t, '#039') !== 0) $tags[] = $t;
        }
    }
    if ($code >= 200 && $code < 300) {
        if ($mode === 'remove') {
            return [true, $obj_msg !== '' ? $obj_msg : 'delisted'];
        }
        // A genuine listing echoes #fedi22 back from our live bio.
        foreach ($tags as $t) {
            if (strcasecmp($t, '#fedi22') === 0) {
                return [true, 'listed under ' . implode(' ', $tags)];
            }
        }
        if ($obj_msg !== '') return [true, $obj_msg];
        // 2xx but the consent tag wasn't echoed — they couldn't see #fedi22 yet.
        return [false, 'directory did not find #fedi22 in your live bio yet'
                       . ($tags ? ' (it saw: ' . implode(' ', $tags) . ')' : '')];
    }
    return [false, $obj_msg !== '' ? "they said: \"{$obj_msg}\"" : "HTTP {$code}"];
}

/**
 * Resolve the blog avatar as an ActivityStreams Image, or null.
 *
 * skin_avatar is a PER-SKIN setting stored prefixed ("<skin>__skin_avatar");
 * the bare key is empty in raw snap_settings, so we apply the active skin's
 * overlay first (exactly like the front end does). The file must exist on disk
 * — we never advertise a broken icon — and the mediaType is derived from the
 * extension (Pixelfed/Mastodon reject a PNG served as image/jpeg).
 */
function sv_avatar(array $settings): ?array {
    $slug = trim($settings['active_skin'] ?? '');
    $s = $settings;
    if ($slug !== '') {
        if (!function_exists('snapsmack_apply_skin_settings')) {
            @require_once __DIR__ . '/skin-settings.php';
        }
        if (function_exists('snapsmack_apply_skin_settings')) {
            snapsmack_apply_skin_settings($s, $slug);
        }
    }
    $path = trim($s['skin_avatar'] ?? '');
    if ($path === '') return null;
    $abs = dirname(__DIR__) . '/' . ltrim($path, '/');  // core/.. = site root
    if (!is_file($abs)) return null;
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
              'gif' => 'image/gif', 'webp' => 'image/webp'];
    return [
        'type'      => 'Image',
        'mediaType' => $types[$ext] ?? 'image/jpeg',
        'url'       => sv_base($settings) . ltrim($path, '/'),
    ];
}

/** WebFinger JRD for acct:<handle>@<domain>. Returns null on mismatch. */
/**
 * Public human-facing profile URL — the address a Pixelfed user expects for a
 * profile (instance/username). This page content-negotiates: a browser gets a
 * Pixelfed-faithful HTML profile, a fediverse server gets the actor JSON.
 */
function sv_profile_url(array $settings): string {
    if (!empty($settings['_ap_profile_url'])) return (string)$settings['_ap_profile_url'];
    return rtrim(sv_base($settings), '/') . '/' . rawurlencode(sv_handle($settings));
}

/**
 * 719D "STAGE NAME": the @handle@<relay domain> alias, spoke side.
 * The alias domain is the relay's host (photoblogs.fyi for the network). The
 * alias is ON only when the owner switched it on in Fediverse Config AND the
 * hub confirmed it answers for this blog (the enable handler checks that).
 * The actor's own domain never changes; only the WebFinger subject does —
 * that is exactly how Mastodon's handle-domain / server-domain split works.
 */
function sv_alias_domain(array $settings): string {
    $h = strtolower((string)(parse_url(sv_relay_actor_url($settings), PHP_URL_HOST) ?: ''));
    return ($h !== '' && $h !== strtolower(sv_domain($settings))) ? $h : '';
}

function sv_alias_enabled(array $settings): bool {
    return (string)($settings['fediverse_alias_enabled'] ?? '0') === '1' && sv_alias_domain($settings) !== '';
}

/** The acct: this blog calls itself — the alias when it is on, its own domain otherwise. */
function sv_acct(array $settings): string {
    $dom = sv_alias_enabled($settings) ? sv_alias_domain($settings) : sv_domain($settings);
    return 'acct:' . sv_handle($settings) . '@' . $dom;
}

function sv_webfinger(string $resource, array $settings, ?PDO $pdo = null): ?array {
    $res = trim($resource);
    if (function_exists('sc_curator_is_hub') && sc_curator_is_hub($settings)
        && strcasecmp($res, 'acct:curator@photoblogs.fyi') === 0) {
        $curator = sc_curator_settings(null, $settings, false);
        $actor = sv_actor_url($curator);
        return ['subject'=>'acct:curator@photoblogs.fyi','aliases'=>[$actor,sv_profile_url($curator)],'links'=>[
            ['rel'=>'self','type'=>'application/activity+json','href'=>$actor],
            ['rel'=>'http://webfinger.net/rel/profile-page','type'=>'text/html','href'=>sv_profile_url($curator)],
        ]];
    }
    $own_domain = strtolower(sv_domain($settings));
    $own_acct   = 'acct:' . sv_handle($settings) . '@' . $own_domain;
    $alias_acct = sv_alias_enabled($settings) ? strtolower(sv_acct($settings)) : '';
    // This blog, asked by either of its names. Subject = the alias when it is on,
    // so a remote that found us via our own domain learns the handle to display.
    if (strcasecmp($res, $own_acct) === 0 || ($alias_acct !== '' && strcasecmp($res, $alias_acct) === 0)) {
        return [
            'subject' => $alias_acct !== '' ? $alias_acct : $own_acct,
            'aliases' => [sv_actor_url($settings), sv_profile_url($settings), rtrim(sv_base($settings), '/')],
            'links'   => [
                ['rel' => 'self', 'type' => 'application/activity+json', 'href' => sv_actor_url($settings)],
                ['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html',
                 'href' => sv_profile_url($settings)],
            ],
        ];
    }
    // Hub side: acct:<member handle>@<this relay's domain> → the member's own actor.
    // Only ACTIVE roster rows answer (sc_relay_alias_lookup); a blog that left or
    // was blocked stops being reachable under the network name at once.
    if ($pdo !== null && function_exists('sc_relay_is_hub') && sc_relay_is_hub($settings)
        && preg_match('/^acct:([a-z0-9_]{1,60})@(.+)$/i', $res, $m)
        && strtolower(rtrim($m[2], '.')) === $own_domain) {
        $row = sc_relay_alias_lookup($pdo, $m[1]);
        if ($row) {
            $actor = (string)$row['actor_url'];
            $site  = 'https://' . strtolower((string)$row['domain']) . '/';
            return [
                'subject' => 'acct:' . $row['alias_handle'] . '@' . $own_domain,
                'aliases' => [$actor, $site],
                'links'   => [
                    ['rel' => 'self', 'type' => 'application/activity+json', 'href' => $actor],
                    ['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html', 'href' => $site],
                ],
            ];
        }
    }
    return null;
}

/**
 * Remote-follow doorway for the public profile's Follow button. A VISITOR (a
 * user of some other instance, not logged in here) gives their handle; we
 * webfinger THEIR instance for its ostatus subscribe template and hand it our
 * actor uri, so they land on their own server to confirm following us — the
 * exact flow Pixelfed/Mastodon use when you follow a profile from outside.
 * Returns the redirect URL, or null if the handle can't be resolved.
 */
function sv_remote_follow_url(string $visitor_handle, array $settings): ?string {
    $h = ltrim(trim($visitor_handle), '@');
    if (!preg_match('/^([^@\s\/]+)@([^@\s\/]+\.[^@\s\/]+)$/', $h, $m)) return null;
    $doc = sv_fetch_ap('https://' . $m[2] . '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $h));
    if (!is_array($doc)) return null;
    foreach (($doc['links'] ?? []) as $l) {
        if (($l['rel'] ?? '') === 'http://ostatus.org/schema/1.0/subscribe' && !empty($l['template'])) {
            $url = str_replace('{uri}', rawurlencode(sv_actor_url($settings)), (string)$l['template']);
            // SECAUDIT 047: the subscribe template comes from the visitor-supplied
            // instance; only redirect to an https URL on that SAME instance, so a
            // hostile webfinger can't turn our Follow button into an open redirect.
            $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
            $host   = strtolower((string)parse_url($url, PHP_URL_HOST));
            if ($scheme === 'https' && $host === strtolower($m[2])) {
                return $url;
            }
            return null;
        }
    }
    return null;
}

/** The actor (Person) document. One blog = one actor = the site itself. */
function sv_actor_doc(PDO $pdo, array &$settings): array {
    $actor = sv_actor_url($settings);
    $doc = [
        '@context' => [
            'https://www.w3.org/ns/activitystreams',
            'https://w3id.org/security/v1',
            [
                // 0.7.403: declare the extension terms the actor emits so a
                // JSON-LD-normalising remote doesn't silently drop them —
                // including attachment PropertyValue + pronouns and the toot: set.
                'toot'                      => 'http://joinmastodon.org/ns#',
                'schema'                    => 'http://schema.org#',
                'PropertyValue'             => 'schema:PropertyValue',
                'value'                     => 'schema:value',
                'manuallyApprovesFollowers' => 'as:manuallyApprovesFollowers',
                'discoverable'              => 'toot:discoverable',
                'indexable'                 => 'toot:indexable',
                'featured'                  => ['@id' => 'toot:featured',     '@type' => '@id'],
                'featuredTags'              => ['@id' => 'toot:featuredTags', '@type' => '@id'],
            ],
        ],
        'id'                => $actor,
        'type'              => 'Person',
        'preferredUsername' => sv_handle($settings),
        'name'              => html_entity_decode((string)((trim((string)($settings['fediverse_display_name'] ?? '')) !== '') ? $settings['fediverse_display_name'] : ($settings['site_name'] ?? 'SNAPSMACK')), ENT_QUOTES | ENT_HTML5),
        'summary'           => sv_actor_summary($settings),
        'url'               => sv_profile_url($settings),
        'inbox'             => sv_inbox_url($settings),
        'outbox'            => sv_outbox_url($settings),
        'followers'         => sv_followers_url($settings),
        'following'         => sv_following_url($settings),
        'featured'          => sv_featured_url($settings),
        'featuredTags'      => sv_featured_tags_url($settings),
        'endpoints'         => ['sharedInbox' => sv_inbox_url($settings)],
        'manuallyApprovesFollowers' => false,
        'discoverable'      => true,
        'indexable'         => true,
    ];

    $icon = sv_avatar($settings);
    if ($icon !== null) $doc['icon'] = $icon;

    // 719D (FED UP function 2): MOVING FROM. When the owner is bringing an old
    // fediverse account here, the OLD actor's URL goes in alsoKnownAs — that is
    // the one thing a Move from the old server checks before followers are
    // re-pointed at this blog. Owner-typed, https only, blank = absent. This is
    // the only writer of alsoKnownAs; the alias (STAGE NAME) never touches it.
    $aka = [];
    foreach (preg_split('/[\s,]+/', (string)($settings['fediverse_moving_from'] ?? '')) as $old_actor) {
        $old_actor = trim($old_actor);
        if ($old_actor !== '' && preg_match('~^https://[^\s/]+/\S+$~', $old_actor)) $aka[] = $old_actor;
    }
    if ($aka) $doc['alsoKnownAs'] = array_values(array_unique($aka));

    $pub = sv_ensure_keys($pdo, $settings);
    if ($pub !== '') {
        $doc['publicKey'] = [
            'id'           => sv_key_id($settings),
            'owner'        => $actor,
            'publicKeyPem' => $pub,
        ];
    }

    // 0.7.403: profile metadata rows (Mastodon/Pixelfed PropertyValue). A website
    // link (HTML <a> so it's clickable + rel=me verifiable) and free-text pronouns.
    // The @context above declares schema:PropertyValue/value so these survive
    // JSON-LD normalisation on the remote. Website defaults to site_url; pronouns
    // only appear once set (smack-fediverse-portal.php field).
    $attach = [];
    $site = trim((string)($settings['fediverse_website'] ?? $settings['site_url'] ?? ''));
    if ($site !== '') {
        if (!preg_match('~^https?://~i', $site)) $site = 'https://' . ltrim($site, '/');
        $host = parse_url($site, PHP_URL_HOST) ?: $site;
        $attach[] = [
            'type'  => 'PropertyValue',
            'name'  => 'Website',
            'value' => '<a href="' . htmlspecialchars($site, ENT_QUOTES)
                     . '" rel="me nofollow noopener noreferrer" target="_blank">'
                     . htmlspecialchars($host, ENT_QUOTES) . '</a>',
        ];
    }
    $pronouns = trim((string)($settings['fediverse_pronouns'] ?? ''));
    if ($pronouns !== '') {
        $attach[] = [
            'type'  => 'PropertyValue',
            'name'  => 'Pronouns',
            'value' => htmlspecialchars($pronouns, ENT_QUOTES),
        ];
    }
    if ($attach) $doc['attachment'] = $attach;

    return $doc;
}

/** Followers collection (totalItems only — member list stays private). */
function sv_followers_doc(PDO $pdo, array $settings): array {
    $total = 0;
    try {
        $total = (int)$pdo->query(
            "SELECT COUNT(*) FROM snap_ap_followers WHERE is_active = 1"
        )->fetchColumn();
    } catch (Exception $e) { /* table may not exist yet */ }
    return [
        '@context'   => 'https://www.w3.org/ns/activitystreams',
        'id'         => sv_followers_url($settings),
        'type'       => 'OrderedCollection',
        'totalItems' => $total,
    ];
}

/** Following collection — accounts the blog actor follows (totalItems only;
 *  the list stays private, mirroring the followers collection). */
function sv_following_doc(array $settings, ?PDO $pdo = null): array {
    $total = 0;
    if ($pdo !== null) {
        try {
            if (($settings['_ap_actor_role'] ?? 'primary') === 'curator') {
                $total = (int)$pdo->query("SELECT COUNT(*) FROM snap_curator_directory c
                    JOIN snap_ap_following f ON f.id=c.follow_row_id WHERE f.state='accepted'")->fetchColumn();
            } else {
                // Ordinary blog installs do not create the curator-only table.
                // Referring to that absent table made /ap/following catch the SQL
                // error and publicly report zero even while real rows existed.
                $has_curator = (bool)$pdo->query("SELECT 1 FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='snap_curator_directory' LIMIT 1")->fetchColumn();
                $sql = "SELECT COUNT(*) FROM snap_ap_following f WHERE f.state='accepted'";
                if ($has_curator) {
                    $sql .= " AND NOT EXISTS (SELECT 1 FROM snap_curator_directory c WHERE c.follow_row_id=f.id)";
                }
                $total = (int)$pdo->query($sql)->fetchColumn();
            }
        } catch (Exception $e) { /* table may not exist yet */ }
    }
    return [
        '@context'   => 'https://www.w3.org/ns/activitystreams',
        'id'         => sv_following_url($settings),
        'type'       => 'OrderedCollection',
        'totalItems' => $total,
    ];
}

/** Featured collection — posts pinned to the profile (Pixelfed "featured").
 *  Lists the pinned Note ids newest-first, capped, as an OrderedCollection. */
function sv_featured_doc(PDO $pdo, array $settings): array {
    $items = [];
    try {
        $rows = $pdo->query(
            "SELECT id FROM snap_posts
             WHERE is_pinned = 1 AND status = 'published' AND created_at <= NOW()
             ORDER BY created_at DESC LIMIT 20"
        )->fetchAll(PDO::FETCH_COLUMN);
        $base = sv_base($settings);
        foreach ($rows as $pid) {
            $items[] = $base . 'ap/note/p/' . (int)$pid . sv_gen_suffix($settings);
        }
    } catch (Exception $e) { /* is_pinned column may lag on a fresh install */ }
    return [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => sv_featured_url($settings),
        'type'         => 'OrderedCollection',
        'totalItems'   => count($items),
        'orderedItems' => $items,
    ];
}

/** Featured tags collection — the actor's most-used hashtags as Hashtag items,
 *  the way Pixelfed/Mastodon surface a profile tag cloud. Frequency-derived, so
 *  no pin table is needed. */
function sv_featured_tags_doc(PDO $pdo, array $settings): array {
    $items = [];
    try {
        $base = sv_base($settings);
        $rows = $pdo->query(
            "SELECT t.tag, t.slug, COUNT(*) c
             FROM snap_image_tags it JOIN snap_tags t ON t.id = it.tag_id
             GROUP BY t.id ORDER BY c DESC, t.tag ASC LIMIT 10"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $t) {
            $items[] = [
                'type' => 'Hashtag',
                'href' => $base . '?tag=' . rawurlencode($t['slug']),
                'name' => '#' . preg_replace('/\s+/', '', (string)$t['tag']),
            ];
        }
    } catch (Exception $e) { /* tag tables optional */ }
    return [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => sv_featured_tags_url($settings),
        'type'         => 'OrderedCollection',
        'totalItems'   => count($items),
        'orderedItems' => $items,
    ];
}

// ─── Outbound Follow (0.7.356) — the blog actor follows people ──────────────
// Reach mechanics: following a photographer lands the blog in THEIR
// notifications — that's how follow-backs happen. Publisher-only: we ingest
// nothing from the accounts we follow (no reader, no timeline).

/** Resolve @user@host to an actor URL via the remote server's webfinger. */
function sv_webfinger_lookup(string $handle): ?string {
    $handle = ltrim(trim($handle), '@');
    if (!preg_match('/^([^@\s\/]+)@([^@\s\/]+\.[^@\s\/]+)$/', $handle, $m)) return null;
    $doc = sv_fetch_ap('https://' . $m[2] . '/.well-known/webfinger?resource='
                       . rawurlencode('acct:' . $handle));
    foreach (($doc['links'] ?? []) as $l) {
        if (($l['rel'] ?? '') === 'self' && !empty($l['href'])
            && stripos((string)($l['type'] ?? ''), 'activity') !== false) {
            return (string)$l['href'];
        }
    }
    return null;
}

/**
 * Send a Direct Message as the blog actor. $target is @user@host or an actor
 * URL; $body is plain text; $media_url optionally attaches one image (e.g. a
 * photo or a shared-post link handled by the caller). Direct visibility: the
 * recipient only, a Mention tag, and NO Public — a private message. Delivered +
 * stored. Fediverse DMs are NOT end-to-end encrypted; the UI says so.
 * The Note id is under ap/dm/ which has no route, so DMs are never served to an
 * unauthenticated fetch — the recipient already has the full Note from delivery.
 *
 * @return array [bool ok, string message]
 */
function sv_send_dm(PDO $pdo, array $settings, string $target, string $body,
                    ?string $media_url = null, ?string $in_reply_to = null): array {
    $target = trim($target);
    $body   = trim($body);
    if ($target === '') return [false, 'Give me a recipient (@user@host or an actor URL).'];
    if ($body === '' && ($media_url === null || $media_url === '')) return [false, 'Nothing to send.'];

    $actor_url = (stripos($target, 'https://') === 0) ? $target : sv_webfinger_lookup($target);
    if ($actor_url === null || $actor_url === '') return [false, 'Could not resolve "' . $target . '".'];
    if ($actor_url === sv_actor_url($settings)) return [false, 'You can\'t DM yourself.'];

    $doc = sv_fetch_ap($actor_url, $settings);
    if (!is_array($doc) || empty($doc['inbox']) || empty($doc['id'])) {
        return [false, 'Fetched the actor but it has no usable inbox.'];
    }
    $inbox = trim((string)($doc['endpoints']['sharedInbox'] ?? ''));
    if ($inbox === '') $inbox = (string)$doc['inbox'];
    if (!sv_url_is_public($inbox)) return [false, 'That account inbox is not reachable.'];
    $handle = ($doc['preferredUsername'] ?? 'someone') . '@' . (parse_url($actor_url, PHP_URL_HOST) ?: '');

    $note_id = sv_base($settings) . 'ap/dm/' . bin2hex(random_bytes(10)); // never served (private)
    $now     = gmdate('Y-m-d\TH:i:s\Z');
    $content = '<p>' . nl2br(htmlspecialchars($body, ENT_QUOTES)) . '</p>';

    $note = [
        'id'           => $note_id,
        'type'         => 'Note',
        'attributedTo' => sv_actor_url($settings),
        'to'           => [$actor_url],
        'cc'           => [],
        'published'    => $now,
        'content'      => $content,
        'tag'          => [['type' => 'Mention', 'href' => $actor_url, 'name' => '@' . $handle]],
    ];
    $thread_obj = [];
    if ($in_reply_to !== null && $in_reply_to !== '') $thread_obj['inReplyTo'] = $in_reply_to;
    [$context, $conversation, $normalized_reply, $thread_key] = sv_dm_thread_metadata($pdo, $thread_obj, $actor_url);
    if ($normalized_reply !== '') $note['inReplyTo'] = $normalized_reply;
    if ($context !== '') $note['context'] = $context;
    if ($conversation !== '') $note['conversation'] = $conversation;
    if ($media_url !== null && $media_url !== '') {
        $note['attachment'] = [[
            'type'      => 'Document',
            'mediaType' => sv_media_type($media_url),
            'url'       => $media_url,
        ]];
    }
    $create = [
        '@context'  => 'https://www.w3.org/ns/activitystreams',
        'id'        => $note_id . '/activity',
        'type'      => 'Create',
        'actor'     => sv_actor_url($settings),
        'published' => $now,
        'to'        => [$actor_url],
        'cc'        => [],
        'object'    => $note,
    ];
    sv_queue_delivery($pdo, $inbox, json_encode($create, JSON_UNESCAPED_SLASHES));
    sv_process_deliveries($pdo, $settings, 10);

    try {
        $pdo->prepare(
            "INSERT INTO snap_ap_dms
                (remote_actor_url, remote_handle, direction, note_id, in_reply_to, context_uri,
                 conversation_uri, thread_key, is_group, recipients_json, body, media_url, is_request, is_read)
             VALUES (?, ?, 'out', ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, 1)"
        )->execute([
            $actor_url, substr($handle, 0, 190), $note_id,
            $normalized_reply !== '' ? substr($normalized_reply, 0, 600) : null,
            $context !== '' ? substr($context, 0, 600) : null,
            $conversation !== '' ? substr($conversation, 0, 600) : null,
            substr($thread_key, 0, 190), json_encode([$actor_url], JSON_UNESCAPED_SLASHES),
            mb_substr($body, 0, 5000), $media_url,
        ]);
    } catch (Exception $e) {
        try {
            $pdo->prepare(
                "INSERT INTO snap_ap_dms
                    (remote_actor_url, remote_handle, direction, note_id, in_reply_to, body, media_url, is_request, is_read)
                 VALUES (?, ?, 'out', ?, ?, ?, ?, 0, 1)"
            )->execute([$actor_url, substr($handle, 0, 190), $note_id,
                $normalized_reply !== '' ? $normalized_reply : null, mb_substr($body, 0, 5000), $media_url]);
        } catch (Exception $ignored) { /* table may lag */ }
    }

    return [true, 'Message sent to ' . $handle . '.'];
}

/** Unsend a DM we sent: Delete/Tombstone to the recipient, mark the row deleted. */
function sv_unsend_dm(PDO $pdo, array $settings, int $dm_id): array {
    $s = $pdo->prepare("SELECT * FROM snap_ap_dms WHERE id = ? AND direction = 'out' LIMIT 1");
    $s->execute([$dm_id]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return [false, 'Unknown message (or not one you sent).'];

    $doc   = sv_fetch_ap($row['remote_actor_url'], $settings);
    $inbox = is_array($doc) ? (trim((string)($doc['endpoints']['sharedInbox'] ?? '')) ?: (string)($doc['inbox'] ?? '')) : '';
    if ($inbox !== '' && sv_url_is_public($inbox)) {
        $del = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id'       => $row['note_id'] . '#delete-' . bin2hex(random_bytes(6)),
            'type'     => 'Delete',
            'actor'    => sv_actor_url($settings),
            'to'       => [$row['remote_actor_url']],
            'object'   => ['id' => $row['note_id'], 'type' => 'Tombstone'],
        ];
        sv_queue_delivery($pdo, $inbox, json_encode($del, JSON_UNESCAPED_SLASHES));
        sv_process_deliveries($pdo, $settings, 10);
    }
    $pdo->prepare("UPDATE snap_ap_dms SET is_deleted = 1 WHERE id = ?")->execute([$dm_id]);
    return [true, 'Message unsent.'];
}

// ─── FEDIVERSE network relay (0.7.392) — join/leave the fan-out relay ───────
// The relay lets every SnapSmack blog see the whole network's public posts
// without following each one. Joining = a relay-follow (Follow with object = the
// Public collection) to the relay actor. Because we record the relay in
// snap_ap_following, its fan-out Announces ingest via the normal followed-account
// path — no new inbound code. See projects/photoblogs-relay/.

function sv_relay_actor_url(array $settings): string {
    $u = snap_site_list_address((string)($settings['photoblogs_relay_url'] ?? ''));
    // THE SnapSmack network relay is photoblogs.fyi itself (the smackcast CMS hub):
    // its actor at /ap/actor has a real inbox and turns a Follow of as:Public into a
    // relay JOIN. Every SnapSmack install points here — it populates the LOCAL reader
    // and feeds GLOBAL. The old default (the standalone relay.photoblogs.fyi box) was
    // RETIRED + decommissioned 2026-09-04; pointing here stops every install defaulting
    // to a dead inbox. An explicit photoblogs_relay_url still overrides.
    return $u !== '' ? $u : 'https://photoblogs.fyi/ap/actor';
}

/** Join the FEDIVERSE network relay. Idempotent. @return [bool ok, string msg] */
function sv_relay_join(PDO $pdo, array $settings): array {
    $relay = sv_relay_actor_url($settings);
    if ($relay === sv_actor_url($settings)) return [false, 'That is this blog.'];
    $doc = sv_fetch_ap($relay, $settings);
    if (!is_array($doc) || empty($doc['inbox'])) return [false, 'Could not reach the relay actor at ' . $relay . '.'];
    $inbox = (string)$doc['inbox'];
    if (!sv_url_is_public($inbox)) return [false, 'Relay inbox is not reachable.'];

    $follow_id = sv_actor_url($settings) . '#relayjoin-' . bin2hex(random_bytes(8));
    // Record the relay as a following row so its fan-out Announces ingest into
    // the home timeline via sv_is_following() — the trust gate is the follow.
    $pdo->prepare(
        "INSERT INTO snap_ap_following (actor_url, actor_handle, inbox_url, follow_id, state)
         VALUES (?, 'photoblogs-relay', ?, ?, 'pending')
         ON DUPLICATE KEY UPDATE inbox_url=VALUES(inbox_url), follow_id=VALUES(follow_id), state='pending', followed_at=NOW()"
    )->execute([$relay, $inbox, $follow_id]);

    $follow = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => $follow_id,
        'type'     => 'Follow',
        'actor'    => sv_actor_url($settings),
        'object'   => 'https://www.w3.org/ns/activitystreams#Public',
        'to'       => [$relay],
    ];
    sv_queue_delivery($pdo, $inbox, json_encode($follow, JSON_UNESCAPED_SLASHES));
    sv_process_deliveries($pdo, $settings, 10);

    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('photoblogs_relay_joined','1') ON DUPLICATE KEY UPDATE setting_val='1'")->execute();
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('photoblogs_relay_url',?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)")->execute([$relay]);
    return [true, 'Joined the Fediverse network relay (' . (parse_url($relay, PHP_URL_HOST) ?: $relay) . '). Pending its Accept — usually seconds. Posts from across the network will start landing in your reader.'];
}

/** Leave the relay: Undo the relay-follow, drop the row. @return [bool ok, msg] */
function sv_relay_leave(PDO $pdo, array $settings): array {
    $relay = sv_relay_actor_url($settings);
    $s = $pdo->prepare("SELECT * FROM snap_ap_following WHERE actor_url = ? LIMIT 1");
    $s->execute([$relay]);
    $row = $s->fetch(PDO::FETCH_ASSOC);

    $doc   = sv_fetch_ap($relay, $settings);
    $inbox = is_array($doc) ? (string)($doc['inbox'] ?? '') : '';
    if ($inbox !== '' && sv_url_is_public($inbox)) {
        $undo = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id'       => sv_actor_url($settings) . '#relayleave-' . bin2hex(random_bytes(6)),
            'type'     => 'Undo',
            'actor'    => sv_actor_url($settings),
            'to'       => [$relay],
            'object'   => [
                'id'     => $row['follow_id'] ?? ($relay . '#follow'),
                'type'   => 'Follow',
                'actor'  => sv_actor_url($settings),
                'object' => 'https://www.w3.org/ns/activitystreams#Public',
            ],
        ];
        sv_queue_delivery($pdo, $inbox, json_encode($undo, JSON_UNESCAPED_SLASHES));
        sv_process_deliveries($pdo, $settings, 10);
    }
    $pdo->prepare("DELETE FROM snap_ap_following WHERE actor_url = ?")->execute([$relay]);
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('photoblogs_relay_joined','0') ON DUPLICATE KEY UPDATE setting_val='0'")->execute();
    return [true, 'Left the Fediverse network relay.'];
}

/**
 * Fleet-join preflight: the reasons a spoke is NOT ready to join the network
 * relay, judged from its multisite/fediverse/status payload. Empty = ready.
 * The blank-handle and domain-as-handle checks exist because the portal once
 * pre-filled the handle with the domain — a blog must never enter the network
 * under a name its owner didn't deliberately choose.
 */
function sv_fleet_join_problems(array $status): array {
    $problems = [];
    if (empty($status['enabled'])) {
        $problems[] = 'Federation is turned OFF';
    }
    $handle = strtolower(trim((string)($status['handle'] ?? '')));
    $domain = strtolower(trim((string)($status['domain'] ?? '')));
    if ($handle === '') {
        $problems[] = 'No handle chosen — the blog is answering under the legacy site-name fallback';
    } elseif ($domain !== '') {
        $first_label = explode('.', $domain)[0];
        if ($handle === $domain
            || $handle === str_replace('.', '', $domain)
            || $handle === $first_label
            || strpos($handle, '.') !== false) {
            $problems[] = 'Handle looks like the legacy domain default (' . $handle . ') — pick a real name';
        }
    }
    return $problems;
}

/**
 * Follow a fediverse account as the blog actor. Accepts @user@host or a raw
 * actor URL. Queues a signed Follow to their inbox and records it pending;
 * the inbound Accept flips it to accepted (Reject → rejected).
 *
 * @return array [bool ok, string message]
 */
function sv_follow_actor(PDO $pdo, array $settings, string $target): array {
    $target = trim($target);
    if ($target === '') return [false, 'Give me a handle (@user@host) or an actor URL.'];

    $actor_url = (stripos($target, 'https://') === 0)
        ? $target
        : sv_webfinger_lookup($target);
    if ($actor_url === null || $actor_url === '') {
        return [false, 'Could not resolve "' . $target . '" — check the handle (format: @user@host).'];
    }
    if ($actor_url === sv_actor_url($settings)) {
        return [false, 'That is this blog. Following yourself is cheaper in therapy.'];
    }

    $doc = sv_fetch_ap($actor_url);
    if (!is_array($doc) || empty($doc['inbox']) || empty($doc['id'])) {
        return [false, 'Fetched the actor but it has no usable inbox — server may be blocking or down.'];
    }
    sv_cache_actor($pdo, $doc);
    $moved_to = sv_activity_object_uri($doc['movedTo'] ?? null);
    if ($moved_to !== '') {
        return [false, 'That account has moved to ' . $moved_to
            . '. SNAPSMACK did not transfer the follow automatically; inspect and follow the replacement explicitly.'];
    }
    $inbox = (string)$doc['inbox'];
    if (!sv_url_is_public($inbox)) return [false, 'Actor inbox is not a public URL.'];
    $canonical = (string)$doc['id'];
    $handle    = ($doc['preferredUsername'] ?? '') . '@' . (parse_url($canonical, PHP_URL_HOST) ?: '');

    $follow_id = sv_actor_url($settings) . '#follow-' . bin2hex(random_bytes(8));
    $pdo->prepare(
        "INSERT INTO snap_ap_following (actor_url, actor_handle, inbox_url, follow_id, state)
         VALUES (?, ?, ?, ?, 'pending')
         ON DUPLICATE KEY UPDATE actor_handle=VALUES(actor_handle), inbox_url=VALUES(inbox_url),
                                 follow_id=VALUES(follow_id), state='pending', followed_at=NOW()"
    )->execute([$canonical, substr($handle, 0, 190), $inbox, $follow_id]);

    $follow = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => $follow_id,
        'type'     => 'Follow',
        'actor'    => sv_actor_url($settings),
        'object'   => $canonical,
    ];
    $follow_qid = sv_queue_delivery($pdo, $inbox, json_encode($follow, JSON_UNESCAPED_SLASHES));
    // Send THIS handshake now. Draining the oldest ten generic queue rows here
    // could leave the Follow buried behind a catalogue backlog while the UI
    // claimed it had been sent, and could make one click wait through unrelated
    // network work. The normal cron remains the fallback if this exact send fails.
    sv_process_deliveries($pdo, $settings, 1, 0, $follow_qid, $follow_qid, $inbox);
    return [true, 'Follow sent to ' . $handle . ' — it shows as PENDING until their server accepts (usually seconds).'];
}

/**
 * Add missing active multisite peers to this actor's Following ledger.
 *
 * Roster synchronization makes peers visible to FEDBOARD, but historically did
 * not establish the promised peer-network follows. Additions therefore left the
 * new node isolated and every established node unaware of it. This reconciler is
 * deliberately additive and bounded: no external follow is inspected or removed,
 * rejected/manual rows are preserved, self is skipped, and cron advances at most
 * one missing peer per run to avoid a fleet-wide backfill burst.
 *
 * @return array{checked:int,followed:int,message:string}
 */
function sv_reconcile_mesh_follows(PDO $pdo, array $settings, int $limit = 1): array {
    $result = ['checked' => 0, 'followed' => 0, 'message' => ''];
    $limit = max(0, min(5, $limit));
    if ($limit === 0 || !sv_enabled($settings)) return $result;
    try {
        $table = (bool)$pdo->query("SELECT 1 FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='snap_multisite_nodes' LIMIT 1")->fetchColumn();
        if (!$table) return $result;
        $has_fedi = (bool)$pdo->query("SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='snap_multisite_nodes'
              AND COLUMN_NAME='fediverse_enabled' LIMIT 1")->fetchColumn();
        $sql = "SELECT site_url FROM snap_multisite_nodes WHERE status='active'";
        if ($has_fedi) $sql .= " AND fediverse_enabled=1";
        $sql .= " ORDER BY site_url ASC";
        $sites = $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
        // Key existing rows by actor with their STATE + age, not merely presence.
        // The old code treated ANY row as "already following", so a peer stuck at
        // pending (Follow sent, Accept never arrived) or rejected counted as done
        // and was skipped forever — the mesh could never heal those edges. We now
        // retry a MISSING peer or a STALE-PENDING handshake, while leaving a
        // fresh-pending row (still legitimately in flight) and a rejected row
        // (needs an explicit operator retry, never an automatic one) untouched.
        $existing = [];
        foreach ($pdo->query(
            "SELECT actor_url, state, followed_at FROM snap_ap_following"
        )->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $existing[snap_site_list_address((string)$r['actor_url'])] = $r;
        }
    } catch (Throwable $e) {
        $result['message'] = 'mesh roster unavailable';
        return $result;
    }
    // A pending handshake older than this never got its Accept — re-send it.
    // Comfortably longer than a healthy Accept (seconds) so we never re-follow a
    // handshake that is simply still in flight.
    $stale_pending_secs = 3600;
    $now  = time();
    $self = snap_site_list_address(rtrim(sv_actor_url($settings), '/'));
    // 716D: a peer that cannot be reached (not built yet, down, blocking) used
    // to be retried EVERY tick, forever — a webfinger + actor fetch sitting in
    // its timeouts, on every site missing that edge, 144 times a day. Failures
    // now back off per actor: 10 min, 20, 40 … capped at a day. Kept in one
    // settings row so nothing needs a new column; a success clears the entry.
    $backoff_key = 'sv_mesh_follow_backoff';
    $backoff = json_decode((string)($settings[$backoff_key] ?? ''), true);
    if (!is_array($backoff)) $backoff = [];
    $backoff_dirty = false;
    foreach ($sites as $site_url) {
        $actor = snap_site_list_address(rtrim((string)$site_url, '/')) . '/ap/actor';
        if ($actor === $self) continue;
        if (isset($existing[$actor])) {
            $st = (string)$existing[$actor]['state'];
            if ($st === 'accepted' || $st === 'rejected') continue;   // done / preserve
            // pending: skip while still in flight; only re-send once it is stale.
            $age = $now - (int)strtotime((string)$existing[$actor]['followed_at']);
            if ($age < $stale_pending_secs) continue;
        }
        if (isset($backoff[$actor]) && (int)($backoff[$actor]['next'] ?? 0) > $now) continue;
        $result['checked']++;
        [$ok, $message] = sv_follow_actor($pdo, $settings, $actor);
        $result['message'] = $message;
        if ($ok) {
            $existing[$actor] = true;
            $result['followed']++;
            if (isset($backoff[$actor])) { unset($backoff[$actor]); $backoff_dirty = true; }
        } else {
            $fails = (int)($backoff[$actor]['fails'] ?? 0) + 1;
            $wait  = min(86400, 600 * (2 ** min($fails - 1, 8)));
            $backoff[$actor] = ['fails' => $fails, 'next' => $now + $wait, 'why' => mb_substr($message, 0, 120)];
            $backoff_dirty = true;
        }
        if ($result['checked'] >= $limit) break;
    }
    if ($backoff_dirty) {
        try { sv_set_setting($pdo, $settings, $backoff_key, json_encode($backoff, JSON_UNESCAPED_SLASHES)); }
        catch (Throwable $e) {}
    }
    return $result;
}

/** Unfollow: signed Undo wrapping the original Follow, then drop the row. */
function sv_unfollow_actor(PDO $pdo, array $settings, int $row_id): array {
    $s = $pdo->prepare("SELECT * FROM snap_ap_following WHERE id = ? LIMIT 1");
    $s->execute([$row_id]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return [false, 'Unknown follow row.'];

    $undo = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => $row['follow_id'] . '#undo-' . bin2hex(random_bytes(6)),
        'type'     => 'Undo',
        'actor'    => sv_actor_url($settings),
        'object'   => [
            'id'     => $row['follow_id'],
            'type'   => 'Follow',
            'actor'  => sv_actor_url($settings),
            'object' => $row['actor_url'],
        ],
    ];
    sv_queue_delivery($pdo, $row['inbox_url'], json_encode($undo, JSON_UNESCAPED_SLASHES));
    sv_process_deliveries($pdo, $settings, 10);
    $pdo->prepare("DELETE FROM snap_ap_following WHERE id = ?")->execute([$row_id]);
    return [true, 'Unfollowed ' . ($row['actor_handle'] ?: $row['actor_url']) . '.'];
}

// ─── Pixelfed client: remote profile crawl + interactions (0.7.362) ─────────

/**
 * Normalise a remote actor into the fields the Pixelfed client renders.
 * Accepts @user@host or a raw actor URL (webfingers a handle first). Returns
 * null when the actor can't be resolved or fetched. Follower/following/post
 * counts are best-effort (collection shells are small); a null count is hidden
 * in the UI rather than shown as zero.
 */
function sv_crawl_actor(string $target): ?array {
    $target = trim($target);
    if ($target === '') return null;
    $actor_url = (stripos($target, 'https://') === 0) ? $target : sv_webfinger_lookup($target);
    if ($actor_url === null || $actor_url === '') return null;
    $doc = sv_fetch_ap($actor_url);
    if (!is_array($doc) || empty($doc['id'])) return null;

    $host   = parse_url((string)$doc['id'], PHP_URL_HOST) ?: '';
    $user   = (string)($doc['preferredUsername'] ?? '');
    $handle = ($user !== '' && $host !== '') ? '@' . $user . '@' . $host : '';

    // Avatar: `icon` may be an object, an array of objects, or a bare string.
    $avatar = '';
    $icon = $doc['icon'] ?? null;
    if (is_array($icon)) {
        if (isset($icon['url']))         $avatar = (string)$icon['url'];
        elseif (isset($icon[0]['url']))  $avatar = (string)$icon[0]['url'];
    } elseif (is_string($icon)) {
        $avatar = $icon;
    }

    $count = static function ($url): ?int {
        if (!is_string($url) || $url === '') return null;
        $c = sv_fetch_ap($url);
        return (is_array($c) && isset($c['totalItems'])) ? (int)$c['totalItems'] : null;
    };

    return [
        'id'        => (string)$doc['id'],
        'handle'    => $handle,
        'username'  => $user,
        'host'      => $host,
        'name'      => (string)($doc['name'] ?? $user),
        'summary'   => isset($doc['summary']) ? (string)$doc['summary'] : '',
        'avatar'    => $avatar,
        'url'       => (string)($doc['url'] ?? $doc['id']),
        'inbox'     => (string)($doc['inbox'] ?? ''),
        'outbox'    => (string)($doc['outbox'] ?? ''),
        'followers' => $count($doc['followers'] ?? ''),
        'following' => $count($doc['following'] ?? ''),
        'posts'     => $count($doc['outbox'] ?? ''),
    ];
}

/**
 * One outbox unit → a render-ready post, or null to skip. Only original
 * image-bearing Creates/Notes pass; boosts (Announce) and text-only notes are
 * dropped (this is a photo grid). A URL-string object is dereferenced once.
 */
function sv_outbox_item_to_post($act): ?array {
    if (!is_array($act)) return null;
    $type = $act['type'] ?? '';
    if ($type !== 'Create' && $type !== 'Note') return null;   // skip Announce/boost etc.
    $obj = ($type === 'Note') ? $act : ($act['object'] ?? null);
    if (is_string($obj)) $obj = sv_fetch_ap($obj);
    if (!is_array($obj)) return null;
    $otype = $obj['type'] ?? '';
    if ($otype !== 'Note' && $otype !== 'Image') return null;

    $images = [];
    foreach (($obj['attachment'] ?? []) as $att) {
        if (!is_array($att)) continue;
        $mt = (string)($att['mediaType'] ?? '');
        if ($mt !== '' && stripos($mt, 'image/') !== 0) continue;   // images only
        $u = $att['url'] ?? '';
        if (is_array($u)) $u = $u['href'] ?? ($u[0]['href'] ?? '');
        $u = (string)$u;
        if ($u === '') continue;
        $images[] = $u;
    }
    if (!$images) return null;

    return [
        'id'        => (string)($obj['id'] ?? ''),
        'url'       => (string)($obj['url'] ?? $obj['id'] ?? ''),
        'published' => (string)($obj['published'] ?? ''),
        'text'      => trim(strip_tags((string)($obj['content'] ?? ''))),
        'images'    => $images,
        'count'     => count($images),
    ];
}

/**
 * Walk a remote actor's paginated outbox and return up to $max recent image
 * posts, newest first — mirroring how Pixelfed's own remote-import path reads
 * an outbox (shell → first → follow `next`). Bounded by a page guard so a
 * hostile/huge outbox can't run us forever.
 */
function sv_crawl_outbox(string $outbox_url, int $max = 36): array {
    $posts = [];
    $outbox_url = trim($outbox_url);
    if ($outbox_url === '') return $posts;
    $shell = sv_fetch_ap($outbox_url);
    if (!is_array($shell)) return $posts;

    $first = $shell['first'] ?? '';
    $page_url = is_array($first) ? (string)($first['id'] ?? '') : (string)$first;
    // Some servers inline orderedItems directly on the shell (no `first`).
    $page = $page_url !== '' ? sv_fetch_ap($page_url) : $shell;

    // Walk enough pages to satisfy $max (our outbox pages are 20 units each);
    // the loop still stops the moment the outbox runs out (next=null).
    $guard = 0;
    $max_pages = max(4, (int)ceil($max / 15) + 2);
    while (is_array($page) && count($posts) < $max && $guard < $max_pages) {
        $guard++;
        $items = $page['orderedItems'] ?? ($page['items'] ?? []);
        if (is_array($items)) {
            foreach ($items as $act) {
                if (count($posts) >= $max) break;
                $p = sv_outbox_item_to_post($act);
                if ($p !== null) $posts[] = $p;
            }
        }
        $next = $page['next'] ?? '';
        $next_url = is_array($next) ? (string)($next['id'] ?? '') : (string)$next;
        if ($next_url === '' || $next_url === $page_url) break;
        $page_url = $next_url;
        $page = sv_fetch_ap($next_url);
    }
    return $posts;
}

/**
 * Like a remote object as the blog actor. Re-fetches the target's
 * author server-side to find the inbox (never trusts a client-supplied inbox),
 * delivers a signed Like. Fire-and-forget — no local state is kept for remote
 * likes here, so the client just marks the button liked.
 *
 * @return array [bool ok, string message]
 */
function sv_like_remote(PDO $pdo, array $settings, string $object_id, string $actor_url): array {
    $object_id = trim($object_id);
    $actor_url = trim($actor_url);
    if ($object_id === '' || stripos($object_id, 'https://') !== 0) return [false, 'That post has no usable id.'];
    if (stripos($actor_url, 'https://') !== 0) return [false, 'That account has no usable id.'];
    $actor = sv_fetch_ap($actor_url);
    if (!is_array($actor) || empty($actor['inbox'])) return [false, 'Could not reach that account to like.'];
    $inbox = (string)$actor['inbox'];
    if (!sv_url_is_public($inbox)) return [false, 'That account inbox is not a public URL.'];

    $like_id = sv_actor_url($settings) . '#like-' . bin2hex(random_bytes(8));
    $like = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => $like_id,
        'type'     => 'Like',
        'actor'    => sv_actor_url($settings),
        'object'   => $object_id,
    ];
    sv_queue_delivery($pdo, $inbox, json_encode($like, JSON_UNESCAPED_SLASHES));
    sv_process_deliveries($pdo, $settings, 10);
    try {
        $pdo->prepare("INSERT INTO snap_ap_outbound_likes (object_id, like_id) VALUES (?,?)
                       ON DUPLICATE KEY UPDATE like_id=VALUES(like_id)")
            ->execute([substr($object_id, 0, 500), substr($like_id, 0, 600)]);
    } catch (Exception $e) { /* table may lag */ }
    return [true, 'Liked.'];
}

/** Undo a remote Like — sends Undo{Like} and drops the state row. */
function sv_unlike_remote(PDO $pdo, array $settings, string $object_id, string $actor_url): array {
    $object_id = trim($object_id);
    $actor_url = trim($actor_url);
    $s = $pdo->prepare("SELECT like_id FROM snap_ap_outbound_likes WHERE object_id = ? LIMIT 1");
    $s->execute([$object_id]);
    $like_id = (string)($s->fetchColumn() ?: '');
    if ($like_id === '') return [false, 'You have not liked that.'];
    $actor = sv_fetch_ap($actor_url);
    if (!is_array($actor) || empty($actor['inbox'])) return [false, 'Could not reach that account.'];
    $inbox = (string)$actor['inbox'];
    if (!sv_url_is_public($inbox)) return [false, 'That account inbox is not a public URL.'];
    $undo = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => $like_id . '#undo-' . bin2hex(random_bytes(6)),
        'type'     => 'Undo',
        'actor'    => sv_actor_url($settings),
        'object'   => ['id' => $like_id, 'type' => 'Like', 'actor' => sv_actor_url($settings), 'object' => $object_id],
    ];
    sv_queue_delivery($pdo, $inbox, json_encode($undo, JSON_UNESCAPED_SLASHES));
    sv_process_deliveries($pdo, $settings, 10);
    $pdo->prepare("DELETE FROM snap_ap_outbound_likes WHERE object_id = ?")->execute([$object_id]);
    return [true, 'Like removed.'];
}

/** Has the blog liked this remote object? (like-state for the UI) */
function sv_has_liked(PDO $pdo, string $object_id): bool {
    if ($object_id === '') return false;
    try {
        $s = $pdo->prepare("SELECT 1 FROM snap_ap_outbound_likes WHERE object_id = ? LIMIT 1");
        $s->execute([$object_id]);
        return (bool)$s->fetchColumn();
    } catch (Exception $e) { return false; }
}

/**
 * Boost (Announce) a remote post. Delivered to our followers AND to the boosted
 * post's ORIGIN author — Mastodon/Pixelfed both do this, and it's what makes the
 * reblog actually register on the origin instance (its reblog count, the boost
 * showing against that post). Without the origin delivery the Announce only fans
 * out to our own followers and pixelfed.ca — the place you're looking — never
 * hears about it. Origin delivery happens even with zero followers, so boosting
 * works before you've built an audience.
 */
/**
 * Is this post nothing but video?
 *
 * Sean's ruling as REVISED on 2026-11-21, which is the rule in force:
 * SNAPSMACK never caches, proxies, re-encodes, stores or uploads video, and no
 * post originating here carries video. BOOSTING a remote post that contains
 * video IS allowed, video-only or mixed, because a boost is an Announce
 * referencing the remote object and this server never touches the bytes.
 *
 * SO THIS PREDICATE IS NOT A GATE, and nothing in the boost path calls it. It
 * answers one question for the tests that build those cases, and a future rule
 * about video ORIGINATING here will want it.
 *
 * The docblock here stated the superseded rule — "never ... BOOSTS or SHARES"
 * — after the behaviour had changed. I corrected that sentence in
 * core/media-retention.php and smack-media-proxy.php and missed the file that
 * actually implements the behaviour, which is where it mattered most. Codex
 * found it.
 *
 * VIDEO-ONLY, not video-at-all, is the distinction it draws: a post carrying a
 * photograph and a clip is a photograph post. A post with no attachments at
 * all is text, not video.
 *
 * Both shapes count as video: an attachment whose mediaType begins "video/",
 * and one whose ActivityStreams `type` is Video. A Pixelfed clip uses the
 * first; a Peertube object uses the second.
 */
function sv_post_is_video_only(?array $obj): bool {
    if (!is_array($obj)) return false;
    // An Announce or Create wrapping the real object.
    if (isset($obj['object']) && is_array($obj['object'])) { $obj = $obj['object']; }
    $att = $obj['attachment'] ?? null;
    if (is_array($att) && isset($att['url'])) { $att = [$att]; }   // a lone object
    if (!is_array($att) || !$att) return false;
    $video = 0; $other = 0;
    foreach ($att as $a) {
        if (!is_array($a)) { $other++; continue; }
        $mt   = strtolower(trim((string)($a['mediaType'] ?? '')));
        $type = strtolower(trim((string)($a['type'] ?? '')));
        if (str_starts_with($mt, 'video/') || $type === 'video') { $video++; }
        else { $other++; }
    }
    return $video > 0 && $other === 0;
}

function sv_boost_remote(PDO $pdo, array $settings, string $object_id): array {
    $object_id = trim($object_id);
    if ($object_id === '' || stripos($object_id, 'https://') !== 0) return [false, 'That post has no usable id.'];

    // Resolve the boosted post's author so we can notify the origin instance.
    $author_id    = '';
    $author_inbox = '';
    $obj = sv_fetch_ap($object_id);
    if (is_array($obj)) {
        $author_id = is_array($obj['attributedTo'] ?? null)
            ? (string)($obj['attributedTo']['id'] ?? '')
            : (string)($obj['attributedTo'] ?? '');
        if ($author_id !== '') {
            $author = sv_fetch_ap($author_id);
            if (is_array($author)) {
                $cand = trim((string)($author['endpoints']['sharedInbox'] ?? ''));
                if ($cand === '') $cand = trim((string)($author['inbox'] ?? ''));
                if ($cand !== '' && sv_url_is_public($cand)) $author_inbox = $cand;
            }
        }
    }

    // VIDEO IS NOT REFUSED HERE, and that is deliberate.
    //
    // Sean's first ruling (2026-11-20) said no boosting of video, and this
    // function refused a video-only post. He revised it on 2026-11-21: a boost
    // is an Announce that REFERENCES the remote object by id. Receiving servers
    // fetch the media from its origin; this server never touches the bytes, so
    // boosting a post that contains video re-publishes nothing.
    //
    // What stays forbidden is unchanged and enforced elsewhere: caching,
    // proxying, re-encoding, storing or uploading video, and video in posts
    // that originate here. smack-media-proxy.php's allowlist is five image
    // types and refuses everything else.
    //
    // tests/media-cache-and-timeline-have-a-ceiling-regression.php stage 9
    // proves the boost path makes no HTTP request for any video URL and writes
    // nothing to the cache, which is the property the ruling actually turns on.
    // sv_post_is_video_only() is kept because that test needs it to build the
    // case, and because a future rule about ORIGINATING video will want it.

    // TESTING WHITELIST: send the boost ONLY to whitelisted test accounts that
    // follow this blog — never Public, never the real follower crowd, not the author.
    if ((string)($settings['photochallenge_test_mode'] ?? '0') === '1' && function_exists('pc_test_allowed')) {
        $wl = sv_test_whitelist_recipients($pdo, $settings);
        if (!$wl['inboxes']) return [false, 'Test mode: no whitelisted account follows this blog yet — have your test account follow first.'];
        $targets = $wl['inboxes'];
        // Mastodon and GoToSocial discard an Announce that is addressed only
        // to an actor, even when it is POSTed directly to that actor's inbox.
        // Keep transport contained to the allow-listed direct inboxes, while
        // describing the boost itself as Public so interoperable servers admit
        // it to the recipient's home timeline. `cc` names the exact recipients.
        $announce = [
            '@context'  => 'https://www.w3.org/ns/activitystreams',
            'id'        => sv_actor_url($settings) . '#boost-' . bin2hex(random_bytes(8)),
            'type'      => 'Announce',
            'actor'     => sv_actor_url($settings),
            'published' => gmdate('Y-m-d\TH:i:s\Z'),
            'to'        => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc'        => $wl['actors'],
            'object'    => $object_id,
        ];
        $json = json_encode($announce, JSON_UNESCAPED_SLASHES);
        foreach ($targets as $inbox) sv_queue_delivery($pdo, $inbox, $json);
        sv_process_deliveries($pdo, $settings, 20);
        return [true, 'Test boost — sent only to your whitelisted test account(s).', (string)$announce['id']];
    }

    // Delivery set = followers + origin author. If we can reach neither, the
    // boost genuinely has nowhere to go.
    $targets = sv_follower_inboxes($pdo);
    if ($author_inbox !== '') $targets[] = $author_inbox;
    $targets = array_values(array_unique($targets));
    if (!$targets) return [false, 'Could not reach the post author, and you have no followers yet — nowhere to boost to.'];

    $cc = [sv_followers_url($settings)];
    if ($author_id !== '') $cc[] = $author_id;

    $announce = [
        '@context'  => 'https://www.w3.org/ns/activitystreams',
        'id'        => sv_actor_url($settings) . '#boost-' . bin2hex(random_bytes(8)),
        'type'      => 'Announce',
        'actor'     => sv_actor_url($settings),
        'published' => gmdate('Y-m-d\TH:i:s\Z'),
        'to'        => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc'        => $cc,
        'object'    => $object_id,
    ];
    $json = json_encode($announce, JSON_UNESCAPED_SLASHES);
    foreach ($targets as $inbox) sv_queue_delivery($pdo, $inbox, $json);
    sv_process_deliveries($pdo, $settings, 20);

    return [true, $author_inbox !== ''
        ? 'Boosted — sent to the post author and your followers.'
        : 'Boosted to your followers.', (string)$announce['id']];
}

/**
 * Un-boost (Undo Announce) a remote post — retract a prior boost from our
 * followers and the origin author, mirroring sv_boost_remote's delivery set.
 * Fire-and-forget like the boost itself: the Undo is built from the object id
 * (there is no boost-state table), and an Undo for a boost the remote never saw
 * is a harmless no-op there.
 *
 * @return array [bool ok, string message]
 */
function sv_unboost_remote(PDO $pdo, array $settings, string $object_id, string $announce_id = ''): array {
    $object_id = trim($object_id);
    if ($object_id === '' || stripos($object_id, 'https://') !== 0) return [false, 'That post has no usable id.'];

    // Resolve the origin author (same as the boost) so the retraction reaches the
    // instance whose reblog count we bumped.
    $author_id    = '';
    $author_inbox = '';
    $obj = sv_fetch_ap($object_id);
    if (is_array($obj)) {
        $author_id = is_array($obj['attributedTo'] ?? null)
            ? (string)($obj['attributedTo']['id'] ?? '')
            : (string)($obj['attributedTo'] ?? '');
        if ($author_id !== '') {
            $author = sv_fetch_ap($author_id);
            if (is_array($author)) {
                $cand = trim((string)($author['endpoints']['sharedInbox'] ?? ''));
                if ($cand === '') $cand = trim((string)($author['inbox'] ?? ''));
                if ($cand !== '' && sv_url_is_public($cand)) $author_inbox = $cand;
            }
        }
    }

    $targets = sv_follower_inboxes($pdo);
    if ($author_inbox !== '') $targets[] = $author_inbox;
    $targets = array_values(array_unique($targets));
    if (!$targets) return [false, 'Nowhere to send the un-boost — no followers and the author is unreachable.'];

    $cc = [sv_followers_url($settings)];
    if ($author_id !== '') $cc[] = $author_id;

    $undo = [
        '@context'  => 'https://www.w3.org/ns/activitystreams',
        'id'        => sv_actor_url($settings) . '#unboost-' . bin2hex(random_bytes(8)),
        'type'      => 'Undo',
        'actor'     => sv_actor_url($settings),
        'published' => gmdate('Y-m-d\TH:i:s\Z'),
        'to'        => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc'        => $cc,
        'object'    => [
            'type'   => 'Announce',
            'actor'  => sv_actor_url($settings),
            'object' => $object_id,
        ],
    ];
    if ($announce_id !== '') $undo['object']['id'] = $announce_id;
    $json = json_encode($undo, JSON_UNESCAPED_SLASHES);
    foreach ($targets as $inbox) sv_queue_delivery($pdo, $inbox, $json);
    sv_process_deliveries($pdo, $settings, 20);

    return [true, 'Un-boosted — retraction sent to your followers' . ($author_inbox !== '' ? ' and the post author.' : '.')];
}

/**
 * Reply to a remote object as the blog actor. The reply gets a DURABLE row and
 * a real permalink (/ap/note/r/<token>) so it dereferences, threads, and the
 * other person can reply back — retiring the old fire-and-forget id.
 *
 * @return array [bool ok, string message]
 */
function sv_reply_remote(PDO $pdo, array $settings, string $object_id, string $actor_url, string $content): array {
    $object_id = trim($object_id);
    $actor_url = trim($actor_url);
    $content   = trim($content);
    if ($object_id === '' || stripos($object_id, 'https://') !== 0) return [false, 'That post has no usable id.'];
    if ($content === '') return [false, 'Write something first.'];
    if (mb_strlen($content) > 2000) $content = mb_substr($content, 0, 2000);
    $actor = sv_fetch_ap($actor_url);
    if (!is_array($actor) || empty($actor['inbox']) || empty($actor['id'])) return [false, 'Could not reach that account to reply.'];
    $inbox = (string)$actor['inbox'];
    if (!sv_url_is_public($inbox)) return [false, 'That account inbox is not a public URL.'];

    $their_id     = (string)$actor['id'];
    $their_user   = (string)($actor['preferredUsername'] ?? '');
    $their_handle = $their_user . '@' . (parse_url($their_id, PHP_URL_HOST) ?: '');

    $token = bin2hex(random_bytes(12));
    try {
        $pdo->prepare(
            "INSERT INTO snap_ap_outbound_replies (token, in_reply_to, to_actor_url, to_handle, content)
             VALUES (?,?,?,?,?)"
        )->execute([$token, substr($object_id, 0, 500), substr($their_id, 0, 500), substr($their_handle, 0, 190), $content]);
    } catch (Exception $e) { return [false, 'Could not save the reply.']; }

    $note = sv_outbound_reply_doc($pdo, $token, $settings);
    if ($note === null) return [false, 'Could not build the reply.'];
    $create = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => $note['id'] . '/activity',
        'type'     => 'Create',
        'actor'    => sv_actor_url($settings),
        'to'       => $note['to'],
        'cc'       => $note['cc'],
        'object'   => $note,
    ];
    sv_queue_delivery($pdo, $inbox, json_encode($create, JSON_UNESCAPED_SLASHES));
    sv_process_deliveries($pdo, $settings, 10);
    return [true, 'Reply sent to @' . $their_handle . '.'];
}

/** Build the dereferenceable AP Note for a stored outbound reply, or null. */
function sv_outbound_reply_doc(PDO $pdo, string $token, array $settings): ?array {
    if (!preg_match('/^[a-f0-9]{8,48}$/', $token)) return null;
    $s = $pdo->prepare("SELECT * FROM snap_ap_outbound_replies WHERE token = ? LIMIT 1");
    $s->execute([$token]);
    $r = $s->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $their_id   = (string)$r['to_actor_url'];
    $their_user = explode('@', (string)$r['to_handle'])[0];
    $safe       = nl2br(htmlspecialchars((string)$r['content'], ENT_QUOTES, 'UTF-8'));
    $permalink  = sv_base($settings) . 'ap/note/r/' . $r['token'];
    return [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => $permalink,
        'type'         => 'Note',
        'attributedTo' => sv_actor_url($settings),
        'inReplyTo'    => (string)$r['in_reply_to'],
        'published'    => gmdate('Y-m-d\TH:i:s\Z', strtotime((string)$r['published'])),
        'url'          => $permalink,
        'content'      => '<p><span class="h-card"><a href="' . htmlspecialchars($their_id, ENT_QUOTES)
                          . '">@' . htmlspecialchars($their_user, ENT_QUOTES) . '</a></span> ' . $safe . '</p>',
        'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc'           => [$their_id, sv_followers_url($settings)],
        'tag'          => [['type' => 'Mention', 'href' => $their_id, 'name' => '@' . (string)$r['to_handle']]],
    ];
}

// ─── Reader / engagement queries (for the client) ───────────────────────────

/** Recent inbound notifications joined with the actor cache, newest first. */
function sv_notifications(PDO $pdo, int $limit = 60): array {
    try {
        $s = $pdo->prepare(
            "SELECT n.*, a.name AS actor_name, a.avatar_url, a.profile_url
             FROM snap_ap_notifications n
             LEFT JOIN snap_ap_actors a ON a.actor_url = n.actor_url
             ORDER BY n.created_at DESC LIMIT " . (int)$limit
        );
        $s->execute();
        return $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) { return []; }
}

/** Count of unread notifications (badge). */
function sv_unread_count(PDO $pdo): int {
    try { return (int)$pdo->query("SELECT COUNT(*) FROM snap_ap_notifications WHERE is_read = 0")->fetchColumn(); }
    catch (Exception $e) { return 0; }
}

/** Mark all notifications read. */
function sv_mark_notifications_read(PDO $pdo): void {
    try { $pdo->exec("UPDATE snap_ap_notifications SET is_read = 1 WHERE is_read = 0"); }
    catch (Exception $e) { /* table may lag */ }
}

/** Reader feed from normalized membership, newest first (client post shape). */
function sv_reader_timeline(PDO $pdo, string $feed = 'home', int $limit = 60): array {
    $feed = in_array($feed, ['home','local','global'], true) ? $feed : 'home';
    try {
        $s = $pdo->prepare(
            "SELECT t.*, a.handle AS cached_handle, a.name AS actor_name, a.avatar_url,
                    b.handle AS booster_handle, b.name AS booster_name,
                    b.avatar_url AS booster_avatar, b.profile_url AS booster_profile
             FROM snap_ap_timeline t
             JOIN snap_ap_timeline_membership m ON m.timeline_id=t.id AND m.feed=?
             LEFT JOIN snap_ap_actors a ON a.actor_url = t.actor_url
             LEFT JOIN snap_ap_actors b ON b.actor_url = t.boosted_by
             ORDER BY COALESCE(t.published, t.fetched_at) DESC LIMIT " . (int)$limit
        );
        $s->execute([$feed]);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        // Upgrade-safe fallback until canonical sync + backfill migration land.
        try {
            $s = $pdo->prepare("SELECT t.*,a.handle AS cached_handle,a.name AS actor_name,a.avatar_url,
                    b.handle AS booster_handle,b.name AS booster_name,
                    b.avatar_url AS booster_avatar,b.profile_url AS booster_profile
                FROM snap_ap_timeline t LEFT JOIN snap_ap_actors a ON a.actor_url=t.actor_url
                LEFT JOIN snap_ap_actors b ON b.actor_url=t.boosted_by
                WHERE t.source=? ORDER BY COALESCE(t.published,t.fetched_at) DESC LIMIT " . (int)$limit);
            $s->execute([$feed]);
            $rows = $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $ignored) { return []; }
    }
    $out = [];
    foreach ($rows as $r) {
        $author_handle = sv_actor_handle_fallback((string)$r['actor_url'], (string)($r['actor_handle'] ?: ($r['cached_handle'] ?? '')));
        $booster_url = (string)($r['boosted_by'] ?? '');
        $booster_handle = $booster_url !== '' ? sv_actor_handle_fallback($booster_url, (string)($r['booster_handle'] ?? '')) : '';
        $imgs = json_decode((string)$r['media_json'], true);
        if (!is_array($imgs)) $imgs = [];
        // Inbound video (consume-not-produce). Present only when the column exists.
        $vids = array_key_exists('media_video_json', $r)
              ? json_decode((string)$r['media_video_json'], true) : [];
        if (!is_array($vids)) $vids = [];
        $attachments = array_key_exists('attachments_json', $r)
            ? json_decode((string)$r['attachments_json'], true) : [];
        if (!is_array($attachments)) $attachments = [];
        foreach ($attachments as &$attachment) {
            if (is_array($attachment) && isset($attachment['url'])) {
                $attachment['url'] = sv_media_proxy_url((string)$attachment['url']);
            }
        }
        unset($attachment);
        if (!$imgs && !$vids) continue;
        $out[] = [
            'id' => $r['object_id'], 'url' => $r['url'], 'published' => $r['published'],
            'text' => $r['content'],
            'summary' => (string)($r['summary'] ?? ''),
            'sensitive' => (bool)($r['sensitive'] ?? false),
            'visibility' => (string)($r['visibility'] ?? 'public'),
            'attachments' => $attachments,
            'images' => array_map(fn($u) => sv_media_proxy_url((string)$u), $imgs),
            'videos' => $vids, 'count' => count($imgs),
            'is_boost' => (int)$r['is_boost'],
            'author' => [
                'handle' => $author_handle, 'name' => $r['actor_name'] ?: $author_handle,
                'avatar' => sv_media_proxy_url((string)$r['avatar_url'], null, 604800), 'id' => $r['actor_url'],
                'host'   => parse_url((string)$r['actor_url'], PHP_URL_HOST) ?: '',
            ],
            'boosted_by' => $booster_url !== '' ? [
                'handle' => $booster_handle, 'name' => ($r['booster_name'] ?? '') ?: $booster_handle,
                'id' => $booster_url,
                'avatar' => sv_media_proxy_url((string)($r['booster_avatar'] ?? ''), null, 604800),
                'url' => (string)($r['booster_profile'] ?? $booster_url),
            ] : null,
        ];
    }
    return $out;
}

function sv_home_timeline(PDO $pdo, int $limit = 60): array {
    return sv_reader_timeline($pdo, 'home', $limit);
}

function sv_local_timeline(PDO $pdo, int $limit = 60): array {
    return sv_reader_timeline($pdo, 'local', $limit);
}

function sv_global_timeline(PDO $pdo, int $limit = 60): array {
    return sv_reader_timeline($pdo, 'global', $limit);
}

/** Apply the privacy proxy to normalized client rows returned by remote APIs. */
function sv_proxy_client_items(array $items): array {
    foreach ($items as &$item) {
        if (!is_array($item)) continue;
        if (isset($item['images']) && is_array($item['images'])) {
            $item['images'] = array_map(fn($u) => sv_media_proxy_url((string)$u), $item['images']);
        }
        if (isset($item['author']['avatar'])) {
            $item['author']['avatar'] = sv_media_proxy_url((string)$item['author']['avatar'], null, 604800);
        }
    }
    unset($item);
    return $items;
}

/** Return the canonical ActivityPub actor id exposed by Mastodon/Pixelfed account rows. */
function sv_account_actor_id(array $acct): string {
    foreach (['uri', 'url'] as $key) {
        $candidate = trim((string)($acct[$key] ?? ''));
        if (stripos($candidate, 'https://') === 0) return snap_site_list_address($candidate);
    }
    return '';
}

/** Decode remote HTML captions once, then hand plain text to the escaping client renderer. */
function sv_client_plain_text(string $html): string {
    return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/** Local/Global discovery: a chosen instance's public timeline via REST. */
/**
 * A remote instance's public timeline, cached briefly.
 *
 * SS-1481 finding 15. This runs when the owner's local or global tab is empty,
 * and it made TWO live JSON requests per view -- the Pixelfed endpoint, then
 * the Mastodon one as a fallback -- from two different callers, with no cache
 * at all. Refreshing an empty tab was two network round trips every time.
 *
 * Low risk, which is why it is in the efficiency group and not the first one:
 * the data is already public and the request identifies us honestly. It is
 * simply wasteful, and wasteful against someone else's server.
 *
 * The cache is OPTIONAL: pass a $pdo and it is used, leave it out and the
 * behaviour is exactly as before. Stored in snap_settings with a timestamp,
 * copying the shape core/network-alert.php:187 already uses for its 30-minute
 * poll throttle rather than introducing a second caching idea.
 *
 * ANY PROBLEM READING OR WRITING IT FALLS BACK TO A LIVE FETCH. A truncated or
 * unparseable payload is a cache miss, not corruption, and the row is capped
 * well under the column's limit so a large timeline cannot half-write itself.
 */
function sv_public_timeline(string $host, bool $local, int $limit = 30,
                            ?PDO $pdo = null, int $ttl = 600): array {
    $host = trim($host);
    if ($host === '') return [];

    $cache_key = 'fedi_public_tl_' . substr(hash('sha256',
        strtolower($host) . "\n" . ($local ? 'local' : 'global') . "\n" . $limit), 0, 40);

    if ($pdo !== null && $ttl > 0) {
        try {
            $q = $pdo->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = ? LIMIT 1");
            $q->execute([$cache_key]);
            $raw = (string)$q->fetchColumn();
            if ($raw !== '') {
                $hit = json_decode($raw, true);
                // Older cached rows omit the content warning and attachment descriptions.
                if (is_array($hit) && ($hit['version'] ?? null) === 2 && isset($hit['at'], $hit['items'])
                    && is_array($hit['items'])
                    && (time() - (int)$hit['at']) < $ttl) {
                    return $hit['items'];
                }
            }
        } catch (Throwable $e) { /* no cache: fetch live, as before */ }
    }

    $base = 'https://' . $host;
    $q = 'limit=' . max(1, min($limit, 40)) . '&only_media=true' . ($local ? '&local=true' : '');
    $rows = sv_fetch_json($base . '/api/pixelfed/v1/timelines/public?' . $q);
    if (!is_array($rows) || !$rows) $rows = sv_fetch_json($base . '/api/v1/timelines/public?' . $q);
    if (!is_array($rows)) return [];
    $out = [];
    foreach ($rows as $st) {
        if (!is_array($st)) continue;
        $imgs = [];
        foreach (($st['media_attachments'] ?? []) as $m) {
            if (is_array($m) && ($m['type'] ?? '') === 'image') {
                $u = (string)($m['url'] ?? ($m['preview_url'] ?? '')); if ($u !== '') $imgs[] = $u;
            }
        }
        if (!$imgs) continue;
        $acct = is_array($st['account'] ?? null) ? $st['account'] : [];
        $actor_id = sv_account_actor_id($acct);
        $metadata = sv_rest_photo_metadata($st);
        $out[] = [
            'id'        => (string)($st['uri'] ?? ($st['url'] ?? '')),
            'url'       => (string)($st['url'] ?? ($st['uri'] ?? '')),
            'published' => (string)($st['created_at'] ?? ''),
            'text'      => (isset($st['content_text']) && $st['content_text'] !== '')
                            ? (string)$st['content_text']
                            : sv_client_plain_text((string)($st['content'] ?? '')),
            'attachments' => $metadata['attachments'],
            'sensitive' => $metadata['sensitive'],
            'summary' => $metadata['summary'],
            'images'    => $imgs, 'count' => count($imgs),
            'author'    => [
                'handle' => (string)($acct['acct'] ?? ''),
                'name'   => (string)($acct['display_name'] ?? ($acct['username'] ?? '')),
                'avatar' => (string)($acct['avatar'] ?? ''),
                'id'     => $actor_id,
                'host'   => parse_url($actor_id, PHP_URL_HOST) ?: $host,
            ],
        ];
        if (count($out) >= $limit) break;
    }

    // Store even an EMPTY result. An instance that is down or has nothing to
    // show is the case that would otherwise be re-fetched twice on every
    // refresh, which is the worst version of this fault rather than the best.
    if ($pdo !== null && $ttl > 0) {
        $payload = json_encode(['version' => 2, 'at' => time(), 'items' => $out], JSON_UNESCAPED_SLASHES);
        if (is_string($payload) && strlen($payload) <= 60000) {
            try {
                $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                               ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
                    ->execute([$cache_key, $payload]);
            } catch (Throwable $e) { /* cache is a convenience, never a dependency */ }
        }
    }

    return $out;
}

/**
 * Public HASHTAG timeline from a chosen instance — the media posts tagged
 * #<tag>, newest-first. Mastodon AND Pixelfed both expose
 * /api/v1/timelines/tag/<tag> unauthenticated for public posts, so a
 * single-actor blog (no account on that instance) can still discover photos
 * by hashtag. Same status→row shape as sv_public_timeline(), so the client's
 * feed renderer handles it unchanged.
 */
/** Metadata retained alongside the legacy image URL list for REST photo cards. */
function sv_rest_photo_metadata(array $status): array {
    $attachments = [];
    foreach (($status['media_attachments'] ?? []) as $media) {
        if (!is_array($media) || ($media['type'] ?? '') !== 'image') continue;
        $url = (string)($media['url'] ?? ($media['preview_url'] ?? ''));
        if ($url === '') continue;
        $attachments[] = ['type' => 'image', 'description' => mb_substr((string)($media['description'] ?? ''), 0, 2000)];
    }
    return ['attachments' => $attachments,
        'sensitive' => !empty($status['sensitive']),
        'summary' => mb_substr(trim((string)($status['spoiler_text'] ?? '')), 0, 5000)];
}

/** Map a Mastodon/Pixelfed status entity to the client feed-row shape, or null if it has no image. */
function sv_map_status_row(array $st, string $fallback_host = ''): ?array {
    $metadata = sv_rest_photo_metadata($st);
    $imgs = [];
    foreach (($st['media_attachments'] ?? []) as $m) {
        if (is_array($m) && ($m['type'] ?? '') === 'image') {
            $u = (string)($m['url'] ?? ($m['preview_url'] ?? '')); if ($u !== '') $imgs[] = $u;
        }
    }
    if (!$imgs) return null;
    $acct = is_array($st['account'] ?? null) ? $st['account'] : [];
    $actor_id = sv_account_actor_id($acct);
    return [
        'id'        => (string)($st['uri'] ?? ($st['url'] ?? '')),
        'url'       => (string)($st['url'] ?? ($st['uri'] ?? '')),
        'published' => (string)($st['created_at'] ?? ''),
        'text'      => (isset($st['content_text']) && $st['content_text'] !== '')
                        ? (string)$st['content_text']
                        : sv_client_plain_text((string)($st['content'] ?? '')),
        'attachments' => $metadata['attachments'],
        'sensitive' => $metadata['sensitive'],
        'summary' => $metadata['summary'],
        'images'    => $imgs, 'count' => count($imgs),
        'author'    => [
            'handle' => (string)($acct['acct'] ?? ''),
            'name'   => (string)($acct['display_name'] ?? ($acct['username'] ?? '')),
            'avatar' => (string)($acct['avatar'] ?? ''),
            'id'     => $actor_id,
            'host'   => parse_url($actor_id, PHP_URL_HOST) ?: $fallback_host,
        ],
    ];
}

/**
 * Fetch the reply thread (descendants) for a remote status via the
 * Mastodon-compatible context API. Both Pixelfed and Mastodon expose
 * GET /api/v1/statuses/{id}/context for PUBLIC posts (no auth). Returns a list
 * of light comment rows [{name, handle, avatar, text, url, created}] oldest
 * first, or [] on any failure — the UI then just shows "No replies yet." rather
 * than erroring. Unlike sv_map_status_row this KEEPS text-only rows (replies are
 * usually plain text with no image attachment).
 */
function sv_status_replies(string $object_url): array {
    $object_url = trim($object_url);
    if ($object_url === '' || stripos($object_url, 'https://') !== 0) return [];
    $host = parse_url($object_url, PHP_URL_HOST);
    $path = (string)parse_url($object_url, PHP_URL_PATH);
    if (!$host || $path === '') return [];
    // Status id = last purely-numeric path segment (Mastodon /@user/123,
    // Pixelfed /p/user/123). Non-numeric slugs (rare) simply yield no thread.
    $segments = array_values(array_filter(explode('/', $path), 'strlen'));
    $sid = '';
    for ($i = count($segments) - 1; $i >= 0; $i--) {
        if (ctype_digit($segments[$i])) { $sid = $segments[$i]; break; }
    }
    if ($sid === '') return [];
    $host = preg_replace('/[^a-z0-9.\-]/i', '', $host);
    $ctx  = sv_fetch_json("https://{$host}/api/v1/statuses/{$sid}/context", 12);
    // Not a Mastodon/Pixelfed server (a SnapSmack blog, GoToSocial, …): read
    // the ActivityPub `replies` collection off the Note instead (OPAUDIT 015).
    if (!is_array($ctx) || empty($ctx['descendants'])) return sv_ap_replies_items($object_url);
    $out = [];
    foreach (($ctx['descendants'] ?? []) as $st) {
        if (!is_array($st)) continue;
        $acct = is_array($st['account'] ?? null) ? $st['account'] : [];
        $text = (isset($st['content_text']) && $st['content_text'] !== '')
                ? (string)$st['content_text']
                : sv_client_plain_text((string)($st['content'] ?? ''));
        if ($text === '') continue;
        $handle = (string)($acct['acct'] ?? '');
        if ($handle !== '' && strpos($handle, '@') === false) {
            $h = parse_url((string)($acct['url'] ?? ''), PHP_URL_HOST);
            if ($h) $handle .= '@' . $h;
        }
        $out[] = [
            'name'    => (string)($acct['display_name'] ?? ($acct['username'] ?? $handle)),
            'handle'  => $handle !== '' ? ('@' . ltrim($handle, '@')) : '',
            'avatar'  => (string)($acct['avatar'] ?? ''),
            'text'    => $text,
            'url'     => (string)($st['url'] ?? ($st['uri'] ?? '')),
            'created' => (string)($st['created_at'] ?? ''),
        ];
    }
    return $out;
}

/**
 * Thread items for the reader from a Note's ActivityPub `replies` collection
 * — the generic path when the origin has no Mastodon API (SnapSmack blogs).
 * Fetches the Note, then its collection (following `first` once), and maps
 * up to 40 replies: an inline Note object is used as-is, a bare id is
 * dereferenced from its origin. Authors resolve through the actor doc. Same
 * output shape as the Mastodon path so ss-pixel.js needs no change.
 */
function sv_ap_replies_items(string $object_url, int $cap = 40): array {
    $note = sv_fetch_ap($object_url);
    if (!is_array($note)) return [];
    $coll = $note['replies'] ?? null;
    if (is_string($coll) && $coll !== '') $coll = sv_fetch_ap($coll);
    if (!is_array($coll)) return [];
    $items = $coll['orderedItems'] ?? ($coll['items'] ?? null);
    if ($items === null && !empty($coll['first'])) {
        $first = is_array($coll['first']) ? $coll['first'] : sv_fetch_ap((string)$coll['first']);
        if (is_array($first)) $items = $first['orderedItems'] ?? ($first['items'] ?? []);
    }
    if (!is_array($items)) return [];
    $out = []; $actors = [];
    foreach (array_slice($items, 0, $cap) as $it) {
        $obj = is_array($it) ? $it : (is_string($it) ? sv_fetch_ap($it) : null);
        if (!is_array($obj) || ($obj['type'] ?? '') !== 'Note') continue;
        $text = sv_client_plain_text((string)($obj['content'] ?? ''));
        if ($text === '') continue;
        $aid = is_array($obj['attributedTo'] ?? null) ? (string)($obj['attributedTo']['id'] ?? '') : (string)($obj['attributedTo'] ?? '');
        if ($aid !== '' && !isset($actors[$aid])) $actors[$aid] = sv_fetch_ap($aid) ?: [];
        $a = $actors[$aid] ?? [];
        $user = (string)($a['preferredUsername'] ?? '');
        $ahost = parse_url($aid, PHP_URL_HOST) ?: '';
        $handle = $user !== '' ? $user . '@' . $ahost : '';
        $icon = is_array($a['icon'] ?? null) ? (string)($a['icon']['url'] ?? '') : '';
        $out[] = [
            'name'    => (string)(($a['name'] ?? '') ?: ($user ?: $ahost)),
            'handle'  => $handle !== '' ? '@' . $handle : '',
            'avatar'  => $icon,
            'text'    => $text,
            'url'     => (string)($obj['url'] ?? ($obj['id'] ?? '')),
            'created' => (string)($obj['published'] ?? ''),
        ];
    }
    return $out;
}

/** Map a Mastodon/Pixelfed account entity to the client account-card shape (handle = full @user@host). */
function sv_map_account_card(array $acct): array {
    $handle = (string)($acct['acct'] ?? ($acct['username'] ?? ''));
    if ($handle !== '' && strpos($handle, '@') === false) {
        $h = parse_url((string)($acct['url'] ?? ''), PHP_URL_HOST);
        if ($h) $handle .= '@' . $h;
    }
    return [
        'name'      => (string)($acct['display_name'] ?? ($acct['username'] ?? $handle)),
        'handle'    => $handle !== '' ? ('@' . ltrim($handle, '@')) : '',
        'avatar'    => (string)($acct['avatar'] ?? ''),
        'url'       => (string)($acct['url'] ?? ''),
        'followers' => isset($acct['followers_count']) ? (int)$acct['followers_count'] : null,
    ];
}

/** Map one Mastodon/Pixelfed status row to our compact photo-card shape.
 *  Returns null for text-only rows (no image attachments). Shared by the
 *  public and authenticated hashtag-timeline paths so they stay in lockstep. */
function sv_map_tag_status(array $st, string $fallback_host): ?array {
    $metadata = sv_rest_photo_metadata($st);
    $imgs = [];
    foreach (($st['media_attachments'] ?? []) as $m) {
        if (is_array($m) && ($m['type'] ?? '') === 'image') {
            $u = (string)($m['url'] ?? ($m['preview_url'] ?? '')); if ($u !== '') $imgs[] = $u;
        }
    }
    if (!$imgs) return null;
    $acct = is_array($st['account'] ?? null) ? $st['account'] : [];
    $actor_id = sv_account_actor_id($acct);
    return [
        'id'        => (string)($st['uri'] ?? ($st['url'] ?? '')),
        'url'       => (string)($st['url'] ?? ($st['uri'] ?? '')),
        'published' => (string)($st['created_at'] ?? ''),
        'text'      => (isset($st['content_text']) && $st['content_text'] !== '')
                        ? (string)$st['content_text']
                        : sv_client_plain_text((string)($st['content'] ?? '')),
        'attachments' => $metadata['attachments'],
        'sensitive' => $metadata['sensitive'],
        'summary' => $metadata['summary'],
        'images'    => $imgs, 'count' => count($imgs),
        'author'    => [
            'handle' => (string)($acct['acct'] ?? ''),
            'name'   => (string)($acct['display_name'] ?? ($acct['username'] ?? '')),
            'avatar' => (string)($acct['avatar'] ?? ''),
            'id'     => $actor_id,
            'host'   => parse_url($actor_id, PHP_URL_HOST) ?: $fallback_host,
        ],
    ];
}

function sv_hashtag_timeline(string $host, string $tag, int $limit = 40): array {
    $host = preg_replace('/[^a-z0-9.\-]/i', '', trim($host));
    $tag  = preg_replace('/[^a-z0-9_]/i', '', ltrim(trim($tag), '#'));
    if ($host === '' || $tag === '') return [];
    $base = 'https://' . $host;
    $q    = 'limit=' . max(1, min($limit, 40)) . '&only_media=true';
    $rows = sv_fetch_json($base . '/api/v1/timelines/tag/' . rawurlencode($tag) . '?' . $q);
    if (!is_array($rows) || !$rows) {
        // Pixelfed's older discovery route, then the AS2 tag collection as a
        // last resort (its items are URLs only — skipped by the media filter,
        // which is fine: we simply show nothing rather than a broken card).
        $rows = sv_fetch_json($base . '/api/pixelfed/v1/discover/tag?hashtag=' . rawurlencode($tag) . '&' . $q);
    }
    if (!is_array($rows)) return [];
    // Pixelfed's discover route wraps posts under a 'posts'/'data' key.
    if (isset($rows['posts']) && is_array($rows['posts'])) $rows = $rows['posts'];
    elseif (isset($rows['data']) && is_array($rows['data'])) $rows = $rows['data'];
    $out = [];
    foreach ($rows as $st) {
        if (!is_array($st)) continue;
        $row = sv_map_tag_status($st, $host);
        if ($row) $out[] = $row;
        if (count($out) >= $limit) break;
    }
    return $out;
}

/**
 * Authenticated hashtag timeline via the piggyback search account. Pixelfed
 * gates /api/v1/timelines/tag behind auth, so the unauthenticated public path
 * returns nothing on most instances; this runs the same endpoint with the
 * account's Bearer token on the account's own instance (a large instance = a
 * real federated tag feed). Returns null when there's no account or the call
 * fails, so the caller can fall back to the public path.
 */
function sv_authed_hashtag_timeline(PDO $pdo, array $settings, string $tag, int $limit = 40): ?array {
    $tag = preg_replace('/[^a-z0-9_]/i', '', ltrim(trim($tag), '#'));
    if ($tag === '') return null;
    $accts = sv_active_search_accounts($pdo);
    if (!$accts) return null;
    $salt = sv_search_salt($pdo, $settings);
    $lim  = max(1, min($limit, 40));
    $deadline = microtime(true) + 20.0;
    $merged = [];  // de-dupe across instances by post id/uri
    foreach ($accts as $acct) {
        if (microtime(true) > $deadline) break;
        $token = sv_search_token_decrypt((string)$acct['token_enc'], $salt);
        if ($token === '') continue;
        $host = preg_replace('/[^a-z0-9.\-]/i', '', (string)$acct['instance_host']);
        if ($host === '') continue;
        $url  = 'https://' . $host . '/api/v1/timelines/tag/' . rawurlencode($tag) . '?limit=' . $lim . '&only_media=true';
        $rows = sv_authed_get($url, $token);
        if (!is_array($rows)) continue;
        if (isset($rows['posts']) && is_array($rows['posts'])) $rows = $rows['posts'];
        elseif (isset($rows['data']) && is_array($rows['data'])) $rows = $rows['data'];
        try { $pdo->prepare("UPDATE snap_ap_search_accounts SET last_used_at = NOW() WHERE id = ?")->execute([(int)$acct['id']]); } catch (Exception $e) {}
        foreach ($rows as $st) {
            if (!is_array($st)) continue;
            $row = sv_map_tag_status($st, $host);
            if (!$row) continue;
            $key = $row['id'] !== '' ? $row['id'] : ($row['url'] !== '' ? $row['url'] : implode('|', $row['images']));
            if (!isset($merged[$key])) $merged[$key] = $row;
        }
    }
    // Accounts existed but none answered → null so the caller tries the public path.
    if (!$merged) return null;
    $out = array_values($merged);
    usort($out, function ($a, $b) { return strcmp((string)$b['published'], (string)$a['published']); });
    return array_slice($out, 0, $lim);
}

/**
 * Follow-state lookup for a resolved actor URL: returns [state, row_id] where
 * state is '', 'pending', 'accepted' or 'rejected'. Lets the client show the
 * right Follow/Pending/Unfollow control on a crawled profile.
 */
function sv_following_state(PDO $pdo, string $actor_url): array {
    if ($actor_url === '') return ['', 0];
    $s = $pdo->prepare("SELECT id, state FROM snap_ap_following WHERE actor_url = ? LIMIT 1");
    $s->execute([$actor_url]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['', 0];
    return [(string)$row['state'], (int)$row['id']];
}

/**
 * Fetch a plain-JSON document (Mastodon-compatible REST API). Separate from
 * sv_fetch_ap so we send Accept: application/json and a bigger size cap — a
 * statuses list is far larger than one Note. Same SSRF guard + IP pin.
 */
function sv_fetch_json(string $url, int $timeout = 12): ?array {
    if (!function_exists('curl_init')) return null;
    $res = sv_resolve_public($url);
    if ($res === null) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE        => $res['pin'],
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'User-Agent: SnapSmack-FEDIVERSE/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0'),
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false || $code < 200 || $code >= 300) return null;
    if (strlen($body) > 2097152) return null;   // 2MB
    $doc = json_decode($body, true);
    return is_array($doc) ? $doc : null;
}

/**
 * A remote account's recent MEDIA posts via the Mastodon-compatible REST API
 * (implemented by BOTH Pixelfed and Mastodon). This is the real way to read a
 * Pixelfed account's photos: Pixelfed's ActivityPub outbox is a bare stub
 * (totalItems only, no items/pages), so an AP outbox crawl always comes back
 * empty for Pixelfed. Steps: lookup the acct → numeric id, then pull statuses
 * with only_media. Returns [] when the instance has no REST API (pure-AP
 * servers) so the caller can fall back to the outbox crawl.
 */
function sv_masto_statuses(string $host, string $username, int $max = 36): array {
    $host = trim($host);
    $username = trim($username);
    if ($host === '' || $username === '') return [];
    $base = 'https://' . $host;

    $look = sv_fetch_json($base . '/api/v1/accounts/lookup?acct=' . rawurlencode($username));
    if (!is_array($look) || empty($look['id'])) return [];
    $acct_id = preg_replace('/[^A-Za-z0-9]/', '', (string)$look['id']);
    if ($acct_id === '') return [];

    $limit = max(1, min($max, 40));
    // Mastodon serves /api/v1/accounts/{id}/statuses publicly. Pixelfed GATES
    // that route behind auth (it returns empty for a guest) but exposes the SAME
    // data unauthenticated at /api/pixelfed/v1/... — the route its own logged-out
    // web UI uses. Try Mastodon first (covers real Mastodon), fall back to the
    // Pixelfed public route (covers Pixelfed).
    $rows  = sv_fetch_json($base . '/api/v1/accounts/' . $acct_id . '/statuses?limit=' . $limit . '&only_media=1');
    $posts = sv_masto_map_statuses(is_array($rows) ? $rows : [], $max);
    if (!$posts) {
        $rows  = sv_fetch_json($base . '/api/pixelfed/v1/accounts/' . $acct_id . '/statuses?limit=' . $limit);
        $posts = sv_masto_map_statuses(is_array($rows) ? $rows : [], $max);
    }
    return $posts;
}

/**
 * Map a Mastodon/Pixelfed status list into our render-ready post shape. Both
 * the Mastodon and the Pixelfed public routes return the same status entity
 * (Pixelfed adds `content_text`, which we prefer for a clean caption). Photos
 * only — a status with no image attachment is skipped.
 */
function sv_masto_map_statuses(array $rows, int $max): array {
    $posts = [];
    foreach ($rows as $st) {
        if (!is_array($st)) continue;
        $imgs = [];
        foreach (($st['media_attachments'] ?? []) as $m) {
            if (!is_array($m)) continue;
            if (($m['type'] ?? '') !== 'image') continue;   // photos only
            $u = (string)($m['url'] ?? ($m['preview_url'] ?? ''));
            if ($u !== '') $imgs[] = $u;
        }
        if (!$imgs) continue;
        $text = (isset($st['content_text']) && $st['content_text'] !== '')
            ? (string)$st['content_text']
            : trim(strip_tags((string)($st['content'] ?? '')));
        $metadata = sv_rest_photo_metadata($st);
        $posts[] = [
            'id'        => (string)($st['uri'] ?? ($st['url'] ?? '')),   // canonical AP id for like/reply
            'url'       => (string)($st['url'] ?? ($st['uri'] ?? '')),   // HTML permalink
            'published' => (string)($st['created_at'] ?? ''),
            'text'      => $text,
            'attachments' => $metadata['attachments'],
            'sensitive' => $metadata['sensitive'],
            'summary' => $metadata['summary'],
            'images'    => $imgs,
            'count'     => count($imgs),
        ];
        if (count($posts) >= $max) break;
    }
    return $posts;
}

/**
 * Universal recent-photo fetch for a crawled actor: Mastodon REST API first
 * (Pixelfed + Mastodon), AP outbox crawl as fallback (pure-AP servers such as
 * our own SnapSmack blog, whose outbox IS fully populated). $actor is a
 * sv_crawl_actor() result.
 */
function sv_fetch_gallery(array $actor, int $max = 36): array {
    $posts = sv_masto_statuses((string)($actor['host'] ?? ''), (string)($actor['username'] ?? ''), $max);
    if ($posts) return $posts;
    return sv_crawl_outbox((string)($actor['outbox'] ?? ''), $max);
}

// SS-1481 finding 16: sv_home_feed() was removed here. It was a live
// merge-crawl of up to 15 followed accounts on an 18-second budget, run while
// the owner waited for the Home tab. The inbound ingest timeline
// (sv_home_timeline) replaced it, and the ONLY thing still referring to it was
// tests/pixel-home-latency-regression.php asserting the Home handler never
// calls it -- 26 lines that could not run, beside a guard whose job was to stop
// them running. tests/sv-home-feed-is-gone-regression.php keeps it gone.

// ─── Notes (one published snap_image = one Note, mirroring rss.php) ─────────

/** Media type from an image file extension. */
function sv_media_type(string $file): string {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $map = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif', 'webp' => 'image/webp'];
    return $map[$ext] ?? 'image/jpeg';
}

/**
 * Pre-baked federation frame (`f_` sidecar) URL for an image, or null.
 * Pixelfed/Mastodon can't CSS-frame, so the elegant matte/border/shadow is
 * baked into `f_<file>` (client-side at post time; server-baked only inside
 * the bounded backfill window). Convention-based like t_/a_ — no schema.
 * Spec: _spec/fediverse-frame-bake-spec-v0_1.md
 */
function sv_frame_url(array $img, array $settings): ?string {
    $file = $img['img_file'] ?? '';
    if ($file === '') return null;
    $rel = snapsmack_fedi_derivative_path($file, 'frame');
    $abs = dirname(__DIR__) . '/' . $rel;   // core/.. = site root
    if (!is_file($abs)) return null;
    return sv_base($settings) . $rel;
}

/**
 * ActivityStreams focalPoint [x,y] from the stored img_focus_x/y (0..100),
 * or null when centered/absent. Lets Pixelfed's own square grid-tile crop
 * center on the composed focal point instead of dead-center.
 *   x: 0→-1 (left) .. 100→+1 (right);  y: 0(top)→+1 .. 100(bottom)→-1.
 */
function sv_focal_point(array $img): ?array {
    if (!isset($img['img_focus_x'], $img['img_focus_y'])) return null;
    $fx = (int)$img['img_focus_x']; $fy = (int)$img['img_focus_y'];
    if ($fx === 50 && $fy === 50) return null;   // center = default, omit
    return [round(($fx / 100) * 2 - 1, 3), round(1 - ($fy / 100) * 2, 3)];
}

/**
 * The FEDIVERSE BAKE (p_) — the 1080² square render carrying the curated
 * crop + frame (snapsmack_generate_fedi_bake). Convention-based, no schema:
 * thumbs/p_<basename>.jpg next to the source. Null when not (yet) baked.
 */
function sv_fedi_bake_url(array $img, array $settings): ?string {
    $file = $img['img_file'] ?? '';
    if ($file === '') return null;
    $rel = snapsmack_fedi_derivative_path($file, 'bake');
    $abs = dirname(__DIR__) . '/' . $rel;   // core/.. = site root
    if (!is_file($abs)) return null;
    return sv_base($settings) . $rel;
}

/**
 * Build one image Document attachment. Preference order:
 *   1. p_ fediverse bake — the curated square (crop + frame), 1080². The
 *      remote grid mirrors the blog's feed (Sean + Opus decision).
 *   2. f_ legacy frame bake (older convention), 3. raw file at full res.
 * focalPoint ships only with the raw file — the bakes ARE the crop.
 */
function sv_image_attachment(array $img, array $settings, string $alt = '', bool $derive = true, ?PDO $pdo = null): array {
    // Authored image descriptions take precedence over caller caption/title
    // fallbacks for singles, carousel members and longform attachments alike.
    // JSON encoding happens at the response boundary; do not HTML-escape here.
    $alt = snap_alt_value($img['img_alt'] ?? null, $alt);
    $bake  = sv_fedi_bake_url($img, $settings);
    $frame = $bake ?? sv_frame_url($img, $settings);
    $url   = $frame ?? (sv_base($settings) . ltrim($img['img_file'] ?? '', '/'));
    $type  = $frame ? 'image/jpeg' : sv_media_type($img['img_file'] ?? '');
    // $derive=false lets a carousel pass a per-image alt (or none) WITHOUT the
    // description fallback — otherwise every frame of a post whose members all
    // carry the same caption gets that whole caption repeated as its alt text.
    if ($alt === '' && $derive) {
        $alt = trim($img['img_title'] ?? '');
        if ($alt === '') $alt = trim($img['img_description'] ?? '');
    }
    $att = ['type' => 'Document', 'mediaType' => $type, 'url' => $url, 'name' => $alt];
    if ($frame === null) {   // raw file only — the bakes already ARE the crop
        $fp = sv_focal_point($img);
        if ($fp !== null) $att['focalPoint'] = $fp;
        // Dimension metadata — only trustworthy for the raw file. A frame/bake
        // pads or crops the original px, and we don't read the baked file off
        // disk here, so emitting img_width/img_height against a baked URL
        // would lie about its actual size. Raw-file case: the DB columns are
        // exactly the served file's dimensions.
        $w = (int)($img['img_width'] ?? 0);
        $h = (int)($img['img_height'] ?? 0);
        if ($w > 0 && $h > 0) { $att['width'] = $w; $att['height'] = $h; }
        $blurhash = (string)($img['blurhash'] ?? '');
        if ($blurhash === '' && $pdo !== null && is_file(__DIR__ . '/blurhash.php')) {
            require_once __DIR__ . '/blurhash.php';
            $blurhash = snapsmack_ensure_image_blurhash($pdo, $img);
        }
        if ($blurhash !== '') $att['blurhash'] = $blurhash;
    } elseif ($pdo !== null) {
        $variant = $bake !== null ? 'bake' : 'frame';
        $relative = snapsmack_fedi_derivative_path((string)($img['img_file'] ?? ''), $variant);
        $att += snapsmack_fedi_derivative_metadata($pdo, (int)($img['id'] ?? 0), $variant, dirname(__DIR__), $relative);
    }
    return $att;
}

/**
 * Fetch one published STANDALONE image row by id, or null. Grouped images
 * (post_id set) federate through their post's Note, never individually —
 * that is what keeps carousels Pixelfed-shaped (one Note, many attachments).
 */
function sv_image_row(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare(
        "SELECT * FROM snap_images
         WHERE id = ? AND img_status = 'published' AND img_date <= NOW() AND post_id IS NULL"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Fetch one published grouped post (single/carousel/panorama) by id, or null. */
function sv_post_row(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare(
        "SELECT * FROM snap_posts
         WHERE id = ? AND status = 'published' AND created_at <= NOW()
           AND post_type IN ('single','carousel','panorama','longform')"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Public federation dereference: match the grouped-post outbox policy. */
function sv_federated_post_row(PDO $pdo, int $id, array $settings): ?array {
    $row = sv_post_row($pdo, $id);
    if (!$row || (int)($row['fedi_enabled'] ?? 0) !== 1) return null;
    if (($settings['site_mode'] ?? 'photoblog') === 'carousel'
        && ($row['post_type'] ?? '') === 'longform') return null;
    return $row;
}

/** The post's images in carousel order (is_cover first within ties). */
function sv_post_images(PDO $pdo, int $post_id): array {
    $stmt = $pdo->prepare(
        // pi.img_focus_x/y override i.* so focalPoint reflects the per-image
        // crop the composer set (they alias over the base image columns).
        "SELECT i.*, pi.sort_position, pi.is_cover,
                pi.img_focus_x, pi.img_focus_y, pi.img_zoom,
                pi.img_border_px, pi.img_border_color, pi.img_bg_color, pi.img_shadow, pi.img_size_pct
         FROM snap_post_images pi
         JOIN snap_images i ON i.id = pi.image_id
         WHERE pi.post_id = ? AND i.img_status = 'published'
         ORDER BY pi.sort_position ASC, pi.is_cover DESC, i.id ASC"
    );
    $stmt->execute([$post_id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Build the Note for an image row. id = dereferenceable JSON at
 * ?ap=note&id=N; url = the human permalink (site_url + img_slug — the
 * exact rss.php formula). Hashtags come from snap_image_tags/snap_tags.
 */
function sv_note_for_image(PDO $pdo, array $img, array $settings): array {
    $base      = sv_base($settings);
    $permalink = $base . $img['img_slug'];
    $note_id   = $base . 'ap/note/i/' . (int)$img['id'] . sv_gen_suffix($settings);


    $title = trim($img['img_title'] ?? '');
    $desc  = trim($img['img_description'] ?? '');
    // SMACKONEOUT: do NOT prepend the post title into the federated caption —
    // Pixelfed posts have no titles, and it read as a redundant caption line on
    // the remote. Caption = description + hashtags only. ($title is still used
    // below as the media alt text.) (0.7.403)
    $content = '';
    if ($desc !== '') {
        $content .= '<p>' . nl2br(htmlspecialchars($desc)) . '</p>';
    }

    // Hashtags → content line + tag[] objects.
    $tags = [];
    try {
        $tstmt = $pdo->prepare(
            "SELECT t.tag, t.slug FROM snap_image_tags it
             JOIN snap_tags t ON t.id = it.tag_id WHERE it.image_id = ?"
        );
        $tstmt->execute([(int)$img['id']]);
        $tags = $tstmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { /* tags optional */ }
    if ($tags) {
        $bits = [];
        $tagobjs = [];
        foreach ($tags as $t) {
            $href = $base . '?tag=' . rawurlencode($t['slug']);
            $name = '#' . preg_replace('/\s+/', '', $t['tag']);
            $bits[] = '<a href="' . htmlspecialchars($href) . '" rel="tag">' . htmlspecialchars($name) . '</a>';
            $tagobjs[] = ['type' => 'Hashtag', 'href' => $href, 'name' => $name];
        }
        $content .= '<p>' . implode(' ', $bits) . '</p>';
    }

    $note = [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => $note_id,
        'type'         => 'Note',
        'attributedTo' => sv_actor_url($settings),
        'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc'           => [sv_followers_url($settings)],
        // Fediverse date LABEL: fedi_published_at override (stamped by IMPRINT
        // ORDER FOR FEDIVERSE, at parity with GRAM posts), else the image date.
        'published'    => gmdate('Y-m-d\TH:i:s\Z', strtotime(
                              !empty($img['fedi_published_at']) ? $img['fedi_published_at'] : $img['img_date']
                          )),
        'url'          => $permalink,
        'summary'      => (!empty($img['content_warning']) ? trim($img['content_warning']) : null),
        'sensitive'    => (!empty($img['is_sensitive']) || !empty($img['content_warning'])),
        'content'      => $content,
        'attachment'   => [sv_image_attachment($img, $settings, $title !== '' ? $title : $desc, true, $pdo)],
        'replies'      => preg_replace('/~\d+$/', '', $note_id) . '/replies',
    ];
    if (!empty($tagobjs)) $note['tag'] = $tagobjs;
    return $note;
}

/**
 * Build ONE Note for a grouped post (single/carousel/panorama) with the
 * post's images as ORDERED multi-attachments — the shape Pixelfed expects
 * for a carousel (and Mastodon renders as a gallery). Permalink = the
 * cover image's slug (exactly the URL the grid tiles link to); Note id is
 * the dereferenceable JSON at ?ap=note&post=N. Hashtags = the union of
 * the member images' tags. Returns null if the post has no live images.
 */
function sv_note_for_post(PDO $pdo, array $post, array $settings): ?array {
    $images = sv_post_images($pdo, (int)$post['id']);
    if (!$images) return null;

    $base    = sv_base($settings);
    $cover   = $images[0];
    foreach ($images as $im) { if (!empty($im['is_cover'])) { $cover = $im; break; } }
    $permalink = $base . $cover['img_slug'];
    $note_id   = $base . 'ap/note/p/' . (int)$post['id'] . sv_gen_suffix($settings);

    $title = trim($post['title'] ?? '');
    $desc  = trim($post['description'] ?? '');
    // No title → no caption line. Never federate the literal word "Untitled".
    $content = '';
    if ($title !== '') {
        $content .= '<p><a href="' . htmlspecialchars($permalink) . '">'
                  . htmlspecialchars($title) . '</a></p>';
    }
    if ($desc !== '') {
        $content .= '<p>' . nl2br(htmlspecialchars($desc)) . '</p>';
    }

    // Trigram slots federate INDIVIDUALLY: the blog keeps the 3-across banner
    // presentation; Pixelfed gets each slot as a normal post. For a trigram
    // CAROUSEL the slice-cover FEDERATES and LEADS the attachments (Sean's
    // call, 2026-07-02 — overriding the earlier drop-the-cover decision): the
    // remote grid tile is the Note's FIRST attachment, so leading with the
    // slice makes the three tiles reassemble the 3-across banner on the
    // remote profile — same WYSIWYG rule as the frames. Members follow in
    // carousel order. (A trigram SINGLE's only image IS its slice; it
    // federates as-is.)
    if (!empty($post['trigram_id']) && count($images) > 1) {
        $lead = []; $rest = [];
        foreach ($images as $im) {
            if (!empty($im['is_cover'])) $lead[] = $im;
            else                         $rest[] = $im;
        }
        $images = array_merge($lead, $rest);
    }

    // Attachments: every member image, carousel order, alt text per image.
    // Hard cap 10 — Pixelfed's carousel ceiling. The composer and editor both
    // enforce 10 total now, but the editor allowed 20 before 0.7.341, so any
    // legacy oversized carousel federates its first ten rather than bouncing.
    $total_images = count($images);
    $images = array_slice($images, 0, 10);
    $attachments = [];
    foreach ($images as $im) {
        // Prefer the baked f_ frame (elegance) + per-image focalPoint; the
        // sv_post_images query carries img_focus_x/y for the focal crop.
        // Per-image alt only (this image's own title) — NEVER the shared post
        // caption, or every carousel frame repeats the whole essay. derive=false
        // stops the description fallback.
        $imAlt = trim($im['img_title'] ?? '');
        $attachments[] = sv_image_attachment($im, $settings, $imAlt, false, $pdo);
    }

    // Overflow pointer: when the post holds more images than the federated cap,
    // the caption carries a link to the full set. This text lives in `content`,
    // which no receiver truncates — so the pointer survives even on servers that
    // silently drop attachments past their own limit (Mastodon shows 4).
    // Phrased by TOTAL, never "showing N": the viewer's platform is unknown here.
    if ($total_images > count($attachments)) {
        $content .= '<p>' . (int)$total_images . ' images in this post — full set at '
                  . '<a href="' . htmlspecialchars($permalink) . '">'
                  . htmlspecialchars($permalink) . '</a></p>';
    }

    // Hashtags: union of member images' tags (GRAM stores tags per image).
    $tagobjs = []; $bits = []; $seen = [];
    try {
        $ids = implode(',', array_map(function ($im) { return (int)$im['id']; }, $images));
        $trows = $pdo->query(
            "SELECT DISTINCT t.tag, t.slug FROM snap_image_tags it
             JOIN snap_tags t ON t.id = it.tag_id WHERE it.image_id IN ($ids)"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($trows as $t) {
            if (isset($seen[$t['slug']])) continue;
            $seen[$t['slug']] = true;
            $href = $base . '?tag=' . rawurlencode($t['slug']);
            $name = '#' . preg_replace('/\s+/', '', $t['tag']);
            $bits[] = '<a href="' . htmlspecialchars($href) . '" rel="tag">' . htmlspecialchars($name) . '</a>';
            $tagobjs[] = ['type' => 'Hashtag', 'href' => $href, 'name' => $name];
        }
    } catch (Exception $e) { /* tags optional */ }
    if ($bits) $content .= '<p>' . implode(' ', $bits) . '</p>';

    $note = [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => $note_id,
        'type'         => 'Note',
        'attributedTo' => sv_actor_url($settings),
        'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc'           => [sv_followers_url($settings)],
        // Fediverse date LABEL: fedi_published_at override, else the post date.
        // (This is only the displayed age — remote ROW ORDER is delivery order.)
        'published'    => gmdate('Y-m-d\TH:i:s\Z', strtotime(
                              !empty($post['fedi_published_at']) ? $post['fedi_published_at'] : $post['created_at']
                          )),
        'url'          => $permalink,
        'summary'      => (!empty($post['content_warning']) ? trim($post['content_warning']) : null),
        'sensitive'    => (!empty($post['is_sensitive']) || !empty($post['content_warning'])),
        'content'      => $content,
        'attachment'   => $attachments,
        'replies'      => preg_replace('/~\d+$/', '', $note_id) . '/replies',
    ];
    if ($tagobjs) $note['tag'] = $tagobjs;
    return $note;
}

/**
 * Plain-text excerpt from an HTML body for a longform lede. strip_tags →
 * entity-decode → collapse whitespace → cut to <= $max on a boundary
 * (prefer the last sentence-end before $max, else the last space) → append
 * an ellipsis when truncated. Returns '' for empty/whitespace-only input.
 */
function sv_build_excerpt(string $html, int $max = 500): string {
    $text = strip_tags($html);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if ($text === '') return '';
    if (mb_strlen($text) <= $max) return $text;

    $cut = mb_substr($text, 0, $max);
    // Prefer the LAST sentence-end (. ! ?) within the window. The greedy
    // capture stops at the final terminator; a modest floor keeps us from
    // truncating to a stub when the first sentence is tiny.
    if (preg_match('/^(.*[.!?])(\s|$)/us', $cut, $m)
        && mb_strlen($m[1]) >= (int)($max * 0.4)) {
        return rtrim($m[1]) . '…';
    }
    // Else fall back to the last word boundary.
    $sp = mb_strrpos($cut, ' ');
    if ($sp !== false && $sp > 0) $cut = mb_substr($cut, 0, $sp);
    return rtrim($cut) . '…';
}

/**
 * Build ONE Note for a LONGFORM post. Mirrors sv_note_for_post but: the
 * permalink is the post SLUG (longform's public URL is $base.slug, not a
 * cover image slug); the Note id uses a NEW 'ap/note/l/' space; the lede
 * (an excerpt of the body) lives in `content`, NOT `summary` — summary stays
 * the content_warning, same as every other note. Longform has NO
 * snap_post_images rows: the cover comes from featured_image_id and any body
 * images from [img: g <id>] shortcodes in body order. Single-actor invariant
 * preserved (attributedTo = the site actor). Zero images → attachment=[]
 * (never null). Hashtags are omitted for v1 (see TODO below).
 */
function sv_note_for_longform(PDO $pdo, array $post, array $settings): ?array {
    $base      = sv_base($settings);
    $permalink = $base . (string)($post['slug'] ?? '');
    $note_id   = $base . 'ap/note/l/' . (int)$post['id'] . sv_gen_suffix($settings);

    $title = trim($post['title'] ?? '');
    $content = '';
    if ($title !== '') {
        $content .= '<p><a href="' . htmlspecialchars($permalink) . '">'
                  . htmlspecialchars($title) . '</a></p>';
    }
    // Lede: an excerpt of the body — in CONTENT, never summary.
    $lede = sv_build_excerpt((string)($post['content'] ?? ''), 500);
    if ($lede !== '') {
        $content .= '<p>' . htmlspecialchars($lede) . '</p>';
    }

    // Ordered image ids: cover (featured_image_id) first, then the body's
    // [img: g <id>] shortcodes in document order. Deduped, cover kept first.
    $ids = [];
    $cover_id = (int)($post['featured_image_id'] ?? 0);
    if ($cover_id > 0) $ids[] = $cover_id;
    $media_body = snap_normalize_greycodes((string)($post['content'] ?? ''));
    if (preg_match_all('/\[img:\s*g?\s*(\d+)[^\]]*\]/i', $media_body, $mm)) {
        foreach ($mm[1] as $sid) { $ids[] = (int)$sid; }
    }
    $ids = array_values(array_unique(array_filter($ids, function ($v) { return $v > 0; })));
    $total_images = count($ids);

    // Attachments from the first 10 ids (Pixelfed's carousel ceiling), in order.
    $attachments = [];
    $ish = $pdo->prepare("SELECT * FROM snap_images WHERE id = ? AND img_status = 'published' LIMIT 1");
    foreach (array_slice($ids, 0, 10) as $iid) {
        $ish->execute([$iid]);
        $im = $ish->fetch(PDO::FETCH_ASSOC);
        if (!$im) continue;
        $imAlt = trim($im['img_title'] ?? '');
        $attachments[] = sv_image_attachment($im, $settings, $imAlt, false, $pdo);
    }

    // Overflow pointer — identical phrasing to sv_note_for_post: when the post
    // holds more images than the federated cap, the caption carries the full set.
    if ($total_images > count($attachments)) {
        $content .= '<p>' . (int)$total_images . ' images in this post — full set at '
                  . '<a href="' . htmlspecialchars($permalink) . '">'
                  . htmlspecialchars($permalink) . '</a></p>';
    }

    // TODO(longform v1): hashtags omitted. Longform has no snap_image_tags
    // union to draw from; wire post-level tags in a later pass.

    $note = [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => $note_id,
        'type'         => 'Note',
        'attributedTo' => sv_actor_url($settings),
        'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc'           => [sv_followers_url($settings)],
        'published'    => gmdate('Y-m-d\TH:i:s\Z', strtotime(
                              !empty($post['fedi_published_at']) ? $post['fedi_published_at'] : $post['created_at']
                          )),
        'url'          => $permalink,
        'summary'      => (!empty($post['content_warning']) ? trim($post['content_warning']) : null),
        'sensitive'    => (!empty($post['is_sensitive']) || !empty($post['content_warning'])),
        'content'      => $content,
        'attachment'   => $attachments,
        'replies'      => preg_replace('/~\d+$/', '', $note_id) . '/replies',
    ];
    return $note;
}

/**
 * The federated Note that represents the content a comment sits on: the
 * image's POST Note if the image is grouped, else the standalone image Note.
 */
function sv_content_note_id_for_image(PDO $pdo, int $img_id, array $settings): ?string {
    $s = $pdo->prepare("SELECT post_id FROM snap_images WHERE id = ? LIMIT 1");
    $s->execute([$img_id]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $base = sv_base($settings);
    return !empty($row['post_id'])
        ? $base . 'ap/note/p/' . (int)$row['post_id']
        : $base . 'ap/note/i/' . $img_id;
}

/**
 * Build a Note for a LOCAL blog comment being federated out. Single-actor
 * rule: it's authored by the blog, with "<Author> wrote:" in the body so the
 * fediverse sees who said it. Threads under the content's Note (or the parent
 * comment's Note for a fediverse reply chain).
 */
function sv_note_for_comment(PDO $pdo, array $c, array $settings): ?array {
    $img_id = (int)$c['img_id'];
    $parent = trim($c['ap_in_reply_to'] ?? '');
    if ($parent === '') $parent = sv_content_note_id_for_image($pdo, $img_id, $settings);
    if (!$parent) return null;

    $base    = sv_base($settings);
    $note_id = $c['ap_note_id'] ?: ($base . 'ap/note/c/' . (int)$c['id']);
    $author  = trim($c['comment_author'] ?? '') ?: 'Someone';
    $body    = trim($c['comment_text'] ?? '');
    $content = '<p><strong>' . htmlspecialchars($author) . '</strong> wrote:</p><p>'
             . nl2br(htmlspecialchars($body)) . '</p>';

    // If this replies to a FEDIVERSE comment, MENTION its author — the Mention
    // tag is what makes their server notify them. That's the difference
    // between shouting into the void and an actual conversation.
    $mention = null;
    if ($parent !== '') {
        try {
            $ps = $pdo->prepare(
                "SELECT ap_actor_url, comment_author FROM snap_comments
                 WHERE ap_object_id = ? AND ap_source = 'fediverse' LIMIT 1"
            );
            $ps->execute([$parent]);
            $pr = $ps->fetch(PDO::FETCH_ASSOC);
            $ah = $pr ? trim($pr['ap_actor_url'] ?? '') : '';
            if ($ah !== '') {
                $host = parse_url($ah, PHP_URL_HOST) ?: '';
                $user = trim((string)($pr['comment_author'] ?? ''));
                $user = $user !== '' ? preg_replace('/[@\s].*$/', '', ltrim($user, '@'))
                                     : basename(parse_url($ah, PHP_URL_PATH) ?: '');
                $name = '@' . $user . ($host !== '' ? '@' . $host : '');
                $mention = ['type' => 'Mention', 'href' => $ah, 'name' => $name];
                $content = '<p><a href="' . htmlspecialchars($ah) . '" class="u-url mention">'
                         . htmlspecialchars($name) . '</a></p>' . $content;
            }
        } catch (Exception $e) { /* mention is best-effort */ }
    }

    $note = [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => $note_id,
        'type'         => 'Note',
        'attributedTo' => sv_actor_url($settings),
        'inReplyTo'    => $parent,
        'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc'           => [sv_followers_url($settings)],
        'published'    => gmdate('Y-m-d\TH:i:s\Z', strtotime($c['comment_date'] ?? 'now')),
        'content'      => $content,
    ];
    if ($mention !== null) {
        $note['tag']  = [$mention];
        $note['cc'][] = $mention['href'];
    }
    return $note;
}

/**
 * The `replies` collection of one of OUR content Notes (image / post /
 * longform) — ActivityPub's standard way for a remote server to pull the
 * thread under a post it already holds. Mastodon fetches it when a user
 * opens the thread; our own FEDIVERSE reader reads it for SnapSmack posts
 * (OPAUDIT 015: the reader only knew the Mastodon API, so every SnapSmack
 * post showed zero comments). Approved replies only, oldest first:
 *   - a federated reply → its remote Note id (the fetcher dereferences it
 *     from its origin, so we never vouch for someone else's words);
 *   - a local comment   → the full Note we federate (sv_note_for_comment).
 * Returns null when the id is not one of our content Notes.
 */
function sv_replies_collection(PDO $pdo, string $note_id, array $settings): ?array {
    $target = sv_resolve_target($note_id, $pdo);
    if (!$target || !in_array($target['type'], ['image', 'post', 'longform'], true)) return null;
    $img_ids = [];
    $post_id = 0;
    if ($target['type'] === 'image') {
        $img_ids = [(int)$target['id']];
    } elseif ($target['type'] === 'post') {
        $img_ids = array_map(static fn($im) => (int)$im['id'], sv_post_images($pdo, (int)$target['id']));
    } else {
        $post_id = (int)$target['id'];
    }
    $img_ids = array_values(array_filter($img_ids));
    if (!$img_ids && $post_id <= 0) return null;

    $where = [];
    if ($img_ids) $where[] = 'img_id IN (' . implode(',', $img_ids) . ')';
    if ($post_id > 0) $where[] = 'post_id = ' . $post_id;
    $items = [];
    try {
        $rows = $pdo->query(
            "SELECT * FROM snap_comments
              WHERE is_approved = 1 AND is_spam = 0 AND (" . implode(' OR ', $where) . ")
           ORDER BY comment_date ASC, id ASC LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $rows = []; }
    foreach ($rows as $c) {
        if (($c['ap_source'] ?? 'local') === 'fediverse') {
            $rid = trim((string)($c['ap_object_id'] ?? ''));
            if ($rid !== '') $items[] = $rid;
            continue;
        }
        $note = sv_note_for_comment($pdo, $c, $settings);
        if ($note !== null) { unset($note['@context']); $items[] = $note; }
    }
    // Strip any generation suffix so the collection id is stable per post.
    $cid = preg_replace('/~\d+$/', '', $note_id) . '/replies';
    return [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => $cid,
        'type'         => 'OrderedCollection',
        'totalItems'   => count($items),
        'orderedItems' => $items,
    ];
}

/**
 * Federate an APPROVED local comment out as the blog actor. No-op for remote
 * comments (never echo them back) and unapproved ones. Called from the comment
 * approval path. Assigns + persists a stable Note id, then queues delivery to
 * every follower.
 */
function sv_federate_comment(PDO $pdo, int $comment_id, array $settings): void {
    if (!sv_enabled($settings)) return;
    $s = $pdo->prepare("SELECT * FROM snap_comments WHERE id = ? LIMIT 1");
    $s->execute([$comment_id]);
    $c = $s->fetch(PDO::FETCH_ASSOC);
    if (!$c) return;
    if (($c['ap_source'] ?? 'local') === 'fediverse') return;  // don't boomerang remote comments
    if ((int)($c['is_approved'] ?? 0) !== 1) return;           // only approved

    if (empty($c['ap_note_id'])) {
        $c['ap_note_id'] = sv_base($settings) . 'ap/note/c/' . (int)$c['id'];
        $pdo->prepare("UPDATE snap_comments SET ap_note_id = ? WHERE id = ?")
            ->execute([$c['ap_note_id'], (int)$c['id']]);
    }
    $note = sv_note_for_comment($pdo, $c, $settings);
    if ($note === null) return;

    $create = [
        '@context'  => 'https://www.w3.org/ns/activitystreams',
        'id'        => $note['id'] . '#create',
        'type'      => 'Create',
        'actor'     => sv_actor_url($settings),
        'published' => $note['published'],
        'to'        => $note['to'],
        'cc'        => $note['cc'],
        'object'    => $note,
    ];
    $json = json_encode($create, JSON_UNESCAPED_SLASHES);
    foreach (sv_follower_inboxes($pdo) as $inbox) {
        sv_queue_delivery($pdo, $inbox, $json);
    }

    // Deliver to the MENTIONED commenter's own inbox too — they may not be a
    // follower, and without this a reply to their comment never reaches them.
    foreach (($note['tag'] ?? []) as $t) {
        if (($t['type'] ?? '') === 'Mention' && !empty($t['href'])) {
            $adoc  = sv_fetch_ap((string)$t['href']);
            $inbox = is_array($adoc) ? (string)($adoc['inbox'] ?? '') : '';
            if ($inbox !== '') sv_queue_delivery($pdo, $inbox, $json);
        }
    }

    // 716D: send it NOW. Posts, challenge cards and follows all kick the
    // detached worker the moment they happen; comments only ever queued and
    // waited for the next scheduled tick — up to ten minutes. Same launcher,
    // same lock; the request still returns immediately. (No-op under CLI: the
    // backfill runs inside the worker already.)
    require_once __DIR__ . '/fediverse-kick.php';
    sv_kick_delivery();
}

/**
 * Send out the comments typed on the blog BEFORE 0.7.708D existed.
 *
 * 708D mirrors each NEW community comment into snap_comments and federates it.
 * Everything typed before that sits in snap_community_comments only — visible
 * on the blog, never sent (OPAUDIT 013 §6: "The Dude" on allinthewrist). This
 * walks every visible community comment on a federation-enabled site, skips
 * the ones that already have a local mirror (same text, same target, local
 * source), and mirrors + federates the rest with their ORIGINAL date kept.
 * Bounded per call; safe to re-run — a second pass finds nothing to do.
 * Returns [mirrored, skipped].
 */
function sv_backfill_community_comments(PDO $pdo, array $settings, int $limit = 200): array {
    if (!sv_enabled($settings)) return [0, 0];
    $mirrored = 0; $skipped = 0;
    try {
        $rows = $pdo->query(
            "SELECT c.id, c.post_id, c.user_id, c.guest_name, c.comment_text, c.created_at,
                    u.display_name, u.username
               FROM snap_community_comments c
          LEFT JOIN snap_community_users u ON u.id = c.user_id
              WHERE c.status = 'visible'
           ORDER BY c.id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Say so. The first version joined the wrong users table, the query
        // threw, this returned [0,0], and the button reported "0 queued" as if
        // there were nothing to send (2026-09-14). A swallowed error must not
        // read as an empty result.
        error_log('FEDIVERSE backfill: could not read community comments: ' . $e->getMessage());
        return [0, 0];
    }

    $img_check = $pdo->prepare("SELECT id FROM snap_images WHERE id = ? LIMIT 1");
    $first_img = $pdo->prepare("SELECT id FROM snap_images WHERE post_id = ? ORDER BY id ASC LIMIT 1");
    $exists    = $pdo->prepare(
        "SELECT id FROM snap_comments
          WHERE ap_source = 'local' AND comment_text = ? AND comment_author = ?
            AND ((img_id IS NOT NULL AND img_id = ?) OR (post_id IS NOT NULL AND post_id = ?))
          LIMIT 1");
    $mirror    = $pdo->prepare(
        "INSERT INTO snap_comments
            (img_id, post_id, comment_author, comment_text, comment_date, is_approved, ap_source)
         VALUES (?, ?, ?, ?, ?, 1, 'local')");

    foreach ($rows as $r) {
        if ($mirrored >= $limit) break;
        $key = (int)$r['post_id'];
        // Same key resolution as process-community-comment.php: the key is an
        // image id (image-keyed) or a post id (post-keyed → its first image).
        $img_check->execute([$key]);
        if ($img_check->fetchColumn()) { $fed_img = $key; $fed_post = null; }
        else {
            $fed_post = $key;
            $first_img->execute([$fed_post]);
            $fed_img = (int)$first_img->fetchColumn() ?: null;
        }
        $author = (string)($r['user_id']
            ? (($r['display_name'] ?? '') ?: ($r['username'] ?? 'Someone'))
            : ($r['guest_name'] ?? 'Someone'));
        $text = (string)$r['comment_text'];
        $exists->execute([$text, $author, $fed_img ?? 0, $fed_post ?? 0]);
        if ($exists->fetchColumn()) { $skipped++; continue; }
        try {
            $mirror->execute([$fed_img, $fed_post, $author, $text, (string)($r['created_at'] ?: date('Y-m-d H:i:s'))]);
            $mid = (int)$pdo->lastInsertId();
            if ($mid > 0) { sv_federate_comment($pdo, $mid, $settings); $mirrored++; }
        } catch (Throwable $e) { /* one bad row must not stop the rest */ }
    }
    return [$mirrored, $skipped];
}

/** One-shot per version: run the community-comment backfill from the cron so
 *  every site sends its pre-708D comments without anyone pressing a button. */
function sv_backfill_community_comments_once(PDO $pdo, array &$settings): void {
    try {
        $ver = defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0';
        if ((string)($settings['community_comment_backfill_done'] ?? '') === $ver) return;
        [$n, $k] = sv_backfill_community_comments($pdo, $settings, 200);
        if ($n) error_log("FEDIVERSE: backfilled {$n} pre-708D blog comment(s) to the fediverse ({$k} already sent).");
        sv_set_setting($pdo, $settings, 'community_comment_backfill_done', $ver);
    } catch (Throwable $e) { /* must never break the sweep */ }
}

/** Combined like tally for a target: native snap_likes + federated snap_ap_likes. */
function sv_combined_like_count(PDO $pdo, string $target_type, int $target_id, int $native): int {
    $ap = 0;
    try {
        $s = $pdo->prepare("SELECT COUNT(*) FROM snap_ap_likes WHERE target_type = ? AND target_id = ?");
        $s->execute([$target_type, $target_id]);
        $ap = (int)$s->fetchColumn();
    } catch (Exception $e) { /* table may lag */ }
    return $native + $ap;
}

/** Federated-only like count for a target (for a "+N fediverse" breakout). */
function sv_fedi_like_count(PDO $pdo, string $target_type, int $target_id): int {
    try {
        $s = $pdo->prepare("SELECT COUNT(*) FROM snap_ap_likes WHERE target_type = ? AND target_id = ?");
        $s->execute([$target_type, $target_id]);
        return (int)$s->fetchColumn();
    } catch (Exception $e) { return 0; }
}

/** Boosts (reblogs) on one image/post — the mirror of sv_fedi_like_count over
 *  snap_ap_boosts. Returns 0 on any error (missing table on a lagged install). */
function sv_fedi_boost_count(PDO $pdo, string $target_type, int $target_id): int {
    try {
        $s = $pdo->prepare("SELECT COUNT(*) FROM snap_ap_boosts WHERE target_type = ? AND target_id = ?");
        $s->execute([$target_type, $target_id]);
        return (int)$s->fetchColumn();
    } catch (Exception $e) { return 0; }
}

/** Wrap a Note in its Create activity. */
function sv_create_for_note(array $note, array $settings): array {
    return [
        '@context'  => 'https://www.w3.org/ns/activitystreams',
        'id'        => $note['id'] . '#create',
        'type'      => 'Create',
        'actor'     => sv_actor_url($settings),
        'published' => $note['published'],
        'to'        => $note['to'],
        'cc'        => $note['cc'],
        'object'    => $note,
    ];
}

/** Wrap a Note in an Update activity — replaces the remote's cached copy IN
 *  PLACE (same Note id, keeping permalinks/likes/replies). Update is how the
 *  fediverse propagates edits: unlike a Delete it leaves no tombstone, and
 *  unlike a re-Create it is not deduped away. Stamps `updated` on both the
 *  activity and the Note so Mastodon/Pixelfed treat it as a genuine edit and
 *  re-render — an Update whose object carries no newer `updated` than the
 *  cached copy is ignored. Fresh unique activity id so it is never deduped. */
function sv_update_for_note(array $note, array $settings): array {
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $note['updated'] = $now;
    return [
        '@context'  => 'https://www.w3.org/ns/activitystreams',
        'id'        => $note['id'] . '#update-' . bin2hex(random_bytes(6)),
        'type'      => 'Update',
        'actor'     => sv_actor_url($settings),
        'published' => $note['published'],
        'updated'   => $now,
        'to'        => $note['to'],
        'cc'        => $note['cc'],
        'object'    => $note,
    ];
}

/** Delete activity for a Note id — tells remote servers to drop their cached
 *  copy (Tombstone object, Mastodon convention). Unique fragment id so a
 *  re-issued Delete is never deduped away. */
function sv_delete_for_note_id(string $note_id, array $settings): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => $note_id . '#delete-' . bin2hex(random_bytes(6)),
        'type'     => 'Delete',
        'actor'    => sv_actor_url($settings),
        'to'       => ['https://www.w3.org/ns/activitystreams#Public'],
        'object'   => ['id' => $note_id, 'type' => 'Tombstone'],
    ];
}

// ─── Profile propagation — Update(Actor) (AP spec) ───────────────────────────
// A profile edit (display name, bio/summary, avatar) does NOT reach remotes on
// its own: Mastodon/Pixelfed cache the actor doc when they first see it and only
// refresh on a signed Update(Actor). These are the pieces that make a bio/avatar
// change actually propagate to followers, to spec.

/**
 * Build an Update(Actor) activity wrapping the FULL current actor document, with
 * `updated` stamped so remotes treat it as a genuine edit and re-render (an
 * Update carrying no fresher state is ignored). Fresh unique id → never deduped.
 */
function sv_actor_update_activity(PDO $pdo, array &$settings): array {
    $actor = sv_actor_doc($pdo, $settings);
    $actor['updated'] = gmdate('Y-m-d\TH:i:s\Z');
    return [
        '@context' => [
            'https://www.w3.org/ns/activitystreams',
            'https://w3id.org/security/v1',
        ],
        'id'     => sv_actor_url($settings) . '#profile-update-' . bin2hex(random_bytes(6)),
        'type'   => 'Update',
        'actor'  => sv_actor_url($settings),
        'to'     => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc'     => [sv_followers_url($settings)],
        'object' => $actor,
    ];
}

/**
 * Queue an Update(Actor) to every active follower inbox (sharedInbox preferred).
 * The signed delivery cron sends them like any other activity. Returns the number
 * of inboxes queued (0 when there are no followers).
 */
function sv_push_actor_update(PDO $pdo, array &$settings): int {
    $inboxes = sv_follower_inboxes($pdo);
    if (!$inboxes) return 0;
    $json = json_encode(sv_actor_update_activity($pdo, $settings),
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    foreach ($inboxes as $inbox) {
        sv_queue_delivery($pdo, $inbox, $json);
    }
    return count($inboxes);
}

/**
 * Stable fingerprint of the PROFILE-VISIBLE actor fields (display name, handle,
 * summary/bio, avatar url, follow-approval flag). It changes exactly when a remote
 * would render a different profile, and ignores volatile/structural fields (keys,
 * collection URLs) that never affect the cached profile.
 */
function sv_actor_profile_fingerprint(PDO $pdo, array &$settings): string {
    $a = sv_actor_doc($pdo, $settings);
    return hash('sha256', json_encode([
        'name'    => $a['name'] ?? '',
        'user'    => $a['preferredUsername'] ?? '',
        'summary' => $a['summary'] ?? '',
        'icon'    => $a['icon']['url'] ?? '',
        'mafo'    => $a['manuallyApprovesFollowers'] ?? false,
        'aka'     => $a['alsoKnownAs'] ?? [],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * Auto-propagate a profile edit. When the actor's profile fingerprint differs
 * from the last one we federated, push an Update(Actor) to followers and record
 * the new fingerprint. Driven from the delivery cron, so a bio/avatar/name edit
 * made through ANY save path reaches followers within a cron tick — no per-handler
 * hooks to miss. The first run records the fingerprint but still pushes when
 * followers already exist, so a profile changed before this shipped syncs once.
 * Returns deliveries queued.
 */
function sv_maybe_push_actor_update(PDO $pdo, array &$settings): int {
    $fp   = sv_actor_profile_fingerprint($pdo, $settings);
    $seen = trim((string)($settings['fediverse_actor_fp'] ?? ''));
    if ($seen === $fp) return 0;
    $queued = sv_push_actor_update($pdo, $settings);
    sv_set_setting($pdo, $settings, 'fediverse_actor_fp', $fp);
    return $queued;
}

/**
 * RESYNC: re-federate the N most recent posts to all active followers.
 * Remote servers cache statuses by Note id and DEDUP re-delivered Creates,
 * so a changed render (new bakes, slice covers, fixed attachments, the full
 * carousel stack under a cover) never reaches a server that already ingested
 * the old copy.
 *
 * We push a signed Update per Note — the standard fediverse edit path. Update
 * carries the CURRENT complete Note (cover leading + every stack attachment)
 * and replaces the remote's cached copy IN PLACE, keeping the same Note id so
 * permalinks, likes and replies survive. This deliberately replaces the old
 * Delete→settle→re-Create dance: a Delete tombstones the Note id permanently,
 * so the follow-up Create for that same id was silently dropped by Pixelfed/
 * Mastodon and the posts vanished instead of refreshing.
 *
 * ENQUEUE ONLY — this just fills the delivery queue (oldest-first) and returns.
 * The caller drains at MEASURED CADENCE from a detached context (see
 * sv_process_deliveries) so the Updates land on the remote one at a time, in
 * order, with no burst to shuffle timestamps or truncate carousel stacks. A
 * duplicate Update (e.g. the cron picking up a straggler the web tail already
 * sent) is harmless — an Update is idempotent, unlike a Create or a Delete.
 *
 * @return array [notes_resynced, update_deliveries_queued]
 */
/**
 * Push recent posts to followers. Two modes:
 *   'create' (default) — SEED: send each Note as a Create. A Create for a post
 *       the remote doesn't have creates it; a Create for one it already has is
 *       harmlessly ignored (idempotent, no Delete/tombstone). This is how you
 *       get your WHOLE back catalogue onto a follower who only ever received the
 *       (capped) follow-backfill — an Update can't, because you can't update a
 *       post the remote never created.
 *   'update' — REFRESH: send an Update per Note, to propagate render changes
 *       (new thumbnails, covers, frames) to posts the remote ALREADY holds.
 *
 * @return array [notes_built, activities_queued]
 */
function sv_resync_recent(PDO $pdo, array $settings, ?int $limit = null, string $mode = 'create'): array {
    if ($limit === null) $limit = (int)($settings['fediverse_backfill_count'] ?? 5);
    $creates = sv_recent_creates($pdo, $settings, $limit);
    $inboxes = sv_follower_inboxes($pdo);
    if (!$creates || !$inboxes) return [0, 0];

    $n = 0;
    foreach ($creates as $cjson) {
        if ($mode === 'update') {
            $c    = json_decode($cjson, true);
            $note = $c['object'] ?? null;
            if (!is_array($note) || empty($note['id'])) continue;
            $payload = json_encode(sv_update_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
        } else {
            $payload = $cjson;   // Create as built: seeds missing, idempotent for existing
        }
        foreach ($inboxes as $ib) { sv_queue_delivery($pdo, $ib, $payload, null, 100); $n++; }
    }
    return [count($creates), $n];
}

/** Queue recent posts for one existing active follower only.
 *  This is a repair tool, not an unsolicited-delivery path: arbitrary remote
 *  handles are rejected unless they already exist in snap_ap_followers.
 *  @return array [ok, message, notes, deliveries]
 */
function sv_push_recent_to_follower(PDO $pdo, array $settings, string $handle,
                                    int $limit = 12, string $mode = 'create'): array {
    $handle = strtolower(trim($handle));
    $handle = ltrim($handle, '@');
    if ($handle === '' || substr_count($handle, '@') !== 1) {
        return [false, 'Enter a complete follower handle such as user@example.social.', 0, 0];
    }
    $q = $pdo->prepare("SELECT actor_handle,inbox_url,shared_inbox_url
        FROM snap_ap_followers
        WHERE is_active=1 AND LOWER(TRIM(LEADING '@' FROM actor_handle))=?
        LIMIT 1");
    $q->execute([$handle]);
    $follower = $q->fetch(PDO::FETCH_ASSOC);
    if (!$follower) return [false, 'That handle is not an active follower of this site.', 0, 0];
    $inbox = trim((string)($follower['shared_inbox_url'] ?? ''));
    if ($inbox === '') $inbox = trim((string)($follower['inbox_url'] ?? ''));
    if ($inbox === '') return [false, 'That follower has no usable delivery inbox.', 0, 0];

    $creates = sv_recent_creates($pdo, $settings, max(1, min(500, $limit)));
    $queued = 0;
    foreach ($creates as $cjson) {
        $payload = $cjson;
        if ($mode === 'update') {
            $create = json_decode($cjson, true);
            $note = $create['object'] ?? null;
            if (!is_array($note) || empty($note['id'])) continue;
            $payload = json_encode(sv_update_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
        }
        if (sv_queue_delivery($pdo, $inbox, $payload, null, 100) > 0) $queued++;
    }
    return [true, '', count($creates), $queued];
}

/** TARGETED PUSH — seed/refresh ONE follower without touching the rest.
 *  Recovered from the codex/new-app line (the 652D merge kept its followers-page
 *  button and its regression but dropped this function in the smackverse→
 *  fediverse rename). The browser supplies only the actor id; the trusted
 *  direct inbox is resolved from our active-follower table here. */
function sv_push_to_follower(PDO $pdo, array $settings, string $actor_url,
                             ?int $limit = null, string $mode = 'create'): array {
    $actor_url = trim($actor_url);
    if ($actor_url === '' || !sv_enabled($settings)) return [0, 0, ''];
    if ($limit === null) $limit = (int)($settings['fediverse_backfill_count'] ?? 5);
    $limit = max(1, min(500, (int)$limit));
    $mode = $mode === 'update' ? 'update' : 'create';

    $st = $pdo->prepare(
        "SELECT actor_handle, inbox_url FROM snap_ap_followers
         WHERE actor_url = ? AND is_active = 1 LIMIT 1"
    );
    $st->execute([$actor_url]);
    $follower = $st->fetch(PDO::FETCH_ASSOC);
    $inbox = trim((string)($follower['inbox_url'] ?? ''));
    if (!$follower || $inbox === '') return [0, 0, ''];

    $creates = sv_recent_creates($pdo, $settings, $limit);
    $queued = 0;
    foreach ($creates as $cjson) {
        $payload = $cjson;
        if ($mode === 'update') {
            $create = json_decode($cjson, true);
            $note = $create['object'] ?? null;
            if (!is_array($note) || empty($note['id'])) continue;
            $payload = json_encode(sv_update_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
        }
        // A one-follower repair is an explicit resend of a current post, not a
        // catalogue backfill. Keep it with ordinary new posts so it cannot be
        // stranded behind hundreds of historical seed jobs.
        sv_queue_delivery($pdo, $inbox, $payload, null, 10);
        $queued++;
    }
    return [count($creates), $queued, (string)($follower['actor_handle'] ?? '')];
}

/** Retract (Delete/Tombstone) one of OUR Notes from every follower. Paced by
 *  the delivery cron. Fediverse-legal: deleting your own post is standard. */
function sv_retract_note(PDO $pdo, array $settings, string $note_id): int {
    if ($note_id === '') return 0;
    $del = json_encode(sv_delete_for_note_id($note_id, $settings), JSON_UNESCAPED_SLASHES);
    $n = 0;
    foreach (sv_follower_inboxes($pdo) as $ib) { sv_queue_delivery($pdo, $ib, $del); $n++; }
    return $n;
}

/** Seed (Create) one grouped post's Note to every follower. */
function sv_seed_post(PDO $pdo, array $settings, int $post_id): int {
    $post = sv_post_row($pdo, $post_id);
    if (!$post) return 0;
    $note = (($post['post_type'] ?? '') === 'longform')
        ? sv_note_for_longform($pdo, $post, $settings)
        : sv_note_for_post($pdo, $post, $settings);
    if ($note === null) return 0;
    $create = json_encode(sv_create_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
    $n = 0;
    foreach (sv_follower_inboxes($pdo) as $ib) { sv_queue_delivery($pdo, $ib, $create); $n++; }
    return $n;
}

/**
 * Editor hook — reconcile a POST's fediverse state after an admin edit. One
 * entry point so every editor calls the same thing. Acts ONLY on posts already
 * federated (fedi_pushed_at set): first publish stays the cron's Create path and
 * is never double-sent from here.
 *   - still published + fedi on → Update (propagate caption / tag / media edits)
 *   - unpublished, or fedi turned off → Delete/Tombstone + clear fedi_pushed_at
 *     so a later re-publish sends a fresh Create (not an Update to a dead id).
 * Loads the row directly (NOT sv_post_row, which is published-only, so an
 * unpublish would otherwise never retract). No-op when FEDIVERSE is off, the
 * post was never pushed, or there are no followers. Enqueue-only.
 */
function sv_federate_post_change(PDO $pdo, array $settings, int $post_id): void {
    if (($settings['fediverse_enabled'] ?? '0') !== '1') return;
    $s = $pdo->prepare("SELECT * FROM snap_posts WHERE id = ? LIMIT 1");
    $s->execute([$post_id]);
    $post = $s->fetch(PDO::FETCH_ASSOC);
    if (!$post || empty($post['fedi_pushed_at'])) return;

    $published = (($post['status'] ?? '') === 'published');
    $fedi_on   = (int)($post['fedi_enabled'] ?? 1) === 1;

    if ($published && $fedi_on) {
        $note = (($post['post_type'] ?? '') === 'longform')
            ? sv_note_for_longform($pdo, $post, $settings)
            : sv_note_for_post($pdo, $post, $settings);
        if ($note === null) return; // no live images — nothing to Update
        $payload = json_encode(sv_update_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
        foreach (sv_follower_inboxes($pdo) as $ib) { sv_queue_delivery($pdo, $ib, $payload); }
    } else {
        $kind = (($post['post_type'] ?? '') === 'longform') ? 'l' : 'p';
        $note_id = sv_base($settings) . 'ap/note/' . $kind . '/' . (int)$post_id . sv_gen_suffix($settings);
        sv_retract_note($pdo, $settings, $note_id);
        $pdo->prepare("UPDATE snap_posts SET fedi_pushed_at = NULL WHERE id = ?")->execute([$post_id]);
    }
}

/**
 * Editor hook for a STANDALONE image (SMACKONEOUT solo image with no post row).
 * If the image belongs to a post, delegates to sv_federate_post_change. Else
 * Updates (published) or retracts (unpublished) the image's own Note. An Update
 * or Delete for a Note a remote never ingested is a harmless no-op on the remote,
 * so this is safe to fire on any edit of a fedi-enabled solo image.
 */
function sv_federate_image_change(PDO $pdo, array $settings, int $img_id): void {
    if (($settings['fediverse_enabled'] ?? '0') !== '1') return;
    $s = $pdo->prepare("SELECT * FROM snap_images WHERE id = ? LIMIT 1");
    $s->execute([$img_id]);
    $img = $s->fetch(PDO::FETCH_ASSOC);
    if (!$img) return;
    if (!empty($img['post_id'])) { sv_federate_post_change($pdo, $settings, (int)$img['post_id']); return; }

    $fedi_on = (int)($img['fedi_enabled'] ?? 1) === 1;
    if (($img['img_status'] ?? '') === 'published' && $fedi_on) {
        $note    = sv_note_for_image($pdo, $img, $settings);
        $payload = json_encode(sv_update_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
        foreach (sv_follower_inboxes($pdo) as $ib) { sv_queue_delivery($pdo, $ib, $payload); }
    } else {
        $note_id = sv_base($settings) . 'ap/note/i/' . $img_id . sv_gen_suffix($settings);
        sv_retract_note($pdo, $settings, $note_id);
    }
}

/**
 * Convert several separate posts / standalone images into ONE carousel post,
 * and make the fediverse match: retract each old single Note from followers
 * (Delete) and seed the new carousel Note (Create). Fediverse-legal and
 * mannerly — Delete + Create of your OWN content, DIFFERENT ids (the old single
 * ids are tombstoned and never reused), paced by the delivery cron. A
 * deliberate one-shot cleanup, never an auto-reconcile.
 *
 * @param int[] $image_ids  images to combine, in carousel order
 * @param int   $cover_id   which image is the cover (0 → first)
 * @return array [bool ok, string message]
 */
function sv_convert_to_carousel(PDO $pdo, array $settings, array $image_ids, int $cover_id = 0): array {
    $image_ids = array_values(array_unique(array_filter(array_map('intval', $image_ids))));
    if (count($image_ids) < 2) return [false, 'Pick at least two images to combine into a carousel.'];
    if ($cover_id === 0) $cover_id = $image_ids[0];
    if (!in_array($cover_id, $image_ids, true)) $cover_id = $image_ids[0];

    // Capture each image's CURRENT federation Note id (before regrouping) so we
    // can retract the exact ids that went out, plus the old posts to clean up.
    $base = sv_base($settings);
    $old_notes = []; $old_posts = [];
    foreach ($image_ids as $iid) {
        $s = $pdo->prepare("SELECT id, post_id FROM snap_images WHERE id = ? AND img_status = 'published' LIMIT 1");
        $s->execute([$iid]);
        $img = $s->fetch(PDO::FETCH_ASSOC);
        if (!$img) return [false, "Image #$iid isn't a published image — aborted, nothing changed."];
        $pid = (int)($img['post_id'] ?? 0);
        if ($pid > 0) { $old_notes[$base . 'ap/note/p/' . $pid] = true; $old_posts[$pid] = true; }
        else          { $old_notes[$base . 'ap/note/i/' . $iid] = true; }
    }

    try {
        $pdo->beginTransaction();
        $slug = 'ig-' . gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
        $pdo->prepare("INSERT INTO snap_posts
              (title, slug, description, post_type, status, created_at,
               allow_comments, allow_download, download_url, panorama_rows,
               post_img_size_pct, post_border_px, post_border_color, post_bg_color, post_shadow)
             VALUES ('', ?, '', 'carousel', 'published', NOW(), 1, 0, '', 1, 100, 0, '#000000', '#ffffff', 0)")
            ->execute([$slug]);
        $new_pid = (int)$pdo->lastInsertId();

        $pos = 0;
        foreach ($image_ids as $iid) {
            $ps = $pdo->prepare("SELECT img_size_pct, img_border_px, img_border_color, img_bg_color,
                                        img_shadow, img_crop_mode, img_focus_x, img_focus_y, img_zoom
                                 FROM snap_post_images WHERE image_id = ? LIMIT 1");
            $ps->execute([$iid]);
            $stl = $ps->fetch(PDO::FETCH_ASSOC) ?: [
                'img_size_pct' => 100, 'img_border_px' => 0, 'img_border_color' => '#000000',
                'img_bg_color' => '#ffffff', 'img_shadow' => 0, 'img_crop_mode' => 'fill',
                'img_focus_x' => 50, 'img_focus_y' => 50, 'img_zoom' => 100];
            // UNIQUE(image_id) — one pivot per image; drop the old before re-linking.
            $pdo->prepare("DELETE FROM snap_post_images WHERE image_id = ?")->execute([$iid]);
            $pdo->prepare("INSERT INTO snap_post_images
                  (post_id, image_id, sort_position, is_cover, img_size_pct, img_border_px,
                   img_border_color, img_bg_color, img_shadow, img_crop_mode, img_focus_x, img_focus_y, img_zoom)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$new_pid, $iid, $pos, ($iid === $cover_id ? 1 : 0),
                           $stl['img_size_pct'], $stl['img_border_px'], $stl['img_border_color'], $stl['img_bg_color'],
                           $stl['img_shadow'], $stl['img_crop_mode'], $stl['img_focus_x'], $stl['img_focus_y'], $stl['img_zoom']]);
            $pdo->prepare("UPDATE snap_images SET post_id = ? WHERE id = ?")->execute([$new_pid, $iid]);
            $pos++;
        }

        // Delete now-empty old single posts.
        foreach (array_keys($old_posts) as $pid) {
            $c = $pdo->prepare("SELECT COUNT(*) FROM snap_post_images WHERE post_id = ?");
            $c->execute([$pid]);
            if ((int)$c->fetchColumn() === 0) {
                $pdo->prepare("DELETE FROM snap_posts WHERE id = ?")->execute([$pid]);
                require_once __DIR__ . '/alternates.php'; snapsmack_alternates_forget($pdo, 'post', $pid); // 1015D: no orphaned alternate text
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return [false, 'Convert failed — nothing changed. (' . substr($e->getMessage(), 0, 160) . ')'];
    }

    // Federation: retract the old single Notes, seed the new carousel Note.
    $retracted = 0; $seeded = 0;
    if (sv_enabled($settings)) {
        foreach (array_keys($old_notes) as $nid) $retracted += sv_retract_note($pdo, $settings, $nid);
        $seeded = sv_seed_post($pdo, $settings, $new_pid);
    }
    $msg = 'Combined ' . count($image_ids) . ' images into carousel post #' . $new_pid . '. ';
    $msg .= sv_enabled($settings)
        ? "Queued Delete of the old singles to $retracted follower-inbox(es) and a Create for the carousel — they roll out on the delivery cron."
        : 'Federation is off, so nothing was sent out.';
    // Third element = the new carousel post id, so callers that need to position
    // the result (e.g. the lighttable's pin-in-place) don't have to re-query the
    // freshest carousel. Existing list($ok,$msg)=... callers ignore it safely.
    return [true, $msg, $new_pid];
}

/** Total published, federatable content units (standalone images + grouped
 *  posts) — the same basis as the outbox totalItems. Used for NodeInfo usage. */
function sv_public_unit_count(PDO $pdo, array $settings = []): int {
    return (int)sv_outbox_doc($pdo, $settings)['totalItems'];
}

/**
 * NodeInfo 2.0 document — the standard fediverse software/usage descriptor a
 * directory crawler (FediList, fediverse.observer) or a peer reads after the
 * two-step /.well-known/nodeinfo discovery link. SnapSmack is a single-actor
 * server: one user, registrations closed, ActivityPub only. Name + description
 * reuse the actor doc's exact source so identity is consistent across surfaces.
 */
function sv_nodeinfo_doc(PDO $pdo, array $settings): array {
    return [
        'version'           => '2.0',
        'software'          => ['name' => 'snapsmack', 'version' => SNAPSMACK_VERSION_SHORT],
        'protocols'         => ['activitypub'],
        'services'          => ['inbound' => [], 'outbound' => []],
        'openRegistrations' => false,
        'usage'             => [
            'users'      => ['total' => 1, 'activeHalfyear' => 1, 'activeMonth' => 1],
            'localPosts' => sv_public_unit_count($pdo, $settings),
        ],
        'metadata'          => [
            'nodeName'        => html_entity_decode((string)($settings['site_name'] ?? 'SnapSmack'), ENT_QUOTES | ENT_HTML5),
            'nodeDescription' => sv_actor_summary($settings),
        ],
    ];
}

/**
 * Outbox — a FULLY CRAWLABLE, paginated OrderedCollection (the "load existing
 * inventory" surface a remote server pulls to backfill a profile's whole back
 * catalogue, not just the newest page).
 *
 *   $page < 1  → the shell: OrderedCollection with totalItems + first + last.
 *   $page >= 1 → an OrderedCollectionPage: 20 items newest-first, chained with
 *                next (older) / prev (newer) so a puller can walk the entire
 *                history. A crawler follows `first`, then `next` until it runs
 *                out — Mastodon does this natively; Pixelfed's on-follow
 *                importer walks `next` too. Without these links a puller only
 *                ever sees the latest page, which was our old dead-end.
 *
 * Content units mirror the site's public streams: standalone images (post_id
 * NULL) each as one Note; grouped posts as ONE multi-attachment Note (Pixelfed
 * carousel shape). The window is produced by a single UNION ordered + sliced in
 * SQL, so only the page's own Notes are ever built regardless of library size.
 */
function sv_outbox_doc(PDO $pdo, array $settings, int $page = 0): array {
    $outbox  = sv_outbox_url($settings);
    $perPage = 20;
    // Carousel profiles publish grouped posts only, matching native backfill.
    $isCarousel = (($settings['site_mode'] ?? 'photoblog') === 'carousel');
    $standaloneGate = $isCarousel ? ' AND 1 = 0' : '';
    $postTypes = $isCarousel ? "'single','carousel','panorama'" : "'single','carousel','panorama','longform'";

    // Total published content units (standalone images + grouped posts).
    $total = 0;
    try {
        $total  = (int)$pdo->query(
            "SELECT COUNT(*) FROM snap_images
             WHERE img_status = 'published' AND img_date <= NOW() AND post_id IS NULL{$standaloneGate}"
        )->fetchColumn();
        $total += (int)$pdo->query(
            "SELECT COUNT(*) FROM snap_posts
             WHERE status = 'published' AND created_at <= NOW()
               AND fedi_enabled = 1
               AND post_type IN ({$postTypes})"
        )->fetchColumn();
    } catch (Exception $e) { /* shell/page stay valid on error */ }

    $lastPage = max(1, (int)ceil($total / $perPage));

    // Shell — advertise first AND last so the collection is walkable both ways.
    if ($page < 1) {
        return [
            '@context'   => 'https://www.w3.org/ns/activitystreams',
            'id'         => $outbox,
            'type'       => 'OrderedCollection',
            'totalItems' => $total,
            'first'      => $outbox . '?page=1',
            'last'       => $outbox . '?page=' . $lastPage,
        ];
    }

    if ($page > $lastPage) $page = $lastPage;
    $offset = ($page - 1) * $perPage;

    // One merged, globally-ordered window (newest first). The DB sorts + slices,
    // so pages never overlap or skip; deterministic tie-break on kind + id keeps
    // pagination stable when timestamps collide.
    //
    // HARD OVERRIDE: posts order by fedi_published_at — the grid order the
    // lighttable "IMPRINT ORDER FOR FEDIVERSE" tool stamps, strictly decreasing
    // down the grid (sv_sync_fedi_dates) — falling back to created_at only for a
    // post never imprinted. created_at is the ORIGINAL capture/import date: wonky
    // for imported libraries and identical across a same-shot trigram row, so
    // ordering the outbox by it flipped neighbouring rows and scrambled a
    // trigram's L/M/R (the tie broke on id). The delivered Notes already publish
    // fedi_published_at (sv_note_for_post), so the outbox — new-follower backfill
    // and the admin client's own-actor crawl — must order by the same key, or a
    // fresh ingest reproduces the wonky dates instead of your curated grid.
    $index = [];
    try {
        $stmt = $pdo->prepare(
            "SELECT id, d, kind FROM (
                SELECT id, COALESCE(fedi_published_at, img_date) AS d, 'image' AS kind FROM snap_images
                  WHERE img_status = 'published' AND img_date <= NOW() AND post_id IS NULL{$standaloneGate}
                UNION ALL
                SELECT id, COALESCE(fedi_published_at, created_at) AS d, 'post' AS kind FROM snap_posts
                  WHERE status = 'published' AND created_at <= NOW()
                    AND fedi_enabled = 1
                    AND post_type IN ({$postTypes})
             ) u
             ORDER BY d DESC, kind ASC, id DESC
             LIMIT " . (int)$perPage . " OFFSET " . (int)$offset
        );
        $stmt->execute();
        $index = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { /* empty page */ }

    // Bulk-fetch the full rows for just this window, keyed by id per kind.
    $imgIds  = [];
    $postIds = [];
    foreach ($index as $u) {
        if ($u['kind'] === 'post') $postIds[] = (int)$u['id'];
        else                       $imgIds[]  = (int)$u['id'];
    }
    $imgRows = [];
    $postRows = [];
    try {
        if ($imgIds) {
            $in = implode(',', array_map('intval', $imgIds));
            foreach ($pdo->query("SELECT * FROM snap_images WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $imgRows[(int)$r['id']] = $r;
            }
        }
        if ($postIds) {
            $in = implode(',', array_map('intval', $postIds));
            foreach ($pdo->query("SELECT * FROM snap_posts WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $postRows[(int)$r['id']] = $r;
            }
        }
    } catch (Exception $e) { /* partial page rather than a hard fail */ }

    $items = [];
    foreach ($index as $u) {
        $id = (int)$u['id'];
        if ($u['kind'] === 'post') {
            $row  = $postRows[$id] ?? null;
            $note = $row
                ? ((($row['post_type'] ?? '') === 'longform')
                    ? sv_note_for_longform($pdo, $row, $settings)
                    : sv_note_for_post($pdo, $row, $settings))
                : null;
        } else {
            $row  = $imgRows[$id] ?? null;
            $note = $row ? sv_note_for_image($pdo, $row, $settings) : null;
        }
        if ($note !== null) $items[] = sv_create_for_note($note, $settings);
    }

    $doc = [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => $outbox . '?page=' . $page,
        'type'         => 'OrderedCollectionPage',
        'partOf'       => $outbox,
        'orderedItems' => $items,
    ];
    if ($page < $lastPage) $doc['next'] = $outbox . '?page=' . ($page + 1);
    if ($page > 1)         $doc['prev'] = $outbox . '?page=' . ($page - 1);
    return $doc;
}

/**
 * Build Create-activity JSON for the N most-recent content units (standalone
 * images + grouped posts merged, newest first, then reversed to oldest-first
 * for tidy delivery, with trigram trios re-reversed to slot order 3→2→1 —
 * see sv_reverse_trigram_group_units). Used for the backfill sent to a NEW
 * follower and by RESYNC. Reuses the same Note builders as the sweep, so
 * trigram/carousel shaping is identical.
 */
function sv_ordered_units(PDO $pdo, array $settings, int $limit): array {
    if ($limit < 1) return [];

    // Pixelfed (and every Mastodon-API server) sorts a REMOTE profile purely by
    // ARRIVAL order — the local snowflake id it stamps when it ingests each Note.
    // The AP `published` timestamp only drives the "22h/1w" age label, never the
    // row position (verified in pixelfed-dev: accountStatusesById → orderByDesc
    // ('id'); Helpers sets created_at from published but the id is a fresh
    // snowflake at ingest). So the ONLY way to control the remote grid order is to
    // DELIVER in the order we want, one at a time — top-of-grid must arrive LAST
    // so it gets the highest id and lands on top.
    //
    // In CAROUSEL/GRAM mode the visible home grid is POSTS ONLY, laid out by the
    // stored snap_posts.sort_order (feed_relayout's canonical arrangement — the
    // exact order a visitor sees, whether chrono or hand-shuffled), NOT by raw
    // date. We therefore ENUMERATE posts in grid order and DELIVER reversed. Each
    // post federates as ONE Note (carousel = multi-attachment), so a carousel can
    // never fragment into singles, and standalone images (post_id NULL) — which
    // are not on the grid — are NOT federated as profile posts in this mode.
    // (If sort_order is unset the CASE falls back to created_at DESC — exactly the
    // grid's own fallback, so this is safe on a blog that never ran a relayout.)
    $is_carousel = (($settings['site_mode'] ?? 'photoblog') === 'carousel');

    $units = [];
    try {
        if ($is_carousel) {
            // Carry trigram slot + orientation (same shape the grid computes) so
            // the visual row-alignment pass below can run identically to the feed.
            $posts = $pdo->query(
                "SELECT p.*,
                        CASE WHEN tg.post_id_1 = p.id THEN 1
                             WHEN tg.post_id_2 = p.id THEN 2
                             WHEN tg.post_id_3 = p.id THEN 3
                             ELSE NULL END AS trigram_slot,
                        tg.orientation AS trigram_orientation
                 FROM snap_posts p
                 LEFT JOIN snap_trigrams tg ON tg.id = p.trigram_id
                 WHERE p.status = 'published' AND p.created_at <= NOW()
                   AND p.post_type IN ('single','carousel','panorama')
                   AND p.fedi_enabled = 1
                 ORDER BY CASE WHEN p.sort_order > 0 THEN 1 ELSE 0 END ASC,
                          p.sort_order ASC, p.id DESC
                 LIMIT " . (int)$limit
            )->fetchAll(PDO::FETCH_ASSOC);
            // Emitted TOP-OF-GRID-FIRST (raw sort_order; realigned below).
            foreach ($posts as $p) $units[] = ['date' => $p['created_at'], 'kind' => 'post', 'row' => $p];
        } else {
            // Photoblog / essay modes keep the original date-merged behaviour.
            $imgs = $pdo->query(
                "SELECT * FROM snap_images
                 WHERE img_status = 'published' AND img_date <= NOW() AND post_id IS NULL
                 ORDER BY img_date DESC LIMIT " . (int)$limit
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($imgs as $img) $units[] = ['date' => $img['img_date'], 'kind' => 'image', 'row' => $img];

            $posts = $pdo->query(
                "SELECT * FROM snap_posts
                 WHERE status = 'published' AND created_at <= NOW()
                   AND post_type IN ('single','carousel','panorama','longform')
                   AND fedi_enabled = 1
                 ORDER BY created_at DESC LIMIT " . (int)$limit
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($posts as $p) $units[] = ['date' => $p['created_at'], 'kind' => 'post', 'row' => $p];

            usort($units, fn($a, $b) => strcmp($b['date'], $a['date']));
            $units = array_slice($units, 0, $limit);
        }
    } catch (Exception $e) {
        return [];
    }

    // Never backfill a PARTIAL trigram — a trio is a 3-across banner and 1-2 of
    // 3 looks broken. Drop any trigram whose full trio isn't inside the window,
    // so an all-trigram blog lands on a multiple of 3 (a limit of 10 trims to 9;
    // set fediverse_backfill_count to 12 to send four trios). Non-trigram posts
    // and standalone images are unaffected.
    $trio_counts = [];
    foreach ($units as $u) {
        if ($u['kind'] === 'post' && (int)($u['row']['trigram_id'] ?? 0) > 0) {
            $tg = (int)$u['row']['trigram_id'];
            $trio_counts[$tg] = ($trio_counts[$tg] ?? 0) + 1;
        }
    }
    $units = array_values(array_filter($units, function ($u) use ($trio_counts) {
        if ($u['kind'] !== 'post') return true;
        $tg = (int)($u['row']['trigram_id'] ?? 0);
        if ($tg === 0) return true;
        return ($trio_counts[$tg] ?? 0) >= 3;   // keep only complete trios
    }));

    // Match the DISPLAYED grid EXACTLY. Carousel mode renders through
    // trigram_align_backfill (singles slide up so a trigram row starts at column
    // 0, and L/M/R are glued), so the on-screen order diverges from raw sort_order
    // right where a trigram meets singles. Federate that SAME visual order or the
    // trigram row swaps with its neighbour on the remote (the "2nd/3rd row
    // flipped" bug). Runs on the trio-complete set, before the delivery reverse.
    if ($is_carousel) {
        if (!function_exists('trigram_align_backfill')) require_once __DIR__ . '/trigram.php';
        if (function_exists('trigram_align_backfill')) {
            $rows  = trigram_align_backfill(array_map(function ($u) { return $u['row']; }, $units));
            $units = array_map(function ($r) {
                return ['date' => $r['created_at'], 'kind' => 'post', 'row' => $r];
            }, $rows);
        }
    }

    // Delivery order = REVERSE of display order, so the top-of-grid unit arrives
    // LAST and lands on top of the remote profile (Pixelfed = arrival-id desc).
    $units = array_reverse($units);

    // In carousel mode the grid keeps each trio contiguous by sort_order, so the
    // global reverse already emits it slot3→slot1 — the remote row then reads
    // left-to-right (slot1 arrives last = highest id = leftmost). Only the
    // date-merged modes, where a trio isn't guaranteed contiguous, still need the
    // explicit slot-order pass.
    if (!$is_carousel) {
        $units = sv_reverse_trigram_group_units($units);
    }

    return $units;
}

/** The ordered units as JSON Create activities, in delivery order. Thin wrapper
 *  over sv_ordered_units — the single source of federation order. */
function sv_recent_creates(PDO $pdo, array $settings, int $limit = 10): array {
    if ($limit < 1) return [];
    $out = [];
    foreach (sv_ordered_units($pdo, $settings, $limit) as $u) {
        $note = ($u['kind'] === 'post')
            ? ((($u['row']['post_type'] ?? '') === 'longform')
                ? sv_note_for_longform($pdo, $u['row'], $settings)
                : sv_note_for_post($pdo, $u['row'], $settings))
            : sv_note_for_image($pdo, $u['row'], $settings);
        if ($note !== null) $out[] = json_encode(sv_create_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
    }
    return $out;
}

/**
 * Federatable unit total — how many posts/images a follower would see on the
 * remote profile (mode-aware; mirrors sv_ordered_units' source sets, no limit).
 * Drives the over-500 "more on the site" backfill addendum and its count.
 */
function sv_federatable_total(PDO $pdo, array $settings): int {
    $is_carousel = (($settings['site_mode'] ?? 'photoblog') === 'carousel');
    try {
        if ($is_carousel) {
            return (int)$pdo->query(
                "SELECT COUNT(*) FROM snap_posts
                 WHERE status = 'published' AND created_at <= NOW()
                   AND post_type IN ('single','carousel','panorama') AND fedi_enabled = 1"
            )->fetchColumn();
        }
        $imgs = (int)$pdo->query(
            "SELECT COUNT(*) FROM snap_images
             WHERE img_status = 'published' AND img_date <= NOW() AND post_id IS NULL"
        )->fetchColumn();
        $posts = (int)$pdo->query(
            "SELECT COUNT(*) FROM snap_posts
             WHERE status = 'published' AND created_at <= NOW()
               AND post_type IN ('single','carousel','panorama','longform') AND fedi_enabled = 1"
        )->fetchColumn();
        return $imgs + $posts;
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * The "more on the site" backfill addendum — one welcome Note delivered AFTER the
 * capped backfill when the catalogue is bigger than the window, so a new follower
 * knows there is a deeper gallery and where to find it. Stamped now so it arrives
 * last and lands on top; links back to the blog (images always load from origin).
 */
function sv_backfill_addendum_create(PDO $pdo, array $settings, int $shown, int $total): string {
    $site = rtrim(sv_base($settings), '/');
    $name = trim((string)($settings['site_name'] ?? '')) ?: $site;
    $content = '<p>You\'re now following <strong>' . htmlspecialchars($name) . '</strong>. '
             . 'This is the latest ' . number_format($shown) . ' of ' . number_format($total)
             . ' photographs — see the full gallery at <a href="' . htmlspecialchars($site) . '/">'
             . htmlspecialchars(preg_replace('#^https?://#', '', $site)) . '</a>.</p>';
    $now  = gmdate('Y-m-d\TH:i:s\Z');
    $note = [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => sv_base($settings) . 'ap/note/welcome-' . bin2hex(random_bytes(8)),
        'type'         => 'Note',
        'attributedTo' => sv_actor_url($settings),
        'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc'           => [sv_followers_url($settings)],
        'published'    => $now,
        'url'          => $site . '/',
        'sensitive'    => false,
        'content'      => $content,
    ];
    return json_encode(sv_create_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
}

/**
 * Process pending first-follow backfill jobs (recorded by the inbox Follow
 * handler). Builds up to fediverse_backfill_count (default 5) recent Creates
 * via sv_recent_creates — reusing the exact grid/trigram delivery order — queues
 * them to each follower's inbox for the paced drain, then (catalogue over 500) a
 * single "more on the site" addendum Note. One-shot: the job row is deleted once
 * queued. Bounded per run so a burst of new follows can't build a giant tick; the
 * rest are picked up next cron. Grid-order dates are synced once up front, and the
 * Create set is built once and shared across this tick's jobs.
 * When $actor_url is supplied, only that actor's pending job is built. The
 * returned queue-id range lets a web fallback drain exactly those activities
 * instead of unrelated global backlog.
 * Returns [jobsProcessed, deliveriesQueued, firstQueueId, lastQueueId].
 */
function sv_process_backfill_jobs(PDO $pdo, array $settings, int $max_jobs = 3,
                                  ?string $actor_url = null): array {
    $cap = (int)($settings['fediverse_backfill_count'] ?? 5);
    if ($cap < 1) return [0, 0, null, null];
    try {
        if ($actor_url !== null) {
            $jst = $pdo->prepare(
                "SELECT * FROM snap_ap_backfill_jobs
                 WHERE actor_url = ? ORDER BY id ASC LIMIT " . max(1, $max_jobs)
            );
            $jst->execute([$actor_url]);
            $jobs = $jst->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $jobs = $pdo->query(
                "SELECT * FROM snap_ap_backfill_jobs ORDER BY id ASC LIMIT " . max(1, $max_jobs)
            )->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Exception $e) { return [0, 0, null, null]; }
    if (!$jobs) return [0, 0, null, null];

    sv_sync_fedi_dates($pdo, $settings);              // grid-order dates before building
    $creates = sv_recent_creates($pdo, $settings, $cap);
    $shown   = count($creates);
    $total   = sv_federatable_total($pdo, $settings);

    $jobsDone = 0; $queued = 0; $firstQueueId = null; $lastQueueId = null;
    foreach ($jobs as $job) {
        $inbox = (string)$job['inbox_url'];
        if ($inbox !== '') {
            foreach ($creates as $create_json) {
                $qid = sv_queue_delivery($pdo, $inbox, $create_json, null, 100);
                if ($firstQueueId === null) $firstQueueId = $qid;
                $lastQueueId = $qid;
                $queued++;
            }
            if ($total > 500) {
                $qid = sv_queue_delivery($pdo, $inbox, sv_backfill_addendum_create($pdo, $settings, $shown, $total), null, 100);
                if ($firstQueueId === null) $firstQueueId = $qid;
                $lastQueueId = $qid;
                $queued++;
            }
        }
        $pdo->prepare("DELETE FROM snap_ap_backfill_jobs WHERE id = ?")->execute([$job['id']]);
        $jobsDone++;
    }
    return [$jobsDone, $queued, $firstQueueId, $lastQueueId];
}

/** Approved LOCAL (non-fediverse) comment ids attached to a content unit, in
 *  post order (oldest first). For a grouped post that means comments on ANY of
 *  its member images; for a standalone image, that image's comments. Remote
 *  (fediverse-sourced) comments are excluded — they already live out there. */
function sv_unit_comment_ids(PDO $pdo, array $u): array {
    if (($u['kind'] ?? '') === 'image') {
        $iids = [(int)($u['row']['id'] ?? 0)];
    } else {
        $iids = array_map(fn($im) => (int)$im['id'], sv_post_images($pdo, (int)($u['row']['id'] ?? 0)));
    }
    $iids = array_values(array_filter($iids));
    if (!$iids) return [];
    $in = implode(',', array_map('intval', $iids));
    try {
        $rows = $pdo->query(
            "SELECT id FROM snap_comments
             WHERE img_id IN ($in) AND is_approved = 1
               AND (ap_source IS NULL OR ap_source <> 'fediverse')
             ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) { return []; }
    return array_map('intval', $rows);
}

/**
 * FULL ordered (re)seed for a clean rebuild — Sean's four hard requirements:
 *   1. EVERY published post goes out (up to $limit; set it to the full count).
 *   2. EXACT grid order — sv_ordered_units delivers bottom-of-grid first so the
 *      top-of-grid post arrives last and lands on top (Pixelfed = arrival order).
 *   3. Carousels INTACT — one multi-attachment Note per post (sv_note_for_post).
 *   4. Comments + hashtags TRAVEL — hashtags ride inside the Note; each post's
 *      approved LOCAL comments are queued as threaded reply Creates immediately
 *      AFTER the post's Note, so they thread correctly on arrival. Replies are
 *      excluded from the remote profile grid (Pixelfed: whereNull in_reply_to_id),
 *      so interleaving them never disturbs post order.
 *
 * @return array [postsQueued, commentsQueued, deliveries]
 */
function sv_reseed_all(PDO $pdo, array $settings, ?int $limit = null): array {
    if (!sv_enabled($settings)) return [0, 0, 0];
    if ($limit === null) $limit = (int)($settings['fediverse_backfill_count'] ?? 5);

    // Keep published metadata aligned with grid order for servers that honour it.
    // Pixelfed profile position is still ingestion-id based, so the reversed,
    // paced delivery order below remains authoritative there.
    sv_sync_fedi_dates($pdo, $settings);

    $units   = sv_ordered_units($pdo, $settings, $limit);
    $inboxes = sv_follower_inboxes($pdo);
    if (!$units || !$inboxes) return [0, 0, 0];

    $posts = 0; $comments = 0; $deliveries = 0;
    $mark_pushed = $pdo->prepare("UPDATE snap_posts SET fedi_pushed_at = NOW() WHERE id = ?");
    foreach ($units as $u) {
        $note = ($u['kind'] === 'post')
            ? sv_note_for_post($pdo, $u['row'], $settings)
            : sv_note_for_image($pdo, $u['row'], $settings);
        if ($note === null) continue;
        $create = json_encode(sv_create_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
        foreach ($inboxes as $ib) { sv_queue_delivery($pdo, $ib, $create, null, 100); $deliveries++; }
        if ($u['kind'] === 'post') $mark_pushed->execute([(int)$u['row']['id']]);
        $posts++;
        // Threaded local comments right after their content Note (same FIFO queue
        // → the parent Note always arrives first). sv_federate_comment fans out
        // to follower inboxes (and any mentioned commenter) itself.
        foreach (sv_unit_comment_ids($pdo, $u) as $cid) {
            sv_federate_comment($pdo, $cid, $settings);
            $comments++;
        }
    }
    return [$posts, $comments, $deliveries];
}

/**
 * RE-IMPRINT — force followers that pinned the OLD dates to re-ingest in the
 * current grid order.
 *
 * The fediverse fixes a post's date at first sight, so a follower who already
 * holds your posts never re-sorts no matter how you reseed. This bumps the
 * federation GENERATION (so every Note gets a brand-new id), retracts the
 * current generation's Notes from every follower, then seeds everything fresh
 * under the new ids (dates imprinted first). The remote deletes the stale posts
 * and ingests the new-id posts clean, in your exact order. Same stable actor,
 * so followers are kept. A deliberate one-shot; it doubles the delivery queue
 * (a Delete + a Create per post), paced by the cron.
 *
 * @return array [retracted, posts_seeded, deliveries]
 */
function sv_reimprint(PDO $pdo, array &$settings, ?int $limit = null): array {
    if (!sv_enabled($settings)) return [0, 0, 0];
    // Retract the CURRENT-generation Notes (before the bump) from every follower.
    $base   = sv_base($settings);
    $suffix = sv_gen_suffix($settings);
    $retracted = 0;
    foreach (sv_ordered_units($pdo, $settings, 100000) as $u) {
        $nid = ($u['kind'] === 'post')
            ? $base . 'ap/note/p/' . (int)$u['row']['id'] . $suffix
            : $base . 'ap/note/i/' . (int)$u['row']['id'] . $suffix;
        $retracted += sv_retract_note($pdo, $settings, $nid);
    }
    // Bump the generation → all NEW Note ids carry the new suffix.
    $newgen = (int)($settings['fediverse_fedi_gen'] ?? 1) + 1;
    sv_set_setting($pdo, $settings, 'fediverse_fedi_gen', (string)$newgen);
    // Seed everything fresh under the new ids (sv_reseed_all imprints dates first).
    list($posts, , $deliveries) = sv_reseed_all($pdo, $settings, $limit);
    return [$retracted, $posts, $deliveries];
}

/**
 * Encode the BLOG GRID ORDER into each post's fediverse `published` date.
 *
 * THE thing that actually controls remote order: Pixelfed (and Mastodon web)
 * sort a profile by the Note's `published` timestamp — NOT by delivery/arrival
 * order. Our grid orders by `sort_order`, which can disagree with capture date
 * (a manual arrangement, or two posts shot the same day in feed order). Where it
 * disagrees, the remote floats the chronologically-newer post above the older
 * one and the grid rows swap.
 *
 * Fix: walk the grid TOP-to-BOTTOM and assign strictly-DECREASING published
 * timestamps. Each post keeps its real `created_at` where that already preserves
 * grid order; only an out-of-order post is nudged just below its predecessor
 * (1s steps), so date labels stay honest on a chronological feed and only the
 * genuinely-reordered posts shift. sv_note_for_post already prefers
 * fedi_published_at, so a reseed then lands in exact grid order on the remote.
 *
 * @return int posts restamped
 */
function sv_sync_fedi_dates(PDO $pdo, array $settings): int {
    // Grid display order (top first) = the delivery enumerator, un-reversed.
    $units = array_reverse(sv_ordered_units($pdo, $settings, 100000));
    if (!$units) return 0;
    // 0.7.403: stamp BOTH GRAM posts (snap_posts) AND SMACKONEOUT standalone
    // images (snap_images), so the remote's date-sort reproduces the grid for a
    // photoblog too — not just carousel posts. Source date is per-kind from the
    // unit's own row (created_at / img_date), robust across the trigram realign.
    $updPost = $pdo->prepare("UPDATE snap_posts  SET fedi_published_at = ? WHERE id = ?");
    $updImg  = $pdo->prepare("UPDATE snap_images SET fedi_published_at = ? WHERE id = ?");
    $prev = null; $n = 0;
    foreach ($units as $u) {
        $kind = $u['kind'] ?? '';
        if ($kind !== 'post' && $kind !== 'image') continue;
        $src = ($kind === 'post') ? ($u['row']['created_at'] ?? null) : ($u['row']['img_date'] ?? null);
        $created = strtotime((string)($src ?? 'now')) ?: time();
        $fp = ($prev === null) ? $created : min($created, $prev - 1);
        $prev = $fp;
        $stmt = ($kind === 'post') ? $updPost : $updImg;
        $stmt->execute([date('Y-m-d H:i:s', $fp), (int)($u['row']['id'] ?? 0)]);
        $n++;
    }
    return $n;
}

/** How many published, federation-eligible posts are STAGED — never pushed, or
 *  edited since their last push. Drives the "N staged" hint on the FEDIVERSE
 *  page in MANUAL push mode. */
function sv_staged_count(PDO $pdo): int {
    try {
        return (int)$pdo->query(
            "SELECT COUNT(*) FROM snap_posts
             WHERE status = 'published' AND fedi_enabled = 1
               AND post_type IN ('single','carousel','panorama','longform')
               AND (fedi_pushed_at IS NULL OR updated_at > fedi_pushed_at)"
        )->fetchColumn();
    } catch (Exception $e) { return 0; }
}

// ─── Publish sweep (PULL model — zero posting-flow edits) ────────────────────

/**
 * Reverse each consecutive run of posts sharing a trigram_id so the trio
 * DELIVERS in slot order 3→2→1. Remote timelines are reverse-chronological
 * (newest on top / leftmost), so arriving 3,2,1 makes followers read
 * L→M→R (1,2,3) top-down — the same left-to-right the blog banner reads.
 */
function sv_reverse_trigram_groups(array $rows): array {
    $out = []; $buf = []; $tg = 0;
    $flush = function () use (&$out, &$buf) {
        if ($buf) { $out = array_merge($out, array_reverse($buf)); $buf = []; }
    };
    foreach ($rows as $r) {
        $rtg = (int)($r['trigram_id'] ?? 0);
        if ($rtg !== 0 && $rtg === $tg) { $buf[] = $r; continue; }
        $flush();
        if ($rtg !== 0) { $tg = $rtg; $buf[] = $r; }
        else            { $tg = 0;    $out[] = $r; }
    }
    $flush();
    return $out;
}

/**
 * Same consecutive-run reversal as sv_reverse_trigram_groups, but for the
 * {date,kind,row} unit wrapper sv_recent_creates uses (standalone images and
 * grouped posts interleaved). An image unit — or a post with trigram_id 0 —
 * breaks a run, same rule as the sweep's post-only version. Without this,
 * backfill-on-follow and RESYNC deliver trigram trios in whatever order
 * created_at happened to sort them, which only reads L→M→R on the remote
 * grid by coincidence; the sweep path has always applied this, backfill/
 * resync never did.
 */
function sv_reverse_trigram_group_units(array $units): array {
    $out = []; $buf = []; $tg = 0;
    $flush = function () use (&$out, &$buf) {
        if ($buf) { $out = array_merge($out, array_reverse($buf)); $buf = []; }
    };
    foreach ($units as $u) {
        $rtg = ($u['kind'] === 'post') ? (int)($u['row']['trigram_id'] ?? 0) : 0;
        if ($rtg !== 0 && $rtg === $tg) { $buf[] = $u; continue; }
        $flush();
        if ($rtg !== 0) { $tg = $rtg; $buf[] = $u; }
        else            { $tg = 0;    $out[] = $u; }
    }
    $flush();
    return $out;
}

/**
 * Federate content published since the last sweep. Two independent
 * streams, each with its own datetime marker (no item can be skipped by
 * the per-sweep cap — the next cron resumes where this one stopped):
 *   - standalone images (post_id NULL)  → one Note each outside Carousel
 *     marker: fediverse_last_img_federated_at
 *   - grouped posts (single/carousel/panorama) → ONE multi-attachment
 *     Note per post (Pixelfed carousel shape)
 *     marker: fediverse_last_post_federated_at
 * First run initialises both markers to NOW and federates NOTHING — an
 * existing library (e.g. 10k Flickr imports) is never blasted at
 * followers. Scheduled (future-dated) content federates once its date
 * arrives. Caps at 20 units per stream per sweep. Returns [units, queued].
 */
function sv_sweep_new_posts(PDO $pdo, array &$settings): array {
    $now = date('Y-m-d H:i:s');
    $img_marker  = trim($settings['fediverse_last_img_federated_at'] ?? '');
    $post_marker = trim($settings['fediverse_last_post_federated_at'] ?? '');
    if ($img_marker === '' || $post_marker === '') {
        if ($img_marker === '')  sv_set_setting($pdo, $settings, 'fediverse_last_img_federated_at', $now);
        if ($post_marker === '') sv_set_setting($pdo, $settings, 'fediverse_last_post_federated_at', $now);
        sv_set_setting($pdo, $settings, 'fediverse_last_img_federated_id', '0');
        sv_set_setting($pdo, $settings, 'fediverse_last_post_federated_id', '0');
        return [0, 0];
    }
    // MANUAL push mode (0.7.367): the sweep NEVER auto-federates. New posts,
    // imports and batch uploads publish to the blog and WAIT — you arrange the
    // grid lighttable, then push deliberately from the FEDIVERSE page (Seed /
    // full rebuild) in your curated order. We keep the markers current to NOW so
    // flipping back to AUTO doesn't blast the whole staged backlog at followers.
    if (($settings['fediverse_push_mode'] ?? 'auto') === 'manual') {
        sv_set_setting($pdo, $settings, 'fediverse_last_img_federated_at',  $now);
        sv_set_setting($pdo, $settings, 'fediverse_last_post_federated_at', $now);
        return [0, 0];
    }
    // Markers are (datetime, id) PAIRS: the id tie-break means same-second
    // content is never skipped when a sweep stops mid-second (e.g. batch
    // posts sharing a timestamp, or a deferred trigram trio).
    $img_marker_id  = (int)($settings['fediverse_last_img_federated_id']  ?? 0);
    $post_marker_id = (int)($settings['fediverse_last_post_federated_id'] ?? 0);

    $inboxes = sv_follower_inboxes($pdo);
    $relay_inbox = '';
    if (($settings['photoblogs_relay_joined'] ?? '0') === '1') {
        $rs = $pdo->prepare("SELECT inbox_url FROM snap_ap_following WHERE actor_url=? AND state='accepted' LIMIT 1");
        $rs->execute([sv_relay_actor_url($settings)]);
        $relay_inbox = (string)($rs->fetchColumn() ?: '');
    }
    $units = 0; $queued = 0;
    $isCarousel = ($settings['site_mode'] ?? 'photoblog') === 'carousel';

    $fanout = function (?array $note) use ($pdo, $settings, $inboxes, $relay_inbox, &$queued) {
        if ($note === null) return;
        $create = json_encode(sv_create_for_note($note, $settings), JSON_UNESCAPED_SLASHES);
        foreach ($inboxes as $inbox) {
            sv_queue_delivery($pdo, $inbox, $create);
            $queued++;
        }
        // Best-effort relay notify is queued only after the native Note exists;
        // relay availability never delays or rolls back publishing.
        if ($relay_inbox !== '' && !in_array($relay_inbox, $inboxes, true)) {
            sv_queue_delivery($pdo, $relay_inbox, $create);
            $queued++;
        }
    };

    // Stream 1: standalone images.
    $stmt = $pdo->prepare(
        "SELECT * FROM snap_images
         WHERE img_status = 'published' AND post_id IS NULL
           AND (img_date > ? OR (img_date = ? AND id > ?)) AND img_date <= ?
         ORDER BY img_date ASC, id ASC LIMIT 20"
    );
    $stmt->execute([$img_marker, $img_marker, $img_marker_id, $now]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // The Carousel feed is posts only, matching the outbox and backfill.
    // Keep advancing the image cursor so a mode change does not replay this batch.
    if (!$isCarousel) {
        foreach ($rows as $img) {
            $fanout(sv_note_for_image($pdo, $img, $settings));
            $units++;
        }
    }
    if ($rows) {
        $last = $rows[count($rows) - 1];
        sv_set_setting($pdo, $settings, 'fediverse_last_img_federated_at', $last['img_date']);
        sv_set_setting($pdo, $settings, 'fediverse_last_img_federated_id', (string)(int)$last['id']);
    }

    // Stream 2: grouped posts — one Note per post, all images attached.
    // Trigram trios are reversed so they DELIVER 3→2→1: remote
    // reverse-chronological timelines then read L→M→R, matching the banner.
    $stmt = $pdo->prepare(
        "SELECT * FROM snap_posts
         WHERE status = 'published' AND post_type IN ('single','carousel','panorama','longform')
           AND fedi_enabled = 1
           AND (created_at > ? OR (created_at = ? AND id > ?)) AND created_at <= ?
         ORDER BY created_at ASC, id ASC LIMIT 21"
    );
    $stmt->execute([$post_marker, $post_marker, $post_marker_id, $now]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // Never split a trigram trio across sweeps: if the window ends mid-trio,
    // defer the partial trio to the next run (LIMIT 21 gives look-ahead; the
    // id tie-break marker guarantees the deferred rows are picked up next).
    while (count($rows) > 1) {
        $last = $rows[count($rows) - 1];
        $tg   = (int)($last['trigram_id'] ?? 0);
        if ($tg === 0) break;
        $trio = array_filter($rows, function ($r) use ($tg) { return (int)($r['trigram_id'] ?? 0) === $tg; });
        if (count($trio) >= 3 && count($rows) <= 20) break;  // trio complete and inside the cap
        array_pop($rows);                                    // defer the partial trio
    }
    $rows = array_slice($rows, 0, 20);
    $sweep_mark = $pdo->prepare("UPDATE snap_posts SET fedi_pushed_at = NOW() WHERE id = ?");
    foreach (sv_reverse_trigram_groups($rows) as $post) {
        $postType = $post['post_type'] ?? '';
        // Carousel outbox and backfill omit longform. Leave it unmarked
        // but advance the cursor over its row, as with standalone images.
        if ($isCarousel && $postType === 'longform') continue;
        // Longform posts build their Note differently (slug permalink, l/ id
        // space, body-scraped images). Everything else keeps the exact
        // grouped-post path. Null (no live content) skips, as today.
        $note = $postType === 'longform'
            ? sv_note_for_longform($pdo, $post, $settings)
            : sv_note_for_post($pdo, $post, $settings);
        $fanout($note);
        $sweep_mark->execute([(int)$post['id']]);
        $units++;
    }
    if ($rows) {
        $last = $rows[count($rows) - 1];   // last KEPT row in ASC order
        sv_set_setting($pdo, $settings, 'fediverse_last_post_federated_at', $last['created_at']);
        sv_set_setting($pdo, $settings, 'fediverse_last_post_federated_id', (string)(int)$last['id']);
    }

    return [$units, $queued];
}

/**
 * Run one full delivery + maintenance sweep — the same work cron-fediverse.php
 * does on its normal (non-resync) run, but callable from the web so the owner can
 * trigger it from the admin ("Run Fediverse jobs now") on hosts that block cron and
 * exec(). Takes the SAME cross-process advisory lock as the CLI cron, so a web
 * trigger and the scheduled cron can never drain the queue at the same time. Also
 * pulls the mesh roster so the FEDBOARD site-picker refreshes without the Multisite
 * admin page. Returns a summary array; ['busy'=>true] when a sweep already holds the
 * lock, ['disabled'=>true] when federation is off.
 */
function sv_run_sweep(PDO $pdo, array &$settings): array
{
    if (!sv_enabled($settings)) {
        return ['busy' => false, 'disabled' => true];
    }
    $root      = dirname(__DIR__);
    // v2 deliberately leaves behind the pre-0.7.662 lock namespace. A CLI
    // worker wedged forever in unbounded DNS cannot release its advisory lock,
    // and shared hosting does not expose its process table to the application.
    $lock_name = 'snapsmack_sv2_' . substr(hash('sha256', realpath($root) ?: $root), 0, 39);
    $ls = $pdo->prepare("SELECT GET_LOCK(?, 0)");
    $ls->execute([$lock_name]);
    if ((int)$ls->fetchColumn() !== 1) {
        return ['busy' => true];
    }
    try {
        $mesh = $root . '/core/mesh-helpers.php';
        if (is_file($mesh)) {
            require_once $mesh;
        }
        sv_ensure_tables($pdo);
        sv_ensure_keys($pdo, $settings);

        // Activate due prompt drafts before the first drain so their freshly
        // swept Create deliveries can leave during this same worker pass.
        if (function_exists('pc_activate_due_prompts')) {
            pc_activate_due_prompts($pdo, $settings);
        }
        list($units, $queued) = sv_sweep_new_posts($pdo, $settings);

        // Existing deliveries are the primary job. Everything below can make
        // remote requests and is optional maintenance; none of it may starve
        // rows which are already due.
        list($sent, $failed) = sv_process_deliveries(
            $pdo, $settings, 1000, sv_delivery_cadence($settings), null, null, null, 240
        );

        $mesh_follow = sv_reconcile_mesh_follows($pdo, $settings, 1);

        // 0.7.613D "CHANGE OF ADDRESS": once per installed version, re-resolve
        // every active follower's delivery inbox from their LIVE actor doc.
        // Follower rows captured under old builds can hold a stale or plain
        // wrong inbox URL, and if the wrong endpoint answers 2xx the delivery
        // "succeeds" into a void — the exact fleet blackhole of 2026-09-03.
        // This heals every flavour of wrong without waiting for a failure.
        sv_repair_follower_inboxes_once($pdo, $settings);
        // Clear a stale self-inflicted inbox IP-ban (pre-666D limiter). One-shot
        // per version, roster-scoped — see sv_heal_stale_inbox_bans_once.
        sv_heal_stale_inbox_bans_once($pdo, $settings);

        $relay_ingest = function_exists('sc_relay_process_ingest_jobs')
            ? sc_relay_process_ingest_jobs($pdo, $settings, 20) : [0, 0];
        if (function_exists('sc_relay_recover_member_outboxes')) {
            sc_relay_recover_member_outboxes($pdo, $settings, 5, 20);
        }
        if (function_exists('pc_cron_maintain')) {
            pc_cron_maintain($pdo, $settings, 25);
        }

        list($bf_jobs, $bf_q)   = sv_process_backfill_jobs($pdo, $settings);
        $actor_upd = sv_maybe_push_actor_update($pdo, $settings);

        // Refresh the mesh roster so the FEDBOARD picker fills (the only other
        // caller of ms_ingest_roster is the Multisite admin page).
        $roster = ['added' => 0, 'updated' => 0, 'pruned' => 0, 'ok' => false];
        if (function_exists('ms_spoke_pull_roster')) {
            try {
                $roster = ms_spoke_pull_roster($pdo, $settings);
            } catch (Throwable $e) {
            }
        }

        sv_set_setting($pdo, $settings, 'fediverse_cron_last_run', date('Y-m-d H:i:s'));
        sv_set_setting($pdo, $settings, 'fediverse_cron_last_completed', date('Y-m-d H:i:s'));
        sv_set_setting($pdo, $settings, 'fediverse_cron_last_status', 'ok');
        // Record what this run delivered so the delivery-log page can SHOW
        // success (sent rows are deleted, so they vanish otherwise).
        sv_set_setting($pdo, $settings, 'fediverse_cron_last_sent', (string)(int)$sent);
        sv_set_setting($pdo, $settings, 'fediverse_cron_last_failed', (string)(int)$failed);

        return [
            'busy'      => false,
            'units'     => $units,
            'queued'    => $queued,
            'bf_jobs'   => $bf_jobs,
            'bf_queued' => $bf_q,
            'sent'      => $sent,
            'failed'    => $failed,
            'relay'     => $relay_ingest,
            'roster'    => $roster,
            'actor_upd' => $actor_upd,
            'mesh_follow'=> $mesh_follow,
        ];
    } finally {
        try {
            $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$lock_name]);
        } catch (Throwable $e) {
        }
    }
}
// ===== SNAPSMACK EOF =====
