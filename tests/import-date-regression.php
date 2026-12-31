<?php
/**
 * Imported photographs must carry their own date, not the import time
 * (foreverphotograph.ing, 2026-09-11: old scans on top of a newest-first feed).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
function id_check(string $label, bool $ok): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$label}\n"); exit(1); }
    echo "PASS {$label}\n";
}
$api = file_get_contents(__DIR__ . '/../core/flkrfckr-api.php');
$extract_fn = static function (string $name) use ($api): string {
    $start = strpos((string)$api, "function {$name}(");
    if ($start === false) return '';
    $depth = 0;
    $started = false;
    $len = strlen((string)$api);
    for ($i = $start; $i < $len; $i++) {
        $ch = $api[$i];
        if ($ch === '{') { $depth++; $started = true; }
        elseif ($ch === '}') {
            $depth--;
            if ($started && $depth === 0) {
                return substr((string)$api, $start, $i - $start + 1);
            }
        }
    }
    return '';
};
foreach (['flkrfckr_exif_date', 'flkrfckr_validate_date', 'flkrfckr_resolve_import_date'] as $fn) {
    $code = $extract_fn($fn);
    id_check("extract {$fn}", $code !== '');
    eval($code);
}
id_check('import API uses flkrfckr_resolve_import_date', strpos((string)$api, 'flkrfckr_resolve_import_date(') !== false);
id_check('import with no caller date gets EXIF date',
    flkrfckr_resolve_import_date('', '/some.jpg', static fn(): string => '2004-08-15 11:22:33') === '2004-08-15 11:22:33');
$before = date('Y-m-d H:i:s');
$stamped = flkrfckr_resolve_import_date('', '/some.jpg', static fn(): ?string => null);
$after = date('Y-m-d H:i:s');
id_check('import with neither caller date nor EXIF stamps now',
    $stamped >= $before && $stamped <= $after);
id_check('EXIF helper prefers DateTimeOriginal and rejects 0000 dates', strpos($api, "['EXIF', 'DateTimeOriginal'], ['EXIF', 'DateTimeDigitized'], ['IFD0', 'DateTime']") !== false && strpos($api, "(int)\$m[1] >= 1900") !== false);
$rep = file_get_contents(__DIR__ . '/../repair-image-dates.php');
id_check('repair script is CLI only', strpos($rep, "php_sapi_name() !== 'cli'") !== false);
id_check('repair script is dry-run unless --apply', strpos($rep, "\$apply  = array_key_exists('apply', \$opts);") !== false && strpos($rep, 'Dry run only. Re-run with --apply') !== false);
id_check('repair script never touches sort_order', strpos($rep, 'sort_order') !== false && strpos($rep, "UPDATE snap_images SET img_date = ? WHERE id = ?") !== false && strpos($rep, 'SET sort_order') === false);
id_check('repair script requires a window', strpos($rep, 'Give the window: --since=') !== false);
$repo = file_get_contents(__DIR__ . '/../core/public-repository.php');
id_check('CMS stream preserves manual order before newest fallback', strpos($repo, 'CASE WHEN sort_order>0 THEN 1 ELSE 0 END ASC,sort_order ASC,id DESC') !== false);
echo "PASS: import date regression\n";
// ===== SNAPSMACK EOF =====
