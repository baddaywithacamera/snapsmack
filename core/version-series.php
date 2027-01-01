<?php
declare(strict_types=1);

/**
 * SNAPSMACK - the version series, and the gate that keeps everything in it
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * WHY THIS EXISTS. SnapSmack is in alpha and every version is meant to be
 * 0.7.x. Several skins drifted to 1.x and 2.x anyway -- IMPACT PRINTER reached
 * 2.1.30, RATIONAL GEO 2.1.46 -- and 19 of the 30 skins are at 0.8 or above.
 * Sean asked for it to stop and it carried on, so asking is not the mechanism:
 * the tools refuse it now. His words, relayed by the PM on 2026-11-26: every
 * skin, desktop tool and core version is 0.7.x while SnapSmack is in alpha;
 * nothing at 0.8, 0.9 or 1.x; "stable" and "beta" are STATUS LABELS and never
 * version numbers.
 *
 * TWO RULES, both enforced here and nowhere else, so there is one spelling:
 *   1. SERIES. the version must be UNDER 0.8 -- major 0, minor at most 7.
 *      Not "exactly 0.7": Sean's mapping says the skins already below 0.8 keep
 *      their numbers and names TILEZ, GLIDE, SCROLL, ONYX and TELEGRAM among
 *      them, so 0.1.x and 0.2.x are correct as they stand. Demanding 0.7 would
 *      force a re-baseline he explicitly said not to do. His one condition is
 *      the invariant: everything under 1.0, nothing at 0.8 or above.
 *   2. STEP. a published version must be exactly the last published one plus
 *      one on the patch, with the series unchanged. No jumps, no re-publishing
 *      the same number. TILEZ 0.2.79 publishes 0.2.80, not 0.7.80.
 *
 * AND THE MAPPING, which is a one-time move Sean delegated with one condition,
 * everything stays under 1.0:
 *   - at 0.8.0 or above  -> 0.7.(its current patch + 1)
 *   - already below 0.8  -> unchanged; its next publish is just +1
 * Worked examples he gave: IMPACT PRINTER 2.1.30 -> 0.7.31, RATIONAL GEO
 * 2.1.46 -> 0.7.47, PHOTOGRAM 2.0.33 -> 0.7.34, 50 SHADES 1.7.9 -> 0.7.10,
 * ALFRED 1.0.30 -> 0.7.31, THE GRID 1.3.64 -> 0.7.65.
 *
 * A re-baselined release carries version_epoch 1 so that a site holding the
 * old 2.1.30 treats 0.7.31 as newer -- see snap_compare_release_versions() below. Without the epoch every one of those sites would refuse
 * the update for ever and nobody would be told.
 *
 * NOTHING HERE REPUBLISHES ANYTHING. These are rules and a table; the
 * packager, updater and installer call them.
 *
 * SUPERSEDED IN ONE RESPECT (PM room 15217, 2026-12-08). Sean's 1 Dec SemVer
 * rubric (SS-1512) is the later, more specific ruling: the MINOR is a
 * maturity score -- 0.1-0.2 loads, 0.3-0.5 its feature works, 0.6-0.8
 * feature-complete with parity, 0.9 done for his own use -- and 1.0 is reached
 * by nothing until SNAPSMACK leaves alpha. So the series rule below is now
 * UNDER 1.0 (major 0), not under 0.8: a skin Sean scored 0.9 is publishable.
 * The 27 Nov text above is kept as the record of how the gate began. The
 * web Skin Packager (sc-skins.php) now calls this gate too; until 1033D only
 * the command-line packager did, which is how five skins shipped at 1.x on
 * 8 Dec.
 */

/**
 * Parse a core development version as [major, minor, patch, hotfix].
 * A regular development build has hotfix number zero.
 */
function snap_dev_release_parts(string $version): ?array {
    if (preg_match('/^(\d+)\.(\d+)\.(\d+)D(?:\.([1-9]\d*))?$/D', trim($version), $parts) !== 1) {
        return null;
    }
    return [(int)$parts[1], (int)$parts[2], (int)$parts[3], (int)($parts[4] ?? 0)];
}

// --- VERSION COMPARISON ---
// Versions are standard three-part semver: 0.7.17, 0.7.18, etc.
// Milestone map: 0.7.x = Alpha, 0.8.x = Closed Beta, 0.9.x = Open Beta, 1.0 = Stable.
//
// Legacy installs (pre-0.7.17) used a letter-suffix scheme (0.7.9P, etc.).
// This function handles both formats: it normalises a trailing letter to a
// fourth numeric segment (a=1, b=2, ...) before delegating to version_compare().
// Plain semver strings pass through unmodified (appended .0 is harmless).
//
// Usage: snap_compare_release_versions('0.7.123', '0.7.123', '>') => true
//        snap_compare_release_versions('0.7.9p', '0.7.9n', '>') => true (legacy)
//
// --- THE EPOCH, AND WHY A NUMBER CAN GO DOWN ---
//
// SnapSmack is in alpha and every version is meant to be 0.7.x, but several
// skins and tools drifted to 1.x and 2.x. Sean asked for that to stop and it
// carried on, so the numbers are being brought back: IMPACT PRINTER 2.1.30
// becomes 0.7.31, RATIONAL GEO 2.1.46 becomes 0.7.47, and so on.
//
// Semver says 2.1.30 is NEWER than 0.7.31, so without something else every
// site holding the old number would refuse the re-baselined release for ever
// and silently stay behind. That something else is an EPOCH: an integer that
// is compared BEFORE the version, written as "epoch:version" the way Debian
// and RPM have done it for twenty years.
//
//   snap_compare_release_versions('1:0.7.31', '0:2.1.30', '>')  => true
//
// A version with no colon is epoch 0, so every existing call and every
// installed copy keeps behaving exactly as it did. The epoch only ever rises,
// and only when Sean re-bases a series; it is not a version number and nobody
// sets it per release.
function snap_compare_release_versions(string $v1, string $v2, string $op = '>'): bool {
    $split = function (string $v): array {
        // "1:0.7.31" → [1, '0.7.31']. No colon → epoch 0, which is what every
        // version in the wild before the re-baseline is.
        if (preg_match('/^\s*(\d+)\s*:\s*(.*)$/', $v, $m) === 1) {
            return [(int)$m[1], $m[2]];
        }
        return [0, $v];
    };
    $normalise = function (string $v): string {
        // Strip non-numeric prefix (e.g. 'Alpha 0.7.182' → '0.7.182').
        $v = preg_replace('/^[^0-9]+/', '', $v);
        $dev = snap_dev_release_parts($v);
        if ($dev !== null && $dev[3] > 0) {
            // Keep the legacy numeric value of D and sort its hotfixes after it.
            return implode('.', array_slice($dev, 0, 3)) . '.4.' . $dev[3];
        }
        if (preg_match('/^(\d+(?:\.\d+)*)([a-z])$/i', $v, $m)) {
            return $m[1] . '.' . (ord(strtolower($m[2])) - ord('a') + 1);
        }
        return $v . '.0';
    };
    [$e1, $r1] = $split($v1);
    [$e2, $r2] = $split($v2);
    if ($e1 !== $e2) {
        // The epoch decides, and the version is not consulted at all: that is
        // the whole point of having one.
        return version_compare((string)$e1, (string)$e2, $op);
    }
    return version_compare($normalise($r1), $normalise($r2), $op);
}

/**
 * The comparable version of a package entry, epoch included.
 *
 * Pass this, not $entry['version'], wherever a REMOTE package is compared
 * against an INSTALLED one. A registry entry or manifest declares its epoch as
 * version_epoch; absent means 0, which is every release made before the
 * re-baseline.
 */
function snap_release_version_with_epoch(array $entry, string $version_key = 'version'): string {
    $version = (string)($entry[$version_key] ?? '0.0');
    $epoch = (int)($entry['version_epoch'] ?? 0);
    return $epoch > 0 ? $epoch . ':' . $version : $version;
}

/** The only series anything may be published on while SnapSmack is in alpha. */
const SNAP_VERSION_SERIES = '0.7';

/** The epoch a re-baselined release carries. Raised only when Sean re-bases. */
const SNAP_VERSION_EPOCH = 1;

/**
 * Split a version into [major, minor, patch, buildLetter], or null.
 *
 * FOUR elements, not three: the build letter is the fourth and is '' when
 * there is none. Muse's nit on b39bbb97 -- this docblock still promised three
 * after the letter was added, which is the same kind of stale comment she
 * caught in the file header.
 *
 * A lowercase d is accepted and normalised to 'D', because a manifest typed by
 * hand should not be refused over the shift key; the pre-0.7.17 legacy letters
 * (0.7.9P, 0.7.9N) are still refused, because nothing may publish them.
 */
function snap_version_parts(string $version): ?array
{
    $version = trim($version);
    // THE BUILD LETTER IS PART OF THE FORMAT. Every core release is
    // 0.7.1007D -- D for dev -- and the first version of this gate refused it
    // outright as "not three numbers". Muse flagged it as cosmetic; it is not.
    // The PM asked for this gate to cover core as well as skins, so a gate
    // that refuses the core's own format would have refused every core release
    // the moment it was wired in.
    // ONLY 'D'. Any letter would also accept the pre-0.7.17 legacy scheme
    // (0.7.9P, 0.7.9N), which is not a format anything may publish today --
    // my own test caught that the moment the letter was allowed at all.
    if (preg_match('/^(\d+)\.(\d+)\.(\d+)([Dd])?$/', $version, $m) !== 1) {
        return null;
    }
    return [(int)$m[1], (int)$m[2], (int)$m[3], strtoupper($m[4] ?? '')];
}

/**
 * Why a skin candidate is not the published skin's NEXT version, or ''.
 *
 * SS-1819. The web Skin Packager refused only a version that was not newer, so
 * on 5 December it published NEW HORIZON 1.3.48 over a registry holding
 * 1.3.46, and 1.3.47 was never published. A published skin moves one step at
 * a time, as snap_version_step_problem() below already says for the CLI.
 *
 * NARROWER THAN snap_version_step_problem() ON PURPOSE. That rule also refuses
 * anything at 1.0 or above (the series gate, which the web packager now runs
 * separately before this one -- 1033D, PM room 15233; it said 0.8 until
 * then). This rule stays out of the series question, so this checks only
 * the step: with the SAME epoch and the SAME major.minor as the published
 * entry, the patch must be exactly one more and the build letter unchanged. A
 * change of epoch or series is a re-baseline; the epoch comparison already
 * decides whether it is newer, and this rule leaves it alone.
 *
 * Nothing published yet means any version is a valid first.
 */
function snap_skin_publish_step_problem(array $candidate, ?array $published): string
{
    if ($published === null || trim((string)($published['version'] ?? '')) === '') {
        return '';
    }
    $next = snap_version_parts((string)($candidate['version'] ?? ''));
    $last = snap_version_parts((string)$published['version']);
    if ($next === null || $last === null) {
        return '';                       // not this rule's to judge; the other checks run
    }
    if ((int)($candidate['version_epoch'] ?? 0) !== (int)($published['version_epoch'] ?? 0)
        || $next[0] !== $last[0] || $next[1] !== $last[1]) {
        return '';                       // a re-baseline: the epoch comparison decides it
    }
    if ($next[2] === $last[2] + 1 && $next[3] === $last[3]) {
        return '';
    }
    $expected = $last[0] . '.' . $last[1] . '.' . ($last[2] + 1) . $last[3];
    return 'version ' . trim((string)$candidate['version']) . ' is not the next version after the published '
        . trim((string)$published['version']) . '. A skin is published one step at a time, so the next is '
        . $expected . '. Package that version first, from the commit of the release that carries it.';
}

/**
 * The next number within a skin track. The first dev build uses the current
 * stable publication or current manifest as its starting point.
 */
function snap_skin_next_track_version(string $previous, string $track): ?string
{
    $parts = snap_version_parts($previous);
    if ($parts === null || !in_array($track, ['stable', 'dev'], true)) {
        return null;
    }
    [$major, $minor, $patch] = $parts;
    return $major . '.' . $minor . '.' . ($patch + 1) . ($track === 'dev' ? 'D' : '');
}

/** Beta phone skins maintained automatically on the stable track. */
function snap_skin_is_automatic_phone(string $slug): bool
{
    return in_array($slug, ['photogram', 'telegram'], true);
}

/** Publication rules for the selected feed, independent of the other feed. */
function snap_skin_track_publish_problem(array $candidate, string $track, string $slug = ''): string
{
    $version = (string)($candidate['version'] ?? '');
    $series = snap_version_series_problem($version);
    if ($series !== '') {
        return $series;
    }
    if ($track === 'stable') {
        if (snap_version_build_letter($version) !== '') {
            return 'The stable feed requires a version without D.';
        }
        // The CMS maintains these phone skins directly. They stay out of the gallery.
        $status = $candidate['status'] ?? 'stable';
        $phone_beta = $status === 'beta' && snap_skin_is_automatic_phone($slug);
        if ($status !== 'stable' && !$phone_beta) {
            return 'Only skins marked stable can be published on the stable feed.';
        }
        return '';
    }
    if ($track === 'dev') {
        return str_ends_with($version, 'D') ? '' : 'The dev feed requires a version ending in D.';
    }
    return 'Choose the stable or dev skin feed.';
}

/** The build letter of a version ('D' for a dev release), or '' if it has none. */
function snap_version_build_letter(string $version): string
{
    $parts = snap_version_parts($version);
    return $parts === null ? '' : (string)($parts[3] ?? '');
}

/**
 * Why this version may not be published, or '' if it may.
 *
 * The message says WHY and names Sean as the only person who changes the
 * series, because the next agent to hit this will be tempted to edit the gate
 * rather than the version.
 */
function snap_version_series_problem(string $version): string
{
    $parts = snap_version_parts($version);
    if ($parts === null) {
        return "version '" . trim($version) . "' is not three numbers like 0.7.31, "
            . 'optionally with a D for a dev build like 0.7.1007D. Status words such as beta '
            . 'or stable are labels, never version numbers, and the pre-0.7.17 letter scheme '
            . '(0.7.9P) is not publishable.';
    }
    [$major, $minor] = $parts;
    // UNDER 0.8, not "exactly 0.7". My first version of this gate demanded
    // 0.7 and my own test caught the contradiction: Sean's mapping says the
    // skins already below 0.8 KEEP THEIR NUMBERS and names them -- TILEZ,
    // GLIDE, SCROLL, ONYX, TELEGRAM "and the rest" -- so TILEZ 0.2.79 and
    // TELEGRAM 0.1.11 are correct as they stand. Demanding 0.7 would have
    // forced a re-baseline he explicitly said not to do. The invariant is his
    // one condition: everything stays under 1.0, and nothing at 0.8 or above.
    // UNDER 1.0 since 2026-12-08 (see the header): Sean's 1 Dec rubric scores
    // skins up to 0.9, and only 1.0 is held back until SNAPSMACK leaves alpha.
    if ($major !== 0) {
        return "version '" . trim($version) . "' is at 1.0 or above. SNAPSMACK is in alpha: "
            . 'nothing is published at 1.0 or higher, and "stable" and "beta" are status '
            . 'labels rather than version numbers. The minor is the maturity score Sean gave '
            . 'the skin (0.1-0.9); Sean is the only person who changes the series. Re-baseline '
            . "to the scored minor with version_epoch " . SNAP_VERSION_EPOCH
            . " instead of publishing '" . trim($version) . "'.";
    }
    return '';
}

/**
 * Why this version is not the next one after the last published, or ''.
 *
 * $last_published is what the REGISTRY says, not what a manifest says: a
 * manifest is a local edit and the registry is the shipped truth. An empty
 * $last_published means nothing has been published yet, so any in-series
 * version is accepted as the first.
 */
function snap_version_step_problem(string $version, string $last_published): string
{
    $series = snap_version_series_problem($version);
    if ($series !== '') {
        return $series;
    }
    $last_published = trim($last_published);
    if ($last_published === '') {
        return '';
    }
    $next = snap_version_parts($version);
    $last = snap_version_parts($last_published);
    // THE RE-BASELINE CASE is decided by the SERIES of the last published
    // version, not by whether it parses. 2.1.30 parses perfectly well, which
    // is exactly why the first version of this check never reached this branch
    // -- found by its own test rather than by reading it.
    if ($last === null || snap_version_series_problem($last_published) !== '') {
        $expected = snap_version_rebaseline($last_published);
        if ($expected === null) {
            // Nothing can be derived from a version this gate cannot read, so
            // it says so rather than naming an empty version -- Muse's note on
            // 8faa5eab. Fail closed, and legibly.
            return "the last published version '{$last_published}' cannot be read as a version, so "
                . 'the next one cannot be derived. State the last published version as three '
                . 'numbers, optionally with a build letter, such as 0.7.1007D.';
        }
        if ($version !== $expected) {
            return "the last published version was '{$last_published}', which is at 1.0 or above, "
                . "so the only version that may follow it is '" . (string)$expected . "' "
                . '(its patch plus one, on ' . SNAP_VERSION_SERIES . '), and that release carries '
                . 'version_epoch ' . SNAP_VERSION_EPOCH . ' so sites holding the old number '
                . 'see it as newer.';
        }
        return '';
    }
    // In series: the same major.minor, one more on the patch. TILEZ 0.2.79
    // publishes 0.2.80, not 0.7.80 -- its number is already correct.
    // The expected next number keeps the build letter: after 0.7.1007D comes
    // 0.7.1008D, not 0.7.1008.
    $expected_next = $last[0] . '.' . $last[1] . '.' . ($last[2] + 1) . (string)($last[3] ?? '');
    if ($next[0] !== $last[0] || $next[1] !== $last[1]) {
        return "version '{$version}' changes the series from '{$last_published}'. A publish moves "
            . "the patch only, so the next is {$expected_next}.";
    }
    if ($next[2] !== $last[2] + 1) {
        return "version '{$version}' does not follow '{$last_published}': a published version is "
            . "exactly the last published one plus one on the patch, so the next is {$expected_next}.";
    }
    if ((string)($next[3] ?? '') !== (string)($last[3] ?? '')) {
        return "version '{$version}' changes the build letter from '{$last_published}'. A dev "
            . "release follows a dev release, so the next is {$expected_next}.";
    }
    return '';
}

/**
 * The re-baselined version for an off-series one, or null if it is already in
 * series (nothing to do) or unparseable.
 *
 * 2.1.30 -> 0.7.31. The patch carries over and gains one, so the number still
 * moves forward for anyone reading a changelog, and the epoch makes it newer
 * for every site holding the old one.
 */
function snap_version_rebaseline(string $version): ?string
{
    $parts = snap_version_parts($version);
    if ($parts === null) {
        return null;
    }
    [$major, $minor, $patch] = $parts;
    if ($major === 0) {
        return null;   // already under 1.0: in series, it keeps its number
    }
    // The build letter survives the move: 1.2.3D re-baselines to 0.7.4D.
    return SNAP_VERSION_SERIES . '.' . ($patch + 1) . (string)($parts[3] ?? '');
}

/** Does this version need re-baselining at all? */
function snap_version_needs_rebaseline(string $version): bool
{
    return snap_version_rebaseline($version) !== null;
}

/**
 * The whole mapping, for a list of ['name' => currentVersion].
 *
 * Returns one row per package: name, from, to, epoch and why. Rows that need
 * no change say so rather than being dropped, because a table that silently
 * omits the unchanged ones cannot be checked against the fleet.
 *
 * @param array<string,string> $current
 * @return list<array<string,string|int|bool>>
 */
function snap_version_mapping(array $current): array
{
    $rows = [];
    foreach ($current as $name => $version) {
        $to = snap_version_rebaseline((string)$version);
        $rows[] = [
            'name' => (string)$name,
            'from' => (string)$version,
            'to' => $to ?? (string)$version,
            'changed' => $to !== null,
            'epoch' => $to !== null ? SNAP_VERSION_EPOCH : 0,
            'why' => $to !== null
                ? 'off the ' . SNAP_VERSION_SERIES . ' series; patch carried over plus one'
                : 'already in series; next publish is just plus one',
        ];
    }
    return $rows;
}

// ===== SNAPSMACK EOF =====
