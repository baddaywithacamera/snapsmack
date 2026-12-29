<?php
/**
 * SNAPSMACK - is this address safe to fetch from? (SS-2205)
 *
 * Every remote fetch decides, before connecting, whether the address it is
 * about to contact is on the public internet. Nine places made that decision,
 * each with PHP's FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE alone.
 * Those flags do not cover carrier-grade NAT (100.64.0.0/10, which Tailscale
 * and many hosting networks use internally), 198.18.0.0/15, 192.0.0.0/24 or
 * multicast, and PHP's lists differ between versions. Sean, 29 December 2026
 * (room 22487): one shared check for all nine. This is it.
 *
 * snap_ip_is_public() keeps PHP's flags and adds the missing ranges by name,
 * so the answer no longer depends on the PHP version. An IPv4 address written
 * inside IPv6 (::ffff:100.64.0.1, ::ffff:6440:1, or the older ::a.b.c.d form)
 * is judged as the IPv4 address it is.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

if (!function_exists('snap_ip_is_public')) {

/**
 * True only for an address on the public internet. Anything that is not a
 * valid IP address is not public.
 */
function snap_ip_is_public(string $ip): bool {
    $ip = trim($ip, " \t[]");
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) return false;

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) return false;
        // IPv4-mapped (::ffff:a.b.c.d) and IPv4-compatible (::a.b.c.d):
        // judge the IPv4 address inside, however it was written.
        $prefix = substr($packed, 0, 12);
        if ($prefix === str_repeat("\0", 10) . "\xff\xff"
            || ($prefix === str_repeat("\0", 12) && substr($packed, 12) !== "\0\0\0\0" && substr($packed, 12) !== "\0\0\0\1")) {
            $v4 = inet_ntop(substr($packed, 12));
            return is_string($v4) && snap_ip_is_public($v4);
        }
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $n = ip2long($ip);
        if ($n === false) return false;
        // Refused on top of PHP's private and reserved flags.
        static $refused = [
            ['100.64.0.0', 10],   // carrier-grade NAT; Tailscale and many hosting networks
            ['198.18.0.0', 15],   // benchmarking
            ['192.0.0.0', 24],    // IETF protocol assignments
            ['224.0.0.0', 4],     // multicast
            ['240.0.0.0', 4],     // reserved, and the broadcast address
            ['0.0.0.0', 8],       // "this network"
            ['127.0.0.0', 8],     // loopback, by name as well as by PHP's flag
            ['169.254.0.0', 16],  // link-local, which includes cloud metadata
        ];
        foreach ($refused as [$net, $bits]) {
            $mask = $bits === 0 ? 0 : ((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
            if (($n & $mask) === (ip2long($net) & $mask)) return false;
        }
    }
    return true;
}

}
// ===== SNAPSMACK EOF =====
