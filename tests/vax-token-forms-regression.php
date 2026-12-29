<?php
declare(strict_types=1);
/**
 * VAX token forms: a payload may carry its one-time token or a SHA-256 hash
 * of it, and a site accepts either.
 *
 * Runs core/smack-vax.php's own payload-header parsing (the lines between its
 * "Parse payload header" and "Validate pkg match" sections, executed as they
 * are) on real payload text, then core/vax-token.php's check, as the site
 * does. Nothing is fetched, signed or applied.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
require_once $root . '/core/vax-token.php';

echo "VAX token as a hash or plain, read the way a site reads it\n\n";
$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};

// The site's own header parse, taken from core/smack-vax.php and run unchanged.
$src = (string)file_get_contents($root . '/core/smack-vax.php');
$from = strpos($src, '// ── Parse payload header');
$to = $from === false ? false : strpos($src, '$payload_pkg', $from);
$parse = ($from !== false && $to !== false) ? substr($src, $from, $to - $from) : '';
$check('control: the site\'s header parse was found in core/smack-vax.php',
    $parse !== '' && str_contains($parse, 'foreach ($lines as $line)'));
$siteHeaders = static function (string $payload_raw) use ($parse): array {
    eval($parse);
    return $headers;
};
$check('control: the site\'s token check calls vax_token_matches()',
    str_contains($src, 'if (!vax_token_matches($headers, $token))'));

$token = bin2hex(random_bytes(32));
$other = bin2hex(random_bytes(32));
$sql = "UPDATE snap_settings SET setting_val = '1' WHERE setting_key = 'x';";
$payload = static fn (array $lines): string => implode("\n", $lines) . "\n----\n" . $sql . "\n";

// 1. The plain token.
$h = $siteHeaders($payload(['VAX-PKG: fix-one', "VAX-TOKEN: {$token}", 'VAX-EXPIRES: 0']));
$check('a plain-token payload applies with its token', vax_token_matches($h, $token));
$check('a plain-token payload refuses a wrong token, as before', !vax_token_matches($h, $other));

// 2. The hash form.
$hp = $payload(['VAX-PKG: fix-two', 'VAX-TOKEN-HASH: ' . hash('sha256', $token), 'VAX-EXPIRES: 0']);
$check('a hash-form payload carries the hash, not the token', !str_contains($hp, $token));
$h = $siteHeaders($hp);
$check('the site\'s parse reads VAX-TOKEN-HASH', ($h['TOKEN-HASH'] ?? '') === hash('sha256', $token), json_encode($h));
$check('a hash-form payload applies with its token', vax_token_matches($h, $token));
$check('a hash-form payload refuses a wrong token', !vax_token_matches($h, $other));
$check('a hash-form payload refuses the hash itself posted as the token', !vax_token_matches($h, hash('sha256', $token)));
$h = $siteHeaders($payload(['VAX-PKG: fix-two', 'VAX-TOKEN-HASH: ' . strtoupper(hash('sha256', $token))]));
$check('an upper-case hash is read the same', vax_token_matches($h, $token));

// 3. Both present: the hash decides.
$h = $siteHeaders($payload(['VAX-PKG: p', "VAX-TOKEN: {$other}", 'VAX-TOKEN-HASH: ' . hash('sha256', $token)]));
$check('with both present the hash decides: the hashed token applies', vax_token_matches($h, $token));
$check('with both present the hash decides: the plain token beside it does not', !vax_token_matches($h, $other));

// 4. Malformed or missing.
$h = $siteHeaders($payload(['VAX-PKG: p', 'VAX-TOKEN-HASH: not-a-hash']));
$check('a malformed hash refuses every token', !vax_token_matches($h, $token) && !vax_token_matches($h, 'not-a-hash'));
$h = $siteHeaders($payload(['VAX-PKG: p']));
$check('a payload with no token at all refuses every token', !vax_token_matches($h, $token));
$check('an empty posted token is refused', !vax_token_matches(['TOKEN' => ''], '') && !vax_token_matches(['TOKEN-HASH' => hash('sha256', '')], ''));

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
