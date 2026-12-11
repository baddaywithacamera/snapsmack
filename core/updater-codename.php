<?php
/**
 * SNAPSMACK - constants.php codename rewrite for the self-updater.
 *
 * Kept apart from core/updater.php because that file does real work when it
 * loads (self-heals .htaccess, .user.ini and the release key), so it must
 * never be required by a test. This file only declares a pure function.
 */

declare(strict_types=1);

/**
 * Rewrite constants.php source so it holds exactly ONE codename define.
 * Updates the first define in place, deletes any further copies (a file that
 * already had two kept two after every update, which PHP 9 makes fatal:
 * SS-1127), or adds one after VERSION_SHORT when none exists.
 * $safe_codename must already be reduced to [a-zA-Z0-9 _-].
 */
function updater_set_codename_define(string $content, string $safe_codename): string {
    $codename_pattern = '/define\s*\(\s*([\'"])SNAPSMACK_VERSION_CODENAME\1\s*,\s*([\'"])(?:\\\\.|(?!\2).)*\2\s*\)\s*;/s';
    $define = "define('SNAPSMACK_VERSION_CODENAME', '{$safe_codename}');";
    if (preg_match($codename_pattern, $content)) {
        $content = preg_replace_callback($codename_pattern, static fn() => $define, $content, 1);
        $first = strpos($content, $define) + strlen($define);
        $rest = preg_replace('/[ \t]*' . substr($codename_pattern, 1, -2) . '[ \t]*\R?/s', '', substr($content, $first));
        return substr($content, 0, $first) . $rest;
    }
    if ($safe_codename !== '') {
        return preg_replace(
            "/(define\('SNAPSMACK_VERSION_SHORT',\s*'[^']*'\);)/",
            "$1\ndefine('SNAPSMACK_VERSION_CODENAME', '{$safe_codename}');",
            $content,
            1
        );
    }
    return $content;
}

// ===== SNAPSMACK EOF =====
