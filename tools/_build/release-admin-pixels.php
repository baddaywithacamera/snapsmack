<?php
/**
 * The admin screenshot gate in the release runner (SS-1780).
 *
 * Unasked admin layout changes kept reaching the owner's sites. Codex built
 * tools/browser-tests/admin-pixel-gate.cjs: five admin pages at three widths,
 * compared pixel for pixel against approved screenshots in
 * tools/browser-tests/baselines/admin/. The PM approved the first 15 on
 * 2026-12-04 ("establish current dev geometry across five admin routes and
 * three widths before the next admin CSS change"). This file is how a release
 * proves it ran that gate.
 *
 * WHEN IT IS REQUIRED.
 *   - Every STABLE release.
 *   - A D build only when something that draws the admin changed since the
 *     previous development tag (rf_admin_pixel_scope below). A D build that
 *     touches no admin file is not slowed by a fixture it cannot fail.
 *
 * WHAT THE NOTE BINDS. The run passed, it covered 15 screenshots, and the
 * baselines it compared against, by one SHA-256 over every baseline file. The
 * gate check recomputes that hash from the files in the tree, so a baseline
 * swapped after the run -- or a run against some other set -- is refused.
 *
 * The gate itself and its baselines belong to Codex (browser tests). This file
 * only runs it and checks the record.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/** Approved screenshots: five pages x three widths. */
const RF_ADMIN_PIXEL_COUNT = 15;

function rf_admin_pixel_baseline_dir(): string
{
    return dirname(__DIR__) . '/browser-tests/baselines/admin';
}

/**
 * One hash over the approved set: every PNG and environment.json, by name and
 * content. '' when the set is not complete (not exactly 15 PNGs plus the
 * environment file), which the gate treats as "no baselines".
 */
function rf_admin_pixel_baseline_sha256(?string $dir = null): string
{
    $dir = $dir ?? rf_admin_pixel_baseline_dir();
    $pngs = glob($dir . '/*.png') ?: [];
    $env = $dir . '/environment.json';
    if (count($pngs) !== RF_ADMIN_PIXEL_COUNT || !is_file($env)) return '';
    $files = array_merge($pngs, [$env]);
    $lines = [];
    foreach ($files as $file) {
        $lines[basename($file)] = basename($file) . ':' . hash_file('sha256', $file);
    }
    ksort($lines, SORT_STRING);
    return hash('sha256', implode("\n", $lines));
}

/**
 * The changed files that draw the admin. The admin stylesheets and themes, the
 * admin pages (smack-*.php), the shared admin chrome in core, and the
 * baselines themselves (a baseline change must be shown to pass).
 *
 * @param string[] $changed paths relative to the repository root
 * @return string[]
 */
function rf_admin_pixel_scope(array $changed): array
{
    $hits = [];
    foreach ($changed as $path) {
        $path = str_replace('\\', '/', trim((string)$path));
        if ($path === '') continue;
        if (preg_match('~^assets/css/admin-[^/]+\.css$~', $path)
            || str_starts_with($path, 'assets/adminthemes/')
            || preg_match('~^smack-[^/]+\.php$~', $path)
            || preg_match('~^core/(admin-[^/]+|sidebar)\.php$~', $path)
            || str_starts_with($path, 'tools/browser-tests/baselines/admin/')) {
            $hits[] = $path;
        }
    }
    sort($hits, SORT_STRING);
    return array_values(array_unique($hits));
}

/**
 * Is the admin screenshot record in a gate note complete and bound to the
 * baselines in the tree? '' when it is.
 */
function rf_admin_pixel_note_problem(array $gate, ?string $baselineSha = null): string
{
    $baselineSha = $baselineSha ?? rf_admin_pixel_baseline_sha256();
    if ($baselineSha === '') {
        return 'the admin screenshot gate has no approved baselines: tools/browser-tests/baselines/admin/ '
            . 'must hold the 15 approved PNGs and environment.json (SS-1780)';
    }
    if (($gate['admin_pixels'] ?? null) !== 'pass') {
        return 'release-gate note field admin_pixels must be "pass" (the admin screenshot gate, SS-1780)';
    }
    if (($gate['admin_pixels_count'] ?? null) !== RF_ADMIN_PIXEL_COUNT) {
        return 'release-gate note must record all ' . RF_ADMIN_PIXEL_COUNT . ' admin screenshots';
    }
    if (($gate['admin_pixels_baseline_sha256'] ?? null) !== $baselineSha) {
        return 'the admin screenshot record does not match the approved baselines in the tree; '
            . 'run the gate again against these baselines';
    }
    return '';
}

/**
 * Run the gate against the approved baselines and return the fields a note
 * records. The fixture needs local Apache, PHP and MariaDB; their folders come
 * from SNAPSMACK_ADMIN_PIXEL_APACHE, SNAPSMACK_ADMIN_PIXEL_PHP and
 * SNAPSMACK_ADMIN_PIXEL_MARIADB, and Python from SNAPSMACK_ADMIN_PIXEL_PYTHON,
 * which must be the full path to python.exe. Refuses, never skips, when any
 * of them is missing.
 *
 * NO DEFAULT PYTHON. The first version defaulted to "py -3.10", as the gate's
 * README runs it by hand. Started from PHP on Windows, the py launcher handed
 * Python a malformed script argument and the run failed (Codex measured it on
 * the release host). A default that fails there is worse than none, so the
 * release host must name its python.exe.
 *
 * @param callable $run   rf_run-shaped: (array $args) => string, fails on error
 * @param callable $fail  rf_fail-shaped: (string $message) => never
 * @param ?string  $baselineDir  tests only; the release always uses the tree's
 */
function rf_admin_pixel_capture(string $commit, callable $run, callable $fail, ?string $baselineDir = null): array
{
    if (!preg_match('/^[0-9a-f]{40}$/', $commit)) $fail('admin screenshot run must be bound to a full commit SHA');
    $baselineSha = rf_admin_pixel_baseline_sha256($baselineDir);
    if ($baselineSha === '') {
        $fail('the admin screenshot gate has no approved baselines in tools/browser-tests/baselines/admin/ (SS-1780)');
    }
    $paths = [];
    foreach (['apache' => 'SNAPSMACK_ADMIN_PIXEL_APACHE', 'php' => 'SNAPSMACK_ADMIN_PIXEL_PHP',
              'mariadb' => 'SNAPSMACK_ADMIN_PIXEL_MARIADB'] as $flag => $var) {
        $value = trim((string)getenv($var));
        if ($value === '' || !is_dir($value)) {
            $fail("the admin screenshot gate needs {$var} set to the local {$flag} folder "
                . "(see tools/browser-tests/README.md, Admin screenshot baseline gate)");
        }
        $paths[$flag] = $value;
    }
    $python = trim((string)getenv('SNAPSMACK_ADMIN_PIXEL_PYTHON'));
    if ($python === '' || !is_file($python)) {
        $fail('the admin screenshot gate needs SNAPSMACK_ADMIN_PIXEL_PYTHON set to the full path of '
            . 'python.exe (Python with PyMySQL and Pillow); the py launcher fails when PHP starts it');
    }
    // A fresh folder per run: the gate's evidence (actual, expected and diff
    // PNGs, differences.json) is never mixed with an earlier run's.
    $output = dirname(__DIR__, 2) . '/outputs/admin-pixel-gate/' . $commit . '-' . gmdate('Ymd\THis\Z');
    $run(array_merge([$python], [
        dirname(__DIR__) . '/browser-tests/admin-pixel-fixture.py',
        '--apache', $paths['apache'], '--php', $paths['php'], '--mariadb', $paths['mariadb'],
        '--output', $output,
    ]));
    // The run compared against the files that were there when it started; if
    // anything changed them meanwhile, the record would name the wrong set.
    if (rf_admin_pixel_baseline_sha256($baselineDir) !== $baselineSha) {
        $fail('the admin baselines changed while the screenshot gate was running');
    }
    return [
        'admin_pixels' => 'pass',
        'admin_pixels_count' => RF_ADMIN_PIXEL_COUNT,
        'admin_pixels_baseline_sha256' => $baselineSha,
        'admin_pixels_output' => $output,
    ];
}

// ===== SNAPSMACK EOF =====
