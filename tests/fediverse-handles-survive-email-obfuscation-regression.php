<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * snapsmack.ca sits behind Cloudflare, whose email obfuscation rewrites any
 * "@name@domain.tld" it sees as an email address. Measured on the live site on
 * 14 December 2026: the FAQ's "Follow @participate@photofri.day" was served as
 * "Follow @[email protected]", and the credit to Pixelfed's developer lost its
 * visible handle the same way. Cloudflare leaves text alone between its own
 * <!--email_off--> and <!--/email_off--> comments.
 *
 * This reads every page source under projects/snapsmack-ca and requires each
 * fediverse handle to sit inside such a pair, so a handle added later cannot
 * be broken the same way without this failing. Real email addresses
 * (name@domain with no leading @) are not handles and are not checked.
 *
 * Run: php tests/fediverse-handles-survive-email-obfuscation-regression.php
 */
$root = dirname(__DIR__) . '/projects/snapsmack-ca';
$failures = [];
$checked = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if (!preg_match('/\.(php|html)$/', $file->getFilename())) continue;
    $src = (string)file_get_contents($file->getPathname());
    // Text inside an email_off pair is safe; remove it, then look for what is left.
    $outside = (string)preg_replace('~<!--email_off-->.*?<!--/email_off-->~s', '', $src);
    if (preg_match_all('~(?<![\w./])@[A-Za-z0-9_.-]+@[A-Za-z0-9.-]+\.[a-z]{2,}~', $src, $all)) {
        $checked += count($all[0]);
    }
    if (preg_match_all('~(?<![\w./])@[A-Za-z0-9_.-]+@[A-Za-z0-9.-]+\.[a-z]{2,}~', $outside, $bare)) {
        foreach ($bare[0] as $handle) {
            $failures[] = substr($file->getPathname(), strlen($root) + 1) . ": {$handle} is not inside <!--email_off-->";
        }
    }
}
echo "fediverse handles on snapsmack.ca pages: {$checked} found\n";
if ($checked === 0) $failures[] = 'no handles found at all: the scan itself is broken';
foreach ($failures as $f) echo "  FAIL  {$f}\n";
echo $failures ? "\nFAILED: " . count($failures) . "\n" : "  PASS  every handle is shielded from email obfuscation\n\nALL PASS\n";
exit($failures ? 1 : 0);
// ===== SNAPSMACK EOF =====
