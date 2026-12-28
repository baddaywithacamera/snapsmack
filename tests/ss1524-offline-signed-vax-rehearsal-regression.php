<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1524 VAX rehearsal, THROWAWAY key only.
 *
 *   1. tools/protect-the-package/ptp_vax.sign_payload() - the offline VAX
 *      signer - builds and signs a payload with a throwaway release key.
 *   2. It is byte for byte what smack-central's vax_build_payload() writes.
 *   3. smack-central/sc-vax-signed.php accepts it against the trusted key.
 *   4. A site's own check (core/smack-vax.php: the signature over the raw
 *      payload, then the header parse, pkg and token) accepts it.
 *   5. Each way an upload can be wrong is refused.
 *
 * NOT covered: the VAX Generator page over HTTP, a real site applying SQL.
 */

$root = dirname(__DIR__);
echo "SS-1524: offline-signed VAX rehearsal (throwaway key)\n\n";
$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$python = null;
foreach (array_filter(array_merge([(string)getenv('SNAPSMACK_TOOL_PYTHON')],
    PHP_OS_FAMILY === 'Windows' ? [getenv('LOCALAPPDATA') . '\\Programs\\Python\\Python310\\python.exe', 'py', 'python'] : ['python3', 'python'])) as $c) {
    $o = []; $code = 1;
    exec(escapeshellarg($c) . ' -c "import nacl.signing" 2>&1', $o, $code);
    if ($code === 0) { $python = $c; break; }
}
if ($python === null) { fwrite(STDERR, "FAIL: no Python with PyNaCl. Set SNAPSMACK_TOOL_PYTHON. This test does not skip.\n"); exit(1); }
require_once $root . '/smack-central/sc-vax-signed.php';

$kp = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($kp);
$pub = sodium_bin2hex(sodium_crypto_sign_publickey($kp));
$other = sodium_crypto_sign_keypair();
$sql = "ALTER TABLE snap_posts ADD COLUMN IF NOT EXISTS sort_order INT NOT NULL DEFAULT 0;\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1524vax-' . bin2hex(random_bytes(4));
mkdir($work, 0777, true);
$driver = "$work/vax.py";
file_put_contents($driver, <<<'PY'
import sys, json
sys.path.insert(0, sys.argv[1])
import ptp_vax
c = json.loads(sys.argv[2])
payload, sig, token = ptp_vax.sign_payload(bytes.fromhex(c["secret"]), c["pub"], c["pkg"], c["sql"], c["expires"], now=c["now"])
open(c["dir"] + "/p.vax", "wb").write(payload)
open(c["dir"] + "/p.vax.sig", "w", encoding="ascii").write(sig)
print(json.dumps({"token": token}))
for bad in ({"pkg": "../x"}, {"sql": "   "}, {"expires": c["now"] - 1}, {"pub": "0" * 64}):
    args = dict(pkg=c["pkg"], sql=c["sql"], expires=c["expires"], pub=c["pub"]); args.update(bad)
    try:
        ptp_vax.sign_payload(bytes.fromhex(c["secret"]), args["pub"], args["pkg"], args["sql"], args["expires"], now=c["now"])
        print("ACCEPTED " + json.dumps(bad))
    except ValueError:
        print("refused " + list(bad)[0])
PY);
$now = 1798500000;
$expires = $now + 86400;
$p = proc_open([$python, '-I', $driver, "$root/tools/protect-the-package", json_encode([
    'secret' => sodium_bin2hex($secret), 'pub' => $pub, 'pkg' => 'fix-sort-order', 'sql' => $sql,
    'expires' => $expires, 'now' => $now, 'dir' => $work])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($p);
$lines = array_values(array_filter(array_map('trim', explode("\n", (string)$out))));
$token = (string)(json_decode($lines[0] ?? '', true)['token'] ?? '');
$payload = (string)@file_get_contents("$work/p.vax");
$sig = (string)@file_get_contents("$work/p.vax.sig");
$check('the offline VAX signer built and signed a payload', $code === 0 && $payload !== '' && preg_match('/^[0-9a-f]{64}$/', $token) === 1,
    trim($err . ' ' . $out));
$check('it refuses what the VAX Generator refuses: bad pkg, empty SQL, past expiry, a key that is not the stick\'s',
    count(array_filter($lines, static fn ($l) => str_starts_with($l, 'refused '))) === 4
    && !array_filter($lines, static fn ($l) => str_starts_with($l, 'ACCEPTED')), implode(' | ', $lines));
$check('the payload is byte for byte vax_build_payload()\'s', $payload === vax_build_payload('fix-sort-order', $token, $expires, trim($sql)));

$none = static fn (string $pkg): bool => false;
$r = sc_vax_signed_check($payload, $sig, $pub, $now, $none);
$check('Central verifies it against the trusted key and reads pkg, token and expiry',
    $r['ok'] && $r['pkg'] === 'fix-sort-order' && $r['token'] === $token && $r['expires'] === $expires, $r['msg']);

// A site's own check, as core/smack-vax.php makes it.
$valid = sodium_crypto_sign_verify_detached(sodium_hex2bin(trim($sig)), $payload, sodium_hex2bin($pub));
$headers = []; $sqlLines = []; $inSql = false;
foreach (explode("\n", str_replace("\r\n", "\n", $payload)) as $line) {
    if ($inSql) { $sqlLines[] = $line; continue; }
    if (rtrim($line) === '----') { $inSql = true; continue; }
    if (preg_match('/^VAX-([A-Z-]+):\s*(.+)$/', rtrim($line), $m)) $headers[$m[1]] = trim($m[2]);
}
$check('a site would accept it: signature, pkg, token, expiry and SQL as smack-vax.php reads them',
    $valid && ($headers['PKG'] ?? '') === 'fix-sort-order' && hash_equals($headers['TOKEN'] ?? '', $token)
    && (int)($headers['EXPIRES'] ?? 0) === $expires && trim(implode("\n", $sqlLines)) === trim($sql));

$otherSig = sodium_bin2hex(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($other)));
$changed = str_replace('sort_order', 'sort_ordr', $payload);
$loose = str_replace("VAX-EXPIRES: {$expires}\n", "VAX-EXPIRES:  {$expires}\n", $payload);
$resignedLoose = sodium_bin2hex(sodium_crypto_sign_detached($loose, $secret));
$extraHeader = str_replace("----\n", "VAX-NOTE: x\n----\n", $payload);
$resignedExtra = sodium_bin2hex(sodium_crypto_sign_detached($extraHeader, $secret));
$expiredPayload = vax_build_payload('old-one', $token, $now - 10, trim($sql));
$expiredSig = sodium_bin2hex(sodium_crypto_sign_detached($expiredPayload, $secret));
$cases = [
    'signed by a key installs do not trust'                 => [$payload, $otherSig, $none, 'does not verify'],
    'a payload changed after signing'                       => [$changed, $sig, $none, 'does not verify'],
    'a header that is not the generator\'s exact format, re-signed' => [$loose, $resignedLoose, $none, 'format'],
    'an extra header line, re-signed'                       => [$extraHeader, $resignedExtra, $none, 'format'],
    'an already expired payload'                            => [$expiredPayload, $expiredSig, $none, 'expired'],
    'a pkg code that is already published'                  => [$payload, $sig, static fn (string $p): bool => true, 'already exists'],
    'a signature file that is not hex'                      => [$payload, 'not-a-signature', $none, '128-character'],
];
foreach ($cases as $label => [$pl, $sg, $exists, $needle]) {
    $r = sc_vax_signed_check($pl, $sg, $pub, $now, $exists);
    $check("refused: {$label}", $r['ok'] === false && str_contains($r['msg'], $needle), $r['msg']);
}

foreach (glob("$work/*") ?: [] as $f) @unlink($f);
@rmdir($work);
echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
