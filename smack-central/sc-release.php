<?php
/**
 * SMACK CENTRAL - Release Packager
 *
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be: // ===== SNAPSMACK EOF =====
 *
 * Fetches tags from GitHub, downloads the repo zip for the selected tag,
 * repackages it as a clean distributable zip (no local git or shell access
 * required), SHA-256 checksums it, signs the checksum with the Ed25519
 * private key, drops the zip in the releases directory, and publishes
 * releases/latest.json in the format the SnapSmack updater expects.
 */

require_once __DIR__ . '/sc-auth.php';
require_once __DIR__ . '/sc-release-sequence.php';
require_once __DIR__ . '/sc-release-paths.php';   // SS-1784: evidence / runtime-PNG rules
require_once __DIR__ . '/sc-release-signed.php';  // SS-1524: publish a package signed off this server
$sc_release_csrf = $_SESSION['sc_release_csrf'] ??= bin2hex(random_bytes(32));
$sc_active_nav = 'sc-release.php';
$sc_page_title = 'Release Packager';

// Shared hosts enforce short max_execution_time (often 30s). Release builds
// need to download a zip from GitHub; the tag list fetch needs a few seconds.
// Override here so the process isn't killed mid-flight.
@set_time_limit(300);

// ── GitHub config ─────────────────────────────────────────────────────────────
// Define SNAPSMACK_GITHUB_REPO / SNAPSMACK_GITHUB_TOKEN in sc-config.php to
// override these defaults. Token is optional but raises the rate limit from
// 60 → 5000 requests/hour.
if (!defined('SNAPSMACK_GITHUB_REPO'))  define('SNAPSMACK_GITHUB_REPO',  'baddaywithacamera/snapsmack');
if (!defined('SNAPSMACK_GITHUB_TOKEN')) define('SNAPSMACK_GITHUB_TOKEN', '');

// ── Preflight checks ──────────────────────────────────────────────────────────
$preflight = [];

if (!function_exists('sodium_crypto_sign_detached')) {
    $preflight[] = ['err', 'libsodium is not available. PHP 7.2+ with sodium extension required.'];
}
if (!class_exists('ZipArchive')) {
    $preflight[] = ['err', 'ZipArchive is not available. Install the php-zip extension.'];
}
if (!function_exists('curl_init') && !ini_get('allow_url_fopen')) {
    $preflight[] = ['err', 'No HTTP fetch method available. Enable curl or allow_url_fopen in php.ini.'];
}
// SS-1524: with the signing key moved to the owner's offline machine, this
// server cannot sign. That turns off the two server-signed builds below and
// nothing else; "Publish a signed release" verifies and needs no private key.
$sc_server_signing = defined('SMACK_RELEASE_PRIVKEY') && strlen(SMACK_RELEASE_PRIVKEY) === 128;
if (!$sc_server_signing) {
    $preflight[] = ['warn', 'No signing key on this server. Building here is off; use Publish a signed release with a package signed by PROTECT YOUR PACKAGE.'];
}
if (!defined('RELEASES_DIR') || RELEASES_DIR === '' || RELEASES_DIR === '/') {
    $preflight[] = ['err', 'RELEASES_DIR is not configured. Set it to the absolute server path of your releases folder in sc-config.php (e.g. /home/youruser/public_html/releases/).'];
} elseif (!is_dir(RELEASES_DIR)) {
    $preflight[] = ['warn', 'Releases directory does not exist: ' . RELEASES_DIR . '. Create it and make it web-accessible.'];
}

// ── Derive the Ed25519 public key from the private key ────────────────────────
// The sodium secret key is 64 bytes: [32-byte seed][32-byte public key].
// We extract the last 32 bytes to get the matching public key for release-pubkey.php.
$sc_derived_pubkey = '';
if (defined('SMACK_RELEASE_PRIVKEY') && strlen(SMACK_RELEASE_PRIVKEY) === 128) {
    try {
        $sk = sodium_hex2bin(SMACK_RELEASE_PRIVKEY);
        $sc_derived_pubkey = function_exists('sodium_crypto_sign_publickey_from_secretkey')
            ? sodium_bin2hex(sodium_crypto_sign_publickey_from_secretkey($sk))
            : sodium_bin2hex(substr($sk, 32, 32));
    } catch (Exception $e) {
        $sc_derived_pubkey = '';
    }
}

// ── Key sync check: derived pubkey must match core/release-pubkey.php ─────────
// If these differ, any package built here will be signed with a key that installs
// don't recognise — the update will fail with a signature mismatch. Block the build.
if ($sc_derived_pubkey) {
    $sc_release_pubkey_path = dirname(__DIR__) . '/core/release-pubkey.php';
    if (!file_exists($sc_release_pubkey_path)) {
        $preflight[] = ['warn', 'core/release-pubkey.php not found — cannot verify key sync. Expected at: ' . $sc_release_pubkey_path];
    } else {
        $sc_pubkey_src = file_get_contents($sc_release_pubkey_path);
        if (preg_match("/define\s*\(\s*'SNAPSMACK_RELEASE_PUBKEY'\s*,\s*'([0-9a-f]{64})'\s*\)/", $sc_pubkey_src, $_km)) {
            if ($_km[1] !== $sc_derived_pubkey) {
                $preflight[] = ['err',
                    'KEY MISMATCH — core/release-pubkey.php has ' . $_km[1] . ' ' .
                    'but sc-config.php derives ' . $sc_derived_pubkey . '. ' .
                    'Update core/release-pubkey.php to match before building a release, ' .
                    'or every install will reject the signature.'
                ];
            }
        } else {
            $preflight[] = ['warn', 'Could not parse SNAPSMACK_RELEASE_PUBKEY from core/release-pubkey.php — verify the file is not corrupted.'];
        }
    }
}

$preflight_ok = !array_filter($preflight, fn($p) => $p[0] === 'err');

// ── Helper: raw HTTP GET (curl preferred, file_get_contents fallback) ─────────
function sc_http_raw(string $url, array $extra_headers = [], int $timeout = 120): string|false {
    if (function_exists('curl_init')) {
        $ch   = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'SnapSmack-SC/0.7.3',
        ];
        if ($extra_headers) $opts[CURLOPT_HTTPHEADER] = $extra_headers;
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return ($body !== false && $code === 200) ? $body : false;
    }
    $ctx_opts = ['http' => ['timeout' => 120, 'user_agent' => 'SnapSmack-SC/0.7.3']];
    if ($extra_headers) $ctx_opts['http']['header'] = implode("\r\n", $extra_headers);
    return @file_get_contents($url, false, stream_context_create($ctx_opts));
}

// ── Helper: stream a URL to disk without buffering it in memory ────────────────
// The GitHub repo archive is ~220MB and FATALS a shared host's memory_limit when
// held as a PHP string (the old sc_http_raw() + file_put_contents() path). Proven
// locally: buffering 220MB dies under a 128MB limit; streaming peaks at +0MB.
if (!function_exists('sc_download_to_file')) {
    function sc_download_to_file(string $url, string $dest, array $extra_headers = [], int $timeout = 600): bool {
        @set_time_limit($timeout + 60);   // don't let PHP's clock kill a live transfer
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
                CURLOPT_USERAGENT       => 'SnapSmack-SC/0.7.3',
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

        $ctx = stream_context_create(['http' => [
            'timeout'         => $timeout,
            'user_agent'      => 'SnapSmack-SC/0.7.3',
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

// ── Helper: GitHub API GET → decoded array ────────────────────────────────────
function sc_github_get(string $endpoint): array|false {
    $headers = ['Accept: application/vnd.github.v3+json', 'User-Agent: SnapSmack-SC/0.7.3'];
    if (SNAPSMACK_GITHUB_TOKEN) {
        $headers[] = 'Authorization: token ' . SNAPSMACK_GITHUB_TOKEN;
    }
    // 15s timeout for API calls — short enough to fail fast on page load,
    // long enough to handle a slow response. Zip downloads use the default 120s.
    $body = sc_http_raw('https://api.github.com/' . ltrim($endpoint, '/'), $headers, 15);
    if ($body === false) return false;
    $data = json_decode($body, true);
    return is_array($data) ? $data : false;
}

/** Resolve a tag to the exact commit GitHub will archive. */
function sc_tag_commit(string $tag, ?array &$annotation = null): string {
    $ref = sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . '/git/ref/tags/' . rawurlencode($tag));
    if (!is_array($ref) || !is_array($ref['object'] ?? null)) return '';
    $object = $ref['object'];
    if (($object['type'] ?? '') === 'commit') return (string)($object['sha'] ?? '');
    if (($object['type'] ?? '') === 'tag' && !empty($object['sha'])) {
        $tag_object = sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . '/git/tags/' . rawurlencode((string)$object['sha']));
        if (is_array($tag_object) && ($tag_object['object']['type'] ?? '') === 'commit') {
            $note = json_decode((string)($tag_object['message'] ?? ''), true);
            $annotation = is_array($note) ? $note : null;
            return (string)($tag_object['object']['sha'] ?? '');
        }
    }
    return '';
}

/**
 * Permanent on-disk release ledger. Deleting a zip/history row must never make
 * a public identifier reusable.
 */
function sc_declared_release_identifiers(): array {
    $path = __DIR__ . '/release-identifier-declarations.ndjson';
    if (!is_file($path)) return [];
    $entries = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        $version = is_array($entry) ? trim((string)($entry['version'] ?? '')) : '';
        if ($version === '' || isset($entries[$version])) continue;
        $entries[$version] = $entry;
    }
    return $entries;
}

function sc_release_ledger(): array {
    $path = rtrim(RELEASES_DIR, '/') . '/release-identifiers.json';
    $decoded = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
    $ledger = is_array($decoded) ? $decoded : [];
    return $ledger + sc_declared_release_identifiers();
}

function sc_release_identifier_used(string $version): bool {
    if (isset(sc_release_ledger()[$version])) return true;
    $zip = rtrim(RELEASES_DIR, '/') . '/snapsmack-' . preg_replace('/[^a-zA-Z0-9._\-]/', '', $version) . '.zip';
    if (is_file($zip)) return true;
    try {
        if (sc_dev_release_number($version) !== null) {
            $s=sc_db()->prepare('SELECT COUNT(*) FROM sc_dev_builds WHERE version=?');$s->execute([$version]);
        } else {
            $s=sc_db()->prepare('SELECT COUNT(*) FROM sc_releases WHERE version=?');$s->execute([$version]);
        }
        return (int)$s->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}

function sc_record_release_identifier(string $track, string $version, string $tag, string $commit,
                                      string $checksum, string $signature): bool {
    $path = rtrim(RELEASES_DIR, '/') . '/release-identifiers.json';
    $ledger = sc_release_ledger();
    if (isset($ledger[$version])) return false;
    $ledger[$version] = ['track'=>$track,'tag'=>$tag,'source_commit'=>$commit,
        'checksum_sha256'=>$checksum,'signature'=>$signature,'published_at'=>gmdate('c')];
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(8));
    $json = json_encode($ledger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || file_put_contents($tmp,$json,LOCK_EX)===false) return false;
    if (!@rename($tmp,$path)) { @unlink($tmp); return false; }
    return true;
}

/**
 * Remove superseded packages for one release track while preserving its current
 * manifest target. The immutable identifier ledger and Git tags are never
 * changed, so deleted version numbers remain permanently retired.
 *
 * @return array{ok:bool,deleted:int,msg:string}
 */
function sc_delete_older_release_versions(PDO $db, string $track): array {
    if (!in_array($track, ['stable', 'dev'], true)) {
        return ['ok' => false, 'deleted' => 0, 'msg' => 'Unknown release track.'];
    }

    $table = $track === 'dev' ? 'sc_dev_builds' : 'sc_releases';
    $manifest_name = $track === 'dev' ? 'latest-dev.json' : 'latest.json';
    $order = $track === 'dev' ? 'id DESC' : 'is_latest DESC, id DESC';
    $rows = $db->query("SELECT id, version, download_url FROM {$table} ORDER BY {$order}")
        ->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return ['ok' => false, 'deleted' => 0, 'msg' => 'No release exists to preserve.'];
    }

    $keep = $rows[0];
    $keep_file = basename((string)$keep['download_url']);
    $manifest_path = rtrim(RELEASES_DIR, '/') . '/' . $manifest_name;
    $manifest = is_file($manifest_path)
        ? json_decode((string)file_get_contents($manifest_path), true)
        : null;
    $manifest_file = is_array($manifest) ? basename((string)($manifest['download_url'] ?? '')) : '';
    if ($keep_file === '' || $manifest_file === '' || !hash_equals($keep_file, $manifest_file)) {
        return [
            'ok' => false,
            'deleted' => 0,
            'msg' => "Cleanup refused: {$manifest_name} does not match the newest {$track} history row.",
        ];
    }

    $delete_files = [];
    foreach (array_slice($rows, 1) as $row) {
        $name = basename((string)$row['download_url']);
        if ($name !== '' && $name !== $keep_file) $delete_files[$name] = true;
    }

    // History is intentionally capped, so include older packages that no longer
    // have a visible/database row. Only exact CMS version package names qualify.
    foreach (glob(rtrim(RELEASES_DIR, '/') . '/snapsmack-*.zip') ?: [] as $path) {
        $name = basename($path);
        if (!preg_match('/^snapsmack-(\d+\.\d+\.\d+)(D)?\.zip$/i', $name, $m)) continue;
        $is_dev = !empty($m[2]);
        if (($track === 'dev') !== $is_dev || $name === $keep_file) continue;
        $delete_files[$name] = true;
    }

    foreach (array_keys($delete_files) as $name) {
        $path = rtrim(RELEASES_DIR, '/') . '/' . $name;
        if (is_file($path) && !@unlink($path)) {
            return ['ok' => false, 'deleted' => 0, 'msg' => "Could not delete {$name}; history was left intact."];
        }
    }

    $keep_id = (int)$keep['id'];
    $stmt = $db->prepare("DELETE FROM {$table} WHERE id <> ?");
    $stmt->execute([$keep_id]);
    return [
        'ok' => true,
        'deleted' => count($delete_files),
        'msg' => count($delete_files)
            ? 'Deleted ' . count($delete_files) . " older {$track} package(s); kept {$keep_file}."
            : "No older {$track} packages were present; kept {$keep_file}.",
    ];
}

/**
 * Report predecessor drift without blocking a release. Version sequencing is
 * an operator workflow concern; an emergency/current build must never require
 * packaging and deploying an obsolete intermediate build first.
 */
function sc_dev_sequence_notice(PDO $db, string $requested): string {
    $predecessor = sc_dev_predecessor($requested);
    if ($predecessor === null) {
        return sc_dev_sequence_refusal($requested, false, false, []);
    }

    $packaged = false;
    try {
        $q = $db->prepare('SELECT COUNT(*) FROM sc_dev_builds WHERE version = ?');
        $q->execute([$predecessor]);
        $packaged = (int)$q->fetchColumn() > 0;
    } catch (Throwable $e) {
        // Fail closed: an unreadable history is not proof of a package.
    }

    $recorded = isset(sc_release_ledger()[$predecessor]);
    $fleet_versions = [];
    try {
        $q = $db->query(
            "SELECT version FROM sc_phone_home
             WHERE track = 'dev' AND last_seen >= DATE_SUB(NOW(), INTERVAL 90 DAY)
             ORDER BY uid"
        );
        $fleet_versions = array_values(array_filter(array_map(
            static fn ($row): string => trim((string)($row['version'] ?? '')),
            $q->fetchAll(PDO::FETCH_ASSOC)
        )));
    } catch (Throwable $e) {
        // Fail closed: an unreadable fleet is not proof of deployment.
    }

    return sc_dev_sequence_refusal($requested, $packaged, $recorded, $fleet_versions);
}

// ── Helper: list tags from GitHub (sorted newest-first by version) ────────────
// Only returns tags in the current three-segment numeric semver format
// (e.g. v0.7.17). Old letter-suffix tags (v0.7.9P) and companion-tool
// tags (vSYBU-*, vSUYB-*) are silently excluded. Returns at most 3 tags.
// Every release tag name (every tag starting with "v"), in ONE request: GitHub's
// matching-refs answer is not paged (1,303 refs, about 550 KB, on 18 Dec 2026). A good
// answer is kept for the rest of the page load, so both lists cost one request; a failed
// one is not kept, so a failed load asks twice (once per list) and shows the error. FALSE on any failure, and on any answer that is not a list of tag refs:
// GitHub's own refusals (a rate limit, a bad token) arrive as readable JSON objects, and
// must never be shown as if they were an empty or a partial list.
function sc_all_tag_names(): array|false {
    static $names = null;
    if ($names !== null) return $names;
    $data = sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . '/git/matching-refs/tags/v');
    if (!is_array($data) || !array_is_list($data)) return false;
    $all = [];
    foreach ($data as $ref) {
        $name = is_array($ref) ? ($ref['ref'] ?? null) : null;
        if (!is_string($name) || !str_starts_with($name, 'refs/tags/')) return false;
        $all[] = substr($name, strlen('refs/tags/'));
    }
    return $names = $all;
}

function sc_list_tags(): array|false {
    // The newest three stable tags (plain vX.Y.Z), picked from every release tag.
    // It used to stop at the first three stable tags it met, which are only the newest if
    // GitHub happens to list newest first. FALSE when the tags could not be read, so the
    // page shows an error; an empty list means the read worked and no stable tag exists.
    $names = sc_all_tag_names();
    if ($names === false) return false;
    $stable = [];
    foreach ($names as $t) {
        if (preg_match('/^v?\d+\.\d+\.\d+$/i', $t)) $stable[] = $t;
    }

    // Sort descending by version_compare (plain semver — no normalisation needed).
    usort($stable, function ($a, $b): int {
        return version_compare(ltrim($b, 'vV'), ltrim($a, 'vV'));
    });

    // Expose only the three most recent releases.
    return array_slice($stable, 0, 3);
}

// ── Helper: list BITCHIN' (D-suffix) dev tags from GitHub ────────────────────
// Returns vX.Y.ZD tags (and their hotfixes) sorted newest-first. At most 3. FALSE when
// the tags could not be read. It reads every release tag (sc_all_tag_names): a partial
// read once dropped the newest dev builds from the packager list (v0.7.644D–647D went
// missing on 2026-09-05), and the newest tag can be anywhere in GitHub's order.
function sc_list_dev_tags(): array|false {
    // Every release tag, not the first ten pages: the repo passed 1,000 tags.
    $names = sc_all_tag_names();
    if ($names === false) return false;                 // shown as a failure, never as "no tags"
    $tags = [];
    foreach ($names as $t) {
        // Keep only D-suffix dev tags (e.g. v0.7.184D).
        if (sc_dev_release_number($t) !== null) $tags[] = $t;
    }

    // Sort the regular dev base and its hotfixes together.
    usort($tags, function ($a, $b): int {
        return sc_dev_release_number($b) <=> sc_dev_release_number($a);
    });

    return array_slice($tags, 0, 3);
}

// ── Helper: file changes between two tags via GitHub compare API ──────────────
function sc_file_changes(string $from_tag, string $to_tag): array {
    $from = urlencode($from_tag);
    $to   = urlencode($to_tag);
    $data = sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . "/compare/{$from}...{$to}");
    $added = $modified = $removed = [];
    if (!is_array($data) || empty($data['files'])) {
        return ['added' => [], 'modified' => [], 'removed' => []];
    }
    foreach ($data['files'] as $f) {
        $name   = $f['filename'] ?? '';
        $status = $f['status']   ?? '';
        match ($status) {
            'added'    => $added[]    = $name,
            'modified' => $modified[] = $name,
            'removed'  => $removed[]  = $name,
            'renamed'  => $modified[] = $name, // treat renames as modified (new path)
            default    => null,
        };
    }
    return ['added' => $added, 'modified' => $modified, 'removed' => $removed];
}

// ── Helper: canonical schema completeness audit ───────────────────────────────
/**
 * Audit PHP files inside a release zip against a canonical schema SQL string.
 *
 * Scans every .php entry in the zip (excluding smack-central/ and vendor/)
 * for SQL keyword + snap_* table-name references, then checks each referenced
 * table exists in the canonical schema.
 *
 * @param  string $schema_sql  Contents of snapsmack_canonical.sql
 * @param  string $zip_path    Path to the release zip to inspect
 * @return array{
 *   missing:      string[],   // tables in PHP but NOT in schema
 *   schema_count: int,        // tables defined in schema
 *   ref_count:    int,        // unique snap_* tables referenced in PHP
 * }
 */
function sc_audit_schema_completeness(string $schema_sql, string $zip_path): array {
    // Parse schema: collect every CREATE TABLE name
    $schema_tables = [];
    preg_match_all(
        '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?(snap_[a-z_]+)[`"]?/i',
        $schema_sql,
        $sm
    );
    foreach ($sm[1] as $t) {
        $schema_tables[strtolower($t)] = true;
    }

    // Scan PHP string literals and interpolated string segments for SQL.
    $table_ref_pattern =
        '/\b(?:DELETE\s+FROM|FROM|JOIN|INTO|UPDATE|ALTER\s+TABLE|TRUNCATE(?:\s+TABLE)?|' .
        'CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?)\s+[`"]?(snap_[a-z_]+)[`"]?/i';

    $refs    = [];
    $reader  = new ZipArchive();
    $skip    = ['smack-central/', 'vendor/', 'node_modules/'];

    if ($reader->open($zip_path) === true) {
        for ($i = 0; $i < $reader->numFiles; $i++) {
            $entry = $reader->getNameIndex($i);
            if (!str_ends_with($entry, '.php')) continue;

            $skip_this = false;
            foreach ($skip as $s) {
                if (str_contains($entry, $s)) { $skip_this = true; break; }
            }
            if ($skip_this) continue;

            $src = $reader->getFromIndex($i);
            if ($src === false) continue;

            foreach (token_get_all($src) as $token) {
                if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                preg_match_all($table_ref_pattern, $token[1], $m);
                foreach ($m[1] as $t) {
                    $refs[strtolower($t)] = true;
                }
            }
        }
        $reader->close();
    }

    // The directory hub provisions these in directory-api.php and cron-directory-feeds.php.
    $directory_role_tables = ['snap_directory_listings', 'snap_directory_feed_items'];
    $missing = [];
    foreach (array_keys($refs) as $table) {
        if (!isset($schema_tables[$table]) && !in_array($table, $directory_role_tables, true)) {
            $missing[] = $table;
        }
    }
    sort($missing);

    return [
        'missing'      => $missing,
        'schema_count' => count($schema_tables),
        'ref_count'    => count($refs),
    ];
}

// ── Helper: download GitHub tag zip and repackage as clean release zip ────────
// GitHub zips include a wrapper directory (e.g. "snapsmack-0.7.1/"). This
// function strips that prefix so the release zip contains files at their
// actual paths, matching what git archive would have produced.
/**
 * Download the GitHub tag zip and repackage it as a clean release zip.
 *
 * @param string $tag           Git tag to download (e.g. "v0.7.2")
 * @param string $zip_dest      Where to write the release zip
 * @param array  $include_files Differential file list (added + modified paths,
 *                              relative to repo root). When non-empty, ONLY
 *                              these files are included — differential release.
 *                              When empty, all files are included (full release,
 *                              first-release fallback).
 */
function sc_build_release_zip(string $tag, string $zip_dest, array $include_files = [],
                              string $distribution = 'blog', string $source_commit = ''): array {
    $source = $source_commit === '' ? 'refs/tags/' . urlencode($tag) : rawurlencode($source_commit);
    $url     = 'https://github.com/' . SNAPSMACK_GITHUB_REPO . '/archive/' . $source . '.zip';
    $tmp_src = sys_get_temp_dir() . '/sc_gh_' . bin2hex(random_bytes(16)) . '.zip';
    // Stream to disk — the archive is ~220MB and buffering it in memory fatals a
    // shared host's memory_limit. See sc_download_to_file().
    if (!sc_download_to_file($url, $tmp_src)) {
        @unlink($tmp_src);
        return ['ok' => false, 'msg' => 'Could not download the tag zip from GitHub (~220MB — a shared host may be timing out or low on memory/disk). Check outbound HTTPS access and that the tag exists.'];
    }
    $dl_kb = round(filesize($tmp_src) / 1024);

    $src = new ZipArchive();
    if ($src->open($tmp_src) !== true) {
        @unlink($tmp_src);
        return ['ok' => false, 'msg' => 'Could not open downloaded zip — file may be corrupt.'];
    }

    // Detect the wrapper prefix e.g. "snapsmack-0.7.2/"
    $prefix = '';
    for ($i = 0; $i < $src->numFiles; $i++) {
        $n = $src->getNameIndex($i);
        if (str_ends_with($n, '/') && substr_count(rtrim($n, '/'), '/') === 0) {
            $prefix = $n;
            break;
        }
    }

    // GRAMOFSMACK native-client authoring is a core capability. Refuse to
    // publish a tag whose Pixelix front door exists only in a local worktree.
    if ($distribution === 'blog') {
        $pixelix_required = [
            'pixelfed-api.php',
            'core/gram-client-authoring.php',
            'core/htaccess-template',
        ];
        foreach ($pixelix_required as $required) {
            if ($src->locateName($prefix . $required) === false) {
                $src->close();
                @unlink($tmp_src);
                return ['ok' => false, 'msg' => 'Tagged source is missing required Pixelix runtime file: ' . $required];
            }
        }
        $pixelix_htaccess = $src->getFromName($prefix . 'core/htaccess-template');
        if ($pixelix_htaccess === false
            || !str_contains($pixelix_htaccess, 'pixelfed-api.php?route=api/v$1/$2')
            || !str_contains($pixelix_htaccess, 'pixelfed-api.php?route=oauth/$1')) {
            $src->close();
            @unlink($tmp_src);
            return ['ok' => false, 'msg' => 'Tagged htaccess template is missing required Pixelix API/OAuth routes.'];
        }
    }

    $dst = new ZipArchive();
    if ($dst->open($zip_dest, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        $src->close();
        @unlink($tmp_src);
        return ['ok' => false, 'msg' => 'Could not create release zip at ' . $zip_dest . ' — check directory permissions.'];
    }

    // Safety exclusions — always skipped regardless of diff mode.
    // Base release ships ONLY 50-shades-of-noah-grey and new-horizon.
    // All other skins are tracked in git but distributed via the skin gallery.
    // Fonts are pre-installed and ship separately — never in the release zip.
    // Tools (suyb, sybu, etc.) are desktop companion apps, not web deployables.
    // To change what ships in the base release, edit this list and update
    // the skin registry table in CLAUDE.md.
    $always_exclude = [
        'assets/fonts/',
        // ── ALL skins — blanket exclude ──────────────────────────────────────
        // NO skin ships in the core release zip — not even 50-shades / new-horizon.
        // Fresh installs fetch the mode-appropriate skins from snapsmack.ca at
        // install time (releases/skins/install-manifest.php); everything else comes
        // via the Skin Packager. This is a BLANKET prefix, not a per-skin list, on
        // purpose: the old hand-maintained list silently shipped any skin nobody
        // remembered to add — which is exactly how AURORA auto-installed fleet-wide
        // in 0.7.263 (committed to skins/aurora/ but never added here). A new skin
        // can never leak into a core update again.
        'skins/',
        // Non-web directories
        'tools/',
        'projects/',
        'smack-central/',
        // ── Dev directories — SECAUDIT 055 ──────────────────────────────────
        // tests/ and wip/ were MISSING from this list and shipped to every
        // install, fleet-wide, for months; core/tests/ rode along because core/
        // is not excluded. SMACKBACK then folded them into the trusted baseline
        // (init_from_disk blesses whatever is on disk), so nothing ever fired.
        // The packaging loop also HARD-FAILS the build if any of these paths
        // reach the final zip — see the dev-dir tripwire after the copy loop.
        'tests/',
        '_review/',
        '_continuity/',
        'wip/',
        'core/tests/',
        '_spec/',
        'docs/',
        'screenshots/',
        'media_assets/',
        'secaudits/',
        'claude/',   // agents' working notes (SS-2043)
        // opaudits/ was MISSING here, and it is the same fault as tests/ and
        // wip/ above. A 1,331 KB evidence screenshot committed on 2026-10-26
        // made the release zip a third larger overnight — 2,710 KB at 0.7.952D,
        // 4,032 KB at 0.7.953D — and shipped a picture of the owner's own site
        // to every install. Audit reports are ABOUT the software, never IN it.
        'opaudits/',
        'migrations/',
        'database/',
        'data/',
        'logs/',      // runtime diagnostic output — web-denied, never shipped (diaglog.php recreates it on first write)
        'outputs/',   // dev scratch — never a runtime dir (no runtime code references it)
        'reference/',
        // Dev/meta files
        'CLAUDE.md',
        'CHANGELOG.md',
        'README.md',
        '.gitignore',
        // NOTE: core/release-pubkey.php is intentionally NOT excluded any more
        // (0.7.313). The PUBLIC release key now ships in the package so fresh
        // installs get it automatically. Only the private key stays secret.
        // One-off utility scripts — not part of a normal install
        'backfill-checksums.php',
        'backfill-thumbs.php',
        // Build artifacts at root
        'smack-central-current.zip',
        // ACME / Let's Encrypt challenge — server-specific
        '.well-known/',
    ];

    $differential = !empty($include_files);
    $include_set  = $differential ? array_flip($include_files) : [];

    // Files that must ship even when their parent directory is in $always_exclude.
    // The canonical schema SQL is needed on live servers so updater_canonical_diff()
    // can fall back to the on-disk copy when the remote URL is unavailable.
    $always_include = [
        'database/schema/snapsmack_canonical.sql',
        // The schema-v2 skin installer builds its CMS asset allowlist from this
        // catalog. Omitting it makes the fail-closed policy reject every skin
        // that declares a shared script or stylesheet.
        'assets/ASSET-INVENTORY.json',
        // Runtime files that are NOT an allowlisted extension (gate below) but
        // must ship: the updater reads protected_paths.json (core/updater.php,
        // UPDATER_PROTECTED_PATHS_FILE); install.php builds the live .htaccess
        // from core/htaccess-template (no extension).
        'protected_paths.json',
        'core/htaccess-template',
    ];

    $count   = 0;
    $skipped = 0;
    $smackback_files = [];   // SMACKBACK integrity manifest, built from the exact bytes shipped
    for ($i = 0; $i < $src->numFiles; $i++) {
        $name = $src->getNameIndex($i);
        $rel  = $prefix ? substr($name, strlen($prefix)) : $name;
        if ($rel === '' || str_ends_with($rel, '/')) continue;
        if (str_contains($rel, '..') || str_starts_with($rel, '/')) continue;
        // The two bootstrap files are distribution selectors. Never put the
        // wrong one inside an artifact or an update can reintroduce it.
        if ($distribution === 'blog' && $rel === 'fedup.php') { $skipped++; continue; }
        if ($distribution === 'fedistructure' && $rel === 'setup.php') { $skipped++; continue; }

        // Differential mode: only include files that changed
        if ($differential && !isset($include_set[$rel])) { $skipped++; continue; }

        if (sc_is_release_evidence_path($rel)) { $skipped++; continue; }

        // Force-include overrides the always_exclude list
        $force_include = in_array($rel, $always_include, true);

        // Safety exclusions — prefix match (skipped for force-included files)
        if (!$force_include) {
            foreach ($always_exclude as $excl) {
                if (str_starts_with($rel, $excl)) { $skipped++; continue 2; }
            }
        }

        // Filename-pattern exclusions
        $basename = basename($rel);
        // Strip key JSON files (service account keys etc.) from anywhere in the tree
        if (str_ends_with($basename, '.json') && str_contains($basename, 'key')) { $skipped++; continue; }
        // THE SNAPSMACK RELEASE CONTAINS NO SCREENSHOTS. Anywhere in the tree,
        // any image type, whatever the directory.
        //
        // Skins may carry images — textures, ornaments, backgrounds — and this
        // is not about them; the skin packager is a separate rail and leaves
        // them alone. This is the CORE zip, which every site downloads and
        // unzips. The more a server unzips, the more chances it has to hit a
        // resource limit, and a site that trips one installs nothing at all.
        //
        // The old rule only looked at skins/ and only at .png, so a 1,331 KB
        // audit screenshot in opaudits/ walked straight past it and made the
        // 0.7.953D package a third larger overnight. A rule that names one
        // directory is a rule that is waiting for the next directory.
        $screenshotish = str_contains($basename, 'screenshot') || str_contains($basename, 'screencapture');
        if ($screenshotish && preg_match('/\.(png|jpe?g|gif|webp|bmp|avif)$/', $basename) === 1) {
            $skipped++;
            continue;
        }

        // ── Allowlist gate (default-deny) ────────────────────────────────────
        // A web install ships ONLY runtime file types. Anything else — docs
        // (.md/.docx), lockfiles (package-lock.json), git/dev meta — is dropped
        // even when no denylist entry names it. This replaces the fragile
        // per-name denylist that let .githooks, BRANCHING.md and *.docx ride
        // into releases and then trip SMACKBACK as UNEXPECTED on every install.
        // Force-included runtime files (canonical SQL, protected_paths.json,
        // htaccess-template) are exempt above. .php cruft (backfill-*,
        // release-pubkey.php, install/setup) is still stripped by the name/dir
        // excludes — this allowlist only backstops the NON-.php leaks.
        if (!$force_include) {
            $allow_ext = ['php','css','js','txt','png','jpg','jpeg','gif','svg','ico','webp'];
            $rel_ext   = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (!in_array($rel_ext, $allow_ext, true)) { $skipped++; continue; }
        }

        $content = $src->getFromIndex($i);
        if ($content === false) continue;
        $dst->addFromString($rel, $content);
        $count++;

        // SMACKBACK: record hash/size/EOF for monitored source files (php/css/js) using
        // the SAME bytes written to the zip. core/smackback.php reads this on update
        // (smackback_init_manifest) to re-baseline. Mirrors smackback_should_monitor() +
        // smackback_get_eof_signature(). Without it, no manifest ships, the post-update
        // re-baseline is skipped, and every legitimately-changed file reads as TAMPERED.
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        if (in_array($ext, ['php', 'css', 'js'], true)
            && !str_ends_with($basename, '.min.js')
            && !str_ends_with($basename, '.min.css')
            && strpos($rel, 'fjGallery') === false
            && !in_array($basename, ['install.php', 'setup.php', 'fedup.php'], true) // self-delete post-install → false MISSING breach + lockout; ship in zip but NEVER in the manifest
            && !str_starts_with($rel, 'skins/')   // CORE manifest is core-only — skins are
                                                  // monitored via their own skin_id rows (Skin
                                                  // Packager). Keeping skin hashes out of the
                                                  // core baseline is what stops a core update
                                                  // false-breaching the fleet.
        ) {
            if ($content === '') {
                $eof_sig = null;
            } elseif (strpos($content, "\x00") !== false) {
                $eof_sig = 'NULL_BYTES';
            } else {
                $eof_sig   = null;
                $eof_lines = explode("\n", substr($content, -1024));
                for ($li = count($eof_lines) - 1; $li >= 0; $li--) {
                    $eof_line = rtrim($eof_lines[$li]);
                    if ($eof_line !== '') { $eof_sig = substr($eof_line, 0, 512); break; }
                }
            }
            $smackback_files[$rel] = [
                'hash'          => hash('sha256', $content),
                'size'          => strlen($content),
                'eof_signature' => $eof_sig,
            ];
        }
    }

    // ── Dev-dir tripwire (SECAUDIT 055) ─────────────────────────────────────
    // Hard-fail the build if any dev directory reached the final zip. The
    // excludes above should make this impossible; this catches a future edit
    // (or force-include) quietly re-shipping them — silence is how tests/ and
    // wip/ rode to 28 live installs for months.
    $dev_dir_tripwire = ['tests/', 'wip/', 'core/tests/', 'smack-central/', '_spec/',
        'opaudits/', 'secaudits/', 'claude/'];
    for ($i = 0; $i < $dst->numFiles; $i++) {
        $zrel = (string)$dst->getNameIndex($i);
        foreach ($dev_dir_tripwire as $ddt) {
            if (str_starts_with($zrel, $ddt)) {
                $dst->close();
                $src->close();
                @unlink($tmp_src);
                @unlink($zip_dest);   // never leave a poisoned half-built package behind
                return ['ok' => false, 'msg' => "BUILD REFUSED — dev path '{$zrel}' reached the release zip. Fix the exclude list; never ship dev directories (SECAUDIT 055)."];
            }
        }
        if (sc_release_zip_path_is_evidence($zrel)) {   // sc-release-paths.php; SS-1784
            $dst->close();
            $src->close();
            @unlink($tmp_src);
            @unlink($zip_dest);
            return ['ok' => false, 'msg' => "BUILD REFUSED — evidence path '{$zrel}' reached the release zip."];
        }
        // The release contains no screenshots. The filename rule above should
        // make this impossible; this refuses the build rather than shipping
        // quietly, because silence is how 1,331 KB rode to every install.
        $zbase = strtolower(basename($zrel));
        if ((str_contains($zbase, 'screenshot') || str_contains($zbase, 'screencapture'))
            && preg_match('/\.(png|jpe?g|gif|webp|bmp|avif)$/', $zbase) === 1) {
            $dst->close();
            $src->close();
            @unlink($tmp_src);
            @unlink($zip_dest);
            return ['ok' => false, 'msg' => "BUILD REFUSED — screenshot '{$zrel}' reached the release zip. The SnapSmack release contains no screenshots; serve them from this server instead."];
        }
    }

    // SMACKBACK: write the integrity manifest into the zip BEFORE closing, so it is part
    // of the package bytes — and therefore covered by the Ed25519 signature, which signs
    // the SHA-256 of the finished zip (Step 4 below). Parity with build-release.php.
    $dst->addFromString('smackback-manifest.json', json_encode([
        'smackback_version' => 1,
        'package_version'   => $tag,
        'generated_at'      => gmdate('Y-m-d\TH:i:s\Z'),
        'files'             => $smackback_files,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $src->close();
    $dst->close();
    @unlink($tmp_src);

    $mode = $differential ? "differential ({$count} changed files)" : "full ({$count} files)";
    return [
        'ok'  => true,
        'msg' => "Downloaded {$dl_kb} KB from GitHub, packaged {$mode}, skipped {$skipped}",
    ];
}

// sc_is_release_evidence_path() moved to sc-release-paths.php (SS-1784).

/** Compare compressed file counts and payload size with the previous release. */
function sc_release_zip_comparison(string $zip_path, string $previous_manifest): string {
    $candidate = new ZipArchive();
    if ($candidate->open($zip_path) !== true) return 'ZIP comparison unavailable: candidate could not be opened.';
    $candidate_size = filesize($zip_path);
    $summary = sprintf('ZIP: %d files, %.1f MiB', $candidate->numFiles, $candidate_size / 1048576);
    $manifest = is_file($previous_manifest) ? json_decode((string)file_get_contents($previous_manifest), true) : null;
    $previous_file = basename((string)parse_url((string)($manifest['download_url'] ?? ''), PHP_URL_PATH));
    $previous_path = dirname($previous_manifest) . '/' . $previous_file;
    $previous = new ZipArchive();
    if ($previous_file === '' || !is_file($previous_path) || realpath($previous_path) === realpath($zip_path)
        || $previous->open($previous_path) !== true) {
        $candidate->close();
        return $summary . '; previous ZIP unavailable.';
    }

    $previous_size = max(1, filesize($previous_path));
    $growth = ($candidate_size - $previous_size) / $previous_size;
    $summary .= sprintf(' vs %d files, %.1f MiB (%+.1f%%)', $previous->numFiles, $previous_size / 1048576, 100 * $growth);
    if ($growth > 0.10) {
        $added = [];
        for ($i = 0; $i < $candidate->numFiles; $i++) {
            $entry = $candidate->statIndex($i);
            $before = $previous->statName($entry['name']);
            $delta = $entry['comp_size'] - ($before['comp_size'] ?? 0);
            if ($delta > 0) $added[$entry['name']] = $delta;
        }
        arsort($added);
        $details = [];
        foreach (array_slice($added, 0, 5, true) as $path => $bytes) {
            $details[] = sprintf('%s (+%.1f KiB)', $path, $bytes / 1024);
        }
        $summary .= '; largest file increases: ' . ($details ? implode(', ', $details) : 'none');
    }
    $candidate->close();
    $previous->close();
    return $summary;
}

/**
 * Stamp a dev artifact with its D-suffixed runtime version and keep the
 * SMACKBACK baseline synchronized with the exact modified bytes.
 */
function sc_stamp_package_version(string $zip_path, string $version, string $version_full): array {
    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) {
        return ['ok' => false, 'msg' => 'Could not open package for version stamping.'];
    }
    $constants = $zip->getFromName('core/constants.php');
    $manifest_raw = $zip->getFromName('smackback-manifest.json');
    $manifest = is_string($manifest_raw) ? json_decode($manifest_raw, true) : null;
    if (!is_string($constants) || !is_array($manifest) || !is_array($manifest['files'] ?? null)) {
        $zip->close();
        return ['ok' => false, 'msg' => 'Package version inputs or SMACKBACK manifest are missing.'];
    }
    $dev = snap_dev_release_parts($version);
    if ($dev !== null && $dev[3] > 0) {
        $literal = preg_quote($version, '~');
        if (!preg_match("~SNAPSMACK_VERSION_SHORT',\s*'{$literal}'~", $constants)
            || !preg_match("~SNAPSMACK_VERSION',\s*'[^']*\b{$literal}'~", $constants)) {
            $zip->close();
            return ['ok' => false, 'msg' => 'Hotfix source version does not match the selected tag.'];
        }
    }
    $stamped = preg_replace(
        [
            "/define\\('SNAPSMACK_VERSION',\\s*'[^']+'\\)/",
            "/define\\('SNAPSMACK_VERSION_SHORT',\\s*'[^']+'\\)/",
        ],
        [
            "define('SNAPSMACK_VERSION', '" . addslashes($version_full) . "')",
            "define('SNAPSMACK_VERSION_SHORT', '" . addslashes($version) . "')",
        ],
        $constants
    );
    if (!is_string($stamped)) {
        $zip->close();
        return ['ok' => false, 'msg' => 'Could not stamp package version constants.'];
    }
    $eof = null;
    foreach (array_reverse(explode("\n", substr($stamped, -1024))) as $line) {
        if (rtrim($line) !== '') {
            $eof = substr(rtrim($line), 0, 512);
            break;
        }
    }
    $manifest['files']['core/constants.php'] = [
        'hash'          => hash('sha256', $stamped),
        'size'          => strlen($stamped),
        'eof_signature' => $eof,
    ];
    $zip->deleteName('core/constants.php');
    $zip->addFromString('core/constants.php', $stamped);
    $zip->deleteName('smackback-manifest.json');
    $zip->addFromString('smackback-manifest.json', json_encode(
        $manifest,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    ));
    $zip->close();
    return ['ok' => true, 'msg' => "Package stamped {$version}"];
}

/**
 * Build and sign the FEDISTRUCTURE sibling artifact from the same source tag.
 * It deliberately has its own manifest and bootstrap, but shares the release
 * key and source version with SnapSmack so the products cannot drift.
 */
function sc_build_fedistructure_release(string $tag, string $version, string $version_full,
                                        string $codename, string $released,
                                        string $requires_php, string $requires_mysql,
                                        array $changelog, string $signing_pubkey,
                                        string $track = 'stable', string $source_commit = ''): array {
    $zip_name = 'snapsmack-fedistructure-' . preg_replace('/[^a-zA-Z0-9._\-]/', '', $version) . '.zip';
    $zip_dest = rtrim(RELEASES_DIR, '/') . '/' . $zip_name;
    $dev = snap_dev_release_parts($version);
    $hotfix_commit = $dev !== null && $dev[3] > 0 ? $source_commit : '';
    $built = sc_build_release_zip($tag, $zip_dest, [], 'fedistructure', $hotfix_commit);
    if (!$built['ok']) return $built;
    if ($track === 'dev') {
        $stamped = sc_stamp_package_version($zip_dest, $version, $version_full);
        if (!$stamped['ok']) {
            @unlink($zip_dest);
            return $stamped;
        }
    }

    $zip = new ZipArchive();
    if ($zip->open($zip_dest) !== true) {
        return ['ok' => false, 'msg' => 'Could not open FEDISTRUCTURE zip for finalization.'];
    }
    $marker = "<?php\n/** SNAPSMACK FEDISTRUCTURE package marker. */\n"
            . "define('SNAPSMACK_DISTRIBUTION', 'fedistructure');\n"
            . "// ===== SNAPSMACK EOF =====\n";
    $zip->addFromString('core/fedistructure-package.php', $marker);
    $smackback_raw = $zip->getFromName('smackback-manifest.json');
    $smackback = is_string($smackback_raw) ? json_decode($smackback_raw, true) : null;
    if (!is_array($smackback) || !is_array($smackback['files'] ?? null)) {
        $zip->close();
        @unlink($zip_dest);
        return ['ok' => false, 'msg' => 'Could not extend the SMACKBACK manifest for FEDISTRUCTURE.'];
    }
    $smackback['files']['core/fedistructure-package.php'] = [
        'hash'          => hash('sha256', $marker),
        'size'          => strlen($marker),
        'eof_signature' => '// ===== SNAPSMACK EOF =====',
    ];
    $zip->deleteName('smackback-manifest.json');
    $zip->addFromString('smackback-manifest.json', json_encode(
        $smackback,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    ));
    $fedup = $zip->getFromName('fedup.php');
    if ($fedup === false) {
        $zip->close();
        @unlink($zip_dest);
        return ['ok' => false, 'msg' => 'fedup.php is absent from the FEDISTRUCTURE artifact.'];
    }
    if ($signing_pubkey !== '') {
        if (!preg_match(
            "/define\s*\(\s*'FEDUP_RELEASE_PUBKEY'\s*,\s*'[0-9a-fA-F]{64}'\s*\)/",
            $fedup
        )) {
            $zip->close();
            @unlink($zip_dest);
            return ['ok' => false, 'msg' => 'Could not locate the signing key in fedup.php.'];
        }
        $patched = preg_replace(
            "/define\s*\(\s*'FEDUP_RELEASE_PUBKEY'\s*,\s*'[0-9a-fA-F]{64}'\s*\)/",
            "define('FEDUP_RELEASE_PUBKEY', '{$signing_pubkey}')",
            $fedup
        );
        if (!is_string($patched)) {
            $zip->close();
            @unlink($zip_dest);
            return ['ok' => false, 'msg' => 'Could not inject the signing key into fedup.php.'];
        }
        $fedup = $patched;
    }
    if (file_put_contents(rtrim(RELEASES_DIR, '/') . '/fedup.php', $fedup, LOCK_EX) === false) {
        $zip->close();
        @unlink($zip_dest);
        return ['ok' => false, 'msg' => 'Could not publish the standalone fedup.php bootstrap.'];
    }
    $zip->deleteName('fedup.php');
    $zip->close();

    $checksum = hash_file('sha256', $zip_dest);
    if ($checksum === false) {
        @unlink($zip_dest);
        return ['ok' => false, 'msg' => 'Could not checksum the FEDISTRUCTURE artifact.'];
    }
    try {
        $signature = sodium_bin2hex(sodium_crypto_sign_detached(
            $checksum,
            sodium_hex2bin(SMACK_RELEASE_PRIVKEY)
        ));
    } catch (Throwable $e) {
        @unlink($zip_dest);
        return ['ok' => false, 'msg' => 'FEDISTRUCTURE signing failed: ' . $e->getMessage()];
    }

    $manifest = [
        'distribution'    => 'fedistructure',
        'version'         => $version,
        'version_full'    => $version_full,
        'codename'        => $codename,
        'released'        => $released,
        'download_url'    => rtrim(RELEASES_URL, '/') . '/' . $zip_name,
        'checksum_sha256' => $checksum,
        'signature'       => $signature,
        'signing_pubkey'  => $signing_pubkey,
        'changelog'       => $changelog,
        'requires_php'    => $requires_php,
        'requires_mysql'  => $requires_mysql,
        'download_size'   => filesize($zip_dest),
        'profiles'        => ['photo-challenge', 'daily-photo', 'smackcast'],
        'track'           => $track,
        'source_commit'   => $source_commit,
    ];
    $manifest_name = $track === 'dev'
        ? 'latest-fedistructure-dev.json'
        : 'latest-fedistructure.json';
    $manifest_path = rtrim(RELEASES_DIR, '/') . '/' . $manifest_name;
    if (file_put_contents($manifest_path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
        @unlink($zip_dest);
        return ['ok' => false, 'msg' => "Could not publish {$manifest_name}."];
    }
    return [
        'ok' => true,
        'msg' => "FEDISTRUCTURE artifact signed: {$zip_name}",
        'zip' => $zip_dest,
        'manifest' => $manifest_path,
    ];
}

// ── Request token for build and delete ────────────────────────────────────────
// Building a release or a development build, and deleting either, carry the
// page's request token, as the cleanup, key-rotation and signed-publish actions
// below already do. Without it the action is refused here, before anything is
// built or removed.
$sc_release_token_refused = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array((string)($_POST['action'] ?? ''), ['build', 'build_dev', 'delete_release', 'delete_dev_build'], true)) {
    $submitted_csrf = (string)($_POST['csrf'] ?? '');
    if ($submitted_csrf === '' || !hash_equals($sc_release_csrf, $submitted_csrf)) {
        $sc_release_token_refused = (string)$_POST['action'];
        $_POST['action'] = '';
        if ($sc_release_token_refused === 'delete_release' || $sc_release_token_refused === 'delete_dev_build') {
            $_SESSION['sc_release_cleanup'] = [
                'ok' => false,
                'deleted' => 0,
                'msg' => 'Delete refused: the form expired. Reload the page and try again.',
            ];
        }
    }
}

// ── POST: Delete release ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_release') {
    $del_tag = trim($_POST['del_tag'] ?? '');
    if ($del_tag) {
        $db  = sc_db();
        $rel = $db->prepare("SELECT download_url, is_latest FROM sc_releases WHERE git_tag = ? LIMIT 1");
        $rel->execute([$del_tag]);
        $row = $rel->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            // Remove the zip file from disk
            $zip_file = rtrim(RELEASES_DIR, '/') . '/' . basename($row['download_url']);
            if (file_exists($zip_file)) @unlink($zip_file);

            // Remove DB record
            $db->prepare("DELETE FROM sc_releases WHERE git_tag = ?")->execute([$del_tag]);

            // If we just deleted the latest, promote the next most recent
            if ($row['is_latest']) {
                $next = $db->query("SELECT git_tag FROM sc_releases ORDER BY id DESC LIMIT 1")->fetch();
                if ($next) {
                    $db->prepare("UPDATE sc_releases SET is_latest = 1 WHERE git_tag = ?")->execute([$next['git_tag']]);
                    // Rewrite latest.json
                    $latest = $db->prepare("SELECT * FROM sc_releases WHERE git_tag = ? LIMIT 1");
                    $latest->execute([$next['git_tag']]);
                    $lr = $latest->fetch(PDO::FETCH_ASSOC);
                    if ($lr) {
                        $json = json_encode([
                            'version'         => $lr['version'],
                            'version_full'    => $lr['version_full'],
                            'released'        => $lr['released_at'],
                            'download_url'    => $lr['download_url'],
                            'checksum_sha256' => $lr['checksum_sha256'],
                            'signature'       => $lr['signature'],
                            'changelog'       => array_filter(array_map('trim', explode("\n", $lr['changelog']))),
                            'requires_php'    => $lr['requires_php'],
                            'requires_mysql'  => $lr['requires_mysql'],
                            'schema_changes'  => (bool)$lr['schema_changes'],
                        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                        file_put_contents(rtrim(RELEASES_DIR, '/') . '/latest.json', $json);
                    }
                } else {
                    // No releases left — remove latest.json
                    @unlink(rtrim(RELEASES_DIR, '/') . '/latest.json');
                }
            }
        }
    }
    header('Location: sc-release.php');
    exit;
}

// ── POST: Delete dev build ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_dev_build') {
    $del_id = (int)($_POST['del_id'] ?? 0);
    if ($del_id > 0) {
        $db  = sc_db();
        $row = $db->prepare("SELECT download_url FROM sc_dev_builds WHERE id = ? LIMIT 1");
        $row->execute([$del_id]);
        $build = $row->fetch(PDO::FETCH_ASSOC);
        if ($build) {
            $zip_file = rtrim(RELEASES_DIR, '/') . '/' . basename($build['download_url']);
            if (file_exists($zip_file)) @unlink($zip_file);
            $db->prepare("DELETE FROM sc_dev_builds WHERE id = ?")->execute([$del_id]);
        }
    }
    header('Location: sc-release.php');
    exit;
}

// ── POST: Delete every older version on one track ────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_older_versions') {
    $track = (string)($_POST['track'] ?? '');
    $submitted_csrf = (string)($_POST['csrf'] ?? '');
    if ($submitted_csrf === '' || !hash_equals($sc_release_csrf, $submitted_csrf)) {
        $_SESSION['sc_release_cleanup'] = [
            'ok' => false,
            'deleted' => 0,
            'msg' => 'Cleanup refused: the form expired. Reload the page and try again.',
        ];
    } else try {
        $_SESSION['sc_release_cleanup'] = sc_delete_older_release_versions(sc_db(), $track);
    } catch (Throwable $e) {
        $_SESSION['sc_release_cleanup'] = [
            'ok' => false,
            'deleted' => 0,
            'msg' => 'Cleanup failed: ' . $e->getMessage(),
        ];
    }
    header('Location: sc-release.php');
    exit;
}

// ── POST: Publish or delete release-key rotation ─────────────────────────────
$rot_error = '';
$rot_ok    = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['publish_rotation'])) {
    $submitted_csrf = (string)($_POST['csrf'] ?? '');
    $new_pub        = strtolower(preg_replace('/[^0-9a-fA-F]/', '', $_POST['rotation_new_pubkey'] ?? ''));
    $old_pub        = strtolower(preg_replace('/[^0-9a-fA-F]/', '', $_POST['rotation_old_pubkey'] ?? ''));
    $issued_at      = trim((string)($_POST['rotation_issued_at'] ?? ''));
    $reason         = trim((string)($_POST['rotation_reason'] ?? ''));
    $sig_input      = strtolower(preg_replace('/[^0-9a-fA-F]/', '', $_POST['rotation_sig'] ?? ''));
    // SS-1524: or the two files PROTECT YOUR PACKAGE's offline rotation signer
    // wrote (tools/protect-the-package/ptp_rotation.py). Their bytes must be
    // exactly the blob rebuilt below, so what is published is what was signed.
    $rot_uploaded = null;
    $rot_file = static function (string $field): ?string {
        $f = $_FILES[$field] ?? null;
        return (is_array($f) && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string)$f['tmp_name']))
            ? (string)file_get_contents((string)$f['tmp_name']) : null;
    };
    $rot_json_upload = $rot_file('rotation_json_file');
    if ($rot_json_upload !== null) {
        $rot_fields = json_decode($rot_json_upload, true);
        $rot_uploaded = $rot_json_upload;
        // A field that is not text (or a file that is not a JSON object) becomes
        // '' and is refused by the checks below, never a TypeError (Muse 22103).
        $rot_text = static fn (string $k): string => (is_array($rot_fields) && is_string($rot_fields[$k] ?? null)) ? $rot_fields[$k] : '';
        $new_pub   = strtolower($rot_text('new_pubkey'));
        $old_pub   = strtolower($rot_text('old_pubkey'));
        $issued_at = $rot_text('issued_at');
        $reason    = $rot_text('reason');
        $sig_input = strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string)$rot_file('rotation_sig_file')));
    }
    // The new key must be the one this hub publishes with: derived from the
    // server key while there is one, otherwise the key in core/release-pubkey.php.
    $rot_expected = $sc_server_signing ? $sc_derived_pubkey
        : sc_signed_pinned_pubkey(dirname(__DIR__) . '/core/release-pubkey.php');

    $issued = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i:s\Z',
        $issued_at,
        new DateTimeZone('UTC')
    );
    $issued_valid = $issued instanceof DateTimeImmutable
        && $issued->format('Y-m-d\TH:i:s\Z') === $issued_at;

    if ($submitted_csrf === '' || !hash_equals($sc_release_csrf, $submitted_csrf)) {
        $rot_error = 'Rotation refused: the form expired. Reload the page and try again.';
    } elseif (strlen($new_pub) !== 64) {
        $rot_error = 'New pubkey must be exactly 64 hex characters.';
    } elseif ($rot_expected === '' || !hash_equals($rot_expected, $new_pub)) {
        $rot_error = $sc_server_signing
            ? 'New pubkey does not match the active release-signing private key. Stop and correct sc-config.php before rotating.'
            : 'New pubkey does not match core/release-pubkey.php on this hub. Put the new public key there before publishing the rotation.';
    } elseif (strlen($old_pub) !== 64) {
        $rot_error = 'Old pubkey must be exactly 64 hex characters.';
    } elseif (hash_equals($new_pub, $old_pub)) {
        $rot_error = 'New and old pubkeys must be different.';
    } elseif (!$issued_valid) {
        $rot_error = 'Rotation timestamp is missing or invalid. Reload the page and regenerate the blob.';
    } elseif (strlen($reason) > 240) {
        $rot_error = 'Rotation reason must be 240 characters or fewer.';
    } elseif (strlen($sig_input) !== 128) {
        $rot_error = 'Signature must be exactly 128 hex characters.';
    } else {
        // Rebuild the exact canonical blob shown in the browser. The submitted
        // timestamp is preserved so the bytes verified here are the bytes that
        // were signed offline; never replace it with the POST processing time.
        $rot_blob = json_encode([
            'new_pubkey' => $new_pub,
            'old_pubkey' => $old_pub,
            'issued_at'  => $issued_at,
            'reason'     => $reason,
        ], JSON_UNESCAPED_SLASHES);

        // This permanent root trust anchor must match SNAPSMACK_ROOT_PUBKEY in
        // core/updater.php on installed sites.
        $root_pub_hex = '3287b9b29257da6a307fc85b949c9dc52bc99c08a66db21e6fcbaab0fb324652';
        try {
            $valid = function_exists('sodium_crypto_sign_verify_detached')
                && sodium_crypto_sign_verify_detached(
                    sodium_hex2bin($sig_input),
                    $rot_blob,
                    sodium_hex2bin($root_pub_hex)
                );
        } catch (Throwable $e) {
            $valid = false;
        }

        if ($rot_uploaded !== null && $rot_uploaded !== $rot_blob) {
            $valid = false;
        }
        if (!$valid) {
            $rot_error = 'Signature did not verify against the fleet root public key. Re-sign the exact displayed blob and try again.';
        } else {
            $release_dir = rtrim(RELEASES_DIR, '/');
            $json_dst    = $release_dir . '/key-rotation.json';
            $sig_dst     = $release_dir . '/key-rotation.sig';
            try {
                $suffix   = bin2hex(random_bytes(8));
                $json_tmp = $json_dst . '.tmp-' . $suffix;
                $sig_tmp  = $sig_dst . '.tmp-' . $suffix;
                $written  = file_put_contents($json_tmp, $rot_blob, LOCK_EX) !== false
                    && file_put_contents($sig_tmp, $sig_input, LOCK_EX) !== false;
                $moved = $written
                    && @rename($sig_tmp, $sig_dst)
                    && @rename($json_tmp, $json_dst);
                if ($moved) {
                    $rot_ok = true;
                } else {
                    @unlink($json_tmp);
                    @unlink($sig_tmp);
                    // If only the signature moved, remove it unconditionally.
                    // A missing signature fails closed; a new signature beside
                    // an older JSON blob could otherwise create a mismatched pair.
                    @unlink($sig_dst);
                    $rot_error = 'Failed to publish both rotation files atomically. Check release-directory permissions.';
                }
            } catch (Throwable $e) {
                $rot_error = 'Failed to publish rotation files. Check release-directory permissions.';
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_rotation'])) {
    $submitted_csrf = (string)($_POST['csrf'] ?? '');
    if ($submitted_csrf === '' || !hash_equals($sc_release_csrf, $submitted_csrf)) {
        $rot_error = 'Rotation deletion refused: the form expired. Reload the page and try again.';
    } else {
        @unlink(rtrim(RELEASES_DIR, '/') . '/key-rotation.json');
        @unlink(rtrim(RELEASES_DIR, '/') . '/key-rotation.sig');
    }
}

// ── POST: Build release ───────────────────────────────────────────────────────
// ── AJAX: fetch and parse CHANGELOG.md for a given tag ───────────────────────
// Called by the packager JS instead of hitting raw.githubusercontent.com directly.
// Fetches by commit SHA (not tag ref) to bypass GitHub CDN tag-ref caching.
if (($_GET['action'] ?? '') === 'fetch_changelog') {
    header('Content-Type: application/json');
    $tag = preg_replace('/[^a-zA-Z0-9._\-]/', '', $_GET['tag'] ?? '');
    if ($tag === '') { echo json_encode(['ok' => false, 'error' => 'No tag']); exit; }

    // Resolve tag → commit SHA via API so we fetch by SHA, not tag ref.
    // Use git/refs/tags/{tag} (plural refs) — the correct GitHub REST API path.
    $ref_data = sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . '/git/refs/tags/' . urlencode($tag));
    $sha = '';
    if (is_array($ref_data)) {
        // git/refs/tags/{tag} returns a single object for an exact match,
        // but may return a numeric array if multiple refs match. Normalise.
        $ref = isset($ref_data[0]) ? $ref_data[0] : $ref_data;
        // Lightweight tag → commit SHA directly; annotated tag → dereference one more hop.
        if (($ref['object']['type'] ?? '') === 'tag') {
            $tag_data = sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . '/git/tags/' . ($ref['object']['sha'] ?? ''));
            $sha = $tag_data['object']['sha'] ?? '';
        } else {
            $sha = $ref['object']['sha'] ?? '';
        }
    }

    if ($sha === '') { echo json_encode(['ok' => false, 'error' => 'Could not resolve tag SHA']); exit; }

    $url  = 'https://raw.githubusercontent.com/' . SNAPSMACK_GITHUB_REPO . '/' . $sha . '/CHANGELOG.md';
    $body = sc_http_raw($url);
    if ($body === false) { echo json_encode(['ok' => false, 'error' => 'Could not fetch CHANGELOG.md']); exit; }

    // Extract only the section for the requested version — the full CHANGELOG is
    // ~200KB and returning it as a JSON blob truncates the response. Split on ##
    // headings, find the one that starts with the version number, return just that block.
    $version_bare = ltrim($tag, 'v'); // e.g. "0.7.93"
    $sections = preg_split('/^(?=## )/m', $body);
    $matched  = '';
    foreach ($sections as $section) {
        // Match "## 0.7.93" or "## 0.7.93 —" etc.
        if (preg_match('/^## ' . preg_quote($version_bare, '/') . '(\s|$)/m', $section)) {
            $matched = trim($section);
            break;
        }
    }
    if ($matched === '') {
        // Dev tags (e.g. 0.7.184D) won't have their own CHANGELOG entry — strip
        // the D suffix and fall back to the base version's section.
        $version_stripped = preg_replace('/D$/i', '', $version_bare);
        if ($version_stripped !== $version_bare) {
            foreach ($sections as $section) {
                if (preg_match('/^## ' . preg_quote($version_stripped, '/') . '(\s|$)/m', $section)) {
                    $matched = trim($section);
                    break;
                }
            }
        }
    }
    if ($matched === '') {
        // Version heading not found — return a short diagnostic rather than the full file
        echo json_encode(['ok' => false, 'error' => 'Version ' . $version_bare . ' not found in CHANGELOG.md']);
        exit;
    }

    echo json_encode(['ok' => true, 'content' => $matched]);
    exit;
}

$action           = $_POST['action'] ?? '';
$build_error      = '';
$build_log        = [];
$build_result     = null;
$dev_build_error  = '';
$dev_build_notice = '';
$dev_build_log    = [];
$dev_build_result = null;
$cleanup_result   = null;
if ($sc_release_token_refused === 'build') {
    $build_error = 'Reload the Release Packager page and try again.';
}
if ($sc_release_token_refused === 'build_dev') {
    $dev_build_error = 'Reload the Release Packager page and try again.';
}

// Retrieve flash results from session after redirect.
if (isset($_SESSION['sc_release_built'])) {
    $build_result = $_SESSION['sc_release_built'];
    unset($_SESSION['sc_release_built']);
}
if (isset($_SESSION['sc_dev_built'])) {
    $dev_build_result = $_SESSION['sc_dev_built'];
    unset($_SESSION['sc_dev_built']);
}
if (isset($_SESSION['sc_release_cleanup'])) {
    $cleanup_result = $_SESSION['sc_release_cleanup'];
    unset($_SESSION['sc_release_cleanup']);
}

if ($action === 'build' && $preflight_ok && !$sc_server_signing) {
    $build_error = 'This server has no signing key. Sign the release offline and use Publish a signed release.';
}
if ($action === 'build' && $preflight_ok && $sc_server_signing) {

    $tag            = trim($_POST['tag']            ?? '');
    $version        = trim($_POST['version']        ?? '');
    $version_full   = trim($_POST['version_full']   ?? '');
    $released       = trim($_POST['released']       ?? date('Y-m-d'));
    $requires_php   = trim($_POST['requires_php']   ?? '8.3');
    $requires_mysql = trim($_POST['requires_mysql'] ?? '5.7');
    $schema_changes = !empty($_POST['schema_changes']);
    $codename       = trim($_POST['codename']       ?? '');
    $changelog_raw  = trim($_POST['changelog'] ?? '');
    $changelog      = array_values(array_filter(array_map('trim', explode("\n", $changelog_raw))));

    // Validate
    if (!preg_match('/^[a-zA-Z0-9._\-]+$/', $tag)) {
        $build_error = 'Invalid tag format.';
    } elseif (sc_dev_release_number($tag) !== null || sc_dev_release_number($version) !== null) {
        $build_error = 'Stable releases require a plain tag and version. Use the BITCHIN panel for D builds.';
    } elseif (ltrim($tag, 'vV') !== $version) {
        $build_error = 'Stable tag and version do not match.';
    } elseif ($version === '' || $version_full === '') {
        $build_error = 'Version and Version Full are required.';
    } elseif (sc_release_identifier_used($version)) {
        $build_error = 'Release identifier already published. Published versions are immutable; use the next version.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $released)) {
        $build_error = 'Invalid release date.';
    }

    if (!$build_error) {
        $source_commit = sc_tag_commit($tag);
        if (!preg_match('/^[0-9a-f]{40}$/i',$source_commit)) {
            $build_error = 'Could not resolve the selected tag to one source commit.';
        }
    }

    if (!$build_error) {
        $zip_name = 'snapsmack-' . preg_replace('/[^a-zA-Z0-9._\-]/', '', $version) . '.zip';
        $zip_dest = rtrim(RELEASES_DIR, '/') . '/' . $zip_name;

        // Step 1: Diff — informational only. Always builds a full zip so installs
        // that skipped intermediate releases get every file. Diff is kept for
        // the build log, schema_changes auto-detection, and the DB file_changes record.
        $file_changes = ['added' => [], 'modified' => [], 'removed' => []];
        try {
            $prev = sc_db()->query("SELECT git_tag FROM sc_releases ORDER BY id DESC LIMIT 1")->fetch();
            if ($prev && $prev['git_tag'] !== $tag) {
                $build_log[]  = "→ Diffing {$prev['git_tag']}…{$tag} via GitHub API (informational)…";
                $file_changes = sc_file_changes($prev['git_tag'], $tag);
                $total        = count($file_changes['added']) + count($file_changes['modified']) + count($file_changes['removed']);
                $build_log[]  = "→ {$total} file(s) changed vs {$prev['git_tag']}";
            }
        } catch (Exception $e) {
            $build_log[] = "→ Diff skipped (" . $e->getMessage() . ")";
        }

        // Step 2: Download from GitHub + repackage as FULL zip (no file filter).
        // Full zips ensure every install — regardless of which versions were
        // skipped — receives a complete and consistent set of files.
        $build_log[] = "→ Downloading tag {$tag} from GitHub…";
        $zip_result  = sc_build_release_zip($tag, $zip_dest, []);
        $build_log[] = '→ ' . $zip_result['msg'];

        if (!$zip_result['ok']) {
            $build_error = $zip_result['msg'];
        } else {
            $build_log[] = '→ ' . sc_release_zip_comparison($zip_dest, rtrim(RELEASES_DIR, '/') . '/latest.json');
            // Step 2b: Inject current Ed25519 pubkey into setup.php inside the zip.
            // setup.php hardcodes SETUP_RELEASE_PUBKEY — if this is not refreshed at
            // build time it will go stale whenever the signing key changes, causing
            // every fresh install to fail signature verification.
            if ($sc_derived_pubkey) {
                $patcher = new ZipArchive();
                if ($patcher->open($zip_dest) === true) {
                    $setup_src = $patcher->getFromName('setup.php');
                    if ($setup_src !== false) {
                        $setup_patched = preg_replace(
                            "/define\s*\(\s*'SETUP_RELEASE_PUBKEY'\s*,\s*'[0-9a-fA-F]{64}'\s*\)/",
                            "define('SETUP_RELEASE_PUBKEY', '{$sc_derived_pubkey}')",
                            $setup_src
                        );
                        if ($setup_patched !== $setup_src) {
                            $patcher->deleteName('setup.php');
                            $patcher->addFromString('setup.php', $setup_patched);
                            $build_log[] = "→ setup.php pubkey injected ({$sc_derived_pubkey})";
                        } else {
                            $build_log[] = "→ setup.php pubkey already current — no patch needed";
                        }
                    } else {
                        $build_log[] = "→ WARNING: setup.php not found in zip — pubkey not injected";
                    }
                    $patcher->close();
                } else {
                    $build_log[] = "→ WARNING: could not open zip to patch setup.php — pubkey not injected";
                }
            } else {
                $build_log[] = "→ WARNING: sc_derived_pubkey not available — setup.php pubkey not injected";
            }

            // Step 3: SHA-256
            $checksum    = hash_file('sha256', $zip_dest);
            $build_log[] = "→ SHA-256: {$checksum}";

            // Step 4: Sign
            try {
                $privkey     = sodium_hex2bin(SMACK_RELEASE_PRIVKEY);
                $sig         = sodium_crypto_sign_detached($checksum, $privkey);
                $sig_hex     = sodium_bin2hex($sig);
                $build_log[] = "→ Signed OK";
            } catch (SodiumException $e) {
                $build_error = 'Signing failed: ' . $e->getMessage();
            }

            // Burn the identifier before either distribution publishes. A failed
            // build receives a new version rather than making this label mutable.
            if (!$build_error && !sc_record_release_identifier('stable',$version,$tag,$source_commit,$checksum,$sig_hex)) {
                $build_error = 'Could not write immutable release ledger; manifest was not published.';
                @unlink($zip_dest);
            }

            // Build the sibling service distribution before publishing either
            // manifest. Both artifacts therefore always originate at one tag.
            if (!$build_error) {
                $fed_result = sc_build_fedistructure_release(
                    $tag, $version, $version_full, $codename, $released,
                    $requires_php, $requires_mysql, $changelog,
                    (string)$sc_derived_pubkey, 'stable', $source_commit
                );
                $build_log[] = '→ ' . $fed_result['msg'];
                if (!$fed_result['ok']) $build_error = $fed_result['msg'];
            }

            if (!$build_error) {
                $file_size    = filesize($zip_dest);
                $download_url = rtrim(RELEASES_URL, '/') . '/' . $zip_name;
                $build_log[]  = "→ Zip saved: {$zip_dest} (" . number_format($file_size / 1024, 1) . " KB)";

                // Step 4b: Auto-detect schema_changes from diff
                $diff_all = array_merge($file_changes['added'] ?? [], $file_changes['modified'] ?? []);
                foreach ($diff_all as $_df) {
                    if (str_starts_with($_df, 'migrations/')) {
                        $schema_changes = true;
                        $build_log[]    = "→ schema_changes: true (migration file detected in diff)";
                        break;
                    }
                }

                // Step 4c: Publish canonical schema SQL + detached Ed25519 signature.
                // Installed instances fetch these to diff against their live DB,
                // even when an update failed mid-extraction and the on-disk copy
                // is stale. The signature lets the updater verify the SQL is
                // authentic before running any DDL against the database.
                //
                // We read the canonical SQL from inside the release zip that was
                // just built rather than from a disk path — Smack Central is itself
                // a SnapSmack install and does not have a local checkout of the repo,
                // so there is no database/schema/ folder on this server.
                $canonical_dst     = rtrim(RELEASES_DIR, '/') . '/snapsmack_canonical.sql';
                $canonical_sig_dst = rtrim(RELEASES_DIR, '/') . '/snapsmack_canonical.sql.sig';
                $canonical_url     = '';
                $canonical_sig     = '';
                $schema_content    = false;
                $zip_reader = new ZipArchive();
                if ($zip_reader->open($zip_dest) === true) {
                    // GitHub zips nest everything under a directory named {repo}-{tag}/
                    // sc_build_release_zip() strips that prefix, so the entry is at
                    // database/schema/snapsmack_canonical.sql directly.
                    $schema_content = $zip_reader->getFromName('database/schema/snapsmack_canonical.sql');
                    $zip_reader->close();
                }

                // Step 4d: Schema completeness audit.
                // Verify every snap_* table referenced in PHP exists in the canonical schema.
                // A gap here means installs that receive this release will be missing tables.
                // Abort the build rather than ship a broken schema.
                if ($schema_content !== false && $schema_content !== '' && !$build_error) {
                    $audit = sc_audit_schema_completeness($schema_content, $zip_dest);
                    if (!empty($audit['missing'])) {
                        $missing_list = implode(', ', $audit['missing']);
                        $build_error  = "Schema audit FAILED — PHP references tables absent from canonical schema: {$missing_list}. "
                                      . "Add them to database/schema/snapsmack_canonical.sql and a migrations/migrate-*.sql before building.";
                        $build_log[]  = "→ SCHEMA AUDIT FAILED: {$missing_list}";
                    } else {
                        $build_log[] = "→ Schema audit passed ({$audit['schema_count']} tables defined, {$audit['ref_count']} referenced in PHP)";
                    }
                }

                if ($schema_content !== false && $schema_content !== '') {
                    if (file_put_contents($canonical_dst, $schema_content) !== false) {
                        $canonical_url = rtrim(RELEASES_URL, '/') . '/snapsmack_canonical.sql';
                        // Sign the canonical SQL with the same private key as the zip
                        try {
                            $schema_checksum = hash('sha256', $schema_content);
                            $schema_sig_bin  = sodium_crypto_sign_detached($schema_checksum, sodium_hex2bin(SMACK_RELEASE_PRIVKEY));
                            $schema_sig_hex  = sodium_bin2hex($schema_sig_bin);
                            file_put_contents($canonical_sig_dst, $schema_sig_hex);
                            $canonical_sig  = rtrim(RELEASES_URL, '/') . '/snapsmack_canonical.sql.sig';
                            $build_log[]    = "→ snapsmack_canonical.sql published + signed (from zip)";
                        } catch (SodiumException $e) {
                            $build_log[] = "→ WARNING: canonical SQL published but signing failed: " . $e->getMessage();
                        }
                    } else {
                        $build_log[] = "→ WARNING: could not write snapsmack_canonical.sql to releases dir";
                    }
                } else {
                    $build_log[] = "→ WARNING: database/schema/snapsmack_canonical.sql not found in release zip";
                }

                // Step 5: Write latest.json
                $manifest = [
                    'version'            => $version,
                    'version_full'       => $version_full,
                    'codename'           => $codename,
                    'released'           => $released,
                    'download_url'       => $download_url,
                    'checksum_sha256'    => $checksum,
                    'signature'          => $sig_hex,
                    'signing_pubkey'     => $sc_derived_pubkey,
                    'changelog'          => $changelog,
                    'file_changes'       => $file_changes,
                    'schema_changes'     => $schema_changes,
                    'requires_php'       => $requires_php,
                    'requires_mysql'     => $requires_mysql,
                    'download_size'      => $file_size,
                    'canonical_schema_url' => $canonical_url,
                    'canonical_schema_sig' => $canonical_sig,
                    'source_commit'       => $source_commit,
                ];
                $json_path = rtrim(RELEASES_DIR, '/') . '/latest.json';
                file_put_contents($json_path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                $build_log[] = "→ latest.json written";

                // Write site-version.php for snapsmack.ca promo site
                $site_version_path = '/var/www/snapsmack.ca/includes/site-version.php';
                // Preserve any existing dev-track version — a STABLE publish must NOT
                // blank SS_PROMO_DEV_VERSION (that left the Bitchin' badge showing a
                // bare "v" until the next dev build). Read the current value; if none,
                // default to the stable version + 'D' (dev is never behind stable).
                $existing_dev = '';
                if (is_file($site_version_path) && ($_sv_old = @file_get_contents($site_version_path)) !== false) {
                    if (preg_match("/define\\('SS_PROMO_DEV_VERSION',\\s*'([^']*)'\\)/", $_sv_old, $_sv_m)) {
                        $existing_dev = $_sv_m[1];
                    }
                }
                if ($existing_dev === '') {
                    $existing_dev = $version . 'D';
                }
                $site_version_content = "<?php\n" .
                    "define('SS_PROMO_VERSION',     '" . addslashes($version) . "');   // BORING track — stable\n" .
                    "define('SS_PROMO_DEV_VERSION', '" . addslashes($existing_dev) . "');  // BITCHIN' track — preserved across stable publishes; updated by dev build\n" .
                    "define('SS_PROMO_CODENAME',    '" . addslashes($codename) . "');\n" .
                    "// ===== SNAPSMACK EOF =====\n";
                if (file_put_contents($site_version_path, $site_version_content) !== false) {
                    $build_log[] = "→ site-version.php written (v{$version})";
                } else {
                    $build_log[] = "→ site-version.php write failed (check path/permissions)";
                }

                // Step 6: Persist to DB
                try {
                    $db = sc_db();
                    $db->exec("UPDATE sc_releases SET is_latest = 0");
                    $stmt = $db->prepare(
                        "INSERT INTO sc_releases
                            (version, version_full, git_tag, checksum_sha256, signature,
                             download_url, download_size, schema_changes, requires_php,
                             requires_mysql, changelog, file_changes, released_at, is_latest)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1)"
                    );
                    $stmt->execute([
                        $version, $version_full, $tag, $checksum, $sig_hex,
                        $download_url, $file_size, $schema_changes ? 1 : 0,
                        $requires_php, $requires_mysql,
                        $changelog_raw,
                        json_encode($file_changes),
                        $released,
                    ]);
                    $build_log[] = "→ Release record saved (ID " . $db->lastInsertId() . ")";
                } catch (Exception $e) {
                    $build_log[] = "→ DB write failed: " . $e->getMessage();
                }

                // Step 7: Prune old release zips — keep only the 3 most recent on disk.
                // The DB already shows only 3 in the history table; this keeps disk tidy too.
                try {
                    $old_rows = sc_db()->query(
                        "SELECT download_url FROM sc_releases ORDER BY id DESC LIMIT 100 OFFSET 3"
                    )->fetchAll(PDO::FETCH_COLUMN);
                    foreach ($old_rows as $old_url) {
                        $old_file = rtrim(RELEASES_DIR, '/') . '/' . basename($old_url);
                        if (file_exists($old_file)) {
                            @unlink($old_file);
                            $build_log[] = "→ Pruned old release zip: " . basename($old_file);
                        }
                    }
                } catch (Exception $e) {
                    $build_log[] = "→ Zip prune skipped: " . $e->getMessage();
                }

                // Store result and redirect to avoid form resubmission
                $_SESSION['sc_release_built'] = [
                    'version'      => $version_full,
                    'tag'          => $tag,
                    'checksum'     => $checksum,
                    'signature'    => $sig_hex,
                    'download_url' => $download_url,
                    'file_size'    => $file_size,
                    'log'          => $build_log,
                ];
                header('Location: sc-release.php?built=1');
                exit;
            }
        }
    }
}

// ── POST: Build dev release (BITCHIN' track) ──────────────────────────────────
// Same pipeline as stable but:
//   • Writes latest-dev.json — does NOT overwrite latest.json
//   • Does NOT update sc_releases DB
//   • DOES publish canonical SQL (both tracks must keep it current)
if ($action === 'build_dev' && $preflight_ok && !$sc_server_signing) {
    $dev_build_error = 'This server has no signing key. Sign the release offline and use Publish a signed release.';
}

// ── POST: Publish a development release signed OFF this server (SS-1524) ─────
// Verifies against core/release-pubkey.php; never signs. See sc-release-signed.php.
if ($action === 'publish_signed_dev' && $preflight_ok) {
    $submitted_csrf = (string)($_POST['csrf'] ?? '');
    $up = static function (string $field): string {
        $f = $_FILES[$field] ?? null;
        return (is_array($f) && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string)$f['tmp_name'])) ? (string)$f['tmp_name'] : '';
    };
    $read = static fn (string $path): string => $path !== '' ? (string)file_get_contents($path) : '';
    $dev_json_path = rtrim(RELEASES_DIR, '/') . '/latest-dev.json';
    $signed_lock = null;
    if ($submitted_csrf === '' || !hash_equals($sc_release_csrf, $submitted_csrf)) {
        $dev_build_error = 'Reload the Release Packager page and try again.';
    } else {
        $signed_lock = @fopen($dev_json_path . '.lock', 'c');
        if ($signed_lock === false || !flock($signed_lock, LOCK_EX | LOCK_NB)) {
            $dev_build_error = 'Could not lock development publishing. Check for another build in progress.';
        } else {
            $dev_build_error = sc_archive_live_hotfix_manifest($dev_json_path);
        }
    }
    if (!$dev_build_error) {
        $released = trim((string)($_POST['released'] ?? gmdate('Y-m-d')));
        $signed = sc_signed_publish_dev(
            ['zip' => $up('signed_zip'), 'manifest_json' => $read($up('signed_manifest')),
             'schema' => $read($up('signed_schema')), 'schema_sig' => $read($up('signed_schema_sig')),
             // Optional: the FEDISTRUCTURE package of the same release (SS-1524).
             'fed' => $up('signed_fed_zip') === '' ? null : ['zip' => $up('signed_fed_zip'),
                 'manifest_json' => $read($up('signed_fed_manifest')), 'fedup' => $read($up('signed_fed_fedup'))]],
            ['released' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $released) ? $released : gmdate('Y-m-d'),
             'requires_php' => trim((string)($_POST['requires_php'] ?? '8.3')),
             'requires_mysql' => trim((string)($_POST['requires_mysql'] ?? '5.7')),
             'changelog' => array_values(array_filter(array_map('trim', explode("\n", (string)($_POST['changelog'] ?? '')))))],
            ['pubkey' => sc_signed_pinned_pubkey(dirname(__DIR__) . '/core/release-pubkey.php'),
             'tag_commit' => static function (string $tag): string { $a = null; return sc_tag_commit($tag, $a); },
             'identifier_used' => 'sc_release_identifier_used',
             // fedup.php at the published tag, from GitHub; '' on any failure, which refuses.
             'tag_fedup' => static function (string $tag): string {
                 $entry = sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . '/contents/fedup.php?ref=' . rawurlencode($tag));
                 $raw = is_array($entry) && ($entry['encoding'] ?? '') === 'base64' ? base64_decode((string)($entry['content'] ?? ''), true) : false;
                 return is_string($raw) ? $raw : '';
             },
             'record' => 'sc_record_release_identifier',
             'releases_dir' => RELEASES_DIR, 'releases_url' => RELEASES_URL]
        );
        $dev_build_log = $signed['log'];
        if (!$signed['ok']) {
            $dev_build_error = $signed['msg'];
        } else {
            $sm = $signed['manifest'];
            // The same follow-up steps as build_dev below, in the same order:
            // the promo dev version on snapsmack.ca, then the dev build
            // history (table created if missing, last 10 kept).
            $sv_path = '/var/www/snapsmack.ca/includes/site-version.php';
            if (file_exists($sv_path)) {
                $sv = file_get_contents($sv_path);
                $sv = preg_replace(
                    "/define\('SS_PROMO_DEV_VERSION',\s*'[^']*'\)/",
                    "define('SS_PROMO_DEV_VERSION', '" . addslashes($sm['version']) . "')",
                    $sv
                );
                file_put_contents($sv_path, $sv);
                $dev_build_log[] = "→ site-version.php dev version updated ({$sm['version']})";
            }
            try {
                $db = sc_db();
                $db->exec("CREATE TABLE IF NOT EXISTS `sc_dev_builds` (
                    `id`              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
                    `version`         VARCHAR(20)   NOT NULL,
                    `version_full`    VARCHAR(50)   NOT NULL,
                    `git_tag`         VARCHAR(100)  NOT NULL,
                    `checksum_sha256` VARCHAR(64)   NOT NULL,
                    `download_url`    VARCHAR(500)  NOT NULL,
                    `download_size`   INT UNSIGNED  NOT NULL DEFAULT 0,
                    `built_at`        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_built_at` (`built_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $db->prepare("INSERT INTO sc_dev_builds (version, version_full, git_tag, checksum_sha256, download_url, download_size)
                              VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$sm['version'], $sm['version_full'], 'v' . $sm['version'], $sm['checksum_sha256'], $sm['download_url'], $sm['download_size']]);
                $db->exec("DELETE FROM sc_dev_builds WHERE id NOT IN (SELECT id FROM (SELECT id FROM sc_dev_builds ORDER BY id DESC LIMIT 10) t)");
                $dev_build_log[] = "→ Dev build history recorded";
            } catch (Throwable $e) {
                $dev_build_log[] = '→ WARNING: Could not write dev build history: ' . $e->getMessage();
            }
            $_SESSION['sc_dev_built'] = [
                'version' => $sm['version_full'], 'tag' => 'v' . $sm['version'], 'checksum' => $sm['checksum_sha256'],
                'signature' => $sm['signature'], 'download_url' => $sm['download_url'], 'file_size' => $sm['download_size'],
                'log' => $dev_build_log,
            ];
            header('Location: sc-release.php?dev_built=1');
            exit;
        }
    }
    if (is_resource($signed_lock)) fclose($signed_lock);
}

if ($action === 'build_dev' && $preflight_ok && $sc_server_signing) {

    // Defensive table creation — sc_schema_parse() silently drops this table;
    // create it here so the INSERT below never fails on first run.
    try {
        sc_db()->exec("CREATE TABLE IF NOT EXISTS `sc_dev_builds` (
            `id`              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
            `version`         VARCHAR(20)   NOT NULL,
            `version_full`    VARCHAR(50)   NOT NULL,
            `git_tag`         VARCHAR(100)  NOT NULL,
            `checksum_sha256` VARCHAR(64)   NOT NULL,
            `download_url`    VARCHAR(500)  NOT NULL,
            `download_size`   INT UNSIGNED  NOT NULL DEFAULT 0,
            `built_at`        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_built_at` (`built_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Exception $e) {}

    $tag            = trim($_POST['tag']            ?? '');
    // The selected tag owns the dev version. Never publish a form-edited bare version.
    $version        = ltrim($tag, 'vV');
    $version_full   = trim($_POST['version_full']   ?? '');
    if (preg_match('/D$/i', $version) && str_ends_with($version_full, substr($version, 0, -1))) {
        $version_full .= 'D';
    }
    $released       = trim($_POST['released']       ?? date('Y-m-d'));
    $requires_php   = trim($_POST['requires_php']   ?? '8.3');
    $requires_mysql = trim($_POST['requires_mysql'] ?? '5.7');
    $codename       = trim($_POST['codename']       ?? '');
    $changelog_raw  = trim($_POST['changelog'] ?? '');
    $changelog      = array_values(array_filter(array_map('trim', explode("\n", $changelog_raw))));

    if (!preg_match('/^[a-zA-Z0-9._\-]+$/', $tag)) {
        $dev_build_error = 'Invalid tag format.';
    } elseif (snap_dev_release_parts($version) === null) {
        $dev_build_error = 'Dev releases require a version such as 0.7.1040D or 0.7.1040D.1.';
    } elseif (snap_dev_release_parts($version)[3] > 0 && $tag !== 'v' . $version) {
        $dev_build_error = 'Hotfix tag must be v followed by the complete version.';
    } elseif ($version === '' || $version_full === '') {
        $dev_build_error = 'Version and Version Full are required.';
    } elseif (!str_ends_with($version_full, $version)) {
        $dev_build_error = 'Version Full must end with the complete D-suffixed dev version.';
    } elseif (sc_release_identifier_used($version)) {
        $dev_build_error = 'Release identifier already published. Published versions are immutable; use the next version.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $released)) {
        $dev_build_error = 'Invalid release date.';
    }

    $dev_json_path = rtrim(RELEASES_DIR, '/') . '/latest-dev.json';
    if (!$dev_build_error) {
        $dev_lock = @fopen($dev_json_path . '.lock', 'c');
        if ($dev_lock === false || !flock($dev_lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($dev_lock)) fclose($dev_lock);
            $dev_build_error = 'Could not lock development publishing. Check for another build in progress.';
        } else {
            register_shutdown_function(static function () use ($dev_lock): void { fclose($dev_lock); });
            if (sc_release_identifier_used($version)) {
                $dev_build_error = 'Release identifier was already used. Use the next version.';
            } else {
                $dev_build_error = sc_archive_live_hotfix_manifest($dev_json_path);
                $dev_build_notice = sc_dev_sequence_notice(sc_db(), $version);
            }
        }
    }

    if (!$dev_build_error) {
        $annotation = null;
        $source_commit = sc_tag_commit($tag, $annotation);
        if (!preg_match('/^[0-9a-f]{40}$/i',$source_commit)) {
            $dev_build_error = 'Could not resolve the selected tag to one source commit.';
        } elseif (snap_dev_release_parts($version)[3] > 0) {
            $published = json_decode((string)@file_get_contents(rtrim(RELEASES_DIR, '/') . '/latest-dev.json'), true);
            $repo_get = static fn (string $endpoint) => sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . '/' . $endpoint);
            if (!sc_hotfix_annotation_matches($version, $source_commit, $annotation, $published)
                || $annotation !== sc_hotfix_release_note($source_commit, $repo_get)) {
                $dev_build_error = 'Hotfix tag must have a gate annotation matching the current published parent.';
            } else {
                $dev_build_error = sc_hotfix_chain_problem($published['source_commit'], $source_commit, $version, $repo_get);
            }
        }
    }

    if (!$dev_build_error) {
        $zip_name = 'snapsmack-' . preg_replace('/[^a-zA-Z0-9._\-]/', '', $version) . '.zip';
        $zip_dest = rtrim(RELEASES_DIR, '/') . '/' . $zip_name;

        $dev_build_log[] = "→ DEV BUILD — downloading tag {$tag} from GitHub…";
        $hotfix_commit   = snap_dev_release_parts($version)[3] > 0 ? $source_commit : '';
        $zip_result      = sc_build_release_zip($tag, $zip_dest, [], 'blog', $hotfix_commit);
        $dev_build_log[] = '→ ' . $zip_result['msg'];

        if (!$zip_result['ok']) {
            $dev_build_error = $zip_result['msg'];
        } else {
            $stamp_result = sc_stamp_package_version($zip_dest, $version, $version_full);
            if (!$stamp_result['ok']) {
                $dev_build_error = $stamp_result['msg'];
            } else {
                $dev_build_log[] = '→ ' . $stamp_result['msg'];
                $dev_build_log[] = '→ ' . sc_release_zip_comparison($zip_dest, rtrim(RELEASES_DIR, '/') . '/latest-dev.json');
            }

            // Inject current pubkey into setup.php
            if (!$dev_build_error && $sc_derived_pubkey) {
                $patcher = new ZipArchive();
                if ($patcher->open($zip_dest) === true) {
                    $setup_src = $patcher->getFromName('setup.php');
                    if ($setup_src !== false) {
                        $setup_patched = preg_replace(
                            "/define\s*\(\s*'SETUP_RELEASE_PUBKEY'\s*,\s*'[0-9a-fA-F]{64}'\s*\)/",
                            "define('SETUP_RELEASE_PUBKEY', '{$sc_derived_pubkey}')",
                            $setup_src
                        );
                        if ($setup_patched !== $setup_src) {
                            $patcher->deleteName('setup.php');
                            $patcher->addFromString('setup.php', $setup_patched);
                            $dev_build_log[] = "→ setup.php pubkey injected ({$sc_derived_pubkey})";
                        } else {
                            $dev_build_log[] = "→ setup.php pubkey already current — no patch needed";
                        }
                    } else {
                        $dev_build_log[] = "→ WARNING: setup.php not found in zip — pubkey not injected";
                    }
                    $patcher->close();
                }
            }

            // SHA-256 + sign
            $dev_checksum    = hash_file('sha256', $zip_dest);
            $dev_build_log[] = "→ SHA-256: {$dev_checksum}";
            $dev_sig_hex     = '';
            try {
                $privkey         = sodium_hex2bin(SMACK_RELEASE_PRIVKEY);
                $sig             = sodium_crypto_sign_detached($dev_checksum, $privkey);
                $dev_sig_hex     = sodium_bin2hex($sig);
                $dev_build_log[] = "→ Signed OK";
            } catch (SodiumException $e) {
                $dev_build_error = 'Signing failed: ' . $e->getMessage();
            }

            // Burn the identifier before either distribution publishes. A failed
            // build receives a new version rather than making this label mutable.
            if (!$dev_build_error && !sc_record_release_identifier('dev',$version,$tag,$source_commit,$dev_checksum,$dev_sig_hex)) {
                $dev_build_error = 'Could not write immutable release ledger; manifest was not published.';
                @unlink($zip_dest);
            }

            // FEDISTRUCTURE follows the same beta channel. Its dev manifest is
            // separate, so a BITCHIN' build can never replace the stable feed.
            if (!$dev_build_error) {
                $fed_dev_result = sc_build_fedistructure_release(
                    $tag, $version, $version_full, $codename, $released,
                    $requires_php, $requires_mysql, $changelog,
                    (string)$sc_derived_pubkey, 'dev', $source_commit
                );
                $dev_build_log[] = '→ ' . $fed_dev_result['msg'];
                if (!$fed_dev_result['ok']) $dev_build_error = $fed_dev_result['msg'];
            }

            if (!$dev_build_error) {
                $dev_file_size    = filesize($zip_dest);
                $dev_download_url = rtrim(RELEASES_URL, '/') . '/' . $zip_name;
                $dev_build_log[]  = "→ Zip saved: {$zip_dest} (" . number_format($dev_file_size / 1024, 1) . " KB)";

                // Publish canonical schema — dev builds need this too so dev-track
                // installs always have the authoritative schema for remote diff.
                $dev_canonical_url = '';
                $dev_canonical_sig = '';
                $dev_schema_content = false;
                $zip_reader2 = new ZipArchive();
                if ($zip_reader2->open($zip_dest) === true) {
                    $dev_schema_content = $zip_reader2->getFromName('database/schema/snapsmack_canonical.sql');
                    $zip_reader2->close();
                }
                if ($dev_schema_content !== false && $dev_schema_content !== '') {
                    $can_dst = rtrim(RELEASES_DIR, '/') . '/snapsmack_canonical.sql';
                    $can_sig_dst = rtrim(RELEASES_DIR, '/') . '/snapsmack_canonical.sql.sig';
                    if (file_put_contents($can_dst, $dev_schema_content) !== false) {
                        $dev_canonical_url = rtrim(RELEASES_URL, '/') . '/snapsmack_canonical.sql';
                        try {
                            $can_checksum    = hash('sha256', $dev_schema_content);
                            $can_sig_bin     = sodium_crypto_sign_detached($can_checksum, sodium_hex2bin(SMACK_RELEASE_PRIVKEY));
                            $can_sig_hex_str = sodium_bin2hex($can_sig_bin);
                            file_put_contents($can_sig_dst, $can_sig_hex_str);
                            $dev_canonical_sig = rtrim(RELEASES_URL, '/') . '/snapsmack_canonical.sql.sig';
                            $dev_build_log[]   = "→ snapsmack_canonical.sql published + signed (dev)";
                        } catch (SodiumException $e) {
                            $dev_build_log[] = "→ WARNING: canonical SQL published (dev) but signing failed: " . $e->getMessage();
                        }
                    } else {
                        $dev_build_log[] = "→ WARNING: could not write snapsmack_canonical.sql to releases dir";
                    }
                } else {
                    $dev_build_log[] = "→ WARNING: database/schema/snapsmack_canonical.sql not found in dev zip";
                }

                // Write latest-dev.json
                $manifest = [
                    'version'              => $version,
                    'version_full'         => $version_full,
                    'released'             => $released,
                    'download_url'         => $dev_download_url,
                    'checksum_sha256'      => $dev_checksum,
                    'signature'            => $dev_sig_hex,
                    'signing_pubkey'       => $sc_derived_pubkey,
                    'changelog'            => $changelog,
                    'schema_changes'       => false,
                    'requires_php'         => $requires_php,
                    'requires_mysql'       => $requires_mysql,
                    'download_size'        => $dev_file_size,
                    'track'                => 'dev',
                    'canonical_schema_url' => $dev_canonical_url,
                    'canonical_schema_sig' => $dev_canonical_sig,
                    'source_commit'         => $source_commit,
                ];
                $manifest_bytes = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                if (!is_string($manifest_bytes) || !sc_write_dev_manifest_atomically($dev_json_path, $manifest_bytes)) {
                    $dev_build_error = 'The development manifest could not be published.';
                }
            }

            if (!$dev_build_error) {
                $dev_build_log[] = "→ latest-dev.json written";

                // Update SS_PROMO_DEV_VERSION in site-version.php
                $sv_path = '/var/www/snapsmack.ca/includes/site-version.php';
                if (file_exists($sv_path)) {
                    $sv = file_get_contents($sv_path);
                    $sv = preg_replace(
                        "/define\('SS_PROMO_DEV_VERSION',\s*'[^']*'\)/",
                        "define('SS_PROMO_DEV_VERSION', '" . addslashes($version) . "')",
                        $sv
                    );
                    file_put_contents($sv_path, $sv);
                    $dev_build_log[] = "→ site-version.php dev version updated ({$version})";
                }

                // Write dev build history record
                try {
                    $db = sc_db();
                    $db->prepare(
                        "INSERT INTO sc_dev_builds
                            (version, version_full, git_tag, checksum_sha256, download_url, download_size)
                         VALUES (?, ?, ?, ?, ?, ?)"
                    )->execute([$version, $version_full, $tag, $dev_checksum, $dev_download_url, $dev_file_size]);
                    // Keep last 10 dev builds only
                    $db->exec("DELETE FROM sc_dev_builds WHERE id NOT IN (SELECT id FROM (SELECT id FROM sc_dev_builds ORDER BY id DESC LIMIT 10) t)");
                    $dev_build_log[] = "→ Dev build history recorded";
                } catch (Exception $e) {
                    $dev_build_log[] = "→ WARNING: Could not write dev build history: " . $e->getMessage();
                }

                $_SESSION['sc_dev_built'] = [
                    'version'      => $version_full,
                    'tag'          => $tag,
                    'checksum'     => $dev_checksum,
                    'signature'    => $dev_sig_hex,
                    'download_url' => $dev_download_url,
                    'file_size'    => $dev_file_size,
                    'log'          => $dev_build_log,
                ];
                header('Location: sc-release.php?dev_built=1');
                exit;
            }
        }
    }
}

// ── Fetch data for the form ───────────────────────────────────────────────────
$tags = [];
$dev_tags = [];
if ($preflight_ok) {
    $tags     = sc_list_tags();
    $dev_tags = sc_list_dev_tags();
}

// Previous releases for the history table
$releases = [];
try {
    $releases = sc_db()->query(
        "SELECT version_full, git_tag, released_at, download_url, download_size,
                schema_changes, is_latest, created_at
         FROM sc_releases ORDER BY id DESC LIMIT 3"
    )->fetchAll();
} catch (Exception $e) {}

// Dev build history
$dev_builds = [];
$published_hotfix_counts = [];
foreach (array_keys(sc_release_ledger()) as $released_version) {
    $parts = snap_dev_release_parts((string)$released_version);
    if ($parts !== null && $parts[3] > 0) {
        $base = implode('.', array_slice($parts, 0, 3)) . 'D';
        $published_hotfix_counts[$base] = ($published_hotfix_counts[$base] ?? 0) + 1;
    }
}
try {
    $dev_builds = sc_db()->query(
        "SELECT id, version_full, git_tag, download_url, download_size, checksum_sha256, built_at
         FROM sc_dev_builds ORDER BY id DESC LIMIT 10"
    )->fetchAll();
} catch (Exception $e) {}

// Auto-fill version from latest tag if possible
$latest_tag      = $tags[0] ?? '';
$default_version = ltrim(preg_replace('/^v/i', '', $latest_tag), '');

require __DIR__ . '/sc-layout-top.php';
?>

<div class="sc-page-header">
  <span class="sc-page-title">Release Packager</span>
  <span class="sc-dim">github → zip → sha256 → sign → publish</span>
</div>

<?php foreach ($preflight as [$level, $msg]): ?>
<div class="sc-alert sc-alert--<?php echo $level === 'err' ? 'error' : 'warn'; ?>">
  <?php echo htmlspecialchars($msg); ?>
</div>
<?php endforeach; ?>

<?php if ($cleanup_result): ?>
<div class="sc-alert sc-alert--<?php echo !empty($cleanup_result['ok']) ? 'success' : 'error'; ?>">
  <?php echo htmlspecialchars((string)$cleanup_result['msg']); ?>
</div>
<?php endif; ?>

<?php if ($build_result): ?>
<!-- ── Stable build success result ──────────────────────────────────────── -->
<div class="sc-alert sc-alert--success">
  Release <?php echo htmlspecialchars($build_result['version']); ?> packaged and published successfully.
</div>
<div class="sc-release-result">
  <div class="sc-release-result__row">
    <span class="sc-release-result__key">Version</span>
    <span class="sc-release-result__val"><?php echo htmlspecialchars($build_result['version']); ?></span>
  </div>
  <div class="sc-release-result__row">
    <span class="sc-release-result__key">Tag</span>
    <span class="sc-release-result__val"><?php echo htmlspecialchars($build_result['tag']); ?></span>
  </div>
  <div class="sc-release-result__row">
    <span class="sc-release-result__key">Download</span>
    <span class="sc-release-result__val">
      <a href="<?php echo htmlspecialchars($build_result['download_url']); ?>" target="_blank">
        <?php echo htmlspecialchars($build_result['download_url']); ?>
      </a>
      &nbsp;(<?php echo number_format($build_result['file_size'] / 1024, 1); ?> KB)
    </span>
  </div>
  <div class="sc-release-result__row">
    <span class="sc-release-result__key">SHA-256</span>
    <span class="sc-release-result__val"><?php echo htmlspecialchars($build_result['checksum']); ?></span>
  </div>
  <div class="sc-release-result__row">
    <span class="sc-release-result__key">Signature</span>
    <span class="sc-release-result__val"><?php echo htmlspecialchars($build_result['signature']); ?></span>
  </div>
  <?php if (!empty($build_result['log'])): ?>
  <details class="sc-release-details-spacing">
    <summary class="sc-release-log-summary">Build Log</summary>
    <div class="sc-build-log"><?php echo htmlspecialchars(implode("\n", $build_result['log'])); ?></div>
  </details>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($dev_build_result): ?>
<!-- ── Dev build success result ─────────────────────────────────────────── -->
<div class="sc-alert sc-alert--success scq-release-n01">
  Dev build <?php echo htmlspecialchars($dev_build_result['version']); ?> packaged — <code>latest-dev.json</code> updated.
</div>
<div class="sc-release-result">
  <div class="sc-release-result__row">
    <span class="sc-release-result__key">Version</span>
    <span class="sc-release-result__val"><?php echo htmlspecialchars($dev_build_result['version']); ?> <span class="scq-release-n02">BITCHIN'</span></span>
  </div>
  <div class="sc-release-result__row">
    <span class="sc-release-result__key">Tag</span>
    <span class="sc-release-result__val"><?php echo htmlspecialchars($dev_build_result['tag']); ?></span>
  </div>
  <div class="sc-release-result__row">
    <span class="sc-release-result__key">Download</span>
    <span class="sc-release-result__val">
      <a href="<?php echo htmlspecialchars($dev_build_result['download_url']); ?>" target="_blank">
        <?php echo htmlspecialchars($dev_build_result['download_url']); ?>
      </a>
      &nbsp;(<?php echo number_format($dev_build_result['file_size'] / 1024, 1); ?> KB)
    </span>
  </div>
  <div class="sc-release-result__row">
    <span class="sc-release-result__key">SHA-256</span>
    <span class="sc-release-result__val"><?php echo htmlspecialchars($dev_build_result['checksum']); ?></span>
  </div>
  <?php if (!empty($dev_build_result['log'])): ?>
  <details class="sc-release-details-spacing">
    <summary class="sc-release-log-summary">Build Log</summary>
    <div class="sc-build-log"><?php echo htmlspecialchars(implode("\n", $dev_build_result['log'])); ?></div>
  </details>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="sc-grid-2">

  <!-- ── Left: Build form ──────────────────────────────────────────────────── -->
  <div>
    <div class="sc-box">
      <div class="sc-box-header">
        <span class="sc-box-title">Build New Release</span>
        <span class="sc-dim sc-release-label-size">
          <?php echo htmlspecialchars(SNAPSMACK_GITHUB_REPO); ?>
        </span>
      </div>
      <div class="sc-box-body">

        <?php if ($build_error): ?>
        <div class="sc-alert sc-alert--error"><?php echo htmlspecialchars($build_error); ?></div>
        <?php if (!empty($build_log)): ?>
        <div class="sc-build-log"><?php echo htmlspecialchars(implode("\n", $build_log)); ?></div>
        <?php endif; ?>
        <?php endif; ?>

        <?php if (!$preflight_ok): ?>
        <p class="sc-dim">Fix the errors above before building a release.</p>

        <?php elseif ($tags === false): ?>
        <div class="sc-alert sc-alert--error">
          Could not reach GitHub to fetch tags — outbound HTTPS failed, or
          <code><?php echo htmlspecialchars(SNAPSMACK_GITHUB_REPO); ?></code> is unreachable.
          <?php if (!SNAPSMACK_GITHUB_TOKEN): ?>
          You may also be rate-limited (60 req/hr unauthenticated); add
          <code>define('SNAPSMACK_GITHUB_TOKEN', 'your-token');</code> to sc-config.php.
          <?php endif; ?>
        </div>

        <?php elseif (empty($tags)): ?>
        <div class="sc-alert sc-alert--warn">
          No stable tags found — every recent tag is a dev (<code>D</code>) build. The GitHub
          fetch worked; there's just nothing on the stable track yet. Promote a dev build to
          stable first (<code>tools/release-flow.php promote-stable</code>) and it will appear here.
        </div>

        <?php else: ?>
        <form method="post" action="sc-release.php">
          <input type="hidden" name="action" value="build">
          <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">

          <div class="sc-field">
            <label>Git Tag</label>
            <select name="tag" class="sc-select" id="tag-select">
              <?php foreach ($tags as $t): ?>
              <option value="<?php echo htmlspecialchars($t); ?>"
                      data-version="<?php echo htmlspecialchars(ltrim(preg_replace('/^v/i', '', $t), '')); ?>">
                <?php echo htmlspecialchars($t); ?>
              </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="sc-grid-2 sc-release-form-grid">
            <div class="sc-field">
              <label>Version</label>
              <input type="text" name="version" id="version-input"
                     placeholder="0.8" value="<?php echo htmlspecialchars($default_version); ?>">
              <span class="sc-hint">Short string used in filename and update check.</span>
            </div>
            <div class="sc-field">
              <label>Version Full</label>
              <input type="text" name="version_full" id="version-full-input"
                     placeholder="Alpha 0.8" value="Alpha <?php echo htmlspecialchars($default_version); ?>">
            </div>
            <div class="sc-field">
              <label>Codename <span class="sc-dim sc-release-optional-label">(optional)</span></label>
              <input type="text" name="codename" id="codename-input" placeholder="e.g. Lawn Chair">
            </div>
          </div>

          <div class="sc-grid-2 sc-release-form-grid">
            <div class="sc-field">
              <label>Release Date</label>
              <input type="date" name="released" value="<?php echo date('Y-m-d'); ?>">
            </div>
            <div class="sc-release-requirements">
              <div class="sc-field sc-release-requirement-field">
                <label>Min PHP</label>
                <input type="text" name="requires_php" value="8.3" class="sc-release-full-width">
              </div>
              <div class="sc-field sc-release-requirement-field">
                <label>Min MySQL</label>
                <input type="text" name="requires_mysql" value="5.7" class="sc-release-full-width">
              </div>
            </div>
          </div>

          <div class="sc-checkbox-row">
            <input type="checkbox" name="schema_changes" id="schema_changes" value="1">
            <label for="schema_changes">Schema changes in this release</label>
          </div>
          <p class="sc-hint sc-release-form-hint">
            Auto-detected if any <code>migrations/</code> file is in the diff — override here if needed.
          </p>

          <div class="sc-field">
            <label>
              Changelog
              <span id="changelog-status" class="sc-release-changelog-status"></span>
            </label>
            <textarea name="changelog" id="changelog-textarea" rows="8"
                      placeholder="One changelog entry per line. Plain text — will be presented to admins in the update notification."
                      class="sc-release-changelog-input"></textarea>
            <span class="sc-hint">Auto-populated from CHANGELOG.md when a tag is selected. Edit freely — one item per line, no bullets or markdown.</span>
          </div>

          <div class="sc-btn-row sc-release-submit-row">
            <button type="submit" class="sc-btn sc-btn--primary"
                    onclick="return confirm('Package and publish release from tag: ' + document.getElementById('tag-select').value + '?');">
              BUILD &amp; PUBLISH
            </button>
          </div>
        </form>
        <?php endif; ?>

      </div>
    </div><!-- /.sc-box -->

    <!-- ── Dev build (BITCHIN' track) ─────────────────────────────────────── -->
    <div class="sc-box scq-release-n03">
      <div class="sc-box-header scq-release-n04">
        <span class="sc-box-title">Dev Build</span>
        <span class="scq-release-n05">BITCHIN' TRACK</span>
        <span class="sc-dim sc-release-track-note">writes latest-dev.json only</span>
      </div>
      <div class="sc-box-body">

        <?php if ($dev_build_error): ?>
        <div class="sc-alert sc-alert--error"><?php echo htmlspecialchars($dev_build_error); ?></div>
        <?php if (!empty($dev_build_log)): ?>
        <div class="sc-build-log"><?php echo htmlspecialchars(implode("\n", $dev_build_log)); ?></div>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($dev_build_notice): ?>
        <div class="sc-alert sc-alert--warn"><?php echo htmlspecialchars($dev_build_notice); ?></div>
        <?php endif; ?>

        <?php if (!$preflight_ok): ?>
        <p class="sc-dim">Fix the errors above before building.</p>

        <?php elseif ($dev_tags === false): ?>
        <div class="sc-alert sc-alert--error">
          Could not reach GitHub to fetch tags — outbound HTTPS failed, or
          <code><?php echo htmlspecialchars(SNAPSMACK_GITHUB_REPO); ?></code> is unreachable.
          <?php if (!SNAPSMACK_GITHUB_TOKEN): ?>
          You may also be rate-limited (60 req/hr unauthenticated); add
          <code>define('SNAPSMACK_GITHUB_TOKEN', 'your-token');</code> to sc-config.php.
          <?php endif; ?>
        </div>

        <?php elseif (empty($dev_tags)): ?>
        <div class="sc-alert sc-alert--warn">
          No D-suffix tags found (e.g. <code>v0.7.184D</code>). Tag the dev branch and push:<br>
          <code class="sc-release-tag-command">git tag v0.7.184D &amp;&amp; git push Github v0.7.184D</code>
        </div>

        <?php else: ?>
        <form method="post" action="sc-release.php">
          <input type="hidden" name="action" value="build_dev">
          <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">

          <div class="sc-field">
            <label>Git Tag <span class="sc-release-tag-requirement">D-suffix only</span></label>
            <select name="tag" class="sc-select" id="dev-tag-select">
              <?php foreach ($dev_tags as $t): ?>
              <?php $dv = preg_replace('/D$/i', '', ltrim(preg_replace('/^v/i', '', $t), '')); ?>
              <option value="<?php echo htmlspecialchars($t); ?>"
                      data-version="<?php echo htmlspecialchars(ltrim(preg_replace('/^v/i', '', $t), '')); ?>"
                      data-version-bare="<?php echo htmlspecialchars($dv); ?>">
                <?php echo htmlspecialchars($t); ?>
              </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="sc-grid-2 sc-release-form-grid">
            <div class="sc-field">
              <label>Version</label>
              <input type="text" name="version" id="dev-version-input"
                     value="<?php echo htmlspecialchars(ltrim(preg_replace('/^v/i', '', $dev_tags[0] ?? ''), '')); ?>">
              <span class="sc-hint">e.g. 0.7.184D</span>
            </div>
            <div class="sc-field">
              <label>Version Full</label>
              <input type="text" name="version_full" id="dev-version-full-input"
                     value="Alpha <?php echo htmlspecialchars(ltrim(preg_replace('/^v/i', '', $dev_tags[0] ?? ''), '')); ?>">
            </div>
          </div>

          <div class="sc-grid-2 sc-release-form-grid">
            <div class="sc-field">
              <label>Release Date</label>
              <input type="date" name="released" value="<?php echo date('Y-m-d'); ?>">
            </div>
            <div class="sc-release-requirements">
              <div class="sc-field sc-release-requirement-field">
                <label>Min PHP</label>
                <input type="text" name="requires_php" value="8.3" class="sc-release-full-width">
              </div>
              <div class="sc-field sc-release-requirement-field">
                <label>Min MySQL</label>
                <input type="text" name="requires_mysql" value="5.7" class="sc-release-full-width">
              </div>
            </div>
          </div>

          <div class="sc-field">
            <label>
              Changelog
              <span id="dev-changelog-status" class="sc-release-changelog-status"></span>
            </label>
            <textarea name="changelog" id="dev-changelog-textarea" rows="5"
                      placeholder="One entry per line. Auto-populated from CHANGELOG.md if a matching entry exists."
                      class="sc-release-changelog-input"></textarea>
          </div>

          <div class="sc-btn-row sc-release-submit-row">
            <button type="submit" class="sc-btn scq-release-n06"
                    onclick="return confirm('Package dev build from tag: ' + document.getElementById('dev-tag-select').value + '?\n\nThis writes latest-dev.json only — latest.json is unchanged.');">
              BUILD DEV &amp; PUBLISH
            </button>
          </div>
        </form>
        <?php endif; ?>

      </div>
    </div><!-- /.sc-box dev -->

    <div class="sc-box sc-release-section-spacing">
      <div class="sc-box-header">
        <span class="sc-box-title">Publish a Signed Release</span>
      </div>
      <div class="sc-box-body">
        <p class="sc-dim">For a development release built and signed offline by PROTECT YOUR PACKAGE. This page signs nothing: it checks the package, its manifest and the canonical schema against the public key installs already trust, and refuses on any mismatch before anything is published. Not yet covered: stable releases, hotfix (.N) versions, the FEDISTRUCTURE package and skins.</p>
        <?php if (!$preflight_ok): ?>
        <p class="sc-dim">Fix the errors above before publishing.</p>
        <?php else: ?>
        <form method="post" action="sc-release.php" enctype="multipart/form-data">
          <input type="hidden" name="action" value="publish_signed_dev">
          <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">
          <div class="sc-grid-2 sc-release-form-grid">
            <div class="sc-field">
              <label>Package (.zip)</label>
              <input type="file" name="signed_zip" accept=".zip" required>
            </div>
            <div class="sc-field">
              <label>Release manifest (.zip.release.json)</label>
              <input type="file" name="signed_manifest" accept=".json" required>
            </div>
          </div>
          <p class="sc-dim">Optional, the FEDISTRUCTURE package of the same release: all three files, or none.</p>
          <div class="sc-grid-2 sc-release-form-grid">
            <div class="sc-field">
              <label>FEDISTRUCTURE package (.zip)</label>
              <input type="file" name="signed_fed_zip" accept=".zip">
            </div>
            <div class="sc-field">
              <label>FEDISTRUCTURE manifest (.zip.release.json)</label>
              <input type="file" name="signed_fed_manifest" accept=".json">
            </div>
          </div>
          <div class="sc-field">
            <label>FEDISTRUCTURE bootstrap (.zip.fedup.php)</label>
            <input type="file" name="signed_fed_fedup" accept=".php">
          </div>
          <div class="sc-grid-2 sc-release-form-grid">
            <div class="sc-field">
              <label>Canonical schema (snapsmack_canonical.sql)</label>
              <input type="file" name="signed_schema" accept=".sql" required>
            </div>
            <div class="sc-field">
              <label>Schema signature (snapsmack_canonical.sql.sig)</label>
              <input type="file" name="signed_schema_sig" accept=".sig" required>
            </div>
          </div>
          <div class="sc-grid-2 sc-release-form-grid">
            <div class="sc-field">
              <label>Release Date</label>
              <input type="date" name="released" value="<?php echo date('Y-m-d'); ?>">
            </div>
            <div class="sc-release-requirements">
              <div class="sc-field sc-release-requirement-field">
                <label>Min PHP</label>
                <input type="text" name="requires_php" value="8.3" class="sc-release-full-width">
              </div>
              <div class="sc-field sc-release-requirement-field">
                <label>Min MySQL</label>
                <input type="text" name="requires_mysql" value="5.7" class="sc-release-full-width">
              </div>
            </div>
          </div>
          <div class="sc-field">
            <label>Changelog</label>
            <textarea name="changelog" rows="5" placeholder="One entry per line." class="sc-release-changelog-input"></textarea>
          </div>
          <div class="sc-btn-row sc-release-submit-row">
            <button type="submit" class="sc-btn scq-release-n06">VERIFY &amp; PUBLISH</button>
          </div>
        </form>
        <?php endif; ?>
      </div>
    </div><!-- /.sc-box signed -->

  </div>

  <!-- ── Right: Release history ────────────────────────────────────────────── -->
  <div>
    <div class="sc-box">
      <div class="sc-box-header">
        <span class="sc-box-title">Release History</span>
        <div class="sc-release-history-heading">
          <span class="sc-release-stable-track">BORING TRACK</span>
          <?php if (!empty($releases)): ?>
          <form method="post" onsubmit="return confirm('Delete every older stable package and history row? The newest stable release will be kept. Git tags and the permanent identifier ledger will not be changed.');">
            <input type="hidden" name="action" value="delete_older_versions">
            <input type="hidden" name="track" value="stable">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">
            <button class="sc-btn sc-btn--sm sc-btn--danger">Delete all older</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
      <div class="sc-box-body">
        <?php if (empty($releases)): ?>
        <p class="sc-dim">No releases shipped yet.</p>
        <?php else: ?>
        <table class="sc-table">
          <thead>
            <tr>
              <th>Version</th>
              <th>Tag</th>
              <th>Date</th>
              <th>Size</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($releases as $rel): ?>
          <tr>
            <td>
              <?php if ($rel['is_latest']): ?>
                <span class="sc-dot sc-dot--live" title="Current latest"></span>
              <?php endif; ?>
              <a href="<?php echo htmlspecialchars($rel['download_url']); ?>" target="_blank">
                <?php echo htmlspecialchars($rel['version_full']); ?>
              </a>
              <?php if ($rel['schema_changes']): ?>
                <span class="sc-release-database-badge">DB</span>
              <?php endif; ?>
            </td>
            <td class="sc-dim sc-mono sc-release-tag-cell"><?php echo htmlspecialchars($rel['git_tag']); ?></td>
            <td class="sc-dim"><?php echo htmlspecialchars($rel['released_at']); ?></td>
            <td class="sc-dim sc-release-date-cell">
              <?php echo $rel['download_size'] ? number_format($rel['download_size'] / 1024, 0) . ' KB' : '—'; ?>
            </td>
            <td>
              <form method="post" onsubmit="return confirm('Delete <?php echo htmlspecialchars($rel['version_full']); ?>? This removes the zip and DB record.')">
                <input type="hidden" name="action"  value="delete_release">
                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">
                <input type="hidden" name="del_tag" value="<?php echo htmlspecialchars($rel['git_tag']); ?>">
                <button class="sc-btn sc-btn--sm sc-btn--danger">Delete</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    </div>

    <!-- ── Dev Build History ────────────────────────────────────────────── -->
    <div class="sc-box sc-release-section-spacing">
      <div class="sc-box-header">
        <span class="sc-box-title">Dev Build History</span>
        <div class="sc-release-history-heading">
          <span class="sc-release-dev-track">BITCHIN' track</span>
          <?php if (!empty($dev_builds)): ?>
          <form method="post" onsubmit="return confirm('Delete every older development package and history row? The newest development release will be kept. Git tags and the permanent identifier ledger will not be changed.');">
            <input type="hidden" name="action" value="delete_older_versions">
            <input type="hidden" name="track" value="dev">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">
            <button class="sc-btn sc-btn--sm sc-btn--danger">Delete all older</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
      <div class="sc-box-body">
        <?php if (empty($dev_builds)): ?>
        <p class="sc-dim">No dev builds yet.</p>
        <?php else: ?>
        <table class="sc-table">
          <thead>
            <tr>
              <th>Version</th>
              <th>Tag</th>
              <th>Size</th>
              <th>Built</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($dev_builds as $b): ?>
          <tr>
            <td>
              <a href="<?php echo htmlspecialchars($b['download_url']); ?>" target="_blank">
                <?php echo htmlspecialchars($b['version_full']); ?>
              </a>
              <?php if (isset($published_hotfix_counts[$b['version']])): ?>
                <span class="sc-dim"> · <?php echo $published_hotfix_counts[$b['version']]; ?> hotfixes</span>
              <?php endif; ?>
            </td>
            <td class="sc-dim sc-mono sc-release-tag-cell"><?php echo htmlspecialchars($b['git_tag']); ?></td>
            <td class="sc-dim sc-release-date-cell">
              <?php echo $b['download_size'] ? number_format($b['download_size'] / 1024, 0) . ' KB' : '—'; ?>
            </td>
            <td class="sc-dim sc-release-date-cell"><?php echo htmlspecialchars(substr($b['built_at'], 0, 16)); ?></td>
            <td>
              <form method="post" onsubmit="return confirm('Delete <?php echo htmlspecialchars($b['version_full']); ?>? This removes the zip and DB record.')">
                <input type="hidden" name="action" value="delete_dev_build">
                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">
                <input type="hidden" name="del_id" value="<?php echo (int)$b['id']; ?>">
                <button class="sc-btn sc-btn--sm sc-btn--danger">Delete</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    </div>

    <?php
    // Show current latest.json if it exists
    $json_path = rtrim(RELEASES_DIR, '/') . '/latest.json';
    if (file_exists($json_path)):
        $json_preview = file_get_contents($json_path);
    ?>
    <div class="sc-box">
      <div class="sc-box-header">
        <span class="sc-box-title">Current latest.json</span>
        <a href="<?php echo rtrim(RELEASES_URL, '/'); ?>/latest.json" target="_blank" class="sc-btn sc-btn--sm">View Live</a>
      </div>
      <div class="sc-box-body">
        <div class="sc-code-block sc-release-manifest-preview"><?php echo htmlspecialchars($json_preview); ?></div>
      </div>
    </div>
    <?php endif; ?>

    <!-- ── Signing key info ──────────────────────────────────────────────── -->
    <div class="sc-box sc-release-section-spacing">
      <div class="sc-box-header">
        <span class="sc-box-title">Signing Key</span>
        <span class="sc-dim sc-release-label-size">Ed25519</span>
      </div>
      <div class="sc-box-body">
        <?php if ($sc_derived_pubkey): ?>
        <p class="sc-dim sc-release-key-description">
          Public key for <code>core/release-pubkey.php</code> on all installs.
          Copy this value into <code>define('SNAPSMACK_RELEASE_PUBKEY', '…')</code>.
        </p>
        <div class="sc-code-block sc-release-public-key"><?php echo htmlspecialchars($sc_derived_pubkey); ?></div>
        <?php else: ?>
        <p class="sc-dim">Public key unavailable — check SMACK_RELEASE_PRIVKEY in sc-config.php.</p>
        <?php endif; ?>
      </div>
    </div>

    <!-- ── Key Rotation panel ─────────────────────────────────────────────── -->
    <div class="sc-box scq-release-n07">
      <div class="sc-box-header">
        <span class="sc-box-title">Key Rotation</span>
        <span class="sc-dim sc-release-label-size">Root-key-signed</span>
      </div>
      <div class="sc-box-body">

        <?php if (!empty($rot_ok)): ?>
        <div class="scq-release-n08">&#10003; Rotation files published to <code><?php echo rtrim(RELEASES_URL,'/'); ?>/key-rotation.json</code></div>
        <?php endif; ?>
        <?php if (!empty($rot_error)): ?>
        <div class="scq-release-n09">&#9888; <?php echo htmlspecialchars($rot_error); ?></div>
        <?php endif; ?>

        <p class="sc-dim sc-release-rotation-description">
          Use this when you need to rotate the release signing key. Installs that encounter
          a signature mismatch will fetch this file, verify it against the hardcoded root key,
          and automatically accept the new release key without manual intervention.
        </p>

        <p class="sc-dim sc-release-rotation-step">STEP 1 — Fill in the new pubkey and an optional reason, then copy the blob below.</p>
        <form method="POST" id="rotation-form">
          <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">
          <input type="hidden" name="rotation_issued_at" id="rot-issued-at" value="">
          <div class="sc-release-rotation-fields">
            <div>
              <label class="sc-label">New pubkey (64 hex)</label>
              <input type="text" name="rotation_new_pubkey" id="rot-new-pub"
                     value="<?php echo htmlspecialchars($sc_derived_pubkey); ?>"
                     class="sc-release-rotation-input"
                     maxlength="64" autocomplete="off" spellcheck="false">
            </div>
            <div>
              <label class="sc-label">Old pubkey (64 hex)</label>
              <input type="text" name="rotation_old_pubkey" id="rot-old-pub"
                     placeholder="previous public key"
                     class="sc-release-rotation-input"
                     maxlength="64" autocomplete="off" spellcheck="false">
            </div>
          </div>
          <div class="sc-release-rotation-field">
            <label class="sc-label">Reason (optional)</label>
            <input type="text" name="rotation_reason" id="rot-reason"
                   placeholder="e.g. Key compromise, routine rotation"
                   class="sc-release-full-width">
          </div>

          <label class="sc-label">Blob to sign (copy this, sign offline with root private key)</label>
          <div class="sc-code-block sc-release-rotation-preview" id="rot-blob-preview">
            <em class="sc-release-rotation-placeholder">Fill in new pubkey above to generate blob.</em>
          </div>

          <p class="sc-dim sc-release-rotation-step">STEP 2 — On your local machine, run (requires PHP + sodium):</p>
          <div class="sc-code-block sc-release-rotation-command">
            php -r "$blob = file_get_contents('rotation.json'); echo sodium_bin2hex(sodium_crypto_sign_detached($blob, sodium_hex2bin('YOUR_ROOT_PRIVKEY')));"
          </div>
          <p class="sc-dim sc-release-rotation-step">STEP 3 — Paste the resulting hex signature here and publish.</p>
          <input type="text" name="rotation_sig" id="rot-sig"
                 placeholder="128-char hex Ed25519 signature from root key"
                 class="sc-release-rotation-signature"
                 maxlength="128" autocomplete="off" spellcheck="false">

          <button type="submit" name="publish_rotation" value="1" class="sc-btn scq-release-n10"
                 
                  onclick="return confirm('Publish this key rotation? Installs will pick it up automatically on next signature failure.');">
            PUBLISH ROTATION
          </button>
        </form>

        <p class="sc-dim sc-release-rotation-step">OR — upload the two files PROTECT YOUR PACKAGE's offline rotation signer wrote (ptp_rotation.py). They are checked the same way and published exactly as signed.</p>
        <form method="POST" enctype="multipart/form-data">
          <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">
          <div class="sc-release-rotation-fields">
            <div>
              <label class="sc-label">key-rotation.json</label>
              <input type="file" name="rotation_json_file" accept=".json" required>
            </div>
            <div>
              <label class="sc-label">key-rotation.sig</label>
              <input type="file" name="rotation_sig_file" accept=".sig" required>
            </div>
          </div>
          <button type="submit" name="publish_rotation" value="1" class="sc-btn scq-release-n10"
                  onclick="return confirm('Publish this key rotation from the signed files?');">
            PUBLISH SIGNED ROTATION FILES
          </button>
        </form>

        <?php
        $rot_json_path = rtrim(RELEASES_DIR, '/') . '/key-rotation.json';
        if (file_exists($rot_json_path)):
            $rot_live = json_decode(file_get_contents($rot_json_path), true);
        ?>
        <hr class="scq-release-n11">
        <p class="sc-dim sc-release-label-size">ACTIVE ROTATION FILE</p>
        <table class="scq-release-n12">
          <tr><td class="scq-release-n13">Issued</td><td class="scq-release-n14"><?php echo htmlspecialchars($rot_live['issued_at'] ?? ''); ?></td></tr>
          <tr><td class="scq-release-n15">Reason</td><td><?php echo htmlspecialchars($rot_live['reason'] ?? '—'); ?></td></tr>
          <tr><td class="scq-release-n16">New key</td><td class="scq-release-n17"><?php echo htmlspecialchars($rot_live['new_pubkey'] ?? ''); ?></td></tr>
          <tr><td class="scq-release-n18">Old key</td><td class="scq-release-n19"><?php echo htmlspecialchars($rot_live['old_pubkey'] ?? ''); ?></td></tr>
        </table>
        <form method="POST" class="sc-release-details-spacing">
          <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_release_csrf); ?>">
          <button type="submit" name="delete_rotation" value="1" class="sc-btn sc-btn--sm scq-release-n20"
                 
                  onclick="return confirm('Delete the rotation file? Installs that have not yet updated their key will fall back to manual repair.');">
            DELETE ROTATION FILE
          </button>
        </form>
        <?php endif; ?>

      </div>
    </div>
  </div>

</div><!-- /.sc-grid-2 -->

<script>
// Auto-fill version, codename, and changelog fields when tag selection changes.
(function () {
    var repo    = <?php echo json_encode(SNAPSMACK_GITHUB_REPO); ?>;

    // Key rotation blob preview
    (function () {
        var newPub  = document.getElementById('rot-new-pub');
        var oldPub  = document.getElementById('rot-old-pub');
        var reason  = document.getElementById('rot-reason');
        var issued  = document.getElementById('rot-issued-at');
        var preview = document.getElementById('rot-blob-preview');
        if (!newPub || !issued || !preview) return;
        function updateBlob() {
            issued.value = new Date().toISOString().replace(/\.\d+Z$/, 'Z');
            var blob = JSON.stringify({
                new_pubkey: newPub.value.trim().toLowerCase(),
                old_pubkey: (oldPub ? oldPub.value.trim().toLowerCase() : ''),
                issued_at:  issued.value,
                reason:     (reason ? reason.value.trim() : ''),
            });
            preview.textContent = blob;
        }
        [newPub, oldPub, reason].forEach(function(el) {
            if (el) el.addEventListener('input', updateBlob);
        });
        updateBlob();
    }());
    var sel     = document.getElementById('tag-select');
    var vinp    = document.getElementById('version-input');
    var vfull   = document.getElementById('version-full-input');
    var codeinp = document.getElementById('codename-input');
    var clta    = document.getElementById('changelog-textarea');
    var clstat  = document.getElementById('changelog-status');
    if (!sel) return;

    // Mark fields as user-edited so auto-fill stops overwriting them.
    [vinp, vfull, codeinp].forEach(function (el) {
        if (el) el.addEventListener('input', function () { el.dataset.userEdited = '1'; });
    });
    if (clta) clta.addEventListener('input', function () { clta.dataset.userEdited = '1'; });

    // Parse CHANGELOG.md text for a specific version string.
    // Returns an array of plain-text entries (no bullets, no markdown).
    function parseChangelog(text, version) {
        var lines   = text.replace(/\r/g, '').split('\n');
        var entries = [];
        var inVer   = false;
        var section = '';
        var re      = new RegExp('^## ' + version.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(\\s|$)');

        for (var i = 0; i < lines.length; i++) {
            var line = lines[i];
            if (re.test(line)) {
                // Extract codename from heading: ## 0.7.8e — "Codename" (date)
                var cnMatch = line.match(/—\s+"([^"]+)"/);
                if (cnMatch && codeinp && !codeinp.dataset.userEdited) {
                    codeinp.value = cnMatch[1];
                }
                inVer = true;
                continue;
            }
            if (inVer && /^## /.test(line)) break;
            if (!inVer) continue;

            // Sub-section heading (### Added, ### Fixed, etc.)
            var secMatch = line.match(/^### (.+)$/);
            if (secMatch) { section = secMatch[1].trim(); continue; }

            // Bullet point
            var bulletMatch = line.match(/^[-*] (.+)$/);
            if (bulletMatch) {
                // Strip markdown bold (**text**) — leave plain text
                var text = bulletMatch[1].replace(/\*\*([^*]+)\*\*/g, '$1').trim();
                entries.push(section ? section + ': ' + text : text);
            }
        }
        return entries;
    }

    function fetchChangelog(tag, version) {
        if (!clta) return;
        if (clta.dataset.userEdited) return;
        // Proxy through sc-release.php to fetch by commit SHA (avoids GitHub CDN
        // tag-ref caching that causes stale results after a force-push).
        var url = 'sc-release.php?action=fetch_changelog&tag=' + encodeURIComponent(tag);
        if (clstat) { clstat.textContent = '⟳ loading…'; clstat.style.color = 'var(--sc-color-dim, #888)'; }
        fetch(url)
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (data) {
                console.log('[changelog proxy] response ok:', data.ok, 'error:', data.error || 'none');
                console.log('[changelog proxy] content length:', data.content ? data.content.length : 0);
                console.log('[changelog proxy] content preview:', data.content ? data.content.substring(0, 300) : '(empty)');
                if (!data.ok) throw new Error(data.error || 'proxy error');
                var entries = parseChangelog(data.content, version);
                console.log('[changelog proxy] version sought:', version, 'entries found:', entries.length);
                if (!clta.dataset.userEdited) {
                    if (entries.length) {
                        clta.value = entries.join('\n');
                        if (clstat) { clstat.textContent = '✓ ' + entries.length + ' entries from CHANGELOG.md'; clstat.style.color = 'var(--sc-color-ok, #4caf50)'; }
                    } else {
                        clta.value = '';
                        if (clstat) { clstat.textContent = '⚠ No entry found for ' + version + ' in CHANGELOG.md'; clstat.style.color = 'var(--sc-color-warn, #e6a817)'; }
                    }
                }
            })
            .catch(function (err) {
                if (clstat) { clstat.textContent = '✗ Could not fetch CHANGELOG.md — ' + err.message + ' (GitHub rate limit? Add a token to sc-config.php)'; clstat.style.color = 'var(--sc-color-err, #e05252)'; }
            });
    }

    sel.addEventListener('change', function () {
        var opt = sel.options[sel.selectedIndex];
        var v   = opt.dataset.version || '';
        var tag = opt.value;
        if (vinp  && !vinp.dataset.userEdited)  vinp.value  = v;
        if (vfull && !vfull.dataset.userEdited)  vfull.value = 'Alpha ' + v;
        if (v && tag) fetchChangelog(tag, v);
    });

    // Fire on page load for the default-selected tag.
    if (sel.options.length) {
        var opt = sel.options[sel.selectedIndex];
        var v   = opt.dataset.version || '';
        var tag = opt.value;
        if (vinp  && !vinp.value) vinp.value  = v;
        if (vfull && !vfull.value) vfull.value = 'Alpha ' + v;
        if (v && tag) fetchChangelog(tag, v);
    }

    // ── Dev tag select auto-fill ──────────────────────────────────────────
    var devSel   = document.getElementById('dev-tag-select');
    var devVinp  = document.getElementById('dev-version-input');
    var devVfull = document.getElementById('dev-version-full-input');
    var devClta  = document.getElementById('dev-changelog-textarea');
    var devClst  = document.getElementById('dev-changelog-status');
    if (devSel) {
        [devVinp, devVfull].forEach(function (el) {
            if (el) el.addEventListener('input', function () { el.dataset.userEdited = '1'; });
        });
        if (devClta) devClta.addEventListener('input', function () { devClta.dataset.userEdited = '1'; });

        function devFetchChangelog(tag, versionBare) {
            if (!devClta || devClta.dataset.userEdited) return;
            var url = 'sc-release.php?action=fetch_changelog&tag=' + encodeURIComponent(tag);
            if (devClst) { devClst.textContent = '⟳ loading…'; devClst.style.color = 'var(--sc-color-dim, #888)'; }
            fetch(url)
                .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .then(function (data) {
                    if (!data.ok) throw new Error(data.error || 'proxy error');
                    var version = tag.replace(/^v/i, '');
                    var entries = parseChangelog(data.content, version);
                    if (!entries.length && versionBare !== version) entries = parseChangelog(data.content, versionBare);
                    if (!devClta.dataset.userEdited) {
                        if (entries && entries.length) {
                            devClta.value = entries.join('\n');
                            if (devClst) { devClst.textContent = '✓ ' + entries.length + ' entries'; devClst.style.color = 'var(--sc-color-ok, #4caf50)'; }
                        } else {
                            devClta.value = '';
                            if (devClst) { devClst.textContent = '⚠ No entry found in CHANGELOG.md — enter manually'; devClst.style.color = 'var(--sc-color-warn, #e6a817)'; }
                        }
                    }
                })
                .catch(function (err) {
                    if (devClst) { devClst.textContent = '✗ ' + err.message; devClst.style.color = 'var(--sc-color-err, #e05252)'; }
                });
        }

        devSel.addEventListener('change', function () {
            var opt  = devSel.options[devSel.selectedIndex];
            var v    = opt.dataset.version || '';
            var vb   = opt.dataset.versionBare || v.replace(/D$/i, '');
            var tag  = opt.value;
            if (devVinp  && !devVinp.dataset.userEdited)  devVinp.value  = v;
            if (devVfull && !devVfull.dataset.userEdited)  devVfull.value = 'Alpha ' + v;
            if (tag) devFetchChangelog(tag, vb);
        });

        if (devSel.options.length) {
            var dopt = devSel.options[devSel.selectedIndex];
            var dv   = dopt.dataset.version || '';
            var dvb  = dopt.dataset.versionBare || dv.replace(/D$/i, '');
            var dtag = dopt.value;
            if (dtag) devFetchChangelog(dtag, dvb);
        }
    }
}());
</script>

<?php require __DIR__ . '/sc-layout-bottom.php'; ?>
<?php // ===== SNAPSMACK EOF =====
