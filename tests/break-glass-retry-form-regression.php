<?php
declare(strict_types=1);

/**
 * Break-glass retry form regression: mistyping "BURN IT" (or a failed consume
 * where the card stays verified) must keep the confirmation form rendered below
 * the error banner instead of hiding the form behind the missing-card prompt.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
$src = (string)file_get_contents($root . '/break-glass.php');

$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$cond) { $fail++; }
};

$ok(!str_contains($src, '<?php elseif ($verified): ?>'),
    'break-glass.php does not hide the retry form behind elseif ($verified)');
$ok(str_contains($src, '<?php if (!$verified): ?>') && str_contains($src, '<?php if ($verified): ?>'),
    'break-glass.php gates missing-card instructions on !$verified and always renders form when $verified');

// Simulate the template rendering in both states:
// 1. $error set + $verified set (mistyped BURN IT) -> both error and retry form render
$render = static function (string $error, ?array $verified): string {
    if (!defined('SNAP_BREAK_GLASS_FILENAME')) {
        define('SNAP_BREAK_GLASS_FILENAME', 'BREAK-GLASS-CARD.sbc');
    }
    $_SESSION['break_glass_csrf'] = 'test-csrf-token';
    ob_start();
    if ($error): ?>
        <div class="error"><?php echo htmlspecialchars($error); ?></div>
        <?php if (!$verified): ?>
            <p>Put the genuine <code><?php echo SNAP_BREAK_GLASS_FILENAME; ?></code> in this site&rsquo;s web root without renaming it, then reload this page.</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($verified): ?>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['break_glass_csrf']); ?>">
            <input id="confirm" name="confirm" required autocomplete="off">
            <button type="submit">USE THE ONE-TIME CARD</button>
        </form>
    <?php endif;
    return (string)ob_get_clean();
};

$retryHtml = $render('Type BURN IT exactly to confirm total-lockout recovery.', [
    'site_name' => 'Test Site', 'username' => 'sean', 'generated_at' => '2026-12-09',
]);
$ok(str_contains($retryHtml, 'class="error"')
    && str_contains($retryHtml, '<form method="post"')
    && str_contains($retryHtml, 'name="confirm"')
    && !str_contains($retryHtml, 'Put the genuine'),
    'mistyped confirmation renders error AND retry form without missing-card message');

$missingHtml = $render('No Break-Glass Card is waiting in the site root.', null);
$ok(str_contains($missingHtml, 'class="error"')
    && str_contains($missingHtml, 'Put the genuine')
    && !str_contains($missingHtml, '<form method="post"'),
    'missing/invalid card renders error and missing-card message without form');

if ($fail > 0) { exit(1); }
echo "ALL PASS\n";
// ===== SNAPSMACK EOF =====
