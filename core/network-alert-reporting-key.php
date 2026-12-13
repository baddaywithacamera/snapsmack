<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

require_once __DIR__ . '/enrollment-grant.php';

/** The per-install enrollment secret remains outside the database and SQL exports. */
function nalert_reporting_wrap_key(bool $create = false): ?string {
    $key = snap_enrollment_key($create);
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
        return base64_encode(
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
    $bytes = base64_decode($wrapped, true);
    $nonceBytes = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    if ($bytes === false || strlen($bytes) !== $nonceBytes + SODIUM_CRYPTO_SIGN_SEEDBYTES
        + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
        return null;
    }
    $wrapKey = nalert_reporting_wrap_key();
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
    if ($seed === null || strlen($seed) !== 32 || !function_exists('sodium_crypto_sign_seed_keypair')) {
        return null;
    }
    $keypair = sodium_crypto_sign_seed_keypair($seed);
    $secretKey = sodium_crypto_sign_secretkey($keypair);
    try {
        return bin2hex(sodium_crypto_sign_detached("SnapSmack Network Alert report v1\n" . $payload, $secretKey));
    } finally {
        sodium_memzero($keypair);
        sodium_memzero($secretKey);
    }
}

// ===== SNAPSMACK EOF =====
