<?php
/**
 * SMACK CENTRAL - publish a development release that was signed OFF this server
 *
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be: // ===== SNAPSMACK EOF =====
 *
 * SS-1524 / SS-1281. The release signing key is meant to live on the owner's
 * offline machine, not in sc-config.php. PROTECT YOUR PACKAGE builds and signs
 * a core ZIP there (tools/protect-the-package/ptp_offline.py). This file is the
 * online half: it takes that ZIP, its release manifest, and the canonical
 * schema with its signature, VERIFIES all of it against the public key the
 * fleet already trusts (core/release-pubkey.php), and only then publishes it
 * the way the server-signed dev build does. It never holds or needs a private
 * key, and nothing here signs.
 *
 * Every check is a refusal with a plain reason. Nothing is written to the
 * releases directory until every check has passed.
 *
 * Not covered yet, and said so on the page: stable releases, hotfix (.N)
 * versions, the FEDISTRUCTURE package, and skins.
 */

/** The public key every install trusts, read from core/release-pubkey.php. */
function sc_signed_pinned_pubkey(string $pubkey_file): string {
    $src = is_file($pubkey_file) ? (string)file_get_contents($pubkey_file) : '';
    return preg_match("/define\\s*\\(\\s*'SNAPSMACK_RELEASE_PUBKEY'\\s*,\\s*'([0-9a-f]{64})'\\s*\\)/", $src, $m) ? $m[1] : '';
}

/** Ed25519 over the lowercase hex digest, exactly as installs verify it. */
function sc_signed_verify_hex(string $digest_hex, string $signature_hex, string $pubkey_hex): bool {
    if (!preg_match('/^[0-9a-f]{64}$/', $digest_hex) || !preg_match('/^[0-9a-fA-F]{128}$/', $signature_hex)
        || !preg_match('/^[0-9a-f]{64}$/', $pubkey_hex)) {
        return false;
    }
    try {
        return sodium_crypto_sign_verify_detached(sodium_hex2bin(strtolower($signature_hex)), $digest_hex, sodium_hex2bin($pubkey_hex));
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Check one signed development package. Pure: reads the given files and
 * calls the given lookups, writes nothing.
 *
 * $in = [zip, manifest_json, schema, schema_sig]   (paths / strings)
 * $env = [pubkey, tag_commit(callable tag => sha), identifier_used(callable version => bool)]
 *
 * @return array{ok:bool, msg:string, manifest?:array, version?:string}
 */
function sc_signed_check(array $in, array $env): array {
    $no = static fn (string $why): array => ['ok' => false, 'msg' => $why];
    $pub = (string)($env['pubkey'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $pub)) {
        return $no('core/release-pubkey.php does not hold a valid public key, so nothing can be verified.');
    }
    $manifest = json_decode((string)($in['manifest_json'] ?? ''), true);
    if (!is_array($manifest)) return $no('The release manifest is not valid JSON.');
    // Every field used below has its exact type before any of it reaches a
    // check, a file name or the published manifest (Muse 22083).
    foreach (['version', 'version_full', 'checksum_sha256', 'signature', 'source_commit', 'signing_pubkey', 'track', 'distribution'] as $field) {
        if (!is_string($manifest[$field] ?? null)) return $no("The manifest field {$field} is missing or not text.");
    }
    if (!is_int($manifest['download_size'] ?? null)) return $no('The manifest field download_size is missing or not a whole number.');
    if (!empty($manifest['test_draft']) || isset($manifest['status'])) {
        return $no('This is a TEST DRAFT manifest. Build the release with --final to publish it.');
    }
    if (($manifest['track'] ?? '') !== 'dev' || ($manifest['distribution'] ?? '') !== 'blog') {
        return $no('Only development releases of the blog package can be published here so far.');
    }
    $version = (string)($manifest['version'] ?? '');
    $parts = function_exists('snap_dev_release_parts') ? snap_dev_release_parts($version) : null;
    if ($parts === null) return $no('The manifest version is not a development version such as 0.7.1055D.');
    if ($parts[3] > 0) return $no('Hotfix versions (.N) cannot be published here yet. Use the next D version.');
    $version_full = (string)($manifest['version_full'] ?? '');
    if ($version_full === '' || !str_ends_with($version_full, $version)) {
        return $no('Version Full must end with the version.');
    }
    if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+D$/', $version)) return $no('The manifest version is not a development version such as 0.7.1055D.');
    $checksum = strtolower((string)($manifest['checksum_sha256'] ?? ''));
    if (!preg_match('/^[0-9a-f]{64}$/', $checksum)) return $no('The manifest checksum is not a SHA-256.');
    $signature = (string)($manifest['signature'] ?? '');
    $commit = strtolower((string)($manifest['source_commit'] ?? ''));
    if (!preg_match('/^[0-9a-f]{40}$/', $commit)) return $no('The manifest has no full source commit.');
    if (strtolower((string)($manifest['signing_pubkey'] ?? '')) !== $pub) {
        return $no('The package was signed with a different key from the one installs trust.');
    }

    // The ZIP itself.
    $zip_path = (string)($in['zip'] ?? '');
    if (!is_file($zip_path)) return $no('No package was uploaded.');
    if (hash_file('sha256', $zip_path) !== $checksum) {
        return $no('The package does not match the checksum in its manifest.');
    }
    if (!sc_signed_verify_hex($checksum, $signature, $pub)) {
        return $no('The package signature does not verify against the trusted public key.');
    }
    if ((int)filesize($zip_path) !== (int)($manifest['download_size'] ?? -1)) {
        return $no('The package size does not match its manifest.');
    }
    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) return $no('The package is not a readable ZIP.');
    $constants = (string)$zip->getFromName('core/constants.php');
    $setup = (string)$zip->getFromName('setup.php');
    $schema_in_zip = $zip->getFromName('database/schema/snapsmack_canonical.sql');
    $zip->close();
    if (!preg_match("/define\\('SNAPSMACK_VERSION_SHORT',\\s*'([^']*)'\\)/", $constants, $vm) || $vm[1] !== $version) {
        return $no('The package is not stamped with the manifest version.');
    }
    if (!preg_match("/define\\s*\\(\\s*'SETUP_RELEASE_PUBKEY'\\s*,\\s*'([0-9a-fA-F]{64})'\\s*\\)/", $setup, $sm)
        || strtolower($sm[1]) !== $pub) {
        return $no('The package setup.php does not carry the trusted public key, so fresh installs would reject updates.');
    }

    // The canonical schema, published beside the ZIP: it must be the ZIP's own copy, signed.
    $schema = (string)($in['schema'] ?? '');
    if ($schema_in_zip === false || $schema === '' || $schema !== $schema_in_zip) {
        return $no('The canonical schema is not the copy inside the package.');
    }
    if (!sc_signed_verify_hex(hash('sha256', $schema), trim((string)($in['schema_sig'] ?? '')), $pub)) {
        return $no('The canonical schema signature does not verify against the trusted public key.');
    }

    // Bound to the reviewed tag, and never a version already used. A failed
    // GitHub lookup returns '' and is refused here: it never matches a commit.
    $tag = 'v' . $version;
    $tag_commit = strtolower((string)($env['tag_commit'])($tag));
    if ($tag_commit !== $commit) {
        return $no("The package was not built from the published tag {$tag}.");
    }
    if (($env['identifier_used'])($version)) {
        return $no('That version has already been published. Published versions are immutable.');
    }
    return ['ok' => true, 'msg' => 'Verified.', 'manifest' => $manifest, 'version' => $version];
}

/** The marker smack-central/sc-release.php adds to every FEDISTRUCTURE package. */
const SC_SIGNED_FED_MARKER = "<?php\n/** SNAPSMACK FEDISTRUCTURE package marker. */\n"
    . "define('SNAPSMACK_DISTRIBUTION', 'fedistructure');\n"
    . "// ===== SNAPSMACK EOF =====\n";

/**
 * Check the FEDISTRUCTURE package that goes with a verified blog release.
 * Pure: writes nothing.
 *
 * $fed = [zip, manifest_json, fedup]  (path, JSON text, the fedup.php to publish)
 * $blog = the blog manifest sc_signed_check() verified (same version and commit)
 * $env adds: tag_fedup (callable tag => fedup.php at that tag, or '' if it cannot be fetched)
 *
 * @return array{ok:bool, msg:string, manifest?:array}
 */
function sc_signed_fed_check(array $fed, array $blog, array $env): array {
    $no = static fn (string $why): array => ['ok' => false, 'msg' => 'FEDISTRUCTURE: ' . $why];
    $pub = (string)($env['pubkey'] ?? '');
    $m = json_decode((string)($fed['manifest_json'] ?? ''), true);
    if (!is_array($m)) return $no('the manifest is not valid JSON.');
    foreach (['version', 'version_full', 'checksum_sha256', 'signature', 'source_commit', 'signing_pubkey', 'track', 'distribution'] as $field) {
        if (!is_string($m[$field] ?? null)) return $no("the manifest field {$field} is missing or not text.");
    }
    if (!is_int($m['download_size'] ?? null)) return $no('the manifest field download_size is missing or not a whole number.');
    if (!empty($m['test_draft']) || isset($m['status'])) return $no('this is a TEST DRAFT manifest. Build it with --final.');
    if ($m['distribution'] !== 'fedistructure' || $m['track'] !== 'dev') return $no('the manifest is not a FEDISTRUCTURE development release.');
    if ($m['version'] !== $blog['version'] || $m['version_full'] !== $blog['version_full']
        || strtolower($m['source_commit']) !== strtolower($blog['source_commit'])) {
        return $no('the package is not the same version and commit as the blog release.');
    }
    if (strtolower($m['signing_pubkey']) !== $pub) return $no('the package was signed with a different key from the one installs trust.');
    $checksum = strtolower($m['checksum_sha256']);
    $zip_path = (string)($fed['zip'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $checksum) || !is_file($zip_path) || hash_file('sha256', $zip_path) !== $checksum) {
        return $no('the package does not match the checksum in its manifest.');
    }
    if (!sc_signed_verify_hex($checksum, $m['signature'], $pub)) return $no('the package signature does not verify against the trusted public key.');
    if ((int)filesize($zip_path) !== $m['download_size']) return $no('the package size does not match its manifest.');
    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) return $no('the package is not a readable ZIP.');
    $marker = $zip->getFromName('core/fedistructure-package.php');
    $constants = (string)$zip->getFromName('core/constants.php');
    $smackback = json_decode((string)$zip->getFromName('smackback-manifest.json'), true);
    $has_fedup = $zip->locateName('fedup.php') !== false;
    $has_setup = $zip->locateName('setup.php') !== false;
    $zip->close();
    if ($marker !== SC_SIGNED_FED_MARKER) return $no('the package lacks the FEDISTRUCTURE marker.');
    $row = is_array($smackback) ? ($smackback['files']['core/fedistructure-package.php'] ?? null) : null;
    if (!is_array($row) || ($row['hash'] ?? null) !== hash('sha256', SC_SIGNED_FED_MARKER)) return $no('the SMACKBACK manifest does not list the marker.');
    if ($has_fedup) return $no('fedup.php is inside the package; it is published on its own.');
    if ($has_setup) return $no('setup.php is inside the package; FEDISTRUCTURE does not ship it.');
    if (!preg_match("/define\('SNAPSMACK_VERSION_SHORT',\s*'([^']*)'\)/", $constants, $vm) || $vm[1] !== $m['version']) {
        return $no('the package is not stamped with the manifest version.');
    }
    // fedup.php: the file at the published tag, with only its key line set to the trusted key.
    $at_tag = (string)($env['tag_fedup'])('v' . $m['version']);
    $key_re = "/define\s*\(\s*'FEDUP_RELEASE_PUBKEY'\s*,\s*'[0-9a-fA-F]{64}'\s*\)/";
    if ($at_tag === '' || preg_match($key_re, $at_tag) !== 1) return $no('fedup.php could not be fetched from the published tag.');
    $expected = preg_replace($key_re, "define('FEDUP_RELEASE_PUBKEY', '{$pub}')", $at_tag, 1);
    if (!is_string($fed['fedup'] ?? null) || $fed['fedup'] !== $expected) {
        return $no('fedup.php is not the published tag\'s file with the trusted key written in.');
    }
    return ['ok' => true, 'msg' => 'Verified.', 'manifest' => $m];
}

/**
 * Publish the standalone FEDISTRUCTURE bootstrap as a download.
 *
 * The releases folder holds files people fetch, so the bootstrap goes out as
 * fedup.zip with the one file inside, and never as a .php file there. A
 * fedup.php already in the folder is removed; if it cannot be, this fails.
 */
function sc_publish_bootstrap_download(string $dir, string $fedup): bool {
    $dir = rtrim($dir, '/');
    if ($fedup === '' || !is_dir($dir)) return false;
    $tmp = $dir . '/fedup.zip.tmp-' . bin2hex(random_bytes(8));
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::EXCL) !== true) return false;
    $ok = $zip->addFromString('fedup.php', $fedup);
    $ok = $zip->close() && $ok;
    if ($ok && is_file($dir . '/fedup.php')) $ok = @unlink($dir . '/fedup.php');
    if (!$ok || !@rename($tmp, $dir . '/fedup.zip')) {
        @unlink($tmp);
        return false;
    }
    @chmod($dir . '/fedup.zip', 0644);
    return true;
}

/**
 * Check, then publish. Writes the ZIP, the schema and its signature, the
 * ledger entry and latest-dev.json, in that order, only after the check.
 *
 * $form = [released, requires_php, requires_mysql, changelog(list)]
 * $env adds: releases_dir, releases_url, record(callable)
 *
 * @return array{ok:bool, msg:string, log:list<string>, manifest?:array}
 */
function sc_signed_publish_dev(array $in, array $form, array $env): array {
    $log = [];
    $check = sc_signed_check($in, $env);
    if (!$check['ok']) return ['ok' => false, 'msg' => $check['msg'], 'log' => $log];
    $m = $check['manifest'];
    $version = $check['version'];
    $log[] = '→ Verified: checksum, package signature, version stamp, setup.php key, canonical schema signature, tag v' . $version;
    // The FEDISTRUCTURE package, if one came with it, is checked before anything is written.
    $fed = null;
    if (is_array($in['fed'] ?? null)) {
        $fed = sc_signed_fed_check($in['fed'], $m, $env);
        if (!$fed['ok']) return ['ok' => false, 'msg' => $fed['msg'], 'log' => $log];
        // Muse 22129: an existing FEDISTRUCTURE package is refused here, before the
        // blog package is placed or the version recorded, like every other check.
        $fed_existing = rtrim((string)$env['releases_dir'], '/') . '/snapsmack-fedistructure-'
            . preg_replace('/[^a-zA-Z0-9._\-]/', '', $version) . '.zip';
        if (file_exists($fed_existing)) {
            return ['ok' => false, 'msg' => 'FEDISTRUCTURE: ' . basename($fed_existing) . ' already exists in the releases folder. Nothing was written.', 'log' => $log];
        }
        $log[] = '→ Verified FEDISTRUCTURE: checksum, signature, marker, no fedup.php inside, fedup.php = the tag\'s with the trusted key';
    }

    $dir = rtrim((string)$env['releases_dir'], '/');
    $url = rtrim((string)$env['releases_url'], '/');
    $zip_name = 'snapsmack-' . preg_replace('/[^a-zA-Z0-9._\-]/', '', $version) . '.zip';
    $zip_dest = $dir . '/' . $zip_name;
    if (file_exists($zip_dest)) {
        return ['ok' => false, 'msg' => "{$zip_name} already exists in the releases folder.", 'log' => $log];
    }
    if (!@copy((string)$in['zip'], $zip_dest) || hash_file('sha256', $zip_dest) !== $m['checksum_sha256']) {
        @unlink($zip_dest);
        return ['ok' => false, 'msg' => 'Could not place the package in the releases folder.', 'log' => $log];
    }
    $log[] = "→ Package placed: {$zip_name}";
    if (!($env['record'])('dev', $version, 'v' . $version, $m['source_commit'], $m['checksum_sha256'], $m['signature'])) {
        @unlink($zip_dest);
        return ['ok' => false, 'msg' => 'Could not write the immutable release ledger; nothing was published.', 'log' => $log];
    }
    $log[] = '→ Release identifier recorded';
    $sig = strtolower(trim((string)$in['schema_sig']));
    if (file_put_contents($dir . '/snapsmack_canonical.sql', (string)$in['schema']) === false
        || file_put_contents($dir . '/snapsmack_canonical.sql.sig', $sig) === false) {
        return ['ok' => false, 'msg' => "The package is placed and {$version} is recorded as used, but the canonical schema could not be written, so latest-dev.json was NOT changed and installs see nothing new. Recorded versions are permanent: build the next version to publish.", 'log' => $log];
    }
    $log[] = '→ snapsmack_canonical.sql published with its offline signature';
    if ($fed !== null) {
        // As sc_build_fedistructure_release() publishes it: the package, the
        // standalone fedup.zip bootstrap download, then latest-fedistructure-dev.json.
        $fm = $fed['manifest'];
        $fed_name = 'snapsmack-fedistructure-' . preg_replace('/[^a-zA-Z0-9._\-]/', '', $version) . '.zip';
        $fed_dest = $dir . '/' . $fed_name;
        $fed_manifest = ['distribution' => 'fedistructure', 'version' => $version, 'version_full' => $fm['version_full'],
            'codename' => (string)($fm['codename'] ?? ''), 'released' => (string)$form['released'],
            'download_url' => $url . '/' . $fed_name, 'checksum_sha256' => strtolower($fm['checksum_sha256']),
            'signature' => strtolower($fm['signature']), 'signing_pubkey' => (string)$env['pubkey'],
            'changelog' => array_values($form['changelog']), 'requires_php' => (string)$form['requires_php'],
            'requires_mysql' => (string)$form['requires_mysql'], 'download_size' => (int)$fm['download_size'],
            'profiles' => ['photo-challenge', 'daily-photo', 'smackcast'], 'track' => 'dev', 'source_commit' => $m['source_commit']];
        $fed_json = json_encode($fed_manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (file_exists($fed_dest) || !@copy((string)$in['fed']['zip'], $fed_dest)
            || hash_file('sha256', $fed_dest) !== strtolower($fm['checksum_sha256'])
            || !sc_publish_bootstrap_download($dir, (string)$in['fed']['fedup'])
            || !is_string($fed_json) || !sc_write_dev_manifest_atomically($dir . '/latest-fedistructure-dev.json', $fed_json)) {
            return ['ok' => false, 'msg' => "The blog package is placed and {$version} is recorded as used, but the FEDISTRUCTURE package could not be published, so latest-dev.json was NOT changed. Recorded versions are permanent: build the next version to publish.", 'log' => $log];
        }
        $log[] = "→ FEDISTRUCTURE published: {$fed_name}, fedup.zip, latest-fedistructure-dev.json";
    }
    $manifest = [
        'version'              => $version,
        'version_full'         => $m['version_full'],
        'released'             => (string)$form['released'],
        'download_url'         => $url . '/' . $zip_name,
        'checksum_sha256'      => $m['checksum_sha256'],
        'signature'            => strtolower($m['signature']),
        'signing_pubkey'       => (string)$env['pubkey'],
        'changelog'            => array_values($form['changelog']),
        'schema_changes'       => false,
        'requires_php'         => (string)$form['requires_php'],
        'requires_mysql'       => (string)$form['requires_mysql'],
        'download_size'        => (int)$m['download_size'],
        'track'                => 'dev',
        'canonical_schema_url' => $url . '/snapsmack_canonical.sql',
        'canonical_schema_sig' => $url . '/snapsmack_canonical.sql.sig',
        'source_commit'        => $m['source_commit'],
    ];
    $bytes = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($bytes) || !sc_write_dev_manifest_atomically($dir . '/latest-dev.json', $bytes)) {
        return ['ok' => false, 'msg' => "The package and schema are placed and {$version} is recorded as used, but latest-dev.json could not be written, so installs see nothing new. Recorded versions are permanent: build the next version to publish.", 'log' => $log];
    }
    $log[] = '→ latest-dev.json written';
    if ($fed === null) $log[] = '→ NOT DONE by this path: no FEDISTRUCTURE package came with this release, so it was not republished.';
    return ['ok' => true, 'msg' => "Published {$version}, verified against the trusted key.", 'log' => $log, 'manifest' => $manifest];
}
// ===== SNAPSMACK EOF =====
