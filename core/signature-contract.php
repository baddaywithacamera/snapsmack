<?php
declare(strict_types=1);

/**
 * SNAPSMACK - the two-variant signature contract, in one place.
 *
 * WHY THIS FILE EXISTS. The contract lived inside core/smackpress-api.php,
 * which reads a route and authenticates at the top level, so a test cannot
 * require it: including the file runs the API. Every rule below was therefore
 * unexecutable by the suite, which is how the old reader kept a bug nobody
 * tripped over. Same correction as core/duplicate-detection.php.
 *
 * THE CONTRACT. Three fields travel with a longform post:
 *
 *   signature_image_id         legacy, back-compat, follows the LIGHT surface
 *   signature_light_image_id   the light surface
 *   signature_dark_image_id    the dark surface
 *
 * Each has FOUR states and they are not interchangeable:
 *
 *   omitted   preserve whatever is stored. A client re-pulling a post to fix
 *             its text must not clear a signature somebody chose.
 *   null      inherit the blog default.
 *   0         explicit opt-out. This post carries no signature.
 *   an id     that image.
 *
 * THE BUG THIS REPLACES. The old reader was
 *
 *     !empty($body['signature_image_id']) ? (int)$body[...] : null
 *
 * so a client sending 0 got null. While null meant "no signature" that was
 * harmless. The moment null means "inherit" it is the OPPOSITE of what the
 * author asked for: declining a signature would have produced the blog's.
 * Two of the four states were collapsed into one and nothing could see it.
 *
 * WHAT IS DELIBERATELY NOT HERE. Resolving "inherit" to an actual image. There
 * is no per-blog signature anywhere in the product -- no setting, no column --
 * so inherit currently resolves to nothing. Writing a resolver against a
 * default that does not exist would be a control that does nothing, which is
 * the fault class this whole contract came out of. snap_signature_inherit_is_
 * resolvable() says so out loud instead, so a caller can tell a client the
 * truth rather than silently returning no signature.
 *
 * ALSO NOT HERE. The legacy column keeps TODAY's meaning: NULL in
 * signature_image_id is "no signature on this post", which is what every post
 * on every live site currently holds. If NULL there started meaning "inherit",
 * every post ever written would gain a signature the moment an owner set a
 * default. Only the two NEW columns carry the new meaning, so nothing already
 * published moves and no data has to be rewritten.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

/** The legacy field, which follows the light surface. */
const SNAP_SIGNATURE_LEGACY_FIELD = 'signature_image_id';

/** The two variant columns, in the order they are written. */
const SNAP_SIGNATURE_VARIANT_FIELDS = [
    'signature_light_image_id',
    'signature_dark_image_id',
];

/** The blog-level default for each surface, as settings keys. */
const SNAP_SIGNATURE_DEFAULT_KEYS = [
    'light' => 'signature_default_light_image_id',
    'dark'  => 'signature_default_dark_image_id',
];

/** The per-user default for each surface, as snap_users column names. */
const SNAP_USER_SIGNATURE_DEFAULT_COLUMNS = [
    'light' => 'default_signature_light_image_id',
    'dark'  => 'default_signature_dark_image_id',
];

/**
 * Defensive ALTER for snap_users per-user default signature columns.
 * Idempotent: swallows MySQL errno 1060 (duplicate column) / 1091 and
 * SQLite "duplicate column name" errors.
 */
function snap_user_signature_ensure_columns(PDO $pdo): void {
    $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $defs = [
        'default_signature_light_image_id' => $driver === 'sqlite'
            ? 'TEXT DEFAULT NULL'
            : 'VARCHAR(32) DEFAULT NULL AFTER `ui_mode`',
        'default_signature_dark_image_id' => $driver === 'sqlite'
            ? 'TEXT DEFAULT NULL'
            : 'VARCHAR(32) DEFAULT NULL AFTER `default_signature_light_image_id`',
    ];
    foreach ($defs as $col => $def) {
        try {
            $stmt = $pdo->query("ALTER TABLE `snap_users` ADD COLUMN `{$col}` {$def}");
            if ($stmt !== false) { $stmt->closeCursor(); }
        } catch (PDOException $e) {
            $errno = (int)($e->errorInfo[1] ?? 0);
            $msg   = $e->getMessage();
            if ($errno === 1054 && str_contains($def, ' AFTER ')) {
                // Pre-0.7.148 snap_users without ui_mode: retry without AFTER.
                $fallbackDef = preg_replace('/\s+AFTER\s+`[^`]+`$/', '', $def);
                try {
                    $stmt2 = $pdo->query("ALTER TABLE `snap_users` ADD COLUMN `{$col}` {$fallbackDef}");
                    if ($stmt2 !== false) { $stmt2->closeCursor(); }
                    continue;
                } catch (PDOException $e2) {
                    $errno = (int)($e2->errorInfo[1] ?? 0);
                    $msg   = $e2->getMessage();
                }
            }
            if (!in_array($errno, [1060, 1091], true) && stripos($msg, 'duplicate column') === false) {
                throw $e;
            }
            // Existing MySQL INT columns must be widened to VARCHAR(32) so "asset:N" fits.
            if ($driver !== 'sqlite') {
                try {
                    $colStmt = $pdo->prepare("SHOW COLUMNS FROM `snap_users` LIKE ?");
                    $colStmt->execute([$col]);
                    $colRow = $colStmt->fetch(PDO::FETCH_ASSOC);
                    if (is_array($colRow) && stripos((string)($colRow['Type'] ?? ''), 'int') !== false) {
                        $pdo->query("ALTER TABLE `snap_users` MODIFY COLUMN `{$col}` VARCHAR(32) DEFAULT NULL");
                    }
                } catch (Throwable $e3) {
                    // Degrade gracefully if this DB user cannot alter columns.
                }
            }
        }
    }
}

/**
 * A user's default signature for one surface as a reference (see ref_parse).
 *
 * @return array{kind: string, id: int}
 */
function snap_user_signature_default_ref_for(array $user_row, string $surface): array {
    $col = SNAP_USER_SIGNATURE_DEFAULT_COLUMNS[$surface] ?? '';
    if ($col === '') { return ['kind' => 'none', 'id' => 0]; }
    return snap_signature_ref_parse($user_row[$col] ?? '');
}

/**
 * A user's default signature for one surface, or 0 when unset.
 */
function snap_user_signature_default_for(array $user_row, string $surface): int {
    $col = SNAP_USER_SIGNATURE_DEFAULT_COLUMNS[$surface] ?? '';
    if ($col === '') { return 0; }
    $raw = $user_row[$col] ?? '';
    if (!is_int($raw) && !(is_string($raw) && ctype_digit(trim($raw)))) { return 0; }
    $id = (int)$raw;
    return $id > 0 ? $id : 0;
}

/**
 * The blog's default signature for one surface, or 0 when the owner has not
 * chosen one.
 *
 * A BLANK DEFAULT STAYS BLANK. Every site starts with both pickers empty, so
 * inherit resolves to no signature exactly as it did before this existed and
 * nothing already published changes. The vendor does not seed this on anybody's
 * site: a signature is the author's own mark, and one chosen for them would
 * arrive on sites that never asked for it.
 */
function snap_signature_default_for(array $settings, string $surface): int {
    $key = SNAP_SIGNATURE_DEFAULT_KEYS[$surface] ?? '';
    if ($key === '') { return 0; }
    $raw = $settings[$key] ?? '';
    if (!is_int($raw) && !(is_string($raw) && ctype_digit(trim($raw)))) { return 0; }
    $id = (int)$raw;
    return $id > 0 ? $id : 0;
}

/**
 * Can "inherit" resolve to anything?
 *
 * Only once the owner has set at least one default. Before that an author
 * choosing "use this blog's signature" would get nothing and no explanation,
 * which is the dead-control fault, so callers can say so instead.
 *
 * The settings array is required rather than optional on purpose: a default
 * argument here would let a caller that has not loaded the settings report
 * "not resolvable" on a site where it is, and be wrong in the quiet direction.
 */
function snap_signature_inherit_is_resolvable(array $settings): bool {
    // SS-1778: a site-graphics default ("asset:N") resolves too.
    foreach (array_keys(SNAP_SIGNATURE_DEFAULT_KEYS) as $surface) {
        if (snap_signature_default_ref_for($settings, $surface)['kind'] !== 'none') { return true; }
    }
    return false;
}

/** The surface a skin gets when it declares nothing. */
const SNAP_SIGNATURE_SURFACE_DEFAULT = 'light';

/**
 * Which surface this skin renders its signature on.
 *
 * Read from the skin manifest's declared "signature_surface", per Gemini's v2
 * contract and the PM's ruling of 2026-11-27, with light as the default.
 *
 * WHY THE SKIN DECIDES AND NOT THE READER'S BROWSER. A signature is ink on a
 * page: which of the two it needs depends on what the page is made of, and the
 * skin is the only thing that knows that. A prefers-color-scheme switch would
 * also mean the server could not know which image it had sent, so the stored
 * page and the rendered page would stop agreeing.
 *
 * ANYTHING THAT IS NOT light OR dark IS light. A manifest is hand-edited JSON:
 * a misspelt value, a nested array or a boolean must not reach the resolver as
 * a surface name, and must not produce an error on a reader's page either. The
 * default is the quiet, correct answer -- which is exactly why the two valid
 * values are listed here rather than inferred from whatever was typed.
 */
function snap_signature_surface(array $manifest): string {
    $declared = $manifest['signature_surface'] ?? null;
    if (!is_string($declared)) { return SNAP_SIGNATURE_SURFACE_DEFAULT; }
    $declared = strtolower(trim($declared));
    return in_array($declared, array_keys(SNAP_SIGNATURE_DEFAULT_KEYS), true)
        ? $declared
        : SNAP_SIGNATURE_SURFACE_DEFAULT;
}

/**
 * Clamp a posted blog-default value. Blank is a real choice -- it means the
 * owner wants no blog signature -- so it is stored as '' rather than refused,
 * and anything that is not a positive integer becomes blank rather than a
 * number this code invented.
 */
function snap_signature_default_sanitise($posted): string {
    if (is_int($posted)) { return $posted > 0 ? (string)$posted : ''; }
    $raw = trim((string)$posted);
    if ($raw === '' || !ctype_digit($raw) || (int)$raw <= 0) { return ''; }
    return (string)(int)$raw;
}

/*
 * SS-1778 — A SIGNATURE FROM THE SITE GRAPHICS LIBRARY.
 *
 * The blog default used to be chosen from a dropdown of up to 500 unattached
 * gallery images (snap_images). On a migrated site that is hundreds of
 * photographs, and a choice older than the 500 newest was reported as
 * "IMAGE NOT FOUND" even though it was there. A signature is a site graphic,
 * not a photograph, so the owner now picks it from snap_assets (the MEDIA
 * library), with thumbnails.
 *
 * THE REFERENCE MUST SAY WHICH TABLE. snap_images and snap_assets both number
 * from 1, so a bare "12" cannot mean both. A site-graphics pick is stored as
 * "asset:12". A bare number keeps its old meaning, a snap_images id, so every
 * saved choice on every site reads exactly as before and nothing is rewritten.
 * Same collision the parser solves with [img:gID] (core/parser.php).
 *
 * WHERE IT APPLIES. Only the BLOG default (snap_settings, a text value). The
 * per-post fields and the per-user default are INT columns that hold
 * snap_images ids and cannot carry "asset:", so they keep their meaning
 * unchanged; snap_signature_resolve() still returns a snap_images id or 0.
 */

/** Marks a site-graphics (snap_assets) signature reference. */
const SNAP_SIGNATURE_ASSET_PREFIX = 'asset:';

/**
 * Read a stored signature reference.
 *
 * @return array{kind: string, id: int} kind is 'image' (snap_images),
 *         'asset' (snap_assets) or 'none' (id 0).
 */
function snap_signature_ref_parse($raw): array {
    if (is_int($raw)) {
        return $raw > 0 ? ['kind' => 'image', 'id' => $raw] : ['kind' => 'none', 'id' => 0];
    }
    if (!is_string($raw)) { return ['kind' => 'none', 'id' => 0]; }
    $raw = trim($raw);
    if ($raw !== '' && ctype_digit($raw) && (int)$raw > 0) {
        return ['kind' => 'image', 'id' => (int)$raw];
    }
    $plen = strlen(SNAP_SIGNATURE_ASSET_PREFIX);
    if (strncmp($raw, SNAP_SIGNATURE_ASSET_PREFIX, $plen) === 0) {
        $num = substr($raw, $plen);
        if ($num !== '' && ctype_digit($num) && (int)$num > 0) {
            return ['kind' => 'asset', 'id' => (int)$num];
        }
    }
    return ['kind' => 'none', 'id' => 0];
}

/** The stored form of a reference: '' for none, '12' for an image, 'asset:12'. */
function snap_signature_ref_string(array $ref): string {
    $id = (int)($ref['id'] ?? 0);
    if ($id <= 0) { return ''; }
    if (($ref['kind'] ?? '') === 'asset') { return SNAP_SIGNATURE_ASSET_PREFIX . $id; }
    return ($ref['kind'] ?? '') === 'image' ? (string)$id : '';
}

/**
 * Clamp a posted BLOG default. Like snap_signature_default_sanitise(), but
 * also keeps a site-graphics reference. Blank stays blank; anything else that
 * is neither form becomes blank rather than something this code invented.
 */
function snap_signature_default_ref_sanitise($posted): string {
    return snap_signature_ref_string(snap_signature_ref_parse(is_int($posted) ? $posted : (string)$posted));
}

/** The blog's default for one surface, as a reference (see ref_parse). */
function snap_signature_default_ref_for(array $settings, string $surface): array {
    $key = SNAP_SIGNATURE_DEFAULT_KEYS[$surface] ?? '';
    if ($key === '') { return ['kind' => 'none', 'id' => 0]; }
    return snap_signature_ref_parse($settings[$key] ?? '');
}

/**
 * The picture behind a reference, ready to print, or null when there is none
 * or the row is gone. 'file' is relative to the install root.
 *
 * @return array{file: string, alt: string, name: string}|null
 */
function snap_signature_ref_row(PDO $pdo, array $ref): ?array {
    $id = (int)($ref['id'] ?? 0);
    if ($id <= 0) { return null; }
    try {
        if (($ref['kind'] ?? '') === 'asset') {
            try {
                $q = $pdo->prepare('SELECT asset_path, asset_name, asset_alt FROM snap_assets WHERE id = ? LIMIT 1');
                $q->execute([$id]);
            } catch (PDOException $e) {
                // asset_alt arrived in 0.7.512; an older table still has a picture.
                $q = $pdo->prepare('SELECT asset_path, asset_name FROM snap_assets WHERE id = ? LIMIT 1');
                $q->execute([$id]);
            }
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || trim((string)($row['asset_path'] ?? '')) === '') { return null; }
            $name = (string)($row['asset_name'] ?? '');
            $alt  = trim((string)($row['asset_alt'] ?? ''));
            return ['file' => (string)$row['asset_path'], 'alt' => $alt !== '' ? $alt : $name, 'name' => $name];
        }
        if (($ref['kind'] ?? '') === 'image') {
            try {
                $q = $pdo->prepare('SELECT img_file, img_title, img_alt FROM snap_images WHERE id = ? LIMIT 1');
                $q->execute([$id]);
            } catch (PDOException $e) {
                $q = $pdo->prepare('SELECT img_file, img_title FROM snap_images WHERE id = ? LIMIT 1');
                $q->execute([$id]);
            }
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || trim((string)($row['img_file'] ?? '')) === '') { return null; }
            $name = trim((string)($row['img_title'] ?? ''));
            $alt  = trim((string)($row['img_alt'] ?? ''));
            return ['file' => (string)$row['img_file'], 'alt' => $alt !== '' ? $alt : $name,
                    'name' => $name !== '' ? $name : basename((string)$row['img_file'])];
        }
    } catch (Throwable $e) {
        return null;
    }
    return null;
}

/**
 * Shared light/dark signature image picker renderer.
 *
 * @param array<string, int>    $current_by_surface surface => selected image id (0 = none)
 * @param array<string, string> $field_names        surface => HTML input name
 * @param string                $label_prefix       Label prefix before " — LIGHT SURFACE"
 * @param string                $tip                Tooltip copy for the field tip
 * @param string                $missing_hint       Hint shown when a stored image id is missing
 */
function snap_signature_render_pickers(
    PDO $pdo,
    array $current_by_surface,
    array $field_names,
    string $label_prefix,
    string $tip,
    string $missing_hint
): void {
    try {
        $images = $pdo->query(
            "SELECT id, img_title, img_file FROM snap_images
             WHERE post_id IS NULL AND img_status = 'published'
             ORDER BY img_date DESC, id DESC LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $images = [];
    }
    $labels = ['light' => 'LIGHT', 'dark' => 'DARK'];
    foreach ($field_names as $surface => $input_name) {
        $current = (int)($current_by_surface[$surface] ?? 0);
        $known   = false;
        echo '<label>' . $label_prefix . ' &mdash; ' . $labels[$surface]
           . ' SURFACE <span class="field-tip" data-tip="' . htmlspecialchars($tip, ENT_QUOTES)
           . '">&#9432;</span></label>' . PHP_EOL;
        echo '<select name="' . htmlspecialchars($input_name, ENT_QUOTES) . '">' . PHP_EOL;
        echo '<option value=""' . ($current === 0 ? ' selected' : '')
           . '>&mdash; NONE &mdash;</option>' . PHP_EOL;
        foreach ($images as $image) {
            $id = (int)$image['id'];
            if ($id === $current) { $known = true; }
            $name = trim((string)($image['img_title'] ?? ''));
            if ($name === '') { $name = basename((string)($image['img_file'] ?? '')); }
            echo '<option value="' . $id . '"' . ($id === $current ? ' selected' : '') . '>'
               . htmlspecialchars('#' . $id . ' ' . $name) . '</option>' . PHP_EOL;
        }
        // SS-1778: a saved choice OLDER than the 500 listed is not missing.
        // Look it up by id before calling it gone; the first version said
        // "IMAGE NOT FOUND" for any image outside the window.
        $older = null;
        if ($current > 0 && !$known) {
            $older = snap_signature_ref_row($pdo, ['kind' => 'image', 'id' => $current]);
        }
        if ($current > 0 && !$known) {
            echo '<option value="' . $current . '" selected>#' . $current . ' '
               . ($older !== null ? htmlspecialchars($older['name']) : '&mdash; IMAGE NOT FOUND')
               . '</option>' . PHP_EOL;
        }
        echo '</select>' . PHP_EOL;
        if ($current > 0 && !$known && $older === null) {
            echo '<span class="dim text-0-75 mt-4 d-block">&#9888; IMAGE #' . $current
               . ' IS NO LONGER IN THE GALLERY &mdash; ' . $missing_hint . '</span>' . PHP_EOL;
        }
    }
}

/**
 * The blog-default signature control, one per surface: a preview of the
 * current choice, CHOOSE FROM MEDIA LIBRARY and NONE (SS-1797). It chooses
 * from the site graphics library (snap_assets) and stores "asset:N" (SS-1778).
 *
 * A choice saved before SS-1778 (a bare snap_images id) is shown with its
 * picture and kept in the hidden input, so re-saving the page keeps it. A
 * saved reference whose row is gone is kept with a warning, so the owner is
 * told rather than having it silently cleared.
 *
 * Uploading stays where uploads already happen, the MEDIA library. No second
 * upload path to secure.
 *
 * No static style attributes: it reuses the MEDIA library's classes.
 *
 * @param array<string, array{kind: string, id: int}> $current_by_surface
 * @param array<string, string>                       $field_names
 */
function snap_signature_render_asset_pickers(
    PDO $pdo,
    array $current_by_surface,
    array $field_names,
    string $label_prefix,
    string $tip,
    string $missing_hint
): void {
    // SS-1797, Sean's ruling (room 13029): "just let a person pick a file out
    // of the media library in the same way the avatar works." The tile grid
    // that stood here (SS-1778) had a scroller that would not move and showed a
    // white logo as a blank white box. This is now the skin image control's
    // chooser (smack-skin.php, SS-1528): a hidden input with a preview target
    // and CHOOSE FROM MEDIA LIBRARY, which opens the shared picker
    // (assets/js/smack-asset-picker.js) that smack-settings.php already loads
    // for OG IMAGE OVERRIDE. data-picker-value="asset-ref" makes it store
    // "asset:N", the same value the grid stored, so nothing saved changes.
    //
    // The picker is only on the page when the library has a web image (the
    // same query smack-settings.php builds it from), so the button follows it.
    try {
        $library_count = (int)$pdo->query(
            "SELECT COUNT(*) FROM snap_assets WHERE LOWER(asset_path) REGEXP '[.](jpe?g|png|gif|webp|svg|avif)$'"
        )->fetchColumn();
    } catch (Throwable $e) {
        // SQLite has no REGEXP without a user function; count by extension.
        try {
            $paths = $pdo->query('SELECT asset_path FROM snap_assets')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (Throwable $e2) {
            $paths = [];
        }
        $library_count = count(array_filter($paths, static fn($p): bool =>
            (bool)preg_match('/\.(jpe?g|png|gif|webp|svg|avif)$/', strtolower((string)$p))));
    }
    $labels = ['light' => 'LIGHT', 'dark' => 'DARK'];
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES);
    foreach ($field_names as $surface => $input_name) {
        $cur = $current_by_surface[$surface] ?? ['kind' => 'none', 'id' => 0];
        $cur_kind = (string)($cur['kind'] ?? 'none');
        $cur_id   = (int)($cur['id'] ?? 0);
        $value    = snap_signature_ref_string(['kind' => $cur_kind, 'id' => $cur_id]);
        $input_id = 'signature-default-' . preg_replace('/[^a-z]/', '', (string)$surface);
        $preview_id = $input_id . '-preview';

        echo '<label for="' . $h($input_id) . '">' . $label_prefix . ' &mdash; ' . $labels[$surface]
           . ' SURFACE <span class="field-tip" data-tip="' . $h($tip) . '">&#9432;</span></label>' . PHP_EOL;
        echo '<input type="hidden" id="' . $h($input_id) . '" name="' . $h($input_name) . '" value="' . $h($value) . '"'
           . ' data-preview-target="' . $h($preview_id) . '" data-picker-value="asset-ref">' . PHP_EOL;

        // The surface class paints the preview on the surface it is for, so a
        // white logo shows on DARK and a black one on LIGHT (Codex 12312). The
        // picker replaces the preview's contents with a bare <img>, which the
        // existing .asset-thumb-wrapper img rule sizes.
        echo '<div class="signature-picker signature-picker--' . $h($surface) . ' mb-8">'
           . '<div id="' . $h($preview_id) . '" class="asset-thumb-wrapper">';
        $warning = '';
        if ($cur_kind === 'none') {
            echo '<span class="dim">NONE</span>';
        } else {
            $row = snap_signature_ref_row($pdo, $cur);
            if ($row !== null) {
                echo '<img src="' . $h($row['file']) . '" alt="' . $h($row['alt']) . '">';
                if ($cur_kind === 'image') {
                    // Inside the preview, so a new pick replaces it with the rest.
                    echo '<span class="dim text-0-75">GALLERY IMAGE #' . $cur_id . ' ' . $h($row['name']) . ' (YOUR EARLIER CHOICE)</span>';
                }
            } else {
                echo '<span class="dim">' . ($cur_kind === 'image' ? 'GALLERY IMAGE' : 'SITE GRAPHIC') . ' #' . $cur_id . ' &mdash; NOT FOUND</span>';
                $warning = $cur_kind === 'image'
                    ? 'IMAGE #' . $cur_id . ' IS NO LONGER IN THE GALLERY'
                    : 'SITE GRAPHIC #' . $cur_id . ' IS NO LONGER IN THE MEDIA LIBRARY';
            }
        }
        echo '</div></div>' . PHP_EOL;
        // The chooser needs the library; NONE does not. A saved signature
        // stays clearable with an empty library (Codex 13038).
        if ($library_count > 0) {
            echo '<button type="button" class="btn-secondary mb-8" data-asset-picker-field="' . $h($input_id) . '">CHOOSE FROM MEDIA LIBRARY</button> ';
        }
        if ($library_count > 0 || $value !== '') {
            echo '<button type="button" class="btn-secondary mb-8" data-asset-picker-clear="' . $h($input_id) . '" data-empty-label="NONE">NONE</button>';
        }
        echo PHP_EOL;
        if ($warning !== '') {
            echo '<span class="dim text-0-75 mt-4 d-block">&#9888; ' . $warning . ' &mdash; ' . $missing_hint . '</span>' . PHP_EOL;
        }
    }
    echo '<span class="dim text-0-75 mt-4 d-block">'
       . ($library_count > 0 ? '' : 'There are no site graphics yet. ')
       . 'To add a signature, upload it in <a href="smack-media.php">MEDIA</a>; it then appears in the Media Library chooser.</span>' . PHP_EOL;
}

function snap_signature_default_control(PDO $pdo, array $settings): void {
    $current = [];
    $fields  = [];
    foreach (SNAP_SIGNATURE_DEFAULT_KEYS as $surface => $key) {
        $current[$surface] = snap_signature_default_ref_for($settings, $surface);
        $fields[$surface]  = 'settings[' . $key . ']';
    }
    snap_signature_render_asset_pickers(
        $pdo,
        $current,
        $fields,
        'THIS BLOG&rsquo;S SIGNATURE',
        'Used by any post set to inherit this blog’s signature. Choose NONE for no blog signature; posts that choose their own are unaffected either way.',
        'POSTS INHERITING IT SHOW NO SIGNATURE'
    );
}

/**
 * Render the shared Media Library asset-picker modal overlay for pages that
 * host snap_signature_render_asset_pickers() (e.g. smack-profile.php).
 */
function snap_signature_render_asset_picker_modal(PDO $pdo, string $base_url = ''): void {
    try {
        $assets = $pdo->query(
            "SELECT id, asset_name, asset_path FROM snap_assets
             WHERE LOWER(asset_path) REGEXP '[.](jpe?g|png|gif|webp|svg|avif)$'
             ORDER BY created_at DESC, id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        try {
            $rows = $pdo->query(
                "SELECT id, asset_name, asset_path FROM snap_assets ORDER BY created_at DESC, id DESC"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $assets = array_values(array_filter($rows, static fn(array $r): bool =>
                (bool)preg_match('/\.(jpe?g|png|gif|webp|svg|avif)$/i', (string)($r['asset_path'] ?? ''))));
        } catch (Throwable $e2) {
            $assets = [];
        }
    }
    if ($assets === []) {
        return;
    }
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    echo '<div id="ss-asset-picker-overlay" class="asset-picker-overlay d-none">' . PHP_EOL
       . '    <div class="asset-picker-modal">' . PHP_EOL
       . '        <div class="asset-picker-header">' . PHP_EOL
       . '            <span>SELECT IMAGE FROM LIBRARY</span>' . PHP_EOL
       . '            <button type="button" id="asset-picker-close" aria-label="Close image picker">&times;</button>' . PHP_EOL
       . '        </div>' . PHP_EOL
       . '        <div class="asset-picker-grid" id="asset-picker-grid"' . PHP_EOL
       . '             data-assets="' . $h((string)json_encode($assets, JSON_INVALID_UTF8_SUBSTITUTE)) . '"' . PHP_EOL
       . '             data-base-url="' . $h($base_url) . '"></div>' . PHP_EOL
       . '    </div>' . PHP_EOL
       . '</div>' . PHP_EOL;
}

/**
 * Per-user default signature pickers (light + dark surface) for the user's
 * own profile/settings screen.
 */
function snap_user_signature_default_control(PDO $pdo, array $user_row): void {
    $current = [];
    $fields  = [];
    foreach (SNAP_USER_SIGNATURE_DEFAULT_COLUMNS as $surface => $col) {
        $current[$surface] = snap_user_signature_default_ref_for($user_row, $surface);
        $fields[$surface]  = $col;
    }
    snap_signature_render_asset_pickers(
        $pdo,
        $current,
        $fields,
        'YOUR DEFAULT SIGNATURE',
        'Used on your new SMACKTALK posts once enabled in a coming update when no per-post signature is set. Choose NONE for no default signature; an explicit per-post signature always wins.',
        'YOUR POSTS INHERITING IT SHOW NO SIGNATURE'
    );
}

/**
 * Which image a post actually shows on one surface, or 0 for none.
 *
 * The four states, resolved:
 *   an id in the surface column   that image
 *   0 in the surface column       no signature, the author said so
 *   NULL in the surface column    the blog default for this surface, or none
 *   the column is absent          the LEGACY field, with today's meaning
 *
 * THE LEGACY FALLBACK IS NOT A NULL-MEANS-INHERIT. On an install that has not
 * taken the two new columns yet, and on every post written before them, the
 * only thing stored is signature_image_id, where NULL has always meant "no
 * signature on this post". Reading that as inherit would give every post ever
 * written a signature the moment an owner set a default. So the legacy field
 * resolves to itself or to nothing, and never to the blog's.
 */
function snap_signature_resolve(array $post, array $settings, string $surface, array $author_row = []): int {
    $ref = snap_signature_resolve_ref($post, $settings, $surface, $author_row);
    return $ref['kind'] === 'image' ? $ref['id'] : 0;
}

/**
 * SS-1778: the same resolution as snap_signature_resolve(), returning a
 * reference, so a blog default chosen from the site graphics library
 * ("asset:N") reaches the page. snap_signature_resolve() keeps returning a
 * snap_images id (0 for a site graphic) for callers that only know images.
 *
 * @return array{kind: string, id: int}
 */
function snap_signature_resolve_ref(array $post, array $settings, string $surface, array $author_row = []): array {
    $none = ['kind' => 'none', 'id' => 0];
    $image = static fn(int $id): array => $id > 0 ? ['kind' => 'image', 'id' => $id] : ['kind' => 'none', 'id' => 0];
    $key = 'signature_' . $surface . '_image_id';
    // An unknown surface, or a row from an install that has not taken the two
    // columns yet, falls through to the legacy field below. That is the
    // conservative answer -- what the product showed before surfaces existed --
    // rather than a plausible-looking guess.
    if (in_array($key, SNAP_SIGNATURE_VARIANT_FIELDS, true) && array_key_exists($key, $post)) {
        $stored = $post[$key];
        if ($stored !== null) {
            return $image((int)$stored);            // an id, or a deliberate opt-out
        }
        $author_ref = snap_user_signature_default_ref_for($author_row, $surface);
        if ($author_ref['kind'] !== 'none') {
            return $author_ref;                      // author default for inherit
        }
        return snap_signature_default_ref_for($settings, $surface);   // blog inherit
    }
    $legacy = $post[SNAP_SIGNATURE_LEGACY_FIELD] ?? null;
    return ($legacy === null) ? $none : $image(max(0, (int)$legacy));
}

/**
 * One signature field, read under the four-state contract.
 *
 * @param array    $body   The decoded request body.
 * @param string   $key    The field name.
 * @param callable $refuse Called with a message when the value is none of the
 *                         four states. It must not return.
 * @return array{sent: bool, value: int|null}
 *
 * WHY '' IS AN OPT-OUT AND NOT AN INHERIT. An empty string is what a cleared
 * form control sends, and under the old reader it became null, which meant "no
 * signature on this post". Mapping it to 0 keeps exactly that effect now that
 * 0 is how no-signature is spelled. Mapping it to null would change what
 * clearing a field does, and nobody asked for that.
 *
 * A negative or non-numeric value is REFUSED rather than coerced. It is none of
 * the four states, and reading it as one of them is how a control ends up doing
 * something its caller never asked for.
 */
function snap_signature_field(array $body, string $key, callable $refuse): array {
    if (!array_key_exists($key, $body)) {
        return ['sent' => false, 'value' => null];        // preserve
    }
    $raw = $body[$key];
    if ($raw === null) {
        return ['sent' => true, 'value' => null];         // inherit
    }
    if ($raw === '' || $raw === 0 || $raw === '0' || $raw === false) {
        return ['sent' => true, 'value' => 0];            // explicit opt-out
    }
    // ctype_digit already excludes a signed string, but a NEGATIVE INT passes
    // is_int, so it needs its own guard. The first version of this file lost
    // that guard in the move out of the API and -3 went straight through as an
    // id; the regression caught it. Fail closed on anything left over.
    if ((!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) || (int)$raw < 0) {
        $refuse("Field {$key} must be null, 0, or an image id.");
        return ['sent' => true, 'value' => 0];            // $refuse should not return
    }
    return ['sent' => true, 'value' => (int)$raw];
}

/**
 * All three signature fields, read from one body.
 *
 * @return array<string, array{sent: bool, value: int|null}>
 */
function snap_signature_read(array $body, callable $refuse): array {
    $fields = [SNAP_SIGNATURE_LEGACY_FIELD =>
        snap_signature_field($body, SNAP_SIGNATURE_LEGACY_FIELD, $refuse)];
    foreach (SNAP_SIGNATURE_VARIANT_FIELDS as $name) {
        $fields[$name] = snap_signature_field($body, $name, $refuse);
    }
    return $fields;
}

/**
 * Every id the caller actually sent, so they can be checked against the image
 * table before anything is stored. Omitted, inherit and opt-out contribute
 * nothing: there is no id to look for.
 *
 * @return array<string, int> field name => id
 */
function snap_signature_ids_to_verify(array $fields): array {
    $ids = [];
    foreach ($fields as $name => $field) {
        if (!empty($field['sent']) && !empty($field['value'])) {
            $ids[$name] = (int)$field['value'];
        }
    }
    return $ids;
}

/**
 * The SQL for the two variant columns, written ONLY where the caller sent them.
 * Same shape the colophon and the portfolio designation use, so a re-pull of a
 * post's text cannot clear a signature.
 *
 * @param bool $insert true for an INSERT (columns + placeholders), false for an
 *                     UPDATE (assignments).
 * @return array{sql: string, marks: string, params: array<int, int|null>}
 */
function snap_signature_write_sql(array $fields, bool $insert): array {
    $sql    = '';
    $marks  = '';
    $params = [];
    foreach (SNAP_SIGNATURE_VARIANT_FIELDS as $name) {
        if (empty($fields[$name]['sent'])) { continue; }
        if ($insert) {
            $sql   .= ',' . $name;
            $marks .= ',?';
        } else {
            $sql .= ', ' . $name . '=?';
        }
        $params[] = $fields[$name]['value'];
    }
    return ['sql' => $sql, 'marks' => $marks, 'params' => $params];
}

/**
 * The two variants as they go back out to a client, UNCAST.
 *
 * (int)null is 0, and 0 is the explicit opt-out while null is inherit, so
 * casting hands the client the opposite of what is stored with no way to tell.
 * A client that reads a post and sends it straight back must get the same four
 * states out as it would put in.
 *
 * @return array<string, int|null>
 */
function snap_signature_response(array $row): array {
    $out = [];
    foreach (SNAP_SIGNATURE_VARIANT_FIELDS as $name) {
        $stored = $row[$name] ?? null;
        $out[$name] = ($stored === null) ? null : (int)$stored;
    }
    return $out;
}

// ===== SNAPSMACK EOF =====
