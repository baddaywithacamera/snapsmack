<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * No commit adds style to code (PM room 16394/16396, Sean's day-one rule).
 *
 * Two halves:
 *   1. tools/check-added-styles.php is exercised on synthetic diffs, so each
 *      kind of addition is proven to be refused and each lawful change to
 *      pass. The needles are assembled from pieces so this file cannot match
 *      itself (it is also outside the checked paths, under tests/).
 *   2. The repository's own history from the day the gate began is checked
 *      with --since. A commit made where the hook did not run (another
 *      machine, a worktree pointed at old hooks, --no-verify) still fails
 *      here, and the release flow runs this suite.
 */

$root = dirname(__DIR__);
require $root . '/tools/check-added-styles.php';

$failures = [];
$check = static function (bool $ok, string $what) use (&$failures): void {
    if (!$ok) $failures[] = $what;
};

$st = 'st' . 'yle';
$attr = static fn(string $v): string => $st . '="' . $v . '"';

/** A one-file unified diff with these removed and added lines. */
$diff = static function (string $file, array $minus, array $plus): string {
    $out = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -1 +1 @@\n";
    foreach ($minus as $l) $out .= '-' . $l . "\n";
    foreach ($plus as $l) $out .= '+' . $l . "\n";
    return $out;
};
$count = static fn(string $d): int => count(cas_diff_additions($d));

// --- refused -----------------------------------------------------------------
$check($count($diff('smack-x.php', [], ['<p ' . $attr('color:red') . '>x</p>'])) === 1,
    'a static style attribute added to an admin page was not refused');
$check($count($diff('core/x.php', [], ['<p ' . $st . '="<?php echo $w; ?>">'])) === 1,
    'a PHP-valued style attribute was not refused (it needs the reason trailer now)');
$check($count($diff('skins/a/layout.php', [], ['<' . $st . '>.a{color:red}</' . $st . '>'])) === 1,
    'a <style> block added to a template was not refused');
$check($count($diff('install.php', ['<p ' . $attr('color:red') . '>x</p>'], ['<p ' . $attr('color:blue') . '>x</p>'])) === 1,
    'swapping one inline style for a different one was not refused (the total-count gap)');
$check($count($diff('assets/js/a.js', [], ['el.' . $st . '.display = "none";'])) === 1,
    'an element.style assignment in JS was not refused');
$check($count($diff('assets/js/a.js', [], ['el.setAttribute("' . $st . '", v);'])) === 1,
    "setAttribute('style') in JS was not refused");
$check($count($diff('assets/js/a.js', [], ['html += \'<div class="r" ' . $attr('w') . '>\';'])) === 1,
    'a style attribute inside a JS markup string was not refused');
$check($count($diff('smack-x.php', [], ['<p ' . $st . '=color:red>x</p>'])) === 1,
    'an UNQUOTED style attribute was not refused');
$check($count($diff('assets/js/a.js', [], ['html += `<div class="r" ' . $st . '=\\`w\\`>`;'])) === 1,
    'a backtick-quoted style attribute inside a JS template was not refused');
$check($count($diff('tools/t/ui.py', [], ["lbl.setStyleSheet('color: #fff;')"])) === 1,
    'a Qt setStyleSheet with a style string was not refused');
$check($count($diff('tools/t/ui.py', [], ['card.setStyleSheet('])) === 1,
    'a multi-line Qt setStyleSheet literal was not refused');

// --- allowed -----------------------------------------------------------------
$line = '<p ' . $attr('color:red') . '>Snapsmack</p>';
$check($count($diff('install.php', [$line], [str_replace('Snapsmack', 'SNAPSMACK', $line)])) === 0,
    'editing the text on a line that already carried the same style was refused');
$check($count($diff('smack-x.php', ['<p ' . $attr('a:b') . '>'], ['   <p ' . $attr('a:b') . '>'])) === 0,
    're-indenting an existing styled line was refused');
$check($count($diff('assets/js/a.js', [], ['if (el.' . $st . '.display === "none") {'])) === 0,
    'READING element.style in a comparison was refused');
$check($count($diff('tools/t/ui.py', [], ['w.setStyleSheet(load_qss("ui.qss"))'])) === 0,
    'loading a .qss file through setStyleSheet was refused');
$check($count($diff('tools/t/ui.py', [], ['w.setStyleSheet("")'])) === 0,
    'clearing a stylesheet was refused');
$check($count($diff('tools/t/ui.py', [], ['ttk.Button(' . $st . '="Accent.TButton")'])) === 0,
    'a Python keyword argument named style was refused');
$check($count($diff('assets/css/admin.css', [], ['.a { color: red; }'])) === 0,
    'a CSS file was checked; that is where style belongs');
$check($count($diff('tests/x.php', [], ['<p ' . $attr('c:d') . '>'])) === 0,
    'tests/ was checked');
$check($count($diff('core/x.php', [], ['// e.g. <p ' . $attr('c:d') . '> is refused'])) === 0,
    'a whole comment line was refused');
$check($count($diff('core/x.php', [], ['$' . $st . ' = trim($x);'])) === 0,
    'a PHP variable named $style was refused');

$check($count($diff('core/monthly-activity-summary.php', [], ['$html .= \'<td ' . $attr('padding:8px') . '>\';'])) === 0,
    'the outgoing email body (PM 16397 exemption) was refused');
foreach (CAS_EXEMPT_FILES as $file => $reason) {
    $check(strlen(trim($reason)) >= 20, "exempt file {$file} has no real reason");
}
$check(count(CAS_EXEMPT_FILES) === 1,
    'the email exemption list changed size; each addition needs the PM\'s word and a reason');

// --- the exception -----------------------------------------------------------
$check(cas_trailer_reason("Subject\n\nInline-style: per-image aspect ratio from EXIF\n") !== null,
    'a reasoned Inline-style trailer was not accepted');
$check(cas_trailer_reason("Subject\n\nInline-style: ok\n") === null,
    'a trailer with no real reason (under ten characters) was accepted');
$check(cas_trailer_reason("Subject\n# Inline-style: in a git comment line\n") === null,
    'a trailer inside a git comment line was accepted');

// --- merges ------------------------------------------------------------------
$found = cas_diff_additions($diff('core/x.php', [], ['<p ' . $attr('a:b') . '>', '<p ' . $attr('c:d') . '>']));
$left = cas_subtract($found, [$found[0]]);
$check(count($left) === 1 && $left[0]['key'] === $found[1]['key'],
    'a merge did not subtract exactly the additions its merged commits accounted for');

// --- the hook is wired -------------------------------------------------------
$hook = (string)@file_get_contents($root . '/.githooks/commit-msg');
$check(str_contains($hook, 'check-added-styles.php') && str_contains($hook, '--staged'),
    '.githooks/commit-msg does not run tools/check-added-styles.php --staged');
$check(str_contains($hook, 'styles.returncode != 0'),
    '.githooks/commit-msg lets a commit through when the style checker itself fails');
$check(cas_commit_problems(str_repeat('0', 40)) !== [],
    'a commit the checker cannot read was passed as clean');

// --- reconciled historical commits -------------------------------------------
$check(count(CAS_RECONCILED_COMMITS) === 2,
    'CAS_RECONCILED_COMMITS must name only the two PM-approved reconciled commits');
foreach (CAS_RECONCILED_COMMITS as $sha => $reason) {
    $check((bool)preg_match('/^[0-9a-f]{40}$/', $sha) && strlen(trim($reason)) >= 20,
        "reconciled commit {$sha} has an invalid SHA or reason");
}
$reconciledSha = '3599428f95c27934c6c55c4530b91de9484c273b';
$sampleAdded = cas_diff_additions($diff('smack-forum.php', [], ['<form class="forum-search-form" ' . $attr('display:flex;') . '>']));
$check(count(cas_filter_reconciled($reconciledSha, $sampleAdded, 'HEAD', static fn(): string => '<form class="forum-search-form">')) === 0,
    'reconciled commit was not accepted when the added style is absent from target file');
$check(count(cas_filter_reconciled($reconciledSha, $sampleAdded, 'HEAD', static fn(): string => '<form class="forum-search-form" ' . $attr('display:flex;') . '>')) === 1,
    'reconciled commit was forgiven even though the added style is still present in target file');
$check(count(cas_filter_reconciled(str_repeat('a', 40), $sampleAdded, 'HEAD', static fn(): string => '<form class="forum-search-form">')) === 1,
    'an unlisted commit was forgiven by cas_filter_reconciled');
// --- the repository's own history since the gate began -----------------------
// 2026-12-12 02:50 UTC, when this gate was written. Older commits are older
// debt; see the tool's docblock.
const ADDED_STYLE_GATE_FROM = 1797045000;
[$gitCode] = cas_git(['rev-parse', '--git-dir']);
if ($gitCode === 0) {
    $check(count(cas_commit_problems($reconciledSha)) > 0,
        '--commit mode stayed strict and still flags the historical commit directly');
    ob_start();
    $code = cas_main(['check-added-styles.php', '--since', (string)ADDED_STYLE_GATE_FROM]);
    $report = (string)ob_get_clean();
    $check($code === 0, "commits since the gate began add style to code:\n" . $report);
} else {
    echo "not a git checkout: history half skipped\n";
}

if ($failures) {
    fwrite(STDERR, "FAIL added-inline-style gate:\n  - " . implode("\n  - ", $failures) . "\n");
    exit(1);
}
echo "Added-inline-style gate holds: 11 kinds refused, 11 lawful changes pass, trailer and merge rules hold, hook wired, history clean.\n";

// ===== SNAPSMACK EOF =====
