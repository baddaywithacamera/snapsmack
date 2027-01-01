<?php
// SNAPSMACK_EOF_HEADER. Last non-empty line must be: <?php // ===== SNAPSMACK EOF =====
/**
 * SMACK CENTRAL - Skin Packager
 *
 * Downloads the SnapSmack repo zip from GitHub for a reviewed commit,
 * extracts the skins/ directory, lets you pick which skins to package,
 * zips each one, signs with Ed25519, saves to RELEASES_DIR/skins/, and
 * updates the skin registry JSON at RELEASES_DIR/skins/registry.json.
 *
 * No local repo clone required — pulls directly from GitHub.
 */

require_once __DIR__ . '/sc-auth.php';
require_once __DIR__ . '/sc-skins-signed.php';            // SS-1524: publish skins signed off this server
require_once dirname(__DIR__) . '/core/skin-screenshots.php';
$sc_skins_csrf = $_SESSION['sc_skins_csrf'] ??= bin2hex(random_bytes(32));
require_once dirname(__DIR__) . '/core/skin-version-digest.php';
// THE EPOCH IS PART OF A VERSION. core/version-series.php is pure functions
// and constants with no side effects, and it is the ONE definition of how two
// release versions compare. Reimplementing that comparison here is how the
// packager and the CMS came to disagree in the first place.
require_once dirname(__DIR__) . '/core/version-series.php';
$sc_active_nav = 'sc-skins.php';
$sc_page_title = 'Skin Packager';

@set_time_limit(300);

// ── GitHub config ─────────────────────────────────────────────────────────────
if (!defined('SNAPSMACK_GITHUB_REPO'))  define('SNAPSMACK_GITHUB_REPO',  'baddaywithacamera/snapsmack');
if (!defined('SNAPSMACK_GITHUB_TOKEN')) define('SNAPSMACK_GITHUB_TOKEN', '');

// ── Preflight ─────────────────────────────────────────────────────────────────
$preflight = [];

if (!function_exists('sodium_crypto_sign_detached')) {
    $preflight[] = ['err', 'libsodium not available. PHP 7.2+ with sodium extension required.'];
}
if (!class_exists('ZipArchive')) {
    $preflight[] = ['err', 'ZipArchive not available. Install the php-zip extension.'];
}
if (!function_exists('curl_init') && !ini_get('allow_url_fopen')) {
    $preflight[] = ['err', 'No HTTP fetch method available. Enable curl or allow_url_fopen in php.ini.'];
}
// SS-1524: with the signing key moved to the owner's offline machine, this
// server cannot build and sign a package. That turns off Package & Publish
// and nothing else; Publish Signed Skins verifies and needs no private key.
$sc_server_signing = defined('SMACK_RELEASE_PRIVKEY') && strlen(SMACK_RELEASE_PRIVKEY) === 128;
if (!$sc_server_signing) {
    $preflight[] = ['warn', 'No signing key on this server. Packaging here is off; use Publish Signed Skins with packages signed by PROTECT YOUR PACKAGE.'];
}
if (!defined('RELEASES_DIR') || RELEASES_DIR === '' || RELEASES_DIR === '/') {
    $preflight[] = ['err', 'RELEASES_DIR is not configured. Check sc-config.php.'];
} elseif (!is_dir(RELEASES_DIR)) {
    $preflight[] = ['warn', 'RELEASES_DIR does not exist: ' . RELEASES_DIR . '. Create it before packaging.'];
}
if (!defined('RELEASES_URL')) {
    $preflight[] = ['err', 'RELEASES_URL is not configured. Check sc-config.php.'];
}

$preflight_ok = !array_filter($preflight, fn($p) => $p[0] === 'err');

// ── HTTP helpers (guarded so sc-release.php can coexist if ever included) ─────

if (!function_exists('sc_http_raw')) {
    function sc_http_raw(string $url, array $extra_headers = [], int $timeout = 120): string|false {
        if (function_exists('curl_init')) {
            $ch   = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'SnapSmack-SC/0.7.9c',
            ];
            if ($extra_headers) $opts[CURLOPT_HTTPHEADER] = $extra_headers;
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            return ($body !== false && $code === 200) ? $body : false;
        }
        $ctx_opts = ['http' => ['timeout' => 120, 'user_agent' => 'SnapSmack-SC/0.7.9c']];
        if ($extra_headers) $ctx_opts['http']['header'] = implode("\r\n", $extra_headers);
        return @file_get_contents($url, false, stream_context_create($ctx_opts));
    }
}

if (!function_exists('sc_download_to_file')) {
    /**
     * Stream a URL straight to a file on disk. Unlike sc_http_raw(), this NEVER
     * holds the whole body in memory — required for the GitHub repo archive,
     * which is ~220MB and FATALS a shared host's memory_limit when buffered as a
     * PHP string (the old sc_http_raw() + file_put_contents() path). Proven
     * locally: buffering 220MB dies under a 128MB limit; streaming peaks at +0MB.
     * Returns true only on a clean 200 with the file written.
     */
    function sc_download_to_file(string $url, string $dest, array $extra_headers = [], int $timeout = 600): bool {
        // The archive can take minutes on a slow shared host; don't let PHP's own
        // execution clock kill a transfer curl is still happily streaming.
        @set_time_limit($timeout + 60);

        $fh = @fopen($dest, 'wb');
        if ($fh === false) return false;

        if (function_exists('curl_init')) {
            $ch   = curl_init($url);
            $opts = [
                CURLOPT_FILE            => $fh,     // body streams straight to disk
                CURLOPT_FOLLOWLOCATION  => true,    // github.com -> codeload redirect
                CURLOPT_MAXREDIRS       => 5,
                CURLOPT_CONNECTTIMEOUT  => 30,
                CURLOPT_TIMEOUT         => $timeout,
                CURLOPT_SSL_VERIFYPEER  => true,
                CURLOPT_USERAGENT       => 'SnapSmack-SC/0.7.9c',
                CURLOPT_LOW_SPEED_LIMIT => 1024,    // abort a genuinely stalled
                CURLOPT_LOW_SPEED_TIME  => 60,      // transfer (<1KB/s for 60s)
            ];
            if ($extra_headers) $opts[CURLOPT_HTTPHEADER] = $extra_headers;
            curl_setopt_array($ch, $opts);
            $ok   = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            fclose($fh);
            if ($ok === false || $code !== 200) { @unlink($dest); return false; }
            return true;
        }

        // No curl: stream via a copy loop so we still never buffer the whole body.
        $ctx = stream_context_create(['http' => [
            'timeout'         => $timeout,
            'user_agent'      => 'SnapSmack-SC/0.7.9c',
            'follow_location' => 1,
            'max_redirects'   => 5,
            'header'          => $extra_headers ? implode("\r\n", $extra_headers) : '',
        ]]);
        $in = @fopen($url, 'rb', false, $ctx);
        if ($in === false) { fclose($fh); @unlink($dest); return false; }
        stream_copy_to_stream($in, $fh);
        fclose($in);
        fclose($fh);
        return filesize($dest) > 0;
    }
}

if (!function_exists('sc_github_get')) {
    function sc_github_get(string $endpoint): array|false {
        $headers = [
            'Accept: application/vnd.github.v3+json',
            'User-Agent: SnapSmack-SC/0.7.9c',
            'Cache-Control: no-cache',
            'Pragma: no-cache',
        ];
        if (SNAPSMACK_GITHUB_TOKEN) $headers[] = 'Authorization: token ' . SNAPSMACK_GITHUB_TOKEN;
        $body = sc_http_raw('https://api.github.com/' . ltrim($endpoint, '/'), $headers, 15);
        if ($body === false) return false;
        $data = json_decode($body, true);
        return is_array($data) ? $data : false;
    }
}

function sc_skin_source_is_commit(string $source): bool {
    return preg_match('/^[a-f0-9]{40}$/D', $source) === 1;
}

/**
 * The SnapSmack release a commit belongs to, read from its core/constants.php,
 * or '' if it cannot be read. SS-1819: the packager showed only a commit ID,
 * so a skin from 1018D was packaged while 1017D's skins were being shipped.
 */
function sc_skin_release_of(string|false $constants): string {
    return is_string($constants)
        && preg_match("/define\(\s*'SNAPSMACK_VERSION_SHORT'\s*,\s*'([0-9][0-9A-Za-z.]*)'/", $constants, $m) === 1
        ? $m[1] : '';
}

function sc_skin_record_source(string $directory, string $commit, string|false $raw, string $release = ''): bool {
    $baseline = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($baseline) || ($baseline['schema_version'] ?? null) !== 2
        || !is_array($baseline['skins'] ?? null) || !$baseline['skins']) return false;
    $record = json_encode(['commit' => $commit, 'release' => $release, 'skins' => $baseline['skins']], JSON_THROW_ON_ERROR);
    return file_put_contents($directory . 'source.json', $record, LOCK_EX) === strlen($record);
}

// ── Download repo zip and extract skins/ to a temp directory ─────────────────

function sc_extract_skins(string $ref): array {
    if (!sc_skin_source_is_commit($ref)) {
        return ['ok' => false, 'msg' => 'Enter the full reviewed commit SHA.'];
    }
    $url     = 'https://github.com/' . SNAPSMACK_GITHUB_REPO . '/archive/' . urlencode($ref) . '.zip';
    $tmp_zip = sc_skin_workroot() . '/repo_' . md5($ref . microtime()) . '.zip';
    // Stream to disk. The archive is ~220MB (the heavy skins — true-grit,
    // impact-printer, sudden-impact, chaplin) and buffering it in memory fatals
    // a shared host's memory_limit. See sc_download_to_file().
    if (!sc_download_to_file($url, $tmp_zip)) {
        @unlink($tmp_zip);
        return ['ok' => false, 'msg' => 'Could not download the repo zip from GitHub (~220MB archive — a shared host may be timing out or low on memory/disk). Use "Fetch One Skin" instead: it pulls a single skin through the API and skips the full download. Also verify outbound HTTPS and that the ref exists.'];
    }

    $src = new ZipArchive();
    if ($src->open($tmp_zip) !== true) {
        @unlink($tmp_zip);
        return ['ok' => false, 'msg' => 'Downloaded zip could not be opened.'];
    }

    // GitHub wraps everything in a "{repo}-{ref}/" prefix — find it
    $prefix = '';
    for ($i = 0; $i < $src->numFiles; $i++) {
        $name = $src->getNameIndex($i);
        if (preg_match('#^([^/]+/)skins/#', $name, $m)) {
            $prefix = $m[1];
            break;
        }
    }

    if ($prefix === '') {
        $src->close();
        @unlink($tmp_zip);
        return ['ok' => false, 'msg' => 'Could not locate skins/ directory in the downloaded zip.'];
    }

    // Extract only the skins/ subtree into a temp directory
    $tmp_key  = md5($ref . uniqid('', true));
    $tmp_dir  = sc_skin_workdir($tmp_key);
    @mkdir($tmp_dir, 0755, true);

    $skin_prefix = $prefix . 'skins/';
    for ($i = 0; $i < $src->numFiles; $i++) {
        $name = $src->getNameIndex($i);
        if (!str_starts_with($name, $skin_prefix)) continue;

        // Path relative to the skins/ dir: e.g. "galleria/style.css"
        $relative = substr($name, strlen($skin_prefix));
        if ($relative === '' || str_ends_with($relative, '/')) continue; // directory entry

        // Mirror the install layout: skins live under skins/ so each manifest's
        // dirname(__DIR__, 2) resolves to this run dir, not the parent.
        $dest = $tmp_dir . 'skins/' . $relative;
        $dest_dir = dirname($dest);
        if (!is_dir($dest_dir)) @mkdir($dest_dir, 0755, true);

        $content = $src->getFromIndex($i);
        if ($content !== false) file_put_contents($dest, $content);
    }

    // Packaging must use the authority and inventory from the selected ref,
    // not whatever happens to be installed beside SMACK CENTRAL. Keep both in
    // the isolated run directory so a missing file fails the build closed.
    foreach (['manifest-inventory.php', 'skin-security-policy.php'] as $core_file) {
        $body = $src->getFromName($prefix . 'core/' . $core_file);
        if ($body === false) continue;
        @mkdir($tmp_dir . 'core', 0755, true);
        file_put_contents($tmp_dir . 'core/' . $core_file, $body);
    }
    $asset_catalog = $src->getFromName($prefix . 'assets/ASSET-INVENTORY.json');
    if ($asset_catalog !== false) {
        @mkdir($tmp_dir . 'assets', 0755, true);
        file_put_contents($tmp_dir . 'assets/ASSET-INVENTORY.json', $asset_catalog);
    }

    $baseline = $src->getFromName($prefix . 'tests/fixtures/skin-version-content-baseline.json');
    $release  = sc_skin_release_of($src->getFromName($prefix . 'core/constants.php'));
    $src->close();
    @unlink($tmp_zip);

    if (!sc_skin_record_source($tmp_dir, $ref, $baseline, $release)) {
        sc_rrmdir($tmp_dir);
        return ['ok' => false, 'msg' => 'The reviewed commit has no readable skin version baseline.'];
    }
    return ['ok' => true, 'tmp_dir' => $tmp_dir, 'tmp_key' => $tmp_key];
}

/**
 * Fetch one skin through GitHub's Contents API instead of downloading the
 * entire repository archive. Used for quick beta/fix packaging.
 */
function sc_extract_one_skin(string $ref, string $slug): array {
    if (!sc_skin_source_is_commit($ref)
        || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug)) {
        return ['ok' => false, 'msg' => 'Enter the full reviewed commit SHA and a valid skin slug.'];
    }

    $tmp_key = md5($ref . $slug . uniqid('', true));
    $tmp_dir = sc_skin_workdir($tmp_key);
    @mkdir($tmp_dir . 'skins/' . $slug, 0755, true);
    $count = 0;
    $bytes = 0;

    $fetch_dir = function (string $repo_path, string $dest) use (&$fetch_dir, $ref, &$count, &$bytes): bool {
        $endpoint = 'repos/' . SNAPSMACK_GITHUB_REPO . '/contents/'
                  . implode('/', array_map('rawurlencode', explode('/', $repo_path)))
                  . '?ref=' . rawurlencode($ref);
        $entries = sc_github_get($endpoint);
        if (!is_array($entries) || isset($entries['message'])) return false;
        foreach ($entries as $entry) {
            if (!is_array($entry)) continue;
            $name = (string)($entry['name'] ?? '');
            if ($name === '' || $name === '.' || $name === '..'
                || str_contains($name, '/') || str_contains($name, '\\')) return false;
            $type = (string)($entry['type'] ?? '');
            if ($type === 'dir') {
                $child = $dest . '/' . $name;
                if (!is_dir($child)) @mkdir($child, 0755, true);
                if (!$fetch_dir($repo_path . '/' . $name, $child)) return false;
            } elseif ($type === 'file') {
                $size = (int)($entry['size'] ?? 0);
                if (++$count > 500 || ($bytes += max(0, $size)) > 50 * 1024 * 1024) return false;
                $url = (string)($entry['download_url'] ?? '');
                $raw_headers = ['Cache-Control: no-cache', 'Pragma: no-cache'];
                $body = $url !== '' ? sc_http_raw($url, $raw_headers, 30) : false;
                if ($body === false || file_put_contents($dest . '/' . $name, $body) === false) return false;
            }
        }
        return true;
    };

    if (!$fetch_dir('skins/' . $slug, $tmp_dir . 'skins/' . $slug)) {
        sc_rrmdir($tmp_dir);
        return ['ok' => false, 'msg' => "Could not fetch skins/{$slug} from {$ref}."];
    }

    // Fetch the selected ref's shared inventory and authority policy too.
    foreach (['manifest-inventory.php', 'skin-security-policy.php'] as $core_file) {
        $core_entry = sc_github_get(
            'repos/' . SNAPSMACK_GITHUB_REPO
            . '/contents/core/' . $core_file . '?ref=' . rawurlencode($ref)
        );
        if (is_array($core_entry) && ($core_entry['type'] ?? '') === 'file') {
            $core_body = sc_http_raw((string)($core_entry['download_url'] ?? ''), [], 30);
            if ($core_body === false) continue;
            @mkdir($tmp_dir . 'core', 0755, true);
            file_put_contents($tmp_dir . 'core/' . $core_file, $core_body);
        }
    }
    $catalog_entry = sc_github_get(
        'repos/' . SNAPSMACK_GITHUB_REPO
        . '/contents/assets/ASSET-INVENTORY.json?ref=' . rawurlencode($ref)
    );
    if (is_array($catalog_entry) && ($catalog_entry['type'] ?? '') === 'file') {
        $catalog_body = sc_http_raw((string)($catalog_entry['download_url'] ?? ''), [], 30);
        if ($catalog_body !== false) {
            @mkdir($tmp_dir . 'assets', 0755, true);
            file_put_contents($tmp_dir . 'assets/ASSET-INVENTORY.json', $catalog_body);
        }
    }

    $baseline_entry = sc_github_get(
        'repos/' . SNAPSMACK_GITHUB_REPO . '/contents/tests/fixtures/skin-version-content-baseline.json?ref=' . rawurlencode($ref)
    );
    $encoded = is_array($baseline_entry) ? ($baseline_entry['content'] ?? '') : '';
    $baseline = is_string($encoded) ? base64_decode($encoded, true) : false;
    $constants_entry = sc_github_get(
        'repos/' . SNAPSMACK_GITHUB_REPO . '/contents/core/constants.php?ref=' . rawurlencode($ref)
    );
    $constants_raw = is_array($constants_entry) ? ($constants_entry['content'] ?? '') : '';
    $release = sc_skin_release_of(is_string($constants_raw) ? base64_decode($constants_raw, true) : false);
    if (!sc_skin_record_source($tmp_dir, $ref, $baseline, $release)) {
        sc_rrmdir($tmp_dir);
        return ['ok' => false, 'msg' => 'The reviewed commit has no readable skin version baseline.'];
    }

    return [
        'ok'      => true,
        'tmp_dir' => $tmp_dir,
        'tmp_key' => $tmp_key,
        'msg'     => "Fetched {$slug} from {$ref} ({$count} files).",
    ];
}

// ── Permanent skin-build work area ───────────────────────────────────────────
// Replaces the old per-run sys_get_temp_dir() scratch. A stable, app-managed
// root (alongside .sc-sessions) so builds dodge /tmp's tmpfs/noexec/auto-wipe
// quirks and stay inspectable. It briefly holds runnable skin PHP during a
// build, so it is denied to the web. Per-run subdirs are key-isolated and
// pruned by age, so a missed explicit cleanup self-heals.

function sc_rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($dir);
}

function sc_skin_workroot(): string {
    static $pruned = false;
    $root = __DIR__ . '/.sc-skinwork';
    if (!is_dir($root)) {
        @mkdir($root, 0700, true);
        // Belt: deny web access in case this lands inside the docroot. If
        // AllowOverride is off, also add a server-level <Directory> deny.
        @file_put_contents($root . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    if (!$pruned) {
        $pruned = true;
        $cutoff = time() - 6 * 3600;  // prune builds older than 6h
        foreach (glob($root . '/run_*', GLOB_ONLYDIR) ?: [] as $old) {
            if (@filemtime($old) < $cutoff) sc_rrmdir($old);
        }
        foreach (glob($root . '/repo_*.zip') ?: [] as $z) {
            if (@filemtime($z) < $cutoff) @unlink($z);
        }
    }
    return $root;
}

function sc_skin_workdir(string $tmp_key): string {
    return sc_skin_workroot() . '/run_' . $tmp_key . '/';
}

// ── Read manifests from an extracted skins directory ─────────────────────────

function sc_read_manifests(string $skins_dir): array {
    $skins = [];
    foreach (glob(rtrim($skins_dir, '/') . '/*/manifest.json') as $mf) {
        $slug = basename(dirname($mf));
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug)) continue;
        try {
            $manifest = json_decode((string)file_get_contents($mf), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            continue;  // skip skins with parse errors or fatal manifest issues
        }
        if (!is_array($manifest)) continue;
        // mobile_only skins (e.g. photogram) ARE included in the registry so the
        // installer and updater can fetch them. Gallery hiding is enforced by
        // smack-skin.php at display time, not here.
        $skins[$slug] = [
            'name'               => $manifest['name']               ?? ucfirst($slug),
            'version'            => $manifest['version']            ?? '1.0',
            'status'             => $manifest['status']             ?? 'stable',
            'modes'              => $manifest['modes']              ?? [],
            'author'             => $manifest['author']             ?? 'Unknown',
            'description'        => $manifest['description']        ?? '',
            'features'           => $manifest['features']           ?? [],
            'requires_php'       => $manifest['requires_php']       ?? '8.3',
            'requires_snapsmack' => $manifest['requires_snapsmack'] ?? '0.7',
            // ALFRED 0.7.31 carries version_epoch 1 so a site holding the old
            // 1.0.30 sees it as NEWER. Dropping it here made the epoch invisible
            // to both the guard below and the registry entry written at publish.
            'version_epoch'      => (int)($manifest['version_epoch'] ?? 0),
        ];
    }
    ksort($skins);
    return $skins;
}

// ── Which feed: stable or dev ─────────────────────────────────────────────────
//
// STABLE (the default) is releases/skins/registry.json with its zips in
// releases/skins/, exactly as before. DEV is releases/skins/registry-dev.json
// with its zips and screenshots under releases/skins/dev/. A dev publish never
// opens registry.json or anything directly in releases/skins/, so it cannot
// change what a stable (BORING) site sees, and the stable prune below, which
// keeps only the highest zip per slug in releases/skins/, never sees a dev zip.
// Dev-track (BITCHIN') sites read both feeds (core/skin-registry.php). There is
// no dev prune: dev zips accumulate until removed by hand (PM 20473).
// The form and link value is the word "development", never "dev": tests guard
// that nothing on this page offers the dev BRANCH as a fetch ref.
$feed = (($_POST['feed'] ?? $_GET['feed'] ?? 'stable') === 'development') ? 'dev' : 'stable';
$feed_param = $feed === 'dev' ? 'development' : 'stable';
$feed_label = $feed === 'dev' ? 'DEV' : 'STABLE';
$feed_rel  = $feed === 'dev' ? 'skins/dev' : 'skins';
$feed_dir  = rtrim(RELEASES_DIR, '/') . '/' . $feed_rel;
$feed_url  = rtrim(defined('RELEASES_URL') ? RELEASES_URL : '', '/') . '/' . $feed_rel;
$feed_json = $feed === 'dev' ? 'registry-dev.json' : 'registry.json';

// ── Load existing registry ────────────────────────────────────────────────────

$registry_path    = rtrim(RELEASES_DIR, '/') . '/skins/' . $feed_json;
$existing_registry = ['registry_version' => 1, 'generated' => '', 'skins' => []];
if (file_exists($registry_path)) {
    $j = @file_get_contents($registry_path);
    if ($j) { $d = json_decode($j, true); if (is_array($d)) $existing_registry = $d; }
}

// ── State machine ─────────────────────────────────────────────────────────────
// phase 1 (GET):          show ref picker
// phase 2 (POST fetch):   download + extract, show skin selection
// phase 3 (POST package): package selected skins, show results

$phase        = 'select_ref';
$ref          = is_string($_POST['ref'] ?? null) ? strtolower(trim($_POST['ref'])) : '';
$tmp_key      = is_string($_POST['tmp_key'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $_POST['tmp_key'])
    ? $_POST['tmp_key'] : '';
$tmp_dir      = $tmp_key ? sc_skin_workdir($tmp_key) : '';
$repo_skins   = [];
$build_results = [];
$build_errors  = [];
$fetch_error  = '';
$published_zips = [];
$previous_zips = [];
$source_release = '';   // SS-1819: the release the source commit belongs to

// ── Request token for delete, prune, fetch and package ──────────────────────
// These carry the page's request token, as Publish Signed Skins below already
// does. Without it the action is refused here, before anything is fetched,
// packaged or removed.
$sc_skins_token_actions = ['delete_skin', 'prune_old_packages', 'fetch_skins', 'fetch_one_skin', 'package'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_intersect($sc_skins_token_actions, array_keys($_POST)) !== []) {
    $submitted = $_POST['csrf'] ?? null;
    if (!is_string($submitted) || !hash_equals($sc_skins_csrf, $submitted)) {
        foreach ($sc_skins_token_actions as $refused) unset($_POST[$refused]);
        $fetch_error = 'Reload the Skin Packager page and try again.';
    }
}

// ── Delete skin from registry (no preflight required) ─────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_skin'])) {
    $slug = preg_replace('/[^a-z0-9-]/', '', $_POST['slug'] ?? '');
    if ($slug && isset($existing_registry['skins'][$slug])) {
        $zip_url  = $existing_registry['skins'][$slug]['download_url'] ?? '';
        $zip_name = basename(parse_url($zip_url, PHP_URL_PATH));
        if ($zip_name) {
            // This feed's own folder only: a dev delete can never reach a stable zip.
            $del_path = $feed_dir . '/' . $zip_name;
            if (file_exists($del_path)) @unlink($del_path);
        }
        unset($existing_registry['skins'][$slug]);
        $existing_registry['generated'] = gmdate('Y-m-d\TH:i:s\Z');
        file_put_contents($registry_path, json_encode($existing_registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    header('Location: sc-skins.php?feed=' . $feed_param . '&deleted=' . urlencode($slug));
    exit;
}

// ── Prune old versioned zips — keep only the highest version per slug ──────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['prune_old_packages'])) {
    $skins_dir  = rtrim(RELEASES_DIR, '/') . '/skins/';
    $prune_log  = [];
    $prune_kept = [];

    // Parse "{slug}-{semver}.zip" — slug may contain hyphens, version always
    // starts with a digit. Walk segments right-to-left to find the split point.
    $by_slug = [];
    foreach (glob($skins_dir . '*.zip') ?: [] as $path) {
        $base  = basename($path, '.zip');   // e.g. "impact-printer-2.0"
        $parts = explode('-', $base);
        $ver_start = null;
        for ($i = count($parts) - 1; $i >= 1; $i--) {
            if (ctype_digit($parts[$i][0])) { $ver_start = $i; } else { break; }
        }
        if ($ver_start === null) continue;  // can't parse — skip
        $slug    = implode('-', array_slice($parts, 0, $ver_start));
        $version = implode('.', array_slice($parts, $ver_start));  // rebuild dotted version
        $by_slug[$slug][] = ['version' => $version, 'path' => $path, 'file' => basename($path)];
    }

    $deleted = 0;
    foreach ($by_slug as $slug => $entries) {
        // Sort descending by version
        usort($entries, fn($a, $b) => version_compare($b['version'], $a['version']));
        $keep = $entries[0];
        $prune_kept[] = $keep['file'];
        foreach (array_slice($entries, 1) as $old) {
            if (@unlink($old['path'])) {
                $prune_log[] = ['ok', 'Deleted ' . $old['file']];
                $deleted++;
            } else {
                $prune_log[] = ['err', 'Could not delete ' . $old['file']];
            }
        }
    }
    if ($deleted === 0 && empty(array_filter($prune_log, fn($e) => $e[0] === 'err'))) {
        $prune_log[] = ['ok', 'Nothing to prune — all slugs already have a single version.'];
    } else {
        $prune_log[] = ['ok', "Done. {$deleted} old zip(s) removed."];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $preflight_ok) {

    // ── Phase 2: fetch skins from GitHub ─────────────────────────────────────
    if (isset($_POST['fetch_skins']) || isset($_POST['fetch_one_skin'])) {
        $one_slug = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($_POST['skin_slug'] ?? '')));
        $result = isset($_POST['fetch_one_skin'])
            ? sc_extract_one_skin($ref, $one_slug)
            : sc_extract_skins($ref);
        if (!$result['ok']) {
            $fetch_error = $result['msg'];
            $phase = 'select_ref';
        } else {
            $tmp_dir    = $result['tmp_dir'];
            $tmp_key    = $result['tmp_key'];
            $repo_skins = sc_read_manifests($tmp_dir . 'skins/');
            $fetched_source = json_decode((string)@file_get_contents($tmp_dir . 'source.json'), true);
            $source_release = is_array($fetched_source) ? (string)($fetched_source['release'] ?? '') : '';
            $phase = empty($repo_skins) ? 'select_ref' : 'select_skins';
            if (empty($repo_skins)) {
                $fetch_error = 'No valid skins found in skins/ for ref: ' . htmlspecialchars($ref);
                // Clean up empty tmp dir
                sc_rrmdir($tmp_dir);
            }
        }
    }

    // ── SS-1524: publish skins signed off this server ───────────────────────
    elseif (isset($_POST['publish_signed_skins'])) {
        $phase = 'results';
        $submitted = $_POST['csrf'] ?? null;
        if (!is_string($submitted) || !hash_equals($sc_skins_csrf, $submitted)) {
            $build_errors[] = 'Reload the Skin Packager page and try again.';
            goto render;
        }
        $publish_lock = @fopen(sc_skin_workroot() . '/publish.lock', 'c');
        if ($publish_lock === false || !flock($publish_lock, LOCK_EX)) {
            $build_errors[] = 'Could not lock the Skin Packager. Try again.';
            goto render;
        }
        if (is_file($registry_path)) {
            $latest = json_decode((string)@file_get_contents($registry_path), true);
            if (!is_array($latest) || !is_array($latest['skins'] ?? null)) {
                $build_errors[] = 'The published skin registry could not be read.';
                goto render;
            }
            $existing_registry = $latest;
        }
        $upload_ok = static fn ($f, int $i = -1): bool => is_array($f)
            && (($i < 0 ? ($f['error'] ?? 1) : ($f['error'][$i] ?? 1)) === UPLOAD_ERR_OK)
            && is_uploaded_file((string)($i < 0 ? $f['tmp_name'] : $f['tmp_name'][$i]));
        $fragment = $upload_ok($_FILES['signed_fragment'] ?? null)
            ? json_decode((string)file_get_contents($_FILES['signed_fragment']['tmp_name']), true) : null;
        $uploads = [];
        $zips = $_FILES['signed_zips'] ?? null;
        if (is_array($zips) && is_array($zips['name'] ?? null)) {
            foreach ($zips['name'] as $i => $name) {
                if (is_string($name) && $upload_ok($zips, (int)$i)) $uploads[basename($name)] = (string)$zips['tmp_name'][$i];
            }
        }
        if (!is_array($fragment)) {
            $build_errors[] = 'Upload registry-fragment.json from PROTECT YOUR PACKAGE.';
            goto render;
        }
        $published = sc_skin_signed_publish($fragment, $uploads, [
            'pubkey' => (static function (): string {
                $src = (string)@file_get_contents(dirname(__DIR__) . '/core/release-pubkey.php');
                return preg_match("/define\\s*\\(\\s*'SNAPSMACK_RELEASE_PUBKEY'\\s*,\\s*'([0-9a-f]{64})'\\s*\\)/", $src, $m) ? $m[1] : '';
            })(),
            'authority_root' => dirname(__DIR__),
            'feed' => $feed, 'feed_dir' => $feed_dir, 'feed_url' => $feed_url,
            'registry_path' => $registry_path, 'registry' => $existing_registry,
            // The reviewed skin, fetched by this server from GitHub at the fragment's commit.
            'fetch' => static function (string $slug, string $commit): array {
                $got = sc_extract_one_skin($commit, $slug);
                if (!$got['ok']) return ['ok' => false, 'msg' => $got['msg']];
                $dir = $got['tmp_dir'];
                $source = json_decode((string)@file_get_contents($dir . 'source.json'), true);
                $metas = sc_read_manifests($dir . 'skins/');
                if (!is_array($source) || ($source['commit'] ?? null) !== $commit || !isset($metas[$slug])) {
                    sc_rrmdir($dir);
                    return ['ok' => false, 'msg' => 'The fetched files do not belong to the fragment\'s source commit.'];
                }
                return ['ok' => true, 'dir' => $dir . 'skins/' . $slug, 'baseline' => $source['skins'][$slug] ?? null,
                        'meta' => $metas[$slug], 'cleanup' => static fn () => sc_rrmdir($dir)];
            },
        ]);
        $build_results = $published['results'];
        $existing_registry = $published['registry'];
    }

    // ── Phase 3: package selected skins ──────────────────────────────────────
    elseif (isset($_POST['package']) && !$sc_server_signing) {
        $phase = 'results';
        $build_errors[] = 'This server has no signing key. Sign skins offline with PROTECT YOUR PACKAGE and use Publish Signed Skins.';
    }
    elseif (isset($_POST['package'])) {
        $phase = 'results';
        $publish_lock = @fopen(sc_skin_workroot() . '/publish.lock', 'c');
        if ($publish_lock === false || !flock($publish_lock, LOCK_EX)) {
            $build_errors[] = 'Could not lock the Skin Packager. Try again.';
            goto render;
        }
        // Another request may have published after the initial page read.
        if (is_file($registry_path)) {
            $latest = json_decode((string)@file_get_contents($registry_path), true);
            if (!is_array($latest) || !is_array($latest['skins'] ?? null)) {
                $build_errors[] = 'The published skin registry could not be read.';
                goto render;
            }
            $existing_registry = $latest;
        }

        $promotion = null;
        if (isset($_POST['promote_version'])) {
            $slug = is_string($_POST['fetch_slug'] ?? null) ? $_POST['fetch_slug'] : '';
            $requested = is_string($_POST['promote_version']) ? $_POST['promote_version'] : '';
            $dev_root = rtrim(RELEASES_DIR, '/') . '/skins/';
            $dev_registry = json_decode((string)@file_get_contents($dev_root . 'registry-dev.json'), true);
            $published_dev = $dev_registry['skins'][$slug] ?? [];
            $hash = (string)($published_dev['package_sha256'] ?? '');
            if ($feed !== 'stable' || !preg_match('/^[a-z0-9][a-z0-9-]*$/D', $slug)
                || !preg_match('/^\d+\.\d+\.\d+D$/D', $requested)
                || ($published_dev['version'] ?? null) !== $requested
                || ($published_dev['status'] ?? null) !== 'stable'
                || ($published_dev['source_commit'] ?? null) !== $ref
                || !preg_match('/^[0-9a-f]{64}$/D', $hash)
                || @hash_file('sha256', $dev_root . 'dev/' . $slug . '-' . $requested . '.zip') !== $hash) {
                $build_errors[] = 'The selected dev release could not be verified for promotion. Reload the Dev registry.';
                goto render;
            }
            $promotion = ['slug' => $slug, 'version' => $requested, 'package_sha256' => $hash];
        }

        // Use cached temp dir if it still exists; re-download if not
        if (!$tmp_key || !is_dir($tmp_dir)) {
            $fetch_slug = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($_POST['fetch_slug'] ?? '')));
            $result = $fetch_slug !== ''
                ? sc_extract_one_skin($ref, $fetch_slug)
                : sc_extract_skins($ref);
            if (!$result['ok']) {
                $build_errors[] = 'Re-download failed: ' . $result['msg'];
                $phase = 'results';
                goto render;
            }
            $tmp_dir = $result['tmp_dir'];
            $tmp_key = $result['tmp_key'];
        }

        $record_raw = @file_get_contents($tmp_dir . 'source.json');
        $source = is_string($record_raw) ? json_decode($record_raw, true) : null;
        if (!sc_skin_source_is_commit($ref) || !is_array($source)
            || ($source['commit'] ?? null) !== $ref || !is_array($source['skins'] ?? null)) {
            $build_errors[] = 'The fetched files do not belong to the selected reviewed commit. Fetch the commit again.';
            goto render;
        }
        $repo_skins = sc_read_manifests($tmp_dir . 'skins/');
        $source_release = (string)($source['release'] ?? '');
        $selected   = $promotion === null ? (array)($_POST['skins'] ?? []) : [$promotion['slug']];

        if (empty($selected)) {
            $build_errors[] = 'No skins selected.';
        } else {
            $skins_out_dir = $feed_dir;
            if (!is_dir($skins_out_dir)) @mkdir($skins_out_dir, 0755, true);
            if (!is_dir($skins_out_dir)) {
                $build_errors[] = 'Could not create output directory: ' . $skins_out_dir;
            }
        }

        if (empty($build_errors)) {
            $privkey = sodium_hex2bin(SMACK_RELEASE_PRIVKEY);

            foreach ($selected as $slug) {
                $slug = preg_replace('/[^a-z0-9-]/', '', $slug);
                if (!isset($repo_skins[$slug])) {
                    $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Skin not found.'];
                    continue;
                }

                $meta         = $repo_skins[$slug];
                $skin_dir     = rtrim($tmp_dir, '/') . '/skins/' . $slug;
                $baseline_problem = snapsmack_skin_package_baseline_problem($skin_dir, $source['skins'][$slug] ?? null);
                if ($baseline_problem !== '') {
                    $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' => $baseline_problem];
                    continue;
                }

                // ── Shared skin authority gate ────────────────────────────────
                // Missing policy code is a hard failure: signing proves origin,
                // not safety, and the publisher may never silently skip review.
                // The candidate ref must never supply the rules used to judge
                // itself. Use Smack Central's deployed policy and asset
                // inventory as the trusted authority root.
                $sc_authority_root = dirname(__DIR__);
                $sc_policy = $sc_authority_root . '/core/skin-security-policy.php';
                if (!is_file($sc_policy)) {
                    $build_results[] = ['slug' => $slug, 'ok' => false,
                        'msg' => 'BLOCKED — skin security policy is unavailable.'];
                    continue;
                }
                require_once $sc_policy;
                $blockers = snapsmack_skin_security_gate($skin_dir, $sc_authority_root);
                if ($blockers) {
                    $detail = array_map(static fn($f) =>
                        $f['type'] . ' @ ' . $f['file']
                        . ($f['line'] ? ':' . $f['line'] : ''),
                        array_slice($blockers, 0, 8));
                    $build_results[] = [
                        'slug' => $slug, 'ok' => false,
                        'msg'  => 'BLOCKED — violates skin authority policy ('
                                . count($blockers) . '): ' . implode('; ', $detail)
                                . '. Move behaviour into CMS-owned code.',
                    ];
                    continue;
                }

                $package_manifest = null;
                if ($promotion !== null) {
                    $prior = $existing_registry['skins'][$slug] ?? null;
                    if (($prior['promoted_from']['package_sha256'] ?? null) === $promotion['package_sha256']) {
                        $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'This dev package is already the stable release.'];
                        continue;
                    }
                    $manifest = json_decode((string)file_get_contents($skin_dir . '/manifest.json'), true);
                    if (!is_array($manifest) || ($manifest['status'] ?? 'stable') !== 'stable'
                        || ($manifest['version'] ?? null) !== $promotion['version']) {
                        $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'The reviewed source does not match the dev release.'];
                        continue;
                    }
                    $source_parts = snap_version_parts($promotion['version']);
                    $prior_parts = snap_version_parts((string)($prior['version'] ?? ''));
                    $same_series = $prior_parts !== null
                        && array_slice($source_parts, 0, 2) === array_slice($prior_parts, 0, 2)
                        && (int)($manifest['version_epoch'] ?? 0) === (int)($prior['version_epoch'] ?? 0);
                    $meta['version'] = $same_series
                        ? snap_skin_next_track_version((string)$prior['version'], 'stable')
                        : substr($promotion['version'], 0, -1);
                    $manifest['version'] = $meta['version'];
                    $package_manifest = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                }

                $track_problem = snap_skin_track_publish_problem($meta, $feed);
                if ($track_problem !== '') {
                    $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Refused: ' . $track_problem];
                    continue;
                }

                $version      = $meta['version'];
                $zip_name     = $slug . '-' . $version . '.zip';
                $zip_path     = $feed_dir . '/' . $zip_name;
                $download_url = $feed_url . '/' . $zip_name;
                $published_entry   = $existing_registry['skins'][$slug] ?? null;
                $published_version = is_array($published_entry)
                    ? ($published_entry['version'] ?? null) : null;

                // ── THE SERIES: NOTHING AT 1.0 OR ABOVE WHILE IN ALPHA ──────
                //
                // Only the command-line packager called this, so on 8 Dec this
                // page published aurora 1.0.62, instant-camera 1.0.64, parade
                // 1.2.59, sudden-impact 1.0.29 and the-grid 1.3.65 against
                // Sean's 1 Dec ruling (PM room 15212). Checked first, before the
                // step rule, so an off-series version is refused for that reason
                // and named, not waved through as a valid +1.
                $series_problem = snap_version_series_problem((string)$version);
                if ($series_problem !== '') {
                    $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Refused: ' . $series_problem];
                    continue;
                }

                // ── THE EPOCH DECIDES THIS COMPARISON ────────────────────────
                //
                // A raw version_compare refuses ALFRED 0.7.31 against a registry
                // holding 1.0.30, because 0.7 is less than 1.0 as plain semver.
                // That is the whole reason the re-baseline carries an epoch: the
                // candidate declares version_epoch 1, the old entry has none, and
                // 1:0.7.31 outranks 1.0.30. core/skin-registry.php already orders
                // them correctly for the fleet; this guard did not, so a skin core
                // would happily install could not be published in the first place.
                $candidate_cmp = snap_release_version_with_epoch($meta);
                $published_cmp = is_array($published_entry)
                    ? snap_release_version_with_epoch($published_entry) : null;
                $not_newer = $published_cmp !== null
                    && !snap_compare_release_versions($candidate_cmp, $published_cmp, '>');
                // SS-1798: these were ONE message, so STANLEY 0.3.5 -- newer than
                // the published 0.3.3 -- was told it was "already published or
                // older" when the real reason was a zip of that version already
                // on disk. Each reason now says itself.
                if ($not_newer) {
                    $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' =>
                        'Version ' . $candidate_cmp . ' is not newer than the published ' . (string)$published_cmp
                        . '. Use a new skin version.'];
                    continue;
                }
                if (is_file($zip_path)) {
                    $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' =>
                        'A package for version ' . $candidate_cmp . ' already exists in the releases folder ('
                        . $zip_name . '), though the registry lists '
                        . ($published_cmp !== null ? (string)$published_cmp : 'no version') . '. '
                        . 'Nothing was overwritten. Removing that file is the owner\'s decision.'];
                    continue;
                }
                // SS-1819: one step at a time. NEW HORIZON went 1.3.46 -> 1.3.48.
                $step_problem = snap_skin_publish_step_problem($meta, is_array($published_entry) ? $published_entry : null);
                if ($step_problem !== '') {
                    $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Refused: ' . $step_problem];
                    continue;
                }

                $screenshot = trim($_POST['screenshot'][$slug] ?? '');
                if ($screenshot === '') {
                    $screenshot = $existing_registry['skins'][$slug]['screenshot'] ?? '';
                }

                // Auto-detect screenshot files and copy them to the releases screenshots directory.
                // The gallery uses these for multi-screenshot previews of non-installed skins.
                // A migrated skin publishes each shot under BOTH its new positional name and
                // its legacy alias, so a core that still reads the old names keeps working.
                require_once __DIR__ . '/../core/skin-screenshots.php';
                $ss_dest_dir = $feed_dir . '/screenshots/' . $slug;
                $ss_dest_url = $feed_url . '/screenshots/' . $slug;
                $detected_screenshots = [];
                foreach (snapsmack_skin_screenshot_package_plan(rtrim($skin_dir, '/')) as $shot) {
                    if (!is_dir($ss_dest_dir)) @mkdir($ss_dest_dir, 0755, true);
                    foreach ($shot['publish'] as $pub) {
                        @copy($shot['src'], $ss_dest_dir . '/' . $pub);
                    }
                    $canonical = $shot['publish'][0];
                    $detected_screenshots[] = ['src' => $ss_dest_url . '/' . $canonical, 'label' => $shot['label']];
                    if ($screenshot === '') {
                        $screenshot = $ss_dest_url . '/' . $canonical;
                    }
                }

                $zip = new ZipArchive();
                if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                    $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Failed to create zip.'];
                    continue;
                }

                $file_count = 0;
                $smackback_files = [];
                // Registry packages use one top-level slug. The installer moves
                // that verified directory into skins/ and the integrity loader
                // requires the same prefix on every recorded path.
                $zip->addEmptyDir($slug);
                $rit = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($skin_dir, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY
                );
                foreach ($rit as $file) {
                    if ($file->isFile()) {
                        $real_path = $file->getRealPath();
                        $relative  = str_replace('\\', '/', substr($real_path, strlen($skin_dir) + 1));
                        $zip_path_in_zip = $slug . '/' . $relative;
                        if ($relative === 'manifest.json' && $package_manifest !== null) {
                            $zip->addFromString($zip_path_in_zip, $package_manifest);
                            $content = $package_manifest;
                        } else {
                            $zip->addFile($real_path, $zip_path_in_zip);
                            $content = file_get_contents($real_path);
                        }
                        if ($content !== false) {
                            $smackback_files[$zip_path_in_zip] = [
                                'hash' => hash('sha256', $content),
                                'size' => strlen($content),
                                'eof_signature' => null,
                            ];
                        }
                        $file_count++;
                    }
                }

                // Transition aliases: carry the legacy screenshot names in the package
                // too, so a core that predates the rename still finds them on disk.
                // Recorded in smackback_files so the integrity manifest covers them.
                require_once __DIR__ . '/../core/skin-screenshots.php';
                foreach (snapsmack_skin_screenshot_package_plan($skin_dir) as $shot) {
                    foreach ($shot['publish'] as $pub) {
                        $alias_in_zip = $slug . '/' . $pub;
                        if (isset($smackback_files[$alias_in_zip])) continue;
                        $zip->addFile($shot['src'], $alias_in_zip);
                        $acontent = file_get_contents($shot['src']);
                        if ($acontent !== false) {
                            $smackback_files[$alias_in_zip] = [
                                'hash' => hash('sha256', $acontent),
                                'size' => strlen($acontent),
                                'eof_signature' => null,
                            ];
                            $file_count++;
                        }
                    }
                }

                $promotion_receipt = $promotion === null ? [] : ['promoted_from' => [
                    'version' => $promotion['version'],
                    'source_commit' => $ref,
                    'package_sha256' => $promotion['package_sha256'],
                ]];
                $zip->addFromString('smackback-manifest.json', json_encode([
                    'smackback_version' => 1,
                    'package_version' => $version,
                    'source_commit' => $ref,
                    'skin_id' => $slug,
                    'generated_at' => gmdate('Y-m-d\\TH:i:s\\Z'),
                    'files' => $smackback_files,
                ] + $promotion_receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                $zip_closed = $zip->close();
                $zip_data = $zip_closed ? @file_get_contents($zip_path) : false;
                if ($file_count === 0 || $zip_data === false) {
                    @unlink($zip_path);
                    $build_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Could not finish the skin ZIP.'];
                    continue;
                }

                $zip_size = strlen($zip_data);
                $zip_hash = hash('sha256', $zip_data);
                $sig_hex  = sodium_bin2hex(sodium_crypto_sign_detached($zip_data, $privkey));
                unset($zip_data);
                $published_zips[] = $zip_path;
                // Only the STABLE feed removes the package it replaces. A dev
                // publish deletes nothing: dev zips accumulate until removed by
                // hand (PM rooms 20473, 20488).
                if ($feed !== 'dev' && is_string($published_version) && preg_match('/^[0-9][a-zA-Z0-9.+-]*$/D', $published_version)) {
                    $previous_zips[] = dirname($zip_path) . '/' . $slug . '-' . $published_version . '.zip';
                }

                $existing_registry['skins'][$slug] = [
                    'name'               => $meta['name'],
                    'version'            => $version,
                    'source_commit'      => $ref,
                    'package_sha256'     => $zip_hash,
                    'status'             => $meta['status'],
                    'modes'              => $meta['modes'],
                    'author'             => $meta['author'],
                    'description'        => $meta['description'],
                    'screenshot'         => $screenshot,
                    'screenshots'        => snapsmack_registry_screenshots(
                        $detected_screenshots, (array)($existing_registry['skins'][$slug] ?? [])),
                    'download_url'       => $download_url,
                    'download_size'      => $zip_size,
                    'signature'          => $sig_hex,
                    'requires_php'       => $meta['requires_php'],
                    'requires_snapsmack' => $meta['requires_snapsmack'],
                    'features'           => $meta['features'],
                    // WITHOUT THIS, PUBLISHING LOSES THE EPOCH. The installed site
                    // reads this entry, so an epoch absent here is an epoch the
                    // fleet never sees, and the next comparison is raw again.
                    'version_epoch'      => (int)($meta['version_epoch'] ?? 0),
                ] + $promotion_receipt;

                $build_results[] = [
                    'slug'      => $slug,
                    'name'      => $meta['name'],
                    'ok'        => true,
                    'zip_name'  => $zip_name,
                    'zip_size'  => $zip_size,
                    'signature' => $sig_hex,
                    'files'     => $file_count,
                ];
            }

            if ($published_zips) {
                $existing_registry['generated'] = gmdate('Y-m-d\TH:i:s\Z');
                $registry_json = json_encode($existing_registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $pending_registry = $registry_path . '.' . bin2hex(random_bytes(12)) . '.tmp';
                if (!is_string($registry_json)
                    || @file_put_contents($pending_registry, $registry_json) !== strlen($registry_json)
                    || !@rename($pending_registry, $registry_path)) {
                    @unlink($pending_registry);
                    foreach ($published_zips as $new_zip) @unlink($new_zip);
                    foreach ($build_results as &$result) {
                        if ($result['ok']) $result = ['slug' => $result['slug'], 'ok' => false, 'msg' => 'Could not publish the skin registry.'];
                    }
                    unset($result);
                } else {
                    foreach ($previous_zips as $old_zip) @unlink($old_zip);
                }
            }
        }

        // Clean up temp dir
        if ($tmp_dir && is_dir($tmp_dir)) {
            $rit = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tmp_dir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($rit as $f) {
                $f->isDir() ? @rmdir($f->getRealPath()) : @unlink($f->getRealPath());
            }
            @rmdir($tmp_dir);
        }
    }
}

render:

$source_ref = sc_skin_source_is_commit($ref) ? $ref : '';
$dev_sha = '';
$dev_subject = '';
$show_dev_tip = $phase === 'select_ref' && $preflight_ok && $_SERVER['REQUEST_METHOD'] === 'GET';
if ($show_dev_tip) {
    $dev_commit = sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . '/commits/dev');
    $sha = $dev_commit['sha'] ?? null;
    if (is_string($sha) && sc_skin_source_is_commit($sha)) {
        $dev_sha = $source_ref = $sha;
        $message = $dev_commit['commit']['message'] ?? null;
        if (is_string($message)) {
            $dev_subject = trim(explode("\n", $message, 2)[0]);
        }
    }
}

// ── HTML ──────────────────────────────────────────────────────────────────────
include __DIR__ . '/sc-layout-top.php';
?>

<div class="sc-page-head">
    <h1 class="sc-page-title">Skin Packager</h1>
    <p class="sc-dim">Pull skins from GitHub, package, sign, and publish to the registry.</p>
</div>

<?php if (!empty($_GET['deleted'])): ?>
    <div class="sc-alert sc-alert--ok scq-skins-n01">
        &#x2713; <strong><?php echo htmlspecialchars($_GET['deleted']); ?></strong> removed from registry.
    </div>
<?php endif; ?>

<?php if (!empty($preflight)): ?>
    <div class="sc-card scq-skins-n02">
        <h2 class="sc-card-title">Preflight</h2>
        <?php foreach ($preflight as [$level, $msg]): ?>
            <div class="sc-alert sc-alert--<?php echo $level === 'err' ? 'error' : 'warn'; ?>">
                <?php echo htmlspecialchars($msg); ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php // ── Prune results ─────────────────────────────────────────────────────── ?>
<?php if (!empty($prune_log)): ?>
    <div class="sc-card scq-skins-n03">
        <h2 class="sc-card-title">Prune Results</h2>
        <?php foreach ($prune_log as [$level, $msg]): ?>
            <div class="sc-alert sc-alert--<?php echo $level === 'err' ? 'error' : 'ok'; ?> scq-skins-n04">
                <?php echo htmlspecialchars($msg); ?>
            </div>
        <?php endforeach; ?>
        <?php if (!empty($prune_kept)): ?>
            <p class="scq-skins-n05">
                Kept: <?php echo implode(', ', array_map('htmlspecialchars', $prune_kept)); ?>
            </p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php // ── Prune old packages button ──────────────────────────────────────────── ?>
<?php if ($preflight_ok): ?>
    <div class="sc-card scq-skins-n06">
        <h2 class="sc-card-title">Housekeeping</h2>
        <p class="sc-dim scq-skins-n07">
            Scans <code><?php echo htmlspecialchars(rtrim(RELEASES_DIR, '/') . '/skins/'); ?></code>
            and deletes old versioned zips, keeping only the highest version of each skin slug.
            The registry is not modified — only orphaned files are removed.
        </p>
        <form method="POST" action="sc-skins.php"
              onsubmit="return confirm('Delete all but the latest version of each skin zip?');">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_skins_csrf, ENT_QUOTES); ?>">
            <button type="submit" name="prune_old_packages" value="1"
                    class="scq-skins-n36">
                PRUNE OLD PACKAGES
            </button>
        </form>
    </div>
<?php endif; ?>

<?php // ── Phase 1: ref picker ───────────────────────────────────────────────── ?>
<?php if ($phase === 'select_ref' && $preflight_ok): ?>

    <?php if ($fetch_error): ?>
        <div class="sc-alert sc-alert--error scq-skins-n08">
            <?php echo htmlspecialchars($fetch_error); ?>
        </div>
    <?php endif; ?>

    <div class="sc-card">
        <h2 class="sc-card-title">Package Skins</h2>
        <p class="sc-dim scq-skins-n09">
            Downloads <strong><?php echo htmlspecialchars(SNAPSMACK_GITHUB_REPO); ?></strong>
            at the selected commit. The packager checks each skin against that commit’s version baseline.
        </p>
        <?php if ($dev_sha !== ''): ?>
            <p class="sc-dim">Current <code>dev</code> commit <code><?php echo substr($dev_sha, 0, 8); ?></code>
                <?php echo htmlspecialchars($dev_subject, ENT_QUOTES); ?></p>
        <?php elseif ($show_dev_tip): ?>
            <p class="sc-dim">GitHub did not return the current <code>dev</code> commit. Reload or enter a full commit SHA.</p>
        <?php endif; ?>
        <form method="POST" action="sc-skins.php">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_skins_csrf, ENT_QUOTES); ?>">
            <div class="sc-field">
                <label for="all-skins-ref">COMMIT SHA</label>
                <input id="all-skins-ref" name="ref" type="text" pattern="[a-fA-F0-9]{40}"
                       value="<?php echo htmlspecialchars($source_ref, ENT_QUOTES); ?>" required>
            </div>
            <div class="sc-field">
                <label for="all-skins-feed">FEED</label>
                <select id="all-skins-feed" name="feed">
                    <option value="stable"<?php echo $feed === 'stable' ? ' selected' : ''; ?>>Stable (registry.json)</option>
                    <option value="development"<?php echo $feed === 'dev' ? ' selected' : ''; ?>>Development (registry-dev.json)</option>
                </select>
            </div>
            <button type="submit" name="fetch_skins" value="1" class="sc-btn sc-btn--primary">
                Fetch Skins
            </button>
        </form>

        <hr class="scq-skins-n10">
        <h3 class="scq-skins-n11">Fetch One Skin</h3>
        <p class="sc-dim scq-skins-n12">
            Fetch one skin and its version baseline from the selected commit.
        </p>
        <form method="POST" action="sc-skins.php"
              class="scq-skins-n37">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_skins_csrf, ENT_QUOTES); ?>">
            <div class="sc-field scq-skins-n13">
                <label for="one-skin-ref">COMMIT SHA</label>
                <input id="one-skin-ref" name="ref" type="text" pattern="[a-fA-F0-9]{40}"
                       value="<?php echo htmlspecialchars($source_ref, ENT_QUOTES); ?>" required>
            </div>
            <div class="sc-field scq-skins-n14">
                <label for="one-skin-slug">SKIN SLUG</label>
                <input id="one-skin-slug" type="text" name="skin_slug"
                       placeholder="tilez" pattern="[a-z0-9][a-z0-9-]*" required>
            </div>
            <div class="sc-field">
                <label for="one-skin-feed">FEED</label>
                <select id="one-skin-feed" name="feed">
                    <option value="stable"<?php echo $feed === 'stable' ? ' selected' : ''; ?>>Stable (registry.json)</option>
                    <option value="development"<?php echo $feed === 'dev' ? ' selected' : ''; ?>>Development (registry-dev.json)</option>
                </select>
            </div>
            <button type="submit" name="fetch_one_skin" value="1" class="sc-btn sc-btn--primary">
                Fetch One Skin
            </button>
        </form>
    </div>

    <div class="sc-card">
        <h2 class="sc-card-title">Publish Signed Skins</h2>
        <p class="sc-dim">
            For skins packaged and signed by PROTECT YOUR PACKAGE on another computer. This server signs nothing:
            it fetches each reviewed skin from GitHub at the fragment's commit, checks the package holds exactly those
            files, checks the signature against the key installs trust, applies the usual packager rules, and only
            then publishes.
        </p>
        <form method="POST" action="sc-skins.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_skins_csrf, ENT_QUOTES); ?>">
            <div class="sc-field">
                <label for="signed-fragment">REGISTRY FRAGMENT (registry-fragment.json)</label>
                <input id="signed-fragment" type="file" name="signed_fragment" accept=".json" required>
            </div>
            <div class="sc-field">
                <label for="signed-zips">SKIN PACKAGES (slug-version.zip, one or more)</label>
                <input id="signed-zips" type="file" name="signed_zips[]" accept=".zip" multiple required>
            </div>
            <div class="sc-field">
                <label for="signed-feed">FEED</label>
                <select id="signed-feed" name="feed">
                    <option value="stable"<?php echo $feed === 'stable' ? ' selected' : ''; ?>>Stable (registry.json)</option>
                    <option value="development"<?php echo $feed === 'dev' ? ' selected' : ''; ?>>Development (registry-dev.json)</option>
                </select>
            </div>
            <button type="submit" name="publish_signed_skins" value="1" class="sc-btn sc-btn--primary">
                Verify &amp; Publish
            </button>
        </form>
    </div>

<?php // ── Phase 2: skin selection ────────────────────────────────────────── ?>
<?php elseif ($phase === 'select_skins'): ?>

    <div class="sc-card">
        <h2 class="sc-card-title">
            Available Skins
            <span class="sc-dim scq-skins-n15">
                — <?php echo count($repo_skins); ?> found in
                <code><?php echo htmlspecialchars($ref); ?></code>,
                <?php echo $source_release !== ''
                    ? 'SnapSmack ' . htmlspecialchars($source_release)
                    : 'release not identified'; ?>
            </span>
        </h2>
        <p class="sc-dim scq-skins-n16">
            Select skins to package. Each will be zipped, signed, and added (or updated)
            in the registry. Unselected skins keep their existing registry entries.
        </p>

        <form method="POST" action="sc-skins.php">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_skins_csrf, ENT_QUOTES); ?>">
            <input type="hidden" name="ref"     value="<?php echo htmlspecialchars($ref); ?>">
            <input type="hidden" name="tmp_key" value="<?php echo htmlspecialchars($tmp_key); ?>">
            <input type="hidden" name="feed"    value="<?php echo htmlspecialchars($feed_param); ?>">
            <input type="hidden" name="fetch_slug"
                   value="<?php echo count($repo_skins) === 1 ? htmlspecialchars((string)array_key_first($repo_skins)) : ''; ?>">

            <div class="scq-skins-n17">
                <button type="button" onclick="document.querySelectorAll('input[name=\'skins[]\']').forEach(c=>c.checked=true)"
                        class="sc-btn scq-skins-n38">Select All</button>
                <button type="button" onclick="document.querySelectorAll('input[name=\'skins[]\']').forEach(c=>c.checked=c.dataset.updated==='1')"
                        class="sc-btn scq-skins-n39">Select Updated</button>
                <button type="button" onclick="document.querySelectorAll('input[name=\'skins[]\']').forEach(c=>c.checked=false)"
                        class="sc-btn scq-skins-n40">Deselect All</button>
            </div>

            <table class="sc-table scq-skins-n18">
                <thead>
                    <tr>
                        <th class="scq-skins-n19"></th>
                        <th>Skin</th>
                        <th>Version</th>
                        <th>Status</th>
                        <th>In Registry</th>
                        <th>Screenshot URL</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($repo_skins as $slug => $meta):
                    $in_registry    = isset($existing_registry['skins'][$slug]);
                    $reg_version    = $existing_registry['skins'][$slug]['version'] ?? null;
                    $reg_screenshot = $existing_registry['skins'][$slug]['screenshot'] ?? '';
                    $needs_update   = $in_registry && $reg_version !== $meta['version'];
                    $status_class   = match($meta['status']) {
                        'stable'      => 'sc-status--ok',
                        'beta'        => 'sc-status--warn',
                        'development' => 'sc-status--dim',
                        default       => '',
                    };
                ?>
                    <tr>
                        <td class="scq-skins-n20">
                            <input type="checkbox" name="skins[]"
                                   value="<?php echo htmlspecialchars($slug); ?>"
                                   id="skin_<?php echo htmlspecialchars($slug); ?>"
                                   data-updated="<?php echo $needs_update ? '1' : '0'; ?>"
                                   <?php echo ($in_registry || $meta['status'] === 'stable') ? 'checked' : ''; ?>>
                        </td>
                        <td>
                            <label for="skin_<?php echo htmlspecialchars($slug); ?>" class="scq-skins-n41">
                                <strong><?php echo htmlspecialchars($meta['name']); ?></strong><br>
                                <span class="sc-dim scq-skins-n21"><?php echo htmlspecialchars($slug); ?></span>
                            </label>
                            <?php if (!empty($meta['description'])): ?>
                                <div class="scq-skins-n22">
                                    <?php echo htmlspecialchars($meta['description']); ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="scq-skins-n23">
                            <?php echo htmlspecialchars($meta['version']); ?>
                            <?php if ($needs_update): ?>
                                <span class="sc-status--warn scq-skins-n42">
                                    (was <?php echo htmlspecialchars($reg_version); ?>)
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="<?php echo $status_class; ?> scq-skins-n43">
                                <?php echo htmlspecialchars($meta['status']); ?>
                            </span>
                        </td>
                        <td class="scq-skins-n24">
                            <?php if ($in_registry): ?>
                                <span class="sc-status--ok">✓</span>
                            <?php else: ?>
                                <span class="sc-dim">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <input type="text" name="screenshot[<?php echo htmlspecialchars($slug); ?>]"
                                   value="<?php echo htmlspecialchars($reg_screenshot); ?>"
                                   placeholder="https://snapsmack.ca/releases/skins/screenshots/<?php echo htmlspecialchars($slug); ?>.png"
                                   class="scq-skins-n25">
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <div class="scq-skins-n26">
                <button type="submit" name="package" value="1" class="sc-btn sc-btn--primary">
                    Package Selected Skins
                </button>
                <a href="sc-skins.php" class="sc-btn">← Change Ref</a>
                <span class="sc-dim scq-skins-n27">
                    Output: <code><?php echo htmlspecialchars($feed_dir . '/'); ?></code>
                </span>
            </div>
        </form>
    </div>

<?php // ── Phase 3: results ──────────────────────────────────────────────── ?>
<?php elseif ($phase === 'results'): ?>

    <div class="sc-card">
        <h2 class="sc-card-title">Build Results</h2>
        <?php if ($ref !== ''): ?>
            <p class="sc-dim">Packaged from commit <code><?php echo htmlspecialchars($ref); ?></code>,
                <?php echo $source_release !== '' ? 'SnapSmack ' . htmlspecialchars($source_release) : 'release not identified'; ?>.</p>
        <?php endif; ?>

        <?php foreach ($build_errors as $err): ?>
            <div class="sc-alert sc-alert--error"><?php echo htmlspecialchars($err); ?></div>
        <?php endforeach; ?>

        <?php foreach ($build_results as $r): ?>
            <?php if ($r['ok']): ?>
                <div class="sc-alert sc-alert--ok scq-skins-n28">
                    <strong><?php echo htmlspecialchars($r['name']); ?></strong>
                    — <?php echo htmlspecialchars($r['zip_name']); ?>
                    (<?php echo round($r['zip_size'] / 1024, 1); ?> KB,
                     <?php echo $r['files']; ?> files)<br>
                    <span class="sc-dim scq-skins-n29">
                        sig: <?php echo htmlspecialchars($r['signature']); ?>
                    </span>
                </div>
            <?php else: ?>
                <div class="sc-alert sc-alert--error scq-skins-n30">
                    <strong><?php echo htmlspecialchars($r['slug']); ?></strong>
                    — <?php echo htmlspecialchars($r['msg']); ?>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>

        <?php if (!empty($build_results) && empty($build_errors)): ?>
            <p class="scq-skins-n44">
                ✓ Registry updated: <code><?php echo htmlspecialchars($registry_path); ?></code>
            </p>
            <p class="sc-dim scq-skins-n31">
                <?php echo $feed_label; ?> registry URL: <a href="<?php echo htmlspecialchars(rtrim(RELEASES_URL, '/') . '/skins/' . $feed_json); ?>"
                    target="_blank"><?php echo htmlspecialchars(rtrim(RELEASES_URL, '/') . '/skins/' . $feed_json); ?></a>
            </p>
        <?php endif; ?>

        <div class="scq-skins-n32">
            <a href="sc-skins.php?feed=<?php echo $feed_param; ?>" class="sc-btn">← Package More Skins</a>
        </div>
    </div>

<?php endif; ?>

<?php // ── Current registry ───────────────────────────────────────────────── ?>
<?php if ($preflight_ok && !empty($existing_registry['skins']) && $phase !== 'results'): ?>
    <div class="sc-card scq-skins-n33">
        <h2 class="sc-card-title">
            Current <?php echo $feed_label; ?> Registry
            <a href="sc-skins.php?feed=<?php echo $feed === 'dev' ? 'stable' : 'development'; ?>" class="sc-dim scq-skins-n34">(show <?php echo $feed === 'dev' ? 'stable' : 'development'; ?>)</a>
            <?php if ($existing_registry['generated']): ?>
                <span class="sc-dim scq-skins-n34">
                    — generated <?php echo htmlspecialchars($existing_registry['generated']); ?>
                </span>
            <?php endif; ?>
        </h2>
        <table class="sc-table scq-skins-n35">
            <thead>
                <tr>
                    <th>Slug</th><th>Name</th><th>Version</th><th>Status</th><th>Download</th><th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($existing_registry['skins'] as $slug => $entry): ?>
                <tr>
                    <td class="sc-dim"><?php echo htmlspecialchars($slug); ?></td>
                    <td><?php echo htmlspecialchars($entry['name'] ?? $slug); ?></td>
                    <td><?php echo htmlspecialchars($entry['version'] ?? '—'); ?></td>
                    <td class="scq-skins-n45">
                        <?php echo htmlspecialchars($entry['status'] ?? '—'); ?>
                    </td>
                    <td class="scq-skins-n46">
                        <?php if (!empty($entry['download_url'])): ?>
                            <a href="<?php echo htmlspecialchars($entry['download_url']); ?>" target="_blank" class="scq-skins-n47">
                                <?php echo htmlspecialchars(basename($entry['download_url'])); ?>
                            </a>
                            <?php if (!empty($entry['download_size'])): ?>
                                <span class="sc-dim">(<?php echo round($entry['download_size'] / 1024, 1); ?> KB)</span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="sc-dim">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="scq-skins-n48">
                        <?php if ($feed === 'dev' && ($entry['status'] ?? '') === 'stable'
                            && isset($entry['source_commit'], $entry['package_sha256'])): ?>
                            <form method="POST" action="sc-skins.php" class="scq-skins-n49"
                                  onsubmit="return confirm('Publish this dev release as the next stable version?');">
                                <input type="hidden" name="package" value="1">
                                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_skins_csrf, ENT_QUOTES); ?>">
                                <input type="hidden" name="feed" value="stable">
                                <input type="hidden" name="ref" value="<?php echo htmlspecialchars($entry['source_commit'], ENT_QUOTES); ?>">
                                <input type="hidden" name="fetch_slug" value="<?php echo htmlspecialchars($slug, ENT_QUOTES); ?>">
                                <input type="hidden" name="promote_version" value="<?php echo htmlspecialchars($entry['version'], ENT_QUOTES); ?>">
                                <button type="submit" class="sc-btn">Promote to stable</button>
                            </form>
                        <?php endif; ?>
                        <form method="POST" action="sc-skins.php" class="scq-skins-n49"
                              onsubmit="return confirm('Remove \'<?php echo addslashes(htmlspecialchars($entry['name'] ?? $slug)); ?>\' from registry and delete its zip?');">
                            <input type="hidden" name="delete_skin" value="1">
                            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_skins_csrf, ENT_QUOTES); ?>">
                            <input type="hidden" name="slug" value="<?php echo htmlspecialchars($slug); ?>">
                            <input type="hidden" name="feed" value="<?php echo htmlspecialchars($feed_param); ?>">
                                                        <button type="submit" class="scq-skins-n50">DELETE</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="scq-skins-n51"><a href="<?php echo htmlspecialchars(rtrim(RELEASES_URL, '/') . '/skins/' . $feed_json); ?>" target="_blank" class="sc-dim scq-skins-n52">View <?php echo htmlspecialchars($feed_json); ?> ↗</a></p>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/sc-layout-bottom.php'; ?>
<?php // ===== SNAPSMACK EOF =====
