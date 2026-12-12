<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
/**
 * SS-1911: CALENDAR STARTS OPEN must open the panel on strict skins.
 *
 * archive.php loads ss-archive-state.js, which puts data-archive-calendar on
 * <html>; ss-engine-calendar.js opens the panel from it. Strict skins never
 * load that script, so from CHAPLIN 0.2.17 (46f412a27) the setting only lit
 * the C button. The shared controls print the server's resolved state on the
 * button (aria-pressed), and the engine now reads it when the attribute is
 * missing. Measured in Chromium on the live archive with the button marked
 * open: panel open with the fix, shut without it, shut when marked closed
 * (opaudits/evidence/1040d-archive-controls/).
 */
$root = dirname(__DIR__);
$fail = 0;
function cso(bool $ok, string $what): void { global $fail; echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n"; if (!$ok) $fail++; }
$js = (string)@file_get_contents($root . '/assets/js/ss-engine-calendar.js');
$helpers = (string)@file_get_contents($root . '/core/skin-render-helpers.php');
cso(str_contains($helpers, "' aria-pressed=\"' . (!empty(\$calendar['open']) ? 'true' : 'false') . '\"'"),
    'the shared archive controls print the resolved open state on the C button');
$init = strpos($js, "var initialState = document.documentElement.getAttribute('data-archive-calendar');");
$fallback = strpos($js, "stateBtn.getAttribute('aria-pressed') === 'true'");
$open = strpos($js, "if (initialState === 'open') {");
cso($init !== false && $fallback !== false && $open !== false && $init < $fallback && $fallback < $open,
    'the engine falls back to the button state before deciding to open');
cso(str_contains($js, 'if (!initialState) {'), 'the <html> attribute still wins where a page sets it (archive.php)');
echo $fail === 0 ? "Calendar starts open on strict skins: PASS\n" : "Calendar starts open on strict skins: FAIL ({$fail}).\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
