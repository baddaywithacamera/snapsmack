<?php
/**
 * SMACK CENTRAL - Self-updater
 *
 * Pulls the latest tagged release of smack-central/ from GitHub,
 * runs sc-schema.sql idempotently, and records the installed tag.
 *
 * Safe to run repeatedly. sc-config.php is never touched.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once __DIR__ . '/sc-auth.php';

$sc_update_csrf = $_SESSION['sc_update_csrf'] ??= bin2hex(random_bytes(32));
$sc_update_pull = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'pull';
if ($sc_update_pull) {
    $submitted_csrf = $_POST['csrf'] ?? null;
    if (!is_string($submitted_csrf) || !hash_equals($sc_update_csrf, $submitted_csrf)) {
        http_response_code(403);
        exit('Invalid update request. Reload the Update page and try again.');
    }
}

require_once __DIR__ . '/sc-version.php';
require_once __DIR__ . '/sc-copy-reason.php';   // SS-1820: say why a copy failed
require_once __DIR__ . '/sc-update-fetch.php';  // SS-1820: fetch only what is installed

// SC_VERSION is immutable for the lifetime of this PHP request. A successful
// self-update rewrites sc-version.php, so keep a request-local display value
// that can immediately reflect the version just installed.
$sc_runtime_version = SC_VERSION;
$sc_runtime_codename = SC_CODENAME;

// ── HTTP + GitHub helpers (guarded — sc-release.php may already define them) ──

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
                CURLOPT_USERAGENT      => 'SnapSmack-SC/1.0',
            ];
            if ($extra_headers) $opts[CURLOPT_HTTPHEADER] = $extra_headers;
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            return ($body !== false && $code === 200) ? $body : false;
        }
        $ctx_opts = ['http' => ['timeout' => $timeout, 'user_agent' => 'SnapSmack-SC/1.0']];
        if ($extra_headers) $ctx_opts['http']['header'] = implode("\r\n", $extra_headers);
        return @file_get_contents($url, false, stream_context_create($ctx_opts));
    }
}

if (!function_exists('sc_download_to_file')) {
    /**
     * Stream a URL straight to a file on disk. Unlike sc_http_raw(), this NEVER
     * holds the whole body in memory — required for the GitHub repo archive,
     * which is ~220MB and FATALS a shared host's memory_limit when buffered as a
     * PHP string. Proven: buffering 220MB dies under a 128MB limit; streaming
     * peaks at +0MB. Returns true only on a clean 200 with the file written.
     */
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
                CURLOPT_USERAGENT       => 'SnapSmack-SC/1.0',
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
            'user_agent'      => 'SnapSmack-SC/1.0',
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
        $headers = ['Accept: application/vnd.github.v3+json', 'User-Agent: SnapSmack-SC/1.0'];
        if (defined('SNAPSMACK_GITHUB_TOKEN') && SNAPSMACK_GITHUB_TOKEN) {
            $headers[] = 'Authorization: token ' . SNAPSMACK_GITHUB_TOKEN;
        }
        $body = sc_http_raw('https://api.github.com/' . ltrim($endpoint, '/'), $headers, 15);
        if ($body === false) return false;
        $data = json_decode($body, true);
        return is_array($data) ? $data : false;
    }
}

// ── Preflight: required constants ─────────────────────────────────────────────

$preflight_errors = [];
// SS-1524: the self-update reads GitHub and signs nothing, so it does not need
// the release signing key. Requiring it would have stopped SMACK CENTRAL
// updating itself once that key moved off this server.
foreach (['SNAPSMACK_GITHUB_REPO'] as $_const) {
    if (!defined($_const) || !constant($_const)) {
        $preflight_errors[] = "<code>{$_const}</code> is not defined in sc-config.php.";
    }
}

// ── Load settings ─────────────────────────────────────────────────────────────

$sc_db = sc_db();
$settings = $sc_db->query("SELECT setting_key, setting_val FROM sc_settings")
                   ->fetchAll(PDO::FETCH_KEY_PAIR);

$installed_ref = $settings['sc_installed_ref'] ?? '';  // stores tag name, e.g. "0.7.9e"

// ── Check latest tag on GitHub ────────────────────────────────────────────────

$latest_tag      = '';
$latest_tag_sha  = '';
$check_error     = '';

$tags_data = $preflight_errors ? false : sc_github_get('repos/' . SNAPSMACK_GITHUB_REPO . '/tags?per_page=20');
if (is_array($tags_data) && !empty($tags_data)) {
    // Filter out non-SnapSmack release tags. SYBU and other companion tools
    // tag with prefixes (vSYBU-*) that PHP's version_compare normalises in
    // ways that can sort them above the real release tags. Only consider
    // pure semver tags like v0.7.77 or 0.7.77.
    $tags_data = array_values(array_filter($tags_data, function($t) {
        $name = $t['name'] ?? '';
        return (bool) preg_match('/^v?\d+\.\d+\.\d+[a-z]?$/i', $name);
    }));
    if (empty($tags_data)) {
        // After filtering, no SnapSmack release tags found.
        // Fall through; the empty check below will surface a clear error.
    }
    // Sort tags by version descending — GitHub order is unreliable.
    // Normalises trailing patch letters (0.7.9k → 0.7.9.11) so version_compare works.
    $normalise_ver = function(string $v): string {
        $v = ltrim($v, 'v');
        if (preg_match('/^(\d+(?:\.\d+)*)([a-z])$/i', $v, $m)) {
            return $m[1] . '.' . (ord(strtolower($m[2])) - ord('a') + 1);
        }
        return $v . '.0';
    };
    usort($tags_data, function($a, $b) use ($normalise_ver) {
        return version_compare($normalise_ver($b['name']), $normalise_ver($a['name']));
    });
    $latest_tag     = $tags_data[0]['name']          ?? '';
    $latest_tag_sha = $tags_data[0]['commit']['sha'] ?? '';
} else {
    $check_error = 'Could not reach GitHub API. Check your token and network.';
}

$up_to_date = $latest_tag && $installed_ref && ($installed_ref === $latest_tag);

// ── Handle update POST ────────────────────────────────────────────────────────

$result_log  = [];
$result_ok   = null;

if ($sc_update_pull) {

    if (!$latest_tag) {
        $result_log[] = ['err', 'No tags found on GitHub — cannot pull.'];
        $result_ok    = false;
    } else {

    $repo    = SNAPSMACK_GITHUB_REPO;
    $zip_url = "https://github.com/{$repo}/archive/refs/tags/{$latest_tag}.zip";
    $tmp_zip = sys_get_temp_dir() . '/sc_update_' . bin2hex(random_bytes(8)) . '.zip';
    $tmp_dir = sys_get_temp_dir() . '/sc_update_' . bin2hex(random_bytes(8)) . '/';

    try {
        // 1. Fetch the release ─────────────────────────────────────────────
        $headers = ['User-Agent: SnapSmack-SC/1.0'];
        if (defined('SNAPSMACK_GITHUB_TOKEN') && SNAPSMACK_GITHUB_TOKEN) {
            $headers[] = 'Authorization: token ' . SNAPSMACK_GITHUB_TOKEN;
        }
        mkdir($tmp_dir, 0755, true);
        // SS-1820 (PM 13703): only the files this update installs, about a
        // third of the whole archive, into the layout the archive gave.
        $fetched = sc_update_fetch_release($repo, (string)$latest_tag_sha, $tmp_dir, 'sc_github_get',
            static fn(string $url, string $dest): bool => sc_download_to_file($url, $dest, $headers));
        if ($fetched['ok']) {
            $wrapper = $tmp_dir;
            $result_log[] = ['ok', "Fetched {$latest_tag}: {$fetched['files']} files ("
                . round($fetched['bytes'] / 1024) . ' KB), only what this update installs'];
        } else {
            // The whole archive still works; say why it is being used.
            $result_log[] = ['warn', 'Could not fetch only the needed files (' . $fetched['msg']
                . ') — downloading the whole release archive instead'];
            // Stream to disk — the archive is ~440MB and buffering it in memory
            // fatals a shared host's memory_limit. See sc_download_to_file().
            if (!sc_download_to_file($zip_url, $tmp_zip, $headers) || filesize($tmp_zip) < 1000) {
                @unlink($tmp_zip);
                throw new RuntimeException('Failed to download repo zip from GitHub (~440MB — a shared host may be timing out or low on memory/disk).');
            }
            $result_log[] = ['ok', "Downloaded {$latest_tag} zip (" . round(filesize($tmp_zip) / 1024) . ' KB)'];
            $archive_dir = $tmp_dir . 'archive/';
            mkdir($archive_dir, 0755, true);
            $zip = new ZipArchive();
            if ($zip->open($tmp_zip) !== true) {
                throw new RuntimeException('Could not open zip archive.');
            }
            $zip->extractTo($archive_dir);
            $zip->close();
            $result_log[] = ['ok', 'Extracted archive'];
            // Find wrapper prefix (e.g. snapsmack-master/)
            $entries = array_diff(scandir($archive_dir), ['.', '..']);
            $wrapper = count($entries) === 1 ? $archive_dir . reset($entries) . '/' : $archive_dir;
        }
        $sc_src  = $wrapper . 'smack-central/';

        if (!is_dir($sc_src)) {
            throw new RuntimeException('smack-central/ not found in extracted archive.');
        }

        // Apply the incoming additive schema before replacing any installed code.
        $canonical_path = $wrapper . 'smack-central/schemas/sc-smackcent-canonical.sql';
        $schema_sql = is_file($canonical_path) ? file_get_contents($canonical_path) : false;
        if ($schema_sql === false || trim($schema_sql) === '') {
            throw new RuntimeException('Incoming Central schema missing or unreadable. No code was copied.');
        }
        $schema_errs = sc_apply_schema($sc_db, $schema_sql);
        if ($schema_errs) {
            throw new RuntimeException('Central schema preflight failed. No code was copied. ' . implode('; ', $schema_errs));
        }
        $result_log[] = ['ok', 'Central schema sync complete before copying code'];

        // The Central forum loads this CMS renderer before opening its database.
        // Central fills this missing dependency and keeps any installed renderer.
        $forum_renderer = 'core/forum-post-body.php';
        $forum_renderer_dest = dirname(__DIR__) . '/' . $forum_renderer;
        if (!is_file($forum_renderer_dest)) {
            $forum_renderer_src = $wrapper . $forum_renderer;
            if (!is_file($forum_renderer_src)) {
                throw new RuntimeException("Forum renderer missing from release: {$forum_renderer}");
            }
            if (!is_dir(dirname($forum_renderer_dest))
                && !@mkdir(dirname($forum_renderer_dest), 0755, true)) {
                throw new RuntimeException("Could not create directory for {$forum_renderer}");
            }
            $forum_renderer_why = sc_copy_or_reason($forum_renderer_src, $forum_renderer_dest);
            if ($forum_renderer_why !== '') {
                throw new RuntimeException("Could not deploy {$forum_renderer} ({$forum_renderer_why})");
            }
            $result_log[] = ['ok', 'Missing shared forum renderer deployed'];
        }

        // 3. Copy smack-central/ files into place ─────────────────────────────
        // sc-config.php: never touched — live server config.
        // sc-db.php: never touched — DB connection changes require manual deploy
        //   so a bad tag cannot silently drop sc_enemy_db() or sc_forum_db().
        $protected_files = ['sc-config.php', 'sc-db.php', 'sc-version.php'];
        $dest_dir        = __DIR__ . '/';
        $copied          = 0;
        $skipped         = 0;

        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sc_src, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iter as $item) {
            $rel  = $iter->getSubPathname();
            $dest = $dest_dir . $rel;

            if ($item->isDir()) {
                if (!is_dir($dest)) mkdir($dest, 0755, true);
                continue;
            }

            if (in_array(basename($rel), $protected_files, true)) {
                $skipped++;
                continue;
            }

            // SS-1820: this copy was never checked, so a file that failed
            // to copy was still counted as installed. Each failure is now
            // reported with its reason, and not counted.
            $copy_why = sc_copy_or_reason($item->getPathname(), $dest);
            if ($copy_why !== '') {
                $result_log[] = ['err', "smack-central/{$rel} NOT installed ({$copy_why})"];
                continue;
            }
            $copied++;
        }
        $result_log[] = ['ok', "smack-central/: {$copied} files installed" . ($skipped ? ", {$skipped} protected skipped" : '')];

        // 3a. Deploy the packager's out-of-tree dependency: tools/skin-scan.php.
        // sc-skins.php require_once's it for the gallery clean-gate, but it lives
        // OUTSIDE smack-central/, so the smack-central-only copy above misses it and
        // the packager fatals. Ship it alongside.
        $scan_src = $wrapper . 'tools/skin-scan.php';
        if (is_file($scan_src)) {
            $scan_dst = dirname(__DIR__) . '/tools/skin-scan.php';
            if (!is_dir(dirname($scan_dst))) @mkdir(dirname($scan_dst), 0755, true);
            $result_log[] = copy($scan_src, $scan_dst)
                ? ['ok',  'tools/skin-scan.php deployed (packager clean-gate)']
                : ['warn', 'Could not deploy tools/skin-scan.php — gate will be skipped'];
        }

        // 3a. Deploy the skin packager's trusted CMS authority files. The
        // packager deliberately evaluates candidates against the installed
        // release, never against policy supplied by the candidate skin/ref.
        // These files live outside smack-central/, so omitting them makes the
        // fail-closed gate unavailable and prevents every skin publication.
        $authority_files = [
            'core/skin-security-policy.php',
            'core/manifest-inventory.php',
            'core/version-series.php', // Keep the Skin Packager version gate in sync.
            'assets/ASSET-INVENTORY.json',
        ];
        $authority_root = dirname(__DIR__);
        foreach ($authority_files as $authority_rel) {
            $authority_src = $wrapper . $authority_rel;
            $authority_dst = $authority_root . '/' . $authority_rel;
            if (!is_file($authority_src)) {
                throw new RuntimeException("Trusted skin authority file missing from release: {$authority_rel}");
            }
            if (!is_dir(dirname($authority_dst)) && !@mkdir(dirname($authority_dst), 0755, true)) {
                throw new RuntimeException("Could not create trusted authority directory for {$authority_rel}");
            }
            $authority_why = sc_copy_or_reason($authority_src, $authority_dst);
            if ($authority_why !== '') {
                throw new RuntimeException("Could not deploy trusted skin authority file: {$authority_rel} ({$authority_why})");
            }
        }
        $result_log[] = ['ok', 'Trusted skin authority deployed (policy + inventories)'];

        // 3a. Write sc-version.php from the pulled tag ────────────────────────
        // sc-version.php in git is never updated (would require a commit per release).
        // We derive the version string from the tag and write it explicitly so
        // the Running row in sc-update.php reflects the actual installed version.
        $tag_version  = ltrim($latest_tag, 'v');   // "0.7.235D"
        // Fetch the codename from latest-dev.json on disk if available, else blank.
        $dev_json_path = dirname(__DIR__) . '/releases/latest-dev.json';
        $tag_codename  = '';
        if (file_exists($dev_json_path)) {
            $dev_json = json_decode(file_get_contents($dev_json_path), true);
            $tag_codename = $dev_json['codename'] ?? '';
        }
        $sc_ver_content = "<?php\n"
            . "// Auto-written by sc-update.php on pull — do not edit by hand.\n"
            . "define('SC_VERSION',  '" . addslashes($tag_version) . "');\n"
            . "define('SC_CODENAME', '" . addslashes($tag_codename) . "');\n"
            . "// ===== SNAPSMACK EOF =====\n";
        file_put_contents($dest_dir . 'sc-version.php', $sc_ver_content);
        $sc_runtime_version = $tag_version;
        $sc_runtime_codename = $tag_codename;
        $result_log[] = ['ok', "sc-version.php updated to {$tag_version}"];

        // 3b. Copy projects/snapsmack-ca/ files to web root ───────────────────
        // These are the public-facing SC API endpoints and snapsmack.ca assets.
        // Protected: release zips/manifests (managed by Release Packager),
        //   .gitignore, .sc-sessions/ session storage.
        $webroot_src = $wrapper . 'projects/snapsmack-ca/';

        if (is_dir($webroot_src)) {
            $webroot_dest    = dirname(__DIR__) . '/';
            $skip_dirs       = ['.sc-sessions', '.git'];
            $skip_extensions = ['zip'];
            $skip_files      = ['.gitignore'];
            $wr_copied       = 0;
            $wr_failed       = 0;

            $wr_iter = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($webroot_src, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($wr_iter as $wr_item) {
                $rel  = $wr_iter->getSubPathname();
                $dest = $webroot_dest . $rel;

                // Skip protected directories (check any path segment)
                $skip = false;
                foreach (explode('/', str_replace('\\', '/', $rel)) as $seg) {
                    if (in_array($seg, $skip_dirs, true)) { $skip = true; break; }
                }
                if ($skip) continue;

                if ($wr_item->isDir()) {
                    if (!is_dir($dest)) mkdir($dest, 0755, true);
                    continue;
                }

                $fname = basename($rel);
                $ext   = strtolower(pathinfo($fname, PATHINFO_EXTENSION));

                if (in_array($fname, $skip_files, true)) continue;
                if (in_array($ext, $skip_extensions, true)) continue;

                // SS-2186: checked like the smack-central/ copy (SS-1820). A
                // file that did not copy is reported with its reason and is
                // not counted as installed.
                $wr_why = sc_copy_or_reason($wr_item->getPathname(), $dest);
                if ($wr_why !== '') {
                    $result_log[] = ['err', "web root {$rel} NOT installed ({$wr_why})"];
                    $wr_failed++;
                    continue;
                }
                $wr_copied++;
            }
            $result_log[] = [$wr_failed ? 'warn' : 'ok', "snapsmack.ca web root: {$wr_copied} files installed"
                . ($wr_failed ? ", {$wr_failed} NOT installed (listed above)" : '')];
        } else {
            $result_log[] = ['warn', 'projects/snapsmack-ca/ not found in archive — web-root files not updated'];
        }

        // 3c. Copy projects/forum-server/api/forum/ to the forum web root ─────
        // The admin support forum API. Deploys to <webroot>/api/forum/ so the
        // endpoints resolve at snapsmack.ca/api/forum/. config.php holds the live
        // forum DB creds + FORUM_MOD_KEY and is NEVER overwritten. The uploads/
        // dir holds user-posted images and is hardened so nothing in it can ever
        // execute as a script.
        $forum_src = $wrapper . 'projects/forum-server/api/forum/';
        if (is_dir($forum_src)) {
            // 3c-i. FORUM SCHEMA FIRST, BEFORE THE CODE THAT NEEDS IT ─────────
            // This used to run as step 4a, AFTER the file copy below. The
            // forum-schema file says in its own header "RUN THIS BEFORE
            // deploying the API change", and the updater did the opposite.
            //
            // WHY IT MATTERED EVEN THOUGH NOTHING CRASHED, which is what made
            // it easy to miss: the moderation logger fails open by design, so
            // new API files running against a database with no
            // ss_forum_mod_log table do not error -- they just record nothing.
            // Every act of moderation between the copy and the schema sync was
            // silently unlogged, and if the sync then warned or failed, the
            // trail stayed empty indefinitely while the forum looked healthy.
            // An audit log that is missing is worse than one that is late,
            // because nothing tells you it is missing.
            //
            // Kept inside this is_dir() guard so the behaviour is unchanged
            // otherwise: the schema is still only applied when the forum is
            // actually present in the archive. Every statement in it is
            // IF NOT EXISTS-guarded, so this is safe on every update.
            if (function_exists('sc_forum_db')) {
                $forum_schema_path = $wrapper . 'projects/forum-server/forum-schema.sql';
                if (file_exists($forum_schema_path)) {
                    try {
                        $forum_db   = sc_forum_db();
                        $forum_errs = sc_apply_schema($forum_db, file_get_contents($forum_schema_path));
                        $result_log[] = $forum_errs
                            ? ['warn', 'Forum schema: ' . implode('; ', $forum_errs)]
                            : ['ok', 'Forum schema sync complete (forum-schema.sql), before the API copy'];
                    } catch (Throwable $e) {
                        $result_log[] = ['warn', 'Forum schema skipped: ' . $e->getMessage()];
                    }
                } else {
                    $result_log[] = ['warn', 'forum-schema.sql not found in archive — forum schema not synced'];
                }
            }

            $forum_dest      = dirname(__DIR__) . '/api/forum/';
            if (!is_dir($forum_dest)) mkdir($forum_dest, 0755, true);
            $forum_protected = ['config.php'];
            $fr_copied       = 0;
            $fr_skipped      = 0;
            $fr_failed       = 0;

            $fr_iter = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($forum_src, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($fr_iter as $fr_item) {
                $rel  = $fr_iter->getSubPathname();
                $dest = $forum_dest . $rel;

                if ($fr_item->isDir()) {
                    if (!is_dir($dest)) mkdir($dest, 0755, true);
                    continue;
                }
                if (in_array(basename($rel), $forum_protected, true)) { $fr_skipped++; continue; }
                $fr_why = sc_copy_or_reason($fr_item->getPathname(), $dest);   // SS-2186
                if ($fr_why !== '') {
                    $result_log[] = ['err', "api/forum/{$rel} NOT installed ({$fr_why})"];
                    $fr_failed++;
                    continue;
                }
                $fr_copied++;
            }

            // Harden the uploads dir: it must exist, and nothing inside it may
            // ever run as PHP (covers mod_php AND FPM/FastCGI). Re-encoding on
            // upload already strips any payload; this is defense in depth.
            $uploads_dir = $forum_dest . 'uploads/';
            if (!is_dir($uploads_dir)) mkdir($uploads_dir, 0755, true);
            $uploads_ht = $uploads_dir . '.htaccess';
            if (!file_exists($uploads_ht)) {
                file_put_contents($uploads_ht,
                    "# Auto-written by sc-update.php — user uploads must never execute.\n"
                  . "php_flag engine off\n"
                  . "RemoveHandler .php .phtml .php3 .php4 .php5 .php7 .phps\n"
                  . "RemoveType .php .phtml .php3 .php4 .php5 .php7 .phps\n"
                  . "<FilesMatch \"\\.(php|phtml|php[0-9]|phps)$\">\n"
                  . "  Require all denied\n"
                  . "</FilesMatch>\n"
                );
            }
            $result_log[] = [$fr_failed ? 'warn' : 'ok', "api/forum/: {$fr_copied} files installed"
                . ($fr_skipped ? ", {$fr_skipped} protected skipped" : '')
                . ($fr_failed ? ", {$fr_failed} NOT installed (listed above)" : '')];
        } else {
            $forum_src = '';   // signal "no forum in archive" to the schema step
            $result_log[] = ['warn', 'projects/forum-server/api/forum/ not found in archive — forum not updated'];
        }

        // 5. Record installed tag ─────────────────────────────────────────────
        $sc_db->prepare("
            INSERT INTO sc_settings (setting_key, setting_val)
            VALUES ('sc_installed_ref', ?)
            ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)
        ")->execute([$latest_tag]);
        $result_log[] = ['ok', "Recorded installed tag: {$latest_tag}"];

        $result_ok     = true;
        $installed_ref = $latest_tag;
        $up_to_date    = true;

    } catch (RuntimeException $e) {
        $result_log[] = ['err', $e->getMessage()];
        $result_ok    = false;
    } finally {
        // Clean up temp files
        if (file_exists($tmp_zip)) unlink($tmp_zip);
        if (is_dir($tmp_dir)) {
            $clean = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tmp_dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($clean as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($tmp_dir);
        }
    }
    } // end else ($latest_tag)
}

// ── Schema helper ─────────────────────────────────────────────────────────────

/**
 * Execute a SQL file statement-by-statement, ignoring errors that mean
 * "already applied": duplicate column (1060), table exists (1050),
 * duplicate key (1061), can't drop non-existent key (1091).
 *
 * Returns an array of unexpected error strings (empty = clean run).
 */
function sc_apply_schema(PDO $pdo, string $sql): array {
    $idempotent = [1050, 1060, 1061, 1091];
    $errors     = [];

    // Strip comments and split on semicolons
    $sql   = preg_replace('/--[^\n]*\n/', "\n", $sql);
    $sql   = preg_replace('#/\*.*?\*/#s', '', $sql);
    $stmts = array_filter(array_map('trim', explode(';', $sql)));

    foreach ($stmts as $stmt) {
        try {
            $pdo->exec($stmt);
        } catch (PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0);
            if (!in_array($code, $idempotent, true)) {
                $errors[] = $e->getMessage();
            }
        }
    }
    return $errors;
}

// ── Page ──────────────────────────────────────────────────────────────────────

$sc_page_title = 'Update Smack Central';
$sc_active_nav = 'sc-update.php';
include __DIR__ . '/sc-layout-top.php';
?>

<div class="sc-page-header">
    <h1 class="sc-page-title">Update Smack Central</h1>
    <p class="sc-page-sub">Pulls the latest tagged release from GitHub. sc-config.php is never touched.</p>
</div>

<?php if ($preflight_errors): ?>
    <div class="sc-card scq-update-n01">
        <h2 class="sc-card-title scq-update-n02">Configuration incomplete</h2>
        <p class="scq-update-n03">
            Add the following to <code>sc-config.php</code> on the server:
        </p>
        <ul class="scq-update-n04">
            <?php foreach ($preflight_errors as $e): ?>
                <li class="scq-update-n07">✗ <?php echo $e; ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($result_log): ?>
    <div class="sc-card scq-update-n05">
        <h2 class="sc-card-title">Update <?php echo $result_ok ? 'Complete' : 'Failed'; ?></h2>
        <ul class="sc-update-log">
            <?php foreach ($result_log as [$status, $msg]): ?>
                <li class="sc-log-<?php echo $status; ?>">
                    <?php echo $status === 'ok' ? '✓' : ($status === 'warn' ? '⚠' : '✗'); ?>
                    <?php echo htmlspecialchars($msg); ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<div class="sc-card">
    <h2 class="sc-card-title">Status</h2>

    <table class="sc-update-status-table">
        <tr>
            <th>Version</th>
            <td>
                <?php if ($installed_ref): ?>
                    <code><?php echo htmlspecialchars($installed_ref); ?></code>
                    <?php if ($sc_runtime_codename): ?>
                        <span class="sc-muted">(<?php echo htmlspecialchars($sc_runtime_codename); ?>)</span>
                    <?php endif; ?>
                    <?php
                    $running_norm  = ltrim($sc_runtime_version, 'v');
                    $installed_norm = ltrim($installed_ref, 'v');
                    if ($running_norm !== $installed_norm):
                    ?>
                        <span class="sc-warn scq-update-n08">⚠ file reports <?php echo htmlspecialchars($sc_runtime_version); ?> — re-pull to sync</span>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="sc-muted">Not recorded — run an update to set baseline.</span>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th>Latest release</th>
            <td>
                <?php if ($check_error): ?>
                    <span class="sc-warn"><?php echo htmlspecialchars($check_error); ?></span>
                <?php elseif ($latest_tag): ?>
                    <code><?php echo htmlspecialchars($latest_tag); ?></code>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th>State</th>
            <td>
                <?php if ($check_error): ?>
                    <span class="sc-muted">Unknown</span>
                <?php elseif ($up_to_date): ?>
                    <span class="sc-ok">Up to date</span>
                <?php else: ?>
                    <span class="sc-warn">Update available</span>
                <?php endif; ?>
            </td>
        </tr>
    </table>

    <?php if (!$check_error && $latest_tag): ?>
        <form method="post" action="sc-update.php" class="scq-update-n06"
              onsubmit="return confirm('Pull <?php echo htmlspecialchars($latest_tag, ENT_QUOTES); ?> from GitHub and apply?\n\nsc-config.php will not be touched.');">
            <input type="hidden" name="action" value="pull">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($sc_update_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <button type="submit" class="sc-btn sc-btn-primary">
                <?php echo $up_to_date ? 'Re-pull ' . htmlspecialchars($latest_tag) : 'Pull ' . htmlspecialchars($latest_tag); ?>
            </button>
        </form>
    <?php endif; ?>
</div>

<style>
.sc-update-log {
    list-style: none;
    margin: 12px 0 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
    font-size: 0.85rem;
    font-family: monospace;
}
.sc-log-ok   { color: #6fcf6f; }
.sc-log-warn { color: #e6a817; }
.sc-log-err  { color: #e05555; }
.sc-update-status-table { border-collapse: collapse; width: 100%; font-size: 0.88rem; }
.sc-update-status-table th,
.sc-update-status-table td { padding: 8px 12px; text-align: left; border-bottom: 1px solid var(--sc-border, #2a2a2a); }
.sc-update-status-table th { width: 160px; color: var(--sc-text-muted, #888); font-weight: 500; }
.sc-ok   { color: #6fcf6f; font-weight: 500; }
.sc-warn { color: #e6a817; font-weight: 500; }
.sc-muted { color: var(--sc-text-muted, #888); }
</style>

<?php include __DIR__ . '/sc-layout-bottom.php'; ?>
<?php // ===== SNAPSMACK EOF =====
