<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: keep the canonical last line.

// SS-1926: Network alert page and API must describe manual source-count checks
// and per-address rate limiting, with no stale "auto-escalation" claims.
$root = dirname(__DIR__);
$alertPage = (string)file_get_contents($root . '/smack-central/sc-network-alert.php');
$apiFile   = (string)file_get_contents($root . '/smack-central/sc-network-api.php');

$fails = [];
$assert = static function (string $label, bool $ok) use (&$fails): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fails[] = $label;
    }
};

$assert('sc-network-alert.php removes auto-escalation wording',
    stripos($alertPage, 'auto-escalation') === false);
$assert('sc-network-alert.php keeps manual Set Alert Level buttons',
    str_contains($alertPage, 'Set GREEN')
    && str_contains($alertPage, 'Set YELLOW (slow)')
    && str_contains($alertPage, 'Set YELLOW (fast)'));
$assert('sc-network-alert.php describes manual decision on recent report count',
    str_contains($alertPage, 'Check Recent Report Count')
    && str_contains($alertPage, 'consider setting yellow_fast manually')
    && str_contains($alertPage, 'alert level is set manually'));
$assert('sc-network-api.php REMOTE_ADDR comment cites per-address rate limit without auto-escalation',
    stripos($apiFile, 'auto-escalation') === false
    && str_contains($apiFile, 'per-address rate limit'));

if ($fails !== []) {
    fwrite(STDERR, 'Failures: ' . implode(', ', $fails) . "\n");
    exit(1);
}
exit(0);
// ===== SNAPSMACK EOF =====
