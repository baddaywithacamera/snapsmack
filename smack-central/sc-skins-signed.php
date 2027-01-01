<?php
/**
 * SMACK CENTRAL - check a skin package that was signed OFF this server
 *
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be: // ===== SNAPSMACK EOF =====
 *
 * SS-1524. PROTECT YOUR PACKAGE builds and signs skin ZIPs on the owner's
 * offline machine (tools/protect-the-package/ptp_skins.py) and writes
 * registry-fragment.json. This file is the online half of "Publish signed
 * skins" on the Skin Packager. It signs nothing and holds no private key.
 *
 * It does not take the laptop's word for what is in a package. The caller
 * fetches the reviewed skin from GitHub at the fragment's source commit with
 * the packager's own sc_extract_one_skin(), and this check requires the
 * uploaded ZIP to hold exactly those files, the screenshot copies the
 * packager adds, and a SMACKBACK manifest that matches them. The ordinary
 * packager rules (reviewed baseline, this server's skin security gate, the
 * version series, newer than published, one step, no existing file) run on
 * that fetched copy, as they do when this server builds a package itself.
 *
 * Only the entry's `signature` is read and checked against the one trusted
 * key (PM 22116). A second signature, if Sean chooses one, would be read in
 * sc_skin_signed_signature_for() only.
 */

/**
 * The signature to check against $pubkey. Today only `signature` is read
 * (PM 22116): a second-signature map goes in if and when Sean chooses two
 * signatures, and this one function is where it would be read.
 */
function sc_skin_signed_signature_for(array $entry, string $pubkey): string {
    return is_string($entry['signature'] ?? null) ? strtolower($entry['signature']) : '';
}

/**
 * Every file in a ZIP as name => bytes, refusing anything that is not a plain
 * file or folder under a safe relative name.
 *
 * @return array{ok:bool, msg:string, files?:array<string,string>}
 */
function sc_skin_signed_zip_files(string $zip_path, int $max_files = 2000, int $max_bytes = 104857600): array {
    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) return ['ok' => false, 'msg' => 'The package is not a readable ZIP.'];
    $files = [];
    $total = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = is_array($stat) ? (string)$stat['name'] : '';
        $zip->getExternalAttributesIndex($i, $os, $attr);
        $unix_type = ($attr >> 16) & 0170000;
        if ($name === '' || str_contains($name, '\\') || str_starts_with($name, '/') || preg_match('#(^|/)\.\.?(/|$)#', $name)
            || preg_match('/^[A-Za-z]:/', $name) || str_contains($name, "\0")
            || ($unix_type !== 0 && $unix_type !== 0100000 && $unix_type !== 0040000)) {
            $zip->close();
            return ['ok' => false, 'msg' => 'The package holds an entry that is not a plain file or folder under a safe name.'];
        }
        if (str_ends_with($name, '/')) continue;
        if (count($files) >= $max_files || ($total += (int)$stat['size']) > $max_bytes) {
            $zip->close();
            return ['ok' => false, 'msg' => 'The package is larger than a skin package can be.'];
        }
        $bytes = $zip->getFromIndex($i);
        // Muse 22117: count what was really unpacked, not only what the header claims.
        if (is_string($bytes) && ($total += strlen($bytes) - (int)$stat['size']) > $max_bytes) {
            $zip->close();
            return ['ok' => false, 'msg' => 'The package is larger than a skin package can be.'];
        }
        if (!is_string($bytes) || isset($files[$name])) {
            $zip->close();
            return ['ok' => false, 'msg' => 'The package has an unreadable or repeated entry.'];
        }
        $files[$name] = $bytes;
    }
    $zip->close();
    return ['ok' => true, 'msg' => '', 'files' => $files];
}

/** Every file under $dir as relative name => bytes. */
function sc_skin_signed_dir_files(string $dir): array {
    $out = [];
    $dir = rtrim(str_replace('\\', '/', $dir), '/');
    if (!is_dir($dir)) return $out;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile()) {
            $out[substr(str_replace('\\', '/', $f->getPathname()), strlen($dir) + 1)] = (string)file_get_contents($f->getPathname());
        }
    }
    ksort($out, SORT_STRING);
    return $out;
}

/**
 * Check one signed skin package.
 *
 * $in  = [slug, entry (the fragment's registry entry), zip (path), source_commit,
 *         reviewed_dir (the skin fetched from GitHub at source_commit), reviewed_baseline (its baseline record)]
 * $env = [pubkey, authority_root, published_entry (current registry entry or null), zip_dest (where it would go)]
 *
 * @return array{ok:bool, msg:string, meta?:array, screenshots?:list<array>}
 */
function sc_skin_signed_check(array $in, array $env): array {
    $no = static fn (string $why): array => ['ok' => false, 'msg' => $why];
    $slug = $in['slug'] ?? null;
    $entry = $in['entry'] ?? null;
    $commit = $in['source_commit'] ?? null;
    $pub = (string)($env['pubkey'] ?? '');
    if (!is_string($slug) || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug)) return $no('The skin name is not a valid slug.');
    if (!is_array($entry)) return $no('The fragment has no registry entry for this skin.');
    if (!is_string($commit) || !preg_match('/^[0-9a-f]{40}$/', $commit)) return $no('The fragment has no full source commit.');
    if (!preg_match('/^[0-9a-f]{64}$/', $pub)) return $no('core/release-pubkey.php does not hold a valid public key, so nothing can be verified.');
    foreach (['version', 'signature'] as $field) {
        if (!is_string($entry[$field] ?? null)) return $no("The registry entry field {$field} is missing or not text.");
    }
    if (!is_int($entry['download_size'] ?? null)) return $no('The registry entry download_size is missing or not a whole number.');
    if (array_key_exists('version_epoch', $entry) && !is_int($entry['version_epoch'])) return $no('The registry entry version_epoch is not a whole number.');
    if (($entry['source_commit'] ?? $commit) !== $commit) return $no('The registry entry names a different source commit from the fragment.');

    // The package bytes and their signature.
    $zip_path = (string)($in['zip'] ?? '');
    if (!is_file($zip_path)) return $no('No package was uploaded for this skin.');
    $bytes = (string)file_get_contents($zip_path);
    if (strlen($bytes) !== $entry['download_size']) return $no('The package size does not match its registry entry.');
    $sig = sc_skin_signed_signature_for($entry, $pub);
    try {
        $sig_ok = preg_match('/^[0-9a-f]{128}$/', $sig) === 1
            && sodium_crypto_sign_verify_detached(sodium_hex2bin($sig), $bytes, sodium_hex2bin($pub));
    } catch (Throwable $e) {
        $sig_ok = false;
    }
    if (!$sig_ok) return $no('The package signature does not verify against the trusted public key.');

    // The reviewed skin, as this server fetched it, judged by this server's rules.
    $reviewed = rtrim(str_replace('\\', '/', (string)($in['reviewed_dir'] ?? '')), '/');
    if ($reviewed === '' || !is_file($reviewed . '/manifest.json')) return $no('The reviewed skin could not be fetched from the source commit.');
    $manifest = json_decode((string)file_get_contents($reviewed . '/manifest.json'), true);
    if (!is_array($manifest) || ($manifest['version'] ?? null) !== $entry['version']
        || (int)($manifest['version_epoch'] ?? 0) !== (int)($entry['version_epoch'] ?? 0)) {
        return $no('The registry entry version is not the reviewed skin\'s own version.');
    }
    $baseline_problem = snapsmack_skin_package_baseline_problem($reviewed, $in['reviewed_baseline'] ?? null);
    if ($baseline_problem !== '') return $no($baseline_problem);
    $authority = (string)($env['authority_root'] ?? '');
    if (!is_file($authority . '/core/skin-security-policy.php')) return $no('BLOCKED - skin security policy is unavailable.');
    require_once $authority . '/core/skin-security-policy.php';
    $blockers = snapsmack_skin_security_gate($reviewed, $authority);
    if ($blockers) {
        $detail = array_map(static fn ($f) => $f['type'] . ' @ ' . $f['file'] . ($f['line'] ? ':' . $f['line'] : ''), array_slice($blockers, 0, 8));
        return $no('BLOCKED - violates skin authority policy (' . count($blockers) . '): ' . implode('; ', $detail) . '.');
    }
    $series = snap_version_series_problem((string)$entry['version']);
    if ($series !== '') return $no('Refused: ' . $series);
    $track_problem = snap_skin_track_publish_problem($manifest, (string)($env['feed'] ?? 'stable'), $slug);
    if ($track_problem !== '') return $no('Refused: ' . $track_problem);
    $published = is_array($env['published_entry'] ?? null) ? $env['published_entry'] : null;
    $candidate_cmp = snap_release_version_with_epoch(['version' => $entry['version'], 'version_epoch' => (int)($entry['version_epoch'] ?? 0)]);
    if ($published !== null) {
        $published_cmp = snap_release_version_with_epoch($published);
        if (!snap_compare_release_versions($candidate_cmp, $published_cmp, '>')) {
            return $no('Version ' . $candidate_cmp . ' is not newer than the published ' . $published_cmp . '. Use a new skin version.');
        }
    }
    $step = snap_skin_publish_step_problem(['version' => $entry['version'], 'version_epoch' => (int)($entry['version_epoch'] ?? 0)], $published);
    if ($step !== '') return $no('Refused: ' . $step);
    if (is_file((string)($env['zip_dest'] ?? ''))) {
        return $no('A package for version ' . $candidate_cmp . ' already exists in the releases folder. Nothing was overwritten.');
    }

    // The package holds exactly the reviewed files, the screenshot copies, and a matching manifest.
    $files = sc_skin_signed_zip_files($zip_path);
    if (!$files['ok']) return $no($files['msg']);
    $expected = [];
    foreach (sc_skin_signed_dir_files($reviewed) as $rel => $content) $expected[$slug . '/' . $rel] = $content;
    require_once dirname(__DIR__) . '/core/skin-screenshots.php';
    $shots = snapsmack_skin_screenshot_package_plan($reviewed);
    foreach ($shots as $shot) {
        foreach ($shot['publish'] as $pub_name) {
            $alias = $slug . '/' . $pub_name;
            if (!isset($expected[$alias])) $expected[$alias] = (string)file_get_contents($shot['src']);
        }
    }
    $got = $files['files'];
    $smackback = $got['smackback-manifest.json'] ?? null;
    unset($got['smackback-manifest.json']);
    ksort($got, SORT_STRING);
    ksort($expected, SORT_STRING);
    if (array_keys($got) !== array_keys($expected)) {
        $extra = array_diff(array_keys($got), array_keys($expected));
        $missing = array_diff(array_keys($expected), array_keys($got));
        return $no('The package does not hold exactly the reviewed skin\'s files'
            . ($extra ? '; not in the reviewed skin: ' . implode(', ', array_slice($extra, 0, 5)) : '')
            . ($missing ? '; missing: ' . implode(', ', array_slice($missing, 0, 5)) : '') . '.');
    }
    foreach ($expected as $name => $content) {
        if ($got[$name] !== $content) return $no("The package's {$name} differs from the reviewed skin.");
    }
    $sm = is_string($smackback) ? json_decode($smackback, true) : null;
    if (!is_array($sm) || ($sm['skin_id'] ?? null) !== $slug || ($sm['package_version'] ?? null) !== $entry['version']
        || ($sm['source_commit'] ?? null) !== $commit || !is_array($sm['files'] ?? null)) {
        return $no('The package SMACKBACK manifest is missing or names a different skin, version or commit.');
    }
    $listed = array_keys($sm['files']);
    sort($listed, SORT_STRING);
    if ($listed !== array_keys($expected)) return $no('The package SMACKBACK manifest does not list exactly its files.');
    foreach ($expected as $name => $content) {
        $row = $sm['files'][$name];
        if (!is_array($row) || ($row['hash'] ?? null) !== hash('sha256', $content) || ($row['size'] ?? null) !== strlen($content)) {
            return $no("The package SMACKBACK manifest is wrong for {$name}.");
        }
    }
    return ['ok' => true, 'msg' => 'Verified.', 'meta' => $manifest, 'screenshots' => $shots];
}
/**
 * Publish the skins in a signed fragment. For each skin: fetch the reviewed
 * copy (env fetch: slug => [ok, msg, dir, baseline, meta, cleanup]), run
 * sc_skin_signed_check(), and only then place the ZIP and the screenshots and
 * build the registry entry exactly as the packager's build does. The
 * registry is written once, atomically (tmp + rename), and if that fails the
 * ZIPs placed by this run are removed again.
 *
 * $fragment = decoded registry-fragment.json; $uploads = [file name => path]
 * $env = [pubkey, authority_root, feed ('stable'|'dev'), feed_dir, feed_url,
 *         registry_path, registry (decoded), fetch (callable)]
 *
 * @return array{results: list<array>, registry: array}
 */
function sc_skin_signed_publish(array $fragment, array $uploads, array $env): array {
    $results = [];
    $registry = is_array($env['registry'] ?? null) ? $env['registry'] : ['registry_version' => 1, 'generated' => '', 'skins' => []];
    if (!is_array($registry['skins'] ?? null)) $registry['skins'] = [];
    $before = $registry;
    if (($fragment['schema_version'] ?? null) !== 1 || !is_array($fragment['skins'] ?? null) || !$fragment['skins']) {
        return ['results' => [['slug' => '', 'ok' => false, 'msg' => 'The fragment is not a PROTECT YOUR PACKAGE registry fragment.']], 'registry' => $registry];
    }
    $commit = is_string($fragment['source_commit'] ?? null) ? $fragment['source_commit'] : '';
    $feed_dir = rtrim((string)$env['feed_dir'], '/');
    $feed_url = rtrim((string)$env['feed_url'], '/');
    $placed = [];
    $previous = [];
    foreach ($fragment['skins'] as $slug => $entry) {
        $slug = (string)$slug;
        $version = is_array($entry) && is_string($entry['version'] ?? null) ? $entry['version'] : '';
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) || !preg_match('/^[0-9][a-zA-Z0-9.+-]*$/D', $version)) {
            $results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'The fragment entry has no valid skin name or version.'];
            continue;
        }
        $zip_name = $slug . '-' . $version . '.zip';
        $upload = $uploads[$zip_name] ?? '';
        if ($upload === '') {
            $results[] = ['slug' => $slug, 'ok' => false, 'msg' => "No uploaded file named {$zip_name}."];
            continue;
        }
        $reviewed = ($env['fetch'])($slug, $commit);
        if (!($reviewed['ok'] ?? false)) {
            $results[] = ['slug' => $slug, 'ok' => false, 'msg' => (string)($reviewed['msg'] ?? 'The reviewed skin could not be fetched.')];
            continue;
        }
        $published = is_array($registry['skins'][$slug] ?? null) ? $registry['skins'][$slug] : null;
        $zip_dest = $feed_dir . '/' . $zip_name;
        $check = sc_skin_signed_check(
            ['slug' => $slug, 'entry' => $entry, 'zip' => $upload, 'source_commit' => $commit,
             'reviewed_dir' => $reviewed['dir'], 'reviewed_baseline' => $reviewed['baseline'] ?? null],
            ['pubkey' => $env['pubkey'], 'authority_root' => $env['authority_root'], 'published_entry' => $published,
             'zip_dest' => $zip_dest, 'feed' => $env['feed'] ?? 'stable']
        );
        if (!$check['ok']) {
            $results[] = ['slug' => $slug, 'ok' => false, 'msg' => $check['msg']];
            if (is_callable($reviewed['cleanup'] ?? null)) ($reviewed['cleanup'])();
            continue;
        }
        if (!is_dir($feed_dir)) @mkdir($feed_dir, 0755, true);
        if (!@copy($upload, $zip_dest) || hash_file('sha256', $zip_dest) !== hash_file('sha256', $upload)) {
            @unlink($zip_dest);
            $results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Could not place the package in the releases folder.'];
            if (is_callable($reviewed['cleanup'] ?? null)) ($reviewed['cleanup'])();
            continue;
        }
        $placed[] = $zip_dest;
        $published_version = is_array($published) ? ($published['version'] ?? null) : null;
        if (($env['feed'] ?? 'stable') !== 'dev' && is_string($published_version) && preg_match('/^[0-9][a-zA-Z0-9.+-]*$/D', $published_version)) {
            $previous[] = $feed_dir . '/' . $slug . '-' . $published_version . '.zip';
        }
        // Screenshots: the same plan and URLs as the packager's build.
        $ss_dir = $feed_dir . '/screenshots/' . $slug;
        $ss_url = $feed_url . '/screenshots/' . $slug;
        $detected = [];
        $screenshot = '';
        foreach ($check['screenshots'] as $shot) {
            if (!is_dir($ss_dir)) @mkdir($ss_dir, 0755, true);
            foreach ($shot['publish'] as $pub_name) @copy($shot['src'], $ss_dir . '/' . $pub_name);
            $detected[] = ['src' => $ss_url . '/' . $shot['publish'][0], 'label' => $shot['label']];
            if ($screenshot === '') $screenshot = $ss_url . '/' . $shot['publish'][0];
        }
        if ($screenshot === '') $screenshot = (string)($published['screenshot'] ?? '');
        $meta = $check['meta'];
        $sig = sc_skin_signed_signature_for($entry, (string)$env['pubkey']);
        $registry['skins'][$slug] = [
            'name'               => $meta['name'] ?? ucfirst($slug),
            'version'            => $version,
            'source_commit'      => $commit,
            'package_sha256'     => hash_file('sha256', $zip_dest),
            'status'             => $meta['status'] ?? 'stable',
            'modes'              => $meta['modes'] ?? [],
            'author'             => $meta['author'] ?? 'Unknown',
            'description'        => $meta['description'] ?? '',
            'screenshot'         => $screenshot,
            'screenshots'        => snapsmack_registry_screenshots($detected, (array)($published ?? [])),
            'download_url'       => $feed_url . '/' . $zip_name,
            'download_size'      => (int)filesize($zip_dest),
            'signature'          => $sig,
            'requires_php'       => $meta['requires_php'] ?? '8.3',
            'requires_snapsmack' => $meta['requires_snapsmack'] ?? '0.7',
            'features'           => $meta['features'] ?? [],
            'version_epoch'      => (int)($meta['version_epoch'] ?? 0),
        ];
        $results[] = ['slug' => $slug, 'name' => $meta['name'] ?? $slug, 'ok' => true, 'zip_name' => $zip_name,
                      'zip_size' => (int)filesize($zip_dest), 'signature' => $sig,
                      'files' => (static function (string $z): int { $a = new ZipArchive(); if ($a->open($z) !== true) return 0; $n = $a->numFiles; $a->close(); return $n; })($zip_dest)];
        if (is_callable($reviewed['cleanup'] ?? null)) ($reviewed['cleanup'])();
    }
    if ($placed) {
        $registry['generated'] = gmdate('Y-m-d\TH:i:s\Z');
        $json = json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $path = (string)$env['registry_path'];
        $pending = $path . '.' . bin2hex(random_bytes(12)) . '.tmp';
        if (!is_string($json) || @file_put_contents($pending, $json) !== strlen($json) || !@rename($pending, $path)) {
            @unlink($pending);
            foreach ($placed as $zip) @unlink($zip);
            $registry = $before;   // Muse 22117: nothing was published, so report the registry as it stands.
            foreach ($results as &$r) {
                if ($r['ok']) $r = ['slug' => $r['slug'], 'ok' => false, 'msg' => 'Could not publish the skin registry.'];
            }
            unset($r);
        } else {
            foreach ($previous as $old) @unlink($old);
        }
    }
    return ['results' => $results, 'registry' => $registry];
}
// ===== SNAPSMACK EOF =====
