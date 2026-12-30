<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: preserve the canonical EOF marker below.

// SVG and JSON in a skin package are read by content before they are accepted
// (SECAUDIT 063 B). The real policy, core/skin-security-policy.php, is fed a
// package of good and bad files of each type; every bad one must be named and
// no good one may be. Every shipped skin must still pass these two checks.
$root = dirname(__DIR__);
require_once $root . '/core/skin-security-policy.php';
$checks = 0;
$fail = 0;
function sj_check(bool $ok, string $what): void {
    global $checks, $fail;
    $checks++;
    if (!$ok) $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
}

$dir = sys_get_temp_dir() . '/skin-svg-json-' . bin2hex(random_bytes(6));
mkdir($dir . '/assets', 0755, true);
$svg = static fn (string $body, string $head = ''): string =>
    $head . '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10">' . $body . '</svg>';

$good = [
    'assets/plain.svg' => $svg('<rect width="10" height="10" fill="#222"/>'),
    'assets/gradient.svg' => $svg('<defs><linearGradient id="g"><stop offset="0"/></linearGradient></defs><rect fill="url(#g)" width="5" height="5"/>'),
    'assets/local-use.svg' => $svg('<use href="#a"/><use xlink:href="sprite.svg#b"/><g id="a"/>'),
    'assets/data-image.svg' => $svg('<image href="data:image/png;base64,iVBORw0KGgo=" width="1" height="1"/>'),
    'assets/style-local.svg' => $svg('<style>.a{fill:url(#g)}</style><rect class="a" width="1" height="1"/>'),
    'assets/xml-decl.svg' => '<?xml version="1.0" encoding="UTF-8"?>' . $svg('<circle r="2"/>'),
    'help.json' => '{"title":"Help","sections":[{"heading":"A","body":"b"}]}',
    'config.json' => '[1, 2, {"three": null}]',
];
$bad = [
    'assets/script.svg' => [$svg('<script>alert(1)</script>'), 'svg-active-element'],
    'assets/onload.svg' => [$svg('<rect onload="alert(1)" width="1" height="1"/>'), 'svg-event-handler'],
    'assets/js-href.svg' => [$svg('<a href="javascript:alert(1)"><rect width="1" height="1"/></a>'), 'svg-script-uri'],
    'assets/js-href-spaced.svg' => [$svg('<a xlink:href=" java&#x09;script:alert(1)"><rect width="1" height="1"/></a>'), 'svg-script-uri'],
    'assets/remote-use.svg' => [$svg('<use href="https://evil.example/x.svg#a"/>'), 'svg-external-reference'],
    'assets/protocol-relative.svg' => [$svg('<image href="//evil.example/x.png" width="1" height="1"/>'), 'svg-external-reference'],
    'assets/remote-fill.svg' => [$svg('<rect fill="url(https://evil.example/p.svg#g)" width="1" height="1"/>'), 'svg-external-reference'],
    'assets/style-import.svg' => [$svg('<style>@import url(https://evil.example/a.css);</style>'), 'svg-external-reference'],
    'assets/foreign.svg' => [$svg('<foreignObject width="1" height="1"><div xmlns="http://www.w3.org/1999/xhtml">x</div></foreignObject>'), 'svg-active-element'],
    'assets/iframe.svg' => [$svg('<iframe xmlns="http://www.w3.org/1999/xhtml" src="x"/>'), 'svg-active-element'],
    'assets/entity.svg' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . $svg('<text>&x;</text>'), 'svg-doctype'],
    'assets/malformed.svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>', 'svg-malformed'],
    'assets/empty.svg' => ['', 'svg-malformed'],
    'assets/not-svg.svg' => ['<html xmlns="http://www.w3.org/1999/xhtml"><body/></html>', 'svg-root'],
    'broken.json' => ['{"title": "Help",}', 'json-malformed'],
    'truncated.json' => ['[1, 2', 'json-malformed'],
    'empty.json' => ['', 'json-malformed'],
];
try {
    file_put_contents($dir . '/manifest.json', json_encode(['schema_version' => 2, 'name' => 'Fixture']));
    foreach ($good as $rel => $body) file_put_contents($dir . '/' . $rel, $body);
    foreach ($bad as $rel => [$body]) file_put_contents($dir . '/' . $rel, $body);

    $byFile = [];
    foreach (snapsmack_skin_security_findings($dir, $root) as $f) {
        if (preg_match('/^(svg|json)-/', $f['type'])) $byFile[$f['file']][] = $f['type'];
    }
    foreach (array_keys($good) as $rel) {
        sj_check(!isset($byFile[$rel]), "good {$rel} is accepted" . (isset($byFile[$rel]) ? ' (got ' . implode(',', $byFile[$rel]) . ')' : ''));
    }
    foreach ($bad as $rel => [, $type]) {
        sj_check(in_array($type, $byFile[$rel] ?? [], true), "bad {$rel} is refused as {$type}"
            . (isset($byFile[$rel]) ? '' : ' (no finding)'));
    }
    $named = array_keys($byFile);
    sort($named);
    $expected = array_keys($bad);
    sort($expected);
    sj_check($named === $expected, 'exactly the bad files are named, nothing else');

    // Every shipped skin still passes both checks.
    $shipped = 0;
    $hits = [];
    foreach (glob($root . '/skins/*', GLOB_ONLYDIR) ?: [] as $skin) {
        $shipped++;
        foreach (snapsmack_skin_security_findings($skin, $root) as $f) {
            if (preg_match('/^(svg|json)-/', $f['type'])) $hits[] = basename($skin) . '/' . $f['file'] . ' ' . $f['type'];
        }
    }
    sj_check($shipped >= 30 && $hits === [], "all {$shipped} shipped skins pass the SVG and JSON checks" . ($hits ? ': ' . implode('; ', $hits) : ''));
} finally {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $entry) { $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname()); }
    @rmdir($dir);
}

echo $fail === 0 ? "Skin package SVG and JSON content: {$checks} checks passed.\n" : "{$fail} of {$checks} FAILED\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
