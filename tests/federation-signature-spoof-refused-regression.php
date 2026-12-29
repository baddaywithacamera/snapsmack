<?php
/**
 * SNAPSMACK — a signed inbox request cannot speak for an actor it does not own
 * (SS-2205).
 *
 * The live inbox (fediverse.php -> sv_verify_signature -> sv_handle_inbox) is
 * the one both federation services run. This test holds it to the binding
 * SECAUDIT 047 added, with REAL RSA keys and the REAL core functions lifted out
 * of core/fediverse.php. Only the network fetch of an actor document and the
 * inbox log are stand-ins: the fetch serves the actor documents this test
 * writes, which is how an attacker controls them in the real world.
 *
 * Every refusal is paired with a control that the same request, made honestly,
 * is accepted -- so a refusal cannot pass because everything is refused.
 *
 * openssl is required; like the RFC-9421 test this one never skips.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);

if (!function_exists('openssl_pkey_new') || !function_exists('openssl_sign')) {
    fwrite(STDERR, "FAIL: signature spoof regression: openssl is not loaded. This test does not skip.\n");
    exit(1);
}
$cnf = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
if (getenv('OPENSSL_CONF') === false && is_file($cnf)) {
    putenv('OPENSSL_CONF=' . $cnf);
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}

$failures = [];
$checks   = 0;
$ok = static function (bool $cond, string $label) use (&$failures, &$checks): void {
    $checks++;
    if ($cond) { echo "  PASS  {$label}\n"; return; }
    echo "  FAIL  {$label}\n";
    $failures[] = $label;
};

// ── stand-ins: the network and the log ──────────────────────────────────────
// The actor documents a remote server would serve, keyed by URL.
$GLOBALS['spoof_docs'] = [];
function sv_fetch_ap(string $url, ?array $settings = null): ?array {
    return $GLOBALS['spoof_docs'][$url] ?? null;
}
function sv_last_fetch_error(?string $set = null): string { return ''; }
$GLOBALS['spoof_log'] = [];
function sv_inbox_log(PDO $pdo, string $t, string $a, ?string $o, string $m): void {
    $GLOBALS['spoof_log'][] = $m;
}

// ── the REAL core functions ─────────────────────────────────────────────────
$source = (string)file_get_contents($root . '/core/fediverse.php');
foreach ([
    'sv_request_header', 'sv_last_sig_reject', 'sv_sig_shape', 'sv_parse_signature_header',
    'sv_9421_parse_input', 'sv_9421_parse_signature', 'sv_9421_build_base', 'sv_9421_verify_core',
    'sv_verify_signature_9421', 'sv_verify_signature', 'sv_verify_forwarded_create',
    'sv_is_direct', 'sv_reply_is_public', 'sv_activity_object_uri', 'sv_handle_inbox',
] as $name) {
    $start = strpos($source, 'function ' . $name . '(');
    if ($start === false) { fwrite(STDERR, "FAIL: missing {$name} in core/fediverse.php\n"); exit(1); }
    $end  = strpos($source, "\nfunction ", $start + 1);
    $body = $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
    eval(substr($body, 0, strrpos($body, "\n}") + 2));
}

// ── keys and actor documents ────────────────────────────────────────────────
$new_key = static function (): array {
    $kp = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($kp === false) {
        fwrite(STDERR, "FAIL: openssl could not make a key (no openssl.cnf?). This test does not skip.\n");
        exit(1);
    }
    openssl_pkey_export($kp, $priv);
    return [$priv, openssl_pkey_get_details($kp)['key']];
};
[$alice_priv, $alice_pem]     = $new_key();
[$mallory_priv, $mallory_pem] = $new_key();

$alice   = 'https://good.example/users/alice';
$mallory = 'https://good.example/users/mallory';
$evil    = 'https://evil.example/actor';

$doc = static function (string $id, string $pem, ?string $key_id = null, ?string $owner = null): array {
    return [
        'id'        => $id,
        'type'      => 'Person',
        'inbox'     => $id . '/inbox',
        'publicKey' => ['id' => $key_id ?? ($id . '#main-key'), 'owner' => $owner ?? $id, 'publicKeyPem' => $pem],
    ];
};
$GLOBALS['spoof_docs'][$alice]   = $doc($alice, $alice_pem);
$GLOBALS['spoof_docs'][$mallory] = $doc($mallory, $mallory_pem);
// The forgery SECAUDIT 047 blocks: served from the attacker's host, claiming
// to be alice, carrying the attacker's own key.
$GLOBALS['spoof_docs'][$evil] = $doc($alice, $mallory_pem, $evil . '#main-key');

$host = 'photofri.day';
$uri  = '/ap/inbox';

// ── draft-cavage request builder (what most instances send) ─────────────────
$cavage = static function (string $body, string $keyid, string $priv, array $opt = []) use ($host, $uri): void {
    $date   = $opt['date'] ?? gmdate('D, d M Y H:i:s \G\M\T');
    $digest = 'SHA-256=' . base64_encode(hash('sha256', $opt['digest_body'] ?? $body, true));
    $names  = $opt['headers'] ?? ['(request-target)', 'host', 'date', 'digest'];
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => $host, 'REQUEST_URI' => $uri];
    if (!($opt['no_date'] ?? false))   $_SERVER['HTTP_DATE']   = $date;
    if (!($opt['no_digest'] ?? false)) $_SERVER['HTTP_DIGEST'] = $digest;
    $lines = [];
    foreach ($names as $n) {
        if ($n === '(request-target)') { $lines[] = '(request-target): post ' . $uri; continue; }
        if ($n === 'host')   { $lines[] = 'host: ' . $host; continue; }
        if ($n === 'date')   { $lines[] = 'date: ' . $date; continue; }
        if ($n === 'digest') { $lines[] = 'digest: ' . $digest; continue; }
    }
    openssl_sign(implode("\n", $lines), $sig, $priv, OPENSSL_ALGO_SHA256);
    $_SERVER['HTTP_SIGNATURE'] = 'keyId="' . $keyid . '",algorithm="rsa-sha256",headers="'
        . implode(' ', $names) . '",signature="' . base64_encode($sig) . '"';
};

// ── RFC-9421 request builder (what newer Mastodon and Pixelfed send) ────────
$rfc9421 = static function (string $body, string $keyid, string $priv) use ($host, $uri): void {
    $cd      = 'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':';
    $sparams = '("@method" "@target-uri" "content-digest");created=' . time() . ';keyid="' . $keyid . '"';
    $base    = implode("\n", [
        '"@method": POST',
        '"@target-uri": https://' . $host . $uri,
        '"content-digest": ' . $cd,
        '"@signature-params": ' . $sparams,
    ]);
    openssl_sign($base, $sig, $priv, OPENSSL_ALGO_SHA256);
    $_SERVER = [
        'REQUEST_METHOD'        => 'POST',
        'HTTP_HOST'             => $host,
        'REQUEST_URI'           => $uri,
        'HTTP_SIGNATURE_INPUT'  => 'sig1=' . $sparams,
        'HTTP_SIGNATURE'        => 'sig1=:' . base64_encode($sig) . ':',
        'HTTP_CONTENT_DIGEST'   => $cd,
    ];
};

$verified_as = static function (?array $actor): string {
    return $actor === null ? 'refused' : (string)($actor['id'] ?? '?');
};
$why = static fn(): string => sv_last_sig_reject();

echo "SS-2205: a signed inbox request cannot speak for an actor it does not own\n";
echo "  real core verifier and inbox handler, real RSA keys\n\n";

$body = '{"type":"Delete","actor":"' . $alice . '","object":"' . $alice . '"}';

// 1. draft-cavage
$cavage($body, $alice . '#main-key', $alice_priv);
$ok($verified_as(sv_verify_signature($body)) === $alice,
    'control: alice signing with her own key is verified as alice');

$cavage($body, $evil . '#main-key', $mallory_priv);
$r = sv_verify_signature($body);
$ok($r === null && str_contains($why(), 'origin'),
    'a document on another host claiming to be alice, with the attacker\'s key, is refused (got: ' . $verified_as($r) . ' / ' . $why() . ')');

$GLOBALS['spoof_docs']['https://good.example/users/keyswap'] = $doc('https://good.example/users/keyswap', $mallory_pem, 'https://good.example/users/other#main-key');
$cavage($body, 'https://good.example/users/keyswap#main-key', $mallory_priv);
$r = sv_verify_signature($body);
$ok($r === null && str_contains($why(), 'publicKey.id'),
    'an actor whose declared key id is not the key that signed is refused (got: ' . $why() . ')');

$GLOBALS['spoof_docs']['https://good.example/users/ownerswap'] = $doc('https://good.example/users/ownerswap', $mallory_pem, null, $alice);
$cavage($body, 'https://good.example/users/ownerswap#main-key', $mallory_priv);
$r = sv_verify_signature($body);
$ok($r === null && str_contains($why(), 'owner'),
    'a key whose owner is a different actor is refused (got: ' . $why() . ')');

$cavage($body, $alice . '#main-key', $alice_priv, ['no_digest' => true]);
$ok(sv_verify_signature($body) === null && str_contains($why(), 'Digest'),
    'a request with no Digest header is refused (got: ' . $why() . ')');

$cavage($body, $alice . '#main-key', $alice_priv, ['digest_body' => $body . 'x']);
$ok(sv_verify_signature($body) === null && str_contains($why(), 'digest mismatch'),
    'a Digest that does not match the body is refused (got: ' . $why() . ')');

$cavage($body, $alice . '#main-key', $alice_priv, ['no_date' => true]);
$ok(sv_verify_signature($body) === null && str_contains($why(), 'Date'),
    'a request with no Date header is refused (got: ' . $why() . ')');

$cavage($body, $alice . '#main-key', $alice_priv, ['date' => gmdate('D, d M Y H:i:s \G\M\T', time() - 7200)]);
$ok(sv_verify_signature($body) === null && str_contains($why(), 'Date'),
    'a Date two hours old is refused (got: ' . $why() . ')');

$cavage($body, $alice . '#main-key', $alice_priv, ['headers' => ['(request-target)', 'host', 'digest']]);
$ok(sv_verify_signature($body) === null && str_contains($why(), 'signed headers'),
    'a signature that does not cover the Date is refused (got: ' . $why() . ')');

// 2. RFC-9421
$rfc9421($body, $alice . '#main-key', $alice_priv);
$ok($verified_as(sv_verify_signature($body)) === $alice,
    'control: an RFC-9421 request from alice with her own key is verified as alice (got: ' . $why() . ')');

$rfc9421($body, $evil . '#main-key', $mallory_priv);
$r = sv_verify_signature($body);
$ok($r === null && str_contains($why(), 'origin'),
    'RFC-9421: a document on another host claiming to be alice is refused (got: ' . $verified_as($r) . ' / ' . $why() . ')');

$rfc9421($body, 'https://good.example/users/keyswap#main-key', $mallory_priv);
$ok(sv_verify_signature($body) === null && str_contains($why(), 'publicKey.id'),
    'RFC-9421: an actor whose declared key id is not the signing key is refused (got: ' . $why() . ')');

// SS-2205, Sean 29 Dec 2026: the 9421 path now makes the owner check the
// cavage path makes. Before, this request verified as the ownerswap actor.
$rfc9421($body, 'https://good.example/users/ownerswap#main-key', $mallory_priv);
$r = sv_verify_signature($body);
$ok($r === null && str_contains($why(), 'owner'),
    'RFC-9421: a key whose owner is a different actor is refused (got: ' . $verified_as($r) . ' / ' . $why() . ')');

// 3. Same host, different actor: mallory really signs, and claims alice wrote it.
$pdo      = new PDO('sqlite::memory:');
$settings = [];
$GLOBALS['spoof_log'] = [];
$cavage($body, $mallory . '#main-key', $mallory_priv);
$signer = sv_verify_signature($body);
$ok($verified_as($signer) === $mallory,
    'control: mallory\'s own signature verifies, as mallory');
$activity = json_decode($body, true);
$activity['_signed_by'] = $mallory;
$code = sv_handle_inbox($pdo, $settings, $activity, (array)$signer);
$ok($code === 401 && str_contains(implode(' | ', $GLOBALS['spoof_log']), 'does not match signing actor'),
    'mallory signing a Delete that names alice as its actor is refused with 401 (got: ' . $code . ')');

$forged_create = [
    'type'   => 'Create',
    'actor'  => $alice,
    'object' => ['id' => 'https://good.example/notes/1', 'type' => 'Note', 'attributedTo' => $alice],
    '_signed_by' => $mallory,
];
$GLOBALS['spoof_log'] = [];
$code = sv_handle_inbox($pdo, $settings, $forged_create, (array)$signer);
$ok($code === 401,
    'mallory forwarding a Create in alice\'s name that alice\'s server does not hold is refused with 401 (got: ' . $code . ')');

echo "\n";
if ($failures) {
    echo 'FAIL (' . count($failures) . ' of ' . $checks . " checks)\n";
    exit(1);
}
echo "PASS ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
