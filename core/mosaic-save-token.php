<?php
/**
 * SNAPSMACK - Mosaic save token (SS-1795)
 *
 * A NEW mosaic's save can reach the database and its reply still be lost on
 * the way back (Codex 13023: PHP answered 200 with row 1, Chromium lost the
 * response, the editor sent id 0 again and MariaDB held rows 1 and 2). The
 * editor sends one save_token per new mosaic; the admin session remembers
 * which row each token created, so a retry with the same token updates that
 * row instead of inserting another.
 *
 * The session map is capped at the 50 most recent tokens.
 */

/** A token is 16-64 ASCII letters and digits; anything else is ignored. */
function snapsmack_mosaic_save_token_clean($token): string
{
    $token = is_string($token) ? $token : '';
    return preg_match('/^[A-Za-z0-9]{16,64}$/', $token) ? $token : '';
}

/**
 * The id of the mosaic this token already created in this session, if that
 * row still exists; 0 otherwise.
 */
function snapsmack_mosaic_save_token_target(PDO $pdo, array $session, string $token): int
{
    if ($token === '') return 0;
    $known = (int)($session['snapsmack_mosaic_save_tokens'][$token] ?? 0);
    if ($known <= 0) return 0;
    $still = $pdo->prepare('SELECT id FROM snap_mosaics WHERE id = ?');
    $still->execute([$known]);
    return (int)$still->fetchColumn() === $known ? $known : 0;
}

/** Record that this token created this mosaic id. */
function snapsmack_mosaic_save_token_remember(array &$session, string $token, int $id): void
{
    if ($token === '' || $id <= 0) return;
    $tokens = (array)($session['snapsmack_mosaic_save_tokens'] ?? []);
    unset($tokens[$token]);
    $tokens[$token] = $id;
    $session['snapsmack_mosaic_save_tokens'] = array_slice($tokens, -50, null, true);
}
// ===== SNAPSMACK EOF =====
