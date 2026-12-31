<?php
/**
 * Live statistics for the SnapSmack skin showcase.
 * Results are cached for one hour so gallery pages do not hammer the demo sites.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the marker above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

$_skin_demo_sites = [
    'portalproject.photoblogs.fyi'     => 'https://portalproject.photoblogs.fyi',
    'baddaywithacamera.ca'              => 'https://baddaywithacamera.ca',
    'unzucked.ca'                     => 'https://unzucked.ca',
    'photowalk.ing'                   => 'https://photowalk.ing',
    'hekeepsdroningon.ca'             => 'https://hekeepsdroningon.ca',
    'pixhellated.ca'                  => 'https://pixhellated.ca',
    'wateronthebrain.ca'              => 'https://wateronthebrain.ca',
    'foundtextures.ca'                => 'https://foundtextures.ca',
    'acolourlesslife.ca'              => 'https://acolourlesslife.ca',
    'foreverphotograph.ing'           => 'https://foreverphotograph.ing',
    'theschoolofhardnocks.ca'         => 'https://theschoolofhardnocks.ca',
    'fauxlaroid.fyi'                  => 'https://fauxlaroid.fyi',
    'lightafterdark.ca'               => 'https://lightafterdark.ca',
    'craptasti.ca'                    => 'https://craptasti.ca',
    'usedcarparts.photoblogs.fyi'     => 'https://usedcarparts.photoblogs.fyi',
    'allinthewrist.photoblogs.fyi'    => 'https://allinthewrist.photoblogs.fyi',
    'curbappeal.photoblogs.fyi'       => 'https://curbappeal.photoblogs.fyi',
    'gg.photoblogs.fyi'               => 'https://gg.photoblogs.fyi',
];

// The homepage fleet total is broader than the skin showcase. Keep the two
// lists separate so adding an operational site does not quietly turn it into
// a skin demo, while both views still use the same public endpoint and cache.
$_skin_fleet_sources = [
    'foundtextures.ca'                 => 'https://foundtextures.ca',
    'acolourlesslife.ca'               => 'https://acolourlesslife.ca',
    'allinthewrist.photoblogs.fyi'     => 'https://allinthewrist.photoblogs.fyi',
    'baddaywithacamera.ca'             => 'https://baddaywithacamera.ca',
    'craptasti.ca'                     => 'https://craptasti.ca',
    'curbappeal.photoblogs.fyi'        => 'https://curbappeal.photoblogs.fyi',
    'dithering.pixhellated.ca'         => 'https://dithering.pixhellated.ca',
    'foreverphotograph.ing'            => 'https://foreverphotograph.ing',
    'hal.photoblogs.fyi'               => 'https://hal.photoblogs.fyi',
    'hekeepsdroningon.ca'              => 'https://hekeepsdroningon.ca',
    'hockneyjoiner.com'                => 'https://hockneyjoiner.com',
    'iswa.ca'                          => 'https://iswa.ca',
    'crapshoot.photoblogs.fyi'         => 'https://crapshoot.photoblogs.fyi',
    'fauxlaroid.fyi'                   => 'https://fauxlaroid.fyi',
    'lightafterdark.ca'                => 'https://lightafterdark.ca',
    'mccormickphotography.com'         => 'https://mccormickphotography.com',
    'photowalk.ing'                    => 'https://photowalk.ing',
    'pixhellated.ca'                   => 'https://pixhellated.ca',
    'squared.pixhellated.ca'           => 'https://squared.pixhellated.ca',
    'someshitifound.photoblogs.fyi'    => 'https://someshitifound.photoblogs.fyi',
    'squaredstraight.ca'               => 'https://squaredstraight.ca',
    'strathmore.pics'                  => 'https://strathmore.pics',
    'swirlybokeh.photoblogs.fyi'       => 'https://swirlybokeh.photoblogs.fyi',
    'portalproject.photoblogs.fyi'     => 'https://portalproject.photoblogs.fyi',
    'theschoolofhardnocks.ca'          => 'https://theschoolofhardnocks.ca',
    'unzucked.ca'                      => 'https://unzucked.ca',
    'usedcarparts.photoblogs.fyi'      => 'https://usedcarparts.photoblogs.fyi',
    'wateronthebrain.ca'               => 'https://wateronthebrain.ca',
    'gg.photoblogs.fyi'                => 'https://gg.photoblogs.fyi',
];

$_skin_stats_sources = array_replace($_skin_fleet_sources, $_skin_demo_sites);

$_skin_demo_stats = [];
$_skin_stats_cache = __DIR__ . '/stats-cache.json';
$_skin_stats_cache_ttl = 3600;
$_skin_retry_delay = 300;

function ss_read_skin_stats_cache(string $path, array $sources): array {
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return [[], []];
    }
    $cached = flock($handle, LOCK_SH) ? ss_decode_skin_stats_cache($handle, $sources) : [[], []];
    fclose($handle);
    return $cached;
}

function ss_decode_skin_stats_cache($handle, array $sources): array {
    $cached = json_decode((string)stream_get_contents($handle), true);
    if (!is_array($cached)) {
        return [[], []];
    }
    $rows = array_filter(array_intersect_key($cached, $sources), 'is_array');
    $mtime = fstat($handle)['mtime'] ?? 0;
    foreach ($rows as &$row) {
        $row['_fetched_at'] ??= $mtime;
    }
    return [$rows, array_intersect_key((array)($cached['_attempted_at'] ?? []), $sources)];
}

// null means an in-place write may work even though replacement is unavailable.
function ss_replace_skin_stats_cache(string $path, array $rows, array $attempts): ?bool {
    $encoded = json_encode($rows + ['_attempted_at' => $attempts], JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return false;
    }
    $temp = @tempnam(dirname($path), 'stats-');
    if ($temp === false) {
        return null;
    }
    if (realpath(dirname($temp)) !== realpath(dirname($path)) || !@chmod($temp, 0644)) {
        @unlink($temp);
        return null;
    }
    $handle = @fopen($temp, 'wb');
    $complete = $handle !== false && @fwrite($handle, $encoded) === strlen($encoded);
    if ($handle !== false) {
        $complete = fclose($handle) && $complete;
    }
    if ($complete && @rename($temp, $path)) {
        return true;
    }
    @unlink($temp);
    return $complete ? null : false;
}

// FTP-managed hosts may allow writes to the old file without directory writes.
// Hold its lock across the read/merge/write so concurrent retries keep each other's rows.
function ss_update_existing_skin_stats_cache(string $path, array $sources, array $rows, array $refreshed, array $failed): array {
    $handle = @fopen($path, 'r+b');
    if ($handle === false) {
        return [$rows, false];
    }
    $written = false;
    if (flock($handle, LOCK_EX)) {
        $previous = stream_get_contents($handle);
        if ($previous !== false && rewind($handle)) {
            [$latest, $attempted] = ss_decode_skin_stats_cache($handle, $sources);
            $rows = array_replace($rows, $latest, $refreshed);
            $attempted = array_diff_key(array_replace($attempted, $failed), $refreshed);
            $encoded = json_encode($rows + ['_attempted_at' => $attempted], JSON_UNESCAPED_SLASHES);
            if ($encoded !== false && rewind($handle)) {
                if (@fwrite($handle, $encoded) === strlen($encoded)) {
                    $written = @ftruncate($handle, strlen($encoded)) && fflush($handle);
                } elseif (rewind($handle) && @fwrite($handle, $previous) === strlen($previous)) {
                    @ftruncate($handle, strlen($previous));
                }
            }
        }
    }
    fclose($handle);
    return [$rows, $written];
}

[$_skin_demo_stats, $_skin_attempted] = ss_read_skin_stats_cache($_skin_stats_cache, $_skin_stats_sources);
$_skin_now = time();
$_skin_refresh_cutoff = $_skin_now - $_skin_stats_cache_ttl;
$_skin_retry_cutoff = $_skin_now - $_skin_retry_delay;
$_skin_pending = [];
foreach ($_skin_stats_sources as $_skin_domain => $_skin_base_url) {
    $_skin_row = $_skin_demo_stats[$_skin_domain] ?? null;
    if ((int)($_skin_row['_fetched_at'] ?? 0) <= $_skin_refresh_cutoff
        && (int)($_skin_attempted[$_skin_domain] ?? 0) <= $_skin_retry_cutoff) {
        $_skin_pending[$_skin_domain] = $_skin_base_url;
    }
}

if ($_skin_pending && function_exists('curl_multi_init')) {
    $_skin_multi = curl_multi_init();
    $_skin_handles = [];
    $_skin_refreshed = [];
    $_skin_failed = [];

    foreach ($_skin_pending as $_skin_domain => $_skin_base_url) {
        $_skin_handle = curl_init($_skin_base_url . '/stats.php?t=' . (int)floor(time() / 900));   // defeat any edge cache: fresh at most every 15 min
        curl_setopt_array($_skin_handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'snapsmack.ca-gallery/1.0',
        ]);
        curl_multi_add_handle($_skin_multi, $_skin_handle);
        $_skin_handles[$_skin_domain] = $_skin_handle;
    }

    do {
        $_skin_status = curl_multi_exec($_skin_multi, $_skin_running);
        if ($_skin_running) {
            curl_multi_select($_skin_multi);
        }
    } while ($_skin_running && $_skin_status === CURLM_OK);

    $_skin_results = [];
    while ($_skin_message = curl_multi_info_read($_skin_multi)) {
        $_skin_results[spl_object_id($_skin_message['handle'])] = $_skin_message['result'];
    }
    foreach ($_skin_handles as $_skin_domain => $_skin_handle) {
        $_skin_body = curl_multi_getcontent($_skin_handle);
        $_skin_code = curl_getinfo($_skin_handle, CURLINFO_HTTP_CODE);
        $_skin_errno = $_skin_results[spl_object_id($_skin_handle)] ?? curl_errno($_skin_handle);
        curl_multi_remove_handle($_skin_multi, $_skin_handle);

        $_skin_failure = 'request failed';
        if ($_skin_errno === CURLE_OK && $_skin_code === 200) {
            $_skin_data = json_decode((string)$_skin_body, true);
            if (is_array($_skin_data) && !isset($_skin_data['error'])) {
                $_skin_refreshed[$_skin_domain] = [
                    'site_name' => $_skin_data['site_name'] ?? '',
                    'posts' => (int)($_skin_data['posts'] ?? 0),
                    'views_30d' => (int)($_skin_data['views_30d'] ?? 0),
                    'unique_30d' => (int)($_skin_data['unique_30d'] ?? 0),
                    'views_all' => (int)($_skin_data['views_all'] ?? 0),
                    'unique_all' => (int)($_skin_data['unique_all'] ?? 0),
                    'version' => $_skin_data['version'] ?? '',
                    'active_since' => $_skin_data['active_since'] ?? null,
                    '_fetched_at' => time(),
                ];
                continue;
            }
            $_skin_failure = json_last_error() === JSON_ERROR_NONE ? 'invalid stats response' : 'malformed JSON';
        }
        $_skin_failed[$_skin_domain] = time();
        error_log("SNAPSMACK gallery stats: {$_skin_domain} {$_skin_failure} (curl {$_skin_errno}, HTTP {$_skin_code})");
    }
    curl_multi_close($_skin_multi);

    $_skin_demo_stats = array_replace($_skin_demo_stats, $_skin_refreshed);
    $_skin_lock = @fopen($_skin_stats_cache . '.lock', 'c');
    $_skin_written = null;
    if ($_skin_lock !== false) {
        if (flock($_skin_lock, LOCK_EX)) {
            [$_skin_latest, $_skin_latest_attempted] = ss_read_skin_stats_cache($_skin_stats_cache, $_skin_stats_sources);
            $_skin_demo_stats = array_replace($_skin_demo_stats, $_skin_latest, $_skin_refreshed);
            $_skin_attempted = array_diff_key(array_replace($_skin_latest_attempted, $_skin_failed), $_skin_refreshed);
            $_skin_written = ss_replace_skin_stats_cache($_skin_stats_cache, $_skin_demo_stats, $_skin_attempted);
        }
        fclose($_skin_lock);
    }
    if ($_skin_written === null) {
        [$_skin_demo_stats, $_skin_written] = ss_update_existing_skin_stats_cache(
            $_skin_stats_cache, $_skin_stats_sources, $_skin_demo_stats, $_skin_refreshed, $_skin_failed
        );
    }
    if (!$_skin_written) {
        error_log('SNAPSMACK gallery stats: could not update the stats cache');
    }
}

foreach ($_skin_demo_stats as &$_skin_entry) {
    unset($_skin_entry['_fetched_at']);
}
unset($_skin_entry);

// ---------------------------------------------------------------------------
// FLEET SUMMARY for the homepage's "IT WORKS" card. SS-1386 round 2.
//
// Summed from the SAME public per-site responses the skin cards use, with the
// same cache. The fleet source list includes operational sites that are not
// skin demos, so the homepage reports the whole fleet rather than the gallery.
//
// WHAT /stats.php ACTUALLY RETURNS, because the card copy asks for more than
// that: site_name, posts, views_30d, unique_30d, views_all, unique_all,
// browsing_time_ms, active_since, version. THERE IS NO photos FIELD. The
// endpoint's 'posts' is COUNT(*) FROM snap_images WHERE img_status =
// 'published' (stats.php:54) -- it IS the photograph count, which is why a
// skin card reading "207 photos" is correct today.
//
// So this exposes SITES and PHOTOS, the two numbers the live feed can
// actually support, and NOT a separate post count. Publishing posts and
// photos as different figures would need a new field on /stats.php and a
// deploy to all 28 sites, and on a SMACKTALK site the two genuinely differ.
// Making one number up, or hard-coding yesterday's hub figures, would put a
// wrong number on the front page and nothing on screen would show it was
// stale.
//
// FAILS SOFT, DELIBERATELY: null when no site reported, so the card renders
// without numbers rather than claiming the fleet holds zero photographs.
$_skin_fleet_summary = null;
$_skin_fleet_sites = 0;
$_skin_fleet_photos = 0;
foreach ($_skin_demo_stats as $_skin_row) {
    if (!is_array($_skin_row)) continue;
    // A reporter with no count is still a site that answered; it contributes
    // to the site tally and nothing to the photographs.
    $_skin_fleet_sites++;
    $_skin_fleet_photos += max(0, (int)($_skin_row['posts'] ?? 0));
}
if ($_skin_fleet_sites > 0 && $_skin_fleet_photos > 0) {
    $_skin_fleet_summary = [
        'sites' => $_skin_fleet_sites,
        'photos' => $_skin_fleet_photos,
    ];
}
unset($_skin_row, $_skin_fleet_sites, $_skin_fleet_photos);

if (!function_exists('ss_skin_card_stats')) {
    function ss_skin_card_stats(string $domain, array $all): string {
        return htmlspecialchars(json_encode($all[$domain] ?? null, JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
    }
}

// ===== SNAPSMACK EOF =====
