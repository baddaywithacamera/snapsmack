<?php
/**
 * Job 1 (23420) regression: Desktop Tools admin page lists SNAP HQ and removes
 * or disables the dead 404 zip links, marking unavailable tools plainly.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/tools-card.php';

$src = file_get_contents(dirname(__DIR__) . '/smack-tools.php');
$checks = 0;
$assert = static function (bool $ok, string $msg) use (&$checks): void {
    $checks++;
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
};

$assert($src !== false, 'smack-tools.php is readable');
$assert(strpos($src, "'name'         => 'SNAP HQ'") !== false, 'SNAP HQ entry is listed on Desktop Tools');
$assert(strpos($src, '0.7.64') === false, 'SNAP HQ has no hard-coded version badge');
$assert(strpos($src, 'Installing and updating apps from inside SNAP HQ is on the way.') !== false,
    'SNAP HQ description uses future wording without claiming present install');
$assert(strpos($src, 'smackyourbatchup.zip') === false, 'dead 404 link smackyourbatchup.zip removed');
$assert(strpos($src, 'smackupyourbackup.zip') === false, 'dead 404 link smackupyourbackup.zip removed');
$assert(strpos($src, 'tyswy.zip') === false, 'dead 404 link tyswy.zip removed');

$noVersionHtml = snapsmack_render_tool_card([
    'name'         => 'SNAP HQ',
    'version'      => '',
    'platform'     => 'Windows (64-bit)',
    'download_url' => '',
    'available'    => false,
    'description'  => 'Launcher and update hub.',
    'requires'     => 'Windows 10/11 (64-bit)',
]);
$assert(strpos($noVersionHtml, 'tool-version-badge') === false,
    'rendering a card with an empty version omits the version badge');
$assert(strpos($noVersionHtml, 'NOT AVAILABLE YET') !== false,
    'rendering an unavailable card displays NOT AVAILABLE YET');

$versionedHtml = snapsmack_render_tool_card([
    'name'         => 'Test Tool',
    'version'      => '1.2.3',
    'platform'     => 'Windows (64-bit)',
    'download_url' => 'https://example.com/tool.zip',
    'available'    => true,
    'description'  => 'Test description.',
    'requires'     => 'Windows 10/11',
]);
$assert(strpos($versionedHtml, '<code class="slug-display tool-version-badge">v1.2.3</code>') !== false,
    'rendering a card with a version displays the version badge');
$assert(strpos($versionedHtml, '↓ DOWNLOAD') !== false,
    'rendering an available card with a URL displays the download link');

echo "PASS: job1 smack-tools HQ regression ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
