<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * snapsmack.ca must not say the desktop tools work on macOS (OPAUDIT 050).
 *
 * The FAQ said "The Linux builds have also been found to work on macOS,
 * entirely by accident". It was stale after the web-wrapper Linux builds were
 * dropped, and it came back after being corrected because the correction
 * (1846185c6, 12 Nov) lived only on a branch that was archived without being
 * merged. Every later FAQ edit started from a copy that still had the line.
 *
 * This reads every public page source under projects/snapsmack-ca (the audit
 * and security-report folders are records, and may quote the old line), and
 * fails if any of them claims the desktop tools or their Linux builds run on
 * macOS, in any of the wordings the old line used. The one allowed mention of
 * "run on macOS" is the FAQ question that answers no.
 */

$root = dirname(__DIR__);
$site = $root . '/projects/snapsmack-ca';
$fail = [];
$pages = 0;

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $path = str_replace('\\', '/', $file->getPathname());
    if (!preg_match('/\.(php|html)$/', $path)) continue;
    if (preg_match('#/projects/snapsmack-ca/(opaudits|secaudits|licenses)/#', $path)) continue;
    $pages++;
    // HTML tags only. strip_tags() would also drop everything inside PHP
    // blocks, which is where most of this site's copy is printed from, and the
    // scan would then read almost nothing.
    $text = preg_replace('#</?[A-Za-z][^>]*>#', ' ', (string)file_get_contents($path));
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', $text);
    // The question itself, which answers no, is the one allowed mention.
    $text = preg_replace('/Does SNAPSMACK run on macOS\?/i', '', $text);
    $rel = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
    $claims = [
        'says something works or runs on macOS' => '/\b(work|works|working|run|runs|running)\s+(fine\s+|perfectly\s+)?on\s+(macOS|Mac\b|a Mac\b|OS X)/i',
        'calls macOS compatibility accidental' => '/(by accident|accidental(ly)?)[^.]{0,80}\b(macOS|Mac\b)|\b(macOS|Mac\b)[^.]{0,80}(by accident|accidental(ly)?)/i',
        'claims macOS compatibility' => '/\b(macOS|Mac)\s+compatib/i',
        // Muse 16318 / PM 16321: the wordings the first three patterns miss.
        // A plain "not", "n't" (straight or curly) or "never" just before is an honest no, not a claim.
        'says something is compatible with macOS' => '/(?<!not )(?<!n\'t )(?<!n’t )(?<!never )\bcompatible\s+with\s+(macOS|a Mac\b|Mac\b|OS X)/i',
        'says something supports macOS' => '/(?<!not )(?<!n\'t )(?<!n’t )(?<!never )\b(supports?|supported\s+on)\s+(macOS|Mac\b|OS X)/i',
        'says something is available for macOS' => '/(?<!not )(?<!n\'t )(?<!n’t )(?<!never )\bavailable\s+(for|on)\s+(macOS|a Mac\b|Mac\b|OS X)/i',
    ];
    // The test-strength record counts the one preg_match() below, not the
    // entries above, so it cannot see a pattern being deleted (Muse 16325).
    // Holding the count here makes removing one turn this test red.
    if ($pages === 1 && count($claims) < 6) {
        $fail[] = 'the claim pattern list shrank to ' . count($claims) . ' (it holds at least 6)';
    }
    foreach ($claims as $what => $pattern) {
        if (preg_match($pattern, $text, $m)) {
            $fail[] = "{$rel} {$what}: \"" . trim($m[0]) . '"';
        }
    }
}

// The FAQ's own macOS answer must still open by saying there is no desktop suite.
$faq = (string)file_get_contents($site . '/faq-running.php');
if (!preg_match('#id="q-macos">\s*<h3>[^<]*</h3>\s*<p>No native desktop suite for macOS\.#', $faq)) {
    $fail[] = 'faq-running.php: the macOS answer no longer opens with "No native desktop suite for macOS."';
}
if ($pages < 20) {
    $fail[] = "only {$pages} site pages were read; the scan is not reaching the site";
}

if ($fail) {
    fwrite(STDERR, "snapsmack.ca claims macOS desktop support again (OPAUDIT 050):\n  - " . implode("\n  - ", $fail) . "\n");
    exit(1);
}
echo "snapsmack.ca makes no macOS desktop claim ({$pages} pages read).\n";

// ===== SNAPSMACK EOF =====
