<?php
// SS-1026: CHAPLIN's PAGE TITLE size slider saved but changed nothing.
//
// Strict pages load assets/css/page-static.css AFTER the skin's style.css
// (core/public-runtime.php), and page-static.css sets a fixed clamp() on
// .static-page-title. CHAPLIN's rule had the same specificity, so the later
// clamp won. The blogroll title had a second fixed clamp in CHAPLIN's own file.
//
// This test resolves the cascade the way a browser does for the two title
// elements on a CHAPLIN page -- every font-size and margin declaration in both
// files whose selector matches, ranked by specificity and then by load order --
// and checks the winner. It does not just look for a selector string.

declare(strict_types=1);

$root = dirname(__DIR__);
$failures = [];
function ct_expect(bool $ok, string $msg): void { global $failures; if (!$ok) $failures[] = $msg; }

/** [selector, body] pairs for every top-level rule, comments stripped. @media blocks are skipped. */
function ct_rules(string $css): array {
    $css = preg_replace('#/\*.*?\*/#s', '', $css);
    $out = [];
    $depth = 0; $buf = ''; $sel = ''; $skip = false;
    $len = strlen($css);
    for ($i = 0; $i < $len; $i++) {
        $c = $css[$i];
        if ($c === '{') {
            if ($depth === 0) { $sel = trim($buf); $buf = ''; $skip = str_starts_with($sel, '@'); }
            else { $buf .= $c; }
            $depth++;
        } elseif ($c === '}') {
            $depth--;
            if ($depth === 0) { if (!$skip) $out[] = [$sel, $buf]; $buf = ''; }
            else { $buf .= $c; }
        } else { $buf .= $c; }
    }
    return $out;
}

/** Specificity of a simple selector chain as [ids, classes, types]. */
function ct_spec(string $sel): array {
    $ids = preg_match_all('/#[\w-]+/', $sel);
    $cls = preg_match_all('/\.[\w-]+|\[[^\]]*\]|:(?!:)[\w-]+/', $sel);
    $typ = preg_match_all('/(?:^|[\s>+~])([a-z][\w-]*)/i', $sel);
    return [$ids, $cls, $typ];
}

/** Does $sel match an element with $classes inside <body class="$bodyClasses">? Handles the shapes used here. */
function ct_matches(string $sel, array $classes, array $bodyClasses): bool {
    $parts = preg_split('/\s+/', trim($sel));
    $last = array_pop($parts);
    if (!preg_match('/^(?:h1)?((?:\.[\w-]+)+)$/', $last, $m)) return false;
    foreach (array_filter(explode('.', $m[1])) as $c) if (!in_array($c, $classes, true)) return false;
    foreach ($parts as $p) {
        if (!preg_match('/^body((?:\.[\w-]+)*)$/', $p, $bm)) return false;
        foreach (array_filter(explode('.', $bm[1])) as $c) if (!in_array($c, $bodyClasses, true)) return false;
    }
    return true;
}

/** The winning value of $prop for the element, across files in load order. */
function ct_winner(array $files, string $prop, array $classes, array $body): ?array {
    $best = null; $order = 0;
    foreach ($files as $label => $css) {
        foreach (ct_rules($css) as [$selList, $decls]) {
            $order++;
            if (!preg_match('/(?:^|;)\s*' . preg_quote($prop, '/') . '\s*:\s*([^;]+)/', $decls, $m)) continue;
            foreach (array_map('trim', explode(',', $selList)) as $sel) {
                if (!ct_matches($sel, $classes, $body)) continue;
                $cand = ['spec' => ct_spec($sel), 'order' => $order, 'value' => trim($m[1]), 'file' => $label, 'sel' => $sel];
                if ($best === null || $cand['spec'] > $best['spec']
                    || ($cand['spec'] == $best['spec'] && $cand['order'] > $best['order'])) $best = $cand;
            }
        }
    }
    return $best;
}

// Load order on a strict CHAPLIN static page: the skin first, the shared page stylesheet after it.
$files = [
    'skins/chaplin/style.css'   => (string)file_get_contents($root . '/skins/chaplin/style.css'),
    'assets/css/page-static.css' => (string)file_get_contents($root . '/assets/css/page-static.css'),
];
ct_expect($files['skins/chaplin/style.css'] !== '' && $files['assets/css/page-static.css'] !== '', 'both stylesheets must be readable');

// The load order itself is the premise: page-static is a required asset of strict static pages.
$runtime = (string)file_get_contents($root . '/core/public-runtime.php');
ct_expect(str_contains($runtime, "'asset:public:page-static'"), 'premise changed: strict static pages no longer load page-static.css; re-check this test');

$body = ['chaplin-v2', 'static-transmission'];
$titles = [
    'About (static page) title' => ['static-page-title'],
    'Blogroll title'            => ['blogroll-page-title'],
];
foreach ($titles as $name => $classes) {
    $w = ct_winner($files, 'font-size', $classes, $body);
    ct_expect($w !== null, "{$name}: no font-size rule matches at all");
    if ($w === null) continue;
    ct_expect(str_contains($w['value'], 'var(--chap-page-title-size'),
        "{$name}: font-size is decided by {$w['file']} '{$w['sel']}' = {$w['value']}, not by the PAGE TITLE size slider");
}

// SS-1910 must survive: the blogroll title keeps its own centred margin, not the static title's.
$m = ct_winner($files, 'margin', ['blogroll-page-title'], $body);
ct_expect($m !== null && str_contains($m['value'], 'auto'),
    'Blogroll title: margin is ' . ($m['value'] ?? 'unset') . ' from ' . ($m['sel'] ?? '-') . '; it must stay centred (auto), as SS-1910 set it');
$w = ct_winner($files, 'width', ['blogroll-page-title'], $body);
ct_expect($w !== null && str_contains($w['value'], '--static-content-width'),
    'Blogroll title: width is no longer the reading-lane width SS-1910 set');

// And the self-check: with CHAPLIN's rule unscoped, page-static.css must win -- i.e. this test can fail.
$unscoped = $files;
$unscoped['skins/chaplin/style.css'] = str_replace('body.chaplin-v2 .static-page-title', '.static-page-title', $unscoped['skins/chaplin/style.css']);
$w = ct_winner($unscoped, 'font-size', ['static-page-title'], $body);
ct_expect($w !== null && $w['file'] === 'assets/css/page-static.css',
    'self-check: the resolver did not reproduce the original fault with the scope removed, so it proves nothing');

if ($failures) {
    echo "FAIL (" . count($failures) . "):\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
echo "PASS: on a strict CHAPLIN page the PAGE TITLE size slider decides both titles' font-size over page-static.css; the blogroll title keeps its SS-1910 width and centring.\n";
// ===== SNAPSMACK EOF =====
