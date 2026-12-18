<?php
// SNAPSMACK_EOF_HEADER
// ===== SNAPSMACK EOF ===== follows the last assertion.
//
// SS-2035: a stylesheet header that quoted the end-of-file marker closed its own comment early,
// and the browser threw away the first rule after it (.snap-lede, .ss-ai-enrich-row). Remove every
// comment the way a browser does; nothing comment-like may be left over in a CMS stylesheet.
// Skin stylesheets are their own lane and are listed in the ticket.

$root = dirname(__DIR__);
$fail = 0;
$files = glob($root . '/assets/css/*.css') ?: [];
$checked = 0;
foreach ($files as $file) {
    $css = (string)file_get_contents($file);
    $left = preg_replace('~/\*.*?\*/~s', '', $css);
    $checked++;
    if (str_contains((string)$left, '*/')) {
        echo 'FAIL ' . basename($file) . ": a comment closes early, so the rule after it is lost\n";
        $fail++;
    }
}

// The two files the ticket named now keep their first rule: it is the first thing left.
foreach (['shortcodes.css' => '.snap-lede', 'ss-engine-ai-enrichment.css' => '.ss-ai-enrich-row'] as $name => $selector) {
    $left = ltrim((string)preg_replace('~/\*.*?\*/~s', '', (string)file_get_contents($root . '/assets/css/' . $name)));
    if (!str_starts_with($left, $selector)) {
        echo "FAIL {$name}: the first rule a browser reads is not {$selector}\n";
        $fail++;
    } else {
        echo "PASS {$name}: the first rule a browser reads is {$selector}\n";
    }
}

if ($checked < 20) { echo "FAIL only {$checked} CMS stylesheets found\n"; $fail++; }
echo $fail === 0 ? "PASS all {$checked} CMS stylesheets keep every rule.\n" : "{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
