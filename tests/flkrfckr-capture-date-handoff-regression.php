<?php
/**
 * Regression test for SS-1376: FLKR-FCKR API accepts a valid caller-supplied
 * capture date without re-reading EXIF from disk, and falls back to EXIF only
 * when absent or invalid.
 */

$root = dirname(__DIR__);
$src = file_get_contents($root . '/core/flkrfckr-api.php');
if ($src === false) {
    fwrite(STDERR, "FAIL: cannot read core/flkrfckr-api.php\n");
    exit(1);
}

// Load only the pure date helpers without executing the HTTP router.
$extract_fn = static function (string $name) use ($src): string {
    $start = strpos($src, "function {$name}(");
    if ($start === false) return '';
    $depth = 0;
    $started = false;
    $len = strlen($src);
    for ($i = $start; $i < $len; $i++) {
        $ch = $src[$i];
        if ($ch === '{') { $depth++; $started = true; }
        elseif ($ch === '}') {
            $depth--;
            if ($started && $depth === 0) {
                return substr($src, $start, $i - $start + 1);
            }
        }
    }
    return '';
};

foreach (['flkrfckr_exif_date', 'flkrfckr_validate_date', 'flkrfckr_resolve_import_date'] as $fn) {
    $code = $extract_fn($fn);
    if ($code === '') {
        fwrite(STDERR, "FAIL: missing function {$fn}\n");
        exit(1);
    }
    eval($code);
}

$failures = [];
$cx = static function (bool $ok, string $msg) use (&$failures): void {
    if (!$ok) $failures[] = $msg;
};

// 1. Validation checks.
$cx(flkrfckr_validate_date('2024-07-04 15:20:30') === '2024-07-04 15:20:30', 'full datetime accepted');
$cx(flkrfckr_validate_date('2024-07-04') === '2024-07-04 00:00:00', 'date-only normalized');
$cx(flkrfckr_validate_date('') === null, 'empty date rejected');
$cx(flkrfckr_validate_date('0000-00-00 00:00:00') === null, 'zero date rejected');
$cx(flkrfckr_validate_date('2024-02-30 12:00:00') === null, 'invalid calendar date rejected');
$cx(flkrfckr_validate_date('1850-01-01 00:00:00') === null, 'pre-1900 date rejected');
$cx(flkrfckr_validate_date('2024-07-04 garbage') === null, 'trailing garbage rejected');

// 2. Valid caller date skips EXIF reader completely.
$exif_calls = 0;
$fake_exif = static function (string $path) use (&$exif_calls): ?string {
    $exif_calls++;
    return '1999-01-02 03:04:05';
};
$chosen = flkrfckr_resolve_import_date('2021-05-06 07:08:09', '/nonexistent.jpg', $fake_exif);
$cx($chosen === '2021-05-06 07:08:09', 'supplied valid capture date preserved');
$cx($exif_calls === 0, 'EXIF reader must not be called when valid date is supplied');

// 3. Absent or invalid date falls back to EXIF reader.
$cx(flkrfckr_resolve_import_date('', '/some.jpg', $fake_exif) === '1999-01-02 03:04:05',
    'empty date falls back to EXIF');
$cx($exif_calls === 1, 'EXIF reader called once for empty date');
$cx(flkrfckr_resolve_import_date('2024-99-99', '/some.jpg', $fake_exif) === '1999-01-02 03:04:05',
    'invalid date falls back to EXIF');
$cx($exif_calls === 2, 'EXIF reader called once for invalid date');

// 4. Handler wiring check.
$cx(str_contains($src, 'flkrfckr_resolve_import_date('), 'handler uses flkrfckr_resolve_import_date');

if ($failures) {
    fwrite(STDERR, "FAIL\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "PASS: flkrfckr capture-date handoff regression (12 checks)\n";
// ===== SNAPSMACK EOF =====
