<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */
// The release file collector, run against a real web server holding a small
// made-up release folder signed with throwaway keys. One sound set is accepted;
// then one thing at a time is broken, and the whole set must be refused.
require dirname(__DIR__) . '/tools/_build/collect-release-files.php';

$fails = 0; $checks = 0;
$check = static function (string $name, bool $ok, mixed $seen = '') use (&$fails, &$checks): void {
    $checks++; if (!$ok) $fails++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . ($ok || $seen === '' ? '' : ' -- ' . (is_string($seen) ? $seen : json_encode($seen))) . "\n";
};
$pair = sodium_crypto_sign_keypair(); $secret = sodium_crypto_sign_secretkey($pair); $pub = bin2hex(sodium_crypto_sign_publickey($pair));
$rootPair = sodium_crypto_sign_keypair(); $rootSecret = sodium_crypto_sign_secretkey($rootPair); $rootPub = bin2hex(sodium_crypto_sign_publickey($rootPair));
$sign = static fn(string $m, ?string $k = null): string => bin2hex(sodium_crypto_sign_detached($m, $k ?? $secret));

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'srf-' . bin2hex(random_bytes(4)); $www = $tmp . '/www';
$wipe = static function (string $d) use (&$wipe): void {
    foreach (is_dir($d) ? array_diff(scandir($d), ['.', '..']) : [] as $f) is_dir("$d/$f") ? $wipe("$d/$f") : unlink("$d/$f");
    if (is_dir($d)) rmdir($d);
};
// The release folder as SMACK CENTRAL leaves it. $change may alter it before it is written.
$publish = static function (?callable $change = null) use ($www, $wipe, $sign, $rootSecret): void {
    $wipe($www); $u = SRF_SITE . '/'; $f = [];
    foreach (['latest' => ['snapsmack', '0.7.10'], 'latest-dev' => ['snapsmack', '0.7.12D'],
              'latest-fedistructure' => ['snapsmack-fedistructure', '0.7.10'], 'latest-fedistructure-dev' => ['snapsmack-fedistructure', '0.7.12D']] as $list => [$name, $v]) {
        $zip = "zip {$name} {$v}"; $file = "releases/{$name}-{$v}.zip"; $f[$file] = $zip; $sum = hash('sha256', $zip);
        $f["releases/{$list}.json"] = ['version' => $v, 'download_url' => $u . $file, 'checksum_sha256' => $sum, 'signature' => $sign($sum),
            'download_size' => strlen($zip), 'changelog' => ['see ' . $u . 'releases/not-a-file'], 'canonical_schema_url' => $u . SRF_SCHEMA, 'canonical_schema_sig' => $u . SRF_SCHEMA . '.sig'];
    }
    $f[SRF_SCHEMA] = 'CREATE TABLE x;'; $f[SRF_SCHEMA . '.sig'] = $sign(hash('sha256', $f[SRF_SCHEMA])) . "\n";
    $f[SRF_ROTATION[0]] = '{"new_pubkey":"x"}'; $f[SRF_ROTATION[1]] = $sign($f[SRF_ROTATION[0]], $rootSecret);
    $f['releases/skins/a-1.0.zip'] = 'skin a'; $f['releases/skins/screenshots/a/one.png'] = 'png';
    $f['releases/skins/registry.json'] = ['skins' => ['a' => ['version' => '1.0', 'download_url' => $u . 'releases/skins/a-1.0.zip', 'download_size' => 6,
        'signature' => $sign('skin a'), 'screenshots' => [['src' => $u . 'releases/skins/screenshots/a/one.png'], ['src' => $u . 'img/a.png']]]]];
    $f['sc-assets/fonts/Old Type/old.ttf'] = 'font';
    $f['releases/asset-manifest.json'] = ['assets' => ['assets/fonts/Old Type/old.ttf' => ['url' => $u . 'sc-assets/fonts/Old%20Type/old.ttf', 'sha256' => hash('sha256', 'font'), 'size' => 4]]];
    if ($change) $change($f);
    foreach ($f as $path => $body) {
        if ($body === null) continue;
        if (!is_dir(dirname("$www/$path"))) mkdir(dirname("$www/$path"), 0777, true);
        file_put_contents("$www/$path", is_array($body) ? json_encode($body, JSON_UNESCAPED_SLASHES) : $body);
    }
};
$publish();
// 404 means absent, as on the real server; a request log lets a list change mid-read.
file_put_contents($tmp . '/router.php', '<?php $p = rawurldecode(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH)); $f = ' . var_export($www, true) . ' . $p;
$swap = ' . var_export($tmp . '/swap', true) . ';
if (is_file($swap) && str_ends_with($p, ".zip")) { file_put_contents(' . var_export($www, true) . ' . "/releases/latest.json", "{}"); unlink($swap); }
if (is_file(' . var_export($tmp . '/down', true) . ') && str_ends_with($p, "old.ttf")) { http_response_code(503); exit("busy"); }
if (!is_file($f)) { http_response_code(404); exit("no"); } header("Content-Type: application/octet-stream"); readfile($f);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1); fclose($sock);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $tmp . '/router.php'], [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes);
for ($i = 0; $i < 100 && !($c = @fsockopen('127.0.0.1', $port, $en, $es, 0.1)); $i++) usleep(50000);
if (!empty($c)) fclose($c);
$collect = static fn(?array $prev = null, bool $ifChanged = false): array => srf_collect("http://127.0.0.1:{$port}", $prev, $pub, $rootPub, $ifChanged);

try {
    echo "A SOUND SET\n";
    $good = $collect(); $set = $good['set'];
    $check('a sound set is accepted', $good['refused'] === [] && $set !== [], $good['refused']);
    foreach (['releases/snapsmack-0.7.12D.zip', 'releases/skins/a-1.0.zip', 'releases/skins/screenshots/a/one.png', SRF_SCHEMA . '.sig', 'sc-assets/fonts/Old Type/old.ttf', 'releases/latest.json'] as $f) {
        $check("it holds {$f}", ($good['files'][$f] ?? null) === file_get_contents("$www/$f"));
    }
    $check('a page picture (/img/) is left to the pages', !isset($good['files']['img/a.png']));
    srf_write($good, $tmp . '/out');
    $check('written out byte for byte, with set.json', file_get_contents($tmp . '/out/sc-assets/fonts/Old Type/old.ttf') === 'font'
        && json_decode(file_get_contents($tmp . '/out/releases/set.json'), true) === $set);
    // GitHub: every package is kept on a Release, and the pages and lists are joined into one folder.
    $aside = srf_collect("http://127.0.0.1:{$port}", null, $pub, $rootPub, false, true); $big = $aside['set']['oversize'];
    $check('--packages-aside sets every package apart and nothing else', $aside['refused'] === [] && isset($big['releases/skins/a-1.0.zip'], $big['releases/snapsmack-0.7.12D.zip'])
        && preg_grep('~\.zip$~', array_keys($big), PREG_GREP_INVERT) === [] && preg_grep('~\.zip$~', array_keys($aside['set']['files'])) === [], $big);
    srf_write($aside, $tmp . '/set'); $site = $tmp . '/site'; mkdir($site . '/img', 0777, true);
    foreach (['.snapsmack-pages-build' => 'x', 'index.php' => 'home', 'img/a.png' => 'png', '_worker.js' => 'x', '_headers' => 'x', '_routes.json' => '{}',
              '_redirects' => "/ /index.php 200\n/faq-why.php /brass-tacks.php#faq-why 301\n"] as $f => $body) file_put_contents("{$site}/{$f}", $body);
    $join = static function () use ($site, $tmp): int { exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/_build/join-github-site.php') . ' ' . escapeshellarg($site) . ' ' . escapeshellarg($tmp . '/set') . ' 2>&1', $o, $c); return $c; };
    file_put_contents($site . '/404.html', 'mine');
    $check('two files with one name: refused, nothing changed', $join() === 1 && !is_dir($site . '/releases') && is_file($site . '/_redirects')); unlink($site . '/404.html');
    $check('the pages and the update files are joined', $join() === 0 && file_get_contents($site . '/index.php') === 'home' && file_get_contents($site . '/releases/latest.json') === $good['files']['releases/latest.json']
        && is_file($site . '/sc-assets/fonts/Old Type/old.ttf') && !is_file($site . '/releases/skins/a-1.0.zip'));
    $sent = (string)file_get_contents($site . '/router-redirects.txt');
    $check('one list of redirects, for the router', str_contains($sent, "/faq-why.php /brass-tacks.php#faq-why 301\n") && !str_contains($sent, ' 200')
        && str_contains($sent, '/releases/skins/a-1.0.zip ' . SRF_OVERSIZE_BASE . hash('sha256', 'skin a') . ".zip 302\n"), $sent);
    $check('what only Cloudflare Pages reads is gone', array_filter(['_redirects', '_headers', '_routes.json', '_worker.js'], static fn($f) => file_exists("{$site}/{$f}")) === []);
    $check('joining twice is refused', $join() === 1);
    $check('nothing changed: it says so and holds no files', ($same = $collect($set, true))['unchanged'] && $same['files'] === []);
    $publish(static function (array &$f): void { $f['releases/skins/big.zip'] = str_repeat('x', SRF_MAX_FILE + 1); $f['releases/latest.json']['extra'] = SRF_SITE . '/releases/skins/big.zip'; });
    $big = $collect($set, true);
    $check('a file over the limit is set apart, not dropped', $big['refused'] === [] && isset($big['set']['oversize']['releases/skins/big.zip'], $big['files']['releases/skins/big.zip'])
        && !isset($big['set']['files']['releases/skins/big.zip']), $big['refused']);

    srf_write($big, $tmp . '/out2');
    $kept = $big['set']['oversize']['releases/skins/big.zip']['sha256'] . '.zip';
    $check('and sent on to where it is kept, with a real 404 page for anything unknown',
        file_get_contents($tmp . '/out2/_redirects') === '/releases/skins/big.zip ' . SRF_OVERSIZE_BASE . $kept . " 302\n"
        && hash_file('sha256', $tmp . '/out2.oversize/' . $kept) . '.zip' === $kept && !is_file($tmp . '/out2/releases/skins/big.zip') && is_file($tmp . '/out2/404.html'));

    $again = $big; $again['files']['releases/skins/big.zip'][0] = 'y';
    $again['set']['oversize']['releases/skins/big.zip']['sha256'] = hash('sha256', $again['files']['releases/skins/big.zip']);
    srf_write($again, $tmp . '/out3');
    $check('the same package name with new bytes gets a new address', file_get_contents($tmp . '/out3/_redirects') !== file_get_contents($tmp . '/out2/_redirects')
        && !is_file($tmp . '/out3.oversize/' . $kept));

    echo "BROKEN SETS\n";
    $z = 'releases/snapsmack-0.7.10.zip'; $reg = 'releases/skins/registry.json'; $am = 'releases/asset-manifest.json';
    $strange = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    $bad = [
        'a package altered after signing' => [static function (array &$f) use ($z): void { $f[$z] = strrev($f[$z]); }, 'does not match the checksum'],
        'a package swapped along with its checksum' => [static function (array &$f) use ($z): void { $f[$z] = strrev($f[$z]); $f['releases/latest.json']['checksum_sha256'] = hash('sha256', $f[$z]); }, 'does not verify against the release key'],
        'a package signed with another key' => [static function (array &$f) use ($sign, $strange): void { $f['releases/latest.json']['signature'] = $sign($f['releases/latest.json']['checksum_sha256'], $strange); }, 'does not verify against the release key'],
        'a package that is not there' => [static function (array &$f) use ($z): void { $f[$z] = null; }, "{$z} answered 404"],
        'a skin zip deleted before its list' => [static function (array &$f): void { $f['releases/skins/a-1.0.zip'] = null; }, 'a-1.0.zip answered 404'],
        'an altered skin' => [static function (array &$f): void { $f['releases/skins/a-1.0.zip'] = 'skin b'; }, 'the signature in releases/skins/registry.json: a does not verify'],
        'an unsigned skin' => [static function (array &$f) use ($reg): void { unset($f[$reg]['skins']['a']['signature']); }, 'the signature in releases/skins/registry.json: a does not verify'],
        'a missing screenshot' => [static function (array &$f): void { $f['releases/skins/screenshots/a/one.png'] = null; }, 'one.png answered 404'],
        'a skin list with no skins' => [static function (array &$f) use ($reg): void { $f[$reg] = ['skins' => []]; }, 'lists no skins'],
        'a list cut off half way' => [static function (array &$f): void { $f['releases/latest-dev.json'] = '{"version":"0.7.1'; }, 'latest-dev.json is not readable JSON'],
        'an altered database schema' => [static function (array &$f): void { $f[SRF_SCHEMA] .= ' '; }, 'schema signature does not verify'],
        'a key change notice not signed by the root key' => [static function (array &$f) use ($sign): void { $f[SRF_ROTATION[1]] = $sign($f[SRF_ROTATION[0]]); }, 'key rotation notice does not verify'],
        'an altered font' => [static function (array &$f): void { $f['sc-assets/fonts/Old Type/old.ttf'] = 'tnof'; }, 'does not match the checksum in asset-manifest.json'],
        'an address that climbs out of the folder' => [static function (array &$f) use ($am): void { $f[$am]['assets']['x'] = ['url' => SRF_SITE . '/sc-assets/%2e%2e/secret', 'sha256' => 'x', 'size' => 1]; }, 'may not be collected'],
        'a runnable file named by a list' => [static function (array &$f): void { $f['releases/latest.json']['extra'] = SRF_SITE . '/releases/fedup.php'; }, 'may not be collected'],
    ];
    foreach ($bad as $name => [$change, $why]) {
        $publish($change); $b = $collect($set);
        $check("refused: {$name}", $b['files'] === [] && str_contains(implode(' | ', $b['refused']), $why), $b['refused']);
    }

    echo "AGAINST THE SET NOW LIVE\n";
    $publish(); $newer = $set; $newer['versions']['releases/latest.json'] = '0.7.11';
    $check('refused: a list going back to an older version', str_contains(implode(' | ', $collect($newer)['refused']), 'goes back from 0.7.11 to 0.7.10'));
    $older = $set; $older['versions']['releases/latest.json'] = '0.7.9';
    $check('accepted: 0.7.10 after 0.7.9', $collect($older)['refused'] === []);
    $gone = $set; $gone['versions'][$reg . '#b'] = '1.0'; $g = $collect($gone);
    $check('accepted, and named: a skin taken off the list', $g['refused'] === [] && str_contains(implode(' ', $g['notes']), '#b'), $g);
    $hadDev = $set; $hadDev['lists'][SRF_REGISTRIES[1]] = 'x';
    $check('refused: the development skin list disappearing', str_contains(implode(' | ', $collect($hadDev)['refused']), 'is now gone'));
    $publish(static function (array &$f): void { $f['sc-assets/fonts/Old Type/old.ttf'] = null; });
    $check('refused: a font that is live now and has disappeared', str_contains(implode(' | ', $collect($set)['refused']), 'old.ttf answered 404'));
    $f1 = $collect();
    $check('accepted, and named: a font that was never there', $f1['refused'] === [] && $f1['set']['absent'] === ['sc-assets/fonts/Old Type/old.ttf'] && str_contains(implode(' ', $f1['notes']), 'old.ttf'), $f1['refused']);
    $publish(); touch($tmp . '/down');
    $check('refused: the server failing on a font is not "never there"', str_contains(implode(' | ', $collect()['refused']), 'old.ttf answered 503'));
    unlink($tmp . '/down'); touch($tmp . '/swap');
    $check('refused: a list changing while the set is read', str_contains(implode(' | ', $collect($set)['refused']), 'latest.json changed while'));
} finally {
    proc_terminate($server); proc_close($server); usleep(100000); $wipe($tmp);
}
echo "THE COMMAND\n";
$run = static function (string ...$a): array { exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, dirname(__DIR__) . '/tools/_build/collect-release-files.php', ...$a])) . ' 2>&1', $o, $c); return [$c, implode(' ', $o)]; };
[$c, $o] = $run($tmp . '-x', '--previous=' . $tmp . '/none.json', '--origin=http://127.0.0.1:1');
$check('an unreadable live set is refused, not taken as a first run', $c === 1 && str_contains($o, 'cannot read the live set'), $o);
[$c, $o] = $run($tmp . '-x', '--origin=http://127.0.0.1:1');
$check('it will not start without being told which it is', $c === 1 && str_contains($o, '--first-run'), $o);
[$c, $o] = $run($tmp . '-x', '--first-run', '--origin=http://127.0.0.1:1');
$check('a server that is down is refused and leaves no folder', $c === 1 && str_contains($o, 'answered nothing') && !file_exists($tmp . '-x'), $o);

echo "\n" . ($fails ? 'FAIL' : 'PASS') . ": release file collector ({$checks} checks, {$fails} failed)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
