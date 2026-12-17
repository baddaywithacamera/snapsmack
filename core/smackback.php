<?php
// SNAPSMACK_EOF_HEADER
//     
// Diagnostic logger — fire-and-forget JSON-lines troubleshooting log (logs/).
require_once __DIR__ . '/diaglog.php';

// ─── HUB BREACH REPORTING (Phase 2 — paranoid mode) ────────────────────────

/**
 * Report a local breach to the multisite hub.
 * Called only on spokes running in paranoid mode.
 * Sends a POST to the hub's multisite/smackback/report endpoint.
 * Failures are logged but do not block local breach handling.
 *
 * @param  string[] $tampered
 * @param  string[] $missing
 * @param  string[] $truncated
 * @param  string[] $corrupted
 * @return void
 */
function smackback_hub_report(
    array $tampered,
    array $missing,
    array $truncated = [],
    array $corrupted = []
): void {
    global $pdo;

    // Find our registered hub
    $hub = $pdo->query(
        "SELECT site_url, api_key_remote FROM snap_multisite_nodes
         WHERE role = 'hub' LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    if (!$hub || empty($hub['site_url']) || empty($hub['api_key_remote'])) {
        error_log('SMACKBACK: No hub configured or missing API key — breach not reported to hub');
        return;
    }

    $url     = rtrim($hub['site_url'], '/') . '/api.php?route=multisite/smackback/report';
    $payload = json_encode([
        'tampered'    => $tampered,
        'missing'     => $missing,
        'truncated'   => $truncated,
        'corrupted'   => $corrupted,
        'detected_at' => date('c'),
    ]);

    if (!function_exists('curl_init')) {
        // No cURL — skip hub report (rare on modern PHP, log and bail)
        error_log('SMACKBACK: cURL unavailable — hub breach report skipped');
        return;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $hub['api_key_remote'],
            'Content-Type: application/json',
            'Accept: application/json',
        ],
    ]);

    $result = curl_exec($ch);
    $code   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err    = curl_error($ch);

    if (!$result || $code !== 200) {
        error_log("SMACKBACK: Hub breach report failed — HTTP {$code} {$err}");
        return;
    }

    $data = json_decode($result, true);
    if (!empty($data['breach_count']) && (int)$data['breach_count'] >= 2) {
        // Hub has flagged a coordinated breach — note it locally
        error_log("SMACKBACK: Hub reports coordinated breach on {$data['breach_count']} spokes");
    }
}

// ─── SKIN JS SECURITY SCAN ───────────────────────────────────────────────────

/**
 * External script hosts that non-base skins are allowed to load from.
 * Anything not on this list is flagged as a violation (or warning if custom JS is enabled).
 */
if (!defined('SMACKBACK_JS_TRUSTED_HOSTS')) {
    define('SMACKBACK_JS_TRUSTED_HOSTS', [
        'cdnjs.cloudflare.com',
        'fonts.googleapis.com',
        'fonts.gstatic.com',
        'code.jquery.com',
        'cdn.jsdelivr.net',
        'unpkg.com',
    ]);
}

/**
 * Core skins that ship with the base release and are always trusted.
 * Never scanned for JS violations.
 */
if (!defined('SMACKBACK_BASE_SKINS')) {
    define('SMACKBACK_BASE_SKINS', ['50-shades-of-noah-grey', 'new-horizon']);
}

/**
 * Scan all non-base installed skins for inline or unauthorized JS.
 *
 * Severity levels:
 *   'violation' — eval(), external script from untrusted host
 *   'warning'   — atob(), document.write(), inline <script> block
 *   'info'      — inline <script> when skin_allow_custom_js is enabled
 *
 * Each finding array:
 *   ['skin', 'file', 'line', 'type', 'detail', 'severity']
 *
 * @param  bool $allow_custom  If true (skin_allow_custom_js=1), demote violations → warnings,
 *                             inline scripts → info. eval() is never demoted.
 * @return array
 */
/**
 * Blank comment spans in a set of source lines so the JS-pattern scanner does not
 * match <script>/eval()/atob()/document.write() that appear *inside comments*.
 *
 * Returns an array the same length as $lines (line numbers preserved), with comment
 * content replaced by spaces. Handles:
 *   - /* ... *\/ block comments (PHP/JS/CSS), tracked across lines
 *   - <!-- ... --> HTML comments, tracked across lines
 *   - //  line comments (PHP/JS), but NOT "//" that is part of "://" (URL-safe)
 *   - leading #  line comments (PHP), only when the line is wholly a comment
 *
 * Deliberately conservative: it never strips inside a "://" sequence, so a real
 * <script src="https://untrusted-host"> is always left intact for detection. Code
 * outside comments is untouched, so eval()/external-script findings are unaffected.
 *
 * @param  string[] $lines  File lines (FILE_IGNORE_NEW_LINES).
 * @param  string   $ext    Lowercase file extension (php|js|html|htm).
 * @return string[]         Comment-stripped lines, same indices/count.
 */
function smackback_strip_comments(array $lines, string $ext): array {
    $out      = [];
    $in_block = false; // inside /* ... */
    $in_html  = false; // inside <!-- ... -->

    foreach ($lines as $line) {
        $len = strlen($line);

        // Whole-line PHP "#" comment (after optional leading whitespace), when not
        // already mid block/html comment. Kept simple to avoid touching JS "#field"
        // or "#fff"-style tokens that are not line-leading.
        if (!$in_block && !$in_html && $ext === 'php'
            && preg_match('/^\s*#/', $line)) {
            $out[] = '';
            continue;
        }

        $res = '';
        $j   = 0;
        while ($j < $len) {
            if ($in_block) {
                $close = strpos($line, '*/', $j);
                if ($close === false) { $j = $len; break; }
                $j = $close + 2; $in_block = false; continue;
            }
            if ($in_html) {
                $close = strpos($line, '-->', $j);
                if ($close === false) { $j = $len; break; }
                $j = $close + 3; $in_html = false; continue;
            }
            if (substr($line, $j, 2) === '/*') { $in_block = true; $j += 2; continue; }
            if (substr($line, $j, 4) === '<!--') { $in_html = true; $j += 4; continue; }
            if (substr($line, $j, 2) === '//') {
                // Only a comment if not part of "://" (URL scheme separator).
                $prev = $j > 0 ? $line[$j - 1] : '';
                if ($prev !== ':') { break; }   // rest of line is a // comment
                $res .= '//'; $j += 2; continue; // keep "://" as code
            }
            $res .= $line[$j];
            $j++;
        }
        $out[] = $res;
    }

    return $out;
}

function smackback_scan_skin_js(bool $allow_custom = false): array {
    $skins_dir = SNAPSMACK_ROOT . DIRECTORY_SEPARATOR . 'skins';
    if (!is_dir($skins_dir)) {
        return [];
    }

    $findings = [];

    // Resolve the canonical skins root once. Used below to guard against symlink escape —
    // a symlink inside a skin dir could otherwise point to an arbitrary file on the server.
    $skins_real = realpath($skins_dir);

    foreach (scandir($skins_dir) as $skin_slug) {
        if ($skin_slug === '.' || $skin_slug === '..') continue;
        $skin_path = $skins_dir . DIRECTORY_SEPARATOR . $skin_slug;
        if (!is_dir($skin_path)) continue;
        if (in_array($skin_slug, SMACKBACK_BASE_SKINS, true)) continue;

        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($skin_path, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iter as $file) {
            if (!$file->isFile()) continue;
            $ext = strtolower($file->getExtension());
            if (!in_array($ext, ['php', 'html', 'htm', 'js'], true)) continue;

            $abs = $file->getPathname();
            $abs_fwd = str_replace('\\', '/', $abs);

            // Skip design-reference / gitignored dirs inside skins
            if (strpos($abs_fwd, 'reference work from Claude Design') !== false) continue;
            if (strpos($abs_fwd, '/.git/') !== false) continue;

            // Symlink escape guard: resolve the real path and confirm it's still inside skins/.
            // RecursiveDirectoryIterator without FOLLOW_SYMLINKS will traverse symlinks to files
            // (though not to directories). A malicious or accidental symlink could point outside
            // the skins tree. If realpath() returns false (broken symlink) or resolves to a path
            // outside skins_real, skip silently.
            if ($skins_real !== false) {
                $real_abs = realpath($abs);
                if ($real_abs === false || strpos($real_abs, $skins_real) !== 0) continue;
            }

            $lines = @file($abs, FILE_IGNORE_NEW_LINES);
            if ($lines === false) continue;

            // Blank out comment spans before pattern-matching so that <script>,
            // eval(), etc. *mentioned inside comments* don't produce false-positive
            // findings (e.g. the "No direct <script> tags here" note in skin-footer
            // files). Line count/numbers are preserved. URL "://" is protected so a
            // real <script src="https://untrusted"> is never hidden — see helper.
            $scan_lines = smackback_strip_comments($lines, $ext);

            $skin_path_fwd = str_replace('\\', '/', $skin_path);
            $rel_file = 'skins/' . $skin_slug . '/' . ltrim(
                str_replace($skin_path_fwd, '', $abs_fwd),
                '/'
            );

            foreach ($scan_lines as $i => $line) {
                $lnum = $i + 1;

                // ── External <script src="..."> from untrusted host ─────────
                if (preg_match('/<script\b[^>]*\bsrc=["\']https?:\/\/([^\/\'">\s]+)/i', $line, $m)) {
                    $host = strtolower($m[1]);
                    $trusted = false;
                    foreach (SMACKBACK_JS_TRUSTED_HOSTS as $th) {
                        if ($host === $th || str_ends_with($host, '.' . $th)) {
                            $trusted = true;
                            break;
                        }
                    }
                    if (!$trusted) {
                        $findings[] = [
                            'skin'     => $skin_slug,
                            'file'     => $rel_file,
                            'line'     => $lnum,
                            'type'     => 'external_script',
                            'detail'   => "External script from untrusted host: {$host}",
                            'severity' => $allow_custom ? 'warning' : 'violation',
                        ];
                    }
                }

                // ── eval() call — never demoted, always a violation ─────────
                if (preg_match('/\beval\s*\(/i', $line)) {
                    $findings[] = [
                        'skin'     => $skin_slug,
                        'file'     => $rel_file,
                        'line'     => $lnum,
                        'type'     => 'eval',
                        'detail'   => 'eval() call — code execution risk',
                        'severity' => 'violation',
                    ];
                }

                // ── atob() — common obfuscation tool ───────────────────────
                if (preg_match('/\batob\s*\(/i', $line)) {
                    $findings[] = [
                        'skin'     => $skin_slug,
                        'file'     => $rel_file,
                        'line'     => $lnum,
                        'type'     => 'obfuscation',
                        'detail'   => 'atob() — base64 decode, potential code obfuscation',
                        'severity' => 'warning',
                    ];
                }

                // ── document.write() ───────────────────────────────────────
                if (preg_match('/document\.write\s*\(/i', $line)) {
                    $findings[] = [
                        'skin'     => $skin_slug,
                        'file'     => $rel_file,
                        'line'     => $lnum,
                        'type'     => 'document_write',
                        'detail'   => 'document.write() — obsolete, sometimes used for injection',
                        'severity' => 'warning',
                    ];
                }

                // ── Inline <script> block (no src attribute) ───────────────
                // Matches <script> or <script type="text/javascript"> etc. but NOT <script src=...>
                if (preg_match('/<script\b(?![^>]*\bsrc=)[^>]*>/i', $line)) {
                    $findings[] = [
                        'skin'     => $skin_slug,
                        'file'     => $rel_file,
                        'line'     => $lnum,
                        'type'     => 'inline_script',
                        'detail'   => 'Inline <script> block',
                        'severity' => $allow_custom ? 'info' : 'warning',
                    ];
                }
            }
        }
    }

    return $findings;
}

/**
 * Run the skin JS scan and persist results to snap_settings.
 * Reads the skin_allow_custom_js setting to set severity context.
 *
 * @return array{violations: int, warnings: int, infos: int, findings: array, scanned_at: string}
 */
function smackback_run_skin_js_scan(): array {
    global $pdo;
    // The former custom-JS toggle merely downgraded labels and exempted base
    // skins/hosts. Runtime reporting now uses the same non-negotiable policy as
    // packaging and installation; owner custom JS is not a skin permission.
    require_once __DIR__ . '/skin-security-policy.php';
    $findings = [];
    foreach (glob(SNAPSMACK_ROOT . '/skins/*/manifest.json') ?: [] as $manifest) {
        $dir = dirname($manifest);
        foreach (snapsmack_skin_security_gate($dir) as $finding) {
            $findings[] = [
                'skin' => basename($dir),
                'file' => 'skins/' . basename($dir) . '/' . $finding['file'],
                'line' => $finding['line'],
                'type' => $finding['type'],
                'detail' => $finding['excerpt'],
                'severity' => 'violation',
            ];
        }
    }
    $now       = date('Y-m-d H:i:s');

    $violations = count(array_filter($findings, fn($f) => $f['severity'] === 'violation'));
    $warnings   = count(array_filter($findings, fn($f) => $f['severity'] === 'warning'));
    $infos      = count(array_filter($findings, fn($f) => $f['severity'] === 'info'));

    $upsert = $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
    );
    $upsert->execute(['skin_js_violations_json',  json_encode($findings, JSON_UNESCAPED_UNICODE)]);
    $upsert->execute(['skin_js_scan_at',          $now]);
    $upsert->execute(['skin_js_violation_count',  (string) $violations]);

    return [
        'violations' => $violations,
        'warnings'   => $warnings,
        'infos'      => $infos,
        'findings'   => $findings,
        'scanned_at' => $now,
    ];
}

/**
 * SMACKBACK — File Integrity Monitoring
 *
 * SHA-256 hash verification for all monitored PHP/CSS/JS files.
 * Baseline hashes are set at install/update time from the build-signed manifest.
 * Verification triggers: admin login, cron, manual, public page stat check (optional).
 *
 * @package SnapSmack
 * @since   0.7.170
 */

if (!defined('SNAPSMACK_ROOT')) {
    define('SNAPSMACK_ROOT', dirname(__DIR__));
}

// ─── FILE INCLUSION / EXCLUSION ─────────────────────────────────────────────

/**
 * Return list of all absolute file paths that should be monitored.
 * Applies inclusion rules (PHP/CSS/JS) and exclusion path rules.
 *
 * @return string[]
 */
function smackback_get_monitored_files(): array {
    $root  = SNAPSMACK_ROOT;
    $files = [];

    // Never descend into an excluded directory: every file under it would be
    // refused by smackback_should_monitor() anyway, and uploads/ alone can hold
    // tens of thousands of files (SS-1377). Files still go through
    // smackback_should_monitor(), so the result is unchanged.
    $excluded = smackback_excluded_dirs();
    $iter = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $current, $key, RecursiveDirectoryIterator $it) use ($root, $excluded): bool {
            if (!$it->hasChildren()) {
                return true;
            }
            $rel = ltrim(str_replace('\\', '/', substr($current->getPathname(), strlen($root))), '/') . '/';
            foreach ($excluded as $dir) {
                if (strpos($rel, $dir) === 0) {
                    return false;
                }
            }
            return true;
        }
    ));

    foreach ($iter as $file) {
        /** @var SplFileInfo $file */
        if (!$file->isFile()) {
            continue;
        }
        $abs = $file->getPathname();
        if (smackback_should_monitor($abs)) {
            $files[] = $abs;
        }
    }

    return $files;
}

/**
 * Directory prefixes (relative, forward slashes) SMACKBACK never monitors.
 * smackback_should_monitor() refuses any file under them, and
 * smackback_get_monitored_files() does not descend into them at all (SS-1377:
 * the walk used to read the whole uploads tree and then throw it away).
 *
 * @return string[]
 */
function smackback_excluded_dirs(): array {
    $root = SNAPSMACK_ROOT;
    $excluded_dirs = [
        'uploads/',
        'reference/',
        'node_modules/',
        'vendor/',
        'tools/',
        'backups/',
        'migrations/',
        // Diagnostic logs (logs/*.log) — runtime output, web-denied, never
        // shipped. The extension filter above already ignores .log, but
        // excluding the dir keeps any future logs/*.php out of the monitor too,
        // so the troubleshooting log can never become the next 'unexpected'
        // false-breach. (see core/diaglog.php)
        'logs/',
        // NOTE: forum-server/ is deliberately NOT excluded. It is the standalone
        // forum API (central/Smack Central infrastructure), never shipped to a
        // spoke (packager excludes projects/). Its presence on a spoke is leaked
        // central code — the same class as smack-central/ — and SHOULD trip the
        // alarm, not be hidden. Role-aware handling tracked in #21. (The forum
        // CLIENT — smack-forum.php — is core, ships normally, baselined as usual.)
        // Skins are forkable deliverables distributed SEPARATELY via the Skin
        // Packager — even the base skins are fetched from snapsmack.ca at install,
        // never shipped in the core zip. Monitoring them in the CORE integrity
        // manifest meant every skin (re)deploy drifted the baseline → false
        // TAMPERED breach → LOCKOUT after essentially every update. The build
        // packager + init_manifest already exclude skins/; this aligns the RUNTIME
        // monitor so all paths agree. Skin JS is still covered by
        // smackback_scan_skins_for_js(); skin PHP/CSS integrity is intentionally
        // out of SMACKBACK's core scope (see project_smackback_false_breach_lockout).
        'skins/',
        // SMACKBACK's own recovery dumps — never part of a release and never
        // monitored. _crash-recovery-<date>/ is the pre-change snapshot;
        // _to_delete/ is quarantine. Prefix match catches the dated folder.
        // NOTE (SECAUDIT 055): wip/ is deliberately NO LONGER excluded here.
        // Excluding it made it a permanent webshell blind spot — a dropped
        // .php in wip/ was invisible to every scan. It is now monitored and
        // routed to the non-locking DEV DIRS bucket by smackback_verify_all()
        // (never blessed at baseline, never a lockout — the 0.7.418 lesson).
        '_crash-recovery-',
        '_to_delete/',
    ];
    // On the Smack Central host itself (identified by its private signing
    // config, sc-config.php) the dev/central directories are legitimate
    // residents — exclude them there. On any real install — hub or spoke —
    // they are leaked dev/central code (SECAUDIT 055, secaudit 028 Finding B)
    // and stay monitored so verify can report them in the DEV DIRS bucket.
    if (is_file($root . '/smack-central/sc-config.php')) {
        $excluded_dirs[] = 'smack-central/';
        $excluded_dirs[] = 'tests/';
        $excluded_dirs[] = 'core/tests/';
        $excluded_dirs[] = 'wip/';
    }
    return $excluded_dirs;
}

/**
 * Determine if a given absolute path should be monitored.
 *
 * @param  string $abs_path  Absolute filesystem path.
 * @return bool
 */
function smackback_should_monitor(string $abs_path): bool {
    $root = SNAPSMACK_ROOT;

    // Must be under webroot
    if (strpos($abs_path, $root) !== 0) {
        return false;
    }

    // Get relative path (forward slashes, no leading slash)
    $rel = ltrim(str_replace('\\', '/', substr($abs_path, strlen($root))), '/');

    // Extension check: only PHP, CSS, JS
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    if (!in_array($ext, ['php', 'css', 'js'], true)) {
        return false;
    }

    // ─── Excluded directories (one list, shared with the walker: SS-1377) ───
    $excluded_dirs = smackback_excluded_dirs();
    foreach ($excluded_dirs as $dir) {
        if (strpos($rel, $dir) === 0) {
            return false;
        }
    }

    // ─── Excluded filename patterns ─────────────────────────────────────────
    $basename = basename($rel);

    // Installer / setup files: present on disk at install time, then self-deleted
    // immediately after (install.php @unlink(__FILE__); setup.php likewise). If they
    // get baselined, the very next scan sees them gone → false MISSING breach →
    // lockout on every fresh install. Never monitor them.
    // .snapsmack-installer-state.php belongs to this same family and was MISSED
    // when it was added (it is the reverse-proxy session workaround, written at
    // step 2 and unlinked four lines BEFORE install.php deletes itself, but AFTER
    // smackback_init_from_disk() has already hashed it). Measured 1 November 2026
    // on a fresh 974D install: first admin login showed
    // "core/.snapsmack-installer-state.php  MISSING  RESTORE" and restricted admin
    // access. Never monitor it. SS-1149.
    if (in_array($basename, ['install.php', 'setup.php', '.snapsmack-installer-state.php'], true)) {
        return false;
    }

    // Operator one-off repair scripts (repair-*.php at the site root). These ship
    // with a release, get replaced by hand when they are improved, and are deleted
    // once they have done their job — so baselining them turns an ordinary
    // maintenance action into a TAMPERED breach and a deletion into a MISSING one.
    // (foreverphotograph.ing, 2026-09-11: repair-image-dates.php tripped a lockout
    // straight after the operator updated it.) Never monitor them.
    if (preg_match('/^repair-[a-z0-9-]+\.php$/', $basename) && $basename === $rel) {
        return false;
    }

    // Minified files
    if (str_ends_with($basename, '.min.js') || str_ends_with($basename, '.min.css')) {
        return false;
    }

    // Third-party Flickr Justified Gallery
    if (strpos($rel, 'fjGallery') !== false) {
        return false;
    }

    // Session files
    if (strpos($rel, 'sess_') === 0) {
        return false;
    }

    return true;
}

/**
 * Dev/central directories that must NEVER be trusted on an install, no matter
 * how they arrived (SECAUDIT 055). The release packager shipped tests/ and
 * wip/ fleet-wide, and because they were on disk at baseline time,
 * init_from_disk() folded them into the TRUSTED baseline — SMACKBACK ended up
 * vouching for the leak instead of reporting it. These prefixes are refused at
 * baseline time (both init paths), pruned from any existing baseline, and
 * reported as their own DEV DIRS bucket at verify time.
 *
 * DELIBERATELY NOT A BREACH: they sit on ~28 installs today, so treating
 * presence as a breach would lock every admin panel in the fleet at once
 * (the exact 0.7.418 lockout class). They surface loudly instead; once the
 * fleet sweep is done and verified, presence can be promoted to a breach.
 *
 * On the Smack Central host itself these directories are legitimate — the
 * list is empty there (matches the should_monitor() exclusion above).
 */
function smackback_dev_dir_prefixes(): array {
    if (is_file(SNAPSMACK_ROOT . '/smack-central/sc-config.php')) {
        return [];
    }
    return ['tests/', 'core/tests/', 'wip/', 'smack-central/', '_review/'];
}

/** True when a webroot-relative path sits inside a never-trust dev directory. */
function smackback_is_dev_dir(string $rel): bool {
    foreach (smackback_dev_dir_prefixes() as $prefix) {
        if (strpos($rel, $prefix) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Remove any manifest rows under the never-trust prefixes — rows an older
 * build laundered in via init_from_disk. Pruning them means (a) SMACKBACK
 * stops guaranteeing the leaked files' integrity, and (b) deleting the
 * directories off the box can never read as a MISSING breach — which is what
 * makes the fleet-wide cleanup sweep safe to run.
 */
function smackback_prune_dev_dir_rows(): int {
    global $pdo;
    $pruned = 0;
    try {
        foreach (smackback_dev_dir_prefixes() as $prefix) {
            $del = $pdo->prepare("DELETE FROM snap_file_manifest WHERE file_path LIKE ?");
            $del->execute([str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%']);
            $pruned += $del->rowCount();
        }
    } catch (PDOException $e) { /* manifest table absent — nothing to prune */ }
    if ($pruned > 0) {
        error_log("SMACKBACK: pruned {$pruned} dev-dir manifest row(s) — never-trust paths (SECAUDIT 055)");
    }
    return $pruned;
}

/**
 * Files that must NEVER exist on a SnapSmack install -- not CMS files, pure leak
 * or secret shapes (SECAUDIT 028). A leaked root sc-config.php was baselined by
 * PRESENCE (init_from_disk hashes whatever .php sits in the webroot), so the
 * monitor ended up vouching for the leak, and deleting it read as a MISSING
 * breach and LOCKED the site out. These are refused at baseline time (both init
 * paths), pruned from any existing baseline, and reported in their own
 * non-locking FORBIDDEN bucket at verify time. Because they are never baselined,
 * the admin REMOVE action accepts them (it refuses only baselined files), so the
 * operator can delete a leaked secret file without a breach.
 *
 * DELIBERATELY NON-LOCKING, like the dev-dir bucket: a forbidden file on a live
 * install must surface loudly, never lock every admin panel at once.
 *
 * Empty on the Smack Central host itself (its own key/secret material lives there
 * legitimately), matching smackback_dev_dir_prefixes().
 */
function smackback_forbidden_rules(): array {
    if (is_file(SNAPSMACK_ROOT . '/smack-central/sc-config.php')) {
        return ['exact' => [], 'suffix' => [], 'prefix' => []];
    }
    return [
        // Exact webroot-relative path: the hub config behind SECAUDIT 028.
        // (smack-central/ as a whole is already a never-trust dev dir.)
        'exact'  => ['sc-config.php'],
        // Secret / key material SnapSmack never ships to an install.
        'suffix' => ['.env', '.pem', '.key', '.p12', '.pfx', '.bak'],
        // Credential/backup directories that never belong on an install.
        'prefix' => ['backups/'],
    ];
}

/** True when a webroot-relative path is a never-upload secret/leak shape. */
function smackback_is_forbidden(string $rel): bool {
    $rel = ltrim($rel, '/');
    if ($rel === '') {
        return false;
    }
    $rules = smackback_forbidden_rules();
    if (in_array($rel, $rules['exact'], true)) {
        return true;
    }
    foreach ($rules['prefix'] as $prefix) {
        if (strpos($rel, $prefix) === 0) {
            return true;
        }
    }
    $base = strtolower(basename($rel));
    foreach ($rules['suffix'] as $suffix) {
        if (substr($base, -strlen($suffix)) === $suffix) {
            return true;
        }
    }
    return false;
}

/**
 * Drop any manifest rows for forbidden files an older build laundered in via
 * baseline-by-presence. Pruning them stops SMACKBACK vouching for the leak and
 * makes deleting the file safe -- its removal can never read as a MISSING breach.
 */
function smackback_prune_forbidden_rows(): int {
    global $pdo;
    $pruned = 0;
    try {
        $rows = $pdo->query("SELECT id, file_path FROM snap_file_manifest")->fetchAll(PDO::FETCH_ASSOC);
        $del  = $pdo->prepare("DELETE FROM snap_file_manifest WHERE id = ?");
        foreach ($rows as $row) {
            if (smackback_is_forbidden((string)$row['file_path'])) {
                $del->execute([(int)$row['id']]);
                $pruned++;
            }
        }
    } catch (PDOException $e) { /* manifest table absent -- nothing to prune */ }
    if ($pruned > 0) {
        error_log("SMACKBACK: pruned {$pruned} forbidden-file manifest row(s) -- never-upload secret shapes (SECAUDIT 028)");
    }
    return $pruned;
}


/**
 * Convert an absolute path to a relative path from webroot.
 * Always uses forward slashes.
 *
 * @param  string $abs
 * @return string
 */
function smackback_rel(string $abs): string {
    $root = SNAPSMACK_ROOT;
    return ltrim(str_replace('\\', '/', substr($abs, strlen($root))), '/');
}

/**
 * Convert a relative path to an absolute path.
 *
 * @param  string $rel
 * @return string
 */
function smackback_abs(string $rel): string {
    return SNAPSMACK_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
}

/**
 * Scheduled full-verify interval in hours. Admin-selectable 1–24; there is no
 * "off" (strict posture — integrity checks are mandatory, only their cadence is
 * configurable). Unset/invalid falls back to 6h.
 */
function smackback_verify_interval_hours(): int {
    global $pdo;
    try {
        $v = $pdo->query(
            "SELECT setting_val FROM snap_settings WHERE setting_key = 'smackback_verify_interval_hours'"
        )->fetchColumn();
    } catch (PDOException $e) {
        $v = null;
    }
    $h = (int) $v;
    if ($h < 1)  return 6;   // unset / invalid → default
    if ($h > 24) return 24;
    return $h;
}

/**
 * True when a full verify is overdue — last full verify older than the interval,
 * or never run. Drives the mandatory verify cadence from admin page loads and
 * from cron, so the schedule holds even on hosts without a working system cron.
 */
function smackback_verify_due(): bool {
    global $pdo;
    try {
        $last = $pdo->query(
            "SELECT setting_val FROM snap_settings WHERE setting_key = 'smackback_last_full_verify'"
        )->fetchColumn();
    } catch (PDOException $e) {
        return true;
    }
    if (empty($last)) return true;
    $ts = strtotime($last);
    if ($ts === false) return true;
    return (time() - $ts) >= (smackback_verify_interval_hours() * 3600);
}

// ─── EOF SENTINEL ───────────────────────────────────────────────────────────

/**
 * Read the last non-empty line of a file (up to 512 chars).
 * Returns 'NULL_BYTES' if null bytes are found in the last 1024 bytes.
 * Returns '' if the file is empty or unreadable.
 *
 * This value is stored as the eof_signature in snap_file_manifest at baseline
 * time and compared against the live file during verification.
 *
 * @param  string $abs_path  Absolute file path.
 * @return string
 */
function smackback_get_eof_signature(string $abs_path): string {
    $size = @filesize($abs_path);
    if ($size === false || $size === 0) {
        return '';
    }

    $read_size = min($size, 1024);
    $fp        = @fopen($abs_path, 'rb');
    if (!$fp) {
        return '';
    }
    fseek($fp, -$read_size, SEEK_END);
    $tail = fread($fp, $read_size);
    fclose($fp);

    if ($tail === false) {
        return '';
    }

    // Null bytes in tail = corruption sentinel; store as special value
    if (strpos($tail, "\x00") !== false) {
        return 'NULL_BYTES';
    }

    // Return the last non-empty line (trimmed, capped at 512 chars)
    $lines = explode("\n", $tail);
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $line = rtrim($lines[$i]);
        if ($line !== '') {
            return substr($line, 0, 512);
        }
    }

    return '';
}

/**
 * Compare a file's current EOF state against its stored baseline signature.
 *
 * Returns:
 *   'ok'        — EOF matches baseline (or no baseline; conservative pass)
 *   'null_bytes'— Null bytes found in last 64 bytes → corruption
 *   'mismatch'  — Last line differs from baseline → truncation or replacement
 *   'unknown'   — Could not read file or no baseline stored
 *
 * @param  string      $abs_path     Absolute file path.
 * @param  string|null $expected_sig Stored eof_signature from snap_file_manifest.
 * @return string
 */
function smackback_check_eof(string $abs_path, ?string $expected_sig): string {
    if (empty($expected_sig)) {
        return 'unknown';  // No baseline — cannot compare
    }

    $size = @filesize($abs_path);
    if ($size === false || $size === 0) {
        return 'mismatch';  // File empty or gone
    }

    // Null-byte check on last 64 bytes (fast, no full tail read needed)
    $probe_size = min($size, 64);
    $fp         = @fopen($abs_path, 'rb');
    if (!$fp) {
        return 'unknown';
    }
    fseek($fp, -$probe_size, SEEK_END);
    $last_bytes = fread($fp, $probe_size);
    fclose($fp);

    if ($last_bytes !== false && strpos($last_bytes, "\x00") !== false) {
        return 'null_bytes';
    }

    // Compare last non-empty line to stored signature
    $current_sig = smackback_get_eof_signature($abs_path);

    if ($current_sig === $expected_sig) {
        return 'ok';
    }

    // Baseline itself was 'NULL_BYTES' but current file has no null bytes —
    // something changed significantly; treat as mismatch
    return 'mismatch';
}

/**
 * Classify a hash-mismatch file using the EOF signal matrix.
 *
 * Hash already known to differ. Determine why:
 *   'tampered'  — content changed, EOF intact (active modification)
 *   'truncated' — last line differs from baseline (write failure, partial transfer)
 *   'corrupted' — null bytes present (filesystem fault, atomic write failure)
 *
 * @param  string      $abs_path     Absolute path of the mismatched file.
 * @param  string|null $expected_sig Stored eof_signature.
 * @return string  'tampered'|'truncated'|'corrupted'
 */
function smackback_classify_mismatch(string $abs_path, ?string $expected_sig): string {
    $eof = smackback_check_eof($abs_path, $expected_sig);

    if ($eof === 'null_bytes') {
        return 'corrupted';
    }
    if ($eof === 'mismatch') {
        return 'truncated';
    }
    // 'ok' or 'unknown': EOF looks intact → treat as active tampering
    return 'tampered';
}

/**
 * Does an on-disk file LOOK truncated right now?
 *
 * Used to protect baseline capture: we must never record a baseline (hash or
 * eof_signature) from a file caught mid-transfer / partially written, or that
 * poisoned baseline makes every later legitimate change classify as 'truncated'
 * (the exact false-breach this guards against).
 *
 * Conservative by design — only returns true when we are CONFIDENT the file is
 * incomplete, so we never refuse to baseline a legitimately-marker-less file:
 *   - size 0 / unreadable                              → truncated
 *   - null bytes in the tail                           → truncated (corruption)
 *   - file DECLARES the EOF convention (SNAPSMACK_EOF_HEADER in its head) but
 *     its last non-empty line is NOT a SNAPSMACK EOF marker → truncated
 * Files that don't use the EOF convention return false (cannot judge).
 */
function smackback_disk_looks_truncated(string $abs_path): bool {
    $size = @filesize($abs_path);
    if ($size === false || $size === 0) {
        return true;
    }
    $fp = @fopen($abs_path, 'rb');
    if (!$fp) {
        return false; // can't read — don't block; other guards still apply
    }
    $head = fread($fp, 2048);
    $read = min($size, 1024);
    fseek($fp, -$read, SEEK_END);
    $tail = fread($fp, $read);
    fclose($fp);

    if ($head === false || $tail === false) {
        return false;
    }
    if (strpos($tail, "\x00") !== false) {
        return true; // null bytes in tail = corruption/partial write
    }
    // Only files that opt into the EOF-marker convention can be judged truncated.
    if (strpos($head, 'SNAPSMACK_EOF_HEADER') === false) {
        return false;
    }
    $lines = explode("\n", $tail);
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $line = rtrim($lines[$i]);
        if ($line !== '') {
            // Last non-empty line must carry the sentinel; if not, it's cut short.
            return strpos($line, 'SNAPSMACK EOF') === false;
        }
    }
    return true; // no non-empty line found = empty/truncated
}

// ─── BASELINE INITIALISATION ────────────────────────────────────────────────

/**
 * Files generated per-install (never shipped in the release zip) that are still
 * security-critical and must be monitored. Captured (TOFU) at install and via
 * the deliberate per-file re-bless — NEVER auto-hashed on update: a hub-pushed
 * update cannot vouch for a file it didn't ship, so auto-capturing one would let
 * a tampered db.php be silently blessed. Tagged baseline_origin='install' so the
 * update merge-preserve never drops them and the breach review can label them
 * "install config — expected, not shipped".
 *
 * @return string[]  Relative paths.
 */
function smackback_install_static_files(): array {
    return ['core/db.php', 'core/release-pubkey.php'];
}

/**
 * Belt-and-suspenders: ensure the baseline_origin column exists before any
 * baseline write. The canonical schema sync adds it on update, but an existing
 * spoke may baseline before that runs. Harmless no-op once present.
 */
function smackback_ensure_origin_column(PDO $pdo): void {
    try {
        $pdo->exec("ALTER TABLE snap_file_manifest ADD COLUMN IF NOT EXISTS baseline_origin ENUM('release','install','disk','rebless') NOT NULL DEFAULT 'release'");
    } catch (PDOException $e) {
        // Table not created yet (schema sync makes it WITH the column), or an
        // engine lacking IF NOT EXISTS — safe to ignore.
    }
}

/**
 * Read smackback-manifest.json from a verified release or skin ZIP.
 * UPSERTs all entries into snap_file_manifest.
 * Called by core/updater.php after successful update.
 * Called by skin-registry.php after skin install/update.
 *
 * @param  string      $zip_path  Absolute path to verified ZIP file.
 * @param  string|null $skin_id   Null for core release; skin slug for skin packages.
 * @return bool
 */
function smackback_init_manifest(string $zip_path, ?string $skin_id = null): bool {
    global $pdo;

    if (!file_exists($zip_path)) {
        error_log("SMACKBACK: ZIP not found at {$zip_path}");
        return false;
    }

    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) {
        error_log("SMACKBACK: Cannot open ZIP at {$zip_path}");
        return false;
    }

    $manifest_json = $zip->getFromName('smackback-manifest.json');
    $zip->close();

    if ($manifest_json === false) {
        // No manifest in this package (pre-0.7.170 package during upgrade path)
        error_log("SMACKBACK: No smackback-manifest.json in {$zip_path}");
        return false;
    }

    $manifest = json_decode($manifest_json, true);
    if (!is_array($manifest) || empty($manifest['files'])) {
        error_log('SMACKBACK: Invalid or empty manifest JSON');
        return false;
    }

    $now   = date('Y-m-d H:i:s');
    $count = 0;

    // snap_file_manifest may not exist yet on a spoke whose schema is behind
    // canonical (the table is created by the schema sync). A hub-pushed update
    // calls this BEFORE the sync has necessarily created it, so an unguarded
    // prepare here threw an uncaught PDOException and 500'd the whole update
    // endpoint — the same missing-table footgun that was fixed in
    // smackback_verify_all(). Treat a missing manifest table as "nothing to
    // baseline here" and let the update proceed; the schema sync creates the
    // table and SMACKBACK initialises on the next arm/verify.
    $owns_transaction = false;
    try {
        smackback_ensure_origin_column($pdo);
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $owns_transaction = true;
        }
        if ($skin_id !== null) {
            if (!preg_match('/^[a-z0-9_-]+$/', $skin_id)) {
                throw new RuntimeException('Invalid skin identifier in integrity manifest.');
            }
            $pdo->prepare("DELETE FROM snap_file_manifest WHERE skin_id = ?")->execute([$skin_id]);
        }
        $stmt = $pdo->prepare(
            "INSERT INTO snap_file_manifest
                 (file_path, expected_hash, file_size, eof_signature, skin_id, baseline_set, last_status, baseline_origin)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', 'release')
             ON DUPLICATE KEY UPDATE
                 expected_hash  = VALUES(expected_hash),
                 file_size      = VALUES(file_size),
                 eof_signature  = VALUES(eof_signature),
                 skin_id        = VALUES(skin_id),
                 baseline_set   = VALUES(baseline_set),
                 last_status    = 'pending',
                 last_verified  = NULL,
                 expected_mtime = NULL
                 /* baseline_origin deliberately NOT updated on duplicate: preserve
                    install/rebless provenance across release refreshes (#6) */"
        );

        foreach ($manifest['files'] as $path => $info) {
            if (empty($info['hash']) || !isset($info['size'])) {
                continue;
            }
            $path = str_replace('\\', '/', (string)$path);
            // Skin ZIPs store files beneath their top-level slug; database paths
            // are always relative to the SnapSmack root.
            if ($skin_id !== null && str_starts_with($path, $skin_id . '/')) {
                $path = 'skins/' . $path;
            }
            // Defence in depth: a CORE package manifest must never carry skin rows.
            // Skins are monitored via their own skin_id rows (Skin Packager); a stray
            // skins/ path here is exactly what false-breached the fleet on a core update.
            if ($skin_id === null) {
                if (str_starts_with($path, 'skins/')) continue;
            } elseif (!str_starts_with($path, 'skins/' . $skin_id . '/')) {
                throw new RuntimeException('Skin integrity manifest contains a path outside its package.');
            }
            // Never-trust dev dirs (SECAUDIT 055): even if a package carries
            // them, they are refused a baseline row — presence gets reported by
            // verify, never guaranteed by the manifest.
            if (smackback_is_dev_dir($path)) {
                continue;
            }
            // SECAUDIT 028: never baseline a forbidden (leak/secret) file either.
            if (smackback_is_forbidden($path)) {
                continue;
            }
            // Use eof_signature from manifest JSON if present (build pipeline sets this).
            // Fall back to computing from installed file on disk.
            $eof_sig = $info['eof_signature'] ?? null;
            if ($eof_sig === null) {
                $abs_tmp = smackback_abs($path);
                // Disk fallback only — and ONLY from a file that doesn't look
                // truncated. Capturing the last line of a half-written file here
                // is what poisons the baseline into permanent false 'truncated'
                // breaches. If it looks cut short, store null → check_eof returns
                // 'unknown' → conservative pass, never a poisoned mismatch.
                if (file_exists($abs_tmp) && !smackback_disk_looks_truncated($abs_tmp)) {
                    $eof_sig = smackback_get_eof_signature($abs_tmp);
                } else {
                    $eof_sig = null;
                }
            }
            $stmt->execute([
                $path,
                $info['hash'],
                (int) $info['size'],
                $eof_sig ?: null,
                $skin_id,
                $now,
            ]);
            $count++;
        }

        // ── Purge stale skin rows ────────────────────────────────────────────
        // Skins are NOT part of the core integrity manifest — they ship separately
        // via the Skin Packager and legitimately change between core updates. This
        // function upserts the core files (and skips skins/ above) but it never
        // DELETED skin rows that an OLDER version had baselined — so those rows
        // survived every single update and false-breached on the next scan.
        // Purge only legacy CORE-owned rows. Signed skin installs own rows with
        // skin_id set; deleting those destroys their provenance and makes Skin
        // Admin reject subsequent settings saves even though no skin changed.
        if ($skin_id === null) {
            $pdo->exec("DELETE FROM snap_file_manifest WHERE file_path LIKE 'skins/%' AND skin_id IS NULL");
        }

        // Same for never-trust dev dirs: rows a pre-055 baseline laundered in
        // must not survive the update (SECAUDIT 055).
        smackback_prune_dev_dir_rows();
        if ($owns_transaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($owns_transaction && $pdo->inTransaction()) $pdo->rollBack();
        error_log('SMACKBACK: init_manifest skipped — ' . $e->getMessage());
        return false;
    }

    error_log("SMACKBACK: Manifest loaded — {$count} files from " . basename($zip_path));
    return $count > 0;
}

/**
 * Hash all currently monitored files on disk and upsert into snap_file_manifest.
 * Used on fresh install where no ZIP is retained post-extraction.
 * Files on disk at this point came from an Ed25519-verified package.
 *
 * @return bool
 */
function smackback_init_from_disk(bool $cleanup_installers = true): bool {
    global $pdo;

    // This library is freshly loaded by update finalization even when an old
    // extractor ran in memory. Never baseline installer artifacts or hide a
    // cleanup failure by blessing them as trusted files.
    require_once __DIR__ . '/installer-cleanup.php';
    if ($cleanup_installers && snapsmack_cleanup_installers(dirname(__DIR__), $pdo)) return false;

    // Finalization loads this library from the new release even when a hub
    // request still has the previous updater in memory.
    if ($cleanup_installers) {
        require_once __DIR__ . '/shipped-review-cleanup.php';
        $review_cleanup = snapsmack_cleanup_shipped_review_files(dirname(__DIR__));
        if ($review_cleanup['removed'] || $review_cleanup['failed']) {
            error_log(sprintf('SnapSmack review capture cleanup: %d removed, %d could not be removed.',
                count($review_cleanup['removed']), count($review_cleanup['failed'])));
        }
        if ($review_cleanup['failed']) return false;
    }

    $files = smackback_get_monitored_files();
    if (empty($files)) {
        return false;
    }

    $now   = date('Y-m-d H:i:s');
    $count = 0;
    $seen  = [];

    // snap_file_manifest may not exist on a schema-behind spoke (same missing-table
    // footgun guarded in init_manifest / verify_all). Without this, a "Re-initialise
    // baseline from disk" — exactly the in-admin recovery step run on poisoned spokes
    // — would 500 instead of recovering. Treat a missing table as "cannot baseline
    // yet" and bail cleanly; the schema sync creates it.
    try {
        smackback_ensure_origin_column($pdo);
        $install_static = smackback_install_static_files();
        $stmt = $pdo->prepare(
            "INSERT INTO snap_file_manifest
                 (file_path, expected_hash, file_size, eof_signature, skin_id, baseline_set, last_status, baseline_origin)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)
             ON DUPLICATE KEY UPDATE
                 expected_hash  = VALUES(expected_hash),
                 file_size      = VALUES(file_size),
                 eof_signature  = VALUES(eof_signature),
                 skin_id        = VALUES(skin_id),
                 baseline_set   = VALUES(baseline_set),
                 last_status    = 'pending',
                 last_verified  = NULL,
                 expected_mtime = NULL,
                 baseline_origin = VALUES(baseline_origin)"
        );

        foreach ($files as $abs) {
            $rel     = smackback_rel($abs);
            // SECAUDIT 028: never baseline a forbidden (leak/secret) file.
            if (smackback_is_forbidden($rel)) {
                continue;
            }
            // Never-trust dev dirs (SECAUDIT 055): this is the exact laundering
            // hole — whatever sat on disk at init time got blessed. These paths
            // are never blessed; the orphan prune below then drops any rows a
            // pre-055 baseline had already absorbed for them.
            if (smackback_is_dev_dir($rel)) {
                continue;
            }
            $hash    = hash_file('sha256', $abs);
            $size    = filesize($abs);
            $eof_sig = smackback_get_eof_signature($abs);
            if ($hash === false || $size === false) {
                continue;
            }
            // Preserve skin attribution so a re-baseline of a 'skins/<slug>/...' file
            // keeps its skin_id instead of orphaning it under NULL.
            $skin_id = null;
            if (preg_match('#^skins/([^/]+)/#', $rel, $m)) {
                $skin_id = $m[1];
            }
            // Install-generated files (db.php, release-pubkey.php) → 'install' so
            // the update merge-preserve never drops them; everything else absorbed
            // from disk is 'disk' provenance.
            $origin = in_array($rel, $install_static, true) ? 'install' : 'disk';
            $stmt->execute([$rel, $hash, $size, $eof_sig ?: null, $skin_id, $now, $origin]);
            $seen[$rel] = true;
            $count++;
        }

        // Prune orphaned rows — anything still in the manifest that is no longer a
        // monitored file on disk. A re-baseline declares the current disk authoritative;
        // without this prune a stale/poisoned row (e.g. a skin file an OLD core package
        // shipped but the live, separately-deployed skin no longer has) survives every
        // re-baseline and keeps re-tripping the breach, so the in-admin recovery never
        // sticks. That was the 0.7.262 lockout trap — VAX was the only way out.
        if ($seen) {
            $pruned = 0;
            $del    = $pdo->prepare("DELETE FROM snap_file_manifest WHERE id = ?");
            // ONLY core rows (skin_id IS NULL). A signed skin's provenance rows
            // (skin_id = slug) are written by the SIGNED skin install/recovery
            // path, never by this core disk baseline, and skins/ is excluded from
            // $seen (see should_monitor) -- so without this filter EVERY skin
            // provenance row looked orphaned and was deleted on every core
            // update, which then froze every skin setting behind the "no
            // signed-package integrity record" gate. That was the recurring beta
            // blocker (SS-1038), fixed on 9 Nov in bafdf59f, which was never
            // merged; RESTORED here for SS-1264 (Codex's signed 1014D -> 1015D
            // reproduction, room 12833). Core rows are still pruned as before,
            // and a stale skins/ row with no skin_id is still pruned with them.
            foreach ($pdo->query("SELECT id, file_path FROM snap_file_manifest WHERE skin_id IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $erow) {
                if (!isset($seen[$erow['file_path']])) {
                    $del->execute([(int) $erow['id']]);
                    $pruned++;
                }
            }
            if ($pruned > 0) {
                error_log("SMACKBACK: Disk baseline pruned {$pruned} orphaned manifest row(s)");
            }
        }
    } catch (PDOException $e) {
        error_log('SMACKBACK: init_from_disk skipped — ' . $e->getMessage());
        return false;
    }

    error_log("SMACKBACK: Disk baseline set — {$count} files");
    if ($count > 0) {
        // A fresh disk baseline is authoritative — the site is clean by definition.
        // Lets a re-baseline (or first arm) flip smackback_status pending→clean so the
        // hub dashboard reflects reality without waiting for a breach→resolve cycle.
        smackback_mark_clean();
    }
    return $count > 0;
}

/**
 * Add or refresh hash manifest entries for a specific skin's files.
 * Called by skin-registry.php after skin install or update.
 *
 * @param  string $zip_path  Absolute path to verified skin ZIP.
 * @param  string $skin_id   Skin slug.
 * @return bool
 */
function smackback_init_skin_manifest(string $zip_path, string $skin_id): bool {
    return smackback_init_manifest($zip_path, $skin_id);
}

/**
 * Remove all manifest entries for a skin.
 * Called by skin-registry.php on skin uninstall.
 *
 * @param  string $skin_id  Skin slug.
 * @return void
 */
function smackback_remove_skin_manifest(string $skin_id): void {
    global $pdo;
    $pdo->prepare("DELETE FROM snap_file_manifest WHERE skin_id = ?")
        ->execute([$skin_id]);
}

// ─── VERIFICATION ────────────────────────────────────────────────────────────

/**
 * Full verification pass: hash every file in snap_file_manifest.
 * Compares against expected_hash. Updates last_verified, last_status.
 * Stores mtime in expected_mtime on first successful verification.
 *
 * @return array{
 *   status:    'clean'|'breach',
 *   tampered:  string[],
 *   truncated: string[],
 *   corrupted: string[],
 *   missing:   string[],
 *   ok:        int,
 *   checked:   int,
 *   duration:  float
 * }
 */
function smackback_verify_all(string $source = 'unknown'): array {
    global $pdo;

    $t_start = microtime(true);

    // SMACKBACK may never have been armed on this install (no manifest table yet).
    // Treat that as "nothing to verify / clean" rather than fataling the admin
    // dashboard, which calls this on load (smack-admin.php).
    try {
        $rows = $pdo->query(
            "SELECT file_path, expected_hash, expected_mtime, eof_signature FROM snap_file_manifest"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [
            'status'     => 'clean',
            'tampered'   => [],
            'truncated'  => [],
            'corrupted'  => [],
            'missing'    => [],
            'unexpected' => [],
            'dev_dirs'   => [],
            'forbidden'  => [],
            'ok'         => 0,
            'checked'    => 0,
            'duration'   => 0.0,
        ];
    }

    $tampered  = [];
    $truncated = [];
    $corrupted = [];
    $missing   = [];
    $dev_dirs  = [];
    $forbidden = [];
    $ok_count  = 0;
    $now       = date('Y-m-d H:i:s');

    // Never-trust dev dirs (SECAUDIT 055): a pre-055 baseline may still carry
    // laundered rows for them — prune here so this very scan stops vouching for
    // leaked files, and so the cleanup sweep can never produce MISSING rows.
    smackback_prune_dev_dir_rows();
    smackback_prune_forbidden_rows();
    $rows = array_values(array_filter($rows, function (array $row): bool {
        return !smackback_is_dev_dir((string)$row['file_path'])
            && !smackback_is_forbidden((string)$row['file_path']);
    }));

    $stmt_update = $pdo->prepare(
        "UPDATE snap_file_manifest
         SET last_verified  = ?,
             last_status    = ?,
             expected_mtime = COALESCE(expected_mtime, ?)
         WHERE file_path = ?"
    );

    foreach ($rows as $row) {
        $rel = $row['file_path'];
        $abs = smackback_abs($rel);

        if (!file_exists($abs)) {
            $missing[] = $rel;
            $stmt_update->execute([$now, 'missing', null, $rel]);
            continue;
        }

        $hash  = hash_file('sha256', $abs);
        $mtime = filemtime($abs);

        if ($hash === $row['expected_hash']) {
            $ok_count++;
            $stmt_update->execute([
                $now,
                'ok',
                $row['expected_mtime'] ?? $mtime,
                $rel,
            ]);
        } else {
            // Hash mismatch — use EOF Sentinel to classify cause
            $kind = smackback_classify_mismatch($abs, $row['eof_signature'] ?? null);
            switch ($kind) {
                case 'truncated': $truncated[] = $rel; break;
                case 'corrupted': $corrupted[] = $rel; break;
                default:          $tampered[]  = $rel; break;
            }
            $stmt_update->execute([$now, $kind, $row['expected_mtime'], $rel]);
        }
    }

    // ─── Unknown / unexpected files (strict posture) ────────────────────────
    // The loop above only catches CHANGES and DELETIONS of baselined files. A
    // file present on disk but ABSENT from the manifest — a dropped webshell, a
    // replaced non-baselined file, any FTP/SFTP intrusion — is invisible without
    // this disk-vs-manifest diff. smackback_get_monitored_files() already honours
    // every smackback_should_monitor() exclusion, so paths legitimately out of
    // scope (uploads/, skins/, vendor/, …) never appear here. Skipped when the
    // manifest is empty (unarmed install) so we don't false-flag the whole tree.
    $unexpected = [];
    if (!empty($rows)) {
        $known = [];
        foreach ($rows as $row) { $known[$row['file_path']] = true; }
        foreach (smackback_get_monitored_files() as $abs) {
            $rel = smackback_rel($abs);
            if (!isset($known[$rel])) {
                // Files inside a never-trust dev dir get their own bucket:
                // loudly reported, never baselined, but NOT a lockout — they
                // sit on the whole fleet today (SECAUDIT 055).
                if (smackback_is_forbidden($rel)) {
                    $forbidden[] = $rel;
                } elseif (smackback_is_dev_dir($rel)) {
                    $dev_dirs[] = $rel;
                } elseif (smackback_adopt_enrollment_key($rel)) {
                    continue;   // written by this site when it started a hub join
                } else {
                    $unexpected[] = $rel;
                }
            }
        }
    }

    $duration = round(microtime(true) - $t_start, 3);
    $any_bad  = !empty($tampered) || !empty($truncated) || !empty($corrupted)
             || !empty($missing)  || !empty($unexpected);

    // A clean pass over a populated manifest promotes pending/unknown → clean so the
    // hub dashboard stops showing PENDING forever on armed-but-never-breached spokes.
    // Guarded inside mark_clean: an active breach is left for resolve_breach (logged).
    if (!$any_bad && count($rows) > 0) {
        smackback_mark_clean();
    }

    // Troubleshooting trail: every full verify, clean or not, with the lock
    // state captured at scan time. Lets us prove whether a breach coincided
    // with an update extraction window (the suspected false-breach race).
    snap_diaglog('smackback', 'verify', [
        'source'     => $source,
        'status'     => $any_bad ? 'breach' : 'clean',
        'checked'    => count($rows),
        'ok'         => $ok_count,
        'tampered'   => count($tampered),
        'truncated'  => count($truncated),
        'corrupted'  => count($corrupted),
        'missing'    => count($missing),
        'unexpected' => count($unexpected),
        'dev_dirs'   => count($dev_dirs),
        'forbidden'  => count($forbidden),
        'duration'   => $duration,
        'maint_lock' => snap_maint_lock_state(),
        'version'    => defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : null,
    ]);

    return [
        'status'     => $any_bad ? 'breach' : 'clean',
        'tampered'   => $tampered,
        'truncated'  => $truncated,
        'corrupted'  => $corrupted,
        'missing'    => $missing,
        'unexpected' => $unexpected,
        'dev_dirs'   => $dev_dirs,
        'forbidden'  => $forbidden,
        'ok'         => $ok_count,
        'checked'    => count($rows),
        'duration'   => $duration,
    ];
}

/**
 * Fast check: stat() all monitored files, compare mtime to expected_mtime.
 * If any mtime differs, triggers smackback_verify_file() on changed files only.
 * Used on public page loads. No file reads — filesystem metadata only.
 * On breach: calls smackback_handle_breach() internally (silent, no public interruption).
 *
 * @return bool  True = clean (or no mtime data yet), false = breach detected.
 */
function smackback_verify_quick(): bool {
    global $pdo;

    // Only run if mtime data exists (after first full verify)
    $rows = $pdo->query(
        "SELECT file_path, expected_mtime FROM snap_file_manifest
         WHERE expected_mtime IS NOT NULL"
    )->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        return true;  // No mtime data yet — skip
    }

    $changed = [];
    foreach ($rows as $row) {
        $abs = smackback_abs($row['file_path']);
        if (!file_exists($abs)) {
            $changed[] = $row['file_path'];
            continue;
        }
        if (filemtime($abs) !== (int) $row['expected_mtime']) {
            $changed[] = $row['file_path'];
        }
    }

    if (empty($changed)) {
        return true;
    }

    // mtime changed — run full hash on changed files only
    $tampered = [];
    $missing  = [];
    $now      = date('Y-m-d H:i:s');

    $stmt_expected = $pdo->prepare(
        "SELECT expected_hash, eof_signature FROM snap_file_manifest WHERE file_path = ?"
    );
    $stmt_update = $pdo->prepare(
        "UPDATE snap_file_manifest SET last_verified = ?, last_status = ? WHERE file_path = ?"
    );

    $truncated = [];
    $corrupted = [];

    foreach ($changed as $rel) {
        $abs = smackback_abs($rel);
        if (!file_exists($abs)) {
            $missing[] = $rel;
            $stmt_update->execute([$now, 'missing', $rel]);
            continue;
        }
        $stmt_expected->execute([$rel]);
        $mrow = $stmt_expected->fetch(PDO::FETCH_ASSOC);
        if (!$mrow) {
            continue;
        }
        $actual_hash = hash_file('sha256', $abs);
        if ($actual_hash !== $mrow['expected_hash']) {
            $kind = smackback_classify_mismatch($abs, $mrow['eof_signature'] ?? null);
            switch ($kind) {
                case 'truncated': $truncated[] = $rel; break;
                case 'corrupted': $corrupted[] = $rel; break;
                default:          $tampered[]  = $rel; break;
            }
            $stmt_update->execute([$now, $kind, $rel]);
        } else {
            // mtime changed but hash is still good — update mtime baseline
            $new_mtime = filemtime($abs);
            $pdo->prepare(
                "UPDATE snap_file_manifest SET last_verified = ?, last_status = 'ok', expected_mtime = ? WHERE file_path = ?"
            )->execute([$now, $new_mtime, $rel]);
        }
    }

    $any_bad = !empty($tampered) || !empty($truncated) || !empty($corrupted) || !empty($missing);
    if ($any_bad) {
        smackback_handle_breach($tampered, $missing, $truncated, $corrupted, [], 'page-quick');
        return false;
    }

    return true;
}

/**
 * Hash a single file and compare to its expected_hash.
 * Uses EOF Sentinel to classify mismatches.
 *
 * Returns: 'ok' | 'tampered' | 'truncated' | 'corrupted' | 'missing'
 *
 * @param  string $relative_path  Path relative to webroot.
 * @return string
 */
function smackback_verify_file(string $relative_path): string {
    global $pdo;

    $abs = smackback_abs($relative_path);

    if (!file_exists($abs)) {
        return 'missing';
    }

    $row = $pdo->prepare(
        "SELECT expected_hash, eof_signature FROM snap_file_manifest WHERE file_path = ?"
    );
    $row->execute([$relative_path]);
    $mrow = $row->fetch(PDO::FETCH_ASSOC);

    if (!$mrow) {
        return 'missing';  // Not in manifest
    }

    $actual = hash_file('sha256', $abs);
    if ($actual === $mrow['expected_hash']) {
        return 'ok';
    }

    return smackback_classify_mismatch($abs, $mrow['eof_signature'] ?? null);
}

// ─── BREACH HANDLING ────────────────────────────────────────────────────────

/**
 * Quick breach check for admin page gatekeeping.
 * Reads only from snap_settings — no disk access.
 *
 * @return bool
 */
function smackback_is_breach(): bool {
    global $pdo;
    $row = $pdo->prepare(
        "SELECT setting_val FROM snap_settings WHERE setting_key = 'smackback_status'"
    );
    $row->execute();
    return $row->fetchColumn() === 'breach';
}

/**
 * Record a breach: update settings, fire email.
 * In paranoid mode: stubs the hub report hook (Phase 2).
 *
 * @param  string[] $tampered   Relative paths of tampered files.
 * @param  string[] $missing    Relative paths of missing files.
 * @param  string[] $truncated  Relative paths of truncated files (write failure/partial transfer).
 * @param  string[] $corrupted  Relative paths of corrupted files (null bytes/filesystem fault).
 * @return void
 */
function smackback_handle_breach(
    array $tampered,
    array $missing,
    array $truncated = [],
    array $corrupted = [],
    array $unexpected = [],
    string $source = 'unknown'
): void {
    global $pdo;

    $now = date('Y-m-d H:i:s');

    // Build affected file list for settings storage
    $breach_files = json_encode(array_merge(
        array_map(fn($p) => ['path' => $p, 'status' => 'tampered'],   $tampered),
        array_map(fn($p) => ['path' => $p, 'status' => 'missing'],    $missing),
        array_map(fn($p) => ['path' => $p, 'status' => 'truncated'],  $truncated),
        array_map(fn($p) => ['path' => $p, 'status' => 'corrupted'],  $corrupted),
        array_map(fn($p) => ['path' => $p, 'status' => 'unexpected'], $unexpected)
    ));

    $upsert = $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
    );

    // Claim the transition in the database. Concurrent requests can both
    // detect a change, but only one may send the opening alert.
    $pdo->exec(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('smackback_status', 'pending')
         ON DUPLICATE KEY UPDATE setting_val = setting_val"
    );
    $first_breach = $pdo->exec(
        "UPDATE snap_settings SET setting_val = 'breach'
         WHERE setting_key = 'smackback_status'
           AND (setting_val IS NULL OR setting_val <> 'breach')"
    ) === 1;
    if ($first_breach) {
        $upsert->execute(['smackback_breach_at', $now]);
    }

    $upsert->execute(['smackback_breach_files', $breach_files]);

    // ── Forensic capture (the whole point of the logs/ work) ──────────────────
    // Re-stat every flagged file RIGHT NOW. A file reported 'missing' that
    // exists again here, or whose mtime is only seconds old, was mid-write
    // during an update — a transient race, not a real intrusion. Paired with
    // the maintenance-lock snapshot this is the dispositive signal that tells a
    // false-breach apart from the real thing.
    $restat = function (array $paths, string $type): array {
        $out = [];
        foreach ($paths as $rel) {
            $abs = smackback_abs($rel);
            clearstatcache(true, $abs);
            $exists = file_exists($abs);
            $mtime  = $exists ? @filemtime($abs) : null;
            $out[]  = [
                'path'          => $rel,
                'type'          => $type,
                'exists_now'    => $exists,
                'size'          => $exists ? @filesize($abs) : null,
                'mtime'         => $mtime,
                'mtime_age_sec' => $mtime !== null ? (time() - (int)$mtime) : null,
            ];
        }
        return $out;
    };
    snap_diaglog('smackback', 'breach', [
        'source'       => $source,
        'first_breach' => $first_breach,
        'counts'       => [
            'tampered'   => count($tampered),
            'missing'    => count($missing),
            'truncated'  => count($truncated),
            'corrupted'  => count($corrupted),
            'unexpected' => count($unexpected),
        ],
        'maint_lock'   => snap_maint_lock_state(),
        'version'      => defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : null,
        'affected'     => array_merge(
            $restat($tampered,   'tampered'),
            $restat($missing,    'missing'),
            $restat($truncated,  'truncated'),
            $restat($corrupted,  'corrupted'),
            $restat($unexpected, 'unexpected')
        ),
    ]);

    if ($first_breach) {
        smackback_send_alert($tampered, $missing, $truncated, $corrupted, $unexpected);
    }

    // Phase 2 hook: hub/spoke correlation (no-op in this build)
    $mode = $pdo->query(
        "SELECT setting_val FROM snap_settings WHERE setting_key = 'smackback_mode'"
    )->fetchColumn();

    if ($mode === 'paranoid') {
        smackback_hub_report($tampered, $missing, $truncated, $corrupted);
    }

    // Layer 2: report to Smack Central network alert system if opted in.
    // Entirely independent of hub/spoke mode. Fire-and-forget, never blocks.
    $na_path = __DIR__ . '/network-alert.php';
    if (file_exists($na_path)) {
        require_once $na_path;
        // Report unexpected files under the tampered set so the network alert
        // (Smack Central) surfaces the rogue paths without changing its signature.
        nalert_send_report(array_merge($tampered, $unexpected), $missing, $truncated, $corrupted);
    }
}

/**
 * Clear breach state and log the incident.
 * Called after all tampered files are resolved or SMACKBACK is re-initialised.
 *
 * @param  string $resolution  How it was resolved: 'restore', 'update', 'manual', 'reinit'
 * @return void
 */
function smackback_resolve_breach(string $resolution = 'restore'): void {
    global $pdo;

    $now = date('Y-m-d H:i:s');

    // Fetch breach data before clearing it
    $stmt = $pdo->query(
        "SELECT setting_key, setting_val FROM snap_settings
         WHERE setting_key IN ('smackback_breach_at', 'smackback_breach_files')"
    );
    $breach = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $breach[$row['setting_key']] = $row['setting_val'];
    }

    $detected_at    = $breach['smackback_breach_at']    ?? $now;
    $affected_json  = $breach['smackback_breach_files'] ?? '[]';
    $affected_files = json_decode($affected_json, true) ?? [];

    // Log the incident
    $pdo->prepare(
        "INSERT INTO snap_smackback_log (detected_at, resolved_at, affected_files, file_count, resolution)
         VALUES (?, ?, ?, ?, ?)"
    )->execute([
        $detected_at,
        $now,
        $affected_json,
        count($affected_files),
        $resolution,
    ]);

    // Clear breach state
    $upsert = $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
    );
    $upsert->execute(['smackback_status',             'clean']);
    $upsert->execute(['smackback_breach_files',       '']);
    $upsert->execute(['smackback_breach_resolved_at', $now]);
    $upsert->execute(['smackback_last_full_verify',   $now]);
}

/**
 * Promote smackback_status to 'clean'.
 *
 * Previously the ONLY writer of smackback_status='clean' was
 * smackback_resolve_breach(), so a site that was armed but never breached
 * never got a 'clean' write — its heartbeat reported 'pending' ("awaiting
 * first run") forever and the hub dashboard showed PENDING indefinitely.
 *
 * This promotes pending/unknown (or already-clean) → 'clean'. It deliberately
 * REFUSES to override an active 'breach': clearing a breach must go through
 * smackback_resolve_breach() so the incident is logged. Safe to call on every
 * clean verify pass and after a fresh disk baseline.
 */
function smackback_mark_clean(): void {
    global $pdo;
    try {
        $cur = $pdo->query(
            "SELECT setting_val FROM snap_settings WHERE setting_key = 'smackback_status'"
        )->fetchColumn();
    } catch (\Throwable $e) {
        return; // settings table unavailable — nothing to do
    }
    if ($cur === 'breach') {
        return; // never silently clear a breach — resolve_breach owns that path
    }
    $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('smackback_status', 'clean')
         ON DUPLICATE KEY UPDATE setting_val = 'clean'"
    )->execute();
}

// ─── FILE RESTORE ────────────────────────────────────────────────────────────

/**
 * Fetch a single file from the update server, verify hash, write to disk.
 * Downloads the current release ZIP, extracts only the requested file.
 * Verifies SHA-256 against snap_file_manifest before writing.
 * Clears breach flag for that file if clean.
 *
 * @param  string $relative_path  Path relative to webroot (e.g. 'core/db.php').
 * @return array{ok: bool, message: string}
 */
/**
 * Re-bless a single file: trust its CURRENT on-disk contents as the baseline.
 * Local, deliberate, step-up-gated (the caller enforces password+2FA). For an
 * UNEXPECTED file this creates the row (it becomes known); for a TAMPERED file
 * it accepts the change. Tagged baseline_origin='rebless' so its provenance is
 * visible. This is the human-in-the-loop alternative to a blind disk re-baseline
 * — one reviewed file at a time, never automatic.
 */
function smackback_rebless_file(string $relative_path, string $how = 'via admin step-up'): array {
    global $pdo;

    $rel = ltrim(str_replace('\\', '/', $relative_path), '/');
    if ($rel === '' || str_contains($rel, '..')) {
        return ['ok' => false, 'message' => 'Invalid path.'];
    }
    $abs = smackback_abs($rel);
    if (!is_file($abs) || !smackback_should_monitor($abs)) {
        return ['ok' => false, 'message' => "Not a monitored file on disk: {$rel}"];
    }
    $hash = hash_file('sha256', $abs);
    $size = @filesize($abs);
    if ($hash === false || $size === false) {
        return ['ok' => false, 'message' => "Could not read {$rel}"];
    }
    $eof_sig = smackback_get_eof_signature($abs);
    smackback_ensure_origin_column($pdo);
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO snap_file_manifest
                 (file_path, expected_hash, file_size, eof_signature, skin_id, baseline_set, last_status, baseline_origin)
             VALUES (?, ?, ?, ?, NULL, ?, 'ok', 'rebless')
             ON DUPLICATE KEY UPDATE
                 expected_hash   = VALUES(expected_hash),
                 file_size       = VALUES(file_size),
                 eof_signature   = VALUES(eof_signature),
                 baseline_set    = VALUES(baseline_set),
                 last_status     = 'ok',
                 last_verified   = NULL,
                 expected_mtime  = NULL,
                 baseline_origin = 'rebless'"
        );
        $stmt->execute([$rel, $hash, $size, $eof_sig ?: null, date('Y-m-d H:i:s')]);
    } catch (PDOException $e) {
        return ['ok' => false, 'message' => 'Re-bless failed: ' . $e->getMessage()];
    }
    error_log("SMACKBACK: re-blessed {$rel} (origin=rebless) {$how}");
    return ['ok' => true, 'message' => "Re-blessed {$rel} — its current contents are now the trusted baseline."];
}

/**
 * Trust the key file this site writes when an administrator starts a hub join.
 *
 * That file appears after the baseline was taken, so the next daily check called
 * it an intruder and locked the admin of a site that had only joined its hub.
 * It is not simply ignored: it is added to the baseline, so a later change to it
 * is reported like a change to any other file. It is trusted only when all of
 * these hold, and is UNEXPECTED otherwise:
 *   - it is exactly that path, and not in the baseline yet;
 *   - it is a real file, not a link to one somewhere else;
 *   - no other account on the server can write to it. One that can only read it is
 *     tolerated and logged: some hosts refuse the change our code asks for;
 *   - its contents are exactly what snap_enrollment_key_body() writes;
 *   - it was written within a minute of a join an administrator started with
 *     their password and 2FA, as recorded in snap_enrollment_audit.
 */
function smackback_adopt_enrollment_key(string $rel): bool {
    global $pdo;
    if ($rel !== 'core/enrollment-key.php') return false;
    require_once __DIR__ . '/enrollment-grant.php';
    $abs = smackback_abs($rel);
    clearstatcache(true, $abs);
    $real = realpath($abs);
    $here = realpath(SNAPSMACK_ROOT);
    if ($real === false || $here === false || is_link($abs) || is_link(dirname($abs))
        || str_replace('\\', '/', $real) !== str_replace('\\', '/', $here) . '/' . $rel) return false;
    $allowed = smackback_join_key_access((int)@fileperms($abs), DIRECTORY_SEPARATOR === '/');
    if ($allowed === 'writable') return false;
    $body = is_file($abs) && filesize($abs) < 4096 ? (string)@file_get_contents($abs) : '';
    if (!preg_match("/^return '([0-9a-f]{64})';$/m", $body, $m)
        || !hash_equals(snap_enrollment_key_body($m[1]), $body)) return false;
    $written = (int)@filemtime($abs);
    try {
        // No baseline at all: one row would make every other file look unexpected.
        if ((int)$pdo->query('SELECT COUNT(*) FROM snap_file_manifest')->fetchColumn() === 0) return false;
        $known = $pdo->prepare('SELECT COUNT(*) FROM snap_file_manifest WHERE file_path = ?');
        $known->execute([$rel]);
        if ((int)$known->fetchColumn() > 0) return false;
        $started = $pdo->query("SELECT stepup_at FROM snap_enrollment_audit
                                WHERE event = 'issued' AND admin_id > 0 AND stepup_at IS NOT NULL
                                ORDER BY id DESC LIMIT 500")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return false;
    }
    foreach ($started as $at) {
        if (abs($written - (int)strtotime((string)$at)) <= 60) {
            $done = smackback_rebless_file($rel, 'adopted at join check');
            if (!empty($done['ok']) && $allowed === 'readable') {
                error_log("SMACKBACK: {$rel} can be read by other accounts on this server. It should be readable by the site's own account only (0600).");
            }
            return !empty($done['ok']);
        }
    }
    return false;
}

/** Who else can reach the join key: 'writable', 'readable' or 'private'. Windows has no such permissions to ask about. */
function smackback_join_key_access(int $perms, bool $has_permissions): string {
    if (!$has_permissions) return 'private';
    if (($perms & 0022) !== 0) return 'writable';
    return ($perms & 0044) !== 0 ? 'readable' : 'private';
}

/**
 * Remove a single UNEXPECTED file (authorized, step-up-gated delete). Safety: a
 * file that is already in the manifest is a known/shipped file — refuse, and tell
 * the admin to Restore or Re-bless instead. Only genuinely-unbaselined files
 * (leaked infra, dropped cruft) can be deleted here, and only by a human who
 * authenticated. This is the ONLY deletion path in the CMS and it is never
 * automatic (secaudit 029: authorized deletion fine; sneaky deletion not).
 */
function smackback_remove_file(string $relative_path): array {
    global $pdo;

    $rel = ltrim(str_replace('\\', '/', $relative_path), '/');
    if ($rel === '' || str_contains($rel, '..')) {
        return ['ok' => false, 'message' => 'Invalid path.'];
    }
    $abs = smackback_abs($rel);
    if (!is_file($abs)) {
        return ['ok' => false, 'message' => "Not a file: {$rel}"];
    }
    $has_row = $pdo->prepare("SELECT 1 FROM snap_file_manifest WHERE file_path = ? LIMIT 1");
    $has_row->execute([$rel]);
    if ($has_row->fetchColumn()) {
        return ['ok' => false, 'message' => "{$rel} is a baselined file — use Restore or Re-bless, not Remove."];
    }
    if (!@unlink($abs)) {
        return ['ok' => false, 'message' => "Could not delete {$rel} (permissions?)."];
    }
    error_log("SMACKBACK: removed unexpected file {$rel} via admin step-up");
    return ['ok' => true, 'message' => "Removed {$rel}."];
}

function smackback_restore_file(string $relative_path): array {
    global $pdo;

    // ── Get expected hash from manifest ────────────────────────────────────
    $row = $pdo->prepare(
        "SELECT expected_hash FROM snap_file_manifest WHERE file_path = ?"
    );
    $row->execute([$relative_path]);
    $expected_hash = $row->fetchColumn();

    if ($expected_hash === false) {
        return ['ok' => false, 'message' => "File not in manifest: {$relative_path}"];
    }

    // ── Fetch current release info to get download URL ──────────────────────
    if (!function_exists('updater_fetch_release_info')) {
        require_once __DIR__ . '/updater.php';
    }
    $release = updater_fetch_release_info();
    if (isset($release['error'])) {
        return ['ok' => false, 'message' => 'Could not reach update server: ' . $release['error']];
    }
    if (empty($release['download_url'])) {
        return ['ok' => false, 'message' => 'Update server did not return a download URL.'];
    }

    // ── Download release ZIP ─────────────────────────────────────────────────
    $zip_dest = sys_get_temp_dir() . '/snapsmack_restore_' . md5($relative_path) . '.zip';
    $dl_error  = '';

    if (!function_exists('updater_download')) {
        require_once __DIR__ . '/updater.php';
    }

    // Use updater_download() which handles cURL + fallback with proper timeouts
    // We can't call it directly since it hardcodes the destination filename,
    // so we use the same cURL logic inline for the restore download
    $fetched = _smackback_download_zip($release['download_url'], $zip_dest, $dl_error);
    if (!$fetched) {
        return ['ok' => false, 'message' => "Download failed: {$dl_error}"];
    }

    // ── Extract file from ZIP into memory buffer ─────────────────────────────
    $zip = new ZipArchive();
    if ($zip->open($zip_dest) !== true) {
        @unlink($zip_dest);
        return ['ok' => false, 'message' => 'Could not open downloaded package.'];
    }

    $contents = $zip->getFromName($relative_path);
    $zip->close();
    @unlink($zip_dest);

    if ($contents === false) {
        return ['ok' => false, 'message' => "File not found in release package: {$relative_path}"];
    }

    // ── Verify hash of buffer ─────────────────────────────────────────────────
    $actual_hash = hash('sha256', $contents);
    if ($actual_hash !== $expected_hash) {
        return [
            'ok'      => false,
            'message' => "Downloaded file does not match expected hash. "
                       . "The update server may have a different version. "
                       . "Try running a full update instead.",
        ];
    }

    // ── Write to disk ─────────────────────────────────────────────────────────
    $abs = smackback_abs($relative_path);

    // Ensure directory exists
    $dir = dirname($abs);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $written = file_put_contents($abs, $contents, LOCK_EX);
    if ($written === false) {
        return ['ok' => false, 'message' => "Could not write file to disk: {$relative_path}"];
    }

    // ── Re-verify on disk ─────────────────────────────────────────────────────
    $disk_hash = hash_file('sha256', $abs);
    if ($disk_hash !== $expected_hash) {
        return ['ok' => false, 'message' => "File written but disk hash mismatch — disk may be unreliable."];
    }

    // ── Update manifest ───────────────────────────────────────────────────────
    $now = date('Y-m-d H:i:s');
    $pdo->prepare(
        "UPDATE snap_file_manifest
         SET last_status = 'ok', last_verified = ?, expected_mtime = ?
         WHERE file_path = ?"
    )->execute([$now, filemtime($abs), $relative_path]);

    return ['ok' => true, 'message' => "Restored: {$relative_path}"];
}

/**
 * Restore all currently breached files in one pass.
 *
 * @return array{
 *   restored: string[],
 *   failed: array<string, string>,
 *   all_clear: bool
 * }
 */
function smackback_restore_all_breached(): array {
    global $pdo;

    $breach_json = $pdo->query(
        "SELECT setting_val FROM snap_settings WHERE setting_key = 'smackback_breach_files'"
    )->fetchColumn();

    $breach_files = json_decode((string) $breach_json, true) ?? [];
    if (empty($breach_files)) {
        return ['restored' => [], 'failed' => [], 'all_clear' => true];
    }

    $restored = [];
    $failed   = [];

    foreach ($breach_files as $entry) {
        $path   = $entry['path']   ?? '';
        $status = $entry['status'] ?? '';

        if (empty($path)) {
            continue;
        }

        if ($status === 'missing') {
            // Missing files can be restored from ZIP just like tampered files
        }

        $result = smackback_restore_file($path);
        if ($result['ok']) {
            $restored[] = $path;
        } else {
            $failed[$path] = $result['message'];
        }
    }

    $all_clear = empty($failed);

    if ($all_clear) {
        smackback_resolve_breach('restore');
    } else {
        // Update breach_files to only those still unresolved
        $still_breached = array_filter(
            $breach_files,
            fn($e) => isset($failed[$e['path'] ?? ''])
        );
        $pdo->prepare(
            "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('smackback_breach_files', ?)
             ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
        )->execute([json_encode(array_values($still_breached))]);
    }

    return [
        'restored'  => $restored,
        'failed'    => $failed,
        'all_clear' => $all_clear,
    ];
}

/**
 * Internal cURL download helper for restore operations.
 * Returns the destination path on success, false on failure.
 *
 * @param  string $url
 * @param  string $dest
 * @param  string $error  Populated on failure.
 * @return bool
 */
function _smackback_download_zip(string $url, string $dest, string &$error = ''): bool {
    if (!function_exists('curl_init')) {
        // Fallback: file_get_contents
        $ctx  = stream_context_create(['http' => ['timeout' => 120]]);
        $data = @file_get_contents($url, false, $ctx);
        if ($data === false) {
            $error = 'file_get_contents failed and cURL not available.';
            return false;
        }
        return file_put_contents($dest, $data) !== false;
    }

    $fp = @fopen($dest, 'wb');
    if (!$fp) {
        $error = 'Cannot write to temp directory.';
        return false;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT      => 'SnapSmack-SMACKBACK/' . (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0.0'),
    ]);

    $ok        = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_err  = curl_error($ch);
    fclose($fp);

    if (!$ok || $http_code !== 200) {
        @unlink($dest);
        $error = "HTTP {$http_code}. {$curl_err}";
        return false;
    }

    return true;
}

// ─── EMAIL ALERT ─────────────────────────────────────────────────────────────

/**
 * SS-1173: persist the outcome of the last breach-alert send so a failure is
 * actionable and can be surfaced on the dashboard, instead of vanishing. Writes
 * only non-secret facts (counts, timestamp, the admins' own addresses that
 * failed) to snap_settings. Never throws — recording the outcome must not break
 * the breach path.
 *
 * @param PDO      $pdo
 * @param int      $sent    how many recipients were delivered to
 * @param string[] $failed  recipient addresses the send failed for
 * @param string   $note    optional short status note
 */
function smackback_record_alert_delivery($pdo, int $sent, array $failed, string $note = ''): void {
    try {
        $failed_to = implode(', ', $failed);
        if (strlen($failed_to) > 500) $failed_to = substr($failed_to, 0, 497) . '...';
        $rows = [
            'smackback_last_alert_at'        => date('Y-m-d H:i:s'),
            'smackback_last_alert_sent'      => (string) $sent,
            'smackback_last_alert_failed'    => (string) count($failed),
            'smackback_last_alert_failed_to' => $failed_to,
            'smackback_last_alert_note'      => $note,
        ];
        $stmt = $pdo->prepare(
            "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
        );
        foreach ($rows as $k => $v) { $stmt->execute([$k, $v]); }
    } catch (\Throwable $e) {
        error_log('SMACKBACK: could not record alert-delivery status: ' . $e->getMessage());
    }
}

/**
 * Send tamper alert email.
 *
 * @param  string[] $tampered
 * @param  string[] $missing
 * @param  string[] $truncated
 * @param  string[] $corrupted
 * @return void
 */
function smackback_send_alert(array $tampered, array $missing, array $truncated = [], array $corrupted = [], array $unexpected = []): void {
    global $pdo;

    // Load settings
    $settings = $pdo->query(
        "SELECT setting_key, setting_val FROM snap_settings
         WHERE setting_key IN (
             'smackback_alert_email', 'site_name', 'site_url', 'admin_email'
         )"
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    $site_name  = $settings['site_name']  ?? 'Your SNAPSMACK Site';
    $site_url   = $settings['site_url']   ?? '';
    $admin_mail = $settings['admin_email'] ?? '';
    // SS-1173: a breach alert must reach EVERY admin, not one address. Collect the
    // configured alert address, the legacy admin_email, and every admin-tier user
    // with an email, de-duplicated case-insensitively. ?: (not ??) is kept for the
    // settings reads so a fresh install that never seeds smackback_alert_email does
    // not emit a PHP warning (SS-1156).
    $recipients = [];
    foreach ([($settings['smackback_alert_email'] ?? '') ?: '', $admin_mail] as $cfg) {
        $cfg = trim((string) $cfg);
        if ($cfg !== '') $recipients[strtolower($cfg)] = $cfg;
    }
    try {
        // Admin tier is admin/administrator/owner (see auth-smack.php is_admin()).
        $admins = $pdo->query(
            "SELECT email FROM snap_users
              WHERE user_role IN ('admin','administrator','owner')
                AND email IS NOT NULL AND email <> ''"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($admins as $addr) {
            $addr = trim((string) $addr);
            if ($addr !== '') $recipients[strtolower($addr)] = $addr;
        }
    } catch (\PDOException $e) {
        // snap_users shape varies across installs; fall back to the settings
        // addresses rather than failing the alert.
        error_log('SMACKBACK: could not enumerate admin users for the alert: ' . $e->getMessage());
    }

    if (!$recipients) {
        error_log('SMACKBACK: No alert recipients configured — breach alert not sent.');
        smackback_record_alert_delivery($pdo, 0, [], 'no recipients configured');
        return;
    }

    $timestamp = date('Y-m-d H:i:s');
    $host      = parse_url($site_url, PHP_URL_HOST) ?: 'localhost';
    $admin_url = rtrim($site_url, '/');

    // Build file list
    $file_lines = '';
    foreach ($tampered   as $path) { $file_lines .= "  TAMPERED:   {$path}\n"; }
    foreach ($missing    as $path) { $file_lines .= "  MISSING:    {$path}\n"; }
    foreach ($truncated  as $path) { $file_lines .= "  TRUNCATED:  {$path}\n"; }
    foreach ($corrupted  as $path) { $file_lines .= "  CORRUPTED:  {$path}\n"; }
    foreach ($unexpected as $path) { $file_lines .= "  UNEXPECTED: {$path}  (not in baseline — possible intrusion)\n"; }

    $subject = "[SMACKBACK] File tampering detected on {$site_name}";

    $body = <<<TEXT
SMACKBACK has detected unauthorised file modifications on {$site_name}.

Detected: {$timestamp}

Affected files:
{$file_lines}
Your admin interface is now in lockout mode. Log in to begin recovery:
{$admin_url}/smack-back.php

What to do:
1. Log in to your SNAPSMACK admin
2. Review the affected files
3. Restore them from the update server or run a full update
4. Investigate how the files were modified (check FTP logs, hosting panel access logs)

If you did not expect any file changes and cannot explain this alert,
treat this as a security incident.

-- SMACKBACK / {$site_name}
TEXT;

    // Send via the central mailer (Brevo HTTPS API → direct from this box even
    // if the hub is down; falls back to mail() when Brevo isn't configured).
    // SS-1173: send to every recipient and HANDLE each result — the return value
    // used to be discarded, so a failed breach alert looked identical to a sent
    // one. Record what was sent and what failed so the failure is actionable.
    require_once __DIR__ . '/mailer.php';
    $sent = 0; $failed = [];
    foreach ($recipients as $addr) {
        if (snapsmack_send_mail($addr, $subject, $body, ['pdo' => $pdo])) {
            $sent++;
        } else {
            $failed[] = $addr;
        }
    }
    if ($failed) {
        error_log('SMACKBACK: breach alert FAILED to ' . count($failed) . ' of '
            . count($recipients) . ' recipient(s): ' . implode(', ', $failed));
    }
    smackback_record_alert_delivery($pdo, $sent, $failed);
}

// ─── BREACH RENDER ───────────────────────────────────────────────────────────

/**
 * Render the BREACH lockout page and exit.
 * All CSS is inline — no file reads. Cannot be neutralised by file tampering.
 * Called from smack-admin.php (and all admin pages) when mode = lockout/paranoid.
 *
 * @param  array $settings  Settings array (pre-loaded from DB).
 * @return void  Never returns — calls exit.
 */
function smackback_render_breach(array $settings): void {
    $site_name   = htmlspecialchars($settings['site_name']  ?? 'SNAPSMACK', ENT_QUOTES);
    $detected_at = htmlspecialchars($settings['smackback_breach_at'] ?? 'Unknown', ENT_QUOTES);
    $base_url    = rtrim($settings['site_url'] ?? '', '/');

    $breach_files = json_decode($settings['smackback_breach_files'] ?? '[]', true) ?? [];

    // Build file rows
    $rows_html = '';
    $status_colours = [
        'TAMPERED'   => '#cc2200',
        'MISSING'    => '#ff6600',
        'TRUNCATED'  => '#e07800',
        'CORRUPTED'  => '#cc9900',
        'UNEXPECTED' => '#ff3344',
    ];
    foreach ($breach_files as $entry) {
        $path   = htmlspecialchars($entry['path']   ?? '', ENT_QUOTES);
        $status = strtoupper($entry['status'] ?? 'UNKNOWN');
        $colour = $status_colours[$status] ?? '#cc2200';
        if ($status === 'UNEXPECTED') {
            // No baseline exists for an unknown file — RESTORE is meaningless.
            // The operator removes it (intrusion) or re-baselines (if legitimate).
            $action_html = "<span style=\"color:#ff3344;font-size:0.78rem;font-weight:700;\">NOT IN BASELINE — REMOVE OR RE-BASELINE</span>";
        } else {
            $action_html = "<a href=\"{$base_url}/smack-back.php?action=restore&restore=" . urlencode($entry['path'] ?? '') . "\"
                   style=\"color:#ff9900;font-size:0.8rem;text-decoration:none;border:1px solid #ff9900;padding:4px 10px;\">RESTORE</a>";
        }
        $rows_html .= "<tr>
            <td style=\"padding:8px 16px;font-family:monospace;font-size:0.88rem;color:#eee;\">{$path}</td>
            <td style=\"padding:8px 16px;font-weight:700;color:{$colour};white-space:nowrap;\">{$status}</td>
            <td style=\"padding:8px 16px;\">{$action_html}</td>
        </tr>\n";
    }

    $file_count = count($breach_files);

    // Output — fully self-contained, zero external dependencies
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache');
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>SMACKBACK BREACH — {$site_name}</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{background:#0a0000;color:#eee;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;min-height:100vh}
.breach-header{background:#180000;border-bottom:3px solid #cc2200;padding:32px 40px}
.breach-flag{font-size:2.4rem;font-weight:900;color:#ff9900;letter-spacing:2px;margin-bottom:8px}
.breach-sub{font-size:1rem;color:#aaa}
.breach-sub strong{color:#eee}
.breach-body{max-width:900px;margin:0 auto;padding:40px}
.breach-count{font-size:1.4rem;font-weight:700;color:#cc2200;margin-bottom:8px}
.breach-explain{color:#999;font-size:0.9rem;margin-bottom:32px;line-height:1.7}
table{width:100%;border-collapse:collapse;margin-bottom:32px;background:#130000;border:1px solid #330000}
thead tr{background:#1e0000}
th{padding:10px 16px;text-align:left;font-size:0.75rem;letter-spacing:1px;color:#cc2200;text-transform:uppercase}
tbody tr+tr{border-top:1px solid #220000}
.breach-actions{display:flex;gap:16px;flex-wrap:wrap;margin-bottom:40px}
.btn-restore-all{background:#cc2200;color:#fff;border:none;padding:12px 28px;font-size:0.9rem;font-weight:700;letter-spacing:1px;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-block}
.btn-restore-all:hover{background:#e02600}
.btn-update{background:transparent;color:#ff9900;border:2px solid #ff9900;padding:12px 28px;font-size:0.9rem;font-weight:700;letter-spacing:1px;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-block}
.btn-update:hover{background:#1a1000}
.breach-note{background:#100500;border-left:4px solid #ff9900;padding:20px 24px;font-size:0.88rem;line-height:1.8;color:#ccc}
.breach-note strong{color:#ff9900}
</style>
</head>
<body>
<div class="breach-header">
  <div class="breach-flag">⚠ SMACKBACK BREACH</div>
  <div class="breach-sub"><strong>{$site_name}</strong> &nbsp;·&nbsp; Detected: {$detected_at}</div>
</div>
<div class="breach-body">
  <div class="breach-count">{$file_count} file(s) compromised</div>
  <div class="breach-explain">
    SMACKBACK has detected file modifications that do not match the verified baseline.
    Admin access is restricted until the tampered files are resolved.
    This page cannot be bypassed or dismissed.
  </div>
  <table>
    <thead><tr><th>File</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>{$rows_html}</tbody>
  </table>
  <div class="breach-actions">
    <a href="{$base_url}/smack-back.php?restore_all=1" class="btn-restore-all">
      Restore All Tampered Files
    </a>
    <a href="{$base_url}/smack-update.php" class="btn-update">
      Run Full Update Instead
    </a>
  </div>
  <div class="breach-note">
    <strong>What happened?</strong> One or more PHP, CSS, or JavaScript files were modified
    since the last verified baseline. This typically indicates FTP credential compromise or
    shared-hosting lateral movement. Review your FTP access logs and hosting panel
    audit trail immediately. After restoring, change your FTP and hosting credentials.
  </div>
</div>
</body>
</html>
HTML;
    exit;
}

// ===== SNAPSMACK EOF =====
