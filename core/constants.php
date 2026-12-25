<?php
// Distribution marker is injected only into signed FEDISTRUCTURE packages.
// Load it before updater/runtime decisions; ordinary SnapSmack has no marker.
if (is_file(__DIR__ . '/fedistructure-package.php')) {
    require_once __DIR__ . '/fedistructure-package.php';
}
/**
 * SNAPSMACK - System Constants
 *
 * Defines version strings and system-wide constants. Include this early in
 * the bootstrap chain (e.g., from db.php) to ensure availability throughout
 * the application.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// --- MAINTENANCE LOCK ---
// Checked before security headers and before any DB connection. Must remain
// dependency-free — this runs when files may be mid-extraction.
// SNAPSMACK_IS_UPDATER bypass: smack-update.php defines this constant before
// its first require_once so the updater's own chunk requests are never blocked.
if (PHP_SAPI !== 'cli' && !defined('SNAPSMACK_IS_UPDATER')) {
    $_snap_lock = __DIR__ . '/../data/maintenance.lock';
    if (file_exists($_snap_lock)) {
        $_snap_maint = @json_decode(@file_get_contents($_snap_lock), true) ?? [];
        $_snap_since = (int)($_snap_maint['since'] ?? 0);
        if ($_snap_since > 0 && (time() - $_snap_since) > 300) {
            @unlink($_snap_lock); // safety valve: clear locks stuck > 5 minutes
        } else {
            $_snap_site = htmlspecialchars($_snap_maint['site_name'] ?? 'This site');
            http_response_code(503);
            header('Retry-After: 30');
            header('Content-Type: text/html; charset=utf-8');
            // phpcs:ignore
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
               . '<meta name="viewport" content="width=device-width,initial-scale=1">'
               . '<title>Back Shortly</title>'
               . '<style>'
               . '*{margin:0;padding:0;box-sizing:border-box}'
               . 'html,body{height:100%}'
               . 'body{background:#111;color:#777;font-family:"Courier New",Courier,monospace;'
               . 'display:flex;align-items:center;justify-content:center;text-align:center}'
               . '.wrap{max-width:460px;padding:40px 20px}'
               . '.site{color:#bbb;font-size:1rem;letter-spacing:.12em;text-transform:uppercase;margin-bottom:18px}'
               . '.msg{font-size:.82rem;line-height:1.7}'
               . '</style></head><body>'
               . '<div class="wrap">'
               . '<div class="site">' . $_snap_site . '</div>'
               . '<div class="msg">Back shortly.<br>An update is being applied.</div>'
               . '</div></body></html>';
            exit;
        }
    }
    unset($_snap_lock, $_snap_maint, $_snap_since, $_snap_site);
}

// --- SECURITY HEADERS ---
// Emitted by core/http-security-headers.php, which is required from
// core/skin-manifest.php (loaded below on every request). That indirection is
// deliberate: skin-manifest.php is a SHIPPING file, so header changes reach
// UPGRADED installs even where this constants.php is frozen. SECAUDIT 048
// follow-up (2026-08-15) — do not re-inline header() calls here.

define('SNAPSMACK_VERSION', 'Alpha 0.7.1052D');
define('SNAPSMACK_VERSION_SHORT', '0.7.1052D');
define("SNAPSMACK_VERSION_CODENAME", "HEISENBERG DECOMPENSATOR");

// --- THUMBNAIL DIMENSIONS (single source of truth) ---
// Every display-thumbnail generator reads these so the a_ (aspect) and t_
// (square) derivatives are ONE size library-wide, instead of the old 400/600
// split where the value depended on which code path created the image:
//   core/thumb-generator.php, the inline uploaders in core/image-ingest.php,
//   smack-post-solo.php and smack-swap.php, and backfill-thumbs.php.
// a_ feeds the display wall/grid/archive. The fediverse bakes (p_/f_) and the
// full img_file are SEPARATE and deliberately NOT governed by these.
define('SNAPSMACK_THUMB_SQUARE', 400);        // t_ square centre-crop (px)
define('SNAPSMACK_THUMB_ASPECT_LONG', 900);   // a_ aspect long-side max (px)
define('SNAPSMACK_THUMB_MEDIUM_LONG', 600);  // m_ aspect long-side max (px)
// Grid srcset `sizes`. MEASURED: Codex's SS-1386 browser gate, 30 skins at
// 1920/1440/1024, 0 failures on this value and 396 on the fixed-breakpoint
// string it replaced. Needs loading="lazy", which the image component emits.
// 'auto' removed 2026-11-24: it makes Chromium apply size containment to
// lazy images, locking any grid that sizes rows from the image at 2:1.
// Measured on the live foundtextures archive; see core/image-srcset.php.
define('SNAPSMACK_GRID_IMAGE_SIZES', '100vw');

// Keep the public version helpers available to existing callers. The updater
// loads version-series.php directly so frozen copies of this file cannot keep
// an installed site from comparing a release.
function snap_version_compare(string $v1, string $v2, string $op = '>'): bool {
    require_once __DIR__ . '/version-series.php';
    return snap_compare_release_versions($v1, $v2, $op);
}

function snap_version_with_epoch(array $entry, string $version_key = 'version'): string {
    require_once __DIR__ . '/version-series.php';
    return snap_release_version_with_epoch($entry, $version_key);
}

// --- THE AGE OF A READING ---
// SS-1145. The fleet board printed every spoke's software_version in the same
// monospace whether the hub had heard it four minutes ago or seven weeks ago.
// A failed heartbeat leaves the stored version untouched -- nothing in the
// version column changes -- so a value recorded three releases back reads as
// current. An afternoon went into chasing installs that were never on the
// build the board claimed.
//
// The version string is not the defect. The missing fact is WHEN it was heard.
// This returns that fact as a decision the caller prints:
//
//   known   false when there is no reading to age: never heard from, or a
//           timestamp in the future, which means the clocks disagree and the
//           age cannot be computed. Unknown is never treated as fresh.
//   phrase  the age, in the same words the LAST SEEN column already uses
//   stale   the reading is old enough that it must not be shown as current
//
// $now is a parameter rather than time() so the boundaries can be measured.
function snap_reading_age(int $last_seen_ts, int $now, int $stale_after = 86400): array {
    if ($last_seen_ts <= 0) {
        return ['known' => false, 'phrase' => 'never', 'stale' => true, 'seconds' => 0];
    }
    if ($now < $last_seen_ts) {
        return ['known' => false, 'phrase' => 'clock skew', 'stale' => true, 'seconds' => 0];
    }
    $age = $now - $last_seen_ts;
    if ($age < 60) {
        $phrase = 'just now';
    } elseif ($age < 3600) {
        $phrase = intdiv($age, 60) . 'm ago';
    } elseif ($age < 86400) {
        $phrase = intdiv($age, 3600) . 'h ago';
    } else {
        $phrase = intdiv($age, 86400) . 'd ago';
    }
    return ['known' => true, 'phrase' => $phrase, 'stale' => $age >= $stale_after, 'seconds' => $age];
}

// --- HTTPS DETECTION ---
// Behind Cloudflare Tunnel (and other SSL-terminating reverse proxies),
// $_SERVER['HTTPS'] is always empty because CF connects to the origin over
// plain HTTP. Always use snap_is_https() instead of checking $_SERVER['HTTPS']
// directly so cookies get the Secure flag, canonical URLs are https://, etc.
function snap_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') return true;
    if (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on') return true;
    return false;
}

// --- MOBILE SKIN OVERRIDE ---
// The slug of the skin forced onto mobile devices. This skin is not selectable
// in the admin skin picker — it is served automatically when a phone is detected.
// Empty string = mobile visitors get the active desktop skin.
// Photogram ships in every base release package and is the default mobile skin.
define('SNAPSMACK_MOBILE_SKIN', 'photogram');

/**
 * Detect mobile devices via User-Agent string.
 * Returns true for phones; tablets are treated as desktop.
 */
function snapsmack_is_mobile(): bool {
    // Chromium sends this low-entropy client hint on every request. Respecting
    // an explicit desktop value makes Android's "Desktop site" switch work;
    // the emulated desktop UA otherwise still contains enough Android tokens
    // to be mistaken for the mandatory phone skin.
    $ch_mobile = trim((string)($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? ''));
    if ($ch_mobile === '?0') return false;
    if ($ch_mobile === '?1') return true;

    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    if (empty($ua)) return false;

    // Match common phone tokens. The 'Mobile' token catches most modern phones
    // (iOS Safari, Chrome Mobile, Samsung, etc.). Additional patterns cover
    // older or niche handsets. Tablets (iPad, Android without 'Mobile') are
    // intentionally excluded so they receive the normal desktop skin.
    return (bool) preg_match('/Mobile|iPhone|iPod|Android.*Mobile|webOS|BlackBerry|Opera Mini|IEMobile|Windows Phone/i', $ua);
}

// The phone skin for SMACKTALK essay sites. Named here beside
// SNAPSMACK_MOBILE_SKIN so core reads the one name (SS-1090).
define('SNAPSMACK_ESSAY_MOBILE_SKIN', 'telegram');

/**
 * Which phone skin this site serves, chosen by its content model: TELEGRAM
 * gives SMACKTALK essay sites a reading view, PHOTOGRAM serves photo and
 * carousel sites. The PHOTOGRAM fallback keeps an install usable when
 * TELEGRAM is not installed.
 *
 * SS-1090: MOVED unchanged from index.php, which was the only entry point
 * that applied it; every other entry point used the bare constant, so an
 * essay site served PHOTOGRAM to phones on /collections and collection.php.
 * Every public entry point now asks this one function.
 */
function snapsmack_mobile_skin_for_site(array $settings): string {
    $slug = SNAPSMACK_MOBILE_SKIN;
    if (($settings['site_mode'] ?? 'photoblog') === 'smacktalk'
        && is_dir(dirname(__DIR__) . '/skins/' . SNAPSMACK_ESSAY_MOBILE_SKIN)) {
        $slug = SNAPSMACK_ESSAY_MOBILE_SKIN;
    }
    return $slug;
}

/**
 * The skin that draws this request: the site's phone skin for a phone
 * (snapsmack_is_mobile(), so tablets and a phone's "Desktop site" switch keep
 * the desktop skin), otherwise $active_skin. $phone_shell is the front
 * controller's installed-app flag, which also selects the phone skin.
 */
function snapsmack_visitor_skin(array $settings, string $active_skin, bool $phone_shell = false): string {
    $mobile = snapsmack_mobile_skin_for_site($settings);
    if ((snapsmack_is_mobile() || $phone_shell)
        && $mobile !== ''
        && is_dir(dirname(__DIR__) . '/skins/' . $mobile)) {
        return $mobile;
    }
    return $active_skin;
}

// Skin manifests are declarative JSON and are available everywhere constants
// are loaded. Keeping the loader here prevents individual templates from
// inventing unsafe manifest-loading paths.
require_once __DIR__ . '/skin-manifest.php';

// ===== SNAPSMACK EOF =====
