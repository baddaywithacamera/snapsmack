<?php
/**
 * SNAPSMACK — the remote-fetch guard refuses internal addresses (SS-2205).
 *
 * sv_resolve_public() is the check every federation fetch passes before it
 * connects: actor documents, inbox signers, forwarded posts, media. It must
 * refuse any address that reaches the server's own machine or private network,
 * however the address is written. This runs the REAL function, lifted out of
 * core/fediverse.php, on IP-literal URLs, so no DNS lookup is involved and the
 * result does not depend on the network the test runs on.
 *
 * A public address is the control: a guard that refused everything would pass
 * every refusal below, and fails here instead.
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

require_once $root . '/core/public-address.php'; // SS-2205: sv_resolve_public calls the shared check
$source = (string)file_get_contents($root . '/core/fediverse.php');
foreach (['sv_resolve_public', 'sv_resolve_host_bounded'] as $name) {
    $start = strpos($source, 'function ' . $name . '(');
    if ($start === false) { fwrite(STDERR, "FAIL: missing {$name} in core/fediverse.php\n"); exit(1); }
    $end  = strpos($source, "\nfunction ", $start + 1);
    $body = $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
    eval(substr($body, 0, strrpos($body, "\n}") + 2));
}

echo "SS-2205: the remote-fetch guard refuses internal addresses\n\n";

$refused = [
    'loopback 127.0.0.1'                 => 'http://127.0.0.1/',
    'loopback elsewhere in 127/8'        => 'http://127.5.5.5/',
    'the unspecified address 0.0.0.0'    => 'http://0.0.0.0/',
    'cloud metadata 169.254.169.254'     => 'http://169.254.169.254/latest/meta-data/',
    'link-local 169.254/16'              => 'http://169.254.1.1/',
    'private 10/8'                       => 'http://10.1.2.3/',
    'private 172.16/12'                  => 'http://172.16.0.1/',
    'private 192.168/16'                 => 'http://192.168.1.20/',
    'broadcast'                          => 'http://255.255.255.255/',
    'IPv6 loopback'                      => 'http://[::1]/',
    'IPv6 link-local fe80::/10'          => 'http://[fe80::1]/',
    'IPv6 unique-local fd00::/8'         => 'http://[fd00::1]/',
    'IPv6 unique-local fc00::/7'         => 'http://[fc00::1]/',
    'loopback written as IPv4-mapped IPv6' => 'http://[::ffff:127.0.0.1]/',
    'metadata written as IPv4-mapped IPv6' => 'http://[::ffff:169.254.169.254]/',
    'loopback written as one decimal number' => 'http://2130706433/',
    'loopback written in hex'            => 'http://0x7f000001/',
    'loopback written short, 127.1'      => 'http://127.1/',
    'the name localhost'                 => 'http://localhost/',
    'a file: URL'                        => 'file:///etc/passwd',
    'a gopher: URL'                      => 'gopher://example.com/',
];
foreach ($refused as $label => $url) {
    $ok(sv_resolve_public($url) === null, 'refuses ' . $label);
}

$public = sv_resolve_public('https://1.1.1.1/');
$ok(is_array($public) && ($public['ip'] ?? '') === '1.1.1.1'
    && ($public['pin'] ?? []) === ['1.1.1.1:443:1.1.1.1'],
    'control: a public address is allowed, and pinned to the IP that was checked');

echo "\n";
if ($failures) {
    echo 'FAIL (' . count($failures) . ' of ' . $checks . " checks)\n";
    exit(1);
}
echo "PASS ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
