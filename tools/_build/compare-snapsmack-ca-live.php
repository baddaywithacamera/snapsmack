<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
/**
 * Compare the snapsmack.ca static build with the LIVE site, page by page.
 *
 *   php tools/_build/compare-snapsmack-ca-live.php <dist-dir> [--base=https://snapsmack.ca]
 *
 * WHY. On 31 December the first build of the site from GitHub was compared
 * with live by hand, and live turned out to carry two published security
 * audits and four 080 write-ups that GitHub and Sean's local copy did not
 * (OPAUDIT 063). Anything published straight to the server and never
 * committed shows up here as a page that differs. This runs on every build.
 *
 * It only REPORTS. A difference is a question for a person (is GitHub
 * behind, or is live?), never a reason to block the build or to change
 * either copy. Read-only: one public GET per page.
 *
 * What is ignored, because it is not content: the ?v= cache-busting numbers,
 * Cloudflare's email obfuscation (it rewrites addresses at the edge) and the
 * Cloudflare Web Analytics beacon it injects.
 * Email addresses Cloudflare masks are decoded back to text, so a changed
 * address still counts. Stats numbers on index.php and skins.php are expected
 * to drift and are listed separately. Every page on the live sitemap must
 * exist in the build.
 *
 * Exit: 0 after any comparison, whatever it found; 2 only for a usage error.
 */

const CL_DRIFTS = ['index.php', 'skins.php'];

/** Cloudflare's email obfuscation: hex, first byte is the key, XOR the rest. */
function cl_cf_decode(string $hex): string {
    if (!preg_match('/^(?:[0-9a-f]{2})+$/i', $hex)) return '';
    $key = hexdec(substr($hex, 0, 2));
    $out = '';
    for ($i = 2; $i < strlen($hex); $i += 2) $out .= chr(hexdec(substr($hex, $i, 2)) ^ $key);
    return $out;
}

function cl_normalise(string $html): string {
    $html = preg_replace('/([?&])v=\d+/', '$1v=N', $html);
    // Cloudflare email obfuscation is UNDONE, not blanked: the live address is
    // decoded back to text, so a changed contact address still shows as a
    // difference (Muse 23446). Live: a protected link around a protected span,
    // and bare protected spans (as in an @handle). Build: plain mailto links.
    $html = preg_replace('#<script data-cfasync="false" src="/cdn-cgi/scripts/[^"]+/email-decode\.min\.js"></script>#', '', $html);
    $html = preg_replace_callback('#<a href="/cdn-cgi/l/email-protection\#([0-9a-f]+)">.*?</a>#is',
        static fn(array $m): string => '[email:' . cl_cf_decode($m[1]) . ']', $html);
    $html = preg_replace_callback('#<span class="__cf_email__" data-cfemail="([0-9a-f]+)">[^<]*</span>#i',
        static fn(array $m): string => cl_cf_decode($m[1]), $html);
    $html = preg_replace('#<a href="mailto:([^"]+)">[^<]*</a>#', '[email:$1]', $html);
    $html = str_replace(['<!--email_off-->', '<!--/email_off-->'], '', $html);
    // Cloudflare Web Analytics injects its beacon at the edge.
    $html = preg_replace('#<script[^>]+static\.cloudflareinsights\.com/beacon[^>]*></script>\n?#', '', $html);
    return (string)$html;
}

$dist = $argv[1] ?? '';
$base = 'https://snapsmack.ca';
foreach ($argv as $a) if (str_starts_with($a, '--base=')) $base = rtrim(substr($a, 7), '/');
if ($dist === '' || !is_dir($dist)) { fwrite(STDERR, "usage: compare-snapsmack-ca-live.php <dist-dir> [--base=URL]\n"); exit(2); }

$ctx = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true,
    'user_agent' => 'Mozilla/5.0 (compatible; SnapSmack-Pages-Compare/1.0)']]);
$same = []; $differ = []; $drift = []; $unread = [];
foreach (glob($dist . '/*.php') ?: [] as $file) {
    $page = basename($file);
    $live = @file_get_contents($base . '/' . $page, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) $status = (int)$m[1];
    if (!is_string($live) || $status !== 200) { $unread[] = "{$page} (HTTP {$status})"; continue; }
    $a = cl_normalise((string)file_get_contents($file));
    $b = cl_normalise($live);
    if ($a === $b) { $same[] = $page; continue; }
    $al = explode("\n", $a); $bl = explode("\n", $b);
    $onlyLive = count(array_diff($bl, $al)); $onlyBuild = count(array_diff($al, $bl));
    $line = "{$page}: {$onlyLive} line(s) only on live, {$onlyBuild} only in the build";
    in_array($page, CL_DRIFTS, true) ? $drift[] = $line : $differ[] = $line;
}

// The other half of OPAUDIT 063: a page that is live but has no copy in the
// build is never fetched above. The live sitemap names every public page;
// each one must exist in the build.
$missing = [];
// An address the build answers with a redirect (the old FAQ pages) is covered.
$redirected = [];
foreach (preg_split('/\R/', (string)@file_get_contents($dist . '/_redirects')) ?: [] as $rule) {
    $parts = preg_split('/\s+/', trim($rule));
    if (count($parts) >= 2 && str_starts_with($parts[0], '/')) $redirected[$parts[0]] = true;
}
$sm = @file_get_contents($base . '/sitemap.xml', false, $ctx);
if (is_string($sm) && preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#', $sm, $locs)) {
    foreach ($locs[1] as $loc) {
        $path = (string)parse_url($loc, PHP_URL_PATH);
        if ($path === '' || $path === '/') $path = '/index.php';
        if (!is_file($dist . $path) && !isset($redirected[$path])) $missing[] = $path;
    }
} else {
    $unread[] = 'sitemap.xml (could not read or parse it)';
}

$out = [];
$out[] = '## snapsmack.ca build compared with live';
$out[] = '';
$out[] = count($same) . ' page(s) identical to live.';
if ($differ) { $out[] = ''; $out[] = '**Differ from live — is GitHub behind, or is live?**'; foreach ($differ as $l) $out[] = "- {$l}"; }
if ($missing) { $out[] = ''; $out[] = '**On the live sitemap but not in the build — is GitHub behind?**'; foreach ($missing as $l) $out[] = "- {$l}"; }
if ($drift) { $out[] = ''; $out[] = 'Expected to drift (live stats):'; foreach ($drift as $l) $out[] = "- {$l}"; }
if ($unread) { $out[] = ''; $out[] = 'Could not read from live:'; foreach ($unread as $l) $out[] = "- {$l}"; }
$text = implode("\n", $out) . "\n";
echo $text;
$summary = getenv('GITHUB_STEP_SUMMARY');
if (is_string($summary) && $summary !== '') file_put_contents($summary, $text, FILE_APPEND);
exit(0);
// ===== SNAPSMACK EOF =====
