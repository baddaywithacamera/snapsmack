<?php
/**
 * SNAPSMACK — every remote-fetch check refuses the same internal ranges
 * (SS-2205).
 *
 * Nine places decide whether an address is safe to fetch. Each used PHP's
 * FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE, which does not cover
 * 100.64.0.0/10 (carrier-grade NAT, also used by Tailscale), 198.18.0.0/15,
 * 192.0.0.0/24, 224.0.0.0/4 or 240.0.0.0/4, and whose lists change between PHP
 * versions. Sean, 29 Dec 2026 (room 22487): one shared check, snap_ip_is_public()
 * in core/public-address.php, for all nine.
 *
 * This runs the REAL functions on IP-literal URLs, so no DNS is involved:
 *   - snap_ip_is_public() itself, including those ranges written inside IPv6;
 *   - each named check function, lifted out of its file, on one address in
 *     every new range and three that were already refused, with a public
 *     control wherever the function would not then contact the network.
 * Two checks are held to calling the shared check by reading their source,
 * and those are labelled as shape checks: pbdir_verify_site (it connects when
 * its check passes, so calling it cannot tell a refusal from a failed
 * connection) and multisite-api.php (inline in an endpoint).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);

$failures = [];
$checks   = 0;
$ok = static function (bool $cond, string $label) use (&$failures, &$checks): void {
    $checks++;
    if ($cond) { echo "  PASS  {$label}\n"; return; }
    echo "  FAIL  {$label}\n";
    $failures[] = $label;
};

echo "SS-2205: every remote-fetch check refuses the same internal ranges\n\n";

$helper = $root . '/core/public-address.php';
if (!is_file($helper)) {
    echo "  FAIL  core/public-address.php exists (the shared check)\n\nFAIL (1 check)\n";
    exit(1);
}
require_once $helper;

// Lift one named function out of a file, optionally under another name. PHP's
// own tokenizer finds the function and its matching closing brace, so a
// function nested in an if (!function_exists()) block lifts cleanly.
$lift = static function (string $file, string $name, ?string $as = null) use ($root): void {
    $tokens = token_get_all((string)file_get_contents($root . '/' . $file));
    $out = null; $depth = 0; $opened = false; $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if ($out === null) {
            if (is_array($t) && $t[0] === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
                if ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === $name) {
                    $out = 'function ' . ($as ?? $name);
                    $i = $j;
                }
            }
            continue;
        }
        $text = is_array($t) ? $t[1] : $t;
        $out .= $text;
        if ($t === '{' || (is_array($t) && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES))) {
            $depth++; $opened = true;
        } elseif ($t === '}') {
            $depth--;
            if ($opened && $depth === 0) break;
        }
    }
    if ($out === null || !$opened || $depth !== 0) { fwrite(STDERR, "FAIL: could not lift {$name} from {$file}\n"); exit(1); }
    eval($out);
};

// The ranges this change adds, plus ones that were already refused.
$new_ranges = [
    'carrier-grade NAT 100.64/10 (low end)'  => '100.64.0.1',
    'carrier-grade NAT 100.64/10 (high end)' => '100.127.255.254',
    'benchmarking 198.18/15'                 => '198.19.255.1',
    'IETF protocol 192.0.0/24'               => '192.0.0.8',
    'multicast 224/4'                        => '224.0.0.251',
    'reserved 240/4'                         => '240.0.0.1',
];
$old_ranges = [
    'loopback'      => '127.0.0.1',
    'private 10/8'  => '10.0.0.1',
    'metadata'      => '169.254.169.254',
];

// 1. The shared check itself.
foreach ($new_ranges + $old_ranges as $label => $ip) {
    $ok(!snap_ip_is_public($ip), "snap_ip_is_public refuses {$label} ({$ip})");
}
foreach (['::ffff:100.64.0.1' => 'CGNAT written as IPv4-mapped IPv6',
          '::ffff:6440:1'     => 'CGNAT written as IPv4-mapped IPv6 in hex',
          '::ffff:127.0.0.1'  => 'loopback written as IPv4-mapped IPv6',
          '::ffff:a9fe:a9fe'  => 'metadata written as IPv4-mapped IPv6 in hex',
          '::1'               => 'IPv6 loopback',
          'fe80::1'           => 'IPv6 link-local',
          'fd00::1'           => 'IPv6 unique-local',
          'not-an-ip'         => 'something that is not an address'] as $ip => $label) {
    $ok(!snap_ip_is_public($ip), "snap_ip_is_public refuses {$label} ({$ip})");
}
foreach (['1.1.1.1', '104.21.31.18', '192.0.123.250', '100.63.255.255', '100.128.0.0', '2606:4700::1111'] as $ip) {
    $ok(snap_ip_is_public($ip), "control: snap_ip_is_public allows the public address {$ip}");
}

// 2. Every named check, on every new range.
$lift('core/fediverse.php', 'sv_resolve_host_bounded');
$lift('core/fediverse.php', 'sv_resolve_public');
$lift('core/safe-remote-fetch.php', 'snap_safe_remote_target');
$lift('core/mesh-helpers.php', 'ms_is_safe_remote_url');
$lift('core/monthly-activity-summary.php', 'snap_monthly_public_url');
$lift('smack-multisite.php', 'snap_is_private_url', 'smack_multisite_is_private_url');
$lift('smack-multisite-stats.php', 'snap_is_private_url', 'smack_multisite_stats_is_private_url');
$lift('cron-directory-feeds.php', 'pbfeed_safe_target');

$refuses = [
    'sv_resolve_public (federation fetches)'   => static fn(string $u): bool => sv_resolve_public($u) === null,
    'snap_safe_remote_target'                  => static fn(string $u): bool => snap_safe_remote_target($u) === null,
    'ms_is_safe_remote_url (fleet mesh)'       => static fn(string $u): bool => ms_is_safe_remote_url($u) === false,
    'snap_monthly_public_url (monthly summary)' => static fn(string $u): bool => snap_monthly_public_url($u) === false,
    'smack-multisite.php private-URL check'    => static fn(string $u): bool => smack_multisite_is_private_url($u) === true,
    'smack-multisite-stats.php private-URL check' => static fn(string $u): bool => smack_multisite_stats_is_private_url($u) === true,
    'pbfeed_safe_target (directory feeds)'     => static fn(string $u): bool => pbfeed_safe_target($u) === null,
];
foreach ($refuses as $fn => $refused) {
    $all = true; $missed = [];
    foreach ($new_ranges + $old_ranges as $label => $ip) {
        if (!$refused('http://' . $ip . '/')) { $all = false; $missed[] = $ip; }
    }
    $ok($all, "{$fn} refuses every new range and the old ones" . ($missed ? ' (allowed: ' . implode(', ', $missed) . ')' : ''));
}

// Controls, only where the function stops before contacting the network.
$ok(is_array(sv_resolve_public('https://1.1.1.1/')), 'control: sv_resolve_public allows a public address');
$ok(is_array(snap_safe_remote_target('https://1.1.1.1/')), 'control: snap_safe_remote_target allows a public address');
$ok(ms_is_safe_remote_url('https://1.1.1.1/') === true, 'control: ms_is_safe_remote_url allows a public address');
$ok(snap_monthly_public_url('https://1.1.1.1/') === true, 'control: snap_monthly_public_url allows a public address');
$ok(smack_multisite_is_private_url('https://1.1.1.1/') === false, 'control: smack-multisite allows a public address');
$ok(smack_multisite_stats_is_private_url('https://1.1.1.1/') === false, 'control: smack-multisite-stats allows a public address');
$ok(is_array(pbfeed_safe_target('https://1.1.1.1/')), 'control: pbfeed_safe_target allows a public address');

// 3. SHAPE CHECKS, labelled as such. pbdir_verify_site goes on to connect when
// its check passes, so calling it cannot tell a refusal from a failed
// connection; and multisite-api.php's check is inline in an endpoint.
$dir = (string)file_get_contents($root . '/directory-api.php');
$ok(str_contains($dir, 'snap_ip_is_public($ip)'),
    'shape check: directory-api.php (pbdir_verify_site) judges the address with the shared check');
$api = (string)file_get_contents($root . '/core/multisite-api.php');
$ok(str_contains($api, 'snap_ip_is_public($img_ip)')
    && !preg_match('/filter_var\(\$img_ip,\s*FILTER_VALIDATE_IP,\s*FILTER_FLAG_NO_PRIV_RANGE/', $api),
    'shape check: multisite-api.php judges the image address with the shared check');

// 4. No caller is left on PHP's flags alone.
$left = [];
foreach (['core/fediverse.php', 'core/safe-remote-fetch.php', 'core/mesh-helpers.php', 'core/multisite-api.php',
          'core/monthly-activity-summary.php', 'directory-api.php', 'cron-directory-feeds.php',
          'smack-multisite.php', 'smack-multisite-stats.php'] as $f) {
    if (preg_match('/FILTER_FLAG_NO_PRIV_RANGE\s*\|\s*FILTER_FLAG_NO_RES_RANGE/', (string)file_get_contents($root . '/' . $f))) $left[] = $f;
}
$ok($left === [], 'shape check: none of the nine still uses PHP\'s range flags on its own' . ($left ? ' (still: ' . implode(', ', $left) . ')' : ''));

echo "\n";
if ($failures) {
    echo 'FAIL (' . count($failures) . ' of ' . $checks . " checks)\n";
    exit(1);
}
echo "PASS ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
