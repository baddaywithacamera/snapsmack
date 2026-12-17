<?php
declare(strict_types=1);
/**
 * SS-1975 and SS-1977. New Post said MISSION FAILURE for photographs it had stored, and
 * answered a desktop tool with a server error instead of the reason for a refusal.
 *
 *  - PHP 8.5 reports every imagedestroy() call, and the notice went out ahead of the
 *    word the uploader waits for. The call has done nothing since PHP 8.0.
 *  - A refusal drew the whole admin page. A tool has no admin session, so PHP stopped.
 *
 * The reply block is cut out of the page and RUN.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};
$calls = [];
foreach (array_merge(glob($root . '/*.php') ?: [], glob($root . '/core/*.php') ?: []) as $file) {
    foreach (token_get_all((string)file_get_contents($file)) as $token) {
        if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'imagedestroy') $calls[] = basename($file) . ':' . $token[2];
    }
}
$check('nothing that ships calls imagedestroy()' . ($calls ? ': ' . implode(', ', $calls) : ''), $calls === []);

$page = (string)file_get_contents($root . '/smack-post-solo.php');
$from = strpos($page, "// SS-1977:");
$to = strpos($page, '// Load categories, albums, and collections', (int)$from);
$check('the refusal reply is there, before the page is drawn', $from !== false && $to !== false && $to < strpos($page, "include 'core/admin-header.php'"));
$block = substr($page, (int)$from, (int)$to - (int)$from);
$run = static function (string $setup) use ($block): array {
    $file = tempnam(sys_get_temp_dir(), 'np');
    file_put_contents($file, "<?php register_shutdown_function(static function () { echo '|', http_response_code(); });\n\$_SERVER['REQUEST_METHOD'] = 'POST';\n{$setup}\n{$block}\necho 'PAGE';");
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file));
    unlink($file);
    return explode('|', $out) + ['', ''];
};
$tool = "define('SNAP_API_AUTH', true);";
$check('a tool gets the reason and a 422', $run("{$tool} \$post_error = 'Too big.';") === ['Too big.', '422']);
$check('so does an upload from the composer', $run("\$is_ajax_request = true; \$post_error = 'Too big.';") === ['Too big.', '422']);
[$text, $code] = $run($tool);
$check('a photograph that never arrived says so, with the size limits', str_starts_with($text, 'No photograph arrived.') && str_contains($text, (string)ini_get('post_max_size')) && $code === '422');
$check('a person in the browser still gets the page, with the message on it', $run("\$post_error = 'Too big.';")[0] === 'PAGE');
if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "SS-1975, SS-1977: New Post says what happened to the photograph\n";
// ===== SNAPSMACK EOF =====
