<?php
/**
 * SNAPSMACK - THE LIGHTBOX IS NEVER LEFT OUT OF A SKIN PACKAGE.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 *
 * SEAN, 4 Dec 2026, 23:44: "a lightbox is critical functionality that cannot
 * ever be left out." ALFRED 0.7.37 shipped without the smack-alfred-archive
 * engine its earlier package declared, so clicking an archive photograph opened
 * nothing (SS-1166, Codex 12968). Nothing refused it, because no check knew
 * which engines ARE the lightbox.
 *
 * This file is that knowledge, once, and the rule built on it: a new package
 * may not declare FEWER lightbox engines than the version it replaces. Adding
 * one is always allowed. The PUBLISHED package is the reference, not git
 * history: ALFRED's last good declaration lives on a branch dev never merged.
 *
 * Pure functions, no I/O: the packager (smack-central/sc-skins.php) reads the
 * published zip and hands the manifests in; the repo test hands in the
 * recorded baseline. Both ask the same question here.
 */

/**
 * The require_scripts handles that open photographs (or, for the grid family,
 * avatars) in a viewer. Each is a registered public engine in
 * core/manifest-inventory.php; the label beside it is that entry's own.
 */
function snapsmack_skin_lightbox_handles(): array
{
    return [
        'smack-lightbox',        // Core Lightbox Engine
        'smack-grid-modal',      // The Grid post modal overlay (IG-style popover)
        'smack-grid-lightbox',   // Grid-family avatar lightbox (shared)
        'smack-alfred-archive',  // Alfred-family archive viewer
        'smack-glide',           // GLIDE flowing photo wall (its wall viewer)
        'smack-photogram',       // Photogram Engine (bottom sheet viewer)
    ];
}

/** The lightbox handles a manifest declares, sorted, nothing else. */
function snapsmack_skin_declared_lightbox_handles(?array $manifest): array
{
    if (!is_array($manifest)) return [];
    $declared = is_array($manifest['require_scripts'] ?? null) ? $manifest['require_scripts'] : [];
    $found = array_values(array_intersect(snapsmack_skin_lightbox_handles(),
        array_filter($declared, 'is_string')));
    sort($found, SORT_STRING);
    return $found;
}

/**
 * Why this candidate must not be packaged, or '' when it may.
 *
 * $publishedManifest is the manifest of the version currently published for
 * this skin, or null when the skin has never been published (a first package
 * has nothing to lose). Refuses, naming each engine, when the candidate drops
 * a lightbox engine the published version declared.
 */
function snapsmack_skin_lightbox_problem(array $candidateManifest, ?array $publishedManifest): string
{
    if ($publishedManifest === null) return '';
    $dropped = array_values(array_diff(
        snapsmack_skin_declared_lightbox_handles($publishedManifest),
        snapsmack_skin_declared_lightbox_handles($candidateManifest)
    ));
    if ($dropped === []) return '';
    $published = (string)($publishedManifest['version'] ?? 'the published version');
    return 'This version leaves out the lightbox that ' . $published . ' has ('
        . implode(', ', $dropped) . '). A lightbox can never be left out: put '
        . (count($dropped) === 1 ? 'it' : 'them') . ' back in manifest.json require_scripts.';
}

/**
 * The refusal for a published package the packager cannot read. Fail closed
 * (PM 12983): without the published manifest the gate cannot tell whether a
 * lightbox was dropped, so it does not guess.
 */
function snapsmack_skin_lightbox_unreadable_problem(string $slug, string $version, string $zipPath): string
{
    return 'Cannot check the lightbox: the published ' . $slug . ' ' . $version
        . ' package was not found or could not be read at ' . $zipPath
        . '. Packaging is refused until that file is back.';
}

// ===== SNAPSMACK EOF =====
