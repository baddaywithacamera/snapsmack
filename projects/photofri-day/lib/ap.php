<?php
// SNAPSMACK_EOF_HEADER: this file MUST end with // ===== SNAPSMACK EOF =====
/**
 * PHOTOFRI.DAY — ActivityPub primitives (keys, actor doc, HTTP-signature
 * sign + verify, SSRF-guarded fetch, signed POST delivery + queue). Faithful to
 * the SnapSmack core/fediverse.php implementation, stripped to @participate signup needs.
 *
 * NOT DEPLOYABLE AS IT STANDS (SS-2205, 28 December 2026). The live relay and
 * the Photo Friday service run SnapSmack core, not this copy, and this copy has
 * not been brought up to the core's current federation standard. Do not deploy
 * it until SS-2205 is closed. Removing it is the owner's decision.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/site-list.php';

// ── Secret at-rest encryption ───────────────────────────────────────────────
// The relay's PRIVATE key lives in pfd_settings; storing it in the clear is
// the exact sin the CMS spent days scrubbing (core/secret-store.php, 0.7.401).
// This mirrors that envelope EXACTLY — sentinel "enc:v1:" + base64(iv.ct),
// AES-256-CBC, key = sha256(KEK) — so the two stores stay format-compatible.
// The KEK lives in config.php ('secret_kek'); with NO KEK set, encrypt/decrypt
// degrade to plaintext passthrough so a key is never lost (safe no-op rollout).
if (!defined('PFD_SECRET_SENTINEL')) define('PFD_SECRET_SENTINEL', 'enc:v1:');

/** Key-encryption-key material (config.php 'secret_kek'); '' = encryption off. */
function pfd_kek(): string {
    $c = pfd_config();
    return (string)($c['secret_kek'] ?? '');
}

function pfd_secret_is_encrypted(string $v): bool {
    return strncmp($v, PFD_SECRET_SENTINEL, strlen(PFD_SECRET_SENTINEL)) === 0;
}

/** Encrypt a secret for storage. Idempotent; empty or no-KEK inputs pass through. */
function pfd_secret_encrypt(string $plaintext): string {
    if ($plaintext === '' || pfd_secret_is_encrypted($plaintext)) return $plaintext;
    $kek = pfd_kek();
    if ($kek === '') return $plaintext;              // no KEK: never lose the value
    $key = hash('sha256', $kek, true);
    $iv  = openssl_random_pseudo_bytes(16);
    $ct  = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    if ($ct === false) return $plaintext;
    return PFD_SECRET_SENTINEL . base64_encode($iv . $ct);
}

/** Decrypt an at-rest secret. Legacy plaintext (no sentinel) returns verbatim;
 *  an encrypted value with no/failed KEK returns '' so the caller can detect it
 *  (pfd_keys() then mints fresh rather than signing with a garbage key). */
function pfd_secret_decrypt(string $value): string {
    if (!pfd_secret_is_encrypted($value)) return $value;
    $kek = pfd_kek();
    if ($kek === '') return '';
    $raw = base64_decode(substr($value, strlen(PFD_SECRET_SENTINEL)), true);
    if ($raw === false || strlen($raw) < 17) return '';
    $key = hash('sha256', $kek, true);
    $iv  = substr($raw, 0, 16);
    $ct  = substr($raw, 16);
    $pt  = openssl_decrypt($ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return ($pt !== false) ? $pt : '';
}

/**
 * Ensure the relay keypair exists; return [privatePem (decrypted), publicPem].
 * The private key is stored ENCRYPTED at rest (pfd_secret_encrypt); the public
 * key stays plaintext by design. A keypair minted before this fix (stored in the
 * clear) is transparently re-encrypted in place the first time it's used.
 */
function pfd_keys(): array {
    $privStored = (string)pfd_setting('private_key', '');
    $pub        = (string)pfd_setting('public_key', '');
    if ($privStored !== '' && $pub !== '') {
        $priv = pfd_secret_decrypt($privStored);
        if ($priv !== '' && openssl_pkey_get_private($priv) !== false) {
            // Upgrade a legacy plaintext key to encrypted-at-rest, in place, so a
            // key minted before this change stops sitting in the clear the moment
            // it is first touched — no migration script needed.
            if (!pfd_secret_is_encrypted($privStored) && pfd_kek() !== '') {
                $enc = pfd_secret_encrypt($priv);
                if (pfd_secret_is_encrypted($enc)) pfd_set('private_key', $enc);
            }
            return [$priv, $pub];
        }
        // Stored key won't decrypt/parse (KEK missing, rotated, or corruption).
        // With zero followers this recovers by minting fresh; WITH followers it
        // would strand them, so it is logged loudly as a last resort.
        error_log('FEDIVERSE relay: stored private key failed to decrypt/parse — minting a fresh keypair.');
    }
    $res = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    openssl_pkey_export($res, $priv);
    $d   = openssl_pkey_get_details($res);
    $pub = $d['key'];
    pfd_set('private_key', pfd_secret_encrypt($priv));  // ENCRYPTED at rest
    pfd_set('public_key', $pub);                          // public — plaintext by design
    return [$priv, $pub];
}

/** The @participate service actor (type Application). FOLLOW = JOIN: it auto-accepts
 *  every follow and follows back. The tag (#photofri) is the consent; there is no
 *  allowlist gate here (that's the whole-fediverse, opt-in-by-following design). */
function pfd_actor_doc(): array {
    list(, $pub) = pfd_keys();
    return [
        '@context' => ['https://www.w3.org/ns/activitystreams', 'https://w3id.org/security/v1'],
        'id'                => pfd_actor_url(),
        'type'              => 'Application',
        'preferredUsername' => 'participate',
        'name'              => 'PHOTOFRI.DAY',
        'summary'           => 'Follow to join PHOTOFRI.DAY — a weekly, whole-fediverse Photo Friday. Post your work under #photofri and it surfaces on the board, then sends visitors straight back to your own site. No images are stored here; every photo loads from its origin. Unfollow any time to leave.',
        'inbox'             => pfd_inbox_url(),
        'outbox'            => pfd_base() . 'outbox',
        'followers'         => pfd_base() . 'followers',
        'following'         => pfd_base() . 'following',
        'endpoints'         => ['sharedInbox' => pfd_inbox_url()],
        'url'               => pfd_base(),
        'manuallyApprovesFollowers' => false,
        'publicKey'         => [
            'id'           => pfd_key_id(),
            'owner'        => pfd_actor_url(),
            'publicKeyPem' => $pub,
        ],
    ];
}

function pfd_webfinger_doc(string $resource): ?array {
    $c = pfd_config();
    $want = 'acct:participate@' . ($c['domain'] ?? '');
    if (strcasecmp($resource, $want) !== 0) return null;
    return [
        'subject' => $want,
        'links'   => [[
            'rel'  => 'self',
            'type' => 'application/activity+json',
            'href' => pfd_actor_url(),
        ]],
    ];
}

// ── SSRF guard ────────────────────────────────────────────────────────────────
/** Resolve a URL's host to a public IP; return ['pin'=>[...]] for cURL or null. */
function pfd_resolve_public(string $url): ?array {
    $p = parse_url($url);
    if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host'])) return null;
    $host = $p['host'];
    $port = (int)($p['port'] ?? 443);
    $ips  = @gethostbynamel($host);
    if (!$ips) {
        $rec = @dns_get_record($host, DNS_AAAA);
        $ips = [];
        foreach (($rec ?: []) as $r) { if (!empty($r['ipv6'])) $ips[] = $r['ipv6']; }
        if (!$ips) return null;
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null; // any private/reserved IP → refuse (DNS-rebinding safe)
        }
    }
    return ['pin' => [$host . ':' . $port . ':' . implode(',', $ips)]];
}

function pfd_url_is_public(string $url): bool { return pfd_resolve_public($url) !== null; }

// ── Signing ───────────────────────────────────────────────────────────────────
/** Signed headers for a POST (draft-cavage): (request-target) host date digest content-type. */
function pfd_sign_post(string $url, string $body): ?array {
    list($priv) = pfd_keys();
    $pkey = openssl_pkey_get_private($priv);
    if ($pkey === false) return null;
    $p      = parse_url($url);
    $host   = $p['host'] ?? '';
    $path   = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    $date   = gmdate('D, d M Y H:i:s') . ' GMT';
    $digest = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
    $ctype  = 'application/activity+json';
    $signing = "(request-target): post {$path}\nhost: {$host}\ndate: {$date}\ndigest: {$digest}\ncontent-type: {$ctype}";
    if (!openssl_sign($signing, $sig, $pkey, OPENSSL_ALGO_SHA256)) return null;
    $hdr = 'keyId="' . pfd_key_id() . '",algorithm="rsa-sha256",'
         . 'headers="(request-target) host date digest content-type",signature="' . base64_encode($sig) . '"';
    return [
        'Host: ' . $host, 'Date: ' . $date, 'Digest: ' . $digest,
        'Content-Type: ' . $ctype, 'Signature: ' . $hdr,
        'Accept: application/activity+json',
        'User-Agent: PHOTOFRI.DAY/1.0',
    ];
}

/** Signed headers for a GET (authorized-fetch): (request-target) host date. */
function pfd_sign_get(string $url): array {
    list($priv) = pfd_keys();
    $out = ['Accept: application/activity+json, application/ld+json', 'User-Agent: PHOTOFRI.DAY/1.0'];
    $pkey = openssl_pkey_get_private($priv);
    if ($pkey === false) return $out;
    $p    = parse_url($url);
    $host = $p['host'] ?? '';
    $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    $date = gmdate('D, d M Y H:i:s') . ' GMT';
    $signing = "(request-target): get {$path}\nhost: {$host}\ndate: {$date}";
    if (!openssl_sign($signing, $sig, $pkey, OPENSSL_ALGO_SHA256)) return $out;
    $hdr = 'keyId="' . pfd_key_id() . '",algorithm="rsa-sha256",headers="(request-target) host date",signature="' . base64_encode($sig) . '"';
    return array_merge(['Host: ' . $host, 'Date: ' . $date, 'Signature: ' . $hdr], $out);
}

// ── Fetch ─────────────────────────────────────────────────────────────────────
function pfd_fetch_ap(string $url): ?array {
    if (!function_exists('curl_init')) return null;
    $res = pfd_resolve_public($url);
    if ($res === null) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE        => $res['pin'],
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => pfd_sign_get($url),
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300 || strlen($body) > 524288) return null;
    $doc = json_decode($body, true);
    return is_array($doc) ? snap_site_list_accounts($doc) : null;
}

// ── Verify inbound signature ──────────────────────────────────────────────────
/** Normalised lowercase request headers. */
function pfd_req_headers(): array {
    $h = [];
    foreach ($_SERVER as $k => $v) {
        if (strpos($k, 'HTTP_') === 0) {
            $name = strtolower(str_replace('_', '-', substr($k, 5)));
            $h[$name] = $v;
        }
    }
    if (isset($_SERVER['CONTENT_TYPE']))   $h['content-type']   = $_SERVER['CONTENT_TYPE'];
    if (isset($_SERVER['CONTENT_LENGTH'])) $h['content-length'] = $_SERVER['CONTENT_LENGTH'];
    return $h;
}

/**
 * Verify the inbound HTTP signature. Returns the sender's actor doc on success,
 * null otherwise. Fetches the signer actor (signed GET) to get its public key.
 */
function pfd_verify_signature(string $raw): ?array {
    $h = pfd_req_headers();
    $sig = $h['signature'] ?? '';
    if ($sig === '') return null;

    $parts = [];
    foreach (explode(',', $sig) as $seg) {
        if (preg_match('/([a-zA-Z]+)="(.*)"/', trim($seg), $m)) $parts[$m[1]] = $m[2];
    }
    $keyId   = $parts['keyId']     ?? '';
    $headers = $parts['headers']   ?? '(request-target) host date';
    $sigb64  = $parts['signature'] ?? '';
    if ($keyId === '' || $sigb64 === '') return null;

    // Digest check (body integrity) when present.
    if (isset($h['digest'])) {
        $want = 'SHA-256=' . base64_encode(hash('sha256', $raw, true));
        if (!hash_equals($want, trim($h['digest']))) return null;
    }
    // Date window ±1h.
    if (isset($h['date']) && abs(time() - strtotime($h['date'])) > 3600) return null;

    // Fetch signer actor to get the public key.
    $actor = pfd_fetch_ap($keyId);
    if (!is_array($actor)) return null;
    // keyId may point at #main-key on the actor; unwrap to the actor doc.
    if (($actor['type'] ?? '') !== 'Application' && empty($actor['publicKey']) && !empty($actor['owner'])) {
        $actor = pfd_fetch_ap((string)$actor['owner']) ?: $actor;
    }
    $pem = $actor['publicKey']['publicKeyPem'] ?? '';
    if ($pem === '' && isset($actor['publicKeyPem'])) $pem = $actor['publicKeyPem'];
    if ($pem === '') return null;

    // Rebuild the signing string from the named headers.
    $method = strtolower($_SERVER['REQUEST_METHOD'] ?? 'post');
    $target = ($_SERVER['REQUEST_URI'] ?? '/');
    $lines = [];
    foreach (explode(' ', $headers) as $name) {
        if ($name === '(request-target)') { $lines[] = "(request-target): {$method} {$target}"; }
        else { $lines[] = $name . ': ' . ($h[$name] ?? ''); }
    }
    $signing = implode("\n", $lines);
    $ok = openssl_verify($signing, base64_decode($sigb64), $pem, OPENSSL_ALGO_SHA256);
    if ($ok !== 1) return null;

    // Ensure we return the full actor doc (with id/inbox).
    if (empty($actor['id']) || empty($actor['inbox'])) {
        $owner = (string)($actor['owner'] ?? '');
        if ($owner !== '') { $full = pfd_fetch_ap($owner); if (is_array($full)) $actor = $full; }
    }
    return (!empty($actor['id']) && !empty($actor['inbox'])) ? $actor : null;
}

// ── Delivery ──────────────────────────────────────────────────────────────────
function pfd_deliver(string $inbox, string $json): array {
    if (!function_exists('curl_init')) return [false, 'curl missing'];
    $res = pfd_resolve_public($inbox);
    if ($res === null) return [false, 'inbox not public'];
    $headers = pfd_sign_post($inbox, $json);
    if ($headers === null) return [false, 'signing failed'];
    $ch = curl_init($inbox);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE        => $res['pin'],
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ($code >= 200 && $code < 300) ? [true, 'ok ' . $code] : [false, 'http ' . $code];
}

function pfd_queue(string $inbox, string $json): void {
    pfd_db()->prepare("INSERT INTO pfd_deliveries (inbox_url, activity_json) VALUES (?, ?)")
        ->execute([$inbox, $json]);
}

/** Drain the delivery queue with exponential backoff (call from cron + inline). */
function pfd_drain(int $limit = 50): array {
    $now = date('Y-m-d H:i:s');
    $due = pfd_db()->prepare(
        "SELECT * FROM pfd_deliveries WHERE status = 'queued' AND next_try_at <= ? ORDER BY id ASC LIMIT " . (int)$limit
    );
    $due->execute([$now]);
    $sent = 0; $failed = 0;
    foreach ($due->fetchAll() as $row) {
        list($ok, $info) = pfd_deliver($row['inbox_url'], $row['activity_json']);
        if ($ok) {
            pfd_db()->prepare("DELETE FROM pfd_deliveries WHERE id = ?")->execute([$row['id']]);
            $sent++;
            continue;
        }
        $failed++;
        $attempts = (int)$row['attempts'] + 1;
        if ($attempts >= 8) {
            pfd_db()->prepare("UPDATE pfd_deliveries SET status='failed', attempts=?, last_error=? WHERE id=?")
                ->execute([$attempts, $info, $row['id']]);
        } else {
            $delay = min(300 * (2 ** $attempts), 86400);
            pfd_db()->prepare(
                "UPDATE pfd_deliveries SET attempts=?, last_error=?, next_try_at=DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id=?"
            )->execute([$attempts, $info, $delay, $row['id']]);
        }
    }
    return [$sent, $failed];
}
// ===== SNAPSMACK EOF =====
