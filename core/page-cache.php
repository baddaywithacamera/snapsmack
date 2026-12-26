<?php
/**
 * SNAPSMACK - Opt-in anonymous full-page cache
 *
 * Conservative, opt-in (cache_enabled, default '0'). Caches the rendered HTML of
 * heavy public read views for ANONYMOUS visitors only, on plain GET requests
 * with no query string. Logged-in admins and any query-param request bypass
 * entirely, so per-user / dynamic content is never served from cache.
 *
 * What is intentionally NOT cached (would be wrong if frozen): admin pages, any
 * logged-in session, query-param views (?slug/?layout/?category/...), POSTs.
 * Like/comment counts may lag up to cache_ttl — accepted (Sean, spec #6) — and
 * are also flushed by page_cache_purge_all() on publish / comment / like.
 *
 * The public guest comment form submits via JS (no session CSRF token baked into
 * the HTML), so caching the page does not freeze a per-session token.
 *
 * Usage on a public page, immediately after $settings is loaded and AFTER the
 * maintenance gate:  page_cache_serve_or_start($settings);
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

/** Absolute path to the page-cache directory (created on demand). */
function page_cache_dir(): string {
    return dirname(__DIR__) . '/data/cache/pages';
}

/** Cache key → file path for the current request. */
function page_cache_file(array $settings = []): string {
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    // Strip any query string defensively (we only cache no-query requests).
    $uri = strtok($uri, '?');
    $host = $_SERVER['HTTP_HOST'] ?? '';
    // Phone requests can render through a completely different skin
    // (PHOTOGRAM) than desktop requests for the same URL. They must never
    // share a cached HTML document or whichever device arrives first will
    // dictate the skin served to the other until the entry expires.
    $viewport = function_exists('snapsmack_is_mobile') && snapsmack_is_mobile()
        ? 'mobile'
        : 'desktop';
    $key_version = ($settings['site_mode'] ?? '') === 'smacktalk' ? 'html-v3|' : 'html-v2|';
    return page_cache_dir() . '/' . sha1($key_version . $host . '|' . $uri . '|' . $viewport . '|'
        . ($settings['site_mode'] ?? '') . '|' . ($settings['fediverse_enabled'] ?? '0')) . '.html';
}

/**
 * True when this request carries a signed-in or session identity: the PHP
 * session cookie, a live login, or a community member's own cookie. One
 * definition, used by the page cache below and by the response headers.
 */
function page_cache_request_is_personal(): bool {
    // Any session cookie present → treat as a possible logged-in admin.
    if (!empty($_COOKIE[session_name()])) return true;
    // Belt-and-suspenders: a live session with a login.
    if (!empty($_SESSION['user_login'])) return true;
    // A signed-in community member is a logged-in visitor too, authenticated
    // by its own cookie rather than the PHP session. Their page carries
    // per-member state (signed-in comment form, their like, and since SS-1634
    // their request token).
    if (!empty($_COOKIE['ss_community_token'])) return true;
    return false;
}

/**
 * SS-1490 part 1: the cache headers every public page sends, whether or not
 * the site's own page cache is switched on. A personal request (signed in, or
 * carrying a session) is marked private and never stored, so no edge cache can
 * keep a signed-in page or serve one to someone else; every page varies on
 * Cookie, so a cache that honours Vary never gives a signed-in owner the
 * anonymous copy. Anonymous pages get no new lifetime here: how long public
 * pages may be cached is the per-site setting the ticket's part 2 adds, and is
 * not decided yet.
 */
function snapsmack_public_cache_headers(): void {
    if (headers_sent()) return;
    require_once __DIR__ . '/session-store.php';
    snapsmack_vary_on_cookie();
    if (page_cache_request_is_personal()) {
        header('Cache-Control: private, no-store', true);
    }
}

/** Is this request eligible to be served from / written to cache? */
function page_cache_eligible(array $settings): bool {
    if (($settings['cache_enabled'] ?? '0') !== '1') return false;
    // Federation representations never enter the anonymous HTML cache.
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (stripos($accept, 'activity+json') !== false || stripos($accept, 'ld+json') !== false) return false;
    // Dev mode: caching is paused (bypassed entirely) until cache_dev_until, an
    // absolute unix timestamp set from the admin's chosen 5min–1week window.
    // Auto-resumes once the timestamp passes — no need to remember to switch back.
    if ((int)($settings['cache_dev_until'] ?? 0) > time()) return false;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return false;
    // Bypass on a REAL user query string. Note: pretty URLs are internally
    // rewritten to ?name=slug by .htaccess, so QUERY_STRING is non-empty even on
    // cacheable photo pages — we therefore test REQUEST_URI for a literal '?'
    // (absent on rewritten pretty URLs, present on ?layout=/?category=/?id= etc.).
    if (strpos($_SERVER['REQUEST_URI'] ?? '/', '?') !== false) return false;
    // A signed-in or session-bearing request is never stored or served from
    // cache (same three tests as before, now shared with the headers).
    if (page_cache_request_is_personal()) return false;
    return true;
}

/**
 * SS-1911, SS-2141. Two archive choices are printed into the page from a
 * visitor's cookie, and the key does not vary on either: the calendar's
 * starting state (the C button's aria-pressed, SMACK_CONFIG.calendar.open)
 * from smack_archive_calendar, and the T/M layout (the active button,
 * html[data-archive-layout]) from smack_archive_layout. So a page that printed
 * either is not stored from a visitor carrying either cookie, and a copy
 * marked as printing one is not served to such a visitor. Which pages print
 * them is not knowable from the address before the page is drawn (route
 * aliases, an archive home page, portfolio paths), so the page itself says
 * so: a stored copy that printed one gets a marker file beside it. The
 * engines write these cookies on archive loads, so a bypass on the cookie
 * alone would have turned the cache off site-wide for those visitors. One
 * marker covers both: a visitor carrying only the cookie a page does not use
 * is drawn fresh, never served a wrong page. Two gaps remain: a copy cached
 * before this change has no marker until its TTL runs out or the cache is
 * purged (and one stored by an older build may carry the visitor layout that
 * drew it), and a concurrent write for the same address can remove a marker,
 * which shows at worst the owner's defaults.
 */
function page_cache_request_has_archive_choice_cookie(): bool {
    return isset($_COOKIE['smack_archive_calendar']) || isset($_COOKIE['smack_archive_layout']);
}

/** Marker beside a cached page that printed a visitor's archive choice. */
function page_cache_choice_marker(string $file): string {
    return $file . '.choice';
}

/** True when the page being drawn printed a visitor's archive choice. */
function page_cache_page_printed_archive_choice(): bool {
    return function_exists('snapsmack_archive_visitor_choice_printed')
        && snapsmack_archive_visitor_choice_printed();
}

/**
 * True when the response may be stored as an HTML page. A non-HTML 200 served
 * through content negotiation on a cacheable URL -- the ActivityPub actor or
 * object JSON on a profile slug being the one that matters -- must NOT land in
 * the HTML page cache, or a later plain request would be served those bytes.
 * No explicit Content-Type means PHP's default (text/html), which is cacheable.
 */
function page_cache_headers_are_html(array $headers): bool {
    foreach ($headers as $h) {
        if (stripos($h, 'cache-control:') === 0
            && preg_match('/\b(?:private|no-store)\b/i', substr($h, strlen('cache-control:')))) {
            return false;
        }
        if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) {
            return false;
        }
    }
    return true;
}

/**
 * Serve a fresh cached copy if one exists, otherwise start output buffering so
 * the rendered page is written to cache on completion. No-op when ineligible.
 */
function page_cache_serve_or_start(array $settings): void {
    // Every public page calls this, cache on or off, so the headers go here.
    snapsmack_public_cache_headers();
    if (!page_cache_eligible($settings)) return;

    $ttl  = (int)($settings['cache_ttl'] ?? 300);
    if ($ttl < 1) $ttl = 300;
    $file = page_cache_file($settings);

    // Serve a fresh hit -- unless it printed an archive choice and this
    // visitor carries their own (SS-1911, SS-2141): then draw it for them.
    if (is_file($file) && (time() - filemtime($file)) < $ttl
        && !(page_cache_request_has_archive_choice_cookie() && is_file(page_cache_choice_marker($file)))) {
        header('X-SnapSmack-Cache: HIT');
        readfile($file);
        exit;
    }

    // Miss: ensure the dir exists, then buffer and write on flush.
    $dir = page_cache_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
        @file_put_contents($dir . '/.htaccess', "Order deny,allow\nDeny from all\n");
    }
    if (!is_dir($dir) || !is_writable($dir)) return; // can't cache — render normally

    header('X-SnapSmack-Cache: MISS');
    ob_start(function (string $buffer) use ($file) {
        // Only persist successful, non-empty HTML responses.
        // NEVER STORE A PAGE DRAWN WITH A SESSION OPEN (SS-1635). Such a page
        // carries that visitor's session token (the like heart's data-csrf,
        // and the config tag's data-csrf), so a stored copy would hand one
        // visitor's token to everyone after -- whose likes and comments would
        // then be refused, because the token is not theirs. A page with no
        // session is not personal and caches as before.
        // SS-1911, SS-2141: a page that printed this visitor's own archive
        // choice is not stored. One that printed the owner's defaults is
        // stored only after its marker has been written; if the marker
        // cannot be written, the page is not stored at all (Codex review,
        // room 20803).
        $choice = page_cache_page_printed_archive_choice();
        if (strlen($buffer) > 0 && http_response_code() === 200
            && session_status() !== PHP_SESSION_ACTIVE
            && page_cache_headers_are_html(headers_list())
            && !($choice && page_cache_request_has_archive_choice_cookie())) {
            if (!$choice || @touch(page_cache_choice_marker($file))) {
                @file_put_contents($file, $buffer, LOCK_EX);
                if (!$choice) @unlink(page_cache_choice_marker($file));
            }
        }
        return $buffer;
    });
}

/** Flush the entire page cache. Call on publish / comment / like / settings save. */
function page_cache_purge_all(): void {
    $dir = page_cache_dir();
    if (!is_dir($dir)) return;
    foreach (glob($dir . '/*.html') ?: [] as $f) {
        @unlink($f);
    }
    foreach (glob($dir . '/*.html.choice') ?: [] as $f) {
        @unlink($f);
    }
}
// ===== SNAPSMACK EOF =====
