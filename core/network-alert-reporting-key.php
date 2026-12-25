<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

require_once __DIR__ . '/enrollment-grant.php';

require_once __DIR__ . '/diaglog.php';

/** Keep reporting secrets outside SQL and outside the monitored code tree. */
function nalert_reporting_wrap_key(bool $create = false, bool $legacy = false): ?string {
    if ($legacy) {
        $key = snap_enrollment_key(false);
    } else {
        $dir = $create ? snap_diaglog_ensure_dir() : snap_diaglog_dir();
        if ($dir === '') {
            return null;
        }
        $path = $dir . '/network-alert-key.php';
        if ($create && !is_file($path)) {
            $temporary = $dir . '/network-alert-key-' . bin2hex(random_bytes(8)) . '.php';
            $file = @fopen($temporary, 'xb');
            if (!is_resource($file)) {
                return null;
            }
            try {
                @chmod($temporary, 0600);
                $secret = bin2hex(random_bytes(32));
                $data = "<?php return '{$secret}';\n// ===== SNAPSMACK EOF =====\n";
                $written = fwrite($file, $data);
            } finally {
                fclose($file);
            }
            if ($written !== strlen($data) || !@rename($temporary, $path)) {
                @unlink($temporary);
                return null;
            }
        }
        $contents = @file_get_contents($path);
        $key = is_string($contents) && preg_match("/\\A<\\?php return '([0-9a-f]{64})';\\R/", $contents, $matches)
            ? $matches[1] : '';
    }
    return $key !== '' ? hash_hmac('sha256', 'SnapSmack Network Alert reporting key v1', hex2bin($key), true) : null;
}

function nalert_new_reporting_key(string $siteUrl): string {
    if ($siteUrl === '' || !function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
        throw new RuntimeException('A site address and PHP libsodium are required.');
    }
    $wrapKey = nalert_reporting_wrap_key(true);
    if ($wrapKey === null) {
        throw new RuntimeException('The site could not read or create its enrollment key.');
    }
    $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    try {
        return 'v2:' . base64_encode(
            $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($seed, $siteUrl, $nonce, $wrapKey)
        );
    } finally {
        sodium_memzero($wrapKey);
        sodium_memzero($seed);
    }
}

function nalert_reporting_public_key(string $siteUrl, string $wrapped): ?string {
    $seed = nalert_open_reporting_key($siteUrl, $wrapped);
    if ($seed === null) {
        return null;
    }
    $pair = sodium_crypto_sign_seed_keypair($seed);
    try {
        return bin2hex(sodium_crypto_sign_publickey($pair));
    } finally {
        sodium_memzero($seed);
        sodium_memzero($pair);
    }
}

function nalert_open_reporting_key(string $siteUrl, string $wrapped): ?string {
    if ($siteUrl === '' || $wrapped === '' || !function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
        return null;
    }
    $current = str_starts_with($wrapped, 'v2:');
    $bytes = base64_decode($current ? substr($wrapped, 3) : $wrapped, true);
    $nonceBytes = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    if ($bytes === false || strlen($bytes) !== $nonceBytes + SODIUM_CRYPTO_SIGN_SEEDBYTES
        + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
        return null;
    }
    $wrapKey = nalert_reporting_wrap_key(false, !$current);
    if ($wrapKey === null) {
        return null;
    }
    try {
        $seed = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($bytes, $nonceBytes), $siteUrl, substr($bytes, 0, $nonceBytes), $wrapKey
        );
        return $seed === false ? null : $seed;
    } finally {
        sodium_memzero($wrapKey);
    }
}

/**
 * The Central receipt verifies these exact bytes with the approved public key.
 */
function nalert_report_signature(string $payload, ?string $seed): ?string {
    return nalert_sign_reporting_message("SnapSmack Network Alert report v1\n" . $payload, $seed);
}

function nalert_sign_reporting_message(string $message, ?string $seed): ?string {
    if ($seed === null || strlen($seed) !== 32 || !function_exists('sodium_crypto_sign_seed_keypair')) {
        return null;
    }
    $keypair = sodium_crypto_sign_seed_keypair($seed);
    $secretKey = sodium_crypto_sign_secretkey($keypair);
    try {
        return bin2hex(sodium_crypto_sign_detached($message, $secretKey));
    } finally {
        sodium_memzero($keypair);
        sodium_memzero($secretKey);
    }
}

/** Sign only a domain-separated challenge for the current local address and key. */
function nalert_reporting_proof(string $siteUrl, string $wrapped, string $key, string $nonce, ?string $registrationHash = null): ?string {
    if (!preg_match('/\A[0-9a-f]{64}\z/', $key) || !preg_match('/\A[0-9a-f]{64}\z/', $nonce)) {
        return null;
    }
    $seed = nalert_open_reporting_key($siteUrl, $wrapped);
    if ($seed === null) {
        return null;
    }
    $pair = sodium_crypto_sign_seed_keypair($seed);
    try {
        if (!hash_equals(bin2hex(sodium_crypto_sign_publickey($pair)), $key)) {
            return null;
        }
        $message = $registrationHash === null
            ? "SnapSmack Network Alert enrollment v1\n{$nonce}\n{$key}\n{$siteUrl}"
            : "SnapSmack Network Alert push registration v1\n{$nonce}\n{$key}\n{$siteUrl}\n{$registrationHash}";
        return nalert_sign_reporting_message($message, $seed);
    } finally {
        sodium_memzero($seed);
        sodium_memzero($pair);
    }
}

// ===== SNAPSMACK EOF =====
