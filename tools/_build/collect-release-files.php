<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

/**
 * Collect the update files that installed sites download, and refuse the whole
 * set unless every part of it is sound. What it writes is what a static host
 * would serve at the same addresses. It reads only; it publishes nothing.
 *
 *   php tools/_build/collect-release-files.php OUT --previous=SET_JSON|--first-run
 *       [--origin=https://snapsmack.ca] [--if-changed] [--packages-aside]
 *
 * --origin      where to read from. Once snapsmack.ca itself is static this MUST
 *               be the server's own address, or the job copies its own output.
 * --previous    releases/set.json of the set now live (a file, or an address).
 * --if-changed  stop early, writing nothing, when no list differs from --previous.
 * --packages-aside  treat every .zip as too big for the host, so all packages are
 *               kept on the GitHub Release (the GitHub Pages job uses this).
 *
 * REFUSED when: a list is missing or unreadable; a file a list names is absent,
 * the wrong size, or does not match its checksum; a signature does not verify
 * against the key in this repository; a list goes back to an older version or
 * disappears; or a list changed while this was reading (someone is publishing).
 *
 * A spare font or script that asset-manifest.json names and the server answers 404
 * for is reported, and refused only if the set now live has it: sites fetch those
 * only to replace a lost copy, and a gap that is already live must not stop a release.
 *
 * Exit 0 = a complete set is in OUT, or nothing changed. Exit 1 = refused, and
 * OUT does not exist. A file over Pages' limit goes to OUT.oversize instead, named by
 * its checksum: a replaced package gets a new address and the old one keeps its bytes.
 */

const SRF_SITE = 'https://snapsmack.ca';
// Where a file too big for the static host is kept: a GitHub Release, named here
// so installed sites keep asking snapsmack.ca and are sent on.
const SRF_OVERSIZE_BASE = 'https://github.com/baddaywithacamera/snapsmack/releases/download/release-files/';
const SRF_MAX_FILE = 25 * 1024 * 1024;   // Cloudflare Pages, per file
const SRF_RELEASES = ['releases/latest.json', 'releases/latest-dev.json',
    'releases/latest-fedistructure.json', 'releases/latest-fedistructure-dev.json'];
const SRF_REGISTRIES = ['releases/skins/registry.json', 'releases/skins/registry-dev.json'];
const SRF_SCHEMA = 'releases/snapsmack_canonical.sql';
const SRF_ROTATION = ['releases/key-rotation.json', 'releases/key-rotation.sig'];
const SRF_OPTIONAL = ['releases/skins/registry-dev.json', 'releases/release-identifiers.json'];

/** @return array<string,array{int,string}> path => [status, body]; status 0 = no answer */
function srf_fetch(string $origin, array $paths): array {
    $out = [];
    foreach (array_chunk(array_values(array_unique($paths)), 8) as $chunk) {
        $mh = curl_multi_init(); $handles = []; $done = [];
        foreach ($chunk as $path) {
            $ch = curl_init($origin . '/' . implode('/', array_map('rawurlencode', explode('/', $path))));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 300,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; release-file-check)',
                CURLOPT_HTTPHEADER => ['Cache-Control: no-cache']]);
            curl_multi_add_handle($mh, $ch); $handles[$path] = $ch;
        }
        do { curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running);
        while ($info = curl_multi_info_read($mh)) $done[spl_object_id($info['handle'])] = $info['result'];
        foreach ($handles as $path => $ch) {
            $ok = ($done[spl_object_id($ch)] ?? -1) === CURLE_OK;   // a cut-off download still carries a 200
            $out[$path] = [$ok ? (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) : 0, (string)curl_multi_getcontent($ch)];
            curl_multi_remove_handle($mh, $ch);
        }
        curl_multi_close($mh);
    }
    return $out;
}

/** The path of an address these files may name, or null when it is not one of ours to collect. */
function srf_path(string $url): ?string {
    if (!str_starts_with($url, SRF_SITE . '/')) return null;
    $path = rawurldecode(substr($url, strlen(SRF_SITE) + 1));
    if (!preg_match('~^(releases|sc-assets)/~', $path)) return null;   // /img/ belongs to the pages
    if (preg_match('~(^|/)\.|//|[\\\\?#:*<>|"\x00-\x1f]|/$~', $path) || preg_match('~\.(php|phtml|phar)$~i', $path)) {
        throw new RuntimeException("an address that may not be collected: {$url}");
    }
    return $path;
}

/** Every address of ours anywhere in a list, so a new field cannot be missed. */
function srf_named(mixed $node): array {
    if (is_string($node)) return preg_match('~^https?://\S+$~', $node) && ($p = srf_path($node)) !== null ? [$p] : [];
    $found = [];
    if (is_array($node)) foreach ($node as $child) array_push($found, ...srf_named($child));
    return $found;
}

function srf_signed(string $message, mixed $signature, string $key): bool {
    return is_string($signature) && preg_match('/^[0-9a-f]{128}$/i', $signature) && preg_match('/^[0-9a-f]{64}$/', $key)
        && trim($key, '0') !== '' && sodium_crypto_sign_verify_detached(hex2bin($signature), $message, hex2bin($key));
}

/** 0.7.1055D and 0.7.1055 rank by their numbers; the letter names the track, not an age. */
function srf_older(string $new, string $old): bool {
    return version_compare(rtrim($new, 'A..Za..z'), rtrim($old, 'A..Za..z'), '<');
}

/**
 * @return array{refused:list<string>,notes:list<string>,unchanged:bool,set:array,files:array<string,string>}
 */
function srf_collect(string $origin, ?array $previous, string $releaseKey, string $rootKey, bool $ifChanged = false, bool $packagesAside = false): array {
    $r = ['refused' => [], 'notes' => [], 'unchanged' => false, 'set' => [], 'files' => []];
    $no = static function (string $why) use (&$r): void { $r['refused'][] = $why; };

    $listPaths = [...SRF_RELEASES, ...SRF_REGISTRIES, ...SRF_ROTATION, SRF_SCHEMA, SRF_SCHEMA . '.sig',
        'releases/asset-manifest.json', 'releases/release-identifiers.json'];
    $lists = $hashes = $json = [];
    foreach (srf_fetch($origin, $listPaths) as $path => [$status, $body]) {
        if ($status === 404 && in_array($path, SRF_OPTIONAL, true)) {
            if (isset($previous['lists'][$path])) $no("{$path} was published before and is now gone");
            continue;
        }
        if ($status !== 200 || $body === '') { $no("{$path} answered " . ($status ?: 'nothing')); continue; }
        $lists[$path] = $body; $hashes[$path] = hash('sha256', $body);
        if (str_ends_with($path, '.json')) {
            $json[$path] = json_decode($body, true);
            if (!is_array($json[$path])) { $no("{$path} is not readable JSON"); unset($json[$path]); }
        }
    }
    if ($r['refused']) return $r;
    ksort($hashes);
    if ($ifChanged && ($previous['lists'] ?? null) === $hashes) { $r['unchanged'] = true; return $r; }

    // What the lists promise about each file.
    $want = []; $versions = [];
    try {
        foreach ($json as $path => $data) foreach (srf_named($data) as $file) $want[$file] ??= [];
        foreach (SRF_RELEASES as $path) {
            $d = $json[$path]; $file = srf_path((string)($d['download_url'] ?? ''));
            if ($file === null) { $no("{$path} names no package"); continue; }
            $sum = strtolower((string)($d['checksum_sha256'] ?? ''));
            if (!preg_match('/^[0-9a-f]{64}$/', $sum)) $no("{$path} has no checksum");
            if (!srf_signed($sum, $d['signature'] ?? null, $releaseKey)) $no("{$path}: the signature does not verify against the release key");
            $want[$file][] = ['sha256' => $sum, 'size' => $d['download_size'] ?? null, 'by' => $path];
            $versions[$path] = (string)($d['version'] ?? '');
        }
        foreach (SRF_REGISTRIES as $path) {
            if (!isset($json[$path])) continue;
            if (empty($json[$path]['skins']) || !is_array($json[$path]['skins'])) { $no("{$path} lists no skins"); continue; }
            foreach ($json[$path]['skins'] as $slug => $skin) {
                $file = srf_path((string)($skin['download_url'] ?? ''));
                if ($file === null) { $no("{$path}: {$slug} names no package"); continue; }
                $want[$file][] = ['signature' => $skin['signature'] ?? null, 'signed' => true, 'size' => $skin['download_size'] ?? null, 'by' => "{$path}: {$slug}"];
                $versions["{$path}#{$slug}"] = (string)($skin['version'] ?? '');
            }
        }
        foreach ($json['releases/asset-manifest.json']['assets'] ?? [] as $name => $asset) {
            $file = srf_path((string)($asset['url'] ?? ''));
            if ($file === null) { $no("asset-manifest.json: {$name} names no file"); continue; }
            $want[$file][] = ['sha256' => strtolower((string)($asset['sha256'] ?? 'none')), 'size' => $asset['size'] ?? null, 'by' => 'asset-manifest.json'];
        }
    } catch (RuntimeException $e) { $no($e->getMessage()); }

    if (!srf_signed($hashes[SRF_SCHEMA], trim($lists[SRF_SCHEMA . '.sig']), $releaseKey)) $no('the database schema signature does not verify');
    if (!srf_signed($lists[SRF_ROTATION[0]], trim($lists[SRF_ROTATION[1]]), $rootKey)) $no('the key rotation notice does not verify against the root key');

    foreach ($versions as $what => $version) {
        $was = $previous['versions'][$what] ?? null;
        if ($version === '') $no("{$what} has no version");
        elseif ($was !== null && srf_older($version, $was)) $no("{$what} goes back from {$was} to {$version}");
    }
    foreach (array_diff_key($previous['versions'] ?? [], $versions) as $what => $was) {
        $r['notes'][] = "{$what} ({$was}) is no longer listed";   // a skin taken off the list is Sean's button, not a fault
    }
    if ($r['refused']) return $r;

    $r['files'] = $lists; $absent = [];
    foreach (srf_fetch($origin, array_diff(array_keys($want), array_keys($lists))) as $file => [$status, $body]) {
        if ($status === 404 && str_starts_with($file, 'sc-assets/') && !isset($previous['files'][$file])) { $absent[] = $file; continue; }
        if ($status !== 200 || $body === '') { $no("{$file} answered " . ($status ?: 'nothing')); continue; }
        $r['files'][$file] = $body;
    }
    foreach ($want as $file => $promises) {
        if (!isset($r['files'][$file])) continue;
        $body = $r['files'][$file]; $sum = hash('sha256', $body);
        foreach ($promises as $p) {
            if (isset($p['size']) && (int)$p['size'] !== strlen($body)) $no("{$file} is " . strlen($body) . " bytes, {$p['by']} says {$p['size']}");
            if (isset($p['sha256']) && $p['sha256'] !== $sum) $no("{$file} does not match the checksum in {$p['by']}");
            if (isset($p['signed']) && !srf_signed($body, $p['signature'], $releaseKey)) $no("{$file}: the signature in {$p['by']} does not verify");
        }
    }

    // Read the lists again: if one moved, this set mixes two publishes.
    foreach (srf_fetch($origin, $listPaths) as $path => [$status, $body]) {
        if (($status === 200 ? hash('sha256', $body) : null) !== ($hashes[$path] ?? null)) $no("{$path} changed while the set was being read");
    }
    if ($r['refused']) { $r['files'] = []; return $r; }

    sort($absent);
    if ($absent) $r['notes'][] = count($absent) . ' file(s) asset-manifest.json names are not on the server: ' . implode(', ', $absent);
    ksort($r['files']); ksort($versions);
    $r['set'] = ['lists' => $hashes, 'versions' => $versions, 'files' => [], 'oversize' => [], 'absent' => $absent];
    foreach ($r['files'] as $file => $body) {
        $aside = strlen($body) > SRF_MAX_FILE || ($packagesAside && str_ends_with($file, '.zip'));
        $r['set'][$aside ? 'oversize' : 'files'][$file] = ['sha256' => hash('sha256', $body), 'size' => strlen($body)];
    }
    return $r;
}

/** The name a big file is kept under: its checksum, so no two files ever share one. */
function srf_oversize_name(string $file, string $sha256): string {
    return $sha256 . (preg_match('/\.[a-z0-9]{1,8}$/', strtolower($file), $m) ? $m[0] : '');
}

function srf_write(array $r, string $out): void {
    $put = static function (string $to, string $body): void {
        if (!is_dir(dirname($to)) && !mkdir(dirname($to), 0777, true) && !is_dir(dirname($to))) throw new RuntimeException("cannot make a folder for {$to}");
        if (file_put_contents($to, $body) !== strlen($body)) throw new RuntimeException("cannot write {$to}");
    };
    $big = array_map(static fn(array $f): string => $f['sha256'], $r['set']['oversize']);
    foreach ($r['files'] as $file => $body) $put(isset($big[$file]) ? $out . '.oversize/' . srf_oversize_name($file, $big[$file]) : $out . '/' . $file, $body);
    // Without a 404 page Pages answers an unknown address with 200, and the router
    // would take that for the file instead of asking the server.
    $put($out . '/404.html', "<!doctype html><title>Not found</title>Not found\n");
    $put($out . '/_redirects', implode('', array_map(static fn(string $f): string =>
        '/' . implode('/', array_map('rawurlencode', explode('/', $f))) . ' ' . SRF_OVERSIZE_BASE . srf_oversize_name($f, $big[$f]) . " 302\n", array_keys($r['set']['oversize']))));
    // Written last: no set.json means the folder is not a finished set.
    $put($out . '/releases/set.json', json_encode($r['set'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    ini_set('memory_limit', '1536M');
    $root = dirname(__DIR__, 2); $out = ''; $opt = [];
    foreach (array_slice($argv, 1) as $a) {
        if (preg_match('/^--(origin|previous)=(.+)$/', $a, $m)) $opt[$m[1]] = $m[2];
        elseif (in_array($a, ['--first-run', '--if-changed', '--packages-aside'], true)) $opt[substr($a, 2)] = true;
        elseif (!str_starts_with($a, '-') && $out === '') $out = rtrim($a, '/\\');
        else { fwrite(STDERR, "unknown option {$a}\n"); exit(1); }
    }
    $stop = static function (string $why): never { fwrite(STDERR, "REFUSED: {$why}\n"); exit(1); };
    if ($out === '' || isset($opt['previous']) === isset($opt['first-run'])) $stop('give an output folder and either --previous or --first-run');
    if (file_exists($out) || file_exists($out . '.oversize')) $stop("{$out} already exists");
    $previous = null;
    if (isset($opt['previous'])) {
        $previous = json_decode((string)@file_get_contents($opt['previous']), true);
        // Never treated as a first run: that would switch off the older-version check.
        if (!is_array($previous['versions'] ?? null) || !is_array($previous['lists'] ?? null)) $stop("cannot read the live set at {$opt['previous']}");
    }
    $key = static function (string $file, string $name) use ($root, $stop): string {
        return preg_match("/define\\(\\s*'{$name}',\\s*'([0-9a-f]{64})'/", (string)file_get_contents($root . $file), $m) ? $m[1] : $stop("no {$name} in {$file}");
    };
    $r = srf_collect(rtrim($opt['origin'] ?? SRF_SITE, '/'), $previous, $key('/core/release-pubkey.php', 'SNAPSMACK_RELEASE_PUBKEY'),
        $key('/core/updater.php', 'SNAPSMACK_ROOT_PUBKEY'), isset($opt['if-changed']), isset($opt['packages-aside']));
    foreach ($r['notes'] as $n) echo "note: {$n}\n";
    foreach ($r['refused'] as $n) echo "REFUSED: {$n}\n";
    if ($r['refused']) exit(1);
    if ($r['unchanged']) { echo "unchanged: nothing to publish\n"; exit(0); }
    srf_write($r, $out);
    printf("complete: %d files, %.1f MiB; kept aside (over %d MiB, or a package): %s\n", count($r['files']), array_sum(array_map('strlen', $r['files'])) / 1048576,
        SRF_MAX_FILE / 1048576, implode(', ', array_keys($r['set']['oversize'])) ?: 'none');
}
// ===== SNAPSMACK EOF =====
