<?php
/**
 * SNAPSMACK - VAX one-time token check.
 *
 * A payload carries its one-time token in one of two forms:
 *
 *   VAX-TOKEN-HASH: {64 hex}  SHA-256 of the token.
 *   VAX-TOKEN: {hex}           The token itself.
 *
 * Both are accepted. When both are present the hash decides. A wrong token is
 * refused the same way in either form.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

declare(strict_types=1);

/**
 * Does the token posted to the site match the payload's? $headers is the
 * parsed payload header (keys without the VAX- prefix), $token the posted one.
 */
function vax_token_matches(array $headers, string $token): bool
{
    if ($token === '') return false;
    $hash = strtolower(trim((string)($headers['TOKEN-HASH'] ?? '')));
    if ($hash !== '') {
        return preg_match('/^[a-f0-9]{64}$/', $hash) === 1
            && hash_equals($hash, hash('sha256', $token));
    }
    $plain = (string)($headers['TOKEN'] ?? '');
    return $plain !== '' && hash_equals($plain, $token);
}

// ===== SNAPSMACK EOF =====
