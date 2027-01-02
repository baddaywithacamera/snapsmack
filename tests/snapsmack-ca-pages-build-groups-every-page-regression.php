<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
/**
 * The snapsmack.ca static build (tools/_build/render-snapsmack-ca-static.php)
 * may only publish pages a person has put in a group. Every top-level .php in
 * projects/snapsmack-ca is in exactly one group; the server pages are never in
 * a published group; the workflow cannot deploy. Reads the build script's own
 * lists, so a page added to the site without a decision fails here first.
 */
$root = dirname(__DIR__);
$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok) use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) $fails[] = $what;
};

$script = (string)file_get_contents($root . '/tools/_build/render-snapsmack-ca-static.php');
$list = static function (string $const) use ($script): array {
    if (!preg_match('/const ' . $const . ' = \[(.*?)\];/s', $script, $m)) return [];
    preg_match_all("/'([^']+)'/", $m[1], $n);
    return $n[1];
};
$static = $list('STATIC_PAGES');
$live = $list('LIVE_DATA_PAGES');
$server = $list('SERVER_PAGES');
$check('the build script declares all three page groups', $static !== [] && $live !== [] && $server !== []);

$all = array_merge($static, $live, $server);
$check('no page is in two groups', count($all) === count(array_unique($all)));
foreach (['install-manifest.php', 'sc-network-api.php', 'sc-subscribe-redirect.php'] as $page) {
    $check("{$page} stays on the server", in_array($page, $server, true) && !in_array($page, array_merge($static, $live), true));
}

$loose = [];
foreach (glob($root . '/projects/snapsmack-ca/*.php') ?: [] as $f) {
    $name = basename($f);
    if (preg_match('/^faq-[a-z]+\.php$/', $name)) {
        if (in_array($name, $all, true)) $loose[] = "{$name} (a fragment, not a page)";
        continue;
    }
    if (!in_array($name, $all, true)) $loose[] = $name;
}
$check('every top-level page of the site is in a group' . ($loose ? ': ' . implode(', ', $loose) : ''), $loose === []);

foreach ($all as $name) $check("{$name} exists in the site source", is_file($root . '/projects/snapsmack-ca/' . $name));

$check('.php addresses are served as web pages', str_contains($script, '"/*.php\n  Content-Type: text/html; charset=utf-8\n'));
$check('the home address serves index.php, one rule per line ending in a newline',
    str_contains($script, "implode(\"\\n\", array_merge(['/ /index.php 200'], \$redirects)) . \"\\n\""));
$check('favicon.png, live today, is published', in_array('favicon.png', $list('PLAIN_FILES'), true));
// Every top-level name in the source is placed somewhere, not only .php files.
$placed = array_merge($all, $list('PLAIN_FILES'), $list('PLAIN_DIRS'), $list('NOT_PUBLISHED'));
$unplaced = [];
foreach (scandir($root . '/projects/snapsmack-ca') ?: [] as $name) {
    if ($name === '.' || $name === '..' || preg_match('/^faq-[a-z]+\.php$/', $name)) continue;
    if (!in_array($name, $placed, true)) $unplaced[] = $name;
}
$check('every top-level file and folder is placed' . ($unplaced ? ': ' . implode(', ', $unplaced) : ''), $unplaced === []);
// The old FAQ addresses keep their 301s: the build copies each fragment's own target.
$check('the build writes the FAQ fragments\' 301s into _redirects', str_contains($script, 'rs_fragment_redirects($src)')
    && str_contains($script, '"/{$name} /{$m[1]} 301"'));
foreach (glob($root . '/projects/snapsmack-ca/faq-*.php') ?: [] as $f) {
    $check(basename($f) . ' has a 301 the build can copy',
        (bool)preg_match("/header\\('Location: brass-tacks\\.php#faq-[a-z]+', true, 301\\)/", (string)file_get_contents($f)));
}
$audits = $list('AUDITS_SENT_TO_PDF');
$check('the four audit pages the live server sends to their PDFs are listed, and the PDFs are there', count($audits) === 4
    && array_filter($audits, static fn(string $a): bool => !is_file($root . "/projects/snapsmack-ca/{$a}.pdf")) === []
    && str_contains($script, '"/{$audit}.html /{$audit}.pdf 301"'));
// BEHAVIOUR: the build refuses to empty a folder it did not make. The guard
// runs before any page is built or any network call.
$tmp = sys_get_temp_dir() . '/pages-guard-' . bin2hex(random_bytes(4));
mkdir($tmp);
file_put_contents("$tmp/keep.txt", 'someone else\'s file');
file_put_contents("$tmp/_headers", 'a file merely called _headers');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/_build/render-snapsmack-ca-static.php') . ' '
    . escapeshellarg($tmp) . ' 2>&1', $gout, $gcode);
$check('the build refuses a non-empty folder without its marker, even one holding a _headers file',
    $gcode !== 0 && is_file("$tmp/keep.txt") && str_contains(implode(' ', $gout), 'is not empty and is not a previous build'));
@unlink("$tmp/keep.txt"); @unlink("$tmp/_headers"); @rmdir($tmp);
$check('the source folder is never written to', str_contains($script, "rs_copy_tree(\$src, \$work)") && !str_contains($script, 'file_put_contents("$src'));

// THE ROUTER. Every installed site calls snapsmack.ca/releases/... by exact
// address; only the origin addresses may run code, and nothing else.
$routes = $list('ORIGIN_ROUTES');
$check('the router covers exactly the addresses that stay on the server',
    $routes === ['/releases/*', '/sc-assets/*', '/smack-central/*', '/api/*', '/install-manifest.php', '/sc-network-api.php', '/sc-subscribe-redirect.php']);
$check('the build writes _routes.json from that list and copies the router',
    str_contains($script, "'include' => ORIGIN_ROUTES") && str_contains($script, "copy(\$worker, \"\$out/_worker.js\")"));
$worker = (string)@file_get_contents($root . '/tools/_build/pages/_worker.js');
$check('the router refuses when ORIGIN_BASE is not set', str_contains($worker, 'ORIGIN_BASE is not set') && str_contains($worker, 'status: 502'));
$check('the router never follows a redirect itself', str_contains($worker, "redirect: 'manual'"));
$check('the router always hands back plain bytes (the CMS updater reads latest.json without asking for gzip)',
    str_contains($worker, "out.delete('content-encoding')") && !preg_match('/if \(enc && /', $worker));
$check('a redirect naming the origin is pointed back at the visitor\'s address', str_contains($worker, "out.set('location', url.origin"));
$check('the request body is passed on for writes', str_contains($worker, 'init.body = request.body'));

$wf = (string)file_get_contents($root . '/.github/workflows/snapsmack-ca-pages.yml');
$check('the workflow builds with the render script', str_contains($wf, 'php tools/_build/render-snapsmack-ca-static.php dist'));
$check('the workflow cannot deploy (deploy job is if: false)', (bool)preg_match('/\n  deploy:\n(?:.*\n){0,2}    if: false/', $wf));
$check('every build is compared with the live site, report only',
    str_contains($wf, 'php tools/_build/compare-snapsmack-ca-live.php dist') && str_contains($wf, 'continue-on-error: true'));
$check('a change to the build, the router, the comparison or this test runs the workflow',
    str_contains($wf, "- 'tools/_build/compare-snapsmack-ca-live.php'") && str_contains($wf, "- 'tools/_build/pages/**'")
    && str_contains($wf, "- 'tests/snapsmack-ca-pages-build-groups-every-page-regression.php'"));

// BEHAVIOUR of the comparison, against a loopback stand-in for the live site:
// an identical page, a changed page, a page only live has (on its sitemap),
// a contact address Cloudflare masks that did NOT change and one that DID.
$cdist = sys_get_temp_dir() . '/pages-cmp-dist-' . bin2hex(random_bytes(4));
$clive = sys_get_temp_dir() . '/pages-cmp-live-' . bin2hex(random_bytes(4));
mkdir($cdist); mkdir($clive);
$cf = static function (string $addr): string {       // Cloudflare's own encoding
    $key = 0x5a; $hex = sprintf('%02x', $key);
    foreach (str_split($addr) as $ch) $hex .= sprintf('%02x', ord($ch) ^ $key);
    return $hex;
};
$page = static fn(string $body): string => "<html><body>{$body}</body></html>\n";
file_put_contents("$cdist/same.php", $page('<a href="mailto:sean@example.test">sean@example.test</a>'));
file_put_contents("$clive/same.php", $page('<a href="/cdn-cgi/l/email-protection#' . $cf('sean@example.test') . '"><span class="__cf_email__" data-cfemail="' . $cf('sean@example.test') . '">[email&#160;protected]</span></a>'));
file_put_contents("$cdist/changed.php", $page('old text'));
file_put_contents("$clive/changed.php", $page('new text'));
file_put_contents("$cdist/address.php", $page('<a href="mailto:old@example.test">old@example.test</a>'));
file_put_contents("$clive/address.php", $page('<a href="/cdn-cgi/l/email-protection#' . $cf('new@example.test') . '">x</a>'));
file_put_contents("$clive/sitemap.xml", '<urlset><url><loc>https://x.test/same.php</loc></url><url><loc>https://x.test/live-only.php</loc></url></urlset>');
$before = md5((string)serialize(array_map('md5_file', glob("$cdist/*"))));
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)substr((string)stream_socket_get_name($sock, false), strrpos((string)stream_socket_get_name($sock, false), ':') + 1); fclose($sock);
file_put_contents("$clive/router.php", '<?php $p = __DIR__ . parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if (is_file($p) && basename($p) !== "router.php") { header(str_ends_with($p, ".xml") ? "Content-Type: application/xml" : "Content-Type: text/html"); readfile($p); return true; } http_response_code(404); return true;');
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $clive, "$clive/router.php"], [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pp);
for ($i = 0; $i < 50; $i++) { if ($c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2)) { fclose($c); break; } usleep(100000); }
$cmpRun = static function (string $base) use ($root, $cdist): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/_build/compare-snapsmack-ca-live.php') . ' '
        . escapeshellarg($cdist) . ' ' . escapeshellarg('--base=' . $base) . ' 2>&1', $o, $c);
    return [implode("\n", $o), $c];
};
try {
    [$rep, $code] = $cmpRun("http://127.0.0.1:{$port}");
    $check('comparison: a page that matches once Cloudflare\'s email masking is undone counts as identical', str_contains($rep, '1 page(s) identical'));
    $check('comparison: a changed page is listed', str_contains($rep, '- changed.php:'));
    $check('comparison: a changed contact address is listed, not hidden by the masking', str_contains($rep, '- address.php:'));
    $check('comparison: a page live has but the build lacks is listed from the sitemap', str_contains($rep, '- /live-only.php'));
    $check('comparison: exits 0 after finding differences', $code === 0);
    [$rep2, $code2] = $cmpRun('http://127.0.0.1:1');
    $check('comparison: an unreachable live site is reported and still exits 0', $code2 === 0 && str_contains($rep2, 'Could not read from live'));
    $check('comparison: the build folder is unchanged afterwards', md5((string)serialize(array_map('md5_file', glob("$cdist/*")))) === $before);
} finally {
    if (is_resource($srv)) { proc_terminate($srv); proc_close($srv); }
    foreach (array_merge(glob("$cdist/*") ?: [], glob("$clive/*") ?: []) as $f) @unlink($f);
    @rmdir($cdist); @rmdir($clive);
}
$toml = (string)@file_get_contents($root . '/tools/_build/pages/wrangler.toml');
$check('ORIGIN_BASE comes from the repo\'s Pages config, not the dashboard',
    str_contains($toml, 'ORIGIN_BASE = "https://origin.snapsmack.ca"') && str_contains($toml, 'pages_build_output_dir = "./dist"'));
$check('the deploy job creates the project explicitly before deploying',
    str_contains($wf, 'pages project create snapsmack-ca --production-branch=dev') && str_contains($wf, 'cp tools/_build/pages/wrangler.toml pages-out/wrangler.toml'));
$check('the workflow only reads the repository', str_contains($wf, "permissions:\n  contents: read"));

echo "\n" . ($fails === [] ? "ALL PASS ({$checks} checks)\n" : count($fails) . " FAILED of {$checks}\n");
exit($fails === [] ? 0 : 1);
// ===== SNAPSMACK EOF =====
