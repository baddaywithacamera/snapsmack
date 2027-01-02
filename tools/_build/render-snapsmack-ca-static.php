<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
/**
 * Build the unchanging part of snapsmack.ca as plain files for Cloudflare
 * Pages, from the SAME PHP source the live site runs. There is no second copy
 * of any page to maintain: each page is run through php-cli once and its HTML
 * is written under its own file name, so every address stays what it is.
 *
 *   php tools/_build/render-snapsmack-ca-static.php <out-dir> [--offline]
 *
 * WHAT GOES IN dist/ (PM room 23414, groups A to C):
 *   - STATIC_PAGES: pages whose only server work is the shared header and
 *     footer, rendered to HTML under their .php names;
 *   - LIVE_DATA_PAGES: index.php and skins.php, rendered with the skin stats
 *     as they are at build time;
 *   - every file under the PLAIN_DIRS and PLAIN_FILES, copied as is;
 *   - _headers and _redirects, so a .php address is served as a web page and
 *     / serves index.php.
 * WHAT NEVER GOES IN (group D, stays on Sean's server): SERVER_PAGES, the
 * faq-*.php fragments (brass-tacks.php draws them), releases/, smack-central/
 * and api/. A top-level .php file that is in none of the lists stops the
 * build: a new page must be put in a group by a person, never by default.
 *
 * SITE VERSION. includes/site-version.php is written on the server by SMACK
 * CENTRAL at release time and is not in git. The build writes it from the
 * public release feeds; --offline keeps the copy already in the source.
 *
 * The source folder is never written to: the build runs in a scratch copy,
 * so the stats cache and the version file land there, not in git.
 */

const STATIC_PAGES = [
    'brass-tacks.php', 'bugger.php', 'buzzers.php', 'coming-soon.php', 'ding-dong-bell.php',
    'export-your-photos.php', 'features.php', 'fediverse-photography.php', 'flickr-alternative.php',
    'hairy-muff.php', 'how-we-work.php', 'hows-yer-father.php', 'instagram-alternative.php', 'oi.php',
    'photo-blog-software.php', 'security.php', 'self-hosted-photography.php', 'source-code.php',
    'the-reckoning.php', 'tnb.php', 'tools.php', 'tool-cold-snap.php', 'tool-flkr-fckr.php',
    'tool-gyss.php', 'tool-smackpress.php', 'tool-snap-hq.php', 'tool-snap-slapper.php',
    'tool-suyb.php', 'tool-sybu.php', 'tool-unzucker.php', 'wotcha.php',
];
const LIVE_DATA_PAGES = ['index.php', 'skins.php'];
const SERVER_PAGES = ['install-manifest.php', 'sc-network-api.php', 'sc-subscribe-redirect.php'];
const FRAGMENT_PATTERN = '/^faq-[a-z]+\.php$/';
const PLAIN_DIRS = ['img', 'opaudits', 'secaudits', 'assets', 'licenses', '.well-known'];
const PLAIN_FILES = ['logo.png', 'favicon.png', 'ss_favicon.png', 'sitemap.xml', 'robots.txt', 'llms.txt'];
// Top-level names that are deliberately never published (not site content).
const NOT_PUBLISHED = ['.gitignore', 'includes'];
// Addresses that stay on Sean's server. _routes.json sends only these to the
// router (_worker.js); everything else is a plain file, so ordinary page views
// never run code or count against the Functions allowance.
const ORIGIN_ROUTES = [
    '/releases/*', '/sc-assets/*', '/smack-central/*', '/api/*',
    '/install-manifest.php', '/sc-network-api.php', '/sc-subscribe-redirect.php',
];
// Four audits whose page address the live server sends to the PDF. The rule is
// in a server file that is not in git; measured on snapsmack.ca, 2 January 2027.
const AUDITS_SENT_TO_PDF = [
    'opaudits/2026-10-18-025-seven-repairs-on-the-wrong-rail',
    'opaudits/2026-10-25-026-three-hundred-pages-rendered-none-of-them-read',
    'opaudits/2026-10-25-027-thirty-two-restores-three-restorations',
    'opaudits/2026-10-28-028-eleven-weeks-on-the-front-page',
];
const RELEASE_FEEDS = [
    'stable' => 'https://snapsmack.ca/releases/latest.json',
    'dev'    => 'https://snapsmack.ca/releases/latest-dev.json',
];

function rs_fail(string $why): never {
    fwrite(STDERR, "render-snapsmack-ca-static: {$why}\n");
    exit(1);
}

function rs_copy_tree(string $from, string $to): void {
    if (!is_dir($to)) mkdir($to, 0777, true);
    foreach (scandir($from) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        is_dir("$from/$f") ? rs_copy_tree("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
    }
}

function rs_erase(string $dir): void {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
    rmdir($dir);
}

/**
 * Every top-level name in the source must be placed: a page group, a FAQ
 * fragment, a plain file or folder, or NOT_PUBLISHED. favicon.png was missed
 * once (Muse 23424) because a hand-made inventory was cut short; this makes
 * the build refuse instead.
 */
function rs_unclassified(string $src): array {
    $known = array_merge(STATIC_PAGES, LIVE_DATA_PAGES, SERVER_PAGES, PLAIN_FILES, PLAIN_DIRS, NOT_PUBLISHED);
    $out = [];
    foreach (scandir($src) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        if (in_array($name, $known, true) || preg_match(FRAGMENT_PATTERN, $name)) continue;
        $out[] = $name;
    }
    foreach (array_merge(STATIC_PAGES, LIVE_DATA_PAGES, SERVER_PAGES, PLAIN_FILES) as $name) {
        if (!is_file("$src/$name")) $out[] = "{$name} (listed, but not in the source)";
    }
    return $out;
}

/**
 * The old FAQ addresses. Each faq-*.php fragment, opened directly, answers a
 * 301 to its section of brass-tacks.php, and brass-tacks.php says those
 * addresses must keep redirecting. The target is read from the fragment's own
 * header() call, so there is no second list to keep in step.
 */
function rs_fragment_redirects(string $src): array {
    $lines = [];
    foreach (glob($src . '/faq-*.php') ?: [] as $f) {
        $name = basename($f);
        if (!preg_match(FRAGMENT_PATTERN, $name)) continue;
        $code = (string)file_get_contents($f);
        if (!preg_match("/header\\('Location: ([^']+)', true, 301\\)/", $code, $m)) {
            rs_fail("{$name} has no 301 to copy; decide what its address should do");
        }
        $lines[] = "/{$name} /{$m[1]} 301";
    }
    foreach (AUDITS_SENT_TO_PDF as $audit) {
        if (!is_file("{$src}/{$audit}.pdf")) rs_fail("{$audit}.pdf is gone; decide what its page address should do");
        $lines[] = "/{$audit}.html /{$audit}.pdf 301";
    }
    sort($lines);
    return $lines;
}

function rs_version_file(array $feeds): string {
    $ctx = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'SnapSmack-Pages-Build/1.0']]);
    $v = [];
    foreach ($feeds as $track => $url) {
        $json = @file_get_contents($url, false, $ctx);
        $data = is_string($json) ? json_decode($json, true) : null;
        $ver = is_array($data) ? (string)($data['version'] ?? '') : '';
        if (!preg_match('/^\d+\.\d+\.\d+[A-Za-z]?$/', $ver)) rs_fail("the {$track} release feed {$url} gave no usable version");
        $v[$track] = $ver;
        if ($track === 'stable') $v['codename'] = (string)($data['codename'] ?? '');
    }
    return "<?php\n"
        . "define('SS_PROMO_VERSION',     " . var_export($v['stable'], true) . ");\n"
        . "define('SS_PROMO_DEV_VERSION', " . var_export($v['dev'], true) . ");\n"
        . "define('SS_PROMO_CODENAME',    " . var_export($v['codename'], true) . ");\n"
        . "// ===== SNAPSMACK EOF =====\n";
}

if (PHP_SAPI !== 'cli') rs_fail('run this from the command line');
$root = dirname(__DIR__, 2);
$src = $root . '/projects/snapsmack-ca';
$out = $argv[1] ?? '';
$offline = in_array('--offline', $argv, true);
if ($out === '' || str_starts_with($out, '--')) rs_fail('usage: render-snapsmack-ca-static.php <out-dir> [--offline]');
if (!is_dir($src)) rs_fail("no site source at {$src}");

$loose = rs_unclassified($src);
if ($loose !== []) rs_fail("put these pages in a group first: " . implode(', ', $loose));

// Refuse to empty a folder that holds anything but a previous build: the out
// folder is erased first, so a mistyped path must not cost anyone their files.
// The marker is a file only this build writes, holding the line below; a
// folder that merely contains a file called _headers is not enough (Muse 23444).
const BUILD_MARKER = '.snapsmack-pages-build';
const BUILD_MARKER_TEXT = "snapsmack.ca static build output; safe for the build to replace\n";
if (is_dir($out) && (scandir($out) ?: []) !== ['.', '..']
    && (string)@file_get_contents($out . '/' . BUILD_MARKER) !== BUILD_MARKER_TEXT) {
    rs_fail("{$out} is not empty and is not a previous build; pick an empty or new folder");
}
$redirects = rs_fragment_redirects($src);
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'snapsmack-ca-pages-' . bin2hex(random_bytes(4));
rs_erase($out);
mkdir($out, 0777, true);
try {
    rs_copy_tree($src, $work);
    if ($offline) {
        if (!is_file("$work/includes/site-version.php")) rs_fail('--offline needs includes/site-version.php in the source');
    } else {
        file_put_contents("$work/includes/site-version.php", rs_version_file(RELEASE_FEEDS));
    }

    $written = 0;
    foreach (array_merge(STATIC_PAGES, LIVE_DATA_PAGES) as $page) {
        $cmd = [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=' . E_ALL, $page];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work);
        if (!is_resource($proc)) rs_fail("could not run {$page}");
        fclose($pipes[0]);
        $html = (string)stream_get_contents($pipes[1]);
        $err = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) rs_fail("{$page} exited {$code}: {$err}");
        // The stats fetch on the live-data pages logs each site it could not
        // reach. That is reported, not fatal: the page still renders, with the
        // numbers it could get. Any other message is a fault in the page.
        $other = [];
        foreach (preg_split('/\R/', $err) ?: [] as $line) {
            if ($line === '') continue;
            if (in_array($page, LIVE_DATA_PAGES, true) && str_starts_with($line, 'SNAPSMACK gallery stats:')) {
                fwrite(STDERR, "warning ({$page}): {$line}\n");
                continue;
            }
            $other[] = $line;
        }
        if ($other !== []) rs_fail("{$page} printed a PHP notice or warning: " . implode(' | ', $other));
        if (stripos($html, '<html') === false || stripos($html, '</html>') === false) rs_fail("{$page} did not produce a whole page");
        file_put_contents("$out/$page", $html);
        $written++;
    }

    foreach (PLAIN_DIRS as $dir) if (is_dir("$work/$dir")) rs_copy_tree("$work/$dir", "$out/$dir");
    foreach (PLAIN_FILES as $file) {
        if (!is_file("$work/$file")) rs_fail("plain file {$file} is missing from the source");
        copy("$work/$file", "$out/$file");
    }

    // A .php address must reach the visitor as a web page, never as a
    // download. Measured on wrangler's local Pages emulator, 31 December:
    // without this rule Pages sends .php as application/x-httpd-php; a
    // rewrite to .html does not work either, because Pages answers it with a
    // 308 to the extensionless address and the URL changes. "/" is served
    // from index.php by one rewrite, and needs the same header.
    file_put_contents("$out/_headers", "/*.php\n  Content-Type: text/html; charset=utf-8\n/\n  Content-Type: text/html; charset=utf-8\n");
    $worker = $root . '/tools/_build/pages/_worker.js';
    if (!is_file($worker)) rs_fail('the router tools/_build/pages/_worker.js is missing');
    copy($worker, "$out/_worker.js");
    file_put_contents("$out/_routes.json", json_encode(['version' => 1, 'include' => ORIGIN_ROUTES, 'exclude' => []],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    file_put_contents("$out/_redirects", implode("\n", array_merge(['/ /index.php 200'], $redirects)) . "\n");
    file_put_contents("$out/" . BUILD_MARKER, BUILD_MARKER_TEXT);
    echo "{$written} pages rendered to {$out}\n";
} finally {
    rs_erase($work);
}
// ===== SNAPSMACK EOF =====
