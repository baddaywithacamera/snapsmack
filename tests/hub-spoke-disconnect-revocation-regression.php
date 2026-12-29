<?php
declare(strict_types=1);

/**
 * SS-1054. Hub-side spoke removal must not forget a spoke while that spoke still
 * holds a live key.
 *
 * The hub's 'disconnect' handler POSTs multisite/disconnect to the spoke so the
 * spoke wipes its own node row (which revokes api_key_local / _remote / _backup
 * at once). It used to discard the curl result and DELETE the hub's record
 * regardless, so a spoke that was down, slow or erroring kept its row and a live
 * key while the hub reported "disconnected and removed" — a revocation the owner
 * believed happened but did not.
 *
 * SEAN, 28 December 2026 (room 22288, PM 22522), replaced the earlier rule that
 * kept the relationship when the spoke did not confirm: "remove and block it
 * from communicating with hub unless rejoined with proper signing". The hub now
 * removes its row whatever the spoke answers, ALWAYS records the removal as
 * confirmed or unconfirmed, claims a revocation only on the spoke's JSON
 * acknowledgement, and tells the owner how the spoke can rejoin. This is a
 * static check of the handler's shape; the executed proof, with a stand-in
 * spoke answering every way, is tests/ss1054-disconnect-needs-acknowledgement-
 * regression.php.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
function dc_test(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    {$what}\n"; }
    else     { $fail++; echo "  FAIL  {$what}\n"; }
}

$src = (string) file_get_contents($root . '/smack-multisite.php');

// Isolate the hub 'disconnect' handler body (not 'disconnect_hub': the closing
// ] after disconnect distinguishes them). Brace-walk from its opening brace.
$at = strpos($src, "if (isset(\$_POST['disconnect']))");
dc_test($at !== false, "the hub disconnect handler is present");

$body = '';
if ($at !== false) {
    $i = strpos($src, '{', $at);
    $depth = 0; $end = $i;
    for ($n = strlen($src); $i !== false && $i < $n; $i++) {
        if ($src[$i] === '{') $depth++;
        elseif ($src[$i] === '}') { $depth--; if ($depth === 0) { $end = $i; break; } }
    }
    $body = substr($src, $at, $end - $at + 1);
}

// It must read the spoke's HTTP status rather than discarding the result.
dc_test(str_contains($body, 'CURLINFO_HTTP_CODE'),
    "the handler captures the spoke's HTTP status (not fire-and-forget)");

// A revocation is claimed only on the spoke's JSON acknowledgement, not on a
// bare HTTP 200.
dc_test(str_contains($body, "(\$dc_ack['ok'] ?? null) === true") && str_contains($body, '$dc_code === 200'),
    "a confirmed revocation needs both HTTP 200 and the spoke's {\"ok\":true}");

// The hub removes its row (Sean, 28 Dec) and ALWAYS records how it ended.
dc_test(str_contains($body, 'DELETE FROM snap_multisite_nodes WHERE id'),
    "the hub removes its row for the spoke");
dc_test(str_contains($body, "'hub_disconnect'") && str_contains($body, "'hub_disconnect_unconfirmed'"),
    "the removal is recorded as confirmed or unconfirmed, never silently");

// An unconfirmed removal is reported to the owner, with the way back.
dc_test((bool) preg_match('/else\s*\{.*?\$err\s*=.*?password and 2FA/s', $body),
    "an unconfirmed removal sets \$err and says rejoining needs password and 2FA");

// The old fire-and-forget promise must be gone.
dc_test(!str_contains($body, 'regardless of whether the spoke responds'),
    "the old 'delete regardless' comment is gone");

echo "\n  {$pass} passed, {$fail} failed\n";
if ($fail > 0) {
    echo "Hub spoke disconnect revocation: FAIL ({$fail}).\n";
    exit(1);
}
echo "Hub spoke disconnect revocation: PASS ({$pass} assertions).\n";

// ===== SNAPSMACK EOF =====
