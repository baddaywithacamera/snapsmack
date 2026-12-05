<?php
declare(strict_types=1);

/**
 * SS-1794 — no skin may drop a lightbox engine its published version had.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * Sean, 4 Dec 2026: "a lightbox is critical functionality that cannot ever be
 * left out." ALFRED 0.7.37 shipped without smack-alfred-archive (SS-1166).
 *
 * EXECUTED: the real core/skin-lightbox-contract.php rule. Then every skin's
 * dev manifest against tests/fixtures/skin-lightbox-baseline.json (the
 * published lightbox set per skin), so a drop fails at commit time. READ: the
 * packager runs the same rule against the PUBLISHED zip, fails closed when it
 * cannot read it, and does so before anything is written.
 */

$root = dirname(__DIR__);
$checks = 0; $fails = [];
$check = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

require_once $root . '/core/skin-lightbox-contract.php';

echo "\n-- the rule --\n";
$pub = ['version' => '0.7.37', 'require_scripts' => ['smack-alfred-archive', 'smack-lightbox', 'smack-other']];
$check('dropping a lightbox engine is refused, and the refusal names it and the published version',
    ($p = snapsmack_skin_lightbox_problem(['require_scripts' => ['smack-lightbox']], $pub)) !== ''
    && str_contains($p, 'smack-alfred-archive') && str_contains($p, '0.7.37') && !str_contains($p, 'smack-lightbox,'));
$check('keeping every lightbox engine passes, whatever else changes',
    snapsmack_skin_lightbox_problem(['require_scripts' => ['smack-lightbox', 'smack-alfred-archive']], $pub) === '');
$check('adding a lightbox engine is always allowed',
    snapsmack_skin_lightbox_problem(['require_scripts' => ['smack-lightbox', 'smack-alfred-archive', 'smack-grid-modal']], $pub) === '');
$check('a skin never published has nothing to lose',
    snapsmack_skin_lightbox_problem(['require_scripts' => []], null) === '');
$check('dropping a non-lightbox engine is not this rule\'s business',
    snapsmack_skin_lightbox_problem(['require_scripts' => ['smack-lightbox', 'smack-alfred-archive']], $pub) === '');
$check('an unreadable published package gets a plain refusal naming the file (fail closed, PM 12983)',
    str_contains(snapsmack_skin_lightbox_unreadable_problem('stanley', '0.3.3', '/releases/skins/stanley-0.3.3.zip'),
        'stanley 0.3.3 package was not found or could not be read at /releases/skins/stanley-0.3.3.zip'));
$inv = (string)file_get_contents($root . '/core/manifest-inventory.php');
$allRegistered = true;
foreach (snapsmack_skin_lightbox_handles() as $h) $allRegistered = $allRegistered && str_contains($inv, "'" . $h . "' => [");
$check('every handle the rule protects is a registered engine in core/manifest-inventory.php', $allRegistered);

echo "\n-- every skin on this branch keeps its published lightbox --\n";
$baseline = json_decode((string)file_get_contents($root . '/tests/fixtures/skin-lightbox-baseline.json'), true);
$check('the published-lightbox baseline exists and covers skins', is_array($baseline['skins'] ?? null) && count($baseline['skins']) > 20);
$drops = [];
foreach (($baseline['skins'] ?? []) as $slug => $entry) {
    $mf = $root . '/skins/' . $slug . '/manifest.json';
    $m = is_file($mf) ? json_decode((string)file_get_contents($mf), true) : null;
    if (!is_array($m)) continue; // a skin removed from the tree is a separate decision
    $problem = snapsmack_skin_lightbox_problem($m, ['version' => $entry['version'] ?? '', 'require_scripts' => $entry['lightbox'] ?? []]);
    if ($problem !== '') $drops[] = $slug . ': ' . $problem;
}
$check('no skin declares fewer lightbox engines than its published version'
    . ($drops ? ' — ' . implode(' | ', $drops) : ''), $drops === []);

echo "\n-- the packager asks the same question of the published package --\n";
$sc = (string)file_get_contents($root . '/smack-central/sc-skins.php');
$code = (string)preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $sc);
$gateAt = strpos($code, 'snapsmack_skin_lightbox_problem(');
$check('it reads the published zip for this skin and refuses when it cannot (fail closed)',
    str_contains($code, "\$published_zip = rtrim(RELEASES_DIR, '/') . '/skins/' . \$slug . '-' . \$published_version . '.zip';")
    && str_contains($code, 'snapsmack_skin_lightbox_unreadable_problem($slug, $published_version, $published_zip)'));
$check('it compares the candidate\'s OWN manifest.json, not the trimmed registry fields',
    str_contains($code, "\$candidate_raw = @file_get_contents(rtrim(\$skin_dir, '/') . '/manifest.json');"));
$check('the gate runs after the version check and before any screenshot is copied or zip written',
    $gateAt !== false
    && $gateAt > (int)strpos($code, 'This version is already published or older')
    && $gateAt < (int)strpos($code, 'snapsmack_skin_screenshot_package_plan(rtrim($skin_dir')
    && $gateAt < (int)strpos($code, '$zip->open($zip_path, ZipArchive::CREATE'));

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1794: a lightbox is never left out ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
