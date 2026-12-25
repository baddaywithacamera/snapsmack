<?php
/**
 * SNAPSMACK - Guarded dev/stable release workflow.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
chdir($root);
require_once __DIR__ . '/_build/release-demo-parity.php';
require_once __DIR__ . '/_build/release-admin-pixels.php';   // SS-1780 admin screenshot gate
require_once __DIR__ . '/_build/admin-inline-styles.php';   // PM 15105 admin inline-style quota
require_once __DIR__ . '/../core/version-series.php';

function rf_fail(string $message): never {
    fwrite(STDERR, "REFUSED: {$message}\n");
    exit(1);
}

function rf_run(array $args, bool $quiet = false): string {
    $escaped = array_map('escapeshellarg', $args);
    exec(implode(' ', $escaped) . ' 2>&1', $lines, $code);
    $out = trim(implode("\n", $lines));
    if ($code !== 0) rf_fail($out !== '' ? $out : implode(' ', $args));
    if (!$quiet && $out !== '') echo $out . "\n";
    return $out;
}

function rf_git(array $args, bool $quiet = true): string {
    return rf_run(array_merge(['git'], $args), $quiet);
}

/**
 * Run git and IGNORE a non-zero exit. Only for a step whose failure cannot
 * make a release unsafe -- a best-effort fetch. Never for a gate.
 */
function rf_git_tolerant(array $args): void {
    $escaped = array_map('escapeshellarg', array_merge(['git'], $args));
    exec(implode(' ', $escaped) . ' 2>&1', $lines, $code);
    if ($code !== 0) {
        echo "note: " . implode(' ', $args) . " did not complete cleanly; "
            . "continuing, because the check that matters asks origin directly
";
    }
}

function rf_branch(): string {
    return rf_git(['branch', '--show-current']);
}

/** Standing exceptions are never retired by the release gate. */
function rf_kept_release_branches(): array {
    return ['dev', 'master', 'history', 'codex/proxvox-transaction-console', 'gemini/scroll-badday-dock'];
}

/** The additional live branches that PM explicitly exempted from the backlog count. */
function rf_live_branch_allowance(): array {
    return ['codex/ss1843-photogram-carousel', 'codex/ss1844-ai-connection-window',
        'codex/other-side-config', 'gemini/ss1523-protect-the-package'];
}

/** GitHub's current branch names and tips, independent of the local fetch configuration. */
function rf_remote_heads(): array {
    $heads = [];
    foreach (preg_split('/\R/', rf_git(['ls-remote', '--heads', 'Github'])) ?: [] as $row) {
        if ($row === '') continue;
        if (!preg_match('~^([a-f0-9]{40,64})\s+refs/heads/(.+)$~D', $row, $match)) {
            rf_fail('could not read the remote branch inventory');
        }
        $heads[$match[2]] = $match[1];
    }
    ksort($heads, SORT_STRING);
    return $heads;
}

/** Remote topics already integrated, including cherry-picks onto published dev. */
function rf_merged_remote_branches(?array $heads = null): array {
    $merged = [];
    $kept = rf_kept_release_branches();
    foreach (['HEAD', 'refs/remotes/Github/dev', 'refs/remotes/Github/master'] as $base) {
        // PHP's Windows command shell consumes percent expressions in Git format strings.
        $out = rf_git(['branch', '--remotes', '--merged=' . $base]);
        foreach (preg_split('/\R/', $out) ?: [] as $branch) {
            $branch = trim($branch);
            if (!str_starts_with($branch, 'Github/') || str_contains($branch, ' -> ')) continue;
            $name = substr($branch, strlen('Github/'));
            if (in_array($name, $kept, true) || ($heads !== null && !isset($heads[$name]))) continue;
            $merged[$branch] = true;
        }
    }
    foreach ($heads ?? [] as $name => $tip) {
        $branch = 'Github/' . $name;
        if (in_array($name, $kept, true) || isset($merged[$branch])) continue;
        $dev = $heads['dev'] ?? '';
        if ($dev === '') rf_fail('remote dev is missing from the branch inventory');
        // git cherry omits merge commits. Keep a topic with any unmerged
        // integration commit for human review even if its ordinary patches match.
        if (rf_git(['rev-list', '--merges', $dev . '..' . $tip]) !== '') continue;
        if (preg_match('/^\+/m', rf_git(['cherry', $dev, $tip])) === 0) $merged[$branch] = true;
    }
    $branches = array_keys($merged);
    sort($branches, SORT_STRING);
    return $branches;
}

function rf_require_no_merged_remote_branches(?int $topic_limit = null): void {
    $heads = rf_remote_heads();
    if ($topic_limit !== null) {
        $topics = array_diff(array_keys($heads), rf_kept_release_branches(), rf_live_branch_allowance());
        if (count($topics) > $topic_limit) {
            rf_fail(count($topics) . " remote topic branches exceed the tag-dev limit of {$topic_limit}:\n      "
                . implode("\n      ", $topics));
        }
    }
    // This is a release gate. A failed fetch or unavailable tip fails it closed.
    rf_git(['fetch', 'Github', '--prune']);
    $merged = rf_merged_remote_branches($heads);
    if ($merged === []) return;
    rf_fail("remote branches already integrated into this release line remain:\n      "
        . implode("\n      ", $merged)
        . "\n  Archive each tip with a verified annotated tag, then delete the branch with a lease."
        . ' The agent who merges a branch does both in the same step.');
}

/**
 * Paths that cannot reach a CMS release, and so cannot make one unsafe.
 *
 * The clean check used to read the whole repository. In a shared checkout that
 * means a half-finished desktop tool, an audit still being written, or Smack
 * Central -- which ships through its own updater, not this zip -- blocks a CMS
 * release that none of them can affect. It refused tag after tag for work that
 * was never going in the package, and the message named nothing, so the only
 * way to find out why was to run git status yourself.
 *
 * This is a narrowing of scope, not of strictness: everything that ships is
 * still checked, and the release machinery under tools/_build and this file
 * are checked too, because a release cut with an edited builder is exactly the
 * thing worth stopping.
 */
function rf_nonshipping_prefixes(): array {
    return [
        'smack-central/',   // its own product with its own self-updater
        'opaudits/',        // reports about the software, never in it
        'outputs/',         // generated audit and parity reports
        'projects/',        // per-site content, not CMS code
        '_spec/',           // private design notes, gitignored anyway
        'tools/',           // desktop apps and scripts; see rf_shipping_tools()
    ];
}

/** Paths under tools/ that ARE release machinery and must be clean. */
function rf_shipping_tools(): array {
    return ['tools/_build/', 'tools/browser-tests/', 'tools/release-flow.php'];
}

function rf_worktree_status(): string {
    // Pytest can leave Windows cache directories with ACLs that Git cannot
    // traverse. They are disposable and never release inputs, so exclude them
    // rather than mistaking Git's access warning for a dirty working tree.
    return rf_git([
        'status', '--porcelain', '--untracked-files=all', '--', '.',
        ':(exclude).pytest_cache',
        ':(exclude)tools/hub/.pytest_cache',
    ]);
}

/**
 * Split the dirty paths into the ones that would ship and the ones that cannot.
 * Returns ['shipping' => [...], 'ignored' => [...]].
 */
function rf_dirty_split(): array {
    return rf_classify_dirt(explode("
", rf_worktree_status()));
}

/**
 * The classification on its own, so it can be tested with fixed input instead
 * of whatever happens to be lying around in somebody's checkout.
 * Takes raw `git status --porcelain` lines.
 */
function rf_classify_dirt(array $lines): array {
    $shipping = [];
    $ignored = [];
    foreach ($lines as $line) {
        $line = rtrim($line);
        if ($line === '') continue;
        $path = trim(substr($line, 2));
        if (str_contains($path, ' -> ')) $path = trim(substr($path, strpos($path, ' -> ') + 4));
        $path = trim($path, '"');
        $isShipping = true;
        foreach (rf_nonshipping_prefixes() as $prefix) {
            if (str_starts_with($path, $prefix)) { $isShipping = false; break; }
        }
        foreach (rf_shipping_tools() as $prefix) {
            if (str_starts_with($path, $prefix)) { $isShipping = true; break; }
        }
        if ($isShipping) $shipping[] = $path; else $ignored[] = $path;
    }
    return ['shipping' => $shipping, 'ignored' => $ignored];
}

function rf_require_clean(): void {
    $split = rf_dirty_split();
    if ($split['shipping'] === []) {
        if ($split['ignored'] !== []) {
            echo 'NOTE: ' . count($split['ignored']) . " uncommitted file(s) outside the release are being left alone.
";
        }
        return;
    }
    $shown = array_slice($split['shipping'], 0, 20);
    $more = count($split['shipping']) - count($shown);
    rf_fail("these release files are uncommitted:
      "
        . implode("
      ", $shown)
        . ($more > 0 ? "
      ... and {$more} more" : '')
        . "
  Commit them, or set them aside deliberately. Work under "
        . implode(', ', rf_nonshipping_prefixes())
        . ' is ignored because it cannot reach a CMS release.');
}

function rf_require_dev(): void {
    if (rf_branch() !== 'dev') rf_fail('release work must run from the dev branch');
}

function rf_version(string $raw): string {
    $version = preg_replace('/D$/i', '', ltrim(trim($raw), 'vV'));
    if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/', $version)) {
        rf_fail('version must look like 0.7.456 (without v or D)');
    }
    return $version;
}

function rf_source_version(): string {
    $src = file_get_contents(__DIR__ . '/../core/constants.php');
    if (!is_string($src)
        || !preg_match("/SNAPSMACK_VERSION_SHORT',\\s*'([^']+)'/", $src, $m)) {
        rf_fail('could not read SNAPSMACK_VERSION_SHORT');
    }
    return $m[1];
}

function rf_require_changelog(string $version): void {
    $changelog = file_get_contents(__DIR__ . '/../CHANGELOG.md');
    if (!is_string($changelog)
        || !preg_match('/^## ' . preg_quote($version, '/') . '\s/m', $changelog)) {
        rf_fail("CHANGELOG.md has no versioned {$version} section");
    }
}

function rf_tag_target(string $tag): string {
    exec('git show-ref --verify --hash ' . escapeshellarg('refs/tags/' . $tag) . ' 2>&1', $lines, $code);
    return $code === 0 ? trim(implode("\n", $lines)) : '';
}

/**
 * Does this tag already exist ON ORIGIN? Asked directly, for one tag.
 *
 * THE COLLISION CHECK USED TO DEPEND ON A WHOLE-REPOSITORY TAG FETCH. tag-dev
 * ran `git fetch Github --tags --prune` so the local refs it then inspected
 * would match origin. In this repository that fetch EXITS NON-ZERO: 1271 of
 * 1290 local tags disagree with origin -- old alpha tags and archive/* branch
 * snapshots, no release tags among them -- and git refuses to clobber each
 * one. rf_run() treats any non-zero exit as fatal, so the release tool refused
 * with a wall of "would clobber existing tag" and 0.7.998D could not be
 * tagged at all. The two facts are unrelated: nothing about an archive tag
 * from October bears on whether v0.7.998D is taken.
 *
 * Asking origin about the ONE tag is narrower AND stronger than reading local
 * refs after a bulk fetch: origin is what decides whether a tag is taken, and
 * the answer cannot be stale. Returns '' when the tag is free.
 */
function rf_remote_tag_target(string $tag, bool $peel = false): string {
    $ref = 'refs/tags/' . $tag;
    $patterns = $peel ? [$ref . '^{}', $ref] : [$ref];
    exec('git ls-remote --tags Github ' . implode(' ', array_map('escapeshellarg', $patterns)) . ' 2>&1', $lines, $code);
    if ($code !== 0) {
        rf_fail('could not ask origin whether ' . $tag . ' exists: '
            . trim(implode("
", (array)$lines)));
    }
    if ($peel) {
        $peeled = rf_parse_ls_remote_tag((array)$lines, $ref . '^{}');
        if ($peeled !== '') return $peeled;
    }
    return rf_parse_ls_remote_tag((array)$lines, $ref);
}

/**
 * The parsing half, kept separate so it can be tested without a network.
 *
 * A mis-parse here is the dangerous direction: reading "not found" from a
 * listing that DOES contain the tag would let a release re-use a tag that is
 * already on origin and immutable.
 */
function rf_parse_ls_remote_tag(array $lines, string $ref): string {
    foreach ($lines as $line) {
        $parts = preg_split('/\s+/', trim((string)$line));
        if (!is_array($parts) || count($parts) < 2) continue;
        if (!preg_match('/^[0-9a-f]{40}$/i', (string)$parts[0])) continue;
        if ($parts[1] === $ref || $parts[1] === $ref . '^{}') return (string)$parts[0];
    }
    return '';
}

function rf_release_declarations(): array {
    $path = dirname(__DIR__) . '/smack-central/release-identifier-declarations.ndjson';
    if (!is_file($path)) rf_fail('declared release ledger is missing');
    $entries = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        $version = is_array($entry) ? preg_replace('/D$/i', '', (string)($entry['version'] ?? '')) : '';
        if ($version === '' || isset($entries[$version])) rf_fail('declared release ledger is invalid or contains a duplicate');
        $entries[$version] = $entry;
    }
    return $entries;
}

function rf_require_next_dev_version(string $version): void {
    // A Git tag is a candidate, not proof of a package or deployment. Keep
    // numbers sequential without claiming that any earlier tag was installed.
    $tags = rf_git(['tag', '--list', 'v*D']);
    $latest = -1;
    $prefix = '';
    foreach (explode("\n", $tags) as $tag) {
        if (!preg_match('/^v(\d+\.\d+)\.(\d+)D$/', trim($tag), $m)) continue;
        if ($m[1] !== implode('.', array_slice(explode('.', $version), 0, 2))) continue;
        if ((int)$m[2] > $latest) {
            $latest = (int)$m[2];
            $prefix = $m[1];
        }
    }
    $next = $latest + 1;
    $reservationsPath = __DIR__ . '/release-reservations.json';
    $reservations = is_file($reservationsPath) ? json_decode((string)file_get_contents($reservationsPath), true) : [];
    if (!is_array($reservations)) rf_fail('release reservation ledger is invalid');
    while (isset($reservations[$prefix . '.' . $next])) $next++;
    $declarations = rf_release_declarations();
    if (isset($declarations[$version])) rf_fail("development identifier {$version}D is already present in the append-only release ledger");
    if ($latest >= 0 && $version !== $prefix . '.' . $next) {
        rf_fail("next dev candidate must be {$prefix}.{$next}"
            . '; do not skip or reuse a tag number');
    }
}

function rf_fetch_public_manifest(string $url): string|false {
    // Minimal Windows PHP builds may omit the OpenSSL stream wrapper even
    // though the release workstation has the system curl client. Keep the
    // public sequence check fail-closed, but do not make its transport depend
    // on one optional PHP extension.
    if (in_array('https', stream_get_wrappers(), true)) {
        $context = stream_context_create(['http' => ['timeout' => 15, 'ignore_errors' => true]]);
        $raw = @file_get_contents($url, false, $context);
        if (is_string($raw) && $raw !== '') return $raw;
    }
    $command = 'curl --fail --silent --show-error --location --max-time 15 '
        . escapeshellarg($url) . ' 2>&1';
    exec($command, $lines, $code);
    $raw = trim(implode("\n", $lines));
    return $code === 0 && $raw !== '' ? $raw : false;
}

function rf_release_state_refusal(string $requested, string $latest_tagged, string $latest_packaged): string {
    $requested = rf_version($requested);
    if (snap_dev_release_parts($latest_tagged) === null) $latest_tagged = rf_version($latest_tagged) . 'D';
    if (snap_dev_release_parts($latest_packaged) === null) $latest_packaged = rf_version($latest_packaged) . 'D';
    $declarations = rf_release_declarations();
    if (isset($declarations[$requested])) {
        return "development identifier {$requested}D is already present in the append-only release ledger";
    }
    if ($latest_tagged !== $latest_packaged) {
        return "highest tagged dev version is {$latest_tagged} but highest packaged dev version is {$latest_packaged}; "
            . 'package and deploy every existing tag in order before creating another tag';
    }
    [$major, $minor, $patch] = snap_dev_release_parts($latest_packaged);
    $expected = "{$major}.{$minor}." . ($patch + 1);
    return $requested === $expected
        ? ''
        : "next dev tag must be {$expected}D because {$latest_packaged} is the highest packaged version";
}

function rf_require_packaged_tag_alignment(string $requested): void {
    $tags = rf_git(['tag', '--list', 'v*D', 'v*D.*']);
    $latest_tagged = '';
    foreach (explode("\n", $tags) as $tag) {
        $version = substr(trim($tag), 1);
        if (snap_dev_release_parts($version) === null) continue;
        if ($latest_tagged === '' || snap_compare_release_versions($version, $latest_tagged)) {
            $latest_tagged = $version;
        }
    }
    if ($latest_tagged === '') rf_fail('could not determine the highest tagged development version');

    $raw = rf_fetch_public_manifest('https://snapsmack.ca/releases/latest-dev.json');
    $manifest = is_string($raw) ? json_decode($raw, true) : null;
    $latest_packaged = is_array($manifest) ? (string)($manifest['version'] ?? '') : '';
    if (snap_dev_release_parts($latest_packaged) === null) {
        rf_fail('could not verify the highest packaged development version; tagging fails closed');
    }
    $refusal = rf_release_state_refusal($requested, $latest_tagged, $latest_packaged);
    if ($refusal !== '') rf_fail($refusal . '. No override exists.');
}

/**
 * Why the named commit may not be released, or '' if it may be.
 *
 * This used to be the body of rf_require_release_gate() and only ever asked
 * about HEAD. It takes a commit now because the pre-push hook has to ask the
 * same question about a tag's target before letting the tag leave the machine
 * (OPAUDIT 026, step 1): v0.7.946D, v0.7.947D and v0.7.948D were all tagged by
 * hand, outside this tool, over three red regressions. One wording, one set of
 * rules, two callers.
 */
function rf_release_gate_problem(string $head, string $tier = 'stable'): string {
    $ref = 'refs/notes/release-gates';
    exec('git notes --ref=' . escapeshellarg($ref) . ' show ' . escapeshellarg($head) . ' 2>&1', $lines, $code);
    if ($code !== 0) {
        return "commit {$head} has no release-gate note; security, full skin parity, and authority review must pass before tagging";
    }
    $raw = trim(implode("\n", $lines));
    $gate = json_decode($raw, true);
    if (!is_array($gate)) return "release-gate note for {$head} is not valid JSON";
    if ($tier === 'hotfix') {
        $record = $gate['hotfix_gate'] ?? [];
        if (!is_array($record) || ($record['commit'] ?? '') !== $head
            || !is_string($record['version'] ?? null)
            || !is_string($record['parent'] ?? null)
            || !preg_match('/^[0-9a-f]{40}$/D', $record['parent'])
            || !in_array($record['suite'] ?? '', ['candidate', 'exact-dev-delta'], true)) {
            return 'hotfix gate must bind the candidate, version, published parent and suite evidence';
        }
        foreach (['ticket', 'eligibility_reference', 'reviewer', 'review_reference', 'render_reference', 'target_test'] as $field) {
            if (!is_string($record[$field] ?? null) || trim($record[$field]) === '') {
                return "hotfix gate must cite {$field}";
            }
        }
        return '';
    }
    if ($tier === 'dev') return rf_dev_gate_problem($head, $gate['dev_gate'] ?? []);
    $required = [
        'commit' => $head,
        'security' => 'pass',
        'parity' => 'pass',
        'skin_render_parity' => 'pass',
        'authority_review' => 'approved',
        'browser_regressions' => 'pass',
        'fleet_before' => 'pass',
    ];
    foreach ($required as $field => $expected) {
        if (($gate[$field] ?? null) !== $expected) {
            return "release-gate note field {$field} must be " . json_encode($expected);
        }
    }
    if (($gate['fleet_before_site_count'] ?? null) !== 17) {
        return 'release-gate note must record the 17-site BEFORE sweep';
    }
    if (($gate['fleet_before_surface_count'] ?? null) !== 102) {
        return 'release-gate note must record all 102 BEFORE surfaces';
    }
    if (!is_string($gate['fleet_before_manifest_sha256'] ?? null)
        || !preg_match('/^[0-9a-f]{64}$/', $gate['fleet_before_manifest_sha256'])) {
        return 'release-gate note must bind the BEFORE fleet manifest by SHA-256';
    }
    $demoParityProblem = rf_demo_parity_note_problem($gate);
    if ($demoParityProblem !== '') return $demoParityProblem;
    // Every stable release runs the admin screenshot gate (SS-1780).
    $adminPixelProblem = rf_admin_pixel_note_problem($gate);
    if ($adminPixelProblem !== '') return $adminPixelProblem;
    $skinDirs = glob(dirname(__DIR__) . '/skins/*/manifest.json') ?: [];
    $skinNames = array_map(static fn (string $manifest): string => basename(dirname($manifest)), $skinDirs);
    sort($skinNames, SORT_STRING);
    $skinCount = count($skinNames);
    $inventoryHash = hash('sha256', implode("\n", $skinNames));
    if (($gate['skin_count'] ?? null) !== $skinCount) {
        return "release-gate note must record all {$skinCount} packaged skins";
    }
    if (($gate['skin_inventory_sha256'] ?? null) !== $inventoryHash) {
        return 'release-gate note skin inventory does not match the packaged skins';
    }
    if (!array_key_exists('skin_render_changes', $gate) || !is_array($gate['skin_render_changes'])) {
        return 'release-gate note must include skin_render_changes as an array (normally empty)';
    }
    foreach ($gate['skin_render_changes'] as $index => $change) {
        if (!is_array($change)) {
            return "skin_render_changes entry {$index} must be an object";
        }
        foreach (['skin', 'reason', 'pre_strip_reference'] as $field) {
            if (!is_string($change[$field] ?? null) || trim($change[$field]) === '') {
                return "skin_render_changes entry {$index} must declare {$field}";
            }
        }
        if (!in_array($change['skin'], $skinNames, true)) {
            return "skin_render_changes entry {$index} names an unbundled skin";
        }
    }
    return '';
}


function rf_dev_skin_scope(string $head): array {
    $tags = rf_git(['tag', '--merged', $head, '--list', 'v*D', '--sort=-v:refname']);
    foreach (preg_split('/\R/', $tags) ?: [] as $tag) {
        if (!preg_match('/^v[0-9]+\.[0-9]+\.[0-9]+D$/', $tag)) continue;
        $baseline = rf_git(['rev-parse', $tag . '^{commit}']);
        if ($baseline !== $head) break;
        unset($baseline);
    }
    if (!isset($baseline)) rf_fail('no previous development tag for the skin evidence comparison');

    $changed = rf_git(['diff', '--name-only', '--no-renames', $baseline, $head]);
    $targets = [];
    foreach (preg_split('/\R/', $changed) ?: [] as $file) {
        if (preg_match('~^skins/([^/]+)/~', $file, $match)) {
            $targets['skins/' . $match[1]] = true;
        } elseif (str_ends_with(strtolower($file), '.css')) {
            $targets[$file] = true;
        }
    }
    $targets = array_keys($targets);
    sort($targets, SORT_STRING);
    return [$baseline, $targets];
}

/**
 * The files that draw the admin, changed since the previous development tag.
 * A D build that touches any of them must show the admin screenshot gate
 * passed (SS-1780); one that touches none is not asked to.
 */
function rf_dev_admin_scope(string $head): array {
    [$baseline] = rf_dev_skin_scope($head);
    $changed = rf_git(['diff', '--name-only', '--no-renames', $baseline, $head]);
    return rf_admin_pixel_scope(preg_split('/\R/', $changed) ?: []);
}

/**
 * PM room 15105 (Sean, 2026-12-08): every development release from 0.7.1033D
 * carries at least 50 static admin inline styles moved into the admin master
 * CSS. Both counts are read from git -- this commit and the previous
 * development tag as it was tagged -- with the counting rule shared with
 * tests/agreed-rules-gate.php, so the gate and this check cannot disagree
 * about what a static style is.
 */
function rf_require_admin_style_quota(string $dev_version, string $head): void {
    [$baseline] = rf_dev_skin_scope($head);
    $previous_tag = '';
    foreach (preg_split('/\R/', rf_git(['tag', '--points-at', $baseline, '--list', 'v*D'])) ?: [] as $tag) {
        if (preg_match('/^v[0-9]+\.[0-9]+\.[0-9]+D$/', $tag)) { $previous_tag = $tag; break; }
    }
    $git = static fn(array $args): string => rf_git($args);
    [$now] = admin_inline_style_count_commit($git, $head);
    [$previous] = admin_inline_style_count_commit($git, $baseline);
    $problem = admin_inline_style_quota_problem($dev_version, $now, $previous, $previous_tag !== '' ? $previous_tag : $baseline);
    if ($problem !== '') rf_fail($problem);
    echo "admin inline styles: {$now} (previous development tag {$previous})\n";
}

function rf_dev_gate_problem(string $head, mixed $gate): string {
    if (!is_array($gate)) return 'D-build gate must be an object';
    $required = [
        'commit' => $head,
        'security' => 'pass',
        'tests' => 'pass',
        'code_review' => 'pass',
        'authority_review' => 'approved',
    ];
    foreach ($required as $field => $expected) {
        if (($gate[$field] ?? null) !== $expected) {
            return "D-build gate field {$field} must be " . json_encode($expected);
        }
    }
    foreach (['reviewer', 'review_reference', 'test_reference'] as $field) {
        if (!is_string($gate[$field] ?? null) || trim($gate[$field]) === '') {
            return "D-build gate must cite {$field}";
        }
    }
    $demoProblem = rf_demo_parity_note_problem($gate);
    if ($demoProblem !== '') return $demoProblem;
    [$baseline, $targets] = rf_dev_skin_scope($head);
    if (($gate['skin_baseline'] ?? null) !== $baseline) {
        return 'D-build skin evidence must name the previous development commit';
    }
    $skinEvidence = $gate['skin_evidence'] ?? null;
    if (!is_array($skinEvidence)) return 'D-build gate must record changed skin/CSS evidence';
    $declared = array_keys($skinEvidence);
    sort($declared, SORT_STRING);
    if ($declared !== $targets) {
        return 'D-build skin evidence must match the changed skin/CSS scope: '
            . ($targets === [] ? '(none)' : implode(', ', $targets));
    }
    foreach ($skinEvidence as $target => $reference) {
        if (!is_string($reference) || trim($reference) === '') {
            return "D-build skin evidence for {$target} must cite a capture or review";
        }
    }
    if (rf_dev_admin_scope($head) !== []) {
        $adminPixelProblem = rf_admin_pixel_note_problem($gate);
        if ($adminPixelProblem !== '') return 'this D build changes the admin: ' . $adminPixelProblem;
    }
    return '';
}

function rf_existing_release_note(string $head): array {
    exec('git notes --ref=release-gates show ' . escapeshellarg($head) . ' 2>&1', $lines, $code);
    if ($code !== 0) return [];
    $note = json_decode(implode("\n", $lines), true);
    if (!is_array($note)) rf_fail('existing release-gate note is not valid JSON');
    return $note;
}

function rf_write_gate_note(string $head, array $note): void {
    $tmp = tempnam(sys_get_temp_dir(), 'rfgate');
    file_put_contents($tmp, json_encode($note, JSON_UNESCAPED_SLASHES));
    rf_git(['notes', '--ref=release-gates', 'add', '-f', '-F', $tmp, $head]);
    @unlink($tmp);
}

/**
 * SS-2049. THE PUSH HOOK AND promote-stable CHECKED DIFFERENT COMMITS.
 *
 * promote-stable checks the stable gate note on the DEV-TAG commit
 * (rfc_promotion_gate_commit) and then tags the candidate: one commit above it
 * holding only the version lines and a changelog section. The pre-push hook
 * asked about the tag's OWN commit, the candidate, which has no note, and
 * refused the push (0.7.1046, 0.7.1051). The note had to be carried onto the
 * candidate by hand.
 *
 * Now the hook's question has the same answer as the promotion's: a stable tag
 * may leave if its own commit carries a passing stable note (a carried note
 * still works), OR its commit is a valid candidate for that version (the same
 * rule promote-stable uses, in its tag-push form) AND the dev tag it sits on
 * carries a passing stable note. Anything else is refused, naming both reasons.
 */
function rf_stable_tag_gate_problem(string $commit): string {
    $own = rf_release_gate_problem($commit, 'stable');
    if ($own === '') return '';
    // Only a candidate with NO note takes the dev-tag route (PM, room 20530). A
    // note that is there but fails, or cannot be read, is a refusal: it is never
    // overridden by the dev tag's gate.
    exec('git notes --ref=refs/notes/release-gates show ' . escapeshellarg($commit) . ' 2>&1', $noteLines, $noteCode);
    if ($noteCode === 0) return $own;
    // Without the candidate rule there is no second route: refuse as before.
    $rule = __DIR__ . '/_build/stable-candidate-check.php';
    if (!is_file($rule)) return $own;
    require_once $rule;
    $constants = rfc_show($commit, 'core/constants.php');
    if ($constants === null
        || !preg_match("/SNAPSMACK_VERSION_SHORT['\"]\s*,\s*['\"]([0-9]+\.[0-9]+\.[0-9]+)['\"]/", $constants, $m)) {
        return $own . '; and the commit is not a stable candidate (its version cannot be read as a stable number)';
    }
    $version = $m[1];
    $refusals = rfc_stable_candidate_refusals($version, $commit, 'refs/remotes/Github/dev', false, true);
    if ($refusals) {
        return $own . "; and it is not a stable candidate for {$version}: " . implode('; ', $refusals);
    }
    $gate = rfc_promotion_gate_commit($version);
    $devProblem = rf_release_gate_problem($gate, 'stable');
    if ($devProblem !== '') {
        return "the stable candidate for {$version} sits on v{$version}D ({$gate}), whose gate does not pass: {$devProblem}";
    }
    return '';
}

function rf_require_stable_tag_gate(string $commit): void {
    $problem = rf_stable_tag_gate_problem($commit);
    if ($problem !== '') rf_fail($problem);
}

function rf_require_release_gate(?string $commit = null, string $tier = 'stable'): void {
    // HEAD stays the default: tag-dev and the pre-push hook both ask about the
    // commit in hand. A promotion asks about the DEV TAG instead -- see
    // rfc_promotion_gate_commit() for why it cannot be HEAD there.
    $problem = rf_release_gate_problem($commit ?? rf_git(['rev-parse', 'HEAD']), $tier);
    if ($problem !== '') rf_fail($problem);
}

/**
 * SS-1206. REFUSE BEFORE THE BROWSER TESTS, NAMING WHAT IS MISSING.
 *
 * The browser half of the gate needs @playwright/test from
 * tools/browser-tests/node_modules. That directory is NOT committed, so it
 * exists only in whichever checkout somebody has installed it in -- and EVERY
 * git worktree lacks it. tests/browser-release-runner-regression.cjs also sets
 * the child's NODE_PATH to that directory inside the checkout under test,
 * overriding whatever the caller exported, so pointing a shared NODE_PATH at an
 * installed copy elsewhere does not help.
 *
 * The release flow requires a clean tree on dev, and a separate clean worktree
 * is the sensible way to get one while other work is in flight. So the
 * RECOMMENDED way to cut a release was also the way that tripped this, and it
 * cost 977D a full gate restart: the run died on a Node module-resolution
 * stack trace in the middle of the suite instead of saying what was wrong.
 *
 * Needing a dependency installed is reasonable. Finding out as a stack trace is
 * not. This is the same standard the skin registry now meets -- a failure names
 * the URL it tried and the transport that failed, instead of blaming the
 * firewall.
 *
 * The check is deliberately for the package's own directory rather than just
 * node_modules: a half-finished or pruned install has the parent and not the
 * package, and that fails in exactly the same confusing way.
 */
function rf_browser_dependency_problem(?string $checkout = null): string {
    $dir = ($checkout ?? dirname(__DIR__)) . '/tools/browser-tests';
    $pkg = $dir . '/node_modules/@playwright/test';
    if (is_dir($pkg)) return '';
    $has_parent = is_dir($dir . '/node_modules');
    return "the browser tests cannot run: @playwright/test is not installed.\n"
         . '  LOOKED FOR: ' . $pkg . "\n"
         . '  node_modules ' . ($has_parent ? "exists but does not contain that package\n"
                                            : "does not exist in that directory\n")
         . "  FIX IT WITH:  cd " . $dir . " && npm ci\n"
         . "  This is per-checkout. node_modules is not committed, so a fresh\n"
         . "  worktree never has it, and exporting NODE_PATH does not help because\n"
         . "  the runner test sets NODE_PATH itself. SS-1206.";
}

function rf_browser_tests(?string $checkout = null): void {
    $problem = rf_browser_dependency_problem($checkout);
    if ($problem !== '') rf_fail($problem);
    $checkout ??= dirname(__DIR__);
    rf_run(['node', $checkout . '/tests/browser-release-runner-regression.cjs']);
    rf_run(['node', $checkout . '/tools/browser-tests/run-regressions.cjs']);
}

/**
 * Public fleet evidence lives outside the release package but beside the
 * checkout by default. A release can override the location for durable
 * evidence storage without changing what is captured or weakening the gate.
 */
function rf_fleet_evidence_root(): string {
    $override = trim((string)getenv('SNAPSMACK_RELEASE_FLEET_EVIDENCE'));
    return $override !== '' ? $override : dirname(__DIR__) . '/outputs/release-fleet-safety-net';
}

function rf_fleet_capture(string $phase, string $commit): array {
    if (!in_array($phase, ['before', 'after'], true)) rf_fail('fleet capture phase must be before or after');
    if (!preg_match('/^[0-9a-f]{40}$/', $commit)) rf_fail('fleet capture must be bound to a full commit SHA');
    $base = rf_fleet_evidence_root() . '/' . $commit;
    $output = $base . '/' . $phase;
    $args = [
        'node', __DIR__ . '/browser-tests/release-fleet-safety-net-runner.cjs',
        '--phase=' . $phase,
        '--release=' . $commit,
        '--output=' . $output,
    ];
    if ($phase === 'after') $args[] = '--before=' . $base . '/before';
    rf_run($args);

    $manifestPath = $output . '/manifest.json';
    $raw = @file_get_contents($manifestPath);
    $manifest = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_string($raw) || !is_array($manifest)) {
        rf_fail("fleet {$phase} sweep did not produce a valid manifest at {$manifestPath}");
    }
    $expected = 17 * 3 * 2;
    if (($manifest['site_count'] ?? null) !== 17
        || ($manifest['surface_count'] ?? null) !== $expected
        || ($manifest['widths'] ?? null) !== [1920, 1024]
        || ($manifest['page_types'] ?? null) !== ['home', 'archive', 'solo']) {
        rf_fail("fleet {$phase} sweep must cover 17 sites x 3 page types x 2 widths ({$expected} surfaces)");
    }
    return [
        'phase' => 'pass',
        'site_count' => 17,
        'surface_count' => $expected,
        'manifest_sha256' => hash('sha256', $raw),
        'manifest_path' => $manifestPath,
    ];
}

function rf_tests(?string $checkout = null): void {
    // EVERY TEST FILE, NOT THE ONES WHOSE NAMES HAPPEN TO SAY "regression".
    //
    // This globbed tests/*regression.php and therefore NEVER RAN TWENTY TEST
    // FILES, among them the two that were failing in 0.7.977D while it was
    // being served to the fleet: thomas-the-bear-reaches-every-skin.php and
    // help-and-consent-reach-every-skin.php. The gate passed because it could
    // not see them. Also missed: every-page-kind-renders-a-whole-document.php
    // (the fault that sent eight skins a blogroll page with no <head>),
    // engines-reach-every-controller.php, strict-path-asset-parity.php,
    // agreed-rules-gate.php, and both promote-stable gate checks -- the checks
    // on the release machinery itself.
    //
    // A filename pattern is not a test selection. The same narrow pattern hid
    // two failures from my own sweeps for a whole day, and I was quoting "3 of
    // 316" when the real number was 3 of 337. The directory is the suite.
    //
    // *.php, not *.cjs: the node tests run in rf_browser_tests(). Helper
    // includes in tests/ use the .inc extension precisely so they are not
    // picked up here.
    $checkout ??= dirname(__DIR__);
    $tests = glob($checkout . '/tests/*.php') ?: [];
    if ($tests === []) rf_fail('no test files found in tests/ -- the suite glob is broken');
    foreach ($tests as $test) {
        rf_run([PHP_BINARY, $test]);
    }
    rf_run([PHP_BINARY, '-l', $checkout . '/smack-central/sc-release.php']);
    rf_run([PHP_BINARY, '-l', $checkout . '/core/updater.php']);
    rf_run([PHP_BINARY, '-l', __FILE__]);
    rf_browser_tests($checkout);
}

/** Resolve the live development package and bind it to its immutable source. */
function rf_hotfix_parent(string $version): string {
    $parts = snap_dev_release_parts($version);
    if ($parts === null || $parts[3] === 0) rf_fail('expected a version such as 0.7.1040D.1');
    $raw = rf_fetch_public_manifest('https://snapsmack.ca/releases/latest-dev.json');
    $manifest = is_string($raw) ? json_decode($raw, true) : null;
    $base = implode('.', array_slice($parts, 0, 3)) . 'D';
    $previous = $parts[3] === 1 ? $base : $base . '.' . ($parts[3] - 1);
    $parent = (string)($manifest['source_commit'] ?? '');
    if (($manifest['version'] ?? '') !== $previous
        || !preg_match('/^[a-f0-9]{40}$/D', $parent)
        || rf_remote_tag_target('v' . $previous, true) !== $parent) {
        rf_fail("the current published development package must be {$previous} with a matching GitHub tag");
    }
    $source = rf_git(['show', $parent . ':core/version-series.php']);
    if (!str_contains($source, 'function snap_dev_release_parts(')) {
        rf_fail('the published updater predates development hotfix support');
    }
    return $parent;
}

/** A candidate has one fix commit and one version/changelog commit. */
function rf_hotfix_check_candidate(string $head, string $parent, string $version): string {
    $chain = preg_split('/\R/', rf_git(['rev-list', '--parents', $parent . '..' . $head]));
    if (count($chain) !== 2) rf_fail('a hotfix requires one fix and one release metadata commit');
    [$candidate, $fix] = array_pad(explode(' ', $chain[0]), 2, '');
    if ($chain[0] !== "{$head} {$fix}" || $candidate !== $head
        || $chain[1] !== "{$fix} {$parent}") {
        rf_fail('the hotfix must be a linear continuation of the published parent');
    }
    $metadata = rf_git(['diff', '--name-only', $fix, $head]);
    if ($metadata !== "CHANGELOG.md\ncore/constants.php"
        || rf_git(['diff', '--name-only', $parent, $fix, '--', 'core/constants.php', 'CHANGELOG.md']) !== '') {
        rf_fail('only the final commit may change the version and changelog');
    }
    $constants = rf_git(['show', $head . ':core/constants.php']);
    $previousConstants = rf_git(['show', $fix . ':core/constants.php']);
    $versionDefinitions = "~(SNAPSMACK_VERSION(?:_SHORT)?',\s*')[^']*~";
    if (preg_replace($versionDefinitions, '$1', $constants)
        !== preg_replace($versionDefinitions, '$1', $previousConstants)) {
        rf_fail('release metadata changed more than the two version literals in constants.php');
    }
    $literal = preg_quote($version, '~');
    if (!preg_match("~SNAPSMACK_VERSION_SHORT',\s*'{$literal}'~", $constants)
        || !preg_match("~SNAPSMACK_VERSION',\s*'[^']*\b{$literal}'~", $constants)) {
        rf_fail('both source version constants must match the hotfix version');
    }
    return $fix;
}

/** Hash the exact Git diff bytes, including final whitespace and binary data. */
function rf_hotfix_delta_hash(string $before, string $after): string {
    $args = ['git', 'diff', '--binary', '--full-index', '--no-ext-diff', '--no-textconv', $before, $after];
    $process = proc_open($args, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!is_resource($process)) rf_fail('could not read the hotfix delta');
    $hash = hash_init('sha256');
    $size = hash_update_stream($hash, $pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $size === 0) rf_fail('could not verify a nonempty hotfix delta');
    return hash_final($hash);
}

// Requiring this file from a test must not run a command. When it is the
// script being run, argv[0] is this file; when it is included, it is not.
if (!isset($argv[0]) || realpath($argv[0]) !== realpath(__FILE__)) return;

$command = strtolower($argv[1] ?? 'status');

if ($command === 'status') {
    echo "Branch: " . rf_branch() . "\n";
    echo "Commit: " . rf_git(['rev-parse', '--short', 'HEAD']) . "\n";
    echo "Source version: " . rf_source_version() . "\n";
    $split = rf_dirty_split();
    echo "Working tree: " . ($split['shipping'] === [] ? 'clean for release' : 'dirty') . "
";
    if ($split['shipping'] !== []) {
        echo 'Uncommitted release files (' . count($split['shipping']) . "):
";
        foreach (array_slice($split['shipping'], 0, 20) as $path) echo "  {$path}
";
        if (count($split['shipping']) > 20) echo '  ... and ' . (count($split['shipping']) - 20) . " more
";
    }
    if ($split['ignored'] !== []) {
        echo 'Outside the release, left alone: ' . count($split['ignored']) . " file(s)
";
    }
    $mergedBranches = rf_merged_remote_branches();
    echo 'Merged remote feature branches: ' . count($mergedBranches) . "\n";
    foreach ($mergedBranches as $branch) echo "  {$branch}\n";
    exit(0);
}

if ($command === 'gate-check') {
    // Asked by .githooks/pre-push about the commit a tag points at, before the
    // tag is allowed to leave the machine. Silent and exit 0 when the commit
    // may be released; one line on stderr and exit 1 when it may not.
    $target = $argv[2] ?? 'HEAD';
    $commit = rf_git(['rev-parse', $target . '^{commit}']);
    if ($commit === '') rf_fail("cannot resolve {$target} to a commit");
    $tierFlag = $argv[3] ?? '--tier=stable';
    if (!in_array($tierFlag, ['--tier=dev', '--tier=stable', '--tier=hotfix'], true)) rf_fail('unknown release gate tier');
    if ($tierFlag === '--tier=stable') {
        rf_require_stable_tag_gate($commit);
    } else {
        rf_require_release_gate($commit, substr($tierFlag, 7));
    }
    if ($tierFlag === '--tier=hotfix') {
        $version = $argv[4] ?? '';
        $record = rf_existing_release_note($commit)['hotfix_gate'];
        if ($record['version'] !== $version || $record['parent'] !== rf_hotfix_parent($version)) {
            rf_fail('hotfix tag does not match the gate note or current published parent');
        }
        $tagRef = 'refs/tags/v' . $version;
        $tagObject = rf_git(['cat-file', 'tag', $tagRef]);
        [, $message] = array_pad(explode("\n\n", $tagObject, 2), 2, '');
        $annotation = json_decode($message, true);
        if ($annotation !== $record || rf_git(['rev-parse', $tagRef . '^{commit}']) !== $commit) {
            rf_fail('annotated hotfix tag does not carry the exact gate note for its target');
        }
        rf_hotfix_check_candidate($commit, $record['parent'], $version);
    }
    echo "release gate passes for {$commit}\n";
    exit(0);
}

if ($command === 'fleet-before' || $command === 'fleet-after') {
    rf_require_dev();
    rf_require_clean();
    $target = $argv[2] ?? 'HEAD';
    $commit = rf_git(['rev-parse', $target . '^{commit}']);
    if ($commit === '') rf_fail("cannot resolve {$target} to a commit");
    $phase = $command === 'fleet-before' ? 'before' : 'after';
    $result = rf_fleet_capture($phase, $commit);
    echo strtoupper($phase) . " FLEET SAFETY NET PASS for {$commit}: "
        . $result['surface_count'] . " surfaces.\n";
    exit(0);
}

if ($command === 'push-dev') {
    rf_require_dev();
    rf_require_clean();
    rf_require_no_merged_remote_branches();
    rf_git(['push', 'Github', 'dev'], false);
    echo "DEV PUSH COMPLETE. No release tag or manifest was changed.\n";
    exit(0);
}

if ($command === 'verify-hotfix-backmerge') {
    $version = $argv[2] ?? '';
    $parts = snap_dev_release_parts($version);
    if ($parts === null || $parts[3] === 0) rf_fail('expected a hotfix version');
    $tag = 'v' . $version;
    $head = rf_remote_tag_target($tag, true);
    if ($head === '') rf_fail('the hotfix tag is not on GitHub');
    $raw = rf_fetch_public_manifest('https://snapsmack.ca/releases/latest-dev.json');
    $manifest = is_string($raw) ? json_decode($raw, true) : null;
    if (($manifest['version'] ?? '') !== $version || ($manifest['source_commit'] ?? '') !== $head) {
        $receipt = rf_fetch_public_manifest('https://snapsmack.ca/releases/dev-hotfix-' . rawurlencode($version) . '.json');
        $manifest = is_string($receipt) ? json_decode($receipt, true) : null;
    }
    if (($manifest['version'] ?? '') !== $version
        || ($manifest['source_commit'] ?? '') !== $head
        || ($manifest['track'] ?? '') !== 'dev'
        || !preg_match('/^[0-9a-f]{64}$/D', (string)($manifest['checksum_sha256'] ?? ''))
        || !preg_match('/^[0-9a-f]{128}$/D', (string)($manifest['signature'] ?? ''))) {
        rf_fail('could not verify the published hotfix or its release receipt');
    }
    $record = rf_existing_release_note($head)['hotfix_gate'] ?? [];
    rf_require_release_gate($head, 'hotfix');
    if ($record['version'] !== $version) rf_fail('tag does not match the recorded hotfix');
    $fix = rf_hotfix_check_candidate($head, $record['parent'], $version);
    rf_git(['fetch', '--no-tags', 'Github', 'dev']);
    if (rf_git(['merge-base', 'FETCH_HEAD', $fix]) !== $fix
        && rf_git(['cherry', 'FETCH_HEAD', $fix, $record['parent']]) !== "- {$fix}") {
        rf_fail('dev does not contain the hotfix commit or an equivalent patch-id');
    }
    echo "Verified {$version} fix {$fix} in dev. The hotfix branch can be retired.\n";
    exit(0);
}

if ($command === 'tag-hotfix') {
    $version = $argv[2] ?? '';
    $tag = 'v' . $version;
    $flags = [];
    foreach (array_slice($argv, 3) as $arg) {
        if (!preg_match('/^--([a-z-]+)=(.+)$/D', $arg, $match)) rf_fail("invalid option {$arg}");
        $flags[$match[1]] = $match[2];
    }
    $checkout = realpath($flags['worktree'] ?? '.');
    if ($checkout === false || !is_file($checkout . '/core/constants.php') || !chdir($checkout)) {
        rf_fail('provide the development hotfix checkout with --worktree');
    }
    rf_require_clean();
    if (!str_starts_with(rf_branch(), 'codex/hotfix-')) rf_fail('use a dedicated codex/hotfix- branch');
    $parent = rf_hotfix_parent($version);
    $head = rf_git(['rev-parse', 'HEAD']);
    $fix = rf_hotfix_check_candidate($head, $parent, $version);
    $changelog = rf_git(['show', $head . ':CHANGELOG.md']);
    if (!preg_match('/^## ' . preg_quote($version, '/') . '(?:\s|$)/m', $changelog)) {
        rf_fail("CHANGELOG.md has no versioned {$version} section");
    }
    if (rf_tag_target($tag) !== '' || rf_remote_tag_target($tag) !== '') rf_fail("tag {$tag} already exists");
    $note = ['version' => $version, 'commit' => $head, 'parent' => $parent];
    foreach (['ticket', 'eligibility-reference', 'reviewer', 'review-reference', 'render-reference', 'target-test'] as $flag) {
        if (trim($flags[$flag] ?? '') === '') rf_fail("hotfix needs --{$flag}=...");
        $note[str_replace('-', '_', $flag)] = $flags[$flag];
    }
    if (!preg_match('~^tests/[a-zA-Z0-9_.-]+\.php$~D', $note['target_test'])
        || !is_file($note['target_test'])) {
        rf_fail('the targeted check must be an existing PHP test in tests/');
    }
    rf_run([PHP_BINARY, 'tools/check-added-styles.php', '--commit', $fix]);
    rf_run([PHP_BINARY, 'tools/check-added-styles.php', '--commit', $head]);
    rf_run([PHP_BINARY, $note['target_test']]);
    $note['suite'] = 'candidate';
    $tested = $flags['tested-dev-commit'] ?? '';
    if ($tested !== '' && ($flags['clean-cherry-pick'] ?? '') === 'yes') {
        if (!preg_match('/^[a-f0-9]{40}$/D', $tested)) rf_fail('use a full tested commit SHA');
        rf_git(['fetch', '--no-tags', 'Github', 'dev']);
        rf_git(['merge-base', '--is-ancestor', $tested, 'FETCH_HEAD']);
        rf_require_release_gate($tested, 'dev');
        $taggedAfterSuite = false;
        foreach (preg_split('/\R/', rf_git(['tag', '--points-at', $tested, '--list', 'v*D'])) as $testedTag) {
            if (snap_dev_release_parts(substr($testedTag, 1)) !== null
                && rf_remote_tag_target($testedTag, true) === $tested) {
                $taggedAfterSuite = true;
                break;
            }
        }
        if ($taggedAfterSuite
            && rf_hotfix_delta_hash($tested . '^', $tested) === rf_hotfix_delta_hash($parent, $fix)) {
            $note['suite'] = 'exact-dev-delta';
            $note['tested_dev_commit'] = $tested;
        }
    }
    if ($note['suite'] === 'candidate') rf_tests($checkout);
    rf_require_clean();
    if (rf_git(['rev-parse', 'HEAD']) !== $head
        || rf_hotfix_parent($version) !== $parent || rf_remote_tag_target($tag) !== '') {
        rf_fail('published state changed during verification');
    }
    $gate = rf_existing_release_note($head);
    $gate['hotfix_gate'] = $note;
    rf_write_gate_note($head, $gate);
    $subject = tempnam(sys_get_temp_dir(), 'rfhotfix');
    if ($subject === false || file_put_contents($subject, json_encode($note, JSON_UNESCAPED_SLASHES)) === false) {
        rf_fail('could not write the hotfix tag annotation');
    }
    rf_git(['tag', '-a', '-F', $subject, $tag, $head]);
    unlink($subject);
    echo "HOTFIX TAGGED LOCALLY: {$tag} at {$head}. Owner push and publish remain pending.\n";
    exit(0);
}

if ($command === 'tag-dev') {
    // --no-push: CREATE THE TAG AND STOP, LEAVING THE PUSH TO SEAN.
    //
    // This command ran every gate and then pushed dev and the tag
    // unconditionally, so there was no way to prepare a tag for the owner to
    // push. Codex hit that preparing 977D under a local-tag-only instruction
    // and correctly refused to work around it. Pushing a tag is the owner's,
    // and a tool with no way to express that invites someone to bypass it.
    //
    // EVERY GATE STILL RUNS. This is not a shortcut: the branch check, the
    // clean check, the version and changelog checks, the tag-collision check,
    // the test suite and the release gate all happen exactly as before, and
    // the tag is only created if all of them pass. The single difference is
    // the two pushes at the end. Default behaviour is untouched.
    $no_push = in_array('--no-push', $argv, true);
    // The version was $argv[2]. Take the first non-flag argument instead, so
    // the flag can sit on either side of it.
    $version_arg = '';
    for ($i = 2; $i < count($argv); $i++) {
        if (strncmp((string)$argv[$i], '--', 2) === 0) continue;
        $version_arg = (string)$argv[$i];
        break;
    }
    rf_require_dev();
    rf_require_clean();
    rf_require_no_merged_remote_branches(12);
    $version = rf_version($version_arg);
    $dev_version = $version . 'D';
    if (rf_source_version() !== $dev_version) {
        rf_fail("source version is " . rf_source_version() . "; expected {$dev_version}");
    }
    rf_require_changelog($dev_version);
    // Best effort only: unrelated historical tag drift must not stop a release.
    // The authoritative answer comes from rf_remote_tag_target() below.
    rf_git_tolerant(['fetch', 'Github', '--tags', '--prune']);
    $tag = 'v' . $version . 'D';
    if (rf_tag_target($tag) !== '') rf_fail("tag {$tag} already exists locally; use the next version");
    if (rf_remote_tag_target($tag) !== '') rf_fail("tag {$tag} already exists ON ORIGIN and is immutable; use the next version");
    rf_require_next_dev_version($version);
    // SS-2131: a development tag must contain master, or its stable release
    // cannot be promoted (master would not fast-forward).
    require_once __DIR__ . '/_build/stable-candidate-check.php';
    $masterProblem = rfc_dev_tag_master_problem('HEAD', 'Github');
    if ($masterProblem !== '') rf_fail($masterProblem);
    rf_require_packaged_tag_alignment($version);
    rf_require_admin_style_quota($dev_version, rf_git(['rev-parse', 'HEAD']));
    rf_require_release_gate(null, 'dev');
    rf_tests();
    rf_git(['tag', $tag]);
    if ($no_push) {
        $sha = rf_git(['rev-parse', $tag . '^{commit}']);
        echo "BETA TAGGED LOCALLY: {$tag} at {$sha}\n";
        echo "NOT PUSHED. Nothing has left this machine, so the tag can still be\n";
        echo "moved or deleted. Once it is pushed it is immutable.\n\n";
        echo "FOR SEAN, when he is ready:\n";
        echo "  git push Github dev\n";
        echo "  git push Github {$tag}\n\n";
        echo "Both are needed and in that order: pushing the tag without the branch\n";
        echo "leaves a tag pointing at a commit origin has never seen.\n";
        echo "Then build it only in Smack Central's BITCHIN' panel.\n";
        exit(0);
    }
    rf_git(['push', 'Github', 'dev'], false);
    rf_git(['push', 'Github', $tag], false);
    echo "BETA TAGGED: {$tag}. Build it only in Smack Central's BITCHIN' panel.\n";
    exit(0);
}

if ($command === 'promote-stable') {
    // SS-1077. THIS COMMAND COULD NOT RUN FOR ANY VERSION, and had never run.
    //
    // tag-dev requires SNAPSMACK_VERSION_SHORT to read <version>D at the
    // commit it tags. This command required it to read <version> at that same
    // commit, because it required the dev tag to point at HEAD. One constant
    // cannot hold both values, so no commit satisfied both and the stable
    // channel sat on 0.7.670 from 9 September to 30 October 2026 with no way
    // off it. The old checks are replaced by a rule about the shape of a
    // CANDIDATE COMMIT: one commit above the dev tag whose entire difference
    // from that tag is the two version lines and an added changelog section.
    //
    // The rule itself lives in tools/_build/stable-candidate-check.php as pure
    // functions, so it can be proved against throwaway repositories in
    // tests/promote-stable-accepts-only-the-version-commit.php. A gate tested
    // against this repository's own refs would pass by agreeing with today's
    // state and keep passing after the rule was deleted.
    require_once __DIR__ . '/_build/stable-candidate-check.php';

    rf_require_clean();
    rf_require_no_merged_remote_branches();
    $version = rf_version($argv[2] ?? '');
    if (($argv[3] ?? '') !== '--yes') rf_fail('promotion requires the explicit --yes argument');

    // NOT rf_require_dev(). The candidate cannot be on dev: dev has to stay at
    // the dev tag, which the rule below checks. Standing on dev with the
    // candidate committed to it would leave a commit on the local dev branch
    // that must never be pushed there, so refuse it by name rather than let
    // somebody find out later.
    if (rf_branch() === 'dev') {
        rf_fail('promote-stable runs from the candidate branch, not from dev. '
            . 'dev must stay at the dev tag; a candidate commit on dev would be a '
            . 'commit that must never be pushed to dev.');
    }

    // Tolerant for the same reason as tag-dev: 1271 of this repository's local
    // tags disagree with origin, none of them release tags, and git refuses to
    // clobber each one -- which turned a fetch nothing depends on into a gate
    // that could not pass. The stable gate below reads refs/remotes/Github/dev,
    // which the branch fetch above keeps current.
    rf_git_tolerant(['fetch', 'Github', '--tags', '--prune']);

    $refusals = rfc_stable_candidate_refusals($version, 'HEAD', 'refs/remotes/Github/dev');
    if ($refusals !== []) {
        rf_fail("this is not a stable candidate for {$version}:\n      "
            . implode("\n      ", $refusals)
            . "\n  A candidate is ONE commit on top of v{$version}D changing only the two "
            . 'version lines in core/constants.php and adding a CHANGELOG.md section.');
    }

    $head = rf_git(['rev-parse', 'HEAD']);
    $stable_tag = 'v' . $version;

    // THE MASTER LINE IS A SEPARATE, UNRESOLVED PROBLEM. SS-1079.
    //
    // This command finishes by pushing HEAD to master. That cannot fast-forward
    // today: master and the dev line have diverged, so master is not an
    // ancestor of any dev commit and the remote would refuse the push. The old
    // code tested this with `merge-base --is-ancestor master HEAD` through
    // rf_git, which dies on a non-zero exit with git's own message and no
    // explanation -- and it tested the LOCAL master, which in this checkout is
    // seven weeks behind the remote one.
    //
    // Refuse here, before anything is tagged, and say what the actual problem
    // is. Creating a tag and then failing at the push leaves a published tag
    // behind for a promotion that did not happen.
    [$ancestor_code] = rfc_git([
        'merge-base', '--is-ancestor', 'refs/remotes/Github/master', 'HEAD',
    ]);
    if ($ancestor_code !== 0) {
        rf_fail('Github/master is not an ancestor of this commit, so pushing the '
            . "promotion to master cannot fast-forward and the remote will refuse it.\n"
            . "  master and the development line have diverged; the current stable tag\n"
            . "  sits on master and is not an ancestor of dev. What master is for has to\n"
            . "  be decided before a stable release can be cut from the dev line --\n"
            . "  Smack Central's skin packager still offers master as the BORING ref, so\n"
            . "  it is not vestigial. SS-1079. Nothing has been tagged.");
    }
    rf_tests();
    $gate_commit = rfc_promotion_gate_commit($version);
    if ($gate_commit === '') {
        rf_fail("v{$version}D does not exist, so no release gate authorises this "
            . 'promotion. Nothing has been tagged.');
    }
    rf_require_release_gate($gate_commit);
    rf_git(['push', 'Github', 'HEAD:master'], false);
    rf_git(['tag', $stable_tag]);
    rf_git(['push', 'Github', $stable_tag], false);
    rf_git(['branch', '-f', 'master', 'HEAD']);
    echo "STABLE PROMOTED: {$stable_tag}. Build it in Smack Central's BORING panel.\n";
    exit(0);
}

if ($command === 'gate-note') {
    // The gate note used to be hand-written JSON: the commit sha copied by
    // hand, the skin count counted by hand, the inventory hash computed by
    // hand. Every one of those is derivable, and getting one wrong refuses the
    // tag with a message about a field rather than about the release. What is
    // NOT derivable is the sign-off, so this still refuses unless each of the
    // four judgements is stated outright. The check is unchanged; only the
    // typing is gone.
    rf_require_dev();
    rf_require_clean();

    $flags = [];
    foreach (array_slice($argv, 2) as $arg) {
        if (!preg_match('/^--([a-z-]+)=(.+)$/', $arg, $m)) {
            rf_fail("unrecognised argument '{$arg}'; expected --name=value");
        }
        // Repeatable, so it is collected separately below rather than
        // overwriting itself in $flags.
        if (in_array($m[1], ['skin-render-change', 'skin-evidence'], true)) continue;
        $flags[$m[1]] = $m[2];
    }
    $tier = $flags['tier'] ?? 'stable';
    if (!in_array($tier, ['dev', 'stable'], true)) rf_fail('unknown release gate tier');
    $required = [
        'security' => 'pass',
        'authority' => 'approved',
    ];
    $required += $tier === 'dev'
        ? ['tests' => 'pass', 'code-review' => 'pass']
        : ['parity' => 'pass', 'skin-render-parity' => 'pass'];
    $missing = [];
    foreach ($required as $flag => $expected) {
        if (($flags[$flag] ?? '') !== $expected) $missing[] = "--{$flag}={$expected}";
    }
    if ($missing) {
        rf_fail("this release has not been signed off. State each judgement outright:
      "
            . implode("
      ", $missing)
            . "
  Nothing here is inferred, because a gate that signs itself is not a gate.");
    }

    $parityPath = $flags['demo-parity-record'] ?? '';
    if ($parityPath === '') {
        rf_fail('this release has no real-site parity record. Provide '
            . '--demo-parity-record=<json file>.');
    }
    $parityRaw = @file_get_contents($parityPath);
    $parityRecord = is_string($parityRaw) ? json_decode($parityRaw, true) : null;
    if (!is_string($parityRaw) || !is_array($parityRecord)) {
        rf_fail("could not read a JSON demo-parity record from {$parityPath}");
    }
    $head = rf_git(['rev-parse', 'HEAD']);
    $parityProblem = rf_demo_parity_record_problem($parityRecord, $head);
    if ($parityProblem !== '') rf_fail($parityProblem);

    // Run the actual browsers before recording their result, never accept a
    // hand-typed --browser-pass assertion. Clean inputs bind the run to HEAD.
    rf_require_clean();
    if ($tier === 'dev') {
        [$baseline] = rf_dev_skin_scope($head);
        $skinEvidence = [];
        foreach (array_slice($argv, 2) as $arg) {
            if (!str_starts_with($arg, '--skin-evidence=')) continue;
            $pair = explode(':', substr($arg, strlen('--skin-evidence=')), 2);
            if (count($pair) !== 2 || isset($skinEvidence[$pair[0]])) {
                rf_fail('use one --skin-evidence=target:reference for each changed skin or CSS asset');
            }
            $skinEvidence[$pair[0]] = $pair[1];
        }
        $devGate = [
            'commit' => $head,
            'security' => $flags['security'],
            'tests' => $flags['tests'],
            'test_reference' => $flags['test-reference'] ?? '',
            'code_review' => $flags['code-review'],
            'reviewer' => $flags['reviewer'] ?? '',
            'review_reference' => $flags['review-reference'] ?? '',
            'authority_review' => $flags['authority'],
            'skin_baseline' => $baseline,
            'skin_evidence' => $skinEvidence,
        ] + rf_demo_parity_note_fields($parityRecord, $parityRaw);
        // The tool runs the admin screenshot gate itself when this build
        // changes the admin; nobody types a pass (SS-1780).
        if (rf_dev_admin_scope($head) !== []) {
            $devGate += rf_admin_pixel_capture($head, 'rf_run', 'rf_fail');
        }
        $problem = rf_dev_gate_problem($head, $devGate);
        if ($problem !== '') rf_fail($problem);
        $note = rf_existing_release_note($head);
        $note['dev_gate'] = $devGate;
        rf_write_gate_note($head, $note);
        rf_require_release_gate($head, 'dev');
        echo "D-BUILD GATE NOTE WRITTEN for {$head}. The tag command runs the full test suite.\n";
        exit(0);
    }

    $fleetBefore = rf_fleet_capture('before', $head);
    rf_browser_tests();
    $adminPixels = rf_admin_pixel_capture($head, 'rf_run', 'rf_fail');   // SS-1780
    $skinDirs = glob(dirname(__DIR__) . '/skins/*/manifest.json') ?: [];
    $skinNames = array_map(static fn (string $manifest): string => basename(dirname($manifest)), $skinDirs);
    sort($skinNames, SORT_STRING);

    // SKIN RENDER CHANGES ARE DERIVED, NOT ASSUMED EMPTY.
    //
    // This field was hardcoded to []. On 0.7.997D that was simply untrue:
    // GLIDE, RATIONAL GEO, GALLERIA and TILEZ all had skin files change since
    // v0.7.996D, so signing the note as written would have recorded an empty
    // render-change list for a release that moved four skins. Codex caught it
    // while preparing the evidence and refused to sign rather than work round
    // it, which is exactly right: a gate note is a record, and a field the
    // tool fills in wrongly is worse than one it asks about.
    //
    // WHICH skins changed is derivable, so the tool derives it. WHY each
    // changed, and what it was compared against, are judgements, so the tool
    // REFUSES until the signer states them -- naming the skins it found. You
    // cannot sign [] for a release that moved a skin, and you cannot be made
    // to invent a reason either.
    $previousTag = trim((string)@shell_exec('git tag --merged HEAD --list "v*D" --sort=-v:refname'));
    $previousTag = $previousTag === '' ? '' : (string)strtok($previousTag, "
");
    $changed = [];
    if ($previousTag !== '') {
        $diff = (string)@shell_exec('git diff --name-only '
            . escapeshellarg($previousTag) . ' HEAD -- skins/');
        foreach (preg_split('/\R/', $diff) ?: [] as $line) {
            if (preg_match('~^skins/([^/]+)/~', trim($line), $m)) $changed[$m[1]] = true;
        }
    }
    $changedSkins = array_values(array_intersect(array_keys($changed), $skinNames));
    sort($changedSkins, SORT_STRING);

    $renderChanges = [];
    foreach (array_slice($argv, 2) as $arg) {
        if (preg_match('/^--skin-render-change=([^:]+):([^:]+):(.+)$/', $arg, $m)) {
            $renderChanges[] = ['skin' => trim($m[1]), 'reason' => trim($m[2]),
                                'pre_strip_reference' => trim($m[3])];
        }
    }
    $declared = array_map(static fn (array $c): string => $c['skin'], $renderChanges);
    $undeclared = array_values(array_diff($changedSkins, $declared));
    if ($undeclared !== []) {
        rf_fail("these skins changed since {$previousTag} and the note would record none of them:
"
            . '  ' . implode(', ', $undeclared) . "
"
            . "  Declare each one:
"
            . "    --skin-render-change=<skin>:<reason>:<what it was compared against>
"
            . '  Nothing is assumed empty any more.');
    }


    $note = [
        'commit' => $head,
        'security' => 'pass',
        'parity' => 'pass',
        'skin_render_parity' => 'pass',
        'authority_review' => 'approved',
        'skin_count' => count($skinNames),
        'skin_inventory_sha256' => hash('sha256', implode("
", $skinNames)),
        'skin_render_changes' => $renderChanges,
        'browser_regressions' => 'pass',
        'fleet_before' => $fleetBefore['phase'],
        'fleet_before_site_count' => $fleetBefore['site_count'],
        'fleet_before_surface_count' => $fleetBefore['surface_count'],
        'fleet_before_manifest_sha256' => $fleetBefore['manifest_sha256'],
    ];
    $note = array_merge($note, rf_demo_parity_note_fields($parityRecord, $parityRaw), $adminPixels);
    if (isset($flags['tests'])) $note['tests'] = $flags['tests'];
    if (isset($flags['authority-by'])) $note['authority'] = $flags['authority-by'];

    $existing = rf_existing_release_note($head);
    if (isset($existing['dev_gate'])) $note['dev_gate'] = $existing['dev_gate'];
    rf_write_gate_note($head, $note);

    // Prove it by the same code the tag uses, rather than by assertion.
    rf_require_release_gate();
    echo "GATE NOTE WRITTEN for {$head} (" . count($skinNames) . " skins). "
        . "It is checked again when you tag.
";
    exit(0);
}

rf_fail("unknown command; use status, gate-check, gate-note, fleet-before, "
      . "fleet-after, push-dev, tag-dev [--no-push], tag-hotfix, verify-hotfix-backmerge, or promote-stable\n"
      . "  tag-dev --no-push  runs every gate and creates the tag LOCALLY, "
      . "leaving both pushes to Sean");
// ===== SNAPSMACK EOF =====
