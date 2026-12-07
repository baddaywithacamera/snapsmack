<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * Pure-PHP FIPS 205 SLH-DSA-SHA2-192s + Ed25519 V2 Manifest Verifier (SS-1523 / SS-1842).
 * Uses only PHP stdlib hash('sha256'/'sha512') and ext-sodium (zero OpenSSL 3.5 dependency).
 * Usage: php verify_v2_slh_dsa.php <v2_json_path> <ed_pub_hex> <slh_pub_hex>
 */

const SLH_N = 24;
const SLH_H = 63;
const SLH_D = 7;
const SLH_H_PRIME = 9;
const SLH_A = 14;
const SLH_K = 17;
const SLH_LG_W = 4;
const SLH_W = 16;
const SLH_LEN1 = 48;
const SLH_LEN2 = 3;
const SLH_LEN = 51;
const SLH_M_BYTES = 39;

function b64u_decode(string $s): string {
    $rem = strlen($s) % 4;
    if ($rem !== 0) {
        $s .= str_repeat('=', 4 - $rem);
    }
    $raw = base64_decode(strtr($s, '-_', '+/'), true);
    if ($raw === false) {
        throw new RuntimeException('Invalid base64url');
    }
    return $raw;
}

function jcs_escape_string(string $s): string {
    $out = '"';
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $ch = $s[$i];
        $b = ord($ch);
        if ($ch === '"') {
            $out .= '\\"';
        } elseif ($ch === '\\') {
            $out .= '\\\\';
        } elseif ($b === 0x08) {
            $out .= '\\b';
        } elseif ($b === 0x0C) {
            $out .= '\\f';
        } elseif ($b === 0x0A) {
            $out .= '\\n';
        } elseif ($b === 0x0D) {
            $out .= '\\r';
        } elseif ($b === 0x09) {
            $out .= '\\t';
        } elseif ($b < 0x20) {
            $out .= sprintf('\\u%04x', $b);
        } else {
            $out .= $ch;
        }
    }
    return $out . '"';
}

function jcs_canonical(mixed $val): string {
    if ($val === null) return 'null';
    if (is_bool($val)) return $val ? 'true' : 'false';
    if (is_int($val)) return (string)$val;
    if (is_float($val)) {
        if (!is_finite($val)) throw new RuntimeException('Non-finite float');
        if ($val == 0.0) return '0';
        $s = json_encode($val, JSON_THROW_ON_ERROR);
        if (str_contains($s, 'e') || str_contains($s, 'E')) {
            $s = strtolower($s);
            $s = preg_replace('/\.0+(e[+-]\d+)$/', '$1', $s);
            $s = preg_replace('/(\.\d*?)0+(e[+-]\d+)$/', '$1$2', $s);
        }
        return $s;
    }
    if (is_string($val)) return jcs_escape_string($val);
    if (is_array($val)) {
        if ($val === [] || array_is_list($val)) {
            $parts = array_map('jcs_canonical', $val);
            return '[' . implode(',', $parts) . ']';
        }
        $keys = array_keys($val);
        usort($keys, static function (string $a, string $b): int {
            $ua = mb_convert_encoding($a, 'UTF-16BE', 'UTF-8');
            $ub = mb_convert_encoding($b, 'UTF-16BE', 'UTF-8');
            return strcmp($ua, $ub);
        });
        $pairs = [];
        foreach ($keys as $k) {
            $pairs[] = jcs_escape_string((string)$k) . ':' . jcs_canonical($val[$k]);
        }
        return '{' . implode(',', $pairs) . '}';
    }
    throw new RuntimeException('Unsupported type for JCS');
}

function adrs_new(): string {
    return str_repeat("\x00", 32);
}

function adrs_set(string &$a, int $off, int $len, int $val): void {
    $bytes = '';
    for ($i = $len - 1; $i >= 0; $i--) {
        $bytes = chr($val & 0xFF) . $bytes;
        $val >>= 8;
    }
    $a = substr_replace($a, $bytes, $off, $len);
}

function adrs_get(string $a, int $off, int $len): int {
    $v = 0;
    for ($i = 0; $i < $len; $i++) {
        $v = ($v << 8) | ord($a[$off + $i]);
    }
    return $v;
}

function adrs_type_clear(string &$a, int $t): void {
    adrs_set($a, 16, 4, $t);
    $a = substr_replace($a, str_repeat("\x00", 12), 20, 12);
}

function adrs_c(string $a): string {
    return $a[3] . substr($a, 8, 8) . $a[19] . substr($a, 20, 12);
}

function slh_f(string $pk_seed, string $adrs, string $m1): string {
    static $pad256 = null;
    if ($pad256 === null) $pad256 = str_repeat("\x00", 64 - SLH_N);
    return substr(hash('sha256', $pk_seed . $pad256 . adrs_c($adrs) . $m1, true), 0, SLH_N);
}

function slh_h(string $pk_seed, string $adrs, string $m2): string {
    static $pad512 = null;
    if ($pad512 === null) $pad512 = str_repeat("\x00", 128 - SLH_N);
    return substr(hash('sha512', $pk_seed . $pad512 . adrs_c($adrs) . $m2, true), 0, SLH_N);
}

function slh_tl(string $pk_seed, string $adrs, string $ml): string {
    static $pad512 = null;
    if ($pad512 === null) $pad512 = str_repeat("\x00", 128 - SLH_N);
    return substr(hash('sha512', $pk_seed . $pad512 . adrs_c($adrs) . $ml, true), 0, SLH_N);
}

function slh_h_msg(string $r, string $pk_seed, string $pk_root, string $msg): string {
    $d = hash('sha512', $r . $pk_seed . $pk_root . $msg, true);
    $seed = $r . $pk_seed . $d;
    $out = '';
    $ctr = 0;
    while (strlen($out) < SLH_M_BYTES) {
        $out .= hash('sha512', $seed . pack('N', $ctr), true);
        $ctr++;
    }
    return substr($out, 0, SLH_M_BYTES);
}

function base_2b(string $x, int $b, int $out_len): array {
    $in = 0;
    $bits = 0;
    $total = 0;
    $mask = (1 << $b) - 1;
    $out = [];
    for ($i = 0; $i < $out_len; $i++) {
        while ($bits < $b) {
            $total = ($total << 8) + ord($x[$in++]);
            $bits += 8;
        }
        $bits -= $b;
        $out[] = ($total >> $bits) & $mask;
    }
    return $out;
}

function slh_chain(string $x, int $i, int $s, string $pk_seed, string $adrs): string {
    $tmp = $x;
    for ($j = $i; $j < $i + $s; $j++) {
        adrs_set($adrs, 28, 4, $j);
        $tmp = slh_f($pk_seed, $adrs, $tmp);
    }
    return $tmp;
}

function wots_pk_from_sig(string $sig, string $msg, string $pk_seed, string $adrs): string {
    $vals = base_2b($msg, SLH_LG_W, SLH_LEN1);
    $csum = 0;
    foreach ($vals as $v) $csum += (SLH_W - 1 - $v);
    $csum <<= ((8 - ((SLH_LEN2 * SLH_LG_W) % 8)) % 8);
    $csum_bytes = substr(pack('N', $csum), -2);
    foreach (base_2b($csum_bytes, SLH_LG_W, SLH_LEN2) as $cv) $vals[] = $cv;

    $tmp = '';
    for ($i = 0; $i < SLH_LEN; $i++) {
        adrs_set($adrs, 24, 4, $i);
        $part = substr($sig, $i * SLH_N, SLH_N);
        $tmp .= slh_chain($part, $vals[$i], SLH_W - 1 - $vals[$i], $pk_seed, $adrs);
    }
    $pk_adrs = $adrs;
    $kp = adrs_get($adrs, 20, 4);
    adrs_type_clear($pk_adrs, 1);
    adrs_set($pk_adrs, 20, 4, $kp);
    return slh_tl($pk_seed, $pk_adrs, $tmp);
}

function xmss_pk_from_sig(int $idx, string $sig_xmss, string $msg, string $pk_seed, string $adrs): string {
    $a = $adrs;
    adrs_type_clear($a, 0);
    adrs_set($a, 20, 4, $idx);
    $node0 = wots_pk_from_sig(substr($sig_xmss, 0, SLH_LEN * SLH_N), $msg, $pk_seed, $a);
    $auth = substr($sig_xmss, SLH_LEN * SLH_N);

    $t = $adrs;
    adrs_type_clear($t, 2);
    adrs_set($t, 28, 4, $idx);
    for ($k = 0; $k < SLH_H_PRIME; $k++) {
        adrs_set($t, 24, 4, $k + 1);
        $auth_k = substr($auth, $k * SLH_N, SLH_N);
        $ti = adrs_get($t, 28, 4);
        if ((($idx >> $k) & 1) === 0) {
            adrs_set($t, 28, 4, intdiv($ti, 2));
            $node0 = slh_h($pk_seed, $t, $node0 . $auth_k);
        } else {
            adrs_set($t, 28, 4, intdiv($ti - 1, 2));
            $node0 = slh_h($pk_seed, $t, $auth_k . $node0);
        }
    }
    return $node0;
}

function slh_verify_192s(string $msg, string $sig, string $pk, string $ctx = ''): bool {
    if (strlen($pk) !== 2 * SLH_N || strlen($sig) !== (1 + SLH_K * (1 + SLH_A) + SLH_H + SLH_D * SLH_LEN) * SLH_N || strlen($ctx) > 255) {
        return false;
    }
    $m_prime = "\x00" . chr(strlen($ctx)) . $ctx . $msg;
    $pk_seed = substr($pk, 0, SLH_N);
    $pk_root = substr($pk, SLH_N, SLH_N);
    $r = substr($sig, 0, SLH_N);
    $fors_len = SLH_K * (1 + SLH_A) * SLH_N;
    $sig_fors = substr($sig, SLH_N, $fors_len);
    $sig_ht = substr($sig, SLH_N + $fors_len);

    $digest = slh_h_msg($r, $pk_seed, $pk_root, $m_prime);
    $md = substr($digest, 0, 30);
    $idx_tree = 0;
    for ($i = 0; $i < 7; $i++) {
        $idx_tree = ($idx_tree << 8) | ord($digest[30 + $i]);
    }
    $idx_tree &= ((1 << (SLH_H - SLH_H_PRIME)) - 1);
    $idx_leaf = ((ord($digest[37]) << 8) | ord($digest[38])) & ((1 << SLH_H_PRIME) - 1);

    $adrs = adrs_new();
    adrs_set($adrs, 4, 12, $idx_tree);
    adrs_type_clear($adrs, 3);
    adrs_set($adrs, 20, 4, $idx_leaf);

    $indices = base_2b($md, SLH_A, SLH_K);
    $roots = '';
    $stride = (1 + SLH_A) * SLH_N;
    for ($i = 0; $i < SLH_K; $i++) {
        $chunk = substr($sig_fors, $i * $stride, $stride);
        $sk = substr($chunk, 0, SLH_N);
        $auth = substr($chunk, SLH_N);
        $a = $adrs;
        adrs_set($a, 24, 4, 0);
        $idx = $i * (1 << SLH_A) + $indices[$i];
        adrs_set($a, 28, 4, $idx);
        $node0 = slh_f($pk_seed, $a, $sk);
        for ($j = 0; $j < SLH_A; $j++) {
            adrs_set($a, 24, 4, $j + 1);
            $auth_j = substr($auth, $j * SLH_N, SLH_N);
            $ti = adrs_get($a, 28, 4);
            if ((($indices[$i] >> $j) & 1) === 0) {
                adrs_set($a, 28, 4, intdiv($ti, 2));
                $node0 = slh_h($pk_seed, $a, $node0 . $auth_j);
            } else {
                adrs_set($a, 28, 4, intdiv($ti - 1, 2));
                $node0 = slh_h($pk_seed, $a, $auth_j . $node0);
            }
        }
        $roots .= $node0;
    }
    $pk_adrs = $adrs;
    $kp = adrs_get($adrs, 20, 4);
    adrs_type_clear($pk_adrs, 4);
    adrs_set($pk_adrs, 20, 4, $kp);
    $pk_fors = slh_tl($pk_seed, $pk_adrs, $roots);

    $xmss_len = (SLH_LEN + SLH_H_PRIME) * SLH_N;
    $ht_adrs = adrs_new();
    adrs_set($ht_adrs, 4, 12, $idx_tree);
    $node = xmss_pk_from_sig($idx_leaf, substr($sig_ht, 0, $xmss_len), $pk_fors, $pk_seed, $ht_adrs);
    $mask_leaf = (1 << SLH_H_PRIME) - 1;
    for ($j = 1; $j < SLH_D; $j++) {
        $idx_leaf = $idx_tree & $mask_leaf;
        $idx_tree >>= SLH_H_PRIME;
        $ht_adrs = adrs_new();
        adrs_set($ht_adrs, 0, 4, $j);
        adrs_set($ht_adrs, 4, 12, $idx_tree);
        $node = xmss_pk_from_sig($idx_leaf, substr($sig_ht, $j * $xmss_len, $xmss_len), $node, $pk_seed, $ht_adrs);
    }
    return hash_equals($pk_root, $node);
}

if (($argv[1] ?? '') === '--kat') {
    $kat = json_decode((string)file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $passed = 0;
    foreach ($kat['sigVer'] as $c) {
        $p = $c['prompt'];
        $e = $c['expected'];
        $msg = hex2bin($p['message']);
        $ctx = isset($p['context']) && $p['context'] !== '' ? hex2bin($p['context']) : '';
        $pk  = hex2bin($p['pk']);
        $sig = hex2bin($p['signature']);
        $ok  = slh_verify_192s($msg, $sig, $pk, $ctx);
        if ($ok !== (bool)$e['testPassed']) {
            fwrite(STDERR, "KAT sigVer mismatch tcId {$c['tcId']}\n");
            exit(1);
        }
        $passed++;
    }
    foreach ($kat['sigGen'] as $c) {
        $p = $c['prompt'];
        $e = $c['expected'];
        $msg = hex2bin($p['message']);
        $ctx = isset($p['context']) && $p['context'] !== '' ? hex2bin($p['context']) : '';
        $pk  = hex2bin($e['pk']);
        $sig = hex2bin($e['signature']);
        if (!slh_verify_192s($msg, $sig, $pk, $ctx)) {
            fwrite(STDERR, "KAT sigGen verify failed tcId {$c['tcId']}\n");
            exit(1);
        }
        // Negative tests: 1-bit flip in message, signature, and public key must all REJECT
        $bad_msg = $msg;
        $bad_msg[0] = chr(ord($bad_msg[0]) ^ 1);
        if (slh_verify_192s($bad_msg, $sig, $pk, $ctx)) {
            fwrite(STDERR, "Negative msg bit-flip was not rejected\n");
            exit(1);
        }
        $bad_sig = $sig;
        $bad_sig[100] = chr(ord($bad_sig[100]) ^ 1);
        if (slh_verify_192s($msg, $bad_sig, $pk, $ctx)) {
            fwrite(STDERR, "Negative sig bit-flip was not rejected\n");
            exit(1);
        }
        $bad_pk = $pk;
        $bad_pk[0] = chr(ord($bad_pk[0]) ^ 1);
        if (slh_verify_192s($msg, $sig, $bad_pk, $ctx)) {
            fwrite(STDERR, "Negative pk bit-flip was not rejected\n");
            exit(1);
        }
        $passed++;
    }
    echo "KAT_PHP_PASS:{$passed}\n";
    exit(0);
}

if (($argv[1] ?? '') === '--jcs') {
    $obj = json_decode((string)file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    echo jcs_canonical($obj);
    exit(0);
}

$env = json_decode((string)file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$ed_pk = hex2bin($argv[2]);
$slh_pk = hex2bin($argv[3]);
$signing_input = "SNAPSMACK-RELEASE-V2\n" . jcs_canonical($env['payload']);

$checked = [];
foreach ($env['signatures'] as $s) {
    $sig = b64u_decode($s['sig']);
    if ($s['alg'] === 'ed25519') {
        if (!sodium_crypto_sign_verify_detached($sig, $signing_input, $ed_pk)) {
            fwrite(STDERR, "Ed25519 failed\n");
            exit(1);
        }
        $checked[] = 'ed25519';
    } elseif ($s['alg'] === 'slh-dsa-sha2-192s') {
        if (!slh_verify_192s($signing_input, $sig, $slh_pk)) {
            fwrite(STDERR, "SLH-DSA failed\n");
            exit(1);
        }
        $checked[] = 'slh-dsa-sha2-192s';
    } else {
        fwrite(STDERR, "Unknown alg {$s['alg']}\n");
        exit(1);
    }
}
if (!in_array('ed25519', $checked, true) || !in_array('slh-dsa-sha2-192s', $checked, true)) {
    fwrite(STDERR, "V2 requires both Ed25519 and SLH-DSA signatures.\n");
    exit(1);
}
echo "VERIFIED:" . implode('+', $checked) . "\n";
// ===== SNAPSMACK EOF =====
