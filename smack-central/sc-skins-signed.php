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
 * The signature is read as signatures[trusted key] if present, else
 * signature, so a second signature can be added later (SS-1524 design note)
 * without changing the format. Only one trusted key is checked today.
 */

/** The signature to check for $pubkey: signatures[$pubkey] if the entry has one, else signature. */
function sc_skin_signed_signature_for(array $entry, string $pubkey): string {
    $map = $entry['signatures'] ?? null;
    if (is_array($map) && is_string($map[$pubkey] ?? null)) return strtolower($map[$pubkey]);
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
// ===== SNAPSMACK EOF =====
