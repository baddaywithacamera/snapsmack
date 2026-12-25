<?php
declare(strict_types=1);

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/**
 * Phones get the phone skin; large tablets get the desktop skin.
 *
 * Sean's rule, as the PM set it: a PHONE is routed to the mobile skin
 * (PHOTOGRAM for photo and carousel sites, TELEGRAM for SMACKTALK), and a
 * LARGE TABLET is NOT -- it receives the active desktop skin (e.g. GLIDE). The
 * decision is made by device class and site mode only; it must never be special
 * -cased on which desktop skin is active.
 *
 * snapsmack_is_mobile() is the device gate and is CALLED here for real against
 * representative user agents and the Sec-CH-UA-Mobile client hint. The public
 * selection block in index.php is also checked, bounded to itself, to prove it
 * keys on is_mobile() and site mode and names no desktop skin.
 */

$root = dirname(__DIR__);
require_once $root . '/core/constants.php';

$pass = 0; $fail = 0;
function cx(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    {$what}\n"; }
    else     { $fail++; echo "  FAIL  {$what}\n"; }
}

/** Set the request headers snapsmack_is_mobile() reads, then call it. */
function is_mobile_for(?string $ua, ?string $chMobile = null): bool {
    unset($_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_SEC_CH_UA_MOBILE']);
    if ($ua !== null) $_SERVER['HTTP_USER_AGENT'] = $ua;
    if ($chMobile !== null) $_SERVER['HTTP_SEC_CH_UA_MOBILE'] = $chMobile;
    return snapsmack_is_mobile();
}

cx(function_exists('snapsmack_is_mobile'), 'snapsmack_is_mobile() is available to call');

// Representative user agents.
$iphone      = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
$android_ph  = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
$ipad_modern = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';
$android_tab = 'Mozilla/5.0 (Linux; Android 13; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
$desktop     = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

echo "PHONES are mobile\n";
cx(is_mobile_for($iphone)     === true, 'an iPhone is a phone');
cx(is_mobile_for($android_ph) === true, 'an Android phone (UA carries the Mobile token) is a phone');

echo "\nLARGE TABLETS are NOT mobile (they keep the desktop skin)\n";
cx(is_mobile_for($ipad_modern) === false, 'a modern iPad (desktop-class UA, no Mobile token) is treated as desktop');
cx(is_mobile_for($android_tab) === false, 'an Android tablet (no Mobile token) is treated as desktop');
cx(is_mobile_for($desktop)     === false, 'a desktop browser is not a phone');

echo "\nThe Sec-CH-UA-Mobile client hint is authoritative\n";
cx(is_mobile_for($iphone, '?0') === false, 'Desktop-site on a phone (hint ?0) overrides the phone UA');
cx(is_mobile_for($desktop, '?1') === true, 'the phone hint ?1 is honoured regardless of UA');

echo "\nThe phone skins exist and are the configured mobile skins\n";
cx(defined('SNAPSMACK_MOBILE_SKIN') && SNAPSMACK_MOBILE_SKIN === 'photogram',
   'PHOTOGRAM is the default mobile skin');
cx(is_dir($root . '/skins/photogram'), 'the PHOTOGRAM skin is installed');
cx(is_dir($root . '/skins/telegram'), 'the TELEGRAM skin is installed');

echo "\nThe public selection keys on device and mode, with no per-desktop-skin exception\n";
// SS-1090: the selection moved out of index.php into core/constants.php so
// every public entry point asks the same function. It is CALLED here, not read.
cx(function_exists('snapsmack_mobile_skin_for_site') && function_exists('snapsmack_visitor_skin'),
   'the phone-skin selection functions are available to call');
$photo = ['site_mode' => 'photoblog'];
$essay = ['site_mode' => 'smacktalk'];
$carousel = ['site_mode' => 'carousel'];
$skin_for = static function (array $settings, string $active, ?string $ua, ?string $hint = null, bool $shell = false): string {
    is_mobile_for($ua, $hint);
    return snapsmack_visitor_skin($settings, $active, $shell);
};
cx(snapsmack_mobile_skin_for_site($photo) === 'photogram', 'a photoblog site\'s phone skin is PHOTOGRAM');
cx(snapsmack_mobile_skin_for_site($carousel) === 'photogram', 'a carousel site\'s phone skin is PHOTOGRAM');
cx(snapsmack_mobile_skin_for_site($essay) === 'telegram', 'a SMACKTALK site\'s phone skin is TELEGRAM');
cx($skin_for($photo, 'glide', $android_ph) === 'photogram', 'a phone on a photoblog site gets PHOTOGRAM');
cx($skin_for($essay, 'alfred', $iphone) === 'telegram', 'a phone on a SMACKTALK site gets TELEGRAM');
cx($skin_for($essay, 'alfred', $android_ph, '?0') === 'alfred', 'Desktop site on a phone (hint ?0) keeps the desktop skin');
cx($skin_for($photo, 'glide', $android_tab) === 'glide', 'an Android tablet keeps the desktop skin');
cx($skin_for($essay, 'alfred', $ipad_modern) === 'alfred', 'a modern iPad keeps the desktop skin');
cx($skin_for($photo, 'glide', $desktop) === 'glide', 'a desktop keeps the desktop skin');
cx($skin_for($essay, 'alfred', $android_tab, '?0', true) === 'telegram', 'the front controller\'s installed-app flag selects the phone skin');

$cst = (string)file_get_contents($root . '/core/constants.php');
$at  = strpos($cst, 'function snapsmack_mobile_skin_for_site(');
cx($at !== false, 'the mobile-skin selection was located in core/constants.php');
$end = $at === false ? false : strpos($cst, "\n}\n", (int)strpos($cst, 'function snapsmack_visitor_skin(', (int)$at));
cx($end !== false, 'and it ends with snapsmack_visitor_skin()');
$block = ($at === false || $end === false) ? '' : substr($cst, (int)$at, (int)$end - (int)$at + 3);
cx(str_contains($block, 'snapsmack_is_mobile()'),
   'the selection gates on snapsmack_is_mobile() (the phone/large-tablet decision)');
// No desktop skin slug may appear: the routing is device plus mode, never a
// per-skin exception. Checked against the skins actually installed.
$deskExceptions = [];
foreach (glob($root . '/skins/*', GLOB_ONLYDIR) ?: [] as $dir) {
    $slug = basename($dir);
    if ($slug === 'photogram' || $slug === 'telegram') continue;
    if (str_contains($block, "'" . $slug . "'")) $deskExceptions[] = $slug;
}
cx($deskExceptions === [],
   'no desktop skin is named in the selection (no skin-specific exception)'
   . ($deskExceptions === [] ? '' : ': ' . implode(', ', $deskExceptions)));

echo "\nEvery public entry point asks the one function, and none keeps its own copy\n";
foreach (['index.php', 'albums.php', 'archive.php', 'blogroll.php', 'collection.php', 'collections.php',
          'page.php', 'photochallenge-board.php', 'privacy-policy.php', 'core/admin-content-preview.php'] as $rel) {
    $code = '';
    foreach (token_get_all((string)file_get_contents($root . '/' . $rel)) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
        $code .= is_array($t) ? $t[1] : $t;
    }
    cx(str_contains($code, 'snapsmack_visitor_skin(') && !str_contains($code, '= SNAPSMACK_MOBILE_SKIN'),
       "{$rel} chooses the phone skin through snapsmack_visitor_skin() only");
}

echo "\n{$pass} checks, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
// ===== SNAPSMACK EOF =====
