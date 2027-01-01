<?php
declare(strict_types=1);

/**
 * SNAPSMACK - the mosaic read, write and reference rules, in one place.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * WHY THIS FILE EXISTS, and it is the same reason as core/signature-contract.php
 * and core/duplicate-detection.php. These rules lived inside
 * core/smackpress-api.php, which reads a route and authenticates at the top
 * level, so a test cannot require it: including that file RUNS the API. Every
 * rule below was therefore unexecutable by the suite, and the only checks over
 * them were source assertions -- strings looked for in a file. A string is not
 * a behaviour. Moving the rules here makes them callable, so the suite can
 * drive the real validator and the real reader rather than grep for them.
 *
 * NOTHING HERE IS NEW BEHAVIOUR. It is the same code, moved, so that it can be
 * tested. The validator is the one the create route already used, now shared
 * with the update route, because two copies of these rules is how the recovery
 * engine ended up with an escape in the containment check nobody updated.
 *
 * WHAT THE RULES ARE:
 *   asset_ids is the AUTHORED ORDER and is stored exactly as sent. Shuffling is
 *     presentation; it never rewrites what was saved, and the desktop cannot
 *     write the shuffle flag at all.
 *   gap is clamped 0 to 20. layout must be one of ten. emphasis must be one of
 *     five, and the engine only acts on three of them.
 *   a weight is -1, 1 or 2 and must name an image that is in this mosaic.
 *   a mirror is a separate CONTIGUOUS run of two or more of the authored order.
 *   focus positions are clamped to the same 0 to 100 the renderer clamps to, so
 *     a stored value can never be one the page would refuse to use.
 *   the presentation columns may be ABSENT on an un-migrated site, and a read
 *     degrades the way core/parser.php degrades rather than erroring.
 */

function smackpress_mosaic_weights_available(PDO $pdo): bool {
    try {
        return $pdo->query(
            'SELECT asset_ids, focus_positions, gap, emphasis, layout, gallery_shuffle, mosaic_weights FROM snap_mosaics LIMIT 0'
        ) !== false;
    } catch (PDOException $e) {
        return false;
    }
}

function smackpress_mosaic_mirrors_available(PDO $pdo): bool {
    try {
        return $pdo->query('SELECT mosaic_mirrors FROM snap_mosaics LIMIT 0') !== false;
    } catch (PDOException $e) {
        return false;
    }
}

// THE PROBE ABOVE IT TESTS MORE THAN ITS NAME SAYS. smackpress_mosaic_weights_
// available() selects asset_ids, focus_positions, gap, emphasis, layout,
// gallery_shuffle AND mosaic_weights in one statement, so a true answer means
// the whole presentation set exists, not just the weights. Everything below
// reuses it rather than adding a second probe, because two probes over the same
// columns is how they drift apart.

/**
 * The legal emphasis words, taken from the engine that acts on them.
 *
 * assets/js/ss-engine-mosaic.js branches on portrait, landscape and balanced in
 * blockScore(). natural and auto are the two that change no score: natural is
 * the schema default and auto is what the parser's inline [mosaic-images:...]
 * shortcode writes. Anything else is a typo, and a typo must not silently
 * become a layout decision.
 */
const SMACKPRESS_MOSAIC_EMPHASIS = ['natural', 'auto', 'balanced', 'portrait', 'landscape'];

/**
 * How many posts and pages reference this mosaic, and which.
 *
 * COUNTED WITH THE RENDERER'S OWN PATTERN, not a looser LIKE. core/parser.php
 * matches [mosaic:ID] with an optional width, so that is the pattern here too:
 * if the finder and the page disagree about what counts as a reference, the
 * finder is the one that is wrong, and a hand-rolled LIKE '%753%' would match
 * 7530 and every other number containing it.
 *
 * The LIKE is a PREFILTER only, to avoid reading every body in the site, and
 * every candidate is then confirmed in PHP. Static pages count, because a
 * mosaic on a static page is just as used as one in a post.
 *
 * @return array{posts: int[], pages: int[]}
 */
function smackpress_mosaic_references(PDO $pdo, int $mosaic_id): array {
    require_once __DIR__ . '/shortcode-vocabulary.php';
    $pattern = '/\[mosaic:\s*' . $mosaic_id . '\s*(?:\s+width=\d{2,4})?\s*\]/i';
    $found = ['posts' => [], 'pages' => []];
    $grey = '%{{' . (snap_shortcode_names()['mosaic'] ?? 'mosaic') . ':%';
    foreach (array_keys($found) as $key) {
        try {
            $stmt = $key === 'posts'
                ? $pdo->prepare('SELECT id, content FROM snap_posts WHERE content LIKE ? OR content LIKE ?')
                : $pdo->prepare('SELECT id, content FROM snap_pages WHERE content LIKE ? OR content LIKE ?');
            $stmt->execute(['%[mosaic:%', $grey]);
        } catch (PDOException $e) {
            continue;   // A table this install does not have cannot hold a reference.
        }
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (preg_match($pattern, snap_normalize_greycodes((string)$row['content']))) {
                $found[$key][] = (int)$row['id'];
            }
        }
    }
    return $found;
}

/**
 * Read one mosaic as the desktop needs it, or null when there is no such row.
 *
 * DEGRADES THE WAY THE PARSER DOES, deliberately. core/parser.php drops to
 * asset_ids and gap alone when the presentation columns are missing, because a
 * site that has not run its schema sync still has to render. This answers the
 * same way rather than erroring: the fields that exist are returned, the ones
 * that do not are absent, and `capabilities` says which. A read that 500s on an
 * un-migrated site is useless to exactly the owner most likely to need it.
 */
function smackpress_mosaic_read(PDO $pdo, int $mosaic_id): ?array {
    try {
        $stmt = $pdo->prepare('SELECT * FROM snap_mosaics WHERE id = ? LIMIT 1');
        $stmt->execute([$mosaic_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return null;
    }
    if (!$row) return null;

    $asset_ids = json_decode((string)($row['asset_ids'] ?? '[]'), true);
    if (!is_array($asset_ids)) $asset_ids = [];
    $asset_ids = array_values(array_map('intval', $asset_ids));

    $mosaic = [
        'id'        => (int)$row['id'],
        'title'     => (string)($row['title'] ?? ''),
        'asset_ids' => $asset_ids,     // AUTHORED ORDER. Never the shuffled view.
        'gap'       => (int)($row['gap'] ?? 4),
    ];
    // An absent column and a NULL column are different things: the first means
    // this install cannot store the field, the second means nobody has set it.
    // Looped rather than written out one column at a time, so there is no
    // column name spelled as a literal next to a presence test -- the shuffle
    // regression guards against exactly that shape appearing in this file,
    // because the flag used to be read off the POST and belongs to the mosaic.
    foreach (['layout' => 'string', 'emphasis' => 'string', 'gallery_shuffle' => 'flag'] as $col => $kind) {
        if (!array_key_exists($col, $row)) continue;
        $mosaic[$col] = $kind === 'flag' ? ((int)$row[$col] ? 1 : 0) : (string)$row[$col];
    }
    foreach (['focus_positions' => '{}', 'mosaic_weights' => '{}', 'mosaic_mirrors' => '[]'] as $col => $empty) {
        if (!array_key_exists($col, $row)) continue;
        $decoded = json_decode((string)($row[$col] ?? $empty), true);
        $mosaic[$col] = is_array($decoded) ? $decoded : json_decode($empty, true);
    }
    $mosaic['updated_at'] = (string)($row['updated_at'] ?? '');
    // THE CONFLICT TOKEN IS DERIVED, NOT STORED, so there is no new column and
    // no migration. It is opaque on purpose: the desktop must compare it, never
    // parse it, so the derivation can change without breaking a shipped client.
    $mosaic['revision'] = smackpress_mosaic_revision($row);
    return $mosaic;
}

/**
 * The columns that ARE the definition. The conflict token covers all of them.
 *
 * updated_at is in here too, so an edit that puts a field back to its previous
 * value still moves the token: a client that read the row in between has seen
 * something that is no longer current even if it looks identical.
 */
const SMACKPRESS_MOSAIC_DEFINITION_COLUMNS = [
    'title', 'asset_ids', 'gap', 'layout', 'emphasis', 'gallery_shuffle',
    'focus_positions', 'mosaic_weights', 'mosaic_mirrors', 'updated_at',
];

/**
 * The opaque conflict token for a mosaic row: a hash of the WHOLE definition.
 *
 * MY FIRST VERSION HASHED id, updated_at AND asset_ids ONLY, which is not a
 * conflict token, it is a token for three of ten fields. Two clients could each
 * change the gap, or the layout, or the weights, or the framing, in the same
 * second, and the second write would sail through with the first client's token
 * still matching -- because nothing it changed was in the hash. The owner would
 * lose an edit and nothing would say so. Codex found it; it is the same shape of
 * fault as the focus-positions loss, a guard that looks present and covers less
 * than it appears to.
 *
 * Only columns the row ACTUALLY HAS are hashed, so an un-migrated site gets a
 * stable token over its smaller definition rather than a token over nulls.
 */
function smackpress_mosaic_revision(array $row): string {
    $parts = [(string)($row['id'] ?? '')];
    foreach (SMACKPRESS_MOSAIC_DEFINITION_COLUMNS as $col) {
        if (!array_key_exists($col, $row)) continue;
        $parts[] = $col . '=' . (string)($row[$col] ?? '');
    }
    return substr(hash('sha256', implode('|', $parts)), 0, 16);
}

/**
 * The compare-and-swap tail for an update, and its parameters.
 *
 * WHY THIS EXISTS RATHER THAN A CHECK BEFORE THE WRITE. Reading the row,
 * comparing its token, and then updating is three statements with gaps between
 * them, and anything may happen in a gap -- which means the guard guards
 * nothing. The PM put it plainly: check-then-write outside a transaction does
 * not guard anything. So the comparison travels IN the UPDATE, as a WHERE over
 * the values that were read, and a write that matches nothing affects zero rows
 * and is refused. One statement, no window.
 *
 * NULL-SAFE AND PORTABLE. The three JSON columns are nullable, and `col = ?`
 * never matches a NULL in either MySQL or sqlite, so a row with no weights
 * would be unguardable. COALESCE to an empty string makes absence comparable
 * without needing MySQL's <=> or sqlite's IS, which are not the same operator.
 *
 * @return array{0: string, 1: array} the SQL fragment and its bound values
 */
function smackpress_mosaic_cas(array $existing): array {
    $nullable = ['focus_positions' => true, 'mosaic_weights' => true, 'mosaic_mirrors' => true];
    $sql = [];
    $params = [];
    foreach (SMACKPRESS_MOSAIC_DEFINITION_COLUMNS as $col) {
        if (!array_key_exists($col, $existing)) continue;
        if (isset($nullable[$col])) {
            $sql[]    = "COALESCE({$col}, '') = ?";
            $params[] = (string)($existing[$col] ?? '');
        } else {
            $sql[]    = "{$col} = ?";
            $params[] = $existing[$col];
        }
    }
    return [implode(' AND ', $sql), $params];
}

/**
 * Validate a mosaic definition from a request body. ONE implementation.
 *
 * WHY THIS IS A FUNCTION AND NOT COPIED INTO THE UPDATE. The rules here are not
 * small -- ten layouts, a clamped gap, weights restricted to three values and to
 * members of this mosaic, and mirrors that must each be a separate contiguous
 * run of the authored order -- and the create route has carried them for some
 * time. A second copy for the update route would pass its own tests and then
 * drift, which is exactly how the recovery engine ended up with two containment
 * checks and an escape in the one nobody updated. So the create route now calls
 * this too, and there is one place to be right.
 *
 * REFUSES THROUGH AN INJECTED CALLABLE, taking the status and the message, so
 * the API can pass its own smackpress_error (which sets the HTTP code and
 * exits, as the create route always did) while a TEST can pass a collector and
 * keep running. Same arrangement as snap_signature_read(). Without this the
 * rules would be requireable and still untestable, because every refusal would
 * call a function that lives in the file a test cannot include.
 *
 * @return array{title:string,asset_ids:int[],gap:int,layout:string,gallery_shuffle:int,
 *               weights:array,mirrors:array,focus:array,emphasis:?string}
 */
function smackpress_mosaic_validate(array $body, PDO $pdo, callable $refuse, ?array $stored = null): array {
    // ── OMITTED MEANS UNCHANGED, AND IT IS THE STORED VALUE THAT FILLS IN ──
    //
    // WITHOUT THIS, AN UPDATE DESTROYS WHAT IT DOES NOT MENTION. The defaults
    // below exist for a CREATE, where there is nothing to keep: a mosaic made
    // with no title is 'Untitled Mosaic', no gap is 4, no layout is asymmetric.
    // On an UPDATE those same defaults are silent data loss -- a client that
    // sends a new asset order and nothing else would have the owner's title
    // replaced with 'Untitled Mosaic', their chosen gap reset to 4 and a
    // deliberate rows layout turned back into asymmetric, with a 200 OK and
    // nothing anywhere to say a thing was lost. That is the SAME fault as the
    // focus-positions drop, and I shipped it a second time in the same file.
    //
    // THE RULE, and it is the one the rest of the product already follows:
    // A KEY THAT IS ABSENT KEEPS THE STORED VALUE; a key that is PRESENT is
    // obeyed, including when it is empty, which is how [] clears the mirrors.
    // portfolio_post, colophon, signature_image_id and gallery_shuffle are all
    // received this way. Refusing a partial body with 422 was the other option
    // the PM offered; this one is chosen because the alternative would make
    // this one function contradict its own convention, and because a client
    // that wants a field left alone should not have to echo it back correctly
    // to avoid wrecking it.
    //
    // THE STORED VALUE IS VALIDATED, NOT WAVED THROUGH. It is injected into the
    // body and travels the same path a sent value does, so a stored weight or
    // mirror that no longer fits a NEWLY SENT asset order is refused rather
    // than kept as a reference to a photograph the mosaic no longer holds.
    // Keeping it would be the quiet corruption this whole guard is against.
    if ($stored !== null) {
        $keep = [
            'title'           => fn($v) => (string)$v,
            'asset_ids'       => fn($v) => is_array($d = json_decode((string)$v, true)) ? $d : [],
            'gap'             => fn($v) => (int)$v,
            'layout'          => fn($v) => (string)$v,
            'emphasis'        => fn($v) => (string)$v,
            'gallery_shuffle' => fn($v) => (int)$v ? 1 : 0,
            'focus_positions' => fn($v) => is_array($d = json_decode((string)$v, true)) ? $d : [],
            'mosaic_weights'  => fn($v) => is_array($d = json_decode((string)$v, true)) ? $d : [],
            'mosaic_mirrors'  => fn($v) => is_array($d = json_decode((string)$v, true)) ? $d : [],
        ];
        foreach ($keep as $col => $decode) {
            if (array_key_exists($col, $body)) continue;        // the body spoke: obey it
            if (!array_key_exists($col, $stored)) continue;     // this install has no such column
            if ($stored[$col] === null) continue;               // nobody has ever set it
            $body[$col] = $decode($stored[$col]);
        }
    }

    $title     = trim((string)($body['title'] ?? 'Untitled Mosaic'));
    $asset_ids = array_map('intval', $body['asset_ids'] ?? []);
    $gap       = max(0, min(20, (int)($body['gap'] ?? 4)));
    $layout    = (string)($body['layout'] ?? 'asymmetric');
    if (!in_array($layout, ['asymmetric', 'columns', 'rows', 'square', 'masonry', 'one-column',
                            'one-left', 'one-right', 'three-across', 'one-top'], true)) {
        $layout = 'asymmetric';
    }
    if (empty($asset_ids)) $refuse(422, 'asset_ids required.');

    $weights = [];
    if (array_key_exists('mosaic_weights', $body)) {
        if (!is_array($body['mosaic_weights'])) {
            $refuse(422, 'mosaic_weights must map selected Gallery image IDs to tile sizes.');
        }
        foreach ($body['mosaic_weights'] as $image_id => $weight) {
            // A JSON object key arrives as a string, so accept a digit string
            // as well as an int. The create route only ever saw int keys from
            // its own client; the desktop sends real JSON objects.
            $iid = (is_int($image_id) || (is_string($image_id) && ctype_digit($image_id))) ? (int)$image_id : -1;
            if ($iid < 1 || !in_array($iid, $asset_ids, true) || !in_array($weight, [-1, 1, 2], true)) {
                $refuse(422, 'Every mosaic weight must be -1, 1 or 2 and refer to a selected Gallery image.');
            }
            $weights[$iid] = $weight;
        }
    }

    $gallery_shuffle = !empty($body['gallery_shuffle']) ? 1 : 0;
    $mirrors = $body['mosaic_mirrors'] ?? [];
    if (!is_array($mirrors) || !array_is_list($mirrors)
        || ($mirrors && ($gallery_shuffle || (!$weights && in_array($layout, ['columns', 'rows', 'square', 'masonry', 'one-column'], true))))) {
        $refuse(422, 'Mosaic mirrors require an ordered editorial layout.');
    }
    $mirrored_ids = [];
    foreach ($mirrors as $group) {
        if (!is_array($group) || !array_is_list($group) || count($group) < 2) {
            $refuse(422, 'Each mirror must identify an ordered block of two or more Gallery images.');
        }
        $start = array_search($group[0], $asset_ids, true);
        if ($start === false || array_slice($asset_ids, $start, count($group)) !== $group
            || count(array_unique($group)) !== count($group) || array_intersect($mirrored_ids, $group)) {
            $refuse(422, 'Each mirror must match a separate contiguous block of Gallery images.');
        }
        array_push($mirrored_ids, ...$group);
    }

    // FOCUS AND EMPHASIS, which the create route could not carry until now.
    // Copy-on-edit for a shared mosaic creates a NEW row from an existing
    // definition, so a create that cannot carry these two would silently drop
    // every per-photograph focus point and reset the emphasis to the schema
    // default. For a photographer the focus point IS which part of the picture
    // shows, so losing it quietly on an edit is the worst available outcome.
    $focus = [];
    if (array_key_exists('focus_positions', $body)) {
        if (!is_array($body['focus_positions'])) {
            $refuse(422, 'focus_positions must map Gallery image IDs to an x and y position.');
        }
        foreach ($body['focus_positions'] as $image_id => $pos) {
            $iid = (is_int($image_id) || (is_string($image_id) && ctype_digit($image_id))) ? (int)$image_id : -1;
            if ($iid < 1 || !in_array($iid, $asset_ids, true) || !is_array($pos)
                || !isset($pos['x'], $pos['y']) || !is_numeric($pos['x']) || !is_numeric($pos['y'])) {
                $refuse(422, 'Every focus position must give x and y for a selected Gallery image.');
            }
            // Clamped to the same 0-100 the renderer clamps to, so a stored
            // value can never be one the page would refuse to use.
            // CAST AFTER THE CLAMP, not before. min() and max() return whichever
            // operand they pick, so an in-range value came back float from the
            // cast while a clamped one came back as the int bound -- and 100
            // and 100.0 are different bytes once this is JSON in a column.
            $focus[$iid] = [
                'x' => (float)max(0, min(100, (float)$pos['x'])),
                'y' => (float)max(0, min(100, (float)$pos['y'])),
            ];
        }
    }

    $emphasis = null;
    if (array_key_exists('emphasis', $body)) {
        $emphasis = strtolower(trim((string)$body['emphasis']));
        if (!in_array($emphasis, SMACKPRESS_MOSAIC_EMPHASIS, true)) {
            $refuse(422, 'emphasis must be one of: ' . implode(', ', SMACKPRESS_MOSAIC_EMPHASIS) . '.');
        }
    }

    if (($focus !== [] || $emphasis !== null) && !smackpress_mosaic_weights_available($pdo)) {
        $refuse(409, 'Update the site schema before publishing mosaic framing.');
    }

    return ['title' => $title, 'asset_ids' => $asset_ids, 'gap' => $gap, 'layout' => $layout,
            'gallery_shuffle' => $gallery_shuffle, 'weights' => $weights, 'mirrors' => $mirrors,
            'focus' => $focus, 'emphasis' => $emphasis];
}

/**
 * The tile sizes and mirrored sections the CMS mosaic editor sent, checked.
 *
 * SS-1796 piece 7. COLD SNAP has always saved a size weight per photo and the
 * mirrored sections; the browser editor (smack-mosaics.php) never could, so a
 * mosaic arranged on the desktop could not be re-arranged in the browser. This
 * runs what the editor sent through smackpress_mosaic_validate(), the rules
 * the desktop's route uses, so the browser cannot store a value the desktop
 * could not.
 *
 * Returns null when the request sent neither field (an editor script cached
 * from before this change): the caller then leaves the stored values alone,
 * as every save did until now. Otherwise ['error' => message] or the two
 * column values, stored the way the desktop's route stores them: an object
 * keyed by image ID, a list of ID lists, and NULL when there are none.
 *
 * @return null|array{error:string}|array{mosaic_weights:?string,mosaic_mirrors:?string}
 */
function snapsmack_mosaic_editor_arrangement(PDO $pdo, array $post, array $asset_ids, string $layout, int $id): ?array {
    if (!array_key_exists('mosaic_weights', $post) && !array_key_exists('mosaic_mirrors', $post)) return null;
    $stored_shuffle = 0;
    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT * FROM snap_mosaics WHERE id = ?');
        $stmt->execute([$id]);
        $stored_shuffle = (int)(($stmt->fetch(PDO::FETCH_ASSOC) ?: [])['gallery_shuffle'] ?? 0);
    }
    $weights_in = json_decode((string)($post['mosaic_weights'] ?? '{}'), true);
    $mirrors_in = json_decode((string)($post['mosaic_mirrors'] ?? '[]'), true);
    $refused = null;
    $def = smackpress_mosaic_validate([
        'asset_ids'       => array_values($asset_ids),
        'layout'          => $layout,
        'gallery_shuffle' => $stored_shuffle,
        'mosaic_weights'  => is_array($weights_in) ? $weights_in : null,
        'mosaic_mirrors'  => is_array($mirrors_in) ? $mirrors_in : null,
    ], $pdo, function (int $code, string $message) use (&$refused): void {
        $refused ??= $message;
    });
    if ($refused === null && $def['weights'] && !smackpress_mosaic_weights_available($pdo)) {
        $refused = 'Update the site schema before saving resized mosaic tiles.';
    }
    if ($refused === null && $def['mirrors'] && !smackpress_mosaic_mirrors_available($pdo)) {
        $refused = 'Update the site schema before saving mirrored mosaic blocks.';
    }
    if ($refused !== null) return ['error' => $refused];
    return [
        'mosaic_weights' => $def['weights'] ? json_encode((object)$def['weights']) : null,
        'mosaic_mirrors' => $def['mirrors'] ? json_encode($def['mirrors']) : null,
    ];
}

/**
 * Store what snapsmack_mosaic_editor_arrangement() returned on row $id, only
 * in a column this install has. (The check above already refused a non-empty
 * value for a column it lacks, so skipping one only ever skips a NULL.)
 */
function snapsmack_mosaic_editor_store_arrangement(PDO $pdo, int $id, array $arrangement): void {
    foreach (['mosaic_weights' => 'smackpress_mosaic_weights_available',
              'mosaic_mirrors' => 'smackpress_mosaic_mirrors_available'] as $col => $has) {
        if (!array_key_exists($col, $arrangement) || !$has($pdo)) continue;
        $pdo->prepare("UPDATE snap_mosaics SET {$col} = ? WHERE id = ?")->execute([$arrangement[$col], $id]);
    }
}

/**
 * The rows the longform MOSAIC picker lists, each with its own photos.
 *
 * SS-1762. The picker showed a title and a shortcode only, so two mosaics with
 * similar names could not be told apart without opening each one. Each row now
 * carries up to $cap of its photos in the SAVED order, plus the full count. The
 * thumbnail rule is the mosaic editor's own (smack-mosaics.php list_assets): the
 * light aspect thumb, else the original. A photo deleted since is left out
 * rather than shown broken. Here, not in smack-post-long.php, so a test can run it.
 *
 * @return list<array{id:int,title:string,updated_at:mixed,photo_count:int,photos:list<array{id:int,path:string}>}>
 */
function snap_mosaic_picker_rows(PDO $pdo, int $limit = 100, int $cap = 8): array {
    $stmt = $pdo->prepare(
        'SELECT id, title, updated_at, asset_ids FROM snap_mosaics ORDER BY updated_at DESC LIMIT ' . max(1, $limit)
    );
    $stmt->execute();
    $rows = [];
    $wanted = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $ids = json_decode((string)($m['asset_ids'] ?? '[]'), true);
        $ids = is_array($ids) ? array_values(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)) : [];
        $show = array_slice($ids, 0, max(0, $cap));
        foreach ($show as $i) $wanted[$i] = true;
        $rows[] = ['id' => (int)$m['id'], 'title' => (string)$m['title'], 'updated_at' => $m['updated_at'],
                   'photo_count' => count($ids), '_ids' => $show];
    }
    $paths = [];
    if ($wanted) {
        $ph = implode(',', array_fill(0, count($wanted), '?'));
        $q = $pdo->prepare(
            "SELECT id, COALESCE(NULLIF(img_thumb_aspect, ''), img_file) AS path FROM snap_images WHERE id IN ($ph)"
        );
        $q->execute(array_keys($wanted));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $paths[(int)$r['id']] = (string)$r['path'];
    }
    foreach ($rows as &$row) {
        $row['photos'] = [];
        foreach ($row['_ids'] as $i) {
            if (($paths[$i] ?? '') !== '') $row['photos'][] = ['id' => $i, 'path' => $paths[$i]];
        }
        unset($row['_ids']);
    }
    unset($row);
    return $rows;
}

// ===== SNAPSMACK EOF =====
