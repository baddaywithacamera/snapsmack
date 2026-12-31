<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * Refuse a commit that ADDS style to executable code (PM room 16394/16396).
 *
 * Sean: "stop crapping up files with stuff that doesn't belong in them!
 * separating style from executable code was the rule from day one." Style
 * lives in CSS files. tests/agreed-rules-gate.php holds TOTALS for skin
 * templates and admin pages, so removing one inline style and adding a new
 * one in the same change passed, and nothing at all counted <style> blocks,
 * JavaScript, desktop-tool Python or the rest of core. This reads the DIFF
 * instead: every line a change adds is checked, wherever it is.
 *
 * WHAT IS REFUSED, on an added line:
 *   PHP, HTML  a style= attribute (static or PHP-valued), a <style> tag
 *   JS         the same inside markup strings, plus element.style.x = ...,
 *              style.setProperty / cssText, setAttribute('style'),
 *              Object.assign(el.style, ...), createElement('style'), insertRule
 *   Python     setStyleSheet with a string literal (loading a .qss file is
 *              the right way and passes), and style= / <style> in markup
 *
 * A line is compared against what the same change removed from the same
 * file: re-indenting or editing a line that already carried the same style
 * is not an addition. A different style is.
 *
 * THE EXCEPTION is a value that truly must be computed per item, such as one
 * image's dimensions. The commit says why, in a trailer Muse reads:
 *
 *     Inline-style: per-image aspect ratio, computed from EXIF at render
 *
 * Not checked: CSS and QSS files (that is where style goes), tests/,
 * opaudits/, tools/browser-tests/, third-party code (*.min.js, vendor/,
 * node_modules/), Markdown, whole comment lines, this file, and the email
 * bodies named in CAS_EXEMPT_FILES.
 *
 * WHERE IT RUNS. .githooks/commit-msg runs --staged on every commit and
 * merge. tests/added-inline-style-gate-regression.php runs --since on the
 * history from the day this gate began, so the suite (and the release flow,
 * which runs the suite) catches a commit made where the hook did not run.
 * Commits older than that day are not judged: 903 admin styles and the rest
 * are older debt, which the release quota already works down.
 *
 * USAGE
 *   php tools/check-added-styles.php --staged [--message-file F]   (commit-msg hook)
 *   php tools/check-added-styles.php --commit <sha>
 *   php tools/check-added-styles.php --since <unix-time> [--rev <rev>]
 * Exit 0 clean, 1 refused, 2 usage or git error.
 */

const CAS_TRAILER = '/^Inline-style:[ \t]*(\S.{9,})$/mi';

/**
 * Files exempt by name, each with its reason. PM room 16397: outgoing email
 * bodies are the one genuine "must be inline" case, because mail clients
 * strip external CSS. Nothing else gets a standing exemption; everything else
 * uses the per-commit trailer.
 */
const CAS_EXEMPT_FILES = [
    'core/monthly-activity-summary.php' => 'builds the HTML body of an outgoing email (PM 16397)',
];

/**
 * Historical commits that added inline styles without a trailer before those
 * styles were moved to CSS in a follow-up commit (PM 23370 / Muse 23374).
 * Accepted in --since only while every style addition they introduced is
 * absent from the target revision's file contents.
 */
const CAS_RECONCILED_COMMITS = [
    '3599428f95c27934c6c55c4530b91de9484c273b' => 'SS-1487 search form styles moved to admin-theme-geometry-master.css in 1f214b666',
    '6856a6042bc671ac0c0222e11cd37c09086bd6c6' => 'SS-1285 reopen styles moved to admin-quota.css in 17740071d',
];

/** True when a repository-relative path is code this rule reads. */
function cas_path_checked(string $path): bool
{
    $path = str_replace(chr(92), '/', $path);
    if (preg_match('~(^|/)(tests|opaudits|node_modules|vendor)/~', $path)) return false;
    if (str_starts_with($path, 'tools/browser-tests/')) return false;
    if ($path === 'tools/check-added-styles.php') return false;
    if (isset(CAS_EXEMPT_FILES[$path])) return false;
    if (preg_match('~\.min\.js$~i', $path)) return false;
    return (bool)preg_match('~\.(php|phtml|html?|js|mjs|cjs|py)$~i', $path);
}

/**
 * The style constructs on one line of a file of this kind.
 * @return list<array{0:string,1:string}> [label, the style text itself]
 */
function cas_line_hits(string $path, string $line): array
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $hits = [];
    // A comment that names a construct is not the construct. Only whole
    // comment lines are skipped; code with a trailing comment is still read.
    if (preg_match('~^\s*(?://|/\*|\*|#(?![\w-]*\s*\{))~', $line)) return [];
    $markup = in_array($ext, ['php', 'phtml', 'html', 'htm'], true);
    // In PHP and HTML a style attribute is often on its own line inside a
    // multi-line tag, so the attribute alone counts. In JS and Python, style=
    // is also an ordinary keyword argument, so only an attribute inside a tag
    // counts there.
    // Quoted with ", ' or a JS template backtick, or unquoted (HTML allows
    // style=color:red with no quotes at all). Muse 16412 note (a).
    $value = '(?:\\\\?(["\'`])(?:(?!\\1).){0,400}|(?=[^\s"\'`>])[^\s>]{1,400})';
    $attr = $markup
        ? '/(?<![$\w.-])style\s*=\s*' . $value . '/i'
        : '/<[a-z][\w-]*\b[^<>]*\s\Kstyle\s*=\s*' . $value . '/i';
    if (preg_match_all($attr, $line, $m)) foreach ($m[0] as $t) $hits[] = ['style attribute', $t];
    if (preg_match_all('/<style\b[^>]{0,200}/i', $line, $m)) foreach ($m[0] as $t) $hits[] = ['<style> block', $t];
    if (in_array($ext, ['js', 'mjs', 'cjs'], true)) {
        if (preg_match('/\.style\.(?!length\b)[a-zA-Z]+\s*(?:[-+*\/]?=)(?!=)/', $line, $m)) $hits[] = ['element.style assignment', $m[0]];
        if (preg_match('/\.style\[[^\]]+\]\s*=(?!=)/', $line, $m)) $hits[] = ['element.style assignment', $m[0]];
        if (preg_match('/\.style\.(?:setProperty|cssText)\b/', $line, $m)) $hits[] = ['element.style property', $m[0]];
        if (preg_match('/setAttribute\(\s*[\'"]style[\'"]/', $line, $m)) $hits[] = ["setAttribute('style')", $m[0]];
        if (preg_match('/Object\.assign\(\s*[\w.$\[\]]+\.style\b/', $line, $m)) $hits[] = ['Object.assign onto style', $m[0]];
        if (preg_match('/createElement\(\s*[\'"]style[\'"]/', $line, $m)) $hits[] = ['created <style> element', $m[0]];
        if (preg_match('/\.insertRule\(/', $line, $m)) $hits[] = ['insertRule', $m[0]];
    }
    if ($ext === 'py') {
        if (preg_match('/[\w.]*setStyleSheet\(\s*(?:[rRfFbBuU]{0,2}(?:"(?!"\s*\))|\'(?!\'\s*\))).*|$)/', $line, $m)) {
            $hits[] = ['setStyleSheet with a style string', $m[0]];
        }
    }
    return $hits;
}

/**
 * Additions of style in one unified diff (git diff -U0 or more).
 * @return list<array{file:string,line:string,what:string}>
 */
function cas_diff_additions(string $diff): array
{
    $added = [];   // file => [normalised line => list of [raw, what]]
    $removed = []; // file => [normalised line => count]
    $file = null;
    foreach (preg_split('/\r?\n/', $diff) as $row) {
        if (str_starts_with($row, '+++ ')) {
            $target = substr($row, 4);
            $file = $target === '/dev/null' ? null : preg_replace('~^b/~', '', $target);
            continue;
        }
        if (str_starts_with($row, '--- ')) {
            $source = substr($row, 4);
            if ($source !== '/dev/null') $file = preg_replace('~^a/~', '', $source);
            continue;
        }
        if ($file === null || !cas_path_checked($file)) continue;
        $sign = $row[0] ?? '';
        if ($sign !== '+' && $sign !== '-') continue;
        $text = substr($row, 1);
        $hits = cas_line_hits($file, $text);
        if (!$hits) continue;
        foreach ($hits as [$what, $styleText]) {
            $key = preg_replace('/\s+/', ' ', trim($styleText));
            if ($sign === '+') {
                $added[$file][$key][] = [trim($text), $what, $key];
            } else {
                $removed[$file][$key] = ($removed[$file][$key] ?? 0) + 1;
            }
        }
    }
    $out = [];
    foreach ($added as $f => $lines) {
        foreach ($lines as $key => $list) {
            $kept = max(0, count($list) - ($removed[$f][$key] ?? 0));
            foreach (array_slice($list, 0, $kept) as [$raw, $what, $k]) {
                $out[] = ['file' => $f, 'line' => $raw, 'what' => $what, 'key' => $k];
            }
        }
    }
    return $out;
}

/** The reason a commit message gives for an inline style, or null. */
function cas_trailer_reason(string $message): ?string
{
    $body = implode("\n", array_filter(preg_split('/\r?\n/', $message), static fn($l) => !str_starts_with($l, '#')));
    return preg_match(CAS_TRAILER, $body, $m) ? trim($m[1]) : null;
}

/**
 * Run git with an argument list, no shell: on Windows escapeshellarg()
 * replaces % with a space, which breaks every --format string.
 * @return array{0:int,1:string} exit code and stdout
 */
function cas_git(array $args): array
{
    $proc = proc_open(array_merge(['git', '-c', 'core.quotepath=off'], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return [127, ''];
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, $code === 0 ? $out : $out . $err];
}

/**
 * Additions in one commit, judged against its own message. A merge is
 * compared with its first parent, less what the merged commits added: with
 * $onlyExcepted, only the merged commits that carry the trailer (the merge
 * hook, so an unexcepted style on a branch blocks the merge); otherwise all
 * of them (a history scan, which judges each of those commits itself).
 */
function cas_commit_problems(string $sha, bool $onlyExcepted = false): array
{
    // Fail closed (Muse 16412 note b): a commit this cannot read is reported,
    // never passed as clean.
    $unreadable = [['file' => '(git)', 'line' => 'could not read commit ' . $sha, 'what' => 'checker could not run', 'key' => 'unreadable:' . $sha]];
    [$pc, $parents] = cas_git(['rev-list', '--parents', '-n', '1', $sha]);
    if ($pc !== 0) return $unreadable;
    $ids = preg_split('/\s+/', trim($parents));
    if (count($ids) < 2) return []; // root commit: nothing to compare with
    [, $message] = cas_git(['log', '-1', '--format=%B', $sha]);
    if (cas_trailer_reason($message) !== null) return [];
    [$code, $diff] = cas_git(['diff', '-U0', '--no-color', '--no-ext-diff', $ids[1], $sha]);
    if ($code !== 0) return $unreadable;
    $found = cas_diff_additions($diff);
    if (count($ids) > 2 && $found) {
        // A merge brings in commits that were each judged on their own, and
        // may carry the exception. Only what the merge itself adds is its own.
        $found = cas_subtract($found, cas_branch_allowed($ids[1], $ids[2], $onlyExcepted));
    }
    return $found;
}

/** Additions made by the commits in base..other (with the trailer only, if asked). */
function cas_branch_allowed(string $base, string $other, bool $onlyExcepted = true): array
{
    [, $list] = cas_git(['rev-list', '--no-merges', $base . '..' . $other]);
    $allowed = [];
    foreach (array_filter(preg_split('/\s+/', trim($list))) as $c) {
        [, $msg] = cas_git(['log', '-1', '--format=%B', $c]);
        if ($onlyExcepted && cas_trailer_reason($msg) === null) continue;
        [, $p] = cas_git(['rev-parse', $c . '^']);
        [, $d] = cas_git(['diff', '-U0', '--no-color', '--no-ext-diff', trim($p), $c]);
        foreach (cas_diff_additions($d) as $a) $allowed[] = $a;
    }
    return $allowed;
}

function cas_subtract(array $found, array $allowed): array
{
    $pool = [];
    foreach ($allowed as $a) {
        $k = $a['file'] . "\0" . $a['key'];
        $pool[$k] = ($pool[$k] ?? 0) + 1;
    }
    $left = [];
    foreach ($found as $f) {
        $k = $f['file'] . "\0" . $f['key'];
        if (($pool[$k] ?? 0) > 0) { $pool[$k]--; continue; }
        $left[] = $f;
    }
    return $left;
}

/**
 * Normalised style keys present in one file's contents.
 * @return array<string,true>
 */
function cas_file_style_keys(string $file, string $contents): array
{
    $keys = [];
    foreach (preg_split('/\r?\n/', $contents) as $line) {
        foreach (cas_line_hits($file, $line) as [, $styleText]) {
            $keys[preg_replace('/\s+/', ' ', trim($styleText))] = true;
        }
    }
    return $keys;
}

/**
 * Filter a reconciled historical commit's additions against $rev: an addition
 * is forgiven only while its style key is absent from $rev's file contents.
 */
function cas_filter_reconciled(string $sha, array $found, string $rev = 'HEAD', ?callable $readFile = null): array
{
    if (!$found || !isset(CAS_RECONCILED_COMMITS[$sha])) return $found;
    $keysByFile = [];
    $left = [];
    foreach ($found as $p) {
        $file = $p['file'];
        if (!array_key_exists($file, $keysByFile)) {
            if ($readFile !== null) {
                $contents = $readFile($file);
                $keysByFile[$file] = is_string($contents) ? cas_file_style_keys($file, $contents) : null;
            } else {
                [$code, $contents] = cas_git(['show', $rev . ':' . $file]);
                $keysByFile[$file] = $code === 0 ? cas_file_style_keys($file, $contents) : null;
            }
        }
        $keys = $keysByFile[$file];
        if ($keys === null || isset($keys[$p['key']])) {
            $left[] = $p;
        }
    }
    return $left;
}

function cas_report(string $where, array $problems): void
{
    fwrite(STDOUT, "\n[inline style] {$where} adds style to code:\n");
    foreach (array_slice($problems, 0, 30) as $p) {
        fwrite(STDOUT, '  ' . $p['file'] . ' (' . $p['what'] . '): ' . mb_strimwidth($p['line'], 0, 140, '...') . "\n");
    }
    if (count($problems) > 30) fwrite(STDOUT, '  ... and ' . (count($problems) - 30) . " more\n");
}

function cas_main(array $argv): int
{
    $opts = [];
    for ($i = 1; $i < count($argv); $i++) {
        $a = $argv[$i];
        if (in_array($a, ['--message-file', '--commit', '--since', '--rev'], true)) {
            $opts[$a] = $argv[++$i] ?? '';
        } else {
            $opts[$a] = true;
        }
    }
    $help = "\n  Style belongs in a CSS file. Move it there and give the element a class.\n"
        . "  If the value truly has to be computed per item, say why in the commit message:\n"
        . "      Inline-style: <reason, at least ten characters>\n"
        . "  Muse reviews every such reason.\n\n";

    if (isset($opts['--staged'])) {
        $message = '';
        if (!empty($opts['--message-file']) && is_file($opts['--message-file'])) {
            $message = (string)file_get_contents($opts['--message-file']);
        }
        if (cas_trailer_reason($message) !== null) return 0;
        [$code, $diff] = cas_git(['diff', '--cached', '-U0', '--no-color', '--no-ext-diff']);
        if ($code !== 0) { fwrite(STDERR, $diff . "\n"); return 2; }
        $found = cas_diff_additions($diff);
        [$mh] = cas_git(['rev-parse', '-q', '--verify', 'MERGE_HEAD']);
        if ($found && $mh === 0) {
            [, $head] = cas_git(['rev-parse', 'HEAD']);
            [, $merge] = cas_git(['rev-parse', 'MERGE_HEAD']);
            $found = cas_subtract($found, cas_branch_allowed(trim($head), trim($merge), true));
        }
        if (!$found) return 0;
        cas_report('This commit', $found);
        fwrite(STDOUT, $help);
        return 1;
    }

    if (!empty($opts['--commit'])) {
        $found = cas_commit_problems((string)$opts['--commit'], true);
        if (!$found) return 0;
        cas_report('Commit ' . substr((string)$opts['--commit'], 0, 9), $found);
        fwrite(STDOUT, $help);
        return 1;
    }

    if (!empty($opts['--since'])) {
        $since = (int)$opts['--since'];
        $rev = !empty($opts['--rev']) ? (string)$opts['--rev'] : 'HEAD';
        // Every commit since the gate began, however many (Muse 16412 note c):
        // read by committer time, not capped at a count.
        [$code, $log] = cas_git(['log', '--format=%H %ct', '--since=@' . $since, $rev]);
        if ($code !== 0) { fwrite(STDERR, $log . "\n"); return 2; }
        $bad = 0;
        foreach (array_filter(preg_split('/\r?\n/', trim($log))) as $row) {
            [$sha, $ct] = explode(' ', $row) + [1 => '0'];
            if ((int)$ct < $since) continue;
            $found = cas_filter_reconciled($sha, cas_commit_problems($sha), $rev);
            if (!$found) continue;
            [, $subject] = cas_git(['log', '-1', '--format=%s', $sha]);
            cas_report('Commit ' . substr($sha, 0, 9) . ' "' . mb_strimwidth($subject, 0, 70, '...') . '"', $found);
            $bad++;
        }
        if ($bad) { fwrite(STDOUT, $help); return 1; }
        return 0;
    }

    fwrite(STDERR, "usage: php tools/check-added-styles.php --staged [--message-file F] | --commit <sha> | --since <unix-time> [--rev <rev>]\n");
    return 2;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(cas_main($argv));
}

// ===== SNAPSMACK EOF =====
