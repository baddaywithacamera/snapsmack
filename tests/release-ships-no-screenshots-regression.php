<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * The SnapSmack release contains no screenshots. Skins may contain images.
 *
 * Two rails, two rules, and only one of them is about pictures being large.
 *
 * The CORE zip is downloaded and unzipped by every site on the fleet. The more
 * a server unzips, the more chances it has to hit a resource limit, and a site
 * that trips one installs nothing at all. So the release carries runtime files
 * and no screenshots -- gallery previews are served from snapsmack.ca.
 *
 * Skins are a separate rail. A skin legitimately carries images: textures,
 * ornaments, backgrounds, its own previews. Nothing here touches the skin
 * packager, and nothing here should grow into touching it.
 *
 * The old core rule looked only at skins/ and only at .png, so
 * opaudits/evidence/027/2026-10-26-chaplin-owner-screenshot.png walked straight
 * past it and took the 0.7.953D package from 2,710 KB to 4,032 KB overnight. A
 * rule that names one directory is a rule waiting for the next directory, so
 * this one is by filename, anywhere in the tree, for every image type.
 */

$root  = dirname(__DIR__);
$screl = (string)file_get_contents($root . '/smack-central/sc-release.php');

$fail = 0;
function rs_test(bool $ok, string $message): void {
    global $fail;
    echo ($ok ? "PASS " : "FAIL ") . $message . "\n";
    if (!$ok) $fail++;
}

// The rule is by filename and carries no directory condition.
$ruleIsGlobal = preg_match(
    '/\$screenshotish\s*=\s*str_contains\(\$basename, \'screenshot\'\)\s*\|\|\s*str_contains\(\$basename, \'screencapture\'\)/',
    $screl
) === 1;
rs_test($ruleIsGlobal, 'the core packager drops screenshots by filename, anywhere in the tree');

rs_test(preg_match('/\$screenshotish && preg_match\(\'\/\\\\\.\(png\|jpe\?g\|gif\|webp\|bmp\|avif\)\$\/\'/', $screl) === 1,
    'it covers every image type, not just .png');

rs_test(!preg_match('/screenshot.{0,80}str_starts_with\(\$rel, \'skins\/\'\)/s', $screl),
    'the rule is no longer limited to skins/ -- that limit is what let the audit screenshot through');

// The backstop refuses the build instead of shipping quietly.
rs_test(str_contains($screl, 'BUILD REFUSED — screenshot'),
    'a screenshot that reaches the zip hard-fails the build');
rs_test(preg_match('/BUILD REFUSED — screenshot.{0,400}/s', $screl)
        && substr_count($screl, '@unlink($zip_dest);') >= 2,
    'the refused build deletes the half-written package');

// Exclusions also cover review and capture directories with arbitrary names.
rs_test(str_contains($screl, "'_review/',") && str_contains($screl, "'_continuity/',"),
    'review and continuity roots are excluded');
rs_test(str_contains($screl, 'sc_is_release_evidence_path($rel)')
    && str_contains($screl, 'if (sc_release_zip_path_is_evidence($zrel)) {')
    && str_contains($screl, "require_once __DIR__ . '/sc-release-paths.php';"),
    'review, captures and test evidence are checked during selection and at the ZIP boundary');
rs_test((bool)preg_match('/if \(sc_release_zip_path_is_evidence\(\$zrel\)\) \{.{0,300}?@unlink\(\$zip_dest\);.{0,120}?BUILD REFUSED — evidence path/s', $screl),
    'the ZIP-boundary rule refuses the build and deletes the half-written package');

// SS-1784: the rule itself, EXECUTED. sc-release.php cannot be loaded here (it
// needs the signing key and SMACK CENTRAL's session); its rules live in
// sc-release-paths.php, which defines and runs nothing on include.
require_once $root . '/smack-central/sc-release-paths.php';
$ev = 'sc_release_zip_path_is_evidence';
rs_test(!$ev('tp-admin/tp-logo.png'), 'the TURDPRESS logo, a named runtime PNG, may ship (SS-1784)');
rs_test(is_file($root . '/tp-admin/tp-logo.png') && str_contains((string)file_get_contents($root . '/tp-admin/index.php'), 'src="tp-logo.png"'),
    'and it is a file a shipped page really serves');
rs_test($ev('tp-admin/other.png') && $ev('tp-admin/tp-logo-v2.png') && $ev('tp-admin/sub/tp-logo.png'),
    'any OTHER PNG in tp-admin still refuses the build: the allowance is one exact path, not the folder');
rs_test($ev('TP-ADMIN/tp-logo.png') && $ev('x/tp-admin/tp-logo.png'), 'case and prefix variants of that path are not the path');
rs_test($ev('opaudits/evidence/027/capture.png') && $ev('core/review.png') && $ev('tools/captures/x.png'),
    'evidence PNGs elsewhere still refuse the build');
rs_test($ev('assets/x/evidence/a.png') && $ev('skins/foo/_review/a.png'),
    'an evidence directory refuses even inside assets/ or skins/');
rs_test(!$ev('assets/img/logo.png') && !$ev('skins/stanley/september.png') && !$ev('core/x.php'),
    'runtime rails and non-PNG files are unaffected');
rs_test(SC_RELEASE_RUNTIME_PNGS === ['tp-admin/tp-logo.png'], 'the runtime-PNG allowance names exactly one path');
rs_test(substr_count($screl, 'sc_release_zip_comparison($zip_dest,') === 2,
    'both build screens show size and file counts versus the previous release');

// SKINS ARE A SEPARATE RAIL AND STAY ONE.
$skins = (string)file_get_contents($root . '/smack-central/sc-skins.php');
rs_test(!preg_match("/str_starts_with\(\\\$[a-z_]+, 'screenshot'\)/i", $skins),
    'the skin packager does NOT strip screenshots -- skins may carry their own images');

// NOTHING MAY BE REMOVED FROM A PACKAGE WHILE CODE STILL READS ITS PATH.
//
// That combination is how skins broke three times in a month: a file stops
// shipping, the reference to it does not change, and the page renders empty.
// Two things keep this particular removal safe, and both are asserted here
// rather than assumed.
//
// First, skins/ is blanket-excluded from the core zip, so the screenshot rule
// is not what keeps skin previews out of the release -- they were never in it.
// If that blanket exclude were ever dropped, skins WOULD ship, minus their
// screenshots, and smack-skin.php's local lookup would find nothing.
rs_test(preg_match("/^\s*'skins\/',/m", $screl) === 1,
    'skins/ is still blanket-excluded from the core zip, so this rule removes no skin file from it');

// Second, the one piece of shipped code that reads a local screenshot path,
// smack-skin.php skin_screenshots(), has a registry fallback. A skin with no
// local shot shows the server copy instead of an empty card.
$admin = (string)file_get_contents($root . '/smack-skin.php');
rs_test(str_contains($admin, 'function skin_screenshots(string $slug): array')
     && str_contains($admin, '$remote_screenshots'),
    'the only shipped reader of a local screenshot path falls back to the registry URL');

// What the core rule is worth, measured.
$bytes = 0; $count = 0;
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST,
    RecursiveIteratorIterator::CATCH_GET_CHILD);
foreach ($it as $file) {
    if (!$file->isFile()) continue;
    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    if (str_starts_with($rel, '.git/') || str_contains($rel, '/node_modules/')) continue;
    $name = strtolower($file->getFilename());
    if (!str_contains($name, 'screenshot') && !str_contains($name, 'screencapture')) continue;
    if (preg_match('/\.(png|jpe?g|gif|webp|bmp|avif)$/', $name) !== 1) continue;
    $bytes += $file->getSize();
    $count++;
}
printf("     %d screenshot file(s), %d KB in the tree that the release now refuses to carry.\n",
    $count, (int)round($bytes / 1024));

if ($fail > 0) {
    fwrite(STDERR, "The release could carry screenshots. {$fail} check(s) failed.\n");
    exit(1);
}

echo "Release ships no screenshots: PASS.\n";

// ===== SNAPSMACK EOF =====
