<?php
/**
 * SNAPSMACK - each install's own login address (SS-1677).
 *
 * Sean's ruling, 30 November: every install gets its own login address, his
 * included; owners have 30 days to choose one; after that the next login
 * forces the choice. No auto-assigned address and no dead default.
 *
 * WHAT WAS THERE BEFORE, measured at dev 47b33119 (room 12209, Muse 12214):
 * Settings -> LOGIN SLUG saved login_slug and nothing routed it. The only
 * login route is the shared .htaccess rule ^snap-in$, which the updater
 * rewrites verbatim on every update, so a custom value only changed where
 * logout and session expiry REDIRECTED -- to an address that 404'd -- while
 * /snap-in and /snap-in.php kept logging in.
 *
 * SO THE ADDRESS IS ROUTED IN PHP. index.php serves snap-in.php when the
 * request is the chosen address; snap-in.php refuses every other path once a
 * choice exists, by handing the request back to index.php as an ordinary
 * missing page. Nothing per-install is written to .htaccess.
 *
 * "CHOSEN" means login_slug_chosen_at is set by the choose screen. A
 * login_slug value saved through the old Settings field is NOT a choice: it
 * never worked, so until the owner confirms an address, /snap-in stays the
 * login exactly as today, and the old value is offered as a suggestion.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

const SNAPSMACK_LOGIN_DEFAULT = 'snap-in';
const SNAPSMACK_LOGIN_GRACE_DAYS = 30;

/** The settings this feature reads, from the database, tolerating an old install. */
function snapsmack_login_settings(PDO $pdo): array
{
    try {
        $rows = $pdo->query(
            "SELECT setting_key, setting_val FROM snap_settings
             WHERE setting_key IN ('login_slug', 'login_slug_chosen_at', 'login_slug_deadline', 'site_url')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return [];
    }
}

/** 8 to 64 characters: lowercase letters, digits, single hyphens inside. */
function snapsmack_login_slug_shape_ok(string $slug): bool
{
    return preg_match('/^[a-z0-9](?:[a-z0-9]|-(?!-)){6,62}[a-z0-9]$/', $slug) === 1;
}

/** Has the owner confirmed an address on the choose screen? */
function snapsmack_login_slug_chosen(array $settings): bool
{
    $slug = trim((string)($settings['login_slug'] ?? ''), '/');
    return trim((string)($settings['login_slug_chosen_at'] ?? '')) !== ''
        && $slug !== SNAPSMACK_LOGIN_DEFAULT
        && snapsmack_login_slug_shape_ok($slug);
}

/** The address the login answers at right now. */
function snapsmack_login_slug(array $settings): string
{
    return snapsmack_login_slug_chosen($settings)
        ? trim((string)$settings['login_slug'], '/')
        : SNAPSMACK_LOGIN_DEFAULT;
}

/** The install's base path from site_url, always with leading and trailing slash. */
function snapsmack_login_base_path(array $settings): string
{
    $path = (string)(parse_url((string)($settings['site_url'] ?? ''), PHP_URL_PATH) ?? '');
    return '/' . ltrim(rtrim($path, '/') . '/', '/');
}

/** The login's path on this server, e.g. /my-door or /blog/my-door. */
function snapsmack_login_path(array $settings): string
{
    return snapsmack_login_base_path($settings) . snapsmack_login_slug($settings);
}

/** The full address to link to, from a base URL ending in a slash. */
function snapsmack_login_url(array $settings, string $baseUrl): string
{
    return rtrim($baseUrl, '/') . '/' . snapsmack_login_slug($settings);
}

/**
 * SS-1876. Where a page may link or send someone who is NOT logged in.
 *
 * Before a choice the login is the shared /snap-in, which every SNAPSMACK
 * site has and every scanner already knows, so naming it gives nothing away.
 * Once a private address is chosen it is never told to an anonymous visitor
 * -- not in a link, not in a redirect -- so they get the site's home page.
 * Sean, 9 Dec: "if your slug isn't in the code it cripples attackers right
 * out of the gate."
 */
function snapsmack_login_public_href(array $settings): string
{
    return snapsmack_login_slug_chosen($settings)
        ? snapsmack_login_base_path($settings)
        : snapsmack_login_path($settings);
}

/** Is this HTTP request the chosen login address? */
function snapsmack_login_request_is_chosen_address(array $server, array $settings): bool
{
    if (!snapsmack_login_slug_chosen($settings)) return false;
    require_once __DIR__ . '/login-route.php';
    $requested = rtrim(snapsmack_login_requested_path($server), '/');
    return $requested !== '' && $requested === snapsmack_login_path($settings);
}

/**
 * May snap-in.php answer this request? Before a choice: always, as today.
 * After a choice: only through the chosen address -- not /snap-in, not
 * /snap-in.php -- so the old door looks like any other missing page.
 */
function snapsmack_login_entry_allowed(array $server, array $settings): bool
{
    if (!snapsmack_login_slug_chosen($settings)) return true;
    return snapsmack_login_request_is_chosen_address($server, $settings);
}

/** Names the address may never take: routes, files, scanner bait, the old door. */
function snapsmack_login_reserved(): array
{
    return [
        'snap-in', 'tp-admin', 'archive', 'search', 'tag', 'post', 'photo', 'page', 'albums',
        'collections', 'collection', 'blogroll', 'app', 'api', 'rss', 'feed', 'sitemap',
        'diary', 'categories', 'oauth', 'login', 'logout', 'admin', 'administrator',
        'wp-login', 'wp-admin', 'wp-includes', 'xmlrpc', 'phpmyadmin', 'adminer',
        'install', 'setup', 'break-glass', 'password-reset', 'sso', 'fediverse', 'well-known',
    ];
}

/**
 * Why this address cannot be used, or '' when it can. $root is the install
 * directory (for file and folder collisions); $pdo, when given, adds page,
 * post and photograph slug collisions.
 */
function snapsmack_login_slug_problem(string $slug, string $root, ?PDO $pdo = null): string
{
    if (!snapsmack_login_slug_shape_ok($slug)) {
        return 'Use 8 to 64 characters: lowercase letters, numbers and single hyphens, starting and ending with a letter or number.';
    }
    if (in_array($slug, snapsmack_login_reserved(), true)
        || str_starts_with($slug, 'smack-') || str_starts_with($slug, 'snap-')) {
        return 'That address is already used by SNAPSMACK. Pick another.';
    }
    foreach ([$slug, $slug . '.php'] as $name) {
        if (file_exists(rtrim($root, '/\\') . '/' . $name)) return 'A file or folder on this site already has that name. Pick another.';
    }
    if ($pdo !== null) {
        foreach ([['snap_pages', 'slug'], ['snap_posts', 'slug'], ['snap_images', 'img_slug'], ['snap_collections', 'slug']] as [$table, $col]) {
            try {
                $stmt = $pdo->prepare("SELECT 1 FROM {$table} WHERE {$col} = ? LIMIT 1");
                $stmt->execute([$slug]);
                if ($stmt->fetchColumn()) return 'A page, post or photograph already uses that address. Pick another.';
            } catch (Throwable $e) {
                // A table this install does not have cannot collide.
            }
        }
    }
    return '';
}

/**
 * The 30-day deadline as a timestamp, 0 once an address is chosen. Started
 * the first time it is asked for on an install that has not chosen -- the
 * first admin page after this core arrives, on an update or a fresh install.
 */
function snapsmack_login_deadline(PDO $pdo, array $settings, ?int $now = null): int
{
    if (snapsmack_login_slug_chosen($settings)) return 0;
    $deadline = (int)($settings['login_slug_deadline'] ?? 0);
    if ($deadline > 0) return $deadline;
    $deadline = ($now ?? time()) + SNAPSMACK_LOGIN_GRACE_DAYS * 86400;
    try {
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('login_slug_deadline', ?)
                       ON DUPLICATE KEY UPDATE setting_val = setting_val")->execute([(string)$deadline]);
    } catch (Throwable $e) {
        // SQLite fixtures and odd installs: try the portable form, then carry on.
        try {
            $pdo->prepare("INSERT OR IGNORE INTO snap_settings (setting_key, setting_val) VALUES ('login_slug_deadline', ?)")
                ->execute([(string)$deadline]);
        } catch (Throwable $e2) {
        }
    }
    return $deadline;
}

/** Whole days left before the forced choice (0 when due or chosen). */
function snapsmack_login_days_left(int $deadline, ?int $now = null): int
{
    if ($deadline <= 0) return 0;
    return max(0, (int)ceil(($deadline - ($now ?? time())) / 86400));
}

/** Past the deadline with no address chosen: the next login must choose. */
function snapsmack_login_choice_overdue(array $settings, int $deadline, ?int $now = null): bool
{
    return !snapsmack_login_slug_chosen($settings) && $deadline > 0 && ($now ?? time()) >= $deadline;
}

/** Record the owner's choice. The caller has validated it and passed step-up. */
function snapsmack_login_save_choice(PDO $pdo, string $slug, ?int $now = null): void
{
    $stamp = gmdate('Y-m-d H:i:s', $now ?? time());
    foreach (['login_slug' => $slug, 'login_slug_chosen_at' => $stamp] as $key => $value) {
        try {
            $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")->execute([$key, $value]);
        } catch (Throwable $e) {
            $pdo->prepare("INSERT OR REPLACE INTO snap_settings (setting_key, setting_val) VALUES (?, ?)")->execute([$key, $value]);
        }
    }
}

/** The admin Content-Security-Policy, for the login when index.php serves it. */
function snapsmack_login_admin_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    header("Content-Security-Policy: connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'");
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
}
// ===== SNAPSMACK EOF =====
