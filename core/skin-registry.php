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
 * SNAPSMACK - Skin Registry Helper
 *
 * Backend functions for the skin gallery system. Handles fetching the remote
 * skin registry, comparing against locally installed skins, downloading and
 * extracting skin packages, verifying Ed25519 signatures, and removing skins.
 *
 * The remote registry is a JSON file hosted at a configurable URL. Each skin
 * entry includes metadata, a download URL, an optional Ed25519 signature, and
 * a status field (stable / beta / development).
 *
 * Development skins are displayed in the gallery but cannot be installed.
 * This prevents users from grabbing broken or incomplete work.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// --- REGISTRY FORMAT ---
require_once __DIR__ . '/skin-manifest.php';
require_once __DIR__ . '/version-series.php';

// The remote registry JSON must follow this structure:
//
// {
//   "registry_version": 1,
//   "generated": "2026-03-03T12:00:00Z",
//   "skins": {
//     "skin_slug": {
//       "name": "Human-Readable Name",
//       "version": "5.5",
//       "status": "stable",            // stable | beta | development
//       "author": "Author Name",
//       "description": "Short description.",
//       "screenshot": "https://url/to/screenshot.png",
//       "download_url": "https://url/to/skin-slug-5.5.zip",
//       "download_size": 245000,        // bytes (optional)
//       "signature": "hex-ed25519-sig", // optional until signing is live
//       "requires_php": "8.3",
//       "requires_snapsmack": "0.7",
//       "features": {
//         "supports_wall": true,
//         "archive_layouts": ["square", "cropped", "masonry"]
//       }
//     }
//   }
// }

// Default registry URL — can be overridden via snap_settings.skin_registry_url
if (!defined('SKIN_REGISTRY_DEFAULT_URL')) {
    define('SKIN_REGISTRY_DEFAULT_URL', 'https://snapsmack.ca/releases/skins/tracks/registry.json');
}
// The dev skin feed, read only by dev-track (BITCHIN') sites; see skin_registry_feed_urls().
if (!defined('SKIN_REGISTRY_DEV_URL')) {
    define('SKIN_REGISTRY_DEV_URL', 'https://snapsmack.ca/releases/skins/tracks/registry-dev.json');
}
if (!defined('SKIN_REGISTRY_LEGACY_URL')) {
    define('SKIN_REGISTRY_LEGACY_URL', 'https://snapsmack.ca/releases/skins/registry.json');
}

// Where skins live on disk
if (!defined('SKINS_DIR')) define('SKINS_DIR', dirname(__DIR__) . '/skins');

/** Prove that a skin is the unchanged result of a signed registry install. */
function skin_registry_verify_installed_provenance(PDO $pdo, string $slug, ?string &$reason = null): bool {
    $reason = null;
    if (!preg_match('/^[a-z0-9_-]+$/', $slug)) {
        $reason = 'invalid skin identifier';
        return false;
    }
    try {
        $stmt = $pdo->prepare('SELECT file_path, expected_hash FROM snap_file_manifest WHERE skin_id = ?');
        $stmt->execute([$slug]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $reason = 'signed-package integrity records are unavailable';
        return false;
    }
    if (!$rows) {
        $reason = 'no signed-package integrity record exists';
        return false;
    }
    $root = realpath(SKINS_DIR . '/' . $slug);
    $skins_root = realpath(SKINS_DIR);
    $root_normal = $root === false ? '' : rtrim(str_replace('\\', '/', $root), '/');
    $skins_normal = $skins_root === false ? '' : rtrim(str_replace('\\', '/', $skins_root), '/');
    if ($root === false || $skins_root === false || !str_starts_with($root_normal . '/', $skins_normal . '/')) {
        $reason = 'skin directory is missing or outside the skin root';
        return false;
    }

    $expected = [];
    $prefix = 'skins/' . $slug . '/';
    foreach ($rows as $row) {
        $path = str_replace('\\', '/', (string)($row['file_path'] ?? ''));
        $hash = strtolower((string)($row['expected_hash'] ?? ''));
        if (!str_starts_with($path, $prefix) || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
            $reason = 'integrity record contains an invalid path or hash';
            return false;
        }
        $relative = substr($path, strlen($prefix));
        if ($relative === '' || str_contains($relative, "\0") || in_array('..', explode('/', $relative), true)) {
            $reason = 'integrity record escapes the skin package';
            return false;
        }
        $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_link($absolute) || !is_file($absolute)) {
            $reason = 'a signed package file is missing or is a symbolic link';
            return false;
        }
        $real = realpath($absolute);
        $real_normal = $real === false ? '' : str_replace('\\', '/', $real);
        if ($real === false || !str_starts_with($real_normal, $root_normal . '/')) {
            $reason = 'a package file resolves outside the skin directory';
            return false;
        }
        $actual_hash = hash_file('sha256', $absolute);
        if ($actual_hash === false || !hash_equals($hash, strtolower($actual_hash))) {
            $reason = 'a signed package file has changed';
            return false;
        }
        $expected[$real_normal] = true;
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isLink()) {
            $reason = 'skin package contains a symbolic link';
            return false;
        }
        if ($file->isFile() && !isset($expected[str_replace('\\', '/', $file->getRealPath())])) {
            $reason = 'skin package contains a file absent from its signed integrity record';
            return false;
        }
    }
    return true;
}

/**
 * Re-establish a skin's signed-package integrity record from the registry.
 *
 * WHY THIS EXISTS. skin_registry_verify_installed_provenance() above refuses
 * every setting, upload, mode and active-skin change for a skin with no
 * snap_file_manifest rows, and that refusal is right: a directory on disk is
 * not an installed skin. But a site whose rows were never written, or whose
 * rows a prior update deleted, has a skin the owner installed, is looking at,
 * and silently cannot configure. What the owner gets is "that skin cannot be
 * activated: no signed-package integrity record exists" after pressing Save,
 * on a skin that is plainly working on the public page. Sean, on TRUE GRIT:
 * "can't change the font on true grit."
 *
 * The record was unrecoverable because every path that writes it runs inside
 * an install, and the owner had no install to run -- the skin was already
 * there. So the gate was a trap with no door.
 *
 * WHAT RECOVERY IS, AND WHAT IT DELIBERATELY IS NOT. This reinstalls the
 * exact signed package from the registry and lets the ordinary install path
 * write the record, atomically, with its existing rollback. It does NOT hash
 * whatever happens to be in skins/<slug>/ and write that down as trusted.
 * Baselining the disk would turn a tampered file into the reference copy,
 * which is the single thing this record exists to prevent, and it would make
 * the gate decorative. Codex, agreeing the design: "do not baseline arbitrary
 * disk."
 *
 * IF THE REGISTRY DOES NOT CARRY THE SKIN there is nothing to recover from,
 * and this says so instead of inventing a record. A locally developed skin
 * that never came through the registry cannot be given provenance it never
 * had; it has to be packaged and published first.
 *
 * THE OWNER DECIDES. This is called from a visible control, not from page
 * load. The hub informs; the site owner acts. An automatic backfill would be
 * quieter and would also mean any site could acquire provenance it was never
 * granted, without anyone choosing it.
 *
 * Skin settings are untouched: they live in snap_settings, keyed by setting,
 * and nothing here reads or writes that table. The reinstall replaces files.
 *
 * @param string|null $message  Set to what happened, for the owner to read.
 * @return bool True only when provenance verifies AFTER the reinstall.
 */
function skin_registry_recover_provenance(PDO $pdo, string $slug, string $registry_url = '', ?string &$message = null): bool {
    $message = null;

    if (!preg_match('/^[a-z0-9_-]+$/', $slug)) {
        $message = 'Invalid skin identifier. Nothing was changed.';
        return false;
    }

    // Already sound: say so and change nothing. Reinstalling a skin whose
    // record is intact would be a download and a file replacement for no
    // reason, and it would hide a different fault behind a reinstall.
    if (skin_registry_verify_installed_provenance($pdo, $slug, $_already)) {
        $message = 'That skin already has a valid signed-package integrity record. Nothing was changed.';
        return true;
    }

    $before_reason = $_already;
    $manifest_path = SKINS_DIR . '/' . $slug . '/manifest.json';
    $manifest_bytes = @file_get_contents($manifest_path, false, null, 0, 1048577);
    $installed = is_string($manifest_bytes) && strlen($manifest_bytes) <= 1048576
        ? json_decode($manifest_bytes, true) : [];
    $version = (string)($installed['version'] ?? '');
    $epoch = (int)($installed['version_epoch'] ?? 0);
    $feed_settings = skin_registry_site_feed_settings($pdo);

    // FRESH. A cached registry is how a stale version gets reinstalled, and
    // recovery is exactly the moment to be reading the current truth.
    // Recover retains its historical custom-address override. The normal
    // stable gallery ignores that override, and Recover only takes an exact
    // match for the skin that is already on disk.
    if ($registry_url === '' && skin_registry_is_custom_url($feed_settings['skin_registry_url'])) {
        $registry_url = trim($feed_settings['skin_registry_url']);
    }
    $registry = $registry_url === ''
        ? skin_registry_fetch_for_site($pdo, true, true)
        : skin_registry_fetch($registry_url, true);
    if (!empty($registry['error'])) {
        // SS-1264: the fetch error now says what happened and the next step
        // for that cause, so it is passed on rather than replaced with one
        // fixed sentence that blamed reachability for every failure.
        $message = 'The skin registry could not be read, so the signed package is not available right now. '
                 . 'Nothing was changed. ' . (string)$registry['error']
                 . (trim((string)($registry['advice'] ?? '')) === '' ? ' Next step: Report this message on the Community Forum (under Help in the admin menu).' : '');
        return false;
    }

    $entry = skin_registry_recovery_entry($registry, $slug, $version, $epoch);
    // Legacy beta packages may be absent from the stable catalogue. Recovery
    // may use their signed bytes only to repair the version already on disk.
    if ($entry === null && $version !== '' && $registry_url === '' && $feed_settings['update_track'] === 'stable'
        && ($installed['status'] ?? 'stable') !== 'stable' && SKIN_REGISTRY_LEGACY_URL !== SKIN_REGISTRY_DEFAULT_URL) {
        $legacy = skin_registry_fetch(SKIN_REGISTRY_LEGACY_URL, true, false);
        $entry = skin_registry_recovery_entry($legacy, $slug, $version, $epoch);
    }

    if ($entry === null) {
        $message = 'The skin registry does not list a signed package for the installed version of ' . $slug
                 . '. The reason settings are refused is: ' . (string)$before_reason . '. Nothing was changed.';
        return false;
    }
    $download_url = trim((string)($entry['download_url'] ?? ''));
    if ($download_url === '') {
        $message = 'The registry lists ' . $slug . ' with no download URL, so there is no signed package to recover from. Nothing was changed.';
        return false;
    }

    require_once __DIR__ . '/release-pubkey.php';
    $public_key = defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : '';

    $result = skin_registry_install(
        $slug,
        $download_url,
        (string)($entry['signature'] ?? ''),
        $public_key,
        (int)($entry['size'] ?? 0),
        ['version' => $version, 'version_epoch' => $epoch]
    );

    if (empty($result['success'])) {
        $message = 'Recovery failed and nothing was changed: ' . (string)($result['message'] ?? 'the signed package could not be installed.');
        return false;
    }

    skin_registry_clear_cache();

    // Prove it, rather than trusting that the install path did its job. A
    // successful install that still leaves the gate closed is the fault we
    // are repairing, so the only acceptable evidence is the gate opening.
    if (!skin_registry_verify_installed_provenance($pdo, $slug, $after_reason)) {
        $message = 'The signed package was reinstalled but the integrity record still does not verify: '
                 . (string)$after_reason . '. Settings will still be refused. Do not retry; report this.';
        return false;
    }

    $message = 'Recovered. ' . $slug . ' now has a signed-package integrity record from the registry'
             . (isset($entry['version']) && $entry['version'] !== '' ? ' at version ' . (string)$entry['version'] : '')
             . ', and its settings will save again. The previous refusal was: ' . (string)$before_reason . '.';
    return true;
}

/** Find the exact installed version and epoch in a map or an older list. */
function skin_registry_recovery_entry(array $registry, string $slug, string $version, int $epoch): ?array {
    if ($version === '') return null;
    foreach ($registry['skins'] ?? [] as $key => $entry) {
        if (!is_array($entry) || (string)($entry['slug'] ?? $key) !== $slug) continue;
        foreach ([$entry, $entry['stable_offer'] ?? [], $entry['dev_offer'] ?? []] as $offer) {
            if (($offer['version'] ?? null) === $version && (int)($offer['version_epoch'] ?? 0) === $epoch) {
                return $offer;
            }
        }
    }
    return null;
}

/**
 * May this skin be offered on THIS install?
 *
 * A service skin (`features.fedistructure_only`) belongs to a FEDISTRUCTURE
 * product — PHOTOFRI.DAY, APHOTOEVERY.DAY, SMACKCAST. It carries that service's
 * identity, so on an ordinary photo blog it is not a choice, it is clutter that
 * would make somebody's personal site look like somebody else's project.
 *
 * WHY A FLAG AND NOT A FOURTH SITE MODE. A service install is genuinely a
 * different kind of thing, and "make it install mode 4.0" is the tidier idea.
 * But `site_mode` is load-bearing in 32 files and 13 hardcoded three-mode
 * allowlists, including `core/mode-guard.php` and `snap_api_enforce_mode()` —
 * the function that converted a live site to the wrong mode in 0.7.505 — and
 * photofri.day is already installed and running as `photoblog`, so it would
 * need a migration too. Expressing it through `modes[]` does not work either:
 * 12 of 26 shipped skins declare no modes at all, so the gallery filters on
 * what a skin IS rather than what it declares, and a strict modes match would
 * hide half the gallery.
 *
 * So this is the same mechanism Photogram already uses to stay out of the
 * gallery: one feature flag, one filter — but applied in BOTH directions. On an
 * ordinary install the flag hides service skins; on a FEDISTRUCTURE install it
 * hides everything BUT them, so mode 4 shows only its own Onyx skins. That is the
 * whole of "mode 4 sees only Onyx", delivered through the flag rather than a
 * fourth site_mode — which stays off the table precisely because site_mode is
 * load-bearing in the 32 files and three-mode allowlists named above.
 *
 * @param array $manifest  A skin manifest, or a registry entry (same shape).
 */
if (!function_exists('snapsmack_skin_allowed_distribution')) {
function snapsmack_skin_allowed_distribution($manifest): bool {
    if (!is_array($manifest)) return true;
    $is_fedistructure = defined('SNAPSMACK_DISTRIBUTION')
                     && SNAPSMACK_DISTRIBUTION === 'fedistructure';
    $skin_is_service  = !empty($manifest['features']['fedistructure_only']);
    // Ordinary install: every skin EXCEPT a service one.
    if (!$is_fedistructure) return !$skin_is_service;
    // FEDISTRUCTURE (mode 4) install: normally shows ONLY service skins. But if
    // this install ships NO service skin at all, filtering to "service only"
    // would leave the skin picker EMPTY — a site with nothing to choose. In that
    // case fall back to showing the ordinary skins so the picker is never blank.
    // This remains a recovery fallback for incomplete/custom packages. Official
    // FEDISTRUCTURE packages ship ONYX as their service skin.
    if (!snapsmack_any_service_skin_installed()) return true;
    return $skin_is_service;
}
}

/**
 * Does THIS install actually ship a service (fedistructure_only) skin?
 *
 * Used only to keep a FEDISTRUCTURE install's skin picker from going empty when
 * no service skin is present (see snapsmack_skin_allowed_distribution). Scans the
 * installed manifests once per request and caches the answer.
 */
if (!function_exists('snapsmack_any_service_skin_installed')) {
function snapsmack_any_service_skin_installed(): bool {
    static $cached = null;
    if ($cached !== null) return $cached;
    $cached = false;
    foreach (glob(SKINS_DIR . '/*/manifest.json') ?: [] as $mf) {
        $d = json_decode((string)@file_get_contents($mf), true);
        if (is_array($d) && !empty($d['features']['fedistructure_only'])) {
            $cached = true;
            break;
        }
    }
    return $cached;
}
}

/**
 * Filter a slug-keyed list (registry entries or local skins) for THIS install.
 * On an ordinary install this drops the service skins; on a FEDISTRUCTURE install
 * it drops the ordinary blog skins and keeps only the service (Onyx) ones.
 */
if (!function_exists('snapsmack_skins_for_distribution')) {
function snapsmack_skins_for_distribution(array $skins): array {
    foreach ($skins as $slug => $meta) {
        if (!snapsmack_skin_allowed_distribution($meta)) {
            unset($skins[$slug]);
        }
    }
    return $skins;
}
}

/**
 * Sort one failed registry read into what actually happened.
 *
 * SS-1264. Every failure used to read "Could not reach the skin registry",
 * including an HTTP 404, 403 or 500, where the server WAS reached and
 * answered. An owner told the server could not be reached goes and checks the
 * wrong thing. HTTP status first: any status other than 200 means the
 * registry's server answered. Status 0 means no answer, and curl's error
 * number or text says whether it was a timeout, TLS, or a name lookup.
 *
 * @return array{kind: string, http: int}  kind is one of
 *         http, timeout, tls, dns, connect.
 */
function skin_registry_classify_fetch_failure(int $http_code, int $curl_errno, string $err_text): array {
    if ($http_code >= 100 && $http_code !== 200) {
        return ['kind' => 'http', 'http' => $http_code];
    }
    $t = strtolower($err_text);
    if ($curl_errno === 28 || str_contains($t, 'timed out') || str_contains($t, 'timeout')) {
        return ['kind' => 'timeout', 'http' => 0];
    }
    // curl's TLS and certificate error numbers (35 connect, 51/60 peer
    // verification, 53/54 engine, 58/59 client cert and cipher, 64 use-ssl,
    // 66 init, 77 CA file, 80 shutdown, 82/83 CRL and issuer, 90/91 pinned
    // key and cert status, 98 client cert).
    if (in_array($curl_errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91, 98], true)
        || preg_match('/\b(ssl|tls|certificate)\b/', $t) === 1) {
        return ['kind' => 'tls', 'http' => 0];
    }
    if ($curl_errno === 6 || str_contains($t, 'resolve') || str_contains($t, 'getaddrinfo')
        || str_contains($t, 'no such host') || str_contains($t, 'name or service not known')) {
        return ['kind' => 'dns', 'http' => 0];
    }
    return ['kind' => 'connect', 'http' => 0];
}

/**
 * What happened, in plain words, and the next step, for one failed read.
 *
 * @param array|null $fail  From skin_registry_classify_fetch_failure(), or
 *                          ['kind' => 'no_transport'], or null if unknown.
 * @return array{what: string, advice: string}
 */
function skin_registry_describe_fetch_failure(string $url, ?array $fail): array {
    $kind = (string)($fail['kind'] ?? 'unknown');
    $code = (int)($fail['http'] ?? 0);
    $no_conn = 'This server could not connect to the skin registry at ' . $url;
    switch ($kind) {
        case 'http':
            $what = 'The skin registry at ' . $url . ' answered HTTP ' . $code
                  . '. The server was reached, but it did not send the registry.';
            if ($code === 404 || $code === 410) {
                $advice = 'the address is wrong, or the file is not at that address. Check the address above,'
                        . ' then report this message on the Community Forum (under Help in the admin menu).';
            } elseif ($code === 401 || $code === 403) {
                $advice = 'this server may be blocked by the registry\'s host. Contact your web host and give them the address above.';
            } elseif ($code >= 500) {
                $advice = 'the fault is on the registry\'s server, not this site. Report this message on the Community Forum (under Help in the admin menu).';
            } else {
                $advice = 'check the address above, then try again.';
            }
            break;
        case 'timeout':
            $what = $no_conn . ': the request timed out.';
            $advice = 'ask your web host to check this server\'s outbound HTTPS to the address above.';
            break;
        case 'tls':
            $what = $no_conn . ': the secure (TLS) connection failed.';
            $advice = 'ask your web host to check this server\'s outbound HTTPS and its certificate (CA) bundle.';
            break;
        case 'dns':
            $what = $no_conn . ': the host name could not be looked up.';
            $advice = 'ask your web host to check this server\'s DNS and outbound HTTPS.';
            break;
        case 'connect':
            $what = $no_conn . ': no connection could be made.';
            $advice = 'ask your web host to check this server\'s outbound HTTPS, then try again.';
            break;
        case 'no_transport':
            $what = 'This server has no way to request the skin registry at ' . $url
                  . ': curl is not installed and allow_url_fopen is off.';
            $advice = 'ask your web host to enable the PHP curl extension.';
            break;
        default:
            $what = 'The skin registry at ' . $url . ' could not be read.';
            $advice = 'report this message on the Community Forum (under Help in the admin menu).';
    }
    return ['what' => $what, 'advice' => ucfirst($advice)];
}

/**
 * Fetch the remote skin registry JSON.
 *
 * Tries cURL first, falls back to file_get_contents. Returns decoded array
 * on success, or ['error' => 'message'] on failure. Results are cached in
 * the session for 10 minutes to avoid hammering the server on every page load.
 *
 * $force_fresh SKIPS that cache, and every caller that is about to ACT on the
 * registry must pass it. The cache is correct for a page that merely displays
 * what is available; it is wrong for a push. The owner's real sequence is to
 * publish a package in Smack Central and then immediately push it to the
 * fleet, and publishing warms this cache, so a ten-minute-old registry was
 * being used to pick the download URL and signature. Every spoke then
 * reinstalled the PREVIOUS package and reported success, which is SS-1023:
 * the hub says the push worked and the sites stay on the old skin.
 *
 * @param string $registry_url  URL to the registry JSON
 * @param bool   $force_fresh   Ignore the session cache and re-fetch now
 * @return array  Decoded registry or ['error' => '...']
 */
function skin_registry_fetch(string $registry_url, bool $force_fresh = false, bool $fallback_to_default = true): array {

    // Session cache: avoid re-fetching on every page load. ONE KEY PER URL:
    // a dev-track site reads two feeds, and a single shared key made each
    // read overwrite the other's cache.
    $cache_key = skin_registry_cache_key($registry_url);
    $cache_ttl = 600; // 10 minutes

    if (!$force_fresh && isset($_SESSION[$cache_key]) && ($_SESSION[$cache_key]['fetched'] ?? 0) > time() - $cache_ttl) {
        return $_SESSION[$cache_key]['data'];
    }

    // ONE ATTEMPT AT ONE URL, so a second one can be made against the default.
    //
    // WHY A SECOND ATTEMPT EXISTS. pixhellated.ca carried
    // snap_settings.skin_registry_url = https://snapsmack.ca/skins/registry.json,
    // the path from before the registry moved. It 404s. The stored setting
    // overrides the default constant, and the default was already correct, so
    // ONE WRONG ROW stranded the whole site: every skin setting write refused
    // for want of a signed-package integrity record, and the recovery that
    // would have restored it could not read the registry. Sean could not change
    // a font on his own site, and nobody knows how many other sites carry the
    // same row.
    //
    // THE SETTING IS NEVER REWRITTEN. This function has no database handle and
    // acquires none. A self-healing fetch is not permission to edit somebody's
    // configuration behind their back; it reports what it did instead.
    $attempt = static function (string $url, array &$why, ?array &$fail = null): string|false {
        $json = false;
        $fail = null;
        if (!function_exists('curl_init')) {
            $why[] = 'curl is not installed on this server';
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'SnapSmack/' . (SNAPSMACK_VERSION_SHORT ?? '0.7'),
            ]);
            $json = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            $errno = curl_errno($ch);
            if ($code !== 200 || $json === false) {
                $why[] = 'curl reached HTTP ' . (int)$code
                    . ($err !== '' ? ' and reported: ' . $err : ' with no error text');
                $fail = skin_registry_classify_fetch_failure((int)$code, (int)$errno, (string)$err);
                $json = false;
            }
        }
        if ($json === false && !ini_get('allow_url_fopen')) {
            $why[] = 'allow_url_fopen is off, so there was no fallback to try';
            if ($fail === null) $fail = ['kind' => 'no_transport', 'http' => 0];
        }
        if ($json === false && ini_get('allow_url_fopen')) {
            $ctx = stream_context_create(['http' => [
                'timeout' => 15,
                'user_agent' => 'SnapSmack/' . (SNAPSMACK_VERSION_SHORT ?? '0.7'),
            ]]);
            $json = @file_get_contents($url, false, $ctx);
            if ($json === false) {
                $e = error_get_last();
                $why[] = 'the file_get_contents fallback also failed'
                    . (!empty($e['message']) ? ': ' . $e['message'] : '');
                // Only when curl gave no classification, i.e. curl is absent.
                if ($fail === null) {
                    $headers = function_exists('http_get_last_response_headers')
                        ? (http_get_last_response_headers() ?? []) : [];
                    $status = 0;
                    // A redirect leaves one status line per response in the
                    // headers; the LAST one is the answer that counted
                    // (Codex review: a 302 to a missing page is a 404).
                    foreach ((array)$headers as $line) {
                        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $m)) {
                            $status = (int)$m[1];
                        }
                    }
                    if ($status === 0 && preg_match_all('#HTTP/\S+\s+(\d{3})#', (string)($e['message'] ?? ''), $all)) {
                        $m = [1 => end($all[1])];
                        // PHP before 8.4 has no http_get_last_response_headers();
                        // the warning text carries the status line instead.
                        $status = (int)$m[1];
                    }
                    $fail = skin_registry_classify_fetch_failure($status, 0, (string)($e['message'] ?? ''));
                }
            } else {
                $fail = null;
            }
        }
        return $json;
    };

    $why = [];
    $fail = null;
    $json = $attempt($registry_url, $why, $fail);
    $notice = '';
    // Which address actually supplied the body, for the "not a registry" message.
    $source_url = $registry_url;
    $failures = [[$registry_url, $fail]];

    if ($json === false) {
        $default = defined('SKIN_REGISTRY_DEFAULT_URL') ? SKIN_REGISTRY_DEFAULT_URL : '';
        // Only when there is somewhere else to go. Retrying the same URL would
        // just double the wait on an already slow failure.
        // Not for the dev feed: a dev-track site reads the stable feed as well,
        // and skin_registry_fetch_for_site() reports a missing dev feed itself.
        if ($fallback_to_default && $default !== '' && $default !== $registry_url) {
            $configuredWhy = $why;
            $why = [];
            $fallback = $attempt($default, $why, $fail);
            if ($fallback !== false) {
                $json = $fallback;
                $source_url = $default;
                $notice = 'The configured skin registry URL ' . $registry_url
                    . ' could not be read (' . implode('. ', $configuredWhy)
                    . '), so the built-in default ' . $default
                    . ' was used for this request. The stored setting was NOT changed'
                    . ' — correct skin_registry_url in Settings to stop this happening.';
                $why = [];
            } else {
                $why = [
                    'the configured ' . $registry_url . ' failed: ' . implode('. ', $configuredWhy),
                    'and the built-in default ' . $default . ' failed too: ' . implode('. ', $why),
                ];
                $failures[] = [$default, $fail];
            }
        }
    }

    if ($json === false) {
        // The URL is named, because "the skin registry" is not something an
        // owner can go and look at, and a wrong or overridden
        // snap_settings.skin_registry_url is itself one of the causes.
        // SS-1264: and it says WHAT happened -- no connection, or an answer
        // with an HTTP status -- with the next step for that cause. curl's
        // own words follow as details.
        $whats = [];
        $advices = [];
        foreach ($failures as $i => [$u, $f]) {
            $d = skin_registry_describe_fetch_failure($u, $f);
            $whats[] = ($i > 0 ? 'The built-in default was tried as well. ' : '') . $d['what'];
            $advices[] = $d['advice'];
        }
        $advice = implode(' Also: ', array_values(array_unique($advices)));
        return [
            'error' => implode(' ', $whats) . ' Next step: ' . $advice
                . ' Details: ' . ($why === [] ? 'No reason was reported.' : implode('. ', $why) . '.'),
            'advice' => $advice,
        ];
    }

    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['skins'])) {
        $advice = 'Check the address above, then report this message on the Community Forum (under Help in the admin menu).';
        return [
            'error' => 'The skin registry at ' . $source_url . ' answered, but what it sent is not a skin registry'
                . ' (expected JSON with a "skins" key). Next step: ' . $advice,
            'advice' => $advice,
        ];
    }

    // A site quietly working off a different URL than its settings claim is its
    // own kind of lie, so the recovery is reported rather than hidden. Cached
    // with the data, so the notice survives the ten-minute session cache and
    // does not appear only on the first page load after a failure.
    if ($notice !== '') $data['notice'] = $notice;

    // Cache in session
    $_SESSION[$cache_key] = ['fetched' => time(), 'data' => $data];

    return $data;
}

/**
 * Clear the session-cached registry so the next load fetches fresh data.
 */
function skin_registry_clear_cache(): void {
    // Every feed's cache, and the single key older builds used.
    if (!isset($_SESSION) || !is_array($_SESSION)) return;
    foreach (array_keys($_SESSION) as $key) {
        if ($key === 'skin_registry_cache' || str_starts_with((string)$key, 'skin_registry_cache:')) {
            unset($_SESSION[$key]);
        }
    }
}

/** The session cache key for one feed URL. */
function skin_registry_cache_key(string $registry_url): string {
    return 'skin_registry_cache:' . md5($registry_url);
}

// ─── STABLE AND DEV SKIN FEEDS ──────────────────────────────────────────────
//
// A BORING (stable track) site reads releases/skins/tracks/registry.json.
// A BITCHIN' (dev track) site reads that AND registry-dev.json, and
// keeps, per skin, the newer entry it can install. The dev feed holds only dev
// packages, so a stable publish reaches dev sites with no copying, and
// publishing a dev package cannot change what a stable site sees.

/**
 * Is a stored skin_registry_url a deliberate custom feed?
 *
 * install.php writes the stable address into every new site, so a stored value
 * is not by itself a choice. The stable address and the pre-move address
 * (https://snapsmack.ca/skins/registry.json, see skin_registry_fetch) count as
 * "not set"; anything else is the owner's own feed.
 */
function skin_registry_is_custom_url(string $stored): bool {
    $stored = rtrim(trim($stored), '/');
    if ($stored === '') return false;
    $not_custom = [
        rtrim(SKIN_REGISTRY_DEFAULT_URL, '/'),
        rtrim(SKIN_REGISTRY_DEV_URL, '/'),
        rtrim(SKIN_REGISTRY_LEGACY_URL, '/'),
        'https://snapsmack.ca/skins/registry.json',
        'https://snapsmack.ca/releases/skins/registry-dev.json',
    ];
    return !in_array($stored, $not_custom, true);
}

/**
 * The feed URLs a site reads, in order: stable first.
 *
 * Where the caller honours a custom URL, that URL is the only feed, whatever
 * the track. Otherwise a dev-track site reads the stable feed and the dev feed,
 * and every other site the stable feed.
 *
 * CUSTOM URLS ARE NOT EXTENDED (PM ruling, room 20473). Each caller keeps the
 * custom handling it had: the provenance recovery honoured a custom
 * skin_registry_url and still does; the skin gallery, the updater's skin check,
 * the mobile-skin repair and maintenance used the built-in address and still
 * ignore a custom one. They pass $honour_custom = false.
 *
 * @return list<string>
 */
function skin_registry_is_dev_package(string $url): bool {
    $path = rawurldecode((string)parse_url($url, PHP_URL_PATH));
    return preg_match('~/(?:skins/(?:tracks/)?dev/)|-\d+(?:\.\d+){1,2}D\.zip$~i', $path) === 1;
}

function skin_registry_is_stable_entry(array $entry, string $slug = ''): bool {
    $status = strtolower(trim((string)($entry['status'] ?? 'stable')));
    $phone = snap_skin_is_automatic_phone($slug);
    $version = trim((string)($entry['version'] ?? ''));
    return ($status === 'stable' || ($phone && $status === 'beta'))
        && $version !== '' && !preg_match('/D$/i', $version)
        && !skin_registry_is_dev_package((string)($entry['download_url'] ?? ''));
}

function skin_registry_core_compatible(array $entry, string $core_version = ''): bool {
    $needs = trim((string)($entry['requires_snapsmack'] ?? ''));
    if ($core_version === '' && defined('SNAPSMACK_VERSION_SHORT')) $core_version = (string)SNAPSMACK_VERSION_SHORT;
    return $needs === '' || $core_version === '' || !snap_compare_release_versions($needs, $core_version, '>');
}

function skin_registry_filter_stable_skins(array $skins): array {
    return array_filter($skins, static fn($entry, $key): bool => is_array($entry)
        && skin_registry_is_stable_entry($entry, (string)($entry['slug'] ?? $key))
        && skin_registry_core_compatible($entry), ARRAY_FILTER_USE_BOTH);
}

function skin_registry_feed_urls(string $update_track, string $stored_url, bool $honour_custom = true): array {
    if ($honour_custom && skin_registry_is_custom_url($stored_url)) {
        return [trim($stored_url)];
    }
    return $update_track === 'dev'
        ? [SKIN_REGISTRY_DEFAULT_URL, SKIN_REGISTRY_DEV_URL]
        : [SKIN_REGISTRY_DEFAULT_URL];
}

/**
 * May a dev feed entry stand in for the stable one on this site?
 *
 * Whole entries only: the dev entry wins outright or not at all. It must carry
 * a version this core can read and compare, not be status development (which
 * skin_registry_compare() already treats as not installable), and not need a
 * newer core than this one. A dev entry that cannot be installed here must
 * never hide a stable one that can (Muse 20472, PM 20473).
 *
 */
function skin_registry_dev_entry_usable(array $entry, string $core_version = ''): bool {
    $version = trim((string)($entry['version'] ?? ''));
    if ($version === '' || snap_version_parts($version) === null) return false;
    if (($entry['status'] ?? 'stable') === 'development') return false;
    if (trim((string)($entry['download_url'] ?? '')) === '') return false;
    return skin_registry_core_compatible($entry, $core_version);
}

/**
 * Merge the stable and dev feeds for a dev-track site.
 *
 * Per slug, the dev entry replaces the stable one only when it is usable here
 * and strictly newer (epoch-aware, the same comparison the update check uses).
 * A tie keeps the stable entry. A dev-only skin appears only if usable.
 */
function skin_registry_merge_feeds(array $stable, array $dev, string $core_version = ''): array {
    $merged = $stable;
    $skins = is_array($stable['skins'] ?? null) ? $stable['skins'] : [];
    foreach ((is_array($dev['skins'] ?? null) ? $dev['skins'] : []) as $slug => $entry) {
        if (!is_array($entry) || !skin_registry_dev_entry_usable($entry, $core_version)) continue;
        $dev_offer = $entry + ['feed' => 'dev', 'track_label' => 'DEV'];
        $have = $skins[$slug] ?? null;
        $stable_offer = is_array($have)
            ? ($have['stable_offer'] ?? ($have + ['feed' => 'stable', 'track_label' => 'STABLE']))
            : null;
        if (is_array($have) && !snap_compare_release_versions(
                snap_release_version_with_epoch($entry), snap_release_version_with_epoch($have), '>')) {
            $skins[$slug]['stable_offer'] = $stable_offer;
            $skins[$slug]['dev_offer'] = $dev_offer;
            continue;
        }
        $merged_entry = $entry + ['feed' => 'dev', 'dev_offer' => $dev_offer];
        if ($stable_offer !== null) {
            $merged_entry['stable_offer'] = $stable_offer;
        }
        $skins[$slug] = $merged_entry;
    }
    $merged['skins'] = $skins;
    return $merged;
}

/** The site's update_track and stored skin_registry_url. */
function skin_registry_site_feed_settings(?PDO $pdo): array {
    $out = ['update_track' => 'stable', 'skin_registry_url' => ''];
    if (!$pdo) return $out;
    try {
        $rows = $pdo->query("SELECT setting_key, setting_val FROM snap_settings
                             WHERE setting_key IN ('update_track', 'skin_registry_url')")->fetchAll(PDO::FETCH_KEY_PAIR);
        $out['update_track'] = ($rows['update_track'] ?? '') === 'dev' ? 'dev' : 'stable';
        $out['skin_registry_url'] = (string)($rows['skin_registry_url'] ?? '');
    } catch (Throwable $e) {
        // No settings table yet (install): the stable feed is the safe default.
    }
    return $out;
}

/**
 * The skin feed THIS site should use, merged when it reads two.
 *
 * Either feed alone serves if the other cannot be read, with a 'notice' naming
 * the one that failed; it is an error only when nothing could be read.
 *
 * @param bool          $honour_custom  see skin_registry_feed_urls()
 * @param callable|null $fetch  fn(string $url, bool $fresh, bool $fallback): array,
 *                              for tests; defaults to skin_registry_fetch().
 */
function skin_registry_fetch_for_site(?PDO $pdo, bool $force_fresh = false, bool $honour_custom = false, ?callable $fetch = null): array {
    $s = skin_registry_site_feed_settings($pdo);
    return skin_registry_fetch_for_track($s['update_track'], $s['skin_registry_url'], $force_fresh, $honour_custom, $fetch);
}

/**
 * The skin feed for an update track, merged when it reads two.
 *
 * skin_registry_fetch_for_site() asks this with the site's OWN track. The hub
 * asks it once per spoke with THAT spoke's track (PM ruling, room 20481), so a
 * dev-track hub never pushes a dev package to a BORING spoke, and a dev-track
 * spoke is offered the dev package. Any track other than 'dev', including a
 * missing or unknown one, reads the stable feed.
 */
function skin_registry_fetch_for_track(string $update_track, string $stored_url, bool $force_fresh = false,
                                       bool $honour_custom = false, ?callable $fetch = null): array {
    $fetch ??= static fn(string $url, bool $fresh, bool $fallback): array => skin_registry_fetch($url, $fresh, $fallback);
    $track = $update_track === 'dev' ? 'dev' : 'stable';
    $urls = skin_registry_feed_urls($track, $stored_url, $honour_custom);
    // Private registries keep their previous entries and fallback behaviour.
    if ($honour_custom && skin_registry_is_custom_url($stored_url)) {
        return $fetch($urls[0], $force_fresh, true);
    }
    if ($track !== 'dev') {
        // A built-in stable site reads only the stable feed.
        $res = $fetch($urls[0], $force_fresh, false);
        if (isset($res['skins']) && is_array($res['skins'])) {
            $res['skins'] = skin_registry_filter_stable_skins($res['skins']);
        }
        return $res;
    }
    [$stable_url, $dev_url] = $urls;
    $stable = $fetch($stable_url, $force_fresh, false);
    $dev    = $fetch($dev_url, $force_fresh, false);
    if (is_array($stable['skins'] ?? null)) {
        $stable['skins'] = skin_registry_filter_stable_skins($stable['skins']);
    }
    $stable_ok = empty($stable['error']) && is_array($stable['skins'] ?? null);
    $dev_ok    = empty($dev['error']) && is_array($dev['skins'] ?? null);
    if (!$stable_ok && !$dev_ok) {
        $advice = implode(' ', array_values(array_unique(array_filter([
            trim((string)($stable['advice'] ?? '')), trim((string)($dev['advice'] ?? '')),
        ]))));
        return ['error' => 'Neither skin feed could be read. Stable: ' . (string)($stable['error'] ?? 'no skins')
            . ' Dev: ' . (string)($dev['error'] ?? 'no skins'), 'advice' => $advice];
    }
    if (!$dev_ok) {
        $stable['notice'] = trim((string)($stable['notice'] ?? '') . ' The dev skin feed ' . $dev_url
            . ' could not be read (' . (string)($dev['error'] ?? 'no skins') . '), so only stable skins are offered.');
        return $stable;
    }
    if (!$stable_ok) {
        $only = skin_registry_merge_feeds(['skins' => []], $dev);
        $only['notice'] = 'The stable skin feed ' . $stable_url . ' could not be read ('
            . (string)($stable['error'] ?? 'no skins') . '), so only dev skins are offered.';
        return $only;
    }
    return skin_registry_merge_feeds($stable, $dev);
}

/**
 * Scan installed skins and return their manifest metadata.
 *
 * Returns an associative array keyed by skin slug. Each entry contains the
 * manifest's top-level fields (name, version, status, author, etc.) without
 * the full options tree.
 *
 * @return array  ['slug' => ['name'=>..., 'version'=>..., 'status'=>...], ...]
 */
/**
 * Legacy no-op retained temporarily for callers from pre-JSON development
 * builds. It does not execute or parse PHP manifests.
 */
function snapsmack_load_legacy_manifest_disabled(string $path): array {
    if (!file_exists($path)) return [];
    try {
        $m = [];
        return is_array($m) ? $m : [];
    } catch (\Throwable $e) {
        error_log("SnapSmack: failed to load manifest {$path} — " . $e->getMessage());
        return [];
    }
}

function skin_registry_local(): array {
    $installed = [];
    $dirs = array_filter(glob(SKINS_DIR . '/*'), 'is_dir');

    foreach ($dirs as $dir) {
        $slug = basename($dir);
        $manifest_path = $dir . '/manifest.json';

        $manifest = snapsmack_load_manifest($manifest_path);
        if (!$manifest) continue;

        $installed[$slug] = [
            'name'        => $manifest['name'] ?? ucfirst($slug),
            'version'     => $manifest['version'] ?? '0.0',
            // THE INSTALLED SIDE OF THE EPOCH. This array is an allowlist, so
            // the field had to be named here or snap_release_version_with_epoch() saw
            // nothing and compared a re-baselined install as epoch 0 -- which
            // offered an already-installed 0.7.31 over and over. Both readers
            // of this array compare that way: skin_registry_compare() below,
            // and the skin notifications in core/updater.php.
            'version_epoch' => (int)($manifest['version_epoch'] ?? 0),
            'status'      => $manifest['status'] ?? 'stable',
            'author'      => $manifest['author'] ?? 'Unknown',
            'description' => $manifest['description'] ?? '',
            'features'    => $manifest['features'] ?? [],
            'has_variants' => !empty($manifest['variants']),
        ];
    }

    return $installed;
}

/**
 * Compare remote registry against locally installed skins.
 *
 * Returns each remote skin enriched with:
 *   'installed'       => bool
 *   'local_version'   => string|null
 *   'update_available' => bool
 *   'installable'     => bool  (false if status === 'development')
 *
 * @param array $registry   Decoded registry JSON
 * @param array $local      Output of skin_registry_local()
 * @return array  Enriched skin list keyed by slug
 */
function skin_registry_compare(array $registry, array $local, string $update_track = 'stable'): array {
    $result = [];
    $skins = $registry['skins'] ?? [];

    foreach ($skins as $slug => $remote) {
        if (!is_array($remote)) continue;
        if (!skin_registry_core_compatible($remote)
            || ($update_track !== 'dev' && !skin_registry_is_stable_entry($remote, (string)$slug))) {
            continue;
        }
        $is_installed = isset($local[$slug]);
        $local_ver    = $local[$slug]['version'] ?? null;
        // THE EPOCH, or a re-baselined skin never reaches a site that holds the
        // old bigger number. IMPACT PRINTER 2.1.30 -> 0.7.31 is NEWER only
        // because the remote entry declares version_epoch 1; compared as plain
        // semver it reads as a downgrade and the site stays behind for ever
        // with nobody told. snap_release_version_with_epoch() adds nothing when there
        // is no epoch, so every skin published before the re-baseline behaves
        // exactly as it did.
        $remote_cmp   = snap_release_version_with_epoch($remote);
        $local_cmp    = snap_release_version_with_epoch($local[$slug] ?? []);

        $result[$slug] = array_merge($remote, [
            'installed'        => $is_installed,
            'local_version'    => $local_ver,
            'update_available' => $is_installed && snap_compare_release_versions($remote_cmp, $local_cmp, '>'),
            'installable'      => ($remote['status'] ?? 'stable') !== 'development',
        ]);
    }

    return $result;
}

/**
 * Is a site's copy of a skin older than the registry's? The hub's version of
 * skin_registry_compare(), for the multisite pushes and the fleet skin board.
 *
 * THE SAME EPOCH RULE, IN THE OTHER PLACE IT WAS NEEDED. 8faa5eab made the
 * per-site Skin Updates screen read version_epoch, but the multisite bulk
 * push, the "only stale" push and the fleet board kept comparing bare
 * numbers. RATIONAL GEO 2.1.46 -> 0.7.47 (epoch 1) therefore read as a
 * downgrade on the hub, every spoke still on 2.1.46 was reported "already
 * current", and the owner was told the push had worked when nothing had been
 * sent. This keeps one comparison for every caller.
 *
 * $reported is what the spoke's heartbeat said: "1:0.7.47" from a core that
 * reports its epoch, a bare "2.1.46" from an older one. A bare number is epoch
 * 0, which is what every release before the re-baseline was. A spoke already
 * on the re-baselined skin but running an older core reports "0.7.47" with no
 * epoch and is re-sent the same package: the error falls toward doing the work
 * (and the post-install check confirms it), never toward a false "current".
 *
 * @return bool|null  null when either side has no version to compare.
 */
function skin_fleet_is_behind(array $registry_entry, string $reported): ?bool {
    $reported = trim($reported);
    if (trim((string)($registry_entry['version'] ?? '')) === '' || $reported === '') {
        return null;
    }
    return snap_compare_release_versions(
        snap_release_version_with_epoch($registry_entry), $reported, '>');
}

/**
 * Did one pushed skin really land? The SS-1023 check, made epoch-aware.
 *
 * $sr is one entry of a spoke's reinstall-all results. $pkg is the package
 * the HUB sent for that skin: its version and epoch are what the result is
 * judged against. The spoke's echoed version_requested is NOT trusted (Codex,
 * room 11713): a reply echoing 0.7.46/0.7.46 for a 0.7.47 push matched
 * itself and passed.
 *
 *   verified          the version and, where one was asked for, the epoch match
 *   stale             the site is on a different version or epoch
 *   unverified        the site did not say which version it ended up on
 *   epoch_unconfirmed the version matches but the site did not report the
 *                     epoch an epoch-bearing push asked for (an older core).
 *                     Equal bare numbers are ambiguous after a re-baseline,
 *                     so this is NOT verified (room 11705).
 *
 * @return array{state:string, label:string}
 */
function skin_fleet_verify_result(array $sr, array $pkg): array {
    $slug = (string)($pkg['skin_slug'] ?? $sr['skin'] ?? '?');
    $want = trim((string)($pkg['version'] ?? ''));
    $want_epoch = (int)($pkg['version_epoch'] ?? 0);
    $got  = trim((string)($sr['version_installed'] ?? ''));
    if ($want === '' || $got === '') {
        return ['state' => 'unverified', 'label' => $slug];
    }
    if ($want !== $got) {
        return ['state' => 'stale', 'label' => $slug . ' wanted ' . $want . ', has ' . $got];
    }
    if ($want_epoch > 0) {
        if (!array_key_exists('epoch_installed', $sr)) {
            return ['state' => 'epoch_unconfirmed', 'label' => $slug . ' v' . $got];
        }
        $got_epoch = (int)$sr['epoch_installed'];
        if ($got_epoch !== $want_epoch) {
            return ['state' => 'stale', 'label' => $slug . ' wanted ' . $want_epoch . ':' . $want
                . ', has ' . $got_epoch . ':' . $got];
        }
    }
    return ['state' => 'verified', 'label' => $slug . ' v' . $got];
}

/**
 * Judge a whole reinstall-all reply against the packages the hub sent.
 *
 * Each HUB package must be answered by exactly one successful result for its
 * own slug (Codex, room 11713). A reply row for a slug the hub did not send,
 * a second row for the same slug, or a package with no successful row cannot
 * stand in for a verified install. Failed rows (ok=false) are the spoke's
 * failed count and are reported there, not here.
 *
 * @return array{verified:list<string>, stale:list<string>, unverified:list<string>, epoch_unconfirmed:list<string>}
 */
function skin_fleet_verify_push(array $packages, array $results): array {
    $out = ['verified' => [], 'stale' => [], 'unverified' => [], 'epoch_unconfirmed' => []];
    $sent = [];
    foreach ($packages as $pkg) {
        if (is_array($pkg) && ($pkg['skin_slug'] ?? '') !== '') $sent[(string)$pkg['skin_slug']] = $pkg;
    }
    $rows = [];   // slug => successful rows
    $failed = []; // slug => true when a failed row came back
    foreach ($results as $sr) {
        if (!is_array($sr)) continue;
        $slug = (string)($sr['skin'] ?? '');
        if (!isset($sent[$slug])) {
            $out['unverified'][] = ($slug !== '' ? $slug : '?') . ' (a reply for a skin this push did not send)';
            continue;
        }
        if (empty($sr['ok'])) { $failed[$slug] = true; continue; }
        $rows[$slug][] = $sr;
    }
    foreach ($sent as $slug => $pkg) {
        $got = $rows[$slug] ?? [];
        if (count($got) > 1) {
            $out['unverified'][] = $slug . ' (the site answered for it more than once)';
            continue;
        }
        if (!$got) {
            if (empty($failed[$slug])) $out['unverified'][] = $slug . ' (no result came back for it)';
            continue;
        }
        $check = skin_fleet_verify_result($got[0], $pkg);
        $out[$check['state']][] = $check['label'];
    }
    return $out;
}

/**
 * Which registry release is this package? For the single-skin push, whose
 * forms post a slug and a download URL but (mostly) no version.
 *
 * The answer is the registry entry for $slug whose download_url is exactly
 * $download_url -- so it is right for the package actually being sent even
 * when the session copy of the registry is stale (SS-1023). The session copy
 * is tried first; on a miss the registry is fetched fresh once. null means
 * the hub cannot say which version the push is for, and the caller must then
 * report the result as NOT VERIFIED rather than done (room 11717).
 *
 * @return array{skin_slug:string, version:string, version_epoch:int}|null
 */
function skin_registry_package_for_push(string $slug, string $download_url, string $registry_url): ?array {
    foreach ([false, true] as $fresh) {
        $reg   = skin_registry_fetch($registry_url, $fresh);
        $entry = $reg['skins'][$slug] ?? null;
        if (is_array($entry) && (string)($entry['download_url'] ?? '') === $download_url
            && trim((string)($entry['version'] ?? '')) !== '') {
            return [
                'skin_slug'     => $slug,
                'version'       => trim((string)$entry['version']),
                'version_epoch' => (int)($entry['version_epoch'] ?? 0),
            ];
        }
    }
    return null;
}

/** "1:0.7.47" -> "0.7.47" for showing to people; the epoch is an internal ordering mark. */
function skin_fleet_version_label(string $reported): string {
    $reported = trim($reported);
    return preg_match('/^\d+:(.+)$/', $reported, $m) ? $m[1] : $reported;
}

/**
 * Download and install a skin from the registry.
 *
 * Downloads the zip, optionally verifies the Ed25519 signature, extracts to
 * the skins directory, and validates that a manifest.json exists inside.
 *
 * @param string $slug         Skin slug (becomes the directory name)
 * @param string $download_url URL to the skin zip
 * @param string $signature    Hex-encoded Ed25519 signature (empty = skip verify)
 * @param string $public_key   Hex-encoded Ed25519 public key (from settings)
 * @return array  ['success' => bool, 'message' => string]
 */
function snapsmack_skin_zip_safety_findings(ZipArchive $zip): array {
    $findings=[];$total=0;
    for($i=0;$i<$zip->numFiles;$i++){
        $stat=$zip->statIndex($i);$entry=str_replace('\\','/',(string)($stat['name']??''));$parts=explode('/',$entry);
        $size=(int)($stat['size']??0);$total+=$size;
        if($entry===''||str_contains($entry,"\0")||str_starts_with($entry,'/')||preg_match('/^[a-zA-Z]:\//',$entry)||in_array('..',$parts,true))$findings[]="unsafe path: {$entry}";
        if($size>5000000)$findings[]="oversized file: {$entry}";
        $opsys=0;$attr=0;
        if($zip->getExternalAttributesIndex($i,$opsys,$attr)&&(($attr>>16)&0170000)===0120000)$findings[]="symbolic link: {$entry}";
    }
    if($zip->numFiles>1000)$findings[]='too many files';
    /* Texture-led skins legitimately exceed the old 25 MB aggregate ceiling
       (TRUE GRIT is 29.9 MB unpacked). Keep the per-member and entry-count
       bomb guards, but leave enough aggregate room for the audited texture set. */
    if($total>40000000)$findings[]='package is too large';
    return $findings;
}

/** Validate an extracted package before any files enter the live skin tree. */
function snapsmack_skin_validate_staged_package(string $source): ?string {
    if (!file_exists($source . '/manifest.json')) return 'Invalid skin package: no manifest.json found inside the zip.';
    require_once __DIR__ . '/skin-security-policy.php';
    $package_manifest=json_decode((string)file_get_contents($source.'/manifest.json'),true);
    if(!is_array($package_manifest)||($package_manifest['schema_version']??0)!==2||($package_manifest['security_policy']??0)!==SNAPSMACK_SKIN_POLICY_VERSION){
        return 'Skin install refused: unsupported manifest or security policy version.';
    }
    $source_real=realpath($source);
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source,FilesystemIterator::SKIP_DOTS)) as $entry){
        $real=$entry->getRealPath();
        if($entry->isLink()||$source_real===false||$real===false||!str_starts_with(str_replace('\\','/',$real),rtrim(str_replace('\\','/',$source_real),'/').'/')){
            return 'Skin install refused: staged package escaped its root.';
        }
    }
    return snapsmack_skin_security_gate($source)
        ? 'Skin install refused: package violates the skin security policy.' : null;
}

function skin_registry_install(string $slug, string $download_url, string $signature = '', string $public_key = '', int $expected_size = 0, ?array $expected_release = null): array {

    // Sanitize slug — alphanumeric, hyphens, underscores only
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $slug)) {
        return ['success' => false, 'message' => 'Invalid skin slug.'];
    }

    $target_dir = SKINS_DIR . '/' . $slug;
    $tmp_zip    = sys_get_temp_dir() . '/snapsmack-skin-' . $slug . '-' . time() . '.zip';

    // --- DOWNLOAD ---
    // The failure here used to report one cause for every case: "check that
    // this server can reach the skin registry." On 18 October three spokes
    // failed to take RATIONAL GEO and SLICKR minutes after those two packages
    // were published, while every other skin on the same spokes installed --
    // so the registry was plainly reachable and the message sent the owner
    // looking at his firewall. Say which of the four things actually happened.
    $zip_data  = false;
    $http_code = 0;
    $curl_err  = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($download_url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'SnapSmack/' . (SNAPSMACK_VERSION_SHORT ?? '0.7'),
        ]);
        $zip_data  = curl_exec($ch);
        $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err  = (string)curl_error($ch);
        if ($http_code !== 200) $zip_data = false;
    } elseif (ini_get('allow_url_fopen')) {
        $zip_data = @file_get_contents($download_url);
    } else {
        return ['success' => false, 'message' => 'Skin install refused: this server has neither cURL nor allow_url_fopen, so it cannot fetch a package at all.'];
    }

    if ($zip_data === false) {
        if ($curl_err !== '') {
            return ['success' => false, 'message' => 'Download failed before any data arrived: ' . $curl_err . '. The registry may be unreachable from this server.'];
        }
        if ($http_code === 404) {
            return ['success' => false, 'message' => 'Download failed: the registry lists skin ' . $slug . ', but its package answered HTTP 404, so the package is missing from the registry\'s server. Next step: Report this on the Community Forum (under Help in the admin menu), naming the skin and the HTTP 404.'];
        }
        if ($http_code > 0) {
            return ['success' => false, 'message' => 'Download failed: the registry answered HTTP ' . $http_code . ' for this package.'];
        }
        return ['success' => false, 'message' => 'Download failed. Check that this server can reach the skin registry.'];
    }

    $got = strlen($zip_data);
    if ($got < 500) {
        return ['success' => false, 'message' => 'Download failed: the registry returned ' . $got . ' bytes, which is not a skin package. A publish that is still in progress looks exactly like this.'];
    }

    // The registry states download_size for every entry and nothing read it.
    // A half-uploaded package answers 200 with a short body, which is the one
    // failure that looks identical to success until the signature check.
    if ($expected_size > 0 && $got !== $expected_size) {
        return ['success' => false, 'message' => 'Download failed: expected ' . number_format($expected_size)
            . ' bytes, received ' . number_format($got) . '. The package is incomplete -- usually a publish still in progress. Next step: Report this on the Community Forum (under Help in the admin menu), naming the skin and the two sizes above.'];
    }

    // --- SIGNATURE VERIFICATION (mandatory: skins contain executable templates) ---
    if (!function_exists('sodium_crypto_sign_verify_detached')) {
        return ['success' => false, 'message' => 'Skin install refused: PHP Sodium is required for signature verification.'];
    }
    if (!preg_match('/^[a-f0-9]{128}$/i', $signature)
        || !preg_match('/^[a-f0-9]{64}$/i', $public_key)) {
        return ['success' => false, 'message' => 'Skin install refused: package signature or public key is missing.'];
    }
    try {
        $sig_bin = sodium_hex2bin($signature);
        $key_bin = sodium_hex2bin($public_key);
        if (!sodium_crypto_sign_verify_detached($sig_bin, $zip_data, $key_bin)) {
            return ['success' => false, 'message' => 'Signature verification FAILED. The download may have been tampered with.'];
        }
    } catch (\Throwable $e) {
        return ['success' => false, 'message' => 'Signature check error: ' . $e->getMessage()];
    }

    // --- WRITE & EXTRACT ---
    file_put_contents($tmp_zip, $zip_data);

    $zip = new ZipArchive();
    if ($zip->open($tmp_zip) !== true) {
        @unlink($tmp_zip);
        return ['success' => false, 'message' => 'Failed to open the downloaded zip. It may be corrupted.'];
    }

    if (snapsmack_skin_zip_safety_findings($zip)) {
        $zip->close();
        @unlink($tmp_zip);
        return ['success' => false, 'message' => 'Skin install refused: unsafe ZIP archive.'];
    }

    // Determine the top-level folder inside the zip.
    // Skin zips should either contain files at root level or inside a single
    // top-level folder named after the skin slug.
    $top_folder = null;
    $first_entry = $zip->getNameIndex(0);
    if ($first_entry !== false && substr_count(rtrim($first_entry, '/'), '/') === 0 && substr($first_entry, -1) === '/') {
        // First entry is a directory — probably the wrapper folder
        $top_folder = rtrim($first_entry, '/');
    }

    // Extract to a temp staging directory
    $staging = sys_get_temp_dir() . '/snapsmack-skin-staging-' . $slug . '-' . time();
    $zip->extractTo($staging);
    $zip->close();

    // If there's a wrapper folder, the actual skin files are inside it
    $source = $staging;
    if ($top_folder && is_dir($staging . '/' . $top_folder . '/manifest.json') === false
        && is_dir($staging . '/' . $top_folder)) {
        // Check if manifest.json is inside the wrapper
        if (file_exists($staging . '/' . $top_folder . '/manifest.json')) {
            $source = $staging . '/' . $top_folder;
        }
    }

    // Validate: manifest.json must exist. Keep its exact bytes so an old skin
    // left behind by a failed replacement can never masquerade as success.
    $staged_error = snapsmack_skin_validate_staged_package($source);
    if ($staged_error !== null) {
        _skin_rmdir_recursive($staging);
        @unlink($tmp_zip);
        return ['success' => false, 'message' => $staged_error];
    }
    $manifest = json_decode((string)file_get_contents($source . '/manifest.json'), true);
    $release_problem = '';
    if ($expected_release !== null && (($manifest['version'] ?? null) !== $expected_release['version']
        || (int)($manifest['version_epoch'] ?? 0) !== $expected_release['version_epoch'])) {
        $release_problem = 'The signed package does not match the installed skin version.';
    } elseif (is_array($manifest) && !skin_registry_core_compatible($manifest)) {
        $release_problem = 'This skin version requires SnapSmack ' . $manifest['requires_snapsmack'] . ' or newer.';
    }
    if ($release_problem !== '') {
        _skin_rmdir_recursive($staging);
        @unlink($tmp_zip);
        return ['success' => false, 'message' => $release_problem];
    }
    $expected_manifest_hash = hash_file('sha256', $source . '/manifest.json');

    // Transactional update: first move the live directory aside. Renaming an
    // entry only requires write access to SKINS_DIR, so this also recovers a
    // skin whose individual files were created by a different OS user and
    // cannot be unlinked by PHP. The retired copy is hidden from the local skin
    // scanner and remains available for rollback until validation succeeds.
    $retired_dir = null;
    if (is_dir($target_dir)) {
        try {
            $retired_suffix = bin2hex(random_bytes(6));
        } catch (\Throwable $e) {
            $retired_suffix = str_replace('.', '', uniqid('', true));
        }
        $candidate = SKINS_DIR . '/.snapsmack-retired-' . $slug . '-' . $retired_suffix;
        if (@rename($target_dir, $candidate)) {
            $retired_dir = $candidate;
        } elseif (!_skin_rmdir_recursive($target_dir) || file_exists($target_dir)) {
            _skin_rmdir_recursive($staging);
            @unlink($tmp_zip);
            return ['success' => false, 'message' => 'Installation failed — the existing skin directory could not be moved or removed. Check ownership and permissions on the skins directory.'];
        }
    }

    $restore_retired = static function () use (&$retired_dir, $target_dir): void {
        if ($retired_dir === null || !is_dir($retired_dir)) return;
        if (file_exists($target_dir)) _skin_rmdir_recursive($target_dir);
        if (!file_exists($target_dir)) @rename($retired_dir, $target_dir);
    };

    // Move staging into place.
    // rename() fails across filesystems (e.g. /tmp -> web root on a different device).
    // Suppress the cross-device warning and fall back to a recursive copy+delete.
    if (!@rename($source, $target_dir)) {
        if (!_skin_copy_recursive($source, $target_dir)) {
            _skin_rmdir_recursive($target_dir);
            _skin_rmdir_recursive($staging);
            $restore_retired();
            @unlink($tmp_zip);
            return ['success' => false, 'message' => 'Installation failed — one or more skin files could not be copied.'];
        }
    }

    // Clean up staging leftovers
    if (is_dir($staging)) {
        _skin_rmdir_recursive($staging);
    }

    // Final check
    if (!file_exists($target_dir . '/manifest.json')
        || !hash_equals($expected_manifest_hash, hash_file('sha256', $target_dir . '/manifest.json'))) {
        $restore_retired();
        @unlink($tmp_zip);
        return ['success' => false, 'message' => 'Installation failed — manifest.json not found after extraction.'];
    }

    // Trust is recorded only after the policy-clean package is live. If that
    // record cannot be established, remove it and restore the prior package.
    require_once __DIR__ . '/smackback.php';
    if (!smackback_init_skin_manifest($tmp_zip, $slug)) {
        _skin_rmdir_recursive($target_dir);
        $restore_retired();
        @unlink($tmp_zip);
        return ['success' => false, 'message' => 'Installation failed — signed-package integrity records could not be established.'];
    }
    @unlink($tmp_zip);

    $cleanup_pending = $retired_dir !== null
        && is_dir($retired_dir)
        && !_skin_rmdir_recursive($retired_dir);

    // Pull down the faces this installation actually uses, now, while an
    // operator is watching. Release packages omit the 22 MB font library to
    // keep the installer small on shared hosting, so a freshly installed skin
    // would otherwise fetch its masthead face on a visitor's first request --
    // or quietly fall back to a default face if Smack Central happened to be
    // unreachable at that moment, which is exactly how a wrong masthead went
    // unnoticed for days.
    //
    // A font must never fail a skin install, so every step here is optional
    // and anything missing is reported rather than thrown.
    $font_note = '';
    try {
        require_once __DIR__ . '/font-provider.php';
        $font_options = [];
        if (function_exists('snapsmack_apply_skin_settings')) {
            snapsmack_apply_skin_settings($font_options, $slug);
        }
        $warm = snapsmack_font_warm(snapsmack_font_families_in_use($font_options));
        if ($warm['missing']) {
            $font_note = ' Fonts Smack Central could not supply yet: '
                . implode(', ', $warm['missing']) . '.';
        }
    } catch (Throwable $font_error) {
        $font_note = ' Fonts could not be pre-fetched: ' . $font_error->getMessage();
    }

    return ['success' => true, 'message' => 'Skin "' . $slug . '" installed successfully.'
        . ($cleanup_pending ? ' The previous read-only directory was retained for server cleanup.' : '')
        . $font_note];
}

/*
 * skin_registry_install_upload() removed 2026-08-09 (security).
 *
 * It accepted an owner-uploaded skin ZIP and unpacked executable PHP into
 * SKINS_DIR. Receiving and unzipping an untrusted archive on the production
 * server is itself attack surface (zip-parser / upload-handling zero-days), so
 * the capability was deleted rather than gated — a gate is still a door. Skins
 * now enter only through git, examined locally by the owner, then shipped via
 * the signed registry. Registry installs still verify a detached signature; see
 * skin_registry_install() above.
 */

/**
 * Remove an installed skin.
 *
 * Refuses to remove the currently active skin. Deletes the entire skin
 * directory from disk.
 *
 * @param string $slug        Skin slug to remove
 * @param string $active_skin Currently active skin slug
 * @return array  ['success' => bool, 'message' => string]
 */
function skin_registry_remove(string $slug, string $active_skin): array {

    // Skins that are required by SnapSmack and cannot be removed.
    // All skins can be reinstalled from the registry, so none are protected.
    $protected = [];

    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $slug)) {
        return ['success' => false, 'message' => 'Invalid skin slug.'];
    }

    if (in_array($slug, $protected, true)) {
        return ['success' => false, 'message' => 'This skin is required by SNAPSMACK and cannot be removed.'];
    }

    if ($slug === $active_skin) {
        return ['success' => false, 'message' => 'Cannot remove the active skin. Switch to a different skin first.'];
    }

    $target = SKINS_DIR . '/' . $slug;

    if (!is_dir($target)) {
        return ['success' => false, 'message' => 'Skin directory not found.'];
    }

    _skin_rmdir_recursive($target);

    if (is_dir($target)) {
        // Something survived. Name a few leftovers so it's clear whether this is a
        // server-side ownership/permissions problem (a deploy issue — the web user
        // can't delete files it doesn't own) rather than a silent code no-op.
        $leftover = [];
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) { $leftover[] = basename($f->getPathname()); if (count($leftover) >= 6) break; }
        } catch (\Throwable $e) { /* best-effort */ }
        $detail = $leftover ? ' Left behind: ' . implode(', ', $leftover) . '.' : '';
        return ['success' => false,
                'message' => 'Could not fully remove skin "' . $slug . '" — check ownership/permissions '
                           . 'on the skins directory (the web server must own these files to delete them).' . $detail];
    }

    // SMACKBACK: remove manifest entries for this skin
    require_once __DIR__ . '/smackback.php';
    smackback_remove_skin_manifest($slug);

    return ['success' => true, 'message' => 'Skin "' . $slug . '" removed.'];
}

/**
 * Evaporate a skin after it has been parked by a successful switch.
 * Skin-scoped snap_settings rows are deliberately retained for reinstall.
 */
function skin_registry_evaporate_parked(string $parked_slug, string $active_skin, array $keep = []): array {
    $parked_slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $parked_slug);
    $active_skin = preg_replace('/[^a-zA-Z0-9_-]/', '', $active_skin);
    $keep = array_values(array_filter(array_map(
        fn($slug) => preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$slug),
        $keep
    )));

    if ($parked_slug === '' || $parked_slug === $active_skin || in_array($parked_slug, $keep, true)) {
        return ['success' => true, 'message' => '', 'removed' => false];
    }
    if (!is_dir(SKINS_DIR . '/' . $parked_slug)) {
        return ['success' => true, 'message' => '', 'removed' => false];
    }

    $result = skin_registry_remove($parked_slug, $active_skin);
    $result['removed'] = !empty($result['success']);
    return $result;
}

/**
 * The phone skins a skin switch must never remove: PHOTOGRAM (photo and
 * carousel sites) and TELEGRAM (SMACKTALK essay sites). A phone is served by
 * snapsmack_mobile_skin_for_site(), never by the active skin, so a phone skin
 * is always "inactive" to the evaporation below. SS-2143: the keep list named
 * only PHOTOGRAM, so every switch removed TELEGRAM and an essay site's phone
 * visitors got PHOTOGRAM until the updater reinstalled it.
 */
function skin_registry_phone_skins(): array {
    $slugs = [];
    foreach (['SNAPSMACK_MOBILE_SKIN', 'SNAPSMACK_ESSAY_MOBILE_SKIN'] as $name) {
        if (defined($name) && (string)constant($name) !== '') $slugs[] = (string)constant($name);
    }
    return array_values(array_unique($slugs));
}

/** Remove every inactive installed skin after a successful switch. */
function skin_registry_evaporate_inactive(string $active_skin, array $keep = []): array {
    $removed = [];
    $failed = [];
    $dirs = array_filter(glob(SKINS_DIR . '/*') ?: [], 'is_dir');
    foreach ($dirs as $dir) {
        $slug = basename($dir);
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $slug)) continue;
        $result = skin_registry_evaporate_parked((string)$slug, $active_skin, $keep);
        if (empty($result['success'])) $failed[$slug] = (string)($result['message'] ?? 'Removal failed.');
        elseif (!empty($result['removed'])) $removed[] = $slug;
    }
    return ['success' => !$failed, 'removed' => $removed, 'failed' => $failed];
}


// --- INTERNAL HELPERS ---

/**
 * Recursively delete a directory and its contents. Returns true only if the
 * directory (and everything under it) is gone afterwards.
 *
 * Hardened: the old version was a bare unlink/rmdir with no error handling, so a
 * single file that wouldn't delete on the first try left the rest of the skin
 * behind silently. Now it handles symlinks (unlink, never recurse into them) and
 * chmod-then-retries a stubborn file/dir before giving up, and it reports its
 * success up the chain so the caller can tell the user what actually happened.
 */
function _skin_rmdir_recursive(string $dir): bool {
    if (is_link($dir)) return @unlink($dir);
    if (!is_dir($dir))  return !file_exists($dir) ? true : @unlink($dir);

    $ok = true;
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $item) {
        $path = $dir . '/' . $item;
        if (is_link($path)) {
            $ok = (@unlink($path) || !file_exists($path)) && $ok;
        } elseif (is_dir($path)) {
            $ok = _skin_rmdir_recursive($path) && $ok;
        } else {
            if (!@unlink($path)) { @chmod($path, 0664); $ok = (@unlink($path) || !file_exists($path)) && $ok; }
        }
    }
    if (!@rmdir($dir)) { @chmod($dir, 0775); $ok = (@rmdir($dir) || !is_dir($dir)) && $ok; }
    return $ok;
}

/**
 * Recursively copy a directory tree.
 */
function _skin_copy_recursive(string $src, string $dst): bool {
    if (!is_dir($dst) && !@mkdir($dst, 0755, true) && !is_dir($dst)) return false;
    $scan = @scandir($src);
    if ($scan === false) return false;
    $items = array_diff($scan, ['.', '..']);
    $ok = true;
    foreach ($items as $item) {
        $s = $src . '/' . $item;
        $d = $dst . '/' . $item;
        $copied = is_dir($s) ? _skin_copy_recursive($s, $d) : @copy($s, $d);
        $ok = $copied && $ok;
    }
    return $ok;
}
// ===== SNAPSMACK EOF =====
