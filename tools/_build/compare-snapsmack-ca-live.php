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
 * Stats numbers on index.php and skins.php are expected to drift and are
 * listed separately.
 */

const CL_DRIFTS = ['index.php', 'skins.php'];

function cl_normalise(string $html): string {
    $html = preg_replace('/([?&])v=\d+/', '$1v=N', $html);
    // Cloudflare email obfuscation: its decoder script, its protected links
    // and spans, and the email_off markers it honours.
    $html = preg_replace('#<script data-cfasync="false" src="/cdn-cgi/scripts/[^"]+/email-decode\.min\.js"></script>#', '', $html);
    $html = preg_replace('#<a href="/cdn-cgi/l/email-protection[^"]*">.*?</a>#s', '[email]', $html);
    $html = preg_replace('#<span class="__cf_email__"[^>]*>\[email&\#160;protected\]</span>#', '[email]', $html);
    $html = preg_replace('#<a href="mailto:[^"]+">[^<]*</a>#', '[email]', $html);
    $html = str_replace(['<!--email_off-->', '<!--/email_off-->'], '', $html);
    // Cloudflare Web Analytics injects its beacon at the edge.
    $html = preg_replace('#<script[^>]+static\.cloudflareinsights\.com/beacon[^>]*></script>\n?#', '', $html);
    $html = preg_replace('#@<span class="__cf_email__"[^>]*>[^<]*</span>#', '@[handle]', $html);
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

$out = [];
$out[] = '## snapsmack.ca build compared with live';
$out[] = '';
$out[] = count($same) . ' page(s) identical to live.';
if ($differ) { $out[] = ''; $out[] = '**Differ from live — is GitHub behind, or is live?**'; foreach ($differ as $l) $out[] = "- {$l}"; }
if ($drift) { $out[] = ''; $out[] = 'Expected to drift (live stats):'; foreach ($drift as $l) $out[] = "- {$l}"; }
if ($unread) { $out[] = ''; $out[] = 'Could not read from live:'; foreach ($unread as $l) $out[] = "- {$l}"; }
$text = implode("\n", $out) . "\n";
echo $text;
$summary = getenv('GITHUB_STEP_SUMMARY');
if (is_string($summary) && $summary !== '') file_put_contents($summary, $text, FILE_APPEND);
exit(0);
// ===== SNAPSMACK EOF =====
