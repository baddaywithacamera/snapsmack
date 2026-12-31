<?php
// SNAPSMACK_EOF_HEADER: keep the canonical EOF marker as the final line.
// SS-1594: a manually uploaded core ZIP is always checked against a signed
// release record (cached, or fetched now) and refused when there is none.
//
// Runs the PRODUCTION functions, extracted from core/updater.php, against a
// throwaway Ed25519 key standing in for the pinned release key, then checks the
// upload form calls them before it backs up or extracts anything.
$root = dirname(__DIR__);
$fail = 0;
$pass = 0;
$check = function (bool $ok, string $label) use (&$fail, &$pass): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
};

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "FAIL sodium extension needed to run this test\n");
    exit(1);
}

$source = file_get_contents($root . '/core/updater.php');
$take = function (string $name) use ($source): string {
    if (!preg_match('/function ' . preg_quote($name, '/') . '\(.*?\n\}/s', $source, $m)) {
        fwrite(STDERR, "FAIL cannot extract production {$name}\n");
        exit(1);
    }
    return $m[0];
};

// The test key stands in for the pinned release key.
$kp  = sodium_crypto_sign_keypair();
$sk  = sodium_crypto_sign_secretkey($kp);
$pk  = bin2hex(sodium_crypto_sign_publickey($kp));
define('SNAPSMACK_SIGNING_ENFORCED', true);
eval('function updater_release_pubkey(): string { return ' . var_export($pk, true) . '; }');
foreach (['updater_verify_checksum', 'updater_verify_signature', 'updater_verify_package',
          'updater_manual_upload_expectation'] as $fn) {
    eval($take($fn));
}

$scratch = sys_get_temp_dir() . '/ss1594-' . bin2hex(random_bytes(6));
mkdir($scratch);
$zip = $scratch . '/package.zip';
file_put_contents($zip, 'PK' . random_bytes(256));
$sum = hash_file('sha256', $zip);
$sig = bin2hex(sodium_crypto_sign_detached($sum, $sk));
$record = ['version' => '0.7.2000D', 'version_full' => 'Alpha 0.7.2000D', 'codename' => 'Test',
           'checksum_sha256' => $sum, 'signature' => $sig];

$no_network = function () { return ['error' => 'Could not reach the update server.']; };
$fetched = 0;
$live = function () use ($record, &$fetched) { $fetched++; return $record; };

try {
    // 1. Cached record with checksum and signature is used, without a fetch.
    $fetched = 0;
    $e = updater_manual_upload_expectation($record, $live);
    $check(($e['checksum'] ?? '') === $sum && ($e['source'] ?? '') === 'cached release record', 'cached signed record is used');
    $check($fetched === 0, 'cached signed record needs no fetch');
    $check(updater_verify_package($zip, $e['checksum'], $e['signature']), 'genuine package passes against the cached record');

    // 2. THE HOLE: after an update the cache holds no record. It is now fetched.
    $fetched = 0;
    $e = updater_manual_upload_expectation(null, $live);
    $check($fetched === 1 && ($e['source'] ?? '') === 'release server', 'empty cache fetches the signed release record');
    $check(updater_verify_package($zip, $e['checksum'], $e['signature']), 'genuine package passes against the fetched record');
    $check(($e['codename'] ?? '') === 'Test' && ($e['version'] ?? '') === '0.7.2000D', 'version and codename come from the record used');

    // 3. A tampered package fails against the fetched record.
    $bad = $scratch . '/tampered.zip';
    file_put_contents($bad, file_get_contents($zip) . 'x');
    $err = '';
    $check(!updater_verify_package($bad, $e['checksum'], $e['signature'], $err), 'tampered package is refused');
    $check(str_contains($err, 'checksum'), 'refusal names the checksum');

    // 4. A package signed with a different key fails.
    $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    $forged = bin2hex(sodium_crypto_sign_detached($sum, $other));
    $check(!updater_verify_package($zip, $sum, $forged), 'signature from another key is refused');

    // 5. No record anywhere: refused, in plain words, nothing to verify against.
    $e = updater_manual_upload_expectation(null, $no_network);
    $check(isset($e['error']) && !isset($e['checksum']), 'no record and no network is refused');
    $check(str_contains($e['error'] ?? '', 'nothing was installed') && str_contains($e['error'] ?? '', 'Check for updates'),
        'refusal says nothing was installed and what to do');

    // 6. A record with a checksum but no signature is not enough.
    $unsigned = $record; $unsigned['signature'] = '';
    $e = updater_manual_upload_expectation($unsigned, function () use ($unsigned) { return $unsigned; });
    $check(isset($e['error']), 'checksum without a signature is refused');

    // 7. A malformed checksum is not accepted as a record.
    $junk = $record; $junk['checksum_sha256'] = 'abc';
    $e = updater_manual_upload_expectation($junk, $no_network);
    $check(isset($e['error']), 'malformed checksum is refused');

    // 8. A fetcher that throws is a refusal, not a crash.
    $e = updater_manual_upload_expectation(null, function () { throw new RuntimeException('boom'); });
    $check(isset($e['error']), 'fetch failure is a refusal');

    // 9. Stale cache without a signature falls through to the live record.
    $fetched = 0;
    $e = updater_manual_upload_expectation(['version' => '0.7.1', 'checksum_sha256' => $sum], $live);
    $check($fetched === 1 && ($e['source'] ?? '') === 'release server', 'unsigned cached record falls through to the live record');
} finally {
    foreach (glob($scratch . '/*') ?: [] as $f) @unlink($f);
    @rmdir($scratch);
}

// 10. The upload form is wired to it, before any backup or extraction.
$page = file_get_contents($root . '/smack-update.php');
$start = strpos($page, "if (\$action === 'upload_zip'");
$block = $start === false ? '' : substr($page, $start, 6000);
$call = strpos($block, 'updater_manual_upload_expectation(');
$backup = strpos($block, 'updater_create_backup(');
$extract = strpos($block, 'updater_extract(');
$check($call !== false, 'manual upload calls the expectation check');
$check($call !== false && $backup !== false && $call < $backup, 'check runs before the backup');
$check($call !== false && $extract !== false && $call < $extract, 'check runs before extraction');
$check(strpos($block, 'updater_fetch_release_info(true)') !== false, 'upload fetches the release record when the cache has none');
$skipped = 'Verification ' . 'skipped';
$check(strpos($page, $skipped) === false, 'the skip branch is gone');
$check(preg_match('/if \(isset\(\$expected\[\'error\'\]\)\) \{\s*\$verified\s*=\s*false;/', $block) === 1,
    'a missing record sets verified false');

echo $fail === 0
    ? "PASS: a manual core upload is always checked against a signed release ({$pass} checks)\n"
    : "FAIL: {$fail} of " . ($pass + $fail) . " checks failed\n";
exit($fail === 0 ? 0 : 1);
// ===== SNAPSMACK EOF =====
