<?php
/**
 * SNAPSMACK - Traffic Stats Logger
 *
 * Lightweight hit tracker included at the top of public-facing controllers
 * (index.php, archive.php, page.php, blog.php). Logs one row per page view
 * to snap_stats. Excludes bots by default. Hashes IPs with a daily rotating
 * salt for same-day unique visitor counting without storing the raw address
 * or creating a persistent visitor identifier.
 *
 * Usage:  require_once __DIR__ . '/core/stats-logger.php';
 *         snapsmack_log_hit($pdo, $settings, [
 *             'page_type' => 'image',
 *             'page_slug' => $img['img_slug'],
 *             'image_id'  => $img['id'],
 *         ]);
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     /**
 * Pseudo-cron: roll up yesterday if not already done.
 * Call once per request from index.php / archive.php after logging the hit.
 * Uses snap_settings key 'stats_last_rollup' to avoid redundant work.
 *
 * @param PDO $pdo
 */
// The beacon token is signed with the per-install salt, and the helper that
// mints that salt lives next door. Required here rather than assumed: nothing
// on a public page render loaded it before, so snapsmack_dwell_token() would
// have returned '' on every page, the engine would have refused to send, and
// Scroll Time would have gone silently to zero fleet-wide -- a worse fault
// than the one SS-1083 reports. require_once is cheap and the salt is
// static-cached after the first read.
require_once __DIR__ . '/secret-store.php';
require_once __DIR__ . '/client-ip.php';   // SS-1437: the real client, not the CDN edge

function snapsmack_maybe_rollup($pdo) {
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    try {
        $last = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'stats_last_rollup' LIMIT 1")->fetchColumn();
        if ($last < $yesterday) {
            snapsmack_rollup_daily($pdo, $yesterday);
            $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('stats_last_rollup', ?)
                           ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
                ->execute([$yesterday]);
        }

        // SS-1136: once per site, give back readers the old bot rule took.
        snapsmack_reclaim_measured_reads($pdo);

        // Once daily, enforce the detailed-record retention window. Daily
        // aggregate counts remain available without retaining visit-level data.
        $today = date('Y-m-d');
        $purge = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'stats_last_purge' LIMIT 1")->fetchColumn();
        if ($purge < $today) {
            $days = (int)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'stats_retention_days' LIMIT 1")->fetchColumn();
            snapsmack_purge_old_stats($pdo, $days ?: 365);
            $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('stats_last_purge', ?)
                           ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
                ->execute([$today]);
        }
    } catch (PDOException $e) {
        // Silently fail — stats are non-critical
    }
}

/**
 * Backfill snap_stats_daily for all dates present in snap_stats but missing
 * from snap_stats_daily. Returns count of dates processed.
 *
 * @param PDO $pdo
 * @return int
 */
function snapsmack_backfill_daily($pdo) {
    $processed = 0;
    try {
        $dates = $pdo->query("
            SELECT DISTINCT DATE(hit_at) AS d
            FROM snap_stats
            WHERE DATE(hit_at) < CURDATE()
              AND DATE(hit_at) NOT IN (SELECT stat_date FROM snap_stats_daily)
            ORDER BY d ASC
        ")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($dates as $date) {
            snapsmack_rollup_daily($pdo, $date);
            $processed++;
        }
        // Update last rollup marker to yesterday
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('stats_last_rollup', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([$yesterday]);
    } catch (PDOException $e) {
        // Silently fail
    }
    return $processed;
}



/**
 * Parse browser and OS from a user-agent string.
 * Intentionally simple — covers the big five browsers and major OSes.
 *
 * @param  string $ua  Raw User-Agent header
 * @return array       ['browser' => string, 'os' => string]
 */
function snapsmack_parse_ua($ua) {
    $browser = 'Other';
    $os      = 'Other';

    // --- BROWSER ---
    if (preg_match('/Edg[e\/]/i', $ua))            $browser = 'Edge';
    elseif (preg_match('/OPR|Opera/i', $ua))        $browser = 'Opera';
    elseif (preg_match('/Vivaldi/i', $ua))           $browser = 'Vivaldi';
    elseif (preg_match('/Brave/i', $ua))             $browser = 'Brave';
    elseif (preg_match('/Firefox/i', $ua))           $browser = 'Firefox';
    elseif (preg_match('/Chrome/i', $ua))            $browser = 'Chrome';
    elseif (preg_match('/Safari/i', $ua))            $browser = 'Safari';
    elseif (preg_match('/MSIE|Trident/i', $ua))      $browser = 'IE';

    // --- OS ---
    if (preg_match('/Windows NT 10/i', $ua))         $os = 'Windows 10+';
    elseif (preg_match('/Windows/i', $ua))            $os = 'Windows';
    elseif (preg_match('/Macintosh|Mac OS/i', $ua))   $os = 'macOS';
    elseif (preg_match('/iPhone/i', $ua))             $os = 'iOS';
    elseif (preg_match('/iPad/i', $ua))               $os = 'iPadOS';
    elseif (preg_match('/Android/i', $ua))            $os = 'Android';
    elseif (preg_match('/Linux/i', $ua))              $os = 'Linux';
    elseif (preg_match('/CrOS/i', $ua))               $os = 'ChromeOS';

    return ['browser' => $browser, 'os' => $os];
}

/**
 * Detect known bot/spider user agents.
 *
 * @param  string $ua  Raw User-Agent header
 * @return bool
 */
function snapsmack_is_bot($ua) {
    $bots = [
        'bot', 'crawl', 'spider', 'slurp', 'wget', 'curl',
        'fetch', 'scraper', 'archive', 'mediapartners',
        'google', 'bing', 'yandex', 'baidu', 'duckduck',
        'facebook', 'twitter', 'linkedin', 'whatsapp',
        'semrush', 'ahrefs', 'mj12bot', 'dotbot',
        'bytespider', 'amazonbot', 'claudebot', 'gptbot',
        'applebot', 'petalbot',
    ];
    $ua_lower = strtolower($ua);
    foreach ($bots as $bot) {
        if (strpos($ua_lower, $bot) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * Extract the hostname from a referrer URL.
 *
 * @param  string|null $ref
 * @return string|null
 */
function snapsmack_referrer_host($ref) {
    if (empty($ref)) return null;
    $host = parse_url($ref, PHP_URL_HOST);
    if (!$host) return null;
    // Strip www.
    return preg_replace('/^www\./i', '', strtolower($host));
}

/**
 * Legacy helper retained for compatibility. New hits do not retain search
 * phrases because a query can contain personal or sensitive information.
 * Works with Google, Bing, DuckDuckGo, Yahoo, Yandex.
 *
 * @param  string|null $ref
 * @return string|null
 */
function snapsmack_extract_search_term($ref) {
    if (empty($ref)) return null;
    $query = parse_url($ref, PHP_URL_QUERY);
    if (!$query) return null;
    parse_str($query, $params);

    // Google, Bing, Yahoo, most engines
    if (!empty($params['q'])) return substr($params['q'], 0, 255);
    // Yandex
    if (!empty($params['text'])) return substr($params['text'], 0, 255);

    return null;
}

/**
 * Hash an IP address with a daily rotating salt for privacy.
 * Same IP on the same day produces the same hash (for uniques counting)
 * but different hashes across days (no long-term tracking).
 *
 * @param  string $ip
 * @return string  64-char hex string (SHA-256)
 */
function snapsmack_hash_ip($ip) {
    $daily_salt = date('Y-m-d') . '::snapsmack-stats';
    return hash('sha256', $ip . $daily_salt);
}

/**
 * Resolve the visitor's country to a 2-letter ISO 3166-1 code.
 *
 * PRIVACY: SnapSmack stats are local-only — we never send a visitor IP to a
 * third-party geolocation API (that would contradict the "visits only, no
 * cross-site tracking" promise). Instead we read a country code the WEBSERVER already
 * resolved locally and exposed as an environment variable / request header.
 *
 * Supported sources, in priority order:
 *   - mod_maxminddb   → set MaxMindDBEnv MM_COUNTRY_CODE <db>/country/iso_code
 *   - mod_geoip       → GEOIP_COUNTRY_CODE (legacy)
 *   - Cloudflare      → CF-IPCountry header (only if a site is ever fronted by CF)
 *
 * Returns an uppercase ISO code (e.g. "CA", "US", "GB") or null if no local
 * resolver is configured. Bogus/reserved codes (XX, T1, etc.) map to null.
 *
 * One-time Apache setup per vhost (Debian/Proxmox boxes):
 *   apt install libapache2-mod-maxminddb mmdb-bin
 *   a2enmod maxminddb && systemctl reload apache2
 *   # in the vhost:
 *   MaxMindDBEnable On
 *   MaxMindDBFile  COUNTRY_DB /usr/share/GeoIP/GeoLite2-Country.mmdb
 *   MaxMindDBEnv   MM_COUNTRY_CODE COUNTRY_DB/country/iso_code
 *   # keep the DB current with the geoipupdate package (weekly cron).
 *   # behind a reverse proxy, enable mod_remoteip first so the real client IP
 *   # is what mod_maxminddb looks up.
 *
 * @return string|null  Uppercase 2-letter ISO country code, or null.
 */
function snapsmack_geoip_country(?string $client_ip = null) {
    $candidates = [
        $_SERVER['MM_COUNTRY_CODE']         ?? null, // mod_maxminddb (preferred)
        $_SERVER['GEOIP_COUNTRY_CODE']      ?? null, // mod_geoip (legacy)
        $_SERVER['HTTP_CF_IPCOUNTRY']       ?? null, // Cloudflare, if ever fronted
        $_SERVER['HTTP_X_GEO_COUNTRY']      ?? null, // generic upstream proxy
    ];

    foreach ($candidates as $code) {
        if (empty($code)) continue;
        $code = strtoupper(trim($code));
        // Valid ISO 3166-1 alpha-2 only; reject reserved/placeholder codes.
        if (preg_match('/^[A-Z]{2}$/', $code)
            && !in_array($code, ['XX', 'T1', 'ZZ', 'A1', 'A2', 'O1'], true)) {
            return $code;
        }
    }

    // Fallback: PHP-side lookup against a LOCAL .mmdb (still no third-party
    // call — the database lives on your box). For servers with no Apache/proxy
    // GeoIP module available (e.g. Debian trixie, which ships php-maxminddb but
    // NOT libapache2-mod-maxminddb). Active only when the maxminddb extension is
    // loaded AND a readable DB is configured via the SNAPSMACK_GEOIP_DB constant
    // (defaults to /usr/share/GeoIP/country.mmdb). Works with GeoLite2 or DB-IP.
    if (class_exists('MaxMind\\Db\\Reader')) {
        $db = defined('SNAPSMACK_GEOIP_DB') ? SNAPSMACK_GEOIP_DB : '/usr/share/GeoIP/country.mmdb';
        if (is_string($db) && is_readable($db)) {
            try {
                // SS-1437. This used to call snapsmack_client_ip(), a SECOND
                // address resolver living in this file. Behind Cloudflare the
                // edge address is a valid PUBLIC address, so that function
                // returned it and never looked at CF-Connecting-IP: every
                // visitor geolocated to wherever the edge was. The caller now
                // passes the address snap_trusted_client_ip() resolved, and
                // the duplicate resolver is gone.
                $ip = $client_ip ?? snap_trusted_client_ip();
                if ($ip !== '' && $ip !== '0.0.0.0') {
                    static $geoip_reader = null;
                    if ($geoip_reader === null) {
                        $geoip_reader = new \MaxMind\Db\Reader($db);
                    }
                    $rec  = $geoip_reader->get($ip);
                    $code = $rec['country']['iso_code']
                        ?? ($rec['registered_country']['iso_code'] ?? null);
                    if (is_string($code)) {
                        $code = strtoupper($code);
                        if (preg_match('/^[A-Z]{2}$/', $code)
                            && !in_array($code, ['XX', 'T1', 'ZZ', 'A1', 'A2', 'O1'], true)) {
                            return $code;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Bad/locked DB or bad IP — fail quiet; stats never break the page.
            }
        }
    }

    return null;
}

/**
 * SS-1437: snapsmack_client_ip() USED TO BE HERE, and it was the second
 * address resolver in the codebase.
 *
 * It trusted REMOTE_ADDR whenever that address was public, and only consulted
 * X-Forwarded-For when it was not. A Cloudflare edge address IS public, so on
 * a site behind Cloudflare it returned the edge every time and never looked at
 * CF-Connecting-IP. Its own comment said X-Forwarded-For is spoofable but this
 * feeds country stats only, so best-effort is acceptable -- true as far as it
 * went, and it meant the stats were quietly wrong rather than dangerous.
 *
 * core/client-ip.php has been the one resolver since SECAUDIT 035. Everything
 * in this file now uses it. There is no replacement function here on purpose:
 * a thin wrapper would be a second name for the same thing and the next person
 * would not know which to call.
 */

/**
 * Count published POSTS and IMAGES for this install, mode-aware.
 *
 * Images always means published Gallery rows. Posts follow the install's actual
 * content model: SMACKONEOUT has one post per standalone/grouped photograph,
 * while GRAMOFSMACK, SMACKTALK and SMACKTHEMUP store posts in snap_posts. Using
 * the SMACKONEOUT image rule on SMACKTALK turns every article photograph into a
 * fake post in dashboard/fleet totals.
 *
 * @param  PDO $pdo
 * @return array  ['posts' => int, 'images' => int]
 */
function snapsmack_content_counts($pdo) {
    $posts = 0; $images = 0;
    try {
        $images = (int)$pdo->query("SELECT COUNT(*) FROM snap_images WHERE img_status = 'published'")->fetchColumn();
        $mode = (string)($pdo->query(
            "SELECT setting_val FROM snap_settings WHERE setting_key = 'site_mode' LIMIT 1"
        )->fetchColumn() ?: 'photoblog');

        if ($mode === 'photoblog') {
            $solo   = (int)$pdo->query("SELECT COUNT(*) FROM snap_images WHERE img_status = 'published' AND post_id IS NULL")->fetchColumn();
            $groups = (int)$pdo->query("SELECT COUNT(DISTINCT post_id) FROM snap_images WHERE img_status = 'published' AND post_id IS NOT NULL")->fetchColumn();
            $posts  = $solo + $groups;
        } else {
            $posts = (int)$pdo->query("SELECT COUNT(*) FROM snap_posts WHERE status = 'published'")->fetchColumn();
        }
    } catch (\Throwable $e) { /* tables may be absent on a very fresh install */ }
    return ['posts' => $posts, 'images' => $images];
}

/** Count live, scheduled and draft content using the install's real post model. */
function snapsmack_content_status_counts($pdo, string $now_local): array {
    $mode = (string)($pdo->query(
        "SELECT setting_val FROM snap_settings WHERE setting_key = 'site_mode' LIMIT 1"
    )->fetchColumn() ?: 'photoblog');

    if ($mode === 'photoblog') {
        $table = 'snap_images';
        $status = 'img_status';
        $date = 'img_date';
    } else {
        $table = 'snap_posts';
        $status = 'status';
        $date = 'created_at';
    }

    $live = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$status}='published' AND {$date} <= ?");
    $live->execute([$now_local]);
    $scheduled = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$status}='published' AND {$date} > ?");
    $scheduled->execute([$now_local]);

    return [
        'published' => (int)$live->fetchColumn(),
        'scheduled' => (int)$scheduled->fetchColumn(),
        'drafts'    => (int)$pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$status}='draft'")->fetchColumn(),
    ];
}

/**
 * Log a single page hit to snap_stats.
 *
 * @param  PDO   $pdo       Database connection
 * @param  array $settings  Site settings (from snap_settings)
 * @param  array $meta      Hit metadata:
 *                            - page_type  (string) image|archive|landing|page|blog|hashtag
 *                            - page_slug  (string|null)
 *                            - image_id   (int|null)
 * @return void
 */
function snapsmack_log_hit($pdo, $settings, $meta = []) {
    // Bail if stats are disabled
    if (($settings['stats_enabled'] ?? '1') !== '1') return 0;

    // Exclude logged-in admin if configured
    if ((string)($settings['stats_exclude_admin'] ?? '1') !== '0') {
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_login'])) {
            return 0;
        }
    }

    $ua       = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $referrer = $_SERVER['HTTP_REFERER'] ?? '';
    // SS-1437, AND THIS IS THE SITE THE TICKET DID NOT NAME. The ticket asked
    // for snapsmack_client_ip() and _reauth_audit() to be pointed at the
    // trusted resolver. This line is neither: it reads REMOTE_ADDR directly
    // and its value is hashed into snap_stats.ip_hash, which is what unique
    // visitors are counted from.
    //
    // Behind Cloudflare every visitor arrives from one of a small set of edge
    // addresses, so every visitor hashed to the same value and the unique
    // count collapsed to roughly the number of edges that served the site
    // that day. Fixing only the two sites named would have corrected the
    // country column and the audit log and left the uniques wrong.
    //
    // $pdo is in scope here, so this is also the call that loads the site's
    // trusted_proxies setting; snap_trusted_proxies() caches it for the rest
    // of the request.
    $ip       = snap_trusted_client_ip($pdo);

    // Skip empty UA (almost always a bot or scanner)
    if (empty($ua)) return 0;

    $is_bot = snapsmack_is_bot($ua) ? 1 : 0;
    $parsed = snapsmack_parse_ua($ua);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO `snap_stats`
                (`hit_at`, `page_type`, `page_slug`, `image_id`,
                 `referrer`, `referrer_host`, `user_agent`,
                 `browser`, `os`, `country`, `ip_hash`,
                 `is_bot`, `search_term`)
            VALUES
                (NOW(), ?, ?, ?,
                 ?, ?, ?,
                 ?, ?, ?, ?,
                 ?, ?)
        ");
        $stmt->execute([
            $meta['page_type'] ?? 'unknown',
            $meta['page_slug'] ?? null,
            $meta['image_id']  ?? null,
            null, // never retain the full referring URL; hostname is sufficient
            snapsmack_referrer_host($referrer),
            null, // parse broad browser/OS, but do not retain the fingerprintable UA
            $parsed['browser'],
            $parsed['os'],
            snapsmack_geoip_country($ip), // local webserver GeoIP env var; null if unconfigured
            snapsmack_hash_ip($ip),
            $is_bot,
            null, // search phrases are not necessary for first-party traffic stats
        ]);
        $hit_id = (int)$pdo->lastInsertId();
        $GLOBALS['snapsmack_hit'] = ['id' => $hit_id, 'page_type' => $meta['page_type'] ?? 'unknown'];
        return $hit_id;
    } catch (PDOException $e) {
        // Silently fail — stats should never break the page
        // Table might not exist yet if migration hasn't run
    }
    return 0;
}

/**
 * Record engaged Scroll Time (ms) against a prior page hit, from the tracker
 * beacon. Set-once, bot-excluded, recent-window-only, and capped — a beacon
 * cannot rewrite old rows or inject absurd durations.
 *
 * @param  PDO $pdo
 * @param  int $hit_id  snap_stats.id returned by snapsmack_log_hit()
 * @param  int $ms      engaged milliseconds reported by the client
 * @return void
 */
function snapsmack_record_dwell($pdo, $hit_id, $ms) {
    $hit_id = (int)$hit_id;
    $ms     = (int)$ms;
    if ($hit_id <= 0 || $ms <= 0) return;
    if ($ms > 1800000) $ms = 1800000; // cap 30 min — above this is noise

    // dwell_ms is guaranteed by the canonical schema sync — NEVER run DDL here.
    // An ALTER TABLE in this per-beacon hot path takes an exclusive metadata lock
    // on snap_stats; a pending exclusive lock queues AHEAD of concurrent hit
    // INSERTs and stalls page-view logging (the "stats stopped incrementing"
    // regression that arrived with the scroll-time beacon). If the column is
    // somehow absent the UPDATE below simply no-ops — hits are never affected.
    try {
        // Keep the MAX engaged time for this hit (humans only, recent window).
        // GREATEST means repeated beacons over a visit converge on the true total
        // instead of freezing at the first (short) tab-away sample.
        //
        // AND IT CANNOT OUTRUN THE CLOCK. SS-1083: the 30-minute cap is not a
        // guard, it is a ceiling, and any caller could reach it instantly. A
        // page cannot have been read for longer than it has existed, so the
        // reported time is clamped to the seconds actually elapsed since the
        // hit was logged, plus 30s of grace for clock skew between the
        // visitor's machine and this one. A hit ten seconds old can no longer
        // carry half an hour of engagement.
        //
        // LEAST, not a refusal: an honest beacon is always under the elapsed
        // time, and clamping an implausible one keeps whatever was plausible
        // about it instead of discarding the row's whole reading.
        $stmt = $pdo->prepare("UPDATE snap_stats
                                  SET dwell_ms = GREATEST(COALESCE(dwell_ms, 0),
                                      LEAST(?, (TIMESTAMPDIFF(SECOND, hit_at, NOW()) + 30) * 1000))
                               WHERE id = ? AND is_bot = 0
                                 AND hit_at >= DATE_SUB(NOW(), INTERVAL 6 HOUR)");
        // BOUND AS INTEGERS, not by the default string binding. The clamp
        // compares the reading against a computed number of milliseconds, and
        // a value bound as text is compared as text -- which is how the first
        // run of the regression saw a 45-second reading clamped UP to the
        // elapsed bound instead of kept. MySQL coerces either way; being
        // explicit is free and the test is only faithful when it does not have
        // to cast on the way past.
        $stmt->bindValue(1, $ms, PDO::PARAM_INT);
        $stmt->bindValue(2, $hit_id, PDO::PARAM_INT);
        $stmt->execute();
    } catch (PDOException $e) { /* never break the beacon */ }
}

/**
 * Sign a hit id so a beacon can only write to the hit it was served for.
 *
 * SS-1083. The dwell route is unauthenticated BY DESIGN -- a beacon has to
 * survive page unload, so it cannot carry a session -- and snap_stats.id is an
 * auto-increment record id that is PUBLISHED to every visitor in data-hit. A
 * caller therefore did not have to guess: it read its own id off the page and
 * could walk its neighbours, setting any recent non-bot hit to the cap.
 *
 * WHAT THIS DOES AND DOES NOT DO, stated plainly because the distinction
 * matters: the token is printed on the page NEXT TO the id, so a visitor who
 * was served the page holds both. It stops one caller writing to ANOTHER
 * caller's hit. It does NOT stop a visitor inflating their OWN hit -- the
 * elapsed-time clamp in snapsmack_record_dwell() is what addresses that, and
 * neither guard is rate limiting.
 *
 * Signed with the per-install salt the download links already use
 * (snap_ensure_download_salt, SECAUDIT 047) rather than a new secret, and
 * domain-separated by a prefix so a dwell token can never be replayed as a
 * download token or the reverse. The same pattern smack-media-proxy.php uses.
 *
 * @return string the hex signature, or '' when there is nothing to sign
 */
function snapsmack_dwell_token(int $hit_id, ?PDO $pdo = null): string {
    if ($hit_id <= 0) return '';
    if (!function_exists('snap_ensure_download_salt')) return '';
    $salt = (string)snap_ensure_download_salt($pdo instanceof PDO ? $pdo : null);
    if ($salt === '') return '';
    return hash_hmac('sha256', "snapsmack-dwell\n" . $hit_id, $salt);
}

/**
 * Does this token belong to this hit?
 *
 * A separate function rather than four lines inside the route, so the decision
 * can be tested directly instead of only through an HTTP request. Compared
 * with hash_equals so the comparison does not leak timing.
 */
function snapsmack_dwell_token_ok(int $hit_id, string $token, ?PDO $pdo = null): bool {
    $expected = snapsmack_dwell_token($hit_id, $pdo);
    if ($expected === '' || $token === '') return false;
    return hash_equals($expected, $token);
}

/**
 * Emit the Scroll Time tracker <script> tag when the current page qualifies:
 * a GRAMOFSMACK landing feed, or a SMACKONEOUT (photoblog) home feed / archive.
 * Reads the hit id stashed by snapsmack_log_hit(). No-ops on any other page/mode,
 * when stats produced no row. Config passes via data-* attributes (no inline
 * JS); the tracker logic lives in assets/js/ss-engine-scrolltime.js.
 *
 * @param  array $settings  site settings (reads $settings['site_mode'])
 * @return void
 */
function snapsmack_scrolltime_tag($settings) {
    static $emitted = false;
    if ($emitted) return;
    $hit = $GLOBALS['snapsmack_hit'] ?? null;
    if (!$hit || empty($hit['id'])) return;

    $mode = $settings['site_mode'] ?? 'photoblog';
    $type = $hit['page_type'] ?? '';
    // Emit on every page that shows a scrollable feed: the carousel (GRAMOFSMACK)
    // landing, and BOTH the photoblog (SMACKONEOUT) home landing feed AND its
    // /archive grid. The home feed logs as page_type 'landing' (index.php:495),
    // so gating photoblog on 'archive' alone left the one page visitors actually
    // scroll — the front feed — with no tracker at all, pinning Scroll Time near
    // zero. The rollup already counts page_type IN ('landing','archive').
    // SMACKTHEMUP shows the same GRAMOFSMACK-family landing feed as carousel, so
    // its landing gets the same scroll tracking (spec §6).
    // SMACKTALK WAS MISSING FROM THIS LIST, so a text-mode site recorded no
    // scroll time on any page at all. Four site modes are valid --
    // core/app-mode.php:20, core/mode-guard.php:132 and install.php:303 all
    // agree on photoblog, carousel, smacktalk, smackthemup -- and only three
    // were here. It was not a conversion stranding; the mode was simply never
    // added, and there is no other route to the tracker: the only callers are
    // core/footer-scripts.php:59, archive.php:935 and
    // core/skin-render-helpers.php:536, all through this one condition.
    //
    // A text-mode site gets the same statistics a photo site does. It is the
    // same question either way -- did a reader stay on the page -- and a long
    // written post is exactly where the answer is worth having.
    //
    // Treated like photoblog rather than like carousel: both its landing feed
    // and its archive are scrollable lists of posts, so both are eligible.
    // AND A SMACKTALK POST IS TRACKED TOO, which is what the paragraph above
    // argued for and the condition did not deliver. A long written post is
    // page_type 'page', and 'page' was not in this list, so the one page on a
    // text site where "did the reader stay" actually means something was the
    // one page with no tracker. SS-1129.
    //
    // COLLECTION ONLY. The reported SCROLL TIME figure does NOT change: every
    // reader still filters page_type IN ('landing','archive') --
    // smack-multisite-stats.php:221 and core/multisite-api.php:1289 and :1291.
    // So this starts WRITING dwell_ms for text posts and reports nothing new,
    // which is deliberate: whether article reading belongs in the same number
    // as feed browsing is Sean's decision (SS-1131), and the data has to exist
    // before he can be shown what the answer would look like.
    //
    // Deliberately NOT extended to photoblog. On a photo site 'page' is a
    // static page, not an article, and nothing has argued for tracking those.
    $ok = (in_array($mode, ['carousel', 'smackthemup'], true) && $type === 'landing')
       || (in_array($mode, ['photoblog', 'smacktalk'], true)
           && ($type === 'landing' || $type === 'archive'))
       || ($mode === 'smacktalk' && $type === 'page');
    if (!$ok) return;

    $emitted = true;

    $ver  = defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '1';
    $base = defined('BASE_URL') ? BASE_URL : '/';
    printf(
        '<script id="ss-scrolltime" src="%sassets/js/ss-engine-scrolltime.js?v=%s" data-hit="%d" data-token="%s" data-endpoint="%sapi.php?route=stats/dwell"></script>' . "\n",
        htmlspecialchars($base, ENT_QUOTES),
        htmlspecialchars((string)$ver, ENT_QUOTES),
        (int)$hit['id'],
        htmlspecialchars(snapsmack_dwell_token((int)$hit['id']), ENT_QUOTES),
        htmlspecialchars($base, ENT_QUOTES)
    );
}

/**
 * Roll up yesterday's raw stats into snap_stats_daily.
 * Called by cron or manually from the stats admin page.
 *
 * @param  PDO    $pdo
 * @param  string $date  YYYY-MM-DD (defaults to yesterday)
 * @return void
 */
function snapsmack_rollup_daily($pdo, $date = null) {
    if (!$date) $date = date('Y-m-d', strtotime('-1 day'));

    // Behaviour first, then count: fetchers that pass the user-agent check
    // are moved to the bot column before the day is totted up.
    snapsmack_reclassify_single_direct($pdo, $date);

    try {
        // One index range per query (idx_hit_at / idx_stats_enriched). The old
        // DATE(hit_at) = ? form scanned the whole table six times per day.
        $from = $date . ' 00:00:00';
        $to   = date('Y-m-d 00:00:00', strtotime($date . ' +1 day'));

        // Views + unique visitors + bot views in one pass over the day
        $agg = $pdo->prepare("
            SELECT SUM(is_bot = 0) AS v, COUNT(DISTINCT IF(is_bot = 0, ip_hash, NULL)) AS u, SUM(is_bot = 1) AS b
            FROM snap_stats WHERE hit_at >= ? AND hit_at < ?
        ");
        $agg->execute([$from, $to]);
        $row = $agg->fetch(PDO::FETCH_ASSOC) ?: [];
        $total_views     = (int)($row['v'] ?? 0);
        $unique_visitors = (int)($row['u'] ?? 0);
        $bot_views       = (int)($row['b'] ?? 0);

        // Top image
        $top_img = $pdo->prepare("
            SELECT image_id, COUNT(*) as cnt FROM snap_stats
            WHERE hit_at >= ? AND hit_at < ? AND is_bot = 0 AND image_id IS NOT NULL
            GROUP BY image_id ORDER BY cnt DESC LIMIT 1
        ");
        $top_img->execute([$from, $to]);
        $top_image = $top_img->fetch(PDO::FETCH_ASSOC);

        // Top referrer
        $top_ref = $pdo->prepare("
            SELECT referrer_host, COUNT(*) as cnt FROM snap_stats
            WHERE hit_at >= ? AND hit_at < ? AND is_bot = 0 AND referrer_host IS NOT NULL
            GROUP BY referrer_host ORDER BY cnt DESC LIMIT 1
        ");
        $top_ref->execute([$from, $to]);
        $top_referrer = $top_ref->fetch(PDO::FETCH_ASSOC);

        // Upsert
        $stmt = $pdo->prepare("
            INSERT INTO snap_stats_daily
                (stat_date, total_views, unique_visitors, bot_views, top_image_id, top_referrer)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                total_views     = VALUES(total_views),
                unique_visitors = VALUES(unique_visitors),
                bot_views       = VALUES(bot_views),
                top_image_id    = VALUES(top_image_id),
                top_referrer    = VALUES(top_referrer)
        ");
        $stmt->execute([
            $date,
            $total_views,
            $unique_visitors,
            $bot_views,
            $top_image['image_id'] ?? null,
            $top_referrer['referrer_host'] ?? null,
        ]);
        return true;
    } catch (PDOException $e) {
        // Silently fail for the page view; SS-1136's recount reads the false
        // and keeps the day to try again rather than marking it done.
        return false;
    }
}

/**
 * Behavioural bot classification (0.7.713D).
 *
 * The user-agent check catches bots that announce themselves. It did not catch
 * the fetcher pools that took the fleet's "human" line from ~6k/day to ~2k/day
 * on 2026-08-29 — not because readers left, but because a pool of scrapers on
 * residential addresses (Brazil 4,747, Mexico 1,796, Turkey, Ukraine… in two
 * weeks on one site) stopped, and it had been counted as people all along.
 * Their shape is unmistakable and it is not a reader's: no referrer, ONE page,
 * never a second hit from that visitor that day. A reader who lands from a
 * bookmark and leaves after one page looks the same, and is miscounted the same
 * way — that is the trade, and the count is kept (bot_views), not lost.
 *
 * Runs on a completed day (the daily salt makes ip_hash a per-day visitor id).
 * Flips is_bot=1 and stamps bot_reason='single-direct' so it is reversible.
 * Returns the number of rows reclassified.
 */
function snapsmack_reclassify_single_direct($pdo, $date) {
    try {
        snapsmack_ensure_bot_reason_column($pdo);
        // Range on hit_at (idx_hit_at), never DATE(hit_at) = ? — that form
        // scans the whole table, and the re-roll runs this for 365 days on
        // 37 sites sharing one DB box.
        $from = $date . ' 00:00:00';
        $to   = date('Y-m-d 00:00:00', strtotime($date . ' +1 day'));
        $stmt = $pdo->prepare("
            UPDATE snap_stats s
            JOIN (
                SELECT ip_hash
                FROM snap_stats
                WHERE hit_at >= ? AND hit_at < ?
                GROUP BY ip_hash
                HAVING COUNT(*) = 1
            ) one ON one.ip_hash = s.ip_hash
            SET s.is_bot = 1, s.bot_reason = 'single-direct'
            WHERE s.hit_at >= ? AND s.hit_at < ? AND s.is_bot = 0 AND s.referrer_host IS NULL
              AND (s.dwell_ms IS NULL OR s.dwell_ms < ?)
        ");
        $stmt->execute([$from, $to, $from, $to, SNAPSMACK_MEASURED_READ_MS]);
        return $stmt->rowCount();
    } catch (PDOException $e) {
        return 0;
    }
}

/**
 * SS-1136: a measured read is a reader. The reading-time beacon is sent by the
 * page's own script, so a visitor who sent SNAPSMACK_MEASURED_READ_MS or more
 * of reading time ran the page in a real browser; the scrapers the rule above
 * was written for run no script and send none. Until 0.7.1055D the rule flipped
 * those readers too, and every Scroll Time reader excludes is_bot = 1, so their
 * reading time left the figure for good. The threshold is the one the Scroll
 * Time readers already use (dwell_ms >= 10000).
 */
if (!defined('SNAPSMACK_MEASURED_READ_MS')) define('SNAPSMACK_MEASURED_READ_MS', 10000);

/**
 * SS-1136, once per site: give back the readers the old rule took, and rebuild
 * the daily rows of the days they were on. Nothing was ever deleted -- the rule
 * only flipped is_bot -- so the rows are still in snap_stats.
 *
 * Runs from snapsmack_maybe_rollup(), so it starts by itself on the first page
 * view after the update, on any host, with no shell. It works through at most
 * $max_dates days per call and records which days are left, so a busy site is
 * never held up and an interrupted run carries on where it stopped. Seven days
 * a call measured about 0.1 s on 110,000 rows (31 took 0.2-0.4 s; room 21582).
 *
 * Safe to run twice: the UPDATE only matches rows still marked single-direct
 * with a measured read, and once the list of days is empty the done marker
 * stops it for good.
 *
 * The oldest day still in snap_stats is left alone: the retention purge cuts
 * it part-way through, so rebuilding its daily row from what is left would
 * lower that day's totals. Today is left to the normal rollup.
 *
 * Returns the number of days rebuilt by this call.
 */
function snapsmack_reclaim_measured_reads($pdo, $max_dates = 7) {
    $get = static function (string $key) use ($pdo) {
        $s = $pdo->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = ? LIMIT 1");
        $s->execute([$key]);
        return $s->fetchColumn();
    };
    $put = static function (string $key, string $val) use ($pdo): void {
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute([$key, $val]);
    };
    try {
        if ((string)$get('stats_measured_reads_reclaimed') !== '') return 0;
        snapsmack_ensure_bot_reason_column($pdo);

        $pending = $get('stats_measured_reads_pending');
        if ($pending === false || $pending === null) {
            // A site with nothing to give back is marked 'none', not a date,
            // so the Traffic Stats page does not announce a rise that is not
            // coming.
            $owed = $pdo->prepare("SELECT COUNT(*) FROM snap_stats WHERE bot_reason = 'single-direct' AND dwell_ms >= ?");
            $owed->execute([SNAPSMACK_MEASURED_READ_MS]);
            if ((int)$owed->fetchColumn() === 0) {
                $put('stats_measured_reads_reclaimed', 'none');
                return 0;
            }
            // First call: list the days before any row is touched, so a run
            // interrupted after the UPDATE still knows which days to rebuild.
            $oldest = (string)$pdo->query("SELECT DATE(MIN(hit_at)) FROM snap_stats")->fetchColumn();
            $dates = $pdo->prepare("
                SELECT DISTINCT DATE(hit_at) FROM snap_stats
                WHERE bot_reason = 'single-direct' AND dwell_ms >= ? AND hit_at < CURDATE()
                ORDER BY 1
            ");
            $dates->execute([SNAPSMACK_MEASURED_READ_MS]);
            $list = array_values(array_filter(
                array_map('strval', $dates->fetchAll(PDO::FETCH_COLUMN)),
                static fn(string $d): bool => $d !== $oldest
            ));
            $put('stats_measured_reads_pending', json_encode($list));
            $pending = json_encode($list);
        }

        // Idempotent: matches nothing once every row is back.
        $pdo->prepare("UPDATE snap_stats SET is_bot = 0, bot_reason = NULL
                       WHERE bot_reason = 'single-direct' AND dwell_ms >= ?")
            ->execute([SNAPSMACK_MEASURED_READ_MS]);

        $list = json_decode((string)$pending, true);
        if (!is_array($list)) $list = [];
        $done = 0;
        while ($list && $done < max(1, (int)$max_dates)) {
            // A day whose recount failed stays on the list and the run stops,
            // so the next page view retries it instead of the site being
            // marked done with a stale daily row (Muse, room 21636).
            if (!snapsmack_rollup_daily($pdo, (string)$list[0])) break;
            array_shift($list);
            $done++;
            $put('stats_measured_reads_pending', json_encode(array_values($list)));
        }
        if (!$list) {
            $put('stats_measured_reads_reclaimed', date('Y-m-d'));
            $pdo->prepare("DELETE FROM snap_settings WHERE setting_key = 'stats_measured_reads_pending'")->execute();
        }
        return $done;
    } catch (PDOException $e) {
        return 0;   // stats are non-critical; the next page view tries again
    }
}

/** Add bot_reason to snap_stats once; harmless when present. */
function snapsmack_ensure_bot_reason_column($pdo) {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("ALTER TABLE snap_stats ADD COLUMN IF NOT EXISTS bot_reason VARCHAR(32) NULL DEFAULT NULL
                    COMMENT 'Why is_bot=1: NULL = user-agent match; single-direct = behavioural (0.7.713D)'");
    } catch (PDOException $e) { /* older server: the UPDATE below will fail softly */ }
}

/**
 * Re-roll every completed day still in the raw table: reclassify, then rebuild
 * its snap_stats_daily row. This is how the history gets cleaned after the
 * behavioural rule lands — nothing is deleted, every day is recounted from the
 * rows that are still there (retention window, default 365 days).
 * Returns [days re-rolled, rows reclassified].
 */
function snapsmack_reroll_all_days($pdo, $max_days = 400, $pace_ms = 150) {
    $days = 0; $rows = 0;
    try {
        $dates = $pdo->query("
            SELECT DISTINCT DATE(hit_at) AS d FROM snap_stats
            WHERE hit_at < CURDATE()
            ORDER BY d DESC LIMIT " . max(1, (int)$max_days)
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($dates as $date) {
            $rows += snapsmack_reclassify_single_direct($pdo, $date);
            snapsmack_rollup_daily($pdo, $date);   // re-runs the rule: finds nothing, cheap
            $days++;
            // Paced: four index-range queries per day, then a breath, so a
            // 365-day re-roll on 37 sites is a background hum on the shared
            // DB box, not a spike. About a minute per site at 365 days.
            if ($pace_ms > 0) usleep($pace_ms * 1000);
        }
    } catch (PDOException $e) { /* partial re-roll is still progress */ }
    return [$days, $rows];
}

/**
 * Purge old stats beyond the retention window.
 *
 * @param  PDO $pdo
 * @param  int $days  Retention period in days
 * @return int        Number of rows deleted
 */
function snapsmack_purge_old_stats($pdo, $days = 365) {
    // PIPEDA-aligned product ceiling: visit-level records never outlive a year.
    $days = max(1, min(365, (int)$days));
    try {
        // Remove legacy high-detail fields immediately. Current releases write
        // these columns as NULL, but older rows may still contain them.
        $pdo->exec("UPDATE snap_stats SET referrer = NULL, user_agent = NULL, search_term = NULL
                    WHERE referrer IS NOT NULL OR user_agent IS NOT NULL OR search_term IS NOT NULL");
        $stmt = $pdo->prepare("DELETE FROM snap_stats WHERE hit_at < DATE_SUB(NOW(), INTERVAL {$days} DAY)");
        $stmt->execute();
        return $stmt->rowCount();
    } catch (PDOException $e) {
        return 0;
    }
}
// ===== SNAPSMACK EOF =====
