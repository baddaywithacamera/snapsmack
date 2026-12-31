<?php
/**
 * SS-2179 regression: Maintenance labels must stay Maintenance / System Maintenance
 * (not Site Upkeep) across both sidebars, smack-maintenance.php, and smack-help.php.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$checks = 0;

$assertTrue = static function (bool $cond, string $msg) use (&$checks): void {
    $checks++;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
};

$sidebar = file_get_contents($root . '/core/sidebar.php');
$pcSidebar = file_get_contents($root . '/core/sidebar-photochallenge.php');
$maint = file_get_contents($root . '/smack-maintenance.php');
$help = file_get_contents($root . '/smack-help.php');

$assertTrue($sidebar !== false && strpos($sidebar, '<a href="smack-maintenance.php">Maintenance</a>') !== false,
    'core/sidebar.php links smack-maintenance.php as Maintenance');
$assertTrue($sidebar !== false && stripos($sidebar, 'Site Upkeep') === false,
    'core/sidebar.php does not say Site Upkeep');

$assertTrue($pcSidebar !== false && strpos($pcSidebar, '<a href="smack-maintenance.php">Maintenance</a>') !== false,
    'core/sidebar-photochallenge.php links smack-maintenance.php as Maintenance');
$assertTrue($pcSidebar !== false && stripos($pcSidebar, 'Site Upkeep') === false,
    'core/sidebar-photochallenge.php does not say Site Upkeep');

$assertTrue($maint !== false && strpos($maint, '$page_title = "System Maintenance";') !== false,
    'smack-maintenance.php sets $page_title = "System Maintenance"');
$assertTrue($maint !== false && strpos($maint, '<h2>SYSTEM MAINTENANCE</h2>') !== false,
    'smack-maintenance.php renders <h2>SYSTEM MAINTENANCE</h2>');
$assertTrue($maint !== false && stripos($maint, 'Site Upkeep') === false,
    'smack-maintenance.php does not say Site Upkeep');

$assertTrue($help !== false && strpos($help, "'title'    => 'Maintenance',") !== false,
    'smack-help.php maintenance topic title is Maintenance');
$assertTrue($help !== false && strpos($help, '<h3>Database &amp; Asset Maintenance</h3>') !== false,
    'smack-help.php maintenance heading is Database & Asset Maintenance');
$assertTrue($help !== false && strpos($help, '<li>User Manager, Maintenance, Fingerprints &amp; Bans</li>') !== false,
    'smack-help.php overview list names Maintenance');
$assertTrue($help !== false && stripos($help, 'Site Upkeep') === false,
    'smack-help.php does not say Site Upkeep');

echo "PASS: ss2179 maintenance name regression ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
