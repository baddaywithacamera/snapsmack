<?php
declare(strict_types=1);

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

/**
 * THE ARCHIVE'S OWN CONTROLS, resolved once for both render paths.
 *
 * Sean, 28 October 2026: "Where are my thumbs, masonry, and calendar controls
 * i had?" and then "have thumbs, masonry, and calendar been removed from other
 * skins?" Measured across the thirty skins the same night: the whole control
 * row existed in exactly one place -- the 'archive-filters' component -- and
 * the T/M toggle inside it had never rendered on any skin at all, because the
 * component reads response.archive_layouts and NOTHING ASSIGNED IT. The
 * calendar reached the strict path in no form whatever.
 *
 * WHY IT WENT. All of this resolution lived inside archive.php, between its
 * redirects and its thumbnail arithmetic -- settings, skin locks, the ?layout=
 * override, the cookie, the legacy value tolerance, the two calendar flags.
 * A strict skin never runs archive.php: index.php dispatches it to
 * snapsmack_public_runtime() hundreds of lines earlier and exits. Twenty-eight
 * of the thirty skins are strict.
 *
 * So this is not new behaviour. It is archive.php's resolution lifted out
 * whole, so that there is ONE answer to "which layout is showing and what may
 * the visitor switch to" and both paths read it. Two implementations is how
 * the paths came to disagree in the first place; the regression asserts that
 * this one and archive.php's still agree, input for input.
 *
 * It returns DATA ONLY -- modes, labels, flags. No URLs: the archive's real
 * address differs per site and per route alias, and the caller that knows it
 * builds the links. No markup: that is the component's job.
 */
/**
 * SS-1911, SS-2141. True once this request has resolved an archive choice a
 * visitor's cookie can change -- an enabled calendar (smack_archive_calendar)
 * or a choice of T and M (smack_archive_layout) -- that is, the page being
 * drawn prints a per-visitor state. core/page-cache.php asks this, so only
 * such pages are kept out of the shared cache for a visitor who carries one
 * of those cookies; every other page caches as before. The one side effect of
 * the resolver below, and it records nothing but this request's yes/no.
 */
function snapsmack_archive_visitor_choice_printed(bool $mark = false): bool
{
    static $printed = false;
    if ($mark) $printed = true;
    return $printed;
}

function snapsmack_archive_controls(array $settings, array $manifest, array $query = [], array $cookies = []): array
{
    $features = is_array($manifest['features'] ?? null) ? $manifest['features'] : [];
    $requires = is_array($manifest['require_scripts'] ?? null) ? $manifest['require_scripts'] : [];

    // --- WHAT THE SKIN ALLOWS -------------------------------------------
    // A skin may lock itself to one grid: masonry_supported=>false is
    // thumbs-only, thumbs_supported=>false is masonry-only (GALLERIA). A
    // single-mode skin then offers no toggle, because there is nothing to
    // toggle to.
    $modes = [];
    if (($features['thumbs_supported'] ?? true) !== false)  $modes[] = 'thumbs';
    if (($features['masonry_supported'] ?? true) !== false) $modes[] = 'masonry';
    if (!$modes) $modes = ['thumbs']; // never zero

    // --- WHAT THE OWNER ALLOWS (SS-1290, PM 13382) ----------------------
    // Sean: "they should both have Thumbs, Masonry, and Calendar. They can
    // all be turned on or off." Two per-site switches on Archive Appearance,
    // both ON unless the owner stored '0', so no existing site changes. A view
    // the owner switched off is removed HERE, before the default, the ?layout=
    // link and the cookie are resolved, so none of them can reach it. If both
    // are off, something must still draw: Thumbs where the skin offers it,
    // otherwise the skin's own only view. The toggle below already hides
    // itself when one view is left. (Calendar has its own existing switch.)
    $ownerOff = [];
    if ((string)($settings['archive_view_thumbs_enabled'] ?? '1') === '0')  $ownerOff[] = 'thumbs';
    if ((string)($settings['archive_view_masonry_enabled'] ?? '1') === '0') $ownerOff[] = 'masonry';
    if ($ownerOff) {
        $kept = array_values(array_diff($modes, $ownerOff));
        $modes = $kept ?: (in_array('thumbs', $modes, true) ? ['thumbs'] : [$modes[0]]);
    }

    // --- THE OWNER'S DEFAULT --------------------------------------------
    // The manifest's preferred default applies only when the site has NO
    // stored setting, which is archive.php's own `?? $skin_layout_fallback`.
    // Reading it when the setting is merely empty would hand a two-grid skin
    // a different default on one path than on the other, which is the exact
    // class of divergence this file exists to end.
    $default = $settings['archive_layout'] ?? null;
    if ($default === null) {
        $default = !empty($features['archive_layout_default'])
            ? (string)$features['archive_layout_default']
            : 'square';
    }
    $default = (string)$default;
    // Pre-0.7.79 four-way values. square, cropped and croppedwithcalendar were
    // all thumbnail grids; only masonry is the wall.
    if (in_array($default, ['square', 'cropped', 'croppedwithcalendar'], true)) $default = 'thumbs';
    if (!in_array($default, ['thumbs', 'masonry'], true)) $default = 'thumbs';
    // Snap it into what this skin actually offers, so a masonry-only skin
    // defaults to masonry rather than to an unavailable 'thumbs'.
    if (!in_array($default, $modes, true)) $default = $modes[0];

    // --- THE VISITOR'S CHOICE: url, then cookie, then the default -------
    $override = (string)($query['layout'] ?? '');
    $forceCalendarOpen = false;
    if ($override === 'croppedwithcalendar') { $override = 'thumbs'; $forceCalendarOpen = true; }
    elseif (in_array($override, ['square', 'cropped'], true)) $override = 'thumbs';
    if ($override === '' && isset($cookies['smack_archive_layout'])) {
        $stored = (string)$cookies['smack_archive_layout'];
        if (in_array($stored, ['square', 'cropped', 'croppedwithcalendar'], true)) $stored = 'thumbs';
        if (in_array($stored, ['thumbs', 'masonry'], true)) $override = $stored;
    }
    $active = in_array($override, $modes, true) ? $override : $default;
    // SS-2141: with two grids on offer, the cookie can change which one this
    // page is drawn in, and the page prints it.
    if (count($modes) > 1) snapsmack_archive_visitor_choice_printed(true);

    // --- THUMB STYLE ----------------------------------------------------
    // Independent of layout: it is the shape of a tile when the layout is
    // thumbs. A skin may force it (HIP TO BE SQUARE) and that wins over the
    // per-site setting, so a square-identity skin never drifts to cropped.
    $thumbStyle = (string)($settings['archive_thumb_style'] ?? 'cropped');
    if (!in_array($thumbStyle, ['square', 'cropped'], true)) $thumbStyle = 'cropped';
    if (in_array(($features['archive_thumb_style'] ?? ''), ['square', 'cropped'], true)) {
        $thumbStyle = (string)$features['archive_thumb_style'];
    }

    // --- THE CALENDAR ---------------------------------------------------
    // Two owner switches, plus the visitor's last state. The button is inert
    // without its engine, so whether the skin carries it travels with the
    // flags rather than being guessed at by the component.
    // A skin with one authored archive composition may decline the shared
    // calendar control even when an old site setting still has it enabled.
    // The owner setting remains untouched; the skin declaration only says
    // that this presentation has no place for the control or panel.
    $calendarSupported = ($features['archive_calendar_supported'] ?? true) !== false;
    $calendarEnabled = $calendarSupported && !empty($settings['archive_calendar_enabled']);
    $calendarOpen = false;
    if ($calendarEnabled) {
        snapsmack_archive_visitor_choice_printed(true);
        if ($forceCalendarOpen) $calendarOpen = true;
        // Only "open" or "closed" is a visitor's choice -- the only values
        // the calendar ever writes. An absent cookie reaches here as '' from
        // index.php, and isset('') is true, so every first-time visitor was
        // treated as having closed it and the owner's STARTS OPEN never
        // applied (Codex 16720, PM 16721).
        elseif (in_array($cookies['smack_archive_calendar'] ?? null, ['open', 'closed'], true)) $calendarOpen = ($cookies['smack_archive_calendar'] === 'open');
        else $calendarOpen = !empty($settings['archive_calendar_default_open']);
    }
    $calendarEngine = in_array('smack-calendar', $requires, true)
                   || in_array('croppedwithcalendar', (array)($features['archive_layouts'] ?? []), true);

    // --- THE TOGGLE -----------------------------------------------------
    $offerToggle = (isset($settings['archive_show_layout_toggle'])
                    ? !empty($settings['archive_show_layout_toggle'])
                    : true)
                 && count($modes) > 1;

    $labels = ['thumbs' => 'T', 'masonry' => 'M'];
    $titles = ['thumbs' => 'Thumbs Layout', 'masonry' => 'Masonry / Justified Layout'];
    $layouts = [];
    if ($offerToggle) {
        foreach ($modes as $mode) {
            $layouts[] = [
                'mode'   => $mode,
                'label'  => $labels[$mode],
                'title'  => $titles[$mode],
                'active' => $mode === $active,
            ];
        }
    }

    return [
        'layouts'      => $layouts,
        'modes'        => $modes,
        'active'       => $active,
        'default'      => $default,
        'offer_toggle' => $offerToggle,
        'thumb_style'  => $thumbStyle,
        'calendar'     => [
            'enabled' => $calendarEnabled,
            'open'    => $calendarOpen,
            'engine'  => $calendarEngine,
        ],
    ];
}

/**
 * The query keys a layout link must DROP.
 *
 * Switching from thumbs to masonry keeps you on the archive; it must not keep
 * you inside a search, a filter or a date range, because those narrow the set
 * and the visitor clicked a layout, not a filter. archive.php has always
 * stripped exactly these six; the strict path stripped none, so the engine's
 * pushState and the server's own link disagreed about where the toggle goes.
 */
function snapsmack_archive_layout_link_drops(): array
{
    return ['q', 'cat', 'album', 'date', 'from', 'to'];
}

/**
 * Give each resolved layout the address it switches to.
 *
 * Done here, once, rather than in each component that draws the row: the
 * archive's real address is the site's own route alias, and the component that
 * drew its own link got the literal /archive -- the unregistered path that
 * sent six sites into a redirect loop. Each link is the bare archive plus
 * ?layout=, which arrives there with none of the keys above still attached.
 */
function snapsmack_archive_layout_links(array $layouts, string $base, array $aliases, string $siteMode = ''): array
{
    require_once __DIR__ . '/public-route-aliases.php';
    $linked = [];
    foreach ($layouts as $layout) {
        if (!is_array($layout) || ($layout['mode'] ?? '') === '') continue;
        $layout['url'] = snapsmack_legacy_archive_target(
            $base, $aliases, $siteMode,
            'layout=' . rawurlencode((string)$layout['mode'])
        );
        $linked[] = $layout;
    }
    return $linked;
}

// ===== SNAPSMACK EOF =====
