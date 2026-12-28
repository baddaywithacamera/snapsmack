<?php
/**
 * SMACK CENTRAL - check a VAX payload that was signed OFF this server
 *
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be: // ===== SNAPSMACK EOF =====
 *
 * SS-1524. tools/protect-the-package/ptp_vax.py signs a VAX payload on the
 * owner's offline machine. This is the online half of the VAX Generator's
 * "Upload a signed payload": it signs nothing. It checks the signature
 * against the public key installs trust (core/release-pubkey.php), the same
 * check core/smack-vax.php makes on a site, and requires the payload to be
 * exactly what vax_build_payload() would have written for its own header
 * values, so nothing but that shape is ever published.
 */

/** The VAX Generator's payload text (moved here unchanged from sc-vax.php). */
function vax_build_payload(string $pkg, string $token, int $expires, string $sql): string {
    $expires_str = $expires > 0 ? (string)$expires : '0';
    return "VAX-PKG: {$pkg}\n"
         . "VAX-TOKEN: {$token}\n"
         . "VAX-EXPIRES: {$expires_str}\n"
         . "----\n"
         . rtrim($sql) . "\n";
}

/**
 * @param callable $exists pkg => bool, whether {pkg}.vax is already published
 * @return array{ok:bool, msg:string, pkg?:string, token?:string, expires?:int}
 */
function sc_vax_signed_check(string $payload, string $sig_hex, string $pubkey, int $now, callable $exists): array {
    $no = static fn (string $why): array => ['ok' => false, 'msg' => $why];
    $sig_hex = strtolower(trim($sig_hex));
    if (!preg_match('/^[0-9a-f]{64}$/', $pubkey)) return $no('core/release-pubkey.php does not hold a valid public key, so nothing can be verified.');
    if (!preg_match('/^[0-9a-f]{128}$/', $sig_hex)) return $no('The signature file is not a 128-character hex signature.');
    try {
        $valid = sodium_crypto_sign_verify_detached(sodium_hex2bin($sig_hex), $payload, sodium_hex2bin($pubkey));
    } catch (Throwable $e) {
        $valid = false;
    }
    if (!$valid) return $no('The payload signature does not verify against the trusted public key.');
    if (!preg_match('/\AVAX-PKG: ([a-zA-Z0-9_-]{1,64})\nVAX-TOKEN: ([0-9a-f]{64})\nVAX-EXPIRES: (0|[1-9][0-9]{0,11})\n----\n(.*)\z/s', $payload, $m)) {
        return $no('The payload header is not in the VAX Generator\'s format.');
    }
    [, $pkg, $token, $expires_str, $sql] = $m;
    $expires = (int)$expires_str;
    $rebuilt = vax_build_payload($pkg, $token, $expires, $sql);
    if (trim($sql) === '' || $rebuilt !== $payload) return $no('The payload is not exactly what the VAX Generator writes for its own header.');
    if ($expires > 0 && $expires <= $now) return $no('The payload has already expired.');
    if ($exists($pkg)) return $no("Payload {$pkg} already exists. Choose a different pkg code or delete the existing one first.");
    return ['ok' => true, 'msg' => 'Verified.', 'pkg' => $pkg, 'token' => $token, 'expires' => $expires];
}
// ===== SNAPSMACK EOF =====
