<?php
// SS-1106: a comment avatar URL can come from a remote fediverse account. The
// community component printed it with htmlspecialchars() only, which escapes
// quotes but lets any scheme through. Both avatar prints now go through
// snap_escape_url(): http(s) or a same-site path only; anything else prints
// nothing and the initial placeholder is shown instead.

declare(strict_types=1);
$root = dirname(__DIR__);
require_once $root . '/core/skin-render-helpers.php';

$failures = [];
$check = static function (bool $ok, string $what) use (&$failures): void { if (!$ok) $failures[] = $what; };

foreach (['javascript:alert(1)', 'JAVASCRIPT:alert(1)', ' javascript:alert(1)', 'data:image/svg+xml,<svg/>', 'vbscript:x', '//evil.example/a.png'] as $bad) {
    $check(snap_escape_url($bad) === '', "a $bad avatar must print nothing");
}
$check(snap_escape_url('https://pixelfed.example/a.png') === 'https://pixelfed.example/a.png', 'an https avatar is kept');
$check(snap_escape_url('/img_uploads/avatars/u1.png') === '/img_uploads/avatars/u1.png', 'a same-site avatar path is kept');
$check(snap_escape_url('https://x.example/a.png?u="1"') === 'https://x.example/a.png?u=&quot;1&quot;', 'quotes are still escaped');

$src = (string)file_get_contents($root . '/core/community-component.php');
$check(str_contains($src, "require_once __DIR__ . '/skin-render-helpers.php'"), 'the component must load snap_escape_url()');
$check(!preg_match('/htmlspecialchars\(\$(c|community_user)\[\'avatar_url\'\]\)/', $src), 'an avatar URL is still printed with htmlspecialchars() alone');
$check(substr_count($src, "snap_escape_url(\$c['avatar_url'])") === 1 && substr_count($src, "snap_escape_url(\$community_user['avatar_url'])") === 1,
    'both avatar prints (comment list and the signed-in form) must use snap_escape_url()');
$check(substr_count($src, 'class="ss-avatar-placeholder"') >= 2, 'the initial placeholder must remain for refused or missing avatars');

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "community-avatar-url-validated-regression: OK\n";
// ===== SNAPSMACK EOF =====
