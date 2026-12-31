<?php
// SECAUDIT 050-B — direct-access guard: backend include, never a URL entry point.
// Refuse a direct HTTP request regardless of web server (the Apache deny-list is
// Apache-only and drifts). CLI and normal includes pass through untouched.
if (PHP_SAPI !== 'cli' && !empty($_SERVER['SCRIPT_FILENAME'])
    && @realpath($_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    http_response_code(404);
    exit;
}
/**
 * SNAPSMACK - Core Updater Engine
 *
 * Backend functions for the self-update system. Handles downloading release
 * packages, verifying SHA-256 checksums and Ed25519 signatures, extracting
 * updates while respecting protected paths, running schema migrations, and
 * performing rollback on failure.
 *
 * This file is a function library — it does not output HTML or handle routing.
 * The admin UI (smack-update.php) and cron checker (cron-version-check.php)
 * call these functions.
 *
 * SECURITY MODEL:
 * - Downloads are verified with SHA-256 checksum + Ed25519 signature
 * - Protected paths (db.php, skins/, uploads/, etc.) are never overwritten
 * - A full backup is forced before any extraction
 * - Migrations run inside transactions where possible
 * - Rollback restores from the pre-update backup on failure
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




// Diagnostic logger — extraction-lifecycle troubleshooting trail (logs/updater.log).
require_once __DIR__ . '/diaglog.php';
require_once __DIR__ . '/version-series.php';

// release-pubkey.php holds the Ed25519 public key for verifying release packages.
// It is PUBLIC — safe to ship and commit; only the matching private key (held in
// Smack Central's sc-config.php) is secret.
//
// SELF-HEAL (0.7.313): the installer historically never wrote this file, so
// installs booted on the all-zero placeholder — signature verification disabled
// and VAX refusing every payload. If the file is missing or still the
// placeholder, write the canonical public key so the whole fleet converges on
// signed verification after this update lands. A real/rotated key already in
// place is left untouched. Fail-safe: if the write can't happen (permissions),
// behaviour falls back to the old SHA-only path — no regression.
$_rpk_file = __DIR__ . '/release-pubkey.php';
/**
 * SECAUDIT 047 — the deferred updater fail-open, closed.
 *
 * BUZZERS has carried this since August: "the narrow updater fail-open edge
 * case remains documented as a deferred low-risk item because changing the
 * fleet's sole repair path requires a separate deliberate review." Sean asked
 * for it on 2026-11-27: "i don't like holes left open." This is that review.
 *
 * WHAT THE HOLE ACTUALLY WAS, measured on dev before any change. The canonical
 * public key is COMPILED INTO THIS FILE, a few lines below. So "no key is
 * known" was never true. But the key the verifier used came from a CONSTANT,
 * and a constant cannot be redefined:
 *
 *   release-pubkey.php exists holding the all-zero placeholder
 *     -> require_once defines SNAPSMACK_RELEASE_PUBKEY as zeros
 *     -> the self-heal below rewrites the FILE, but its
 *        `if (!defined(...))` cannot correct the constant, which is defined
 *     -> SNAPSMACK_SIGNING_ENFORCED is therefore false for this whole request
 *     -> updater_verify_signature() returns TRUE for any signature, with
 *        nothing but an error_log to show it
 *
 * TWO PATHS FOLLOWED FROM THAT, and the second is the sharper one:
 *   1. an install whose release-pubkey.php holds the placeholder AND is not
 *      writable never escapes the state, so every update it ever applies is
 *      accepted unverified.
 *   2. EVEN WHEN THE SELF-HEAL WRITE SUCCEEDS, the constant stays the
 *      placeholder for the remainder of that request -- and that request is
 *      the one applying the update. The key is only real from the NEXT request
 *      onward. So the healing update itself went in unverified.
 *
 * THE FIX IS TO STOP READING THE KEY OFF A CONSTANT. updater_release_pubkey()
 * prefers a real key on disk, so a ROTATED key still wins, and falls back to
 * the canonical key compiled in here. A real key is therefore always
 * available, both placeholder fail-open branches become unreachable, and
 * verification always actually happens.
 *
 * ONE OPERATIONAL CONSEQUENCE, FLAGGED FOR SEAN RATHER THAN BURIED: with a
 * real key now always present, a host whose PHP has NO libsodium goes from
 * "updates apply, unverified" to "updates REFUSED". That is the secure answer
 * and it is the standing rule, but it is a change to the fleet's only repair
 * path and he should know it rather than discover it. Whether any live site
 * lacks libsodium is NOT CHECKED -- it needs a running site.
 */
const SNAPSMACK_UPDATER_CANONICAL_PUBKEY =
    'c72e35ffd5a6bcf7225f749b2a4320f21bde6f4c253023290710792d7bd5c33e';

/**
 * The Ed25519 public key to verify releases with. Never the placeholder.
 *
 * A REAL KEY ON DISK WINS, so key rotation keeps working: the rotation path
 * writes a new real key into release-pubkey.php and this returns it. Only a
 * missing or placeholder key falls back to the compiled-in canonical one.
 */
function updater_release_pubkey(): string {
    $placeholder = str_repeat('0', 64);
    if (defined('SNAPSMACK_RELEASE_PUBKEY') && SNAPSMACK_RELEASE_PUBKEY !== $placeholder) {
        return (string)SNAPSMACK_RELEASE_PUBKEY;
    }
    return SNAPSMACK_UPDATER_CANONICAL_PUBKEY;
}

if (file_exists($_rpk_file)) {
    require_once $_rpk_file;
}
if (!defined('SNAPSMACK_RELEASE_PUBKEY')
    || SNAPSMACK_RELEASE_PUBKEY === str_repeat('0', 64)) {
    // ONE SOURCE FOR THE KEY. This used to be a second hardcoded copy of the
    // same 64 characters; two copies of a key is how one gets rotated and the
    // other does not.
    $_rpk_canonical = SNAPSMACK_UPDATER_CANONICAL_PUBKEY;
    $_rpk_written = @file_put_contents($_rpk_file,
          "<?php\n"
        // SECAUDIT 050-B: a self-healed copy keeps the direct-access guard too.
        . "if (PHP_SAPI !== 'cli' && !empty(\$_SERVER['SCRIPT_FILENAME'])\n"
        . "    && @realpath(\$_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {\n"
        . "    http_response_code(404);\n"
        . "    exit;\n"
        . "}\n"
        . "// Release verification public key — PUBLIC, safe to commit/ship.\n"
        . "// SNAPSMACK_EOF_HEADER — last non-empty line must be the EOF marker.\n"
        . "define('SNAPSMACK_RELEASE_PUBKEY', '{$_rpk_canonical}');\n"
        . "// ===== SNAPSMACK EOF =====\n"
    );
    if (function_exists('opcache_invalidate')) { @opcache_invalidate($_rpk_file, true); }

    // CONFIRM the write actually landed — re-read the file and check the key is
    // present. Never fail silently: a botched write leaves the blog on the
    // placeholder with signature verification OFF, so log loudly AND record an
    // admin-visible flag.
    $_rpk_ok = ($_rpk_written !== false)
            && strpos((string)@file_get_contents($_rpk_file), $_rpk_canonical) !== false;
    if ($_rpk_ok) {
        error_log('SnapSmack Updater: release public key planted in core/release-pubkey.php (self-heal OK).');
    } else {
        error_log('SnapSmack Updater: FAILED to write ' . $_rpk_file
                . ' — check filesystem permissions. Blog stays on the PLACEHOLDER key: '
                . 'signature verification OFF and VAX will refuse payloads.');
    }
    // Surface it to the operator too (best-effort; only if a DB handle is up).
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        try {
            $GLOBALS['pdo']->prepare(
                "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('release_pubkey_heal', ?)
                 ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
            )->execute([($_rpk_ok ? 'ok ' : 'FAILED ') . date('c')]);
        } catch (\PDOException $e) { /* settings table not ready — server log already has it */ }
    }

    if (!defined('SNAPSMACK_RELEASE_PUBKEY')) {
        define('SNAPSMACK_RELEASE_PUBKEY', $_rpk_canonical);
    }
    unset($_rpk_canonical, $_rpk_written, $_rpk_ok);
}
unset($_rpk_file);

// ─── .HTACCESS SELF-HEAL (0.7.380): reconcile the SnapSmack rules block ───────
// A rule change (e.g. a new FEDIVERSE route) ships in core/htaccess-template,
// but .htaccess is a protected file, so it used to need a manual HTACCESS REPAIR
// on every blog. Reconcile it here the moment the new files land — drift-gated
// (a no-op once current) and preserving any host-added rules above the block.
// Runs on updater.php load, exactly like the pubkey self-heal above; the
// function is defined lower in this file (top-level defs are hoisted).
try { updater_reconcile_htaccess(); }
catch (\Throwable $e) { error_log('SnapSmack Updater: .htaccess self-heal skipped — ' . $e->getMessage()); }

// ─── .USER.INI SELF-HEAL: PHP upload limits on php-fpm / tunnel hosts ─────────
// .htaccess `php_value upload_max_filesize` is silently IGNORED on php-fpm/CGI
// (the common setup behind a Cloudflare Tunnel / reverse proxy), so a 4K photo
// (~4MB) can exceed the host's default ~2–8M limit and the upload is rejected
// even though htaccess-template asks for 64M. A .user.ini IS honored by php-fpm/
// CGI, so write one at the doc root here — additive, drift-gated, never fatal.
try { updater_reconcile_user_ini(); }
catch (\Throwable $e) { error_log('SnapSmack Updater: .user.ini self-heal skipped — ' . $e->getMessage()); }

// ─── FEDIVERSE INBOX-BAN SELF-HEAL (0.7.668D) ────────────────────────────────
// The pre-666D inbox limiter IP-banned the shared fleet IP (auto:fediverse_inbox,
// 24h); on shared hosting that blacked out the whole fleet's federation to a box.
// 666D stopped creating those bans and a per-cron healer clears stale ones — but
// a QUIET receiver spoke (no traffic, no delivery work) never runs that cron, so
// its ban lingered until the 24h expiry. The UPDATER runs on every spoke at
// upgrade, so clear it here too — the one place guaranteed to execute even on a
// dormant box. Roster-scoped (see sv_heal_stale_inbox_bans_once); best-effort.
if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
    try {
        if (!function_exists('sv_heal_stale_inbox_bans_once')) {
            $_fedi_lib = dirname(__DIR__) . '/core/fediverse.php';
            if (is_file($_fedi_lib)) require_once $_fedi_lib;
        }
        if (function_exists('sv_heal_stale_inbox_bans_once')) {
            $_hb_settings = (isset($GLOBALS['settings']) && is_array($GLOBALS['settings'])) ? $GLOBALS['settings'] : [];
            if (!$_hb_settings) {
                try { $_hb_settings = $GLOBALS['pdo']->query(
                    "SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR); }
                catch (\Throwable $e) { $_hb_settings = []; }
            }
            sv_heal_stale_inbox_bans_once($GLOBALS['pdo'], $_hb_settings);
        }
    } catch (\Throwable $e) { error_log('SnapSmack Updater: inbox-ban self-heal skipped — ' . $e->getMessage()); }
}

// ─── SECURITY SELF-HEAL (0.7.324): retire web-host cloud push ────────────────
// SnapSmack no longer pushes backups to Google Drive / OneDrive from the web
// host. A broad `drive.file` OAuth scope plus a server-stored refresh token on a
// shared box is an unacceptable attack surface — a compromised server could
// read, overwrite, or delete the user's Drive. Cloud upload is desktop-tool-only
// now (the user's creds stay on their own machine). This self-heal deletes the
// retired files from existing installs and purges any stored OAuth creds/tokens,
// so updating a previously-linked blog leaves nothing on the server to abuse.
foreach ([dirname(__DIR__) . '/smack-cloud.php', __DIR__ . '/cloud-engine.php'] as $_dead_cloud) {
    if (is_file($_dead_cloud)) { @unlink($_dead_cloud); }
}
unset($_dead_cloud);
if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
    try {
        $GLOBALS['pdo']->exec(
            "DELETE FROM snap_settings WHERE setting_key IN (
                'google_client_id','google_client_secret','google_refresh_token',
                'onedrive_client_id','onedrive_client_secret','onedrive_refresh_token',
                'cloud_last_push','cloud_last_status'
             )"
        );
    } catch (\Throwable $e) { /* settings table not ready / already clean */ }
}

// Signing is enforced when a real (non-placeholder) pubkey is available.
//
// SECAUDIT 047: this used to read SNAPSMACK_RELEASE_PUBKEY directly, so an
// install holding the placeholder on disk reported "not enforced" even though
// the canonical key was compiled in a hundred lines above. It now asks
// updater_release_pubkey(), which never returns a placeholder, so this is
// always true and the two skip branches in updater_verify_signature() are
// unreachable. An install may still OVERRIDE it by defining it earlier --
// that is left deliberately, because a developer working offline needs it and
// taking it away is a product decision, not a security repair.
if (!defined('SNAPSMACK_SIGNING_ENFORCED')) {
    define('SNAPSMACK_SIGNING_ENFORCED', updater_release_pubkey() !== str_repeat('0', 64));
}

// Hardcoded root public key — used ONLY to verify key-rotation announcements.
// The matching private key lives offline in Bitwarden and never touches a server.
// This key should never change. Even when the release signing key is rotated,
// this root key is what makes rotation announcements trustworthy.
if (!defined('SNAPSMACK_ROOT_PUBKEY')) {
    define('SNAPSMACK_ROOT_PUBKEY', '3287b9b29257da6a307fc85b949c9dc52bc99c08a66db21e6fcbaab0fb324652');
}
if (!defined('UPDATER_KEY_ROTATION_URL')) {
    define('UPDATER_KEY_ROTATION_URL',     'https://snapsmack.ca/releases/key-rotation.json');
    define('UPDATER_KEY_ROTATION_SIG_URL', 'https://snapsmack.ca/releases/key-rotation.sig');
}

// ─── CONSTANTS ──────────────────────────────────────────────────────────────

define('UPDATER_API_URL',     'https://snapsmack.ca/releases/latest.json');
define('UPDATER_API_URL_DEV', 'https://snapsmack.ca/releases/latest-dev.json');
define('UPDATER_API_URL_FEDISTRUCTURE', 'https://snapsmack.ca/releases/latest-fedistructure.json');
define('UPDATER_API_URL_FEDISTRUCTURE_DEV', 'https://snapsmack.ca/releases/latest-fedistructure-dev.json');
define('UPDATER_BACKUP_DIR', dirname(__DIR__) . '/backups');
define('UPDATER_MIGRATIONS_DIR', dirname(__DIR__) . '/migrations');
// SS-1284: ONE temp directory per INSTALL, never one shared by every vhost.
// Until 0.7.992D this was a bare sys_get_temp_dir() . '/snapsmack_update', so
// all 27 spokes in CT102 downloaded to, extracted from and cleaned up the SAME
// /tmp/snapsmack_update/snapsmack-update.zip. During the fleet update of
// 2026-11-11 one site's updater_cleanup() deleted the package another site was
// still using: strathmore.pics logged
//   hash_file(/tmp/snapsmack_update/snapsmack-update.zip): No such file
// at 03:57:05, its post-update SMACKBACK re-baseline was skipped by the
// file_exists($zip_path) guard at finalize, and the next cron verify flagged the
// six files the update had rewritten -> false BREACH -> LOCKOUT on a live site.
//
// The suffix is derived from the install root, so it is STABLE across the whole
// staged update (download, verify, extract chunks, migrate are separate requests
// sharing $_SESSION state) and DISTINCT between vhosts. A per-REQUEST directory
// would break the staged flow outright — do not "improve" this into one.
define('UPDATER_TEMP_DIR', sys_get_temp_dir() . '/snapsmack_update_' . substr(hash('sha256', dirname(__DIR__)), 0, 16));
define('UPDATER_PROTECTED_PATHS_FILE', dirname(__DIR__) . '/protected_paths.json');

// ─── KNOWN MIGRATIONS ───────────────────────────────────────────────────────

/**
 * Canonical list of every migration filename ever shipped in an official release.
 *
 * Any .sql file in /migrations/ that is NOT in this list is a "ghost" — a
 * leftover from a previous install, a manually placed file, or a file that was
 * deleted from the repo but not from the server.  updater_find_migrations()
 * skips ghost files automatically so they can never cause an update failure.
 *
 * Add each new migration filename here when you create it.
 */
const UPDATER_KNOWN_MIGRATIONS = [
    'migrate-fedboard-sso.sql',
    'migrate-reactions-to-likes.sql',
    // REMOVED 2026-11-11: migrate-076.sql, migrate-077.sql, migrate-078.sql and
    // migrate-comment-identity.sql were deleted from the repo in eca7e4e9
    // (v0.7.8e, 2026-04-07) but left in this list for seven months. The screen
    // builds its PENDING list from THIS CONSTANT while the runner can only run
    // files that exist on disk, so all four were listed as pending on every site
    // in the fleet and nothing could ever clear them — not an update, not RUN
    // SCHEMA SYNC, only MARK ALL MIGRATIONS APPLIED. A permanent floor of four
    // phantom rows, and four reasons to reach for the one button that records
    // migrations without running them.
    // Their schema is in database/schema/snapsmack_canonical.sql, verified before
    // removal: snap_posts (076), snap_images.img_source_file (077),
    // snap_pages.image_size (078). migrate-comment-identity.sql was already a
    // no-op (`SELECT 1;`). The canonical diff runs before migrations on every
    // update, so nothing is lost by dropping them.
    'migrate-multisite-tables.sql',
    'migrate-pages-image-cols.sql',
    'migrate-users-recovery-columns.sql',
    'migrate-users-ui-mode.sql',
    'migrate-users-display-name.sql',
    'migrate-collections-name-to-title.sql',
    'migrate-chaplin-presets.sql',
    'migrate-smackback.sql',
    'migrate-spoke-maintenance-mode.sql',
    'migrate-smackback-multisite.sql',
    'migrate-network-alert.sql',
    'migrate-totp-devices.sql',
    'migrate-multisite-api-key-default.sql',
    'migrate-gyss-modified-at.sql',
    'migrate-collection-items-polymorphic.sql',
    'migrate-comment-url.sql',
    'migrate-trigrams.sql',
    'migrate-posts-sort-order.sql',
    'migrate-network-alert-push.sql',
    'migrate-network-alert-receipts.sql',
    'migrate-phone-home-spoke-rows.sql',
    'migrate-ohsnap-keys-type.sql',
    'migrate-create-missing-tables.sql',
    'migrate-trigram-type.sql',
    'migrate-posts-title-text.sql',
    'migrate-drop-pimpotron.sql',
    'migrate-ap-timeline-membership.sql',
    'migrate-fedistructure-site-mode.sql',
    'migrate-fediverse-rename.sql',
    'migrate-curator-directory.sql',
    'migrate-curator-secondary-actor.sql',
    'migrate-curator-outbox-recovery.sql',
    'migrate-relay-ingest-jobs.sql',
    'migrate-game-scores-ledger.sql',
    'migrate-posts-featured-visibility.sql',
    'migrate-community-token-hash.sql',
];

/**
 * SS-2116 (PM room 20435, Muse 20441): every migration above is RETIRED.
 *
 * These 38 files are never run again, by any path, whatever is on disk and
 * whatever snap_migrations holds. Measured on 24 Dec 2026: a site with the
 * files on disk and nothing recorded ran 33 of them on its next update, deleted
 * every community session and token, overwrote snap_images.modified_at on every
 * photograph, then failed on migrate-trigram-type.sql, so every later update
 * failed too (room 20382). Packaged sites never had the files (neither the
 * release zip nor the install package ships migrations/), which is why they all
 * showed these 38 as PENDING for good.
 *
 * What they did to the schema is in database/schema/snapsmack_canonical.sql and
 * reaches a site through the canonical diff and schema-sync on every update
 * (two fixtures compared, room 20436). Two things are NOT carried that way:
 * idx_hub_uid on sc_phone_home (a Smack Central table, not in canonical; a
 * missing index only costs speed), and the data steps and default-settings rows,
 * which the PM retired with them; their source data stays where it is.
 *
 * Retired names stay in UPDATER_KNOWN_MIGRATIONS so they are never mistaken for
 * ghost files. They are never PENDING, never a GHOST, never unlinked and never
 * marked by MARK ALL MIGRATIONS APPLIED, and the Schema Recovery panel says
 * nothing about them. install.php still records any it finds on disk (it runs
 * before this file is loaded); a recorded retired name is never listed and never
 * runs, so that is harmless. A NEW migration added to
 * UPDATER_KNOWN_MIGRATIONS and not to this list runs exactly as before.
 * Never add a name here to hide a migration that still needs to run.
 */
const UPDATER_RETIRED_MIGRATIONS = [
    'migrate-fedboard-sso.sql',
    'migrate-reactions-to-likes.sql',
    'migrate-multisite-tables.sql',
    'migrate-pages-image-cols.sql',
    'migrate-users-recovery-columns.sql',
    'migrate-users-ui-mode.sql',
    'migrate-users-display-name.sql',
    'migrate-collections-name-to-title.sql',
    'migrate-chaplin-presets.sql',
    'migrate-smackback.sql',
    'migrate-spoke-maintenance-mode.sql',
    'migrate-smackback-multisite.sql',
    'migrate-network-alert.sql',
    'migrate-totp-devices.sql',
    'migrate-multisite-api-key-default.sql',
    'migrate-gyss-modified-at.sql',
    'migrate-collection-items-polymorphic.sql',
    'migrate-comment-url.sql',
    'migrate-trigrams.sql',
    'migrate-posts-sort-order.sql',
    'migrate-network-alert-push.sql',
    'migrate-network-alert-receipts.sql',
    'migrate-phone-home-spoke-rows.sql',
    'migrate-ohsnap-keys-type.sql',
    'migrate-create-missing-tables.sql',
    'migrate-trigram-type.sql',
    'migrate-posts-title-text.sql',
    'migrate-drop-pimpotron.sql',
    'migrate-ap-timeline-membership.sql',
    'migrate-fedistructure-site-mode.sql',
    'migrate-fediverse-rename.sql',
    'migrate-curator-directory.sql',
    'migrate-curator-secondary-actor.sql',
    'migrate-curator-outbox-recovery.sql',
    'migrate-relay-ingest-jobs.sql',
    'migrate-game-scores-ledger.sql',
    'migrate-posts-featured-visibility.sql',
    'migrate-community-token-hash.sql',
];

/** SS-2116: true for a migration that must never run or be listed. */
function updater_migration_is_retired(string $name): bool
{
    return in_array($name, UPDATER_RETIRED_MIGRATIONS, true);
}

/**
 * The migration files an update should run, from what is on disk and what is
 * recorded. Known, not yet applied, not retired; unknown files are ghosts and
 * are skipped. Kept free of the database and the filesystem so it can be tested.
 *
 * @param string[] $disk_names basenames of migrations/migrate*.sql
 * @param array<string,mixed> $applied_map recorded names as keys
 * @return string[] basenames, sorted
 */
function updater_select_runnable_migrations(array $disk_names, array $applied_map, array $known, array $retired): array
{
    $known_map   = array_flip($known);
    $retired_map = array_flip($retired);
    $run = [];
    foreach ($disk_names as $name) {
        if (isset($retired_map[$name])) continue;
        if (!isset($known_map[$name])) continue;
        if (isset($applied_map[$name])) continue;
        $run[] = $name;
    }
    sort($run, SORT_STRING);
    return $run;
}

// ─── DEPRECATED FILES ───────────────────────────────────────────────────────

/**
 * Files removed/renamed in the SnapSmack distribution, keyed by filename
 * (relative to install root) with the version string in which they were removed.
 *
 * AUTO-CLEANUP whitelist. updater_remove_known_orphans() deletes the files on
 * this list that are still present after an update — the updater picking up
 * after itself. Deliberately scoped: it acts ONLY on this hardcoded, in-core
 * list (never a tree scan, never user or per-install files) and runs only after
 * the release ZIP is Ed25519-verified, so a removal here carries the same trust
 * as any other signed core code — anyone who could poison this list already has
 * code execution, which bounds the "deletion primitive" concern from secaudit
 * 029 (that is why report-only was relaxed to scoped auto-removal).
 * updater_detect_orphan_files() remains as a report-only, no-unlink view.
 *
 * Add an entry whenever a file is removed/renamed in the repo. Never delete
 * entries — older installs still need them flagged.
 */
const UPDATER_DEPRECATED_FILES = [
    // SECAUDIT 028: an obsolete Smack Central configuration copy was shipped
    // at the install webroot on a small number of spokes. The live hub config
    // is /smack-central/sc-config.php; this exact relative path deliberately
    // removes only the stale root copy.
    'sc-config.php'  => '0.7.992D',
    'smack-post.php' => '0.7.20',  // renamed to smack-post-solo.php
    'login.php'      => '0.7.155', // replaced by snap-in slug model; predictable URL attack surface
    'core/auth.php'  => '0.7.155', // renamed to core/auth-smack.php to avoid cPanel filename collision
    // 0.7.275: backfilled — these renames pre-dated disciplined list upkeep and
    // their orphans were false-tripping SMACKBACK strict detection fleet-wide.
    'core/navigation_bar.php' => '0.7.19',  // hygiene sweep → core/navigation-bar.php
    'core/layout_logic.php'   => '0.7.19',  // hygiene sweep → core/layout-logic.php
    'core/flkrdckr-api.php'   => '0.7.184', // renamed → core/flkrfckr-api.php (FLKR DCKR → FLKR FCKR)
    'core/release-2fa-override' => '0.7.448', // arbitrary-content 2FA bypass retired by signed Break-Glass Card
    // 0.7.507: unreachable admin PHP removed. Neither was linked from the sidebar,
    // help, or any page — but both shipped in the zip and stayed directly
    // requestable by URL, so repo deletion alone would have left them live on
    // every existing install. That is what this list is for.
    'smack-cleanup.php'         => '0.7.507', // superseded by smack-maintenance.php REGEN THUMBS. The old
                                              // page ran its whole job on GET with no token and no
                                              // confirmation: step 2 walked img_uploads/ and unlinked every
                                              // jpg/png/webp missing from snap_images. An <img src> pointed
                                              // at it was enough to purge a logged-in admin's library.
    'smack-admin-reference.php' => '0.7.507', // stale duplicate of the old dashboard, superseded by
                                              // smack-admin.php. Carried its own live cron-registration
                                              // POST handlers against a long-diverged UI.
    // 0.7.585: "smackverse" removed platform-wide (disrespectful co-opting of the
    // fediverse). Federation code renamed smackverse* → fediverse*; these old names
    // must be deleted from installs or SMACKBACK strict flags them as orphans.
    'smack-smackverse.php'                   => '0.7.585D', // → smack-fediverse-portal.php
    'smackverse.php'                         => '0.7.585D', // → fediverse.php (AP router)
    'core/smackverse.php'                    => '0.7.585D', // → core/fediverse.php
    'core/smackverse-admin-shared.php'       => '0.7.585D', // → core/fediverse-admin-shared.php
    'core/smackverse-kick.php'               => '0.7.585D', // → core/fediverse-kick.php
    'core/smackverse-webcron.php'            => '0.7.585D', // → core/fediverse-webcron.php
    'cron-smackverse.php'                    => '0.7.585D', // → cron-fediverse.php
    'assets/js/ss-engine-smackverse-admin.js' => '0.7.585D', // → ss-engine-fediverse-admin.js
    // SS-2163: page components renamed by what they draw, contents unchanged.
    'core/50-shades-page-component.php'      => '0.7.1056D', // → core/archive-attribute-page-component.php
    'core/chaplin-page-component.php'        => '0.7.1056D', // → core/intertitle-page-component.php
    'core/galleria-page-component.php'       => '0.7.1056D', // → core/framed-gallery-page-component.php
    'core/impact-printer-page-component.php' => '0.7.1056D', // → core/ascii-frame-page-component.php
    'core/onyx-page-component.php'           => '0.7.1056D', // → core/dual-pane-page-component.php
    'core/rational-geo-page-component.php'   => '0.7.1056D', // → core/hero-static-page-component.php
];

/**
 * Directories that must NOT persist on an install, keyed by path (relative to the
 * install root) with the version in which the updater began removing them.
 *
 * Same trust model and scoping as UPDATER_DEPRECATED_FILES: a hardcoded, in-core
 * curated list, acted on ONLY after the release ZIP is Ed25519-verified, NEVER a
 * tree scan and NEVER a user/content directory. Each named directory is removed
 * WHOLE (recursively). Use only for dev-only scratch that is unambiguously not
 * user content — e.g. /wip, the work-in-progress skin scratch that should never
 * ship to or linger on a production spoke.
 */
const UPDATER_DEPRECATED_DIRS = [
    'wip' => '0.7.426',  // dev work-in-progress scratch; never belongs on an install
    'projects/smackverse-relay' => '0.7.585D',  // renamed → projects/photoblogs-relay (de-smackverse)
    // SECAUDIT 055: the packager shipped these fleet-wide (tests/ actively,
    // smack-central/ as pre-exclusion leftovers) and nothing ever cleaned them
    // off. Regression tests, the release packager, and core test scripts have
    // no business on a live install. SMACKBACK never trusts these paths
    // (smackback_dev_dir_prefixes), so removal cannot read as a MISSING breach.
    // The SC host itself is safe: sc-config.php is gitignored, never ships, and
    // updates never run against the packaging tree.
    'tests'         => '0.7.641D',
    'core/tests'    => '0.7.641D',
    'smack-central' => '0.7.641D',
];

// ─── VERSION CHECK ──────────────────────────────────────────────────────────

/**
 * Fetch the latest release metadata from the update server.
 * Returns an associative array on success, or ['error' => 'message'] on failure.
 *
 * Expected JSON structure from server:
 * {
 *   "version": "0.8",
 *   "version_full": "Alpha 0.8",
 *   "released": "2026-03-15",
 *   "download_url": "https://...",
 *   "checksum_sha256": "abc123...",
 *   "signature": "hex-ed25519-sig",
 *   "changelog": ["Added updater system", "Fixed XSS in skin gallery"],
 *   "file_changes": {"added": [...], "modified": [...], "removed": [...]},
 *   "schema_changes": true,
 *   "requires_php": "8.3",
 *   "requires_mysql": "5.7",
 *   "download_size": 2450000
 * }
 */
/**
 * Return true if the feed version belongs to the development track.
 */
function updater_is_dev_version(string $v): bool {
    return updater_track_for_version($v) === 'dev';
}

/**
 * Read the update track ('stable'|'dev') from snap_settings.
 * Returns 'stable' if the setting is missing or DB is unavailable.
 */
/**
 * Which line does a package of this version belong to?
 *
 * SS-1076. A fresh install recorded NO track at all, so updater_get_track()
 * fell through to 'stable' -- not a decision anybody made, just an absent row.
 * A site installed from a dev package then sat on the stable line and was
 * never offered anything, because the updater only offers a NEWER remote
 * version and stable is older. Stranded, silently, from install day.
 *
 * The installer does not need to ask. It already reads the package version,
 * and a dev package's version contains a D marker. Asking would turn a known fact into a
 * guess, and the question cannot be answered by somebody who has just unzipped
 * a file they were handed.
 *
 * CASE IS SIGNIFICANT. An uppercase D marks a dev build. A lowercase d does
 * not: 0.7.9d and 0.7.9e are early stable tags that exist on origin to this
 * day, and reading them as dev builds would subscribe an old site to the wrong
 * line.
 *
 * Anything unrecognised answers 'stable', because that is what every existing
 * install already is and a wrong guess there changes nothing.
 */
function updater_track_for_version(string $version): string {
    $v = preg_replace('/^[vV](?=\d)/', '', trim($version));
    return snap_dev_release_parts($v) !== null ? 'dev' : 'stable';
}

function updater_get_track(PDO $pdo): string {
    try {
        $val = $pdo->query(
            "SELECT setting_val FROM snap_settings WHERE setting_key = 'update_track' LIMIT 1"
        )->fetchColumn();
        return ($val === 'dev') ? 'dev' : 'stable';
    } catch (Exception $e) {
        return 'stable';
    }
}

/**
 * Fire a non-blocking ping to snapsmack.ca so the dashboard can count unique installs.
 * Privacy-respecting: UID is a one-way hash of the site URL — fleet size is visible
 * to the operator, but the UID cannot be reversed to identify the site owner.
 * Hubs include their active spoke count so the dashboard reflects the full fleet.
 * Fails silently — never blocks or errors the update check.
 */
function _updater_ping_home(PDO $pdo, string $version, string $track): void {
    try {
        // --- UID: stable hash of site URL ---
        // SHA-256 of the normalised site URL, truncated to 32 hex chars.
        // One-way: tells us "this same site checked in again" without revealing whose site it is.
        // Falls back to a stored random UID if site_url is not yet configured.
        $site_url = (string)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'site_url' LIMIT 1")->fetchColumn() ?? '');
        if ($site_url !== '') {
            $uid = substr(hash('sha256', strtolower(rtrim($site_url, '/'))), 0, 32);
        } else {
            $uid = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'install_uid' LIMIT 1")->fetchColumn();
            if (!$uid) {
                $uid = bin2hex(random_bytes(16));
            }
        }
        // Persist so other code can read it if needed
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('install_uid', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([$uid]);

        // --- ROLE + SPOKE COUNT ---
        // Spokes are already counted by their hub via spoke_count.
        // If this install is a spoke, skip the ping entirely to avoid double-counting.
        $spoke_count = 0;
        $role = null;
        try {
            $role = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'multisite_role' LIMIT 1")->fetchColumn() ?: null;
            if ($role === 'hub') {
                $spoke_count = (int)$pdo->query("SELECT COUNT(*) FROM snap_multisite_nodes WHERE status = 'active' AND role = 'spoke'")->fetchColumn();
            }
        } catch (PDOException $e) {}

        if ($role === 'spoke') {
            // Send a slim spoke ping so SC can show per-spoke track/version in the accordion
            // without counting this install separately (hub's spoke_count already covers it).
            $hub_url = '';
            try {
                $hub_url = (string)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'multisite_hub_url' LIMIT 1")->fetchColumn() ?? '');
            } catch (PDOException $e) {}
            $hub_uid = ($hub_url !== '') ? substr(hash('sha256', strtolower(rtrim($hub_url, '/'))), 0, 32) : '';

            $spoke_params = ['uid' => $uid, 'v' => $version, 't' => $track, 's' => 0, 'role' => 'spoke', 'hub_uid' => $hub_uid];
            $spoke_url = 'https://snapsmack.ca/releases/ping.php?' . http_build_query($spoke_params);

            if (function_exists('curl_init')) {
                $ch = curl_init($spoke_url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 12,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_USERAGENT      => 'SnapSmack-Ping/' . $version,
                    CURLOPT_NOSIGNAL       => 1,
                ]);
                curl_exec($ch);
            }
            return;
        }

        // Ping payload: install identity only. No stats, no site name, no traffic data.
        $ping_params = ['uid' => $uid, 'v' => $version, 't' => $track, 's' => $spoke_count, 'role' => 'hub'];

        $ping_url = 'https://snapsmack.ca/releases/ping.php?' . http_build_query($ping_params);

        if (function_exists('curl_init')) {
            $ch = curl_init($ping_url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 12,     // 12s — Proxmox/NAT servers have slow outbound HTTPS
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'SnapSmack-Ping/' . $version,
                CURLOPT_NOSIGNAL       => 1,
            ]);
            curl_exec($ch);
        }
    } catch (Throwable $e) {
        // Never surface ping errors — update check must not fail because of this
    }
}

function updater_fetch_release_info(bool $fast = false): array {
    global $pdo;

    // Determine track from settings. Default stable — safe if PDO unavailable.
    $track = 'stable';
    if ($pdo instanceof PDO) {
        $track = updater_get_track($pdo);
    }

    $is_fedistructure = defined('SNAPSMACK_DISTRIBUTION')
                     && SNAPSMACK_DISTRIBUTION === 'fedistructure';
    $url = $is_fedistructure
        ? (($track === 'dev') ? UPDATER_API_URL_FEDISTRUCTURE_DEV : UPDATER_API_URL_FEDISTRUCTURE)
        : (($track === 'dev') ? UPDATER_API_URL_DEV : UPDATER_API_URL);

    // Phone-home ping — non-blocking, fails silently. Only fires on non-fast
    // (background) checks so the AJAX spinner loop doesn't double-ping.
    if (!$fast && $pdo instanceof PDO) {
        _updater_ping_home($pdo, SNAPSMACK_VERSION_SHORT, $track);
    }

    // $fast = true: called from JS-driven AJAX loop — single short attempt so the
    // PHP process doesn't block for 40+ seconds while the browser shows a spinner.
    // JS drives retries; PHP just needs to fail fast so the next retry can fire.
    // 12s fast timeout: JS AbortController allows 15s, so this fits comfortably.
    // Servers with slow outbound HTTPS (e.g. behind NAT/Proxmox) need the headroom.
    $json = $fast ? _updater_http_get($url, 12, 1) : _updater_http_get($url, 30, 3);
    if ($json === false) {
        return ['error' => 'Could not reach the update server. Check your internet connection.'];
    }

    return updater_validate_release_response($json, $track, $is_fedistructure);
}

function updater_validate_release_response(string $json, string $track, bool $is_fedistructure): array {
    $data = json_decode($json, true);
    if (!is_array($data) || !is_string($data['version'] ?? null) || trim($data['version']) === '') {
        return ['error' => 'Invalid response from update server.'];
    }
    $is_dev_version = updater_is_dev_version($data['version']);
    if (!$is_dev_version && !preg_match('/^[vV]?\d+\.\d+\.\d+[a-z]?$/D', trim($data['version']))) {
        return ['error' => 'Update server returned an invalid release version. Refusing.'];
    }
    $remote_distribution = (string)($data['distribution'] ?? 'blog');
    $expected_distribution = $is_fedistructure ? 'fedistructure' : 'blog';
    if ($remote_distribution !== $expected_distribution) {
        return ['error' => 'Update package distribution mismatch. Refusing.'];
    }

    // Stable-tracked sites must never receive a development version,
    // even if the server accidentally returns one.
    if ($track === 'stable' && $is_dev_version) {
        return ['error' => 'Update server returned a dev build on stable track. Refusing.'];
    }

    return $data;
}

/**
 * Compare the installed version against the latest available version.
 * Returns: 'up_to_date', 'update_available', or 'error'.
 */
function updater_check_status(string $installed_version, array $release_info, string $installed_checksum = ''): string {
    if (isset($release_info['error'])) {
        return 'error';
    }
    // Epoch-aware for the core too: a re-baselined core release would
    // otherwise read as older than what is installed.
    $remote_cmp = snap_release_version_with_epoch($release_info);
    if (snap_compare_release_versions($remote_cmp, $installed_version, '>')) {
        return 'update_available';
    }
    // Same version number — check whether the package was rebuilt (checksum changed).
    // This lets force-pushed tags propagate to spokes without inflating the version.
    // Only applies when versions are exactly equal — never trigger on a remote version
    // that is older than what is installed (avoids false "update available" on stale servers).
    $versions_equal = !snap_compare_release_versions($remote_cmp, $installed_version, '<')
                   && !snap_compare_release_versions($remote_cmp, $installed_version, '>');
    if ($versions_equal
        && $installed_checksum !== ''
        && !empty($release_info['checksum_sha256'])
        && !hash_equals(strtolower($installed_checksum), strtolower($release_info['checksum_sha256']))) {
        return 'update_available';
    }
    return 'up_to_date';
}


// ─── DOWNLOAD & VERIFY ─────────────────────────────────────────────────────

/**
 * Download the release package to a temp directory.
 * Returns the local file path on success, or false on failure.
 */
function updater_download(string $url, string &$error = ''): string|false {
    // Ensure temp directory exists
    if (!is_dir(UPDATER_TEMP_DIR)) {
        mkdir(UPDATER_TEMP_DIR, 0700, true);
    }

    $dest = UPDATER_TEMP_DIR . '/snapsmack-update.zip';

    // Try cURL first
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $fp = fopen($dest, 'wb');
        if (!$fp) {
            $error = 'Cannot write to temp directory.';
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'SnapSmack-Updater/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0.0'),
        ]);
        $ok = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        fclose($fp);

        if (!$ok || $http_code !== 200) {
            @unlink($dest);
            $error = "Download failed (HTTP {$http_code}). {$curl_err}";
            return false;
        }
        return $dest;
    }

    // Fallback: file_get_contents
    $ctx = stream_context_create([
        'http' => [
            'timeout'    => 120,
            'user_agent' => 'SnapSmack-Updater/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0.0'),
        ],
        'ssl' => ['verify_peer' => true],
    ]);
    $data = @file_get_contents($url, false, $ctx);
    if ($data === false) {
        $error = 'Download failed. cURL not available and file_get_contents also failed.';
        return false;
    }
    file_put_contents($dest, $data);
    return $dest;
}

/**
 * Verify the SHA-256 checksum of a downloaded file.
 */
function updater_verify_checksum(string $file_path, string $expected_sha256): bool {
    $actual = hash_file('sha256', $file_path);
    return hash_equals(strtolower($expected_sha256), strtolower($actual));
}

/**
 * Verify the Ed25519 signature of a SHA-256 checksum string.
 *
 * RETURNS TRUE ONLY WHEN A SIGNATURE WAS CHECKED AND PASSED. The old docblock
 * on this function said "false if invalid or verification is skipped" and the
 * code did the opposite -- it returned TRUE when it skipped. A docblock that
 * contradicts its function is worse than none, because it is what a reviewer
 * reads instead of the code. (SECAUDIT 047.)
 *
 * Both skip branches below are now unreachable on any install that has not
 * deliberately defined SNAPSMACK_SIGNING_ENFORCED false for itself, because
 * updater_release_pubkey() never returns a placeholder. They are KEPT rather
 * than deleted so that an install which does switch enforcement off still
 * behaves predictably and still says so in the log.
 */
function updater_verify_signature(string $checksum, string $signature_hex): bool {
    $pubkey_hex = updater_release_pubkey();

    // No libsodium: nothing can be verified, so with signing enforced this
    // REFUSES. It does not wave the package through.
    if (!function_exists('sodium_crypto_sign_verify_detached')) {
        if (SNAPSMACK_SIGNING_ENFORCED) {
            error_log('SnapSmack Updater: libsodium not available and signing is enforced — '
                . 'package REFUSED. Install the sodium extension to apply updates.');
            return false;
        }
        error_log('SnapSmack Updater: libsodium not available, signature check skipped.');
        return true;
    }

    if ($pubkey_hex === str_repeat('0', 64)) {
        if (SNAPSMACK_SIGNING_ENFORCED) {
            return false;
        }
        error_log('SnapSmack Updater: Placeholder public key detected, signature check skipped.');
        return true;
    }

    try {
        $pubkey    = sodium_hex2bin($pubkey_hex);
        $signature = sodium_hex2bin($signature_hex);
        return sodium_crypto_sign_verify_detached($signature, $checksum, $pubkey);
    } catch (\SodiumException $e) {
        error_log('SnapSmack Updater: Signature verification error — ' . $e->getMessage());
        return false;
    }
}

/**
 * Full verification pipeline: checksum + signature.
 * Returns true if both pass, false otherwise. Populates $error with details.
 */
function updater_verify_package(string $file_path, string $expected_sha256, string $signature_hex, string &$error = ''): bool {
    if (!updater_verify_checksum($file_path, $expected_sha256)) {
        $error = 'SHA-256 checksum mismatch. The download may be corrupt or tampered with.';
        return false;
    }

    if (!updater_verify_signature($expected_sha256, $signature_hex)) {
        $error = 'Ed25519 signature verification failed. This package cannot be trusted.';
        return false;
    }

    return true;
}

/**
 * What a manually uploaded core ZIP must match before it is installed. (SS-1594)
 *
 * The manual upload used to be checked only when a release record happened to
 * be cached. After any completed update the cache says "up to date" and holds
 * no checksum, so the next manual upload went in with no signature check at all.
 *
 * Now: use the cached release record if it carries a checksum AND a signature;
 * otherwise fetch the signed release record the same way "Check for updates"
 * does; if neither gives both, return an error and the upload is refused.
 *
 * $cached_core_update : $cached_result['core_update'] (may be null)
 * $fetch              : returns the release record (updater_fetch_release_info);
 *                       injected so the decision can be tested without a network
 *
 * Returns ['checksum','signature','version','version_full','codename','source'] or ['error' => message].
 */
function updater_manual_upload_expectation(?array $cached_core_update, callable $fetch): array {
    $pick = static function (?array $r, string $source): ?array {
        if (!is_array($r)) return null;
        $sum = strtolower(trim((string)($r['checksum_sha256'] ?? '')));
        $sig = trim((string)($r['signature'] ?? ''));
        if (!preg_match('/^[0-9a-f]{64}$/', $sum) || $sig === '') return null;
        return [
            'checksum'     => $sum,
            'signature'    => $sig,
            'version'      => (string)($r['version'] ?? ''),
            'version_full' => (string)($r['version_full'] ?? ''),
            'codename'     => (string)($r['codename'] ?? ''),
            'source'       => $source,
        ];
    };

    $from_cache = $pick($cached_core_update, 'cached release record');
    if ($from_cache) return $from_cache;

    $live = null;
    try {
        $live = $fetch();
    } catch (Throwable $e) {
        $live = null;
    }
    if (is_array($live) && !isset($live['error'])) {
        $from_live = $pick($live, 'release server');
        if ($from_live) return $from_live;
    }

    return ['error' => 'This package could not be checked against a signed SNAPSMACK release, '
        . 'so nothing was installed. Click Check for updates, then upload again.'];
}


// ─── PROTECTED PATHS ────────────────────────────────────────────────────────

/**
 * Load the list of protected paths from the JSON manifest.
 * Returns an array of relative paths that should never be overwritten.
 */
function updater_load_protected_paths(): array {
    $file = UPDATER_PROTECTED_PATHS_FILE;
    if (!file_exists($file)) {
        // Sensible defaults if the file is missing.
        // Skins are always protected. They update only through the signed skin
        // registry, which applies the independent strict policy after extraction.
        // NOTE: core/constants.php is intentionally NOT protected (SECAUDIT 048
        // follow-up, 2026-08-15). It holds no per-install data; protecting it
        // blocked every constants.php code change from reaching upgraded installs.
        // Per-install DB creds live in core/db.php, which stays protected.
        return [
            'core/db.php',
            'protected_paths.json',
            'img_uploads/',
            'media_assets/',
            'assets/img/',
            'skins/',
            'backups/',
            '.htaccess',
            'robots.txt',
        ];
    }

    $data = json_decode(file_get_contents($file), true);
    // Very old installations shipped this exact entry and protected the
    // manifest itself. Retire the entry in memory so the release can replace
    // its system constants while all other local protection rules still apply.
    return array_values(array_filter(
        $data['protected'] ?? [],
        static fn($path) => $path !== 'core/constants.php'
    ));
}

/**
 * Check whether a relative path is protected.
 * Handles both exact file matches and directory prefix matches (trailing /).
 */
function updater_is_protected(string $relative_path, array $protected): bool {
    if ($relative_path === 'skins' || str_starts_with($relative_path, 'skins/')) return true;
    foreach ($protected as $rule) {
        // Directory rule (e.g., "skins/")
        if (str_ends_with($rule, '/')) {
            if (str_starts_with($relative_path, $rule) || $relative_path === rtrim($rule, '/')) {
                return true;
            }
        }
        // Exact file match
        if ($relative_path === $rule) {
            return true;
        }
    }
    return false;
}


// ─── BACKUP ─────────────────────────────────────────────────────────────────

/**
 * Advance a pre-update database dump for a bounded amount of wall time.
 *
 * State is stored by the caller in the update session, allowing large sites to
 * continue across short HTTP requests instead of hitting a proxy timeout.
 * Returns the completed path, null while more work remains, or false on error.
 */
function updater_backup_step(array &$state, string &$error = '', float $budget_seconds = 8.0): string|false|null {
    global $pdo;

    @set_time_limit(30);
    $started = microtime(true);
    $backup_dir = UPDATER_BACKUP_DIR;
    if (!is_dir($backup_dir) && !mkdir($backup_dir, 0755, true) && !is_dir($backup_dir)) {
        $error = 'Could not create backup directory ' . $backup_dir;
        return false;
    }

    if (empty($state['file'])) {
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if (!$tables) { $error = 'No tables found in database.'; return false; }
        $version = defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : 'unknown';
        $safe_version = preg_replace('/[^a-zA-Z0-9._-]/', '', $version);
        $state = [
            'file' => $backup_dir . '/pre-update_' . $safe_version . '_' . date('Y-m-d_H-i-s') . '.sql',
            'tables' => array_values($tables), 'table' => 0, 'offset' => 0,
            'key_column' => null, 'last_key' => null, 'batch' => 200,
        ];
        $fh = fopen($state['file'], 'wb');
        if (!$fh) { $error = 'Could not write backup file to ' . $backup_dir; return false; }
        fwrite($fh, "-- SnapSmack pre-update DB backup\n-- Version: {$version}  Date: " . date('Y-m-d H:i:s') . "\n");
        fwrite($fh, '-- Tables: ' . implode(', ', $tables) . "\n\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        fclose($fh);
    }

    $fh = fopen((string)$state['file'], 'ab');
    if (!$fh) { $error = 'Could not continue database backup.'; return false; }
    try {
        while ((int)$state['table'] < count($state['tables'])) {
            $table = (string)$state['tables'][(int)$state['table']];
            if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) throw new RuntimeException('Unsafe table name.');
            $quoted = '`' . $table . '`';
            if ((int)$state['offset'] === 0) {
                $create = $pdo->query("SHOW CREATE TABLE {$quoted}")->fetch(PDO::FETCH_NUM);
                fwrite($fh, "DROP TABLE IF EXISTS {$quoted};\n" . $create[1] . ";\n\n");

                // Prefer keyset pagination. OFFSET makes every later page
                // rescan all earlier rows and becomes painfully slow on sites
                // with many thousands of posts. A single-column primary key
                // lets each continuation begin exactly where the last stopped.
                $primary = $pdo->query("SHOW INDEX FROM {$quoted} WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
                $state['key_column'] = count($primary) === 1 ? (string)$primary[0]['Column_name'] : null;
                $state['last_key'] = null;
            }
            $batch = (int)$state['batch'];
            $offset = (int)$state['offset'];
            $key_column = $state['key_column'] ?? null;
            if (is_string($key_column) && preg_match('/^[A-Za-z0-9_]+$/', $key_column)) {
                $key_quoted = '`' . $key_column . '`';
                $where = $state['last_key'] === null ? '' : ' WHERE ' . $key_quoted . ' > ' . $pdo->quote($state['last_key']);
                $sql = "SELECT * FROM {$quoted}{$where} ORDER BY {$key_quoted} ASC LIMIT {$batch}";
            } else {
                // Tables without a simple primary key retain the generic path.
                $sql = "SELECT * FROM {$quoted} LIMIT {$batch} OFFSET {$offset}";
            }
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            if ($rows) {
                $cols = '`' . implode('`, `', array_keys($rows[0])) . '`';
                $values = [];
                foreach ($rows as $row) {
                    $escaped = array_map(static fn($v) => $v === null ? 'NULL' : $pdo->quote($v), array_values($row));
                    $values[] = '(' . implode(', ', $escaped) . ')';
                }
                fwrite($fh, "INSERT INTO {$quoted} ({$cols}) VALUES\n" . implode(",\n", $values) . ";\n\n");
                $state['offset'] = $offset + count($rows);
                if ($key_column !== null) {
                    $last_row = $rows[count($rows) - 1];
                    $state['last_key'] = $last_row[$key_column];
                }
            }
            if (!$rows || count($rows) < $batch) {
                $state['table'] = (int)$state['table'] + 1;
                $state['offset'] = 0;
                $state['key_column'] = null;
                $state['last_key'] = null;
            }
            if (microtime(true) - $started >= $budget_seconds) { fclose($fh); return null; }
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        return (string)$state['file'];
    } catch (Throwable $e) {
        fclose($fh);
        @unlink((string)($state['file'] ?? ''));
        $error = 'Backup failed: ' . $e->getMessage();
        return false;
    }
}

/**
 * Create a pre-update database dump.
 *
 * Dumps all SnapSmack tables to a .sql file in the backups directory.
 * A DB dump is all that's needed before an update — if migrations go wrong
 * the DB can be restored from this file, and files can always be restored
 * from the previous release zip.
 *
 * Returns the backup file path on success, or false on failure.
 */
function updater_create_backup(string &$error = ''): string|false {
    global $pdo;

    @set_time_limit(120);

    $backup_dir = UPDATER_BACKUP_DIR;
    if (!is_dir($backup_dir)) {
        mkdir($backup_dir, 0755, true);
    }

    $timestamp    = date('Y-m-d_H-i-s');
    $version      = defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : 'unknown';
    $safe_version = preg_replace('/[^a-zA-Z0-9._-]/', '', $version);
    $backup_file  = "{$backup_dir}/pre-update_{$safe_version}_{$timestamp}.sql";

    $fh = fopen($backup_file, 'wb');
    if (!$fh) {
        $error = 'Could not write backup file to ' . $backup_dir;
        return false;
    }

    try {
        $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        if (empty($tables)) {
            fclose($fh);
            @unlink($backup_file);
            $error = 'No tables found in database.';
            return false;
        }

        // Header — streamed straight to disk, no giant string in memory
        fwrite($fh, "-- SnapSmack pre-update DB backup\n");
        fwrite($fh, "-- Version: {$version}  Date: " . date('Y-m-d H:i:s') . "\n");
        fwrite($fh, "-- Tables: " . implode(', ', $tables) . "\n\n");
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($tables as $table) {
            $quoted = "`{$table}`";

            // CREATE TABLE
            $create = $pdo->query("SHOW CREATE TABLE {$quoted}")->fetch(PDO::FETCH_NUM);
            fwrite($fh, "DROP TABLE IF EXISTS {$quoted};\n");
            fwrite($fh, $create[1] . ";\n\n");

            // Stream rows in batches of 200 to keep memory flat
            $offset = 0;
            $batch  = 200;
            $cols   = null;

            while (true) {
                $stmt = $pdo->query("SELECT * FROM {$quoted} LIMIT {$batch} OFFSET {$offset}");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (!$rows) break;

                if ($cols === null) {
                    $cols = '`' . implode('`, `', array_keys($rows[0])) . '`';
                }

                $values = [];
                foreach ($rows as $row) {
                    $escaped = array_map(function ($v) use ($pdo) {
                        if ($v === null) return 'NULL';
                        return $pdo->quote($v);
                    }, array_values($row));
                    $values[] = '(' . implode(', ', $escaped) . ')';
                }
                fwrite($fh, "INSERT INTO {$quoted} ({$cols}) VALUES\n");
                fwrite($fh, implode(",\n", $values) . ";\n\n");

                $offset += $batch;
                if (count($rows) < $batch) break; // last batch
                usleep(50000); // 50ms pause between batches — stay under host I/O rate limit
            }
        }

        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        return $backup_file;

    } catch (\Exception $e) {
        fclose($fh);
        @unlink($backup_file);
        $error = 'Backup failed: ' . $e->getMessage();
        return false;
    }
}


// ─── EXTRACTION ─────────────────────────────────────────────────────────────

/**
 * Replace a release file through a same-directory temporary file.
 *
 * A prior manual upload can leave an individual file owned by a different
 * account even though its containing directory remains writable by PHP. A
 * direct write then fails forever. Staging the signed replacement beside the
 * target and renaming it into place repairs that mismatch through the updater.
 */
function updater_replace_file(string $dest, string $content): bool {
    $dir = dirname($dest);
    $tmp = @tempnam($dir, '.snap-update-');
    if ($tmp === false) return false;

    $written = @file_put_contents($tmp, $content, LOCK_EX);
    if ($written === false || $written !== strlen($content)) {
        @unlink($tmp);
        return false;
    }

    @chmod($tmp, 0644);
    if (@rename($tmp, $dest)) {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($dest, true);
        }
        return true;
    }

    if (is_file($dest) && @unlink($dest) && @rename($tmp, $dest)) {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($dest, true);
        }
        return true;
    }

    @unlink($tmp);
    return false;
}

/**
 * Extract an update package to the project root, respecting protected paths.
 * Returns an array of results:
 *   ['success' => bool, 'files_updated' => int, 'files_skipped' => int, 'errors' => [...]]
 */
function updater_extract(string $zip_path): array {
    $root = dirname(__DIR__);
    $protected = updater_load_protected_paths();
    $result = ['success' => true, 'files_updated' => 0, 'files_skipped' => 0, 'errors' => []];
    $written = []; // relative paths written, in extraction order

    $zip = new ZipArchive();
    $res = $zip->open($zip_path);
    if ($res !== true) {
        $result['success'] = false;
        $result['errors'][] = "Failed to open zip archive (error code: {$res}).";
        return $result;
    }

    // Detect wrapper folder: if all entries start with the same prefix, strip it
    $wrapper = _updater_detect_wrapper($zip);

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = $zip->getNameIndex($i);
        $relative = $entry;

        // Strip wrapper folder if present
        if ($wrapper !== '') {
            if (!str_starts_with($entry, $wrapper)) continue;
            $relative = substr($entry, strlen($wrapper));
        }

        // Block path traversal attacks
        if (str_contains($relative, '..') || str_starts_with($relative, '/')) {
            $result['errors'][] = "Blocked suspicious path: {$relative}";
            continue;
        }

        // Skip empty (directory-only) entries
        if ($relative === '' || str_ends_with($relative, '/')) {
            // Create directory if it doesn't exist and isn't protected
            if ($relative !== '' && !updater_is_protected($relative, $protected)) {
                $dir = $root . '/' . rtrim($relative, '/');
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
            }
            continue;
        }

        // One-shot bootstrap files must not return on an existing installation.
        if (is_file($root . '/core/db.php')
            && in_array(strtolower($relative), ['install.php', 'setup.php', 'fedup.php'], true)) {
            $result['files_skipped']++;
            snap_diaglog('updater', 'skip_one_shot', ['path' => $relative]);
            continue;
        }

        // Skip protected paths
        if (updater_is_protected($relative, $protected)) {
            $result['files_skipped']++;
            continue;
        }

        // Ensure parent directory exists
        $dest = $root . '/' . $relative;
        $dest_dir = dirname($dest);
        if (!is_dir($dest_dir)) {
            mkdir($dest_dir, 0755, true);
        }

        // Extract file
        $content = $zip->getFromIndex($i);
        if ($content === false) {
            $result['errors'][] = "Failed to read: {$relative}";
            continue;
        }

        if (!updater_replace_file($dest, $content)) {
            $result['errors'][] = "Failed to write: {$relative}";
            $result['success'] = false;
            continue;
        }

        $result['files_updated']++;
        $written[] = $relative;
    }

    $zip->close();
    if ($result['success'] && !$result['errors']) {
        require_once __DIR__ . '/installer-cleanup.php';
        $result['errors'] = snapsmack_cleanup_installers($root, $GLOBALS['pdo'] ?? null);
        $result['success'] = !$result['errors'];
    }
    snap_diaglog('updater', 'extract_full', [
        'files_updated' => $result['files_updated'],
        'files_skipped' => $result['files_skipped'],
        'errors'        => $result['errors'],
        'written'       => $written,
        'maint_lock'    => snap_maint_lock_state(),
    ]);
    return $result;
}

/**
 * Extract a time-limited chunk of the update zip archive.
 *
 * Shared-host safe: runs for at most $time_limit_sec seconds per call, then
 * returns control so the caller can continue in a subsequent HTTP request.
 * Call repeatedly with the returned next_offset until done === true.
 *
 * @param string $zip_path       Path to the update zip
 * @param int    $offset         Index of the first zip entry to process
 * @param int    $time_limit_sec Stop after this many seconds (default: 12)
 * @return array {
 *   success:       bool,
 *   files_updated: int,
 *   files_skipped: int,
 *   errors:        string[],
 *   next_offset:   int,
 *   total:         int,
 *   done:          bool,
 * }
 */
function updater_extract_chunk(string $zip_path, int $offset, int $time_limit_sec = 8): array {
    $start     = microtime(true);
    $root      = dirname(__DIR__);
    $protected = updater_load_protected_paths();

    $result = [
        'success'       => true,
        'files_updated' => 0,
        'files_skipped' => 0,
        'errors'        => [],
        'next_offset'   => $offset,
        'total'         => 0,
        'done'          => false,
    ];
    $written = []; // relative paths written this chunk, in extraction order

    $zip = new ZipArchive();
    $res = $zip->open($zip_path);
    if ($res !== true) {
        $result['success'] = false;
        $result['errors'][] = "Failed to open zip (error {$res}).";
        $result['done']     = true;
        return $result;
    }

    $total           = $zip->numFiles;
    $result['total'] = $total;
    $wrapper         = _updater_detect_wrapper($zip);

    for ($i = $offset; $i < $total; $i++) {
        // Check time budget every 10 entries to limit microtime() call overhead
        if ($i % 10 === 0 && $i > $offset && (microtime(true) - $start) >= $time_limit_sec) {
            $result['next_offset'] = $i;
            $zip->close();
            snap_diaglog('updater', 'extract_chunk', [
                'from_offset'   => $offset,
                'next_offset'   => $i,
                'total'         => $total,
                'files_updated' => $result['files_updated'],
                'files_skipped' => $result['files_skipped'],
                'errors'        => $result['errors'],
                'done'          => false,
                'written'       => $written,
                'maint_lock'    => snap_maint_lock_state(),
            ]);
            return $result; // not done — caller continues from next_offset
        }

        $entry    = $zip->getNameIndex($i);
        $relative = $entry;

        // Strip wrapper folder if present
        if ($wrapper !== '') {
            if (!str_starts_with($entry, $wrapper)) continue;
            $relative = substr($entry, strlen($wrapper));
        }

        // Block path traversal
        if (str_contains($relative, '..') || str_starts_with($relative, '/')) {
            $result['errors'][] = "Blocked path: {$relative}";
            continue;
        }

        // Directory entry — create if not protected, then skip
        if ($relative === '' || str_ends_with($relative, '/')) {
            if ($relative !== '' && !updater_is_protected($relative, $protected)) {
                $dir = $root . '/' . rtrim($relative, '/');
                if (!is_dir($dir)) mkdir($dir, 0755, true);
            }
            continue;
        }

        // Apply the same rule to shared-host chunked updates.
        if (is_file($root . '/core/db.php')
            && in_array(strtolower($relative), ['install.php', 'setup.php', 'fedup.php'], true)) {
            $result['files_skipped']++;
            snap_diaglog('updater', 'skip_one_shot', ['path' => $relative]);
            continue;
        }

        // Skip protected paths
        if (updater_is_protected($relative, $protected)) {
            $result['files_skipped']++;
            continue;
        }

        // Ensure parent directory exists
        $dest     = $root . '/' . $relative;
        $dest_dir = dirname($dest);
        if (!is_dir($dest_dir)) mkdir($dest_dir, 0755, true);

        $content = $zip->getFromIndex($i);
        if ($content === false) {
            $result['errors'][] = "Failed to read: {$relative}";
            continue;
        }
        if (!updater_replace_file($dest, $content)) {
            $result['errors'][] = "Failed to write: {$relative}";
            $result['success']  = false;
            continue;
        }

        $result['files_updated']++;
        $written[] = $relative;

        // Throttle I/O — pause every 10 files to stay under shared-host rate limits
        if ($result['files_updated'] % 10 === 0) {
            usleep(25000); // 25ms
        }
    }

    $zip->close();
    $result['done']        = true;
    $result['next_offset'] = $total;
    if ($result['success'] && !$result['errors']) {
        require_once __DIR__ . '/installer-cleanup.php';
        $result['errors'] = snapsmack_cleanup_installers($root, $GLOBALS['pdo'] ?? null);
        $result['success'] = !$result['errors'];
    }
    snap_diaglog('updater', 'extract_chunk', [
        'from_offset'   => $offset,
        'next_offset'   => $total,
        'total'         => $total,
        'files_updated' => $result['files_updated'],
        'files_skipped' => $result['files_skipped'],
        'errors'        => $result['errors'],
        'done'          => true,
        'written'       => $written,
        'maint_lock'    => snap_maint_lock_state(),
    ]);
    return $result;
}


/**
 * Detect if all zip entries share a common wrapper folder.
 * Returns the wrapper prefix (e.g., "snapsmack-0.8/") or empty string.
 */
function _updater_detect_wrapper(ZipArchive $zip): string {
    if ($zip->numFiles === 0) return '';

    $first = $zip->getNameIndex(0);
    $slash = strpos($first, '/');
    if ($slash === false) return '';

    $prefix = substr($first, 0, $slash + 1);
    for ($i = 1; $i < $zip->numFiles; $i++) {
        if (!str_starts_with($zip->getNameIndex($i), $prefix)) {
            return '';
        }
    }
    return $prefix;
}


// ─── SCHEMA MIGRATIONS ─────────────────────────────────────────────────────

/**
 * Find all pending migration files that have not yet been applied.
 *
 * Uses a snap_migrations tracking table to record what has been run,
 * so migrations are idempotent and safe to call on every update regardless
 * of version distance. Files are returned sorted alphabetically, which
 * is also chronological given the "migrate-feature-name.sql" naming convention.
 *
 * Returns an array of absolute file paths, empty if nothing is pending.
 */

/**
 * Extract only the migrations/ directory from the update zip.
 *
 * Called before file extraction so the DB schema is patched before any new
 * PHP files that depend on those changes go live. Prevents PDO 500 errors
 * on installs where column/table additions arrive with the file update.
 */
function updater_extract_migrations_only(string $zip_path): array {
    $root   = dirname(__DIR__);
    $result = ['success' => true, 'count' => 0, 'errors' => []];

    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) {
        $result['success'] = false;
        $result['errors'][] = 'Failed to open zip archive.';
        return $result;
    }

    $wrapper = _updater_detect_wrapper($zip);
    $mig_dir = $root . '/migrations';
    if (!is_dir($mig_dir)) {
        mkdir($mig_dir, 0755, true);
    }

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry    = $zip->getNameIndex($i);
        $relative = $entry;

        if ($wrapper !== '') {
            if (!str_starts_with($entry, $wrapper)) continue;
            $relative = substr($entry, strlen($wrapper));
        }

        if (!str_starts_with($relative, 'migrations/')) continue;
        if (str_ends_with($relative, '/'))             continue;
        if (str_contains($relative, '..')) {
            $result['errors'][] = "Blocked suspicious path: {$relative}";
            continue;
        }

        $dest    = $root . '/' . $relative;
        $content = $zip->getFromIndex($i);
        if ($content === false) {
            $result['errors'][] = "Could not read: {$relative}";
            continue;
        }
        if (file_put_contents($dest, $content) === false) {
            $result['errors'][] = "Could not write: {$relative}";
            $result['success']  = false;
            continue;
        }
        $result['count']++;
    }

    $zip->close();
    return $result;
}

function updater_find_migrations(PDO $pdo): array {
    $dir = UPDATER_MIGRATIONS_DIR;
    if (!is_dir($dir)) return [];

    // Ensure tracking table exists (compatible with MySQL 5.6+).
    // Use query() + closeCursor() rather than exec() — CREATE TABLE IF NOT EXISTS
    // sends back a warning packet when the table already exists, and exec() does
    // not drain it, leaving the connection in a dirty state that causes errno 2014
    // on the very next query.
    $ps = $pdo->query("
        CREATE TABLE IF NOT EXISTS snap_migrations (
            migration  VARCHAR(100) NOT NULL,
            applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    if ($ps !== false) {
        $ps->closeCursor();
    }

    // Fetch already-applied migration names
    $applied = $pdo->query("SELECT migration FROM snap_migrations")
                   ->fetchAll(PDO::FETCH_COLUMN);
    $applied = array_flip($applied);

    // Scan migrations directory, sort alphabetically for deterministic order
    $files = glob("{$dir}/migrate*.sql") ?: [];
    sort($files);

    $known  = array_flip(UPDATER_KNOWN_MIGRATIONS);
    $byName = [];
    foreach ($files as $f) {
        $name = basename($f);
        $byName[$name] = $f;
        if (!isset($known[$name]) && !updater_migration_is_retired($name)) {
            // Ghost file — not part of any official release. Skip silently so
            // it can never block an update. The recovery panel in smack-update.php
            // surfaces these to the admin via updater_migration_status().
            error_log("SnapSmack updater: skipping ghost migration '{$name}' (not in UPDATER_KNOWN_MIGRATIONS)");
        }
    }

    // SS-2116 (Muse 20454): the choice of what runs is made by the one tested
    // function, so a retired migration never runs, whatever is recorded.
    $run = updater_select_runnable_migrations(
        array_keys($byName), $applied, UPDATER_KNOWN_MIGRATIONS, UPDATER_RETIRED_MIGRATIONS
    );
    return array_map(static fn(string $name): string => $byName[$name], $run);
}

/**
 * Return a summary of migration state for the Schema Recovery panel.
 *
 * Returns:
 *   'applied' => [ ['migration' => name, 'applied_at' => datetime], ... ]
 *   'pending' => [ filename, ... ]   — known but not yet applied
 *   'ghosts'  => [ filename, ... ]   — on disk, not in known list
 */
function updater_migration_status(PDO $pdo): array {
    $dir   = UPDATER_MIGRATIONS_DIR;
    $known = UPDATER_KNOWN_MIGRATIONS;

    // Fetch applied migrations — table may not exist yet on very old installs
    $applied     = [];
    $applied_map = [];
    try {
        $ps = $pdo->query("
            CREATE TABLE IF NOT EXISTS snap_migrations (
                migration  VARCHAR(100) NOT NULL,
                applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (migration)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        if ($ps !== false) $ps->closeCursor();

        $rows = $pdo->query("SELECT migration, applied_at FROM snap_migrations ORDER BY applied_at ASC")
                    ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            // SS-2116: the panel says nothing about retired migrations.
            if (updater_migration_is_retired((string)$r['migration'])) continue;
            $applied[]              = $r;
            $applied_map[$r['migration']] = true;
        }
    } catch (\Exception $e) {
        // DB not reachable or table creation failed — return empty state
    }

    // Pending = known but not recorded as applied
    $pending = [];
    foreach ($known as $name) {
        if (updater_migration_is_retired($name)) continue;   // SS-2116
        if (!isset($applied_map[$name])) {
            $pending[] = $name;
        }
    }

    // Ghosts = files on disk that are not in the known list and not already applied.
    // Also silently delete any on-disk files that are already recorded as applied —
    // they were applied before @unlink was introduced and are just clutter now.
    $known_map  = array_flip($known);
    $disk_files = array_map('basename', glob("{$dir}/migrate*.sql") ?: []);
    $ghosts     = [];
    foreach ($disk_files as $name) {
        // SS-2116: a retired file is left on disk untouched, and is not a ghost.
        if (updater_migration_is_retired($name)) continue;
        if (isset($applied_map[$name])) {
            // Already applied — safe to delete from disk
            @unlink("{$dir}/{$name}");
            continue;
        }
        if (!isset($known_map[$name])) {
            $ghosts[] = $name;
        }
    }

    return [
        'applied' => $applied,
        'pending' => $pending,
        'ghosts'  => $ghosts,
    ];
}

/**
 * Split migration SQL into statements on the semicolons that end them.
 *
 * SS-1287. The runner used explode(';'), which also cut at a semicolon inside
 * a quoted string. migrate-trigram-type.sql has one in a COMMENT, so on any
 * site whose record did not already list it the runner sent half a statement,
 * MySQL answered 1064, and the run stopped there: that file and every file
 * sorted after it stayed PENDING and every update failed at that step.
 *
 * Only the cut points change. Text is passed through as it was, comments
 * included, so a file with no semicolon inside quotes or a trailing comment
 * splits exactly as explode(';') split it. A piece holding nothing but
 * comments comes back empty, so the runner skips it instead of sending an
 * empty query.
 */
function updater_split_sql_statements(string $sql): array {
    $out   = [];
    $start = 0;
    $code  = false; // the current piece holds something other than comments
    $len   = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($ch === "'" || $ch === '"' || $ch === '`') {
            $code = true;
            // Skip to the closing quote. A doubled quote, or a backslash in a
            // '...' or "..." string, escapes the next character.
            for ($i++; $i < $len; $i++) {
                if ($ch !== '`' && $sql[$i] === '\\') { $i++; continue; }
                if ($sql[$i] === $ch) {
                    if ($i + 1 < $len && $sql[$i + 1] === $ch) { $i++; continue; }
                    break;
                }
            }
        } elseif ($ch === '-' && substr($sql, $i, 2) === '--'
                  && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
            // A trailing "-- comment" runs to the end of its line.
            $nl = strpos($sql, "\n", $i);
            $i  = $nl === false ? $len : $nl;
        } elseif ($ch === '#') {
            // MySQL and MariaDB also read "#" to the end of the line as a comment.
            $nl = strpos($sql, "\n", $i);
            $i  = $nl === false ? $len : $nl;
        } elseif ($ch === '/' && substr($sql, $i, 2) === '/*') {
            $end = strpos($sql, '*/', $i + 2);
            $i   = $end === false ? $len : $end + 1;
        } elseif ($ch === ';') {
            $out[] = $code ? substr($sql, $start, $i - $start) : '';
            $start = $i + 1;
            $code  = false;
        } elseif (!ctype_space($ch)) {
            $code = true;
        }
    }
    $out[] = $code ? substr($sql, $start) : '';
    return $out;
}

/**
 * Execute a list of migration SQL files against the database.
 *
 * MySQL compatibility:
 *   DDL statements (ALTER TABLE, CREATE TABLE) cannot be wrapped in
 *   transactions on MySQL — they auto-commit. We therefore execute each
 *   statement individually and tolerate the two most common "already done"
 *   errors so that migrations are safe to attempt more than once:
 *
 *     MySQL 1060  ER_DUP_FIELDNAME  — ADD COLUMN when column already exists
 *     MySQL 1061  ER_DUP_KEYNAME   — ADD INDEX when index already exists
 *     MySQL 1050  ER_TABLE_EXISTS_ERROR — CREATE TABLE when table already exists
 *     MySQL 1091  ER_CANT_DROP_FIELD_OR_KEY — DROP INDEX/KEY that doesn't exist
 *     MySQL 1146  ER_NO_SUCH_TABLE — table doesn't exist yet (feature not migrated)
 *
 *   Any other PDOException is a real failure: the chain stops and the caller
 *   can trigger a rollback.
 *
 * Each successfully processed file is recorded in snap_migrations so it
 * will not be run again.
 *
 * Returns ['success' => bool, 'applied' => [...filenames...], 'errors' => [...]]
 */
function updater_run_migrations(
    PDO    $pdo,
    array  $migration_files,
    string $canonical_url     = '',
    string $canonical_sig_url = ''
): array {
    $result = ['success' => true, 'applied' => [], 'errors' => [], 'schema' => []];

    // Diff the live database against snapsmack_canonical.sql and apply anything
    // missing before migration files run. This is the authoritative schema source.
    // schema-sync.php is called AFTER migrations for enum repairs (Section 4).
    // Remote URL (from latest.json canonical_schema_url) is tried first so the
    // comparison is always against the published release, not a possibly-stale
    // on-disk copy left over from a failed update.
    $diff = updater_canonical_diff($pdo, $canonical_url, $canonical_sig_url);
    if (isset($diff['error'])) {
        // Canonical SQL unavailable — non-fatal, log and continue.
        $result['errors'][] = '[canonical-diff] ' . $diff['error'];
    } else {
        $apply = updater_apply_canonical_diff($pdo, $diff);
        $result['schema'] = $apply;
        if (!empty($apply['errors'])) {
            foreach ($apply['errors'] as $e) {
                $result['errors'][] = '[canonical-diff] ' . $e;
            }
        }
    }

    // MySQL errno values that mean "this change is already in place" — safe to skip
    $idempotent_errno = [
        1060, // ER_DUP_FIELDNAME        — column already exists
        1061, // ER_DUP_KEYNAME          — index/key already exists
        1050, // ER_TABLE_EXISTS_ERROR   — table already exists
        1091, // ER_CANT_DROP_FIELD_OR_KEY — key/index doesn't exist
        1146, // ER_NO_SUCH_TABLE        — table not yet created (feature not migrated)
        1054, // ER_BAD_FIELD_ERROR      — column not found; CHANGE COLUMN rename already applied
    ];

    foreach ($migration_files as $file) {
        // SS-2116: never run a retired migration, even if a caller passes one.
        if (updater_migration_is_retired(basename($file))) continue;
        $sql = file_get_contents($file);
        if ($sql === false) {
            $result['errors'][] = 'Could not read: ' . basename($file);
            $result['success'] = false;
            continue;
        }

        $migration_name = basename($file);

        try {
            // SS-1287: a semicolon inside a quoted COMMENT is not the end of a
            // statement. explode(';') cut migrate-trigram-type.sql in half, so
            // it failed with MySQL 1064 on every site that had not recorded it
            // and stopped every migration after it, for ever. The splitter
            // knows quotes and comments itself, so the SQL goes to it as
            // written: the old line-strip of "--" also deleted such a line
            // from inside a multi-line quoted value.
            foreach (updater_split_sql_statements($sql) as $raw) {
                $stmt = trim($raw);
                if ($stmt === '') continue;

                try {
                    // Use query() + closeCursor() rather than exec() so that
                    // MySQL's result packet for DDL statements (ALTER TABLE,
                    // ADD INDEX, etc.) is fully consumed before the next
                    // statement runs. exec() bypasses PDO's buffering and
                    // leaves a dangling result on the wire, causing errno 2014
                    // on the very next query issued anywhere in the request.
                    $ps = $pdo->query($stmt);
                    if ($ps !== false) {
                        $ps->closeCursor();
                    }
                } catch (\PDOException $inner) {
                    $errno = (int)($inner->errorInfo[1] ?? 0);
                    if (in_array($errno, $idempotent_errno, true)) {
                        // Already applied — this is expected on re-runs or partial applies
                        continue;
                    }
                    throw $inner; // real error — bubble up to outer catch
                }
            }

            // Record as applied so it never runs again
            $pdo->prepare("INSERT IGNORE INTO snap_migrations (migration, applied_at) VALUES (?, NOW())")
                ->execute([$migration_name]);

            $result['applied'][] = $migration_name;

            // Delete the SQL file — it has been applied and recorded.
            // This prevents ghost files from accumulating and being picked up
            // as pending on future updates.
            if (!unlink($file)) {
                error_log("SnapSmack updater: could not delete migration file: {$file} (permissions issue?)");
            }

        } catch (\PDOException $e) {
            $result['errors'][] = $migration_name . ': ' . $e->getMessage();
            $result['success'] = false;
            break; // Stop on first real failure — caller handles rollback
        }
    }

    // ── Enum repairs via schema-sync ─────────────────────────────────────────
    // The canonical diff above handles missing tables and columns but cannot
    // detect type mismatches on existing columns (e.g. a stale enum).
    // schema-sync.php Section 4 detects and repairs these.  Idempotent — safe
    // to call on every update.
    $sync_path = dirname(__FILE__) . '/schema-sync.php';
    if (is_file($sync_path)) {
        require_once $sync_path;
        $sync_report = snap_schema_sync($pdo);
        if (!empty($sync_report['columns_added'])) {
            foreach ($sync_report['columns_added'] as $fix) {
                $result['applied'][] = '[schema-sync] ' . $fix;
            }
        }
        if (!empty($sync_report['errors'])) {
            foreach ($sync_report['errors'] as $e) {
                $result['errors'][] = '[schema-sync] ' . $e;
            }
        }
    }

    return $result;
}


// ─── MAINTENANCE LOCK ───────────────────────────────────────────────────────

/**
 * Write data/maintenance.lock before file extraction begins.
 * Public requests hitting core/constants.php will 503 until the lock is gone.
 */
function updater_acquire_lock(PDO $pdo): void {
    $lock_path = __DIR__ . '/../data/maintenance.lock';
    $site_name = '';
    try {
        $row = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'site_name' LIMIT 1")->fetchColumn();
        $site_name = $row ?: '';
    } catch (Exception $e) {}
    $data = json_encode([
        'since'     => time(),
        'reason'    => 'update',
        'site_name' => $site_name ?: ($_SERVER['HTTP_HOST'] ?? 'This site'),
    ]);
    @file_put_contents($lock_path, $data, LOCK_EX);
    snap_diaglog('updater', 'lock_acquired', ['reason' => 'update', 'site' => $site_name]);
}

/**
 * Remove the maintenance lock. Always call this — even on extraction failure.
 * Called in a finally block in smack-update.php so it always runs.
 */
function updater_release_lock(): void {
    @unlink(__DIR__ . '/../data/maintenance.lock');
    snap_diaglog('updater', 'lock_released', []);
}

// ─── VERSION BOOKKEEPING ────────────────────────────────────────────────────

/**
 * Update the installed version in the settings table and rewrite constants.php.
 */
function updater_set_version(PDO $pdo, string $version_short, string $version_full, string $codename = '', string $checksum = ''): bool {
    try {
        // Update settings table
        $stmt = $pdo->prepare("UPDATE snap_settings SET setting_val = ? WHERE setting_key = 'installed_version'");
        $stmt->execute([$version_short]);

        // Store the checksum of the applied package so updater_check_status can detect
        // a same-version rebuild (force-pushed tag) without inflating the version number.
        if ($checksum !== '') {
            $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('installed_checksum', ?)
                                   ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
            $stmt->execute([$checksum]);
        }

        // Also store last update timestamp
        $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('last_update_check', ?)
                               ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
        $stmt->execute([date('Y-m-d H:i:s')]);

        // Rewrite constants.php — sanitize version strings to prevent code injection
        $safe_full     = preg_replace('/[^a-zA-Z0-9 ._-]/', '', $version_full);
        $safe_short    = preg_replace('/[^a-zA-Z0-9._-]/', '', $version_short);
        $safe_codename = preg_replace('/[^a-zA-Z0-9 _-]/', '', $codename);

        $constants_file = __DIR__ . '/constants.php';
        if (file_exists($constants_file)) {
            $content = file_get_contents($constants_file);
            $content = preg_replace(
                "/define\('SNAPSMACK_VERSION',\s*'[^']*'\);/",
                "define('SNAPSMACK_VERSION', '{$safe_full}');",
                $content
            );
            $content = preg_replace(
                "/define\('SNAPSMACK_VERSION_SHORT',\s*'[^']*'\);/",
                "define('SNAPSMACK_VERSION_SHORT', '{$safe_short}');",
                $content
            );
            // Exactly ONE codename define afterwards: update the first in place,
            // delete any further copies (a file that already held two kept two
            // after every update, which PHP 9 makes fatal: SS-1127), or add one
            // after VERSION_SHORT when there is none.
            $codename_pattern = '/define\s*\(\s*([\'"])SNAPSMACK_VERSION_CODENAME\1\s*,\s*([\'"])(?:\\\\.|(?!\2).)*\2\s*\)\s*;/s';
            $codename_define  = "define('SNAPSMACK_VERSION_CODENAME', '{$safe_codename}');";
            if (preg_match($codename_pattern, $content)) {
                $content = preg_replace_callback($codename_pattern, static fn() => $codename_define, $content, 1);
                $first   = strpos($content, $codename_define) + strlen($codename_define);
                $content = substr($content, 0, $first) . preg_replace(
                    '/[ \t]*' . substr($codename_pattern, 1, -2) . '[ \t]*\R?/s', '', substr($content, $first)
                );
            } elseif ($safe_codename !== '') {
                $content = preg_replace(
                    "/(define\('SNAPSMACK_VERSION_SHORT',\s*'[^']*'\);)/",
                    "$1\ndefine('SNAPSMACK_VERSION_CODENAME', '{$safe_codename}');",
                    $content,
                    1
                );
            }
            file_put_contents($constants_file, $content);
        }

        return true;
    } catch (\Exception $e) {
        error_log('SnapSmack Updater: Failed to update version — ' . $e->getMessage());
        return false;
    }
}

/**
 * Self-heal the root .htaccess SnapSmack rules block from core/htaccess-template
 * on update, so a rule change lands automatically instead of needing a manual
 * System Maintenance → HTACCESS REPAIR on every blog. Uses the SAME strip-and-
 * append logic as that REPAIR action (smack-maintenance.php): it only replaces
 * the marked SnapSmack block and preserves any host-added rules above it.
 *
 * DRIFT-GATED: the write always embeds the template verbatim, so the presence
 * check below can never ping-pong — once reconciled it's a no-op.
 * FAIL-SAFE: a missing/invalid template writes NOTHING (never a broken
 * .htaccess); a write failure is logged, never fatal. Returns [changed, note].
 */
function updater_reconcile_htaccess(): array {
    $marker        = '# SNAPSMACK-HTACCESS-RULES';
    $htaccess_path = dirname(__DIR__) . '/.htaccess';
    $template_path = __DIR__ . '/htaccess-template';

    // Never touch .htaccess without a valid template to write from.
    if (!is_file($template_path)) {
        return ['changed' => false, 'note' => 'template missing — skipped'];
    }
    $template = rtrim((string)@file_get_contents($template_path));
    if ($template === '' || strpos($template, $marker) === false) {
        return ['changed' => false, 'note' => 'template invalid — skipped'];
    }

    $existing = is_file($htaccess_path) ? (string)@file_get_contents($htaccess_path) : '';

    // Already carrying the current template block verbatim → nothing to do.
    if ($existing !== '' && strpos($existing, $template) !== false) {
        return ['changed' => false, 'note' => 'already current'];
    }

    // Strip the old SnapSmack block (marker → end) plus any trailing separator/
    // blank lines it left behind, exactly as the REPAIR action does, leaving
    // only host-added rules; then append the fresh template block.
    $host = $existing;
    if (strpos($host, $marker) !== false) {
        $host  = preg_replace('/' . preg_quote($marker, '/') . '.*$/s', '', $host);
        $lines = explode("\n", rtrim($host));
        while (!empty($lines) && preg_match('/^(#\s*[-\x{2500}]*)?$/u', rtrim(end($lines)))) {
            array_pop($lines);
        }
        $host = implode("\n", $lines) . "\n";
    }
    $desired = $host . "\n" . $template . "\n";

    $ok = @file_put_contents($htaccess_path, $desired, LOCK_EX);
    if ($ok === false) {
        error_log('SnapSmack Updater: .htaccess self-heal could not write ' . $htaccess_path
                . ' — run System Maintenance → HTACCESS REPAIR manually.');
        return ['changed' => false, 'note' => 'write failed'];
    }
    error_log('SnapSmack Updater: .htaccess SnapSmack rules self-healed from template.');
    return ['changed' => true, 'note' => 'regenerated'];
}

/**
 * Reconnect the public routing and generated crawler files after new code lands.
 * Every update path calls this only after version stamping, so llms.txt identifies
 * the version that is actually installed. Failures are reported but never turn a
 * successfully verified package into a partially rolled-back deployment.
 */
function updater_reconcile_public_site(PDO $pdo): array {
    $result = [
        'htaccess' => ['changed' => false, 'note' => 'not attempted'],
        'crawler'  => null,
        'errors'   => [],
    ];

    try {
        $result['htaccess'] = updater_reconcile_htaccess();
    } catch (\Throwable $e) {
        $result['errors'][] = '.htaccess: ' . $e->getMessage();
    }

    try {
        require_once __DIR__ . '/site-files.php';
        $result['crawler'] = snapsmack_reconcile_site_files($pdo);
        foreach (($result['crawler']['files'] ?? []) as $name => $ok) {
            if (!$ok) $result['errors'][] = $name . ': write failed';
        }
    } catch (\Throwable $e) {
        $result['errors'][] = 'crawler files: ' . $e->getMessage();
    }

    if ($result['errors']) {
        error_log('SnapSmack Updater: public-site reconciliation warning — ' . implode('; ', $result['errors']));
    }
    return $result;
}

/**
 * Self-heal a root .user.ini carrying SnapSmack's PHP limits. php-fpm / CGI honor
 * .user.ini even where .htaccess `php_value` is ignored, so this is what actually
 * raises upload_max_filesize / post_max_size on managed / tunnel hosting — the fix
 * for 4K photos (~4MB) being rejected. Drift-gated by a marker line; only ever
 * appends/refreshes the SnapSmack block, preserving any host-added directives.
 * Best-effort: a write failure is logged, never fatal. Returns [changed, note].
 */
function updater_reconcile_user_ini(): array {
    $marker    = '; SNAPSMACK-PHP-LIMITS';
    $ini_path  = dirname(__DIR__) . '/.user.ini';
    $block     = $marker . "\n"
               . "; 64MB uploads for high-res / 4K photography; 128MB memory for image work.\n"
               . "; .user.ini is honored by php-fpm/CGI where .htaccess php_value is ignored.\n"
               . "upload_max_filesize = 64M\n"
               . "post_max_size = 64M\n"
               . "memory_limit = 128M\n"
               . "max_execution_time = 120\n";

    $existing = is_file($ini_path) ? (string)@file_get_contents($ini_path) : '';

    // Already carrying the current block verbatim → nothing to do.
    if ($existing !== '' && strpos($existing, $block) !== false) {
        return ['changed' => false, 'note' => 'already current'];
    }

    // Strip any prior SnapSmack block (marker → its trailing blank line), keep
    // host-added directives above it, then append the fresh block.
    $host = $existing;
    if (strpos($host, $marker) !== false) {
        $host = preg_replace('/' . preg_quote($marker, '/') . '.*$/s', '', $host);
        $host = rtrim($host);
    }
    $desired = ($host !== '' ? rtrim($host) . "\n\n" : '') . $block;

    $ok = @file_put_contents($ini_path, $desired, LOCK_EX);
    if ($ok === false) {
        error_log('SnapSmack Updater: .user.ini self-heal could not write ' . $ini_path
                . ' — set upload_max_filesize/post_max_size to 64M in your host PHP settings.');
        return ['changed' => false, 'note' => 'write failed'];
    }
    error_log('SnapSmack Updater: .user.ini PHP limits self-healed.');
    return ['changed' => true, 'note' => 'regenerated'];
}


// ─── ROLLBACK ───────────────────────────────────────────────────────────────

/**
 * The honest way back after a failed update (SS-1162).
 *
 * Before an update the updater saves a copy of the DATABASE only
 * (backups/pre-update_<version>_<time>.sql, see updater_create_backup()); site
 * files are put back from the previous signed release package. There is no
 * one-click rollback, so nothing may claim one. This returns the steps, naming
 * the database copy when it exists.
 */
function updater_recovery_steps(string $backup_file): string {
    $copy = ($backup_file !== '' && is_file($backup_file))
        ? 'backups/' . basename($backup_file)
        : 'the pre-update database copy in backups/';
    return 'To go back: 1) put the previous version back by uploading its signed release package '
         . 'under Manual update on this page; 2) only if the update had already changed the database, '
         . "restore {$copy}, the copy taken just before the update.";
}

/**
 * There is no automatic rollback (SS-1162). This used to unpack the pre-update
 * file as a .tar.gz of the site, but that file is a SQL dump of the database,
 * so every rollback failed, at the worst possible moment. It now refuses every
 * file, restores nothing, and puts the real recovery steps in $error.
 */
function updater_rollback(string $backup_file, string &$error = ''): bool {
    $error = 'Automatic rollback is not available: the update keeps a copy of the database, '
           . 'not of the site files. ' . updater_recovery_steps($backup_file);
    return false;
}


// ─── CLEANUP ────────────────────────────────────────────────────────────────

/**
 * Remove temporary update files.
 */
/**
 * Diff the live database against the canonical schema published by the release server.
 *
 * Fetches snapsmack_canonical.sql from the URL in the cached release manifest
 * (canonical_schema_url from latest.json) so the comparison is always against
 * the current release, not whatever happens to be on disk — which may be stale
 * if a previous update failed mid-extraction.
 *
 * Falls back to the on-disk copy at database/schema/snapsmack_canonical.sql if
 * no URL is available or the fetch fails.
 *
 * Returns:
 *   'canonical_tables'  => int   — number of tables declared in canonical SQL
 *   'missing_tables'    => []    — table names present in canonical but absent from live DB
 *   'missing_columns'   => []    — [ ['table'=>, 'column'=>, 'definition'=>], ... ]
 *   'all_ok'            => bool  — true when no differences found
 *   'source'            => string — 'remote' | 'disk' | 'none'
 *   'error'             => string — set on fatal failure (no SQL available)
 *
 * @param PDO    $pdo              Live database connection
 * @param string $canonical_url     URL from latest.json (empty string to skip remote fetch)
 * @param string $canonical_sig_url URL of detached Ed25519 signature file (hex-encoded SHA-256 sig)
 */
function updater_canonical_diff(PDO $pdo, string $canonical_url = '', string $canonical_sig_url = ''): array {

    // ── 1. Obtain canonical SQL ───────────────────────────────────────────────
    $sql    = '';
    $source = 'none';

    // Try remote first — authoritative even when on-disk copy is from a failed update.
    //
    // SECURITY: remote SQL is only accepted when its Ed25519 signature can be fully
    // verified against the installed release public key.  Three conditions are checked
    // before the remote copy is used:
    //   (a) SNAPSMACK_SIGNING_ENFORCED is true (real pubkey installed, not placeholder)
    //   (b) a signature URL was provided in the manifest
    //   (c) the sodium extension is present so we can actually run the check
    // If any condition is unmet the remote copy is silently discarded and we fall
    // through to the on-disk copy, which was extracted from a sig-verified zip.
    // This means a MITM or compromised server can never inject schema changes on a
    // production install — the worst outcome is falling back to disk.
    if ($canonical_url !== '' && SNAPSMACK_SIGNING_ENFORCED) {
        $fetched = _updater_http_get($canonical_url);
        if ($fetched !== false && strlen($fetched) > 256 && str_contains($fetched, 'CREATE TABLE')) {
            $accepted = false;
            if ($canonical_sig_url === '') {
                // Signing enforced but no sig URL in manifest — reject remote
                error_log('SnapSmack updater: canonical schema sig URL absent — using on-disk fallback');
            } elseif (!function_exists('sodium_crypto_sign_verify_detached')) {
                // Signing enforced but sodium not available — cannot verify, reject remote
                error_log('SnapSmack updater: sodium unavailable, cannot verify canonical schema — using on-disk fallback');
            } else {
                $sig_hex = trim((string) _updater_http_get($canonical_sig_url));
                if ($sig_hex === '') {
                    error_log('SnapSmack updater: canonical schema sig fetch returned empty — using on-disk fallback');
                } else {
                    try {
                        $checksum = hash('sha256', $fetched);
                        // SECAUDIT 047: through the accessor, like every other
                        // verification in this file. Reading the constant here
                        // meant that on an install holding the placeholder this
                        // verified the canonical schema against THIRTY-TWO ZERO
                        // BYTES -- a well-formed key nobody holds, so a genuine
                        // signature was rejected and the fetch was wasted. My
                        // own regression found this one after the first fix; it
                        // is the second caller the "one implementation" rule
                        // exists for.
                        $verified = sodium_crypto_sign_verify_detached(
                            sodium_hex2bin($sig_hex),
                            $checksum,
                            sodium_hex2bin(updater_release_pubkey())
                        );
                        if ($verified) {
                            $accepted = true;
                        } else {
                            error_log('SnapSmack updater: canonical schema signature mismatch — using on-disk fallback');
                        }
                    } catch (\SodiumException $e) {
                        error_log('SnapSmack updater: canonical schema sig verify error — ' . $e->getMessage() . ' — using on-disk fallback');
                    }
                }
            }
            if ($accepted) {
                $sql    = $fetched;
                $source = 'remote';
            }
        }
    }
    // Note: when SNAPSMACK_SIGNING_ENFORCED is false (placeholder pubkey / dev install)
    // the remote fetch is skipped entirely — no point fetching what cannot be authenticated.

    // Fall back to on-disk copy
    if ($sql === '') {
        $disk_path = dirname(__DIR__) . '/database/schema/snapsmack_canonical.sql';
        if (is_file($disk_path)) {
            $sql    = (string) file_get_contents($disk_path);
            $source = 'disk';
        }
    }

    if ($sql === '') {
        return ['error' => 'Canonical schema SQL not available — remote fetch failed and no on-disk copy found.'];
    }

    // ── 2. Parse canonical SQL into table → column definitions ───────────────
    // Each CREATE TABLE block is matched in its entirety so the full column
    // definition (including multi-line COMMENT continuations) is preserved for
    // ALTER TABLE use.
    $canonical = []; // [ table_name => [ col_name => full_definition_string ] ]

    preg_match_all(
        '/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`(\w+)`\s*\((.*?)\)\s*ENGINE\s*=/si',
        $sql,
        $table_matches,
        PREG_SET_ORDER
    );

    foreach ($table_matches as $tm) {
        $table = $tm[1];
        $body  = $tm[2];
        $cols  = [];

        $lines       = explode("\n", $body);
        $col_name    = null;
        $col_def     = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') continue;

            if (preg_match('/^`(\w+)`/', $trimmed, $cm)) {
                // Save the previous column
                if ($col_name !== null && !empty($col_def)) {
                    $cols[$col_name] = implode(' ', $col_def);
                }
                $keyword = strtoupper($cm[1]);
                // Lines starting with a backtick-enclosed word that is a SQL keyword
                // are index/key lines (e.g. `PRIMARY`, though usually bare). Skip them.
                if (in_array($keyword, ['PRIMARY', 'UNIQUE', 'KEY', 'INDEX', 'FULLTEXT', 'SPATIAL', 'CONSTRAINT'], true)) {
                    $col_name = null;
                    $col_def  = [];
                    continue;
                }
                $col_name = $cm[1];
                $clean    = rtrim(preg_replace('/\s*--.*$/', '', $trimmed), ',');
                $col_def  = [$clean];

            } elseif ($col_name !== null) {
                // Continuation line (e.g. COMMENT '...' on next line)
                if (preg_match('/^\s*(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT)\s/i', $trimmed)) {
                    // Hit a key definition — save column and stop
                    if (!empty($col_def)) {
                        $cols[$col_name] = implode(' ', $col_def);
                    }
                    $col_name = null;
                    $col_def  = [];
                    continue;
                }
                $clean = rtrim(preg_replace('/\s*--.*$/', '', $trimmed), ',');
                if ($clean !== '') {
                    $col_def[] = $clean;
                }
            }
        }
        // Save the last column in the block
        if ($col_name !== null && !empty($col_def)) {
            $cols[$col_name] = implode(' ', $col_def);
        }

        $canonical[$table] = $cols;
    }

    // ── 3. Query live database ────────────────────────────────────────────────
    $live_tables = array_flip(
        $pdo->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")
            ->fetchAll(PDO::FETCH_COLUMN)
    );

    $live_columns = [];
    foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $live_columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = true;
    }

    // ── 4. Build diff ─────────────────────────────────────────────────────────
    $missing_tables  = [];
    $missing_columns = [];

    foreach ($canonical as $table => $cols) {
        if (!isset($live_tables[$table])) {
            $missing_tables[] = $table;
            continue; // No point checking columns on a missing table
        }
        foreach ($cols as $col => $def) {
            if (!isset($live_columns[$table][$col])) {
                $missing_columns[] = ['table' => $table, 'column' => $col, 'definition' => $def];
            }
        }
    }

    return [
        'canonical_tables' => count($canonical),
        'missing_tables'   => $missing_tables,
        'missing_columns'  => $missing_columns,
        'all_ok'           => empty($missing_tables) && empty($missing_columns),
        'source'           => $source,
        'raw_sql'          => $sql, // Retained for apply step; not stored in session
    ];
}

/**
 * Apply the differences found by updater_canonical_diff().
 *
 * Missing tables are created by running their full CREATE TABLE IF NOT EXISTS
 * statement extracted from the canonical SQL.  Missing columns are added via
 * ALTER TABLE ... ADD COLUMN.  Both operations are idempotent.
 *
 * Returns [ 'created' => [], 'columns_added' => [], 'errors' => [] ]
 *
 * @param PDO   $pdo  Live database connection
 * @param array $diff Return value of updater_canonical_diff() — must include 'raw_sql'
 */
function updater_apply_canonical_diff(PDO $pdo, array $diff): array {
    $result  = ['created' => [], 'columns_added' => [], 'errors' => []];
    $raw_sql = $diff['raw_sql'] ?? '';

    if ($raw_sql === '') {
        $result['errors'][] = 'No canonical SQL available — run the diff again.';
        return $result;
    }

    // ── Apply missing tables ──────────────────────────────────────────────────
    $created_boost_tally = false;
    foreach ($diff['missing_tables'] ?? [] as $table) {
        // Extract the full CREATE TABLE block for this table
        if (preg_match(
            '/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`' . preg_quote($table, '/') . '`\s*\(.*?\)\s*ENGINE\s*=[^;]+;/si',
            $raw_sql,
            $m
        )) {
            try {
                // Only the request that creates the tally may replay legacy notifications.
                $statement = $table === 'snap_ap_boosts'
                    ? preg_replace('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+/i', 'CREATE TABLE ', $m[0])
                    : $m[0];
                $pdo->exec($statement);
                $created_boost_tally = $created_boost_tally || $table === 'snap_ap_boosts';
                $result['created'][] = $table;
            } catch (\PDOException $e) {
                if ((int)($e->errorInfo[1] ?? $e->getCode()) === 1050) { // Table already exists
                    $result['created'][] = $table . ' (already existed)';
                } else {
                    $result['errors'][] = "CREATE TABLE `{$table}` failed: " . $e->getMessage();
                }
            }
        } else {
            $result['errors'][] = "Could not extract CREATE TABLE statement for `{$table}`.";
        }
    }

    // ── Apply missing columns ─────────────────────────────────────────────────
    foreach ($diff['missing_columns'] ?? [] as $item) {
        $table = $item['table'];
        $col   = $item['column'];
        $def   = $item['definition']; // Full definition starting with `col_name`

        $sql_stmt = "ALTER TABLE `{$table}` ADD COLUMN {$def}";
        try {
            $pdo->exec($sql_stmt);
            $result['columns_added'][] = "{$table}.{$col}";
        } catch (\PDOException $e) {
            if ((int)$e->getCode() === 1060) { // Duplicate column
                $result['columns_added'][] = "{$table}.{$col} (already existed)";
            } else {
                $result['errors'][] = "ADD COLUMN `{$table}`.`{$col}` failed: " . $e->getMessage();
            }
        }
    }

    if ($created_boost_tally) {
        require_once __DIR__ . '/fediverse.php';
        sv_seed_legacy_boost_tallies($pdo);
    }

    return $result;
}

/**
 * Repair a mismatched or rotated Ed25519 public key in core/release-pubkey.php.
 *
 * When the release signing keypair is rotated, installed instances will fail
 * signature verification because their copy of core/release-pubkey.php still
 * contains the old public key.  This function rewrites SNAPSMACK_RELEASE_PUBKEY
 * in place so the updater can verify packages signed with the new private key.
 *
 * The new key is accepted only if it:
 *   - Is exactly 64 lowercase hex characters (32 bytes, Ed25519 public key)
 *   - Actually verifies the most recent release package's signature (when a
 *     signature and checksum are supplied for cross-checking)
 *
 * The file is written atomically (temp file + rename) so a failed write never
 * leaves release-pubkey.php in a partially-overwritten state.
 *
 * @param string $new_pubkey_hex  64-char lowercase hex Ed25519 public key
 * @param string $error           Populated with a human-readable error on failure
 * @return bool                   true on success, false on failure
 */
function updater_repair_pubkey(string $new_pubkey_hex, string &$error = ''): bool {
    $new_pubkey_hex = strtolower(trim($new_pubkey_hex));

    // Validate format
    if (!preg_match('/^[0-9a-f]{64}$/', $new_pubkey_hex)) {
        $error = 'Invalid public key — must be exactly 64 lowercase hex characters (32-byte Ed25519 key).';
        return false;
    }

    // Refuse no-op (already the same key)
    if (defined('SNAPSMACK_RELEASE_PUBKEY') && SNAPSMACK_RELEASE_PUBKEY === $new_pubkey_hex) {
        $error = 'The supplied key is already the active public key. No change needed.';
        return false;
    }

    $pubkey_file = __DIR__ . '/release-pubkey.php';

    if (!is_file($pubkey_file)) {
        $error = 'core/release-pubkey.php not found.';
        return false;
    }

    if (!is_writable($pubkey_file)) {
        $error = 'core/release-pubkey.php is not writable. Check file permissions.';
        return false;
    }

    $contents = file_get_contents($pubkey_file);
    if ($contents === false) {
        $error = 'Could not read core/release-pubkey.php.';
        return false;
    }

    // Replace the hex string on the SNAPSMACK_RELEASE_PUBKEY define line only
    $pattern  = "/^(define\s*\(\s*'SNAPSMACK_RELEASE_PUBKEY'\s*,\s*')[0-9a-fA-F]{64}('\s*\)\s*;)/m";
    $replaced = preg_replace($pattern, '${1}' . $new_pubkey_hex . '${2}', $contents, 1, $count);

    if ($count === 0 || $replaced === null) {
        $error = 'Could not locate SNAPSMACK_RELEASE_PUBKEY define in core/release-pubkey.php. The file may be corrupt.';
        return false;
    }

    // Atomic write via temp file + rename
    $tmp = $pubkey_file . '.tmp.' . getmypid();
    if (file_put_contents($tmp, $replaced, LOCK_EX) === false) {
        @unlink($tmp);
        $error = 'Failed to write updated key to disk.';
        return false;
    }

    if (!rename($tmp, $pubkey_file)) {
        @unlink($tmp);
        $error = 'Temp file rename failed. Check directory permissions.';
        return false;
    }

    // Invalidate the opcode cache so the new key takes effect immediately
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($pubkey_file, true);
    }

    return true;
}

/**
 * Fetch and verify a root-key-signed key rotation announcement.
 *
 * Downloads key-rotation.json + key-rotation.sig from the release server and
 * verifies the JSON is signed by the hardcoded root private key (whose public
 * half is in SNAPSMACK_ROOT_PUBKEY). Returns an array with the new release
 * pubkey and metadata on success, null if no valid rotation is available.
 *
 * The root key never changes and is kept offline — it is the trust anchor that
 * prevents an attacker who compromises sc-config.php from slipping in a new key.
 */
function updater_fetch_key_rotation(): ?array {
    if (!function_exists('sodium_crypto_sign_verify_detached')) {
        return null;
    }

    $json_body = _updater_http_get(UPDATER_KEY_ROTATION_URL);
    $sig_body  = _updater_http_get(UPDATER_KEY_ROTATION_SIG_URL);

    if ($json_body === false || $sig_body === false) {
        return null;  // No rotation file on server — normal state
    }

    $sig_hex = trim($sig_body);

    // Verify the rotation JSON is signed by the root key
    try {
        $root_pubkey = sodium_hex2bin(SNAPSMACK_ROOT_PUBKEY);
        $signature   = sodium_hex2bin($sig_hex);
        $valid = sodium_crypto_sign_verify_detached($signature, $json_body, $root_pubkey);
    } catch (\SodiumException $e) {
        error_log('SnapSmack Updater: Key rotation sig error — ' . $e->getMessage());
        return null;
    }

    if (!$valid) {
        error_log('SnapSmack Updater: Key rotation file failed root-key verification.');
        return null;
    }

    $data = json_decode($json_body, true);
    if (!isset($data['new_pubkey']) || !preg_match('/^[0-9a-f]{64}$/', $data['new_pubkey'])) {
        return null;
    }

    // Already applied — nothing to do
    if (defined('SNAPSMACK_RELEASE_PUBKEY') && $data['new_pubkey'] === SNAPSMACK_RELEASE_PUBKEY) {
        return null;
    }

    return [
        'new_pubkey' => $data['new_pubkey'],
        'old_pubkey' => $data['old_pubkey'] ?? '',
        'issued_at'  => $data['issued_at']  ?? '',
        'reason'     => $data['reason']     ?? '',
    ];
}

function updater_cleanup(): void {
    $dir = UPDATER_TEMP_DIR;
    if (is_dir($dir)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $f) {
            $f->isDir() ? rmdir($f->getRealPath()) : unlink($f->getRealPath());
        }
        rmdir($dir);
    }
}

/**
 * Remove files that were deleted from the SnapSmack distribution in a given
 * release or any earlier release, preventing orphan accumulation on existing
 * installs that had those files before the update was applied.
 *
 * Only removes files listed in UPDATER_DEPRECATED_FILES whose removal version
 * is ≤ the version currently being installed. Silently skips files that are
 * already gone. Returns a summary array for the update log.
 *
 * @param string $installing_version  The version string being installed (e.g. '0.7.20')
 * @return array { removed: string[], failed: string[] }
 */
function updater_detect_orphan_files(string $installing_version): array {
    // DETECTION ONLY — never unlinks. The CMS must not delete a user's files
    // (secaudit 029). Returns the known-orphan files that are still present on
    // disk so the admin can remove them by hand and the SMACKBACK review can
    // label them "known orphan — safe to remove".
    $root    = dirname(__DIR__);
    $present = [];

    foreach (UPDATER_DEPRECATED_FILES as $rel_path => $removed_in) {
        // Only flag orphans whose removal version is <= the version installed.
        // version_compare() handles standard semver (0.7.20 etc.) correctly.
        if (version_compare($removed_in, $installing_version, '>')) {
            continue;
        }
        // Defensive: ignore malformed list entries (never act on them anyway).
        if (str_contains($rel_path, '..') || str_starts_with($rel_path, '/')) {
            continue;
        }
        if (file_exists($root . '/' . ltrim($rel_path, '/'))) {
            $present[] = $rel_path;
        }
    }

    return ['present' => $present];
}

/**
 * Recursively delete a directory and everything under it. Returns true only on
 * FULL success. Symlinks are unlinked (never followed), so it cannot escape the
 * directory it is given. Used ONLY by updater_remove_known_orphans() against the
 * curated UPDATER_DEPRECATED_DIRS whitelist — never call it on user content.
 */
function updater_rrmdir(string $dir): bool {
    if (!is_dir($dir)) return true;
    $ok = true;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $path = $f->getPathname();
        if ($f->isLink())      { $ok = @unlink($path) && $ok; }
        elseif ($f->isDir())   { $ok = @rmdir($path)  && $ok; }
        else                   { $ok = @unlink($path) && $ok; }
    }
    return @rmdir($dir) && $ok;
}

/**
 * Auto-remove known orphaned core files — the updater picking up after itself.
 *
 * Scoped STRICTLY to the curated UPDATER_DEPRECATED_FILES whitelist: files this
 * project itself shipped and later renamed/removed. It NEVER scans the tree and
 * NEVER touches user or per-install files, and it runs only after the release is
 * Ed25519-verified, so it keeps the intent of secaudit 029 (no fleet-wide rm of
 * arbitrary or user files) while actually cleaning the renames instead of nagging
 * the admin. Anything it can't unlink (e.g. read-only) comes back in 'failed'.
 */
function updater_remove_known_orphans(string $installing_version): array {
    $root    = dirname(__DIR__);
    $removed = [];
    $failed  = [];

    foreach (UPDATER_DEPRECATED_FILES as $rel_path => $removed_in) {
        // Only act on orphans whose removal version is <= the version installed.
        if (version_compare($removed_in, $installing_version, '>')) {
            continue;
        }
        // Defensive: never follow traversal or absolute paths out of the whitelist.
        if (str_contains($rel_path, '..') || str_starts_with($rel_path, '/')) {
            continue;
        }
        $full = $root . '/' . ltrim($rel_path, '/');
        if (!file_exists($full)) {
            continue;
        }
        // Only unlink plain files on the whitelist — never directories.
        if (is_file($full) && @unlink($full)) {
            $removed[] = $rel_path;
        } else {
            $failed[] = $rel_path;
        }
    }

    // Curated deprecated DIRECTORIES — removed whole (recursively). Same strict
    // scoping as the file list above: exact named paths only, never a tree scan,
    // and only after Ed25519 verification. For dev-only scratch (e.g. /wip) that
    // must not persist on a production install.
    foreach (UPDATER_DEPRECATED_DIRS as $rel_path => $removed_in) {
        if (version_compare($removed_in, $installing_version, '>')) {
            continue;
        }
        if (str_contains($rel_path, '..') || str_starts_with($rel_path, '/')) {
            continue;
        }
        // On the Smack Central host itself (private signing config present) the
        // dev/central directories are legitimate residents — deleting
        // smack-central/ there would delete the release packager. Skip the
        // SECAUDIT 055 entries on that one box; every real install proceeds.
        if (in_array($rel_path, ['tests', 'core/tests', 'smack-central'], true)
            && is_file($root . '/smack-central/sc-config.php')) {
            continue;
        }
        $full = $root . '/' . ltrim($rel_path, '/');
        if (!is_dir($full)) {
            continue;
        }
        // Symlink defence: refuse anything that resolves outside the install root.
        $real_root = realpath($root);
        $real_full = realpath($full);
        if ($real_root === false || $real_full === false
            || $real_full === $real_root
            || strpos($real_full . DIRECTORY_SEPARATOR, $real_root . DIRECTORY_SEPARATOR) !== 0) {
            $failed[] = $rel_path . '/';
            continue;
        }
        if (updater_rrmdir($real_full)) {
            $removed[] = $rel_path . '/';
        } else {
            $failed[] = $rel_path . '/';
        }
    }

    return ['removed' => $removed, 'failed' => $failed];
}

/**
 * Prune old pre-update backup files from the backups directory.
 *
 * Keeps only the $keep most recent files matching the pre-update backup
 * naming pattern (pre-update_*.sql, pre-update_*.sql.gz). Nothing has written a
 * pre-update_*.tar.gz since the backup became database-only (SS-1162).
 * Everything older is deleted. Call this after every successful update so
 * backups don't pile up on shared hosting indefinitely.
 *
 * @param int $keep  Number of most-recent backup files to retain (default: 3)
 */
function updater_prune_backups(int $keep = 3): void {
    $dir = UPDATER_BACKUP_DIR;
    if (!is_dir($dir)) return;

    // Collect all backup files matching the pre-update pattern
    $files = array_merge(
        glob("{$dir}/pre-update_*.sql")    ?: [],
        glob("{$dir}/pre-update_*.sql.gz") ?: [],
        glob("{$dir}/pre-update_*.zip")    ?: []
    );

    if (count($files) <= $keep) return;

    // Sort newest-first by modification time
    usort($files, fn($a, $b) => filemtime($b) - filemtime($a));

    // Delete everything beyond the keep threshold
    foreach (array_slice($files, $keep) as $old) {
        @unlink($old);
    }
}


// ─── SKIN REGISTRY CHECK (for dual notification) ───────────────────────────

/**
 * Check the skin registry for updates to skins already installed on this site.
 * New skins are deliberately discovery-only: they belong in the opt-in Skin
 * Gallery and forum announcements, not in the system update notification count.
 * Returns an array with counts and details:
 * ['new_skins' => [...], 'updated_skins' => [...], 'total_notifications' => int]
 */
function updater_check_skin_registry(PDO $pdo, bool $fast = false): array {
    // $fast = true: AJAX path — skip the remote skin registry fetch entirely.
    // The JS reload after a successful check will trigger a full non-fast page load
    // that re-runs this with $fast=false and picks up skin notifications then.
    // 'registry_checked' => false says the empty lists mean "not looked", not
    // "nothing found", so a caller must not save them over a cached result
    // (SS-1511: the dashboard's daily refresh wiped the skin updates cron found).
    if ($fast) {
        return ['new_skins' => [], 'updated_skins' => [], 'total_notifications' => 0,
                'registry_checked' => false];
    }

    // Load the skin registry helper if available
    $registry_file = __DIR__ . '/skin-registry.php';
    if (!file_exists($registry_file)) {
        return ['new_skins' => [], 'updated_skins' => [], 'total_notifications' => 0];
    }
    require_once $registry_file;

    // Fetch this site's feed: stable, plus dev on a dev-track site.
    $remote = skin_registry_fetch_for_site($pdo);
    if (!empty($remote['notice'])) {
        error_log('SnapSmack Updater: skin feed: ' . (string)$remote['notice']);
    }
    if (empty($remote['skins'])) {
        // The warning travels on the early return too (Muse 20485 #3).
        return ['new_skins' => [], 'updated_skins' => [], 'total_notifications' => 0,
                'notice' => (string)($remote['notice'] ?? $remote['error'] ?? '')];
    }

    // Get local skins
    $local = skin_registry_local();

    $new_skins = [];
    $updated_skins = [];

    foreach ($remote['skins'] as $slug => $skin) {
        // Skip development and self-managed mobile infrastructure skins.
        if (($skin['status'] ?? '') === 'development' || !empty($skin['features']['mobile_only'])) continue;

        if (isset($local[$slug]) &&
            isset($skin['version'], $local[$slug]['version']) &&
            // Epoch-aware: see the note in core/skin-registry.php. A
            // re-baselined skin must not read as a downgrade.
            snap_compare_release_versions(
                snap_release_version_with_epoch($skin),
                snap_release_version_with_epoch($local[$slug]),
                '>'
            )
        ) {
            // Installed skin has an update
            $updated_skins[] = [
                'slug'         => $slug,
                'name'         => $skin['name'] ?? $slug,
                'from'         => $local[$slug]['version'],
                'to'           => $skin['version'],
                'download_url' => $skin['download_url'] ?? '',
                'signature'    => $skin['signature']    ?? '',
            ];
        }
    }

    // ── AUTO-REPAIR / AUTO-UPDATE: mode-specific mobile skin ────────────────
    // Longform SMACKTALK sites require TELEGRAM. SMACKONEOUT photoblogs and
    // GRAMOFSMACK carousel blogs require PHOTOGRAM. SMACKTHEMUP has no blog
    // mobile renderer. These infrastructure skins are hidden from the normal
    // gallery, so the updater installs or refreshes only the one this site needs.
    try {
        $site_mode = (string)($pdo->query(
            "SELECT setting_val FROM snap_settings WHERE setting_key = 'site_mode' LIMIT 1"
        )->fetchColumn() ?: 'photoblog');
    } catch (Throwable $e) {
        $site_mode = 'photoblog';
    }
    $mobile_slug = match ($site_mode) {
        'smacktalk'             => 'telegram',
        'photoblog', 'carousel' => 'photogram',
        default                 => '',
    };
    $mobile_dir   = dirname(__DIR__) . '/skins/' . $mobile_slug;
    $mobile_entry = $remote['skins'][$mobile_slug] ?? null;

    $mobile_missing  = $mobile_slug !== '' && !is_dir($mobile_dir);
    $mobile_outdated = $mobile_slug !== '' && !$mobile_missing
        && isset($mobile_entry['version'], $local[$mobile_slug]['version'])
        && snap_compare_release_versions(
            snap_release_version_with_epoch($mobile_entry),
            snap_release_version_with_epoch($local[$mobile_slug]),
            '>'
        );

    if (($mobile_missing || $mobile_outdated) && !empty($mobile_entry['download_url'])) {
        skin_registry_install(
            $mobile_slug,
            $mobile_entry['download_url'],
            $mobile_entry['signature'] ?? '',
            defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : ''
        );
        require_once __DIR__ . '/skin-compile-mobile.php';
        try { snapsmack_compile_mobile_css($pdo, $mobile_slug); } catch (Throwable $e) { /* non-fatal */ }
    }

    return [
        'new_skins' => $new_skins,
        'updated_skins' => $updated_skins,
        'total_notifications' => count($new_skins) + count($updated_skins),
        'notice' => (string)($remote['notice'] ?? ''),
    ];
}


// ─── INTERNAL HELPERS ───────────────────────────────────────────────────────

/**
 * HTTP GET request via cURL or file_get_contents.
 * Returns the response body or false on failure.
 */
function _updater_http_get(string $url, int $timeout = 20, int $attempts = 2): string|false {
    if (function_exists('curl_init')) {
        // $attempts >= 2: gap between retries handles transient DNS/connection hiccups
        // (e.g. servers with flaky outbound HTTPS). For fast/AJAX callers use $attempts=1
        // so the JS retry loop drives retries instead of blocking PHP.
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if ($attempt > 0) sleep(2);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'SnapSmack-Updater/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0.0'),
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($body !== false && $code === 200) return $body;
        }
        return false;
    }

    // Fallback
    $ctx = stream_context_create([
        'http' => [
            'timeout'    => $timeout,
            'user_agent' => 'SnapSmack-Updater/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0.0'),
        ],
    ]);
    return @file_get_contents($url, false, $ctx);
}

// ===== SNAPSMACK EOF =====
