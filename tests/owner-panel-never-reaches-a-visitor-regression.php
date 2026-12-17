<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * BEATBOX's tuning panel was on every page for everybody. A skin that declares
 * features.owner_panel gets it only for a signed-in administrator, and the server
 * decides: the panel is not in a visitor's page at all, rather than hidden in it.
 *
 * Each viewer is a separate process with a real session file, as on a site.
 */
$root = dirname(__DIR__);

if (($argv[1] ?? '') === 'view') {
    define('SNAPSMACK_SKIN_RENDER', true);
    define('BASE_URL', '/');
    require_once $root . '/core/trusted-html.php';
    require_once $root . '/core/session-store.php';
    require_once $root . '/core/skin-render-helpers.php';
    require_once $root . '/core/skin-view-contract.php';
    require_once $root . '/core/skin-presentation.php';
    [, , $skin, $role] = $argv;
    ob_start();
    if ($role !== 'visitor') {
        $_COOKIE[session_name()] = session_create_id('ownerpanel');
        session_id($_COOKIE[session_name()]);
        snap_use_private_session_store();
        session_start();
        if ($role !== 'stranger') $_SESSION = ['user_login' => 'someone', 'user_role' => $role === 'resetting' ? 'admin' : $role];
        if ($role === 'resetting') $_SESSION['force_password_change'] = 1;
        session_write_close();
        $_SESSION = [];
    }
    $view = snapsmack_build_skin_view(['status' => 200, 'kind' => 'archive', 'items' => [], 'navigation' => []], [
        'site_name' => 'Example', 'language' => 'en', 'direction' => 'ltr', 'skin_slug' => $skin,
        'skin_presentation' => snapsmack_skin_presentation([], $skin),
    ]);
    $started = session_status() !== PHP_SESSION_NONE || session_id() !== '';
    $html = '';
    if ($skin === 'beatbox') {
        ob_start();
        snapsmack_render_strict_skin_template($root . '/skins/beatbox', 'layout.php', $view);
        $html = (string)ob_get_clean();
    }
    if ($role !== 'visitor') { session_start(); session_destroy(); }
    ob_end_clean();
    echo json_encode(['panel' => str_contains($html, 'data-bb-tune'), 'player' => str_contains($html, 'data-music-bar'),
        'lights' => str_contains($html, 'data-bb="lights"'), 'told' => $view['site']['viewer_is_owner'] ?? null, 'session' => $started]);
    exit;
}

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};
$see = static function (string $role, string $skin = 'beatbox'): array {
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' view ' . $skin . ' ' . $role);
    return json_decode($out, true) ?: ['error' => $out];
};

$visitor = $see('visitor');
$check(($visitor['panel'] ?? null) === false, "a visitor's page does not contain the panel");
$check(($visitor['player'] ?? null) === true && ($visitor['lights'] ?? null) === true, 'a visitor still gets the player and the lights button');
$check(($visitor['session'] ?? null) === false, 'and no session is started for them');
$check(($see('stranger')['panel'] ?? null) === false, 'a session nobody signed in with gets no panel');
$check(($see('editor')['panel'] ?? null) === false, 'a signed-in editor gets no panel');
$check(($see('resetting')['panel'] ?? null) === false, 'nor does an administrator who must still change their password');
$check(($see('admin')['panel'] ?? null) === true, 'a signed-in administrator gets it');
$check(($see('admin', 'the-grid')['told'] ?? null) === false, 'a skin that does not declare owner_panel is never told');

$engine = (string)file_get_contents($root . '/assets/js/ss-engine-music-lights.js');
$check(str_contains($engine, "if (tuneBar) { try { kept = JSON.parse(localStorage.getItem(TUNE_KEY)"),
    'without the panel, settings left in a browser by an earlier version are ignored');

echo $fail === 0 ? "PASS the owner's panel never reaches a visitor.\n" : "{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
