<?php
/**
 * SNAPSMACK - THE OTHER SIDE: alternate text (1015D, ticket A)
 *
 * When a visitor crosses over (Shift+Ctrl+F, FAUXLIVIA), a crossover skin
 * swaps the site's words for their alternates: titles, post and page bodies,
 * captions, category / album / collection names, menu labels, and the site's
 * title, tagline and description. A missing alternate leaves the original.
 * Slugs and URLs never change. (Sean's scope, PM rooms 12152, 12196, 12200;
 * design 12206, Muse PASS 12216.)
 *
 * KEPT OUT OF EVERYTHING ELSE BY CONSTRUCTION. Alternates live only in
 * snap_alternates and leave the server only through crossover.php. No feed,
 * Open Graph tag, federation object, sitemap, search result or export reads
 * this table; tests/other-side-alternates-regression.php fails if one starts.
 *
 * ONE REFERENCE FORMAT, used by the page hooks and the endpoint alike: a type
 * letter, the entity key, a dot, a field letter -- "p12.t" is post 12's title.
 * Neutral on purpose: view-source shows keys, never any alternate text.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

require_once __DIR__ . '/shortcode-vocabulary.php';

/** type letter => [entity type, [field letter => field name]] */
function snapsmack_alternate_types(): array
{
    return [
        's' => ['site',       ['t' => 'title', 'g' => 'tagline', 'd' => 'description']],
        'p' => ['post',       ['t' => 'title', 'b' => 'content']],
        'i' => ['image',      ['c' => 'caption']],
        'x' => ['asset',      ['c' => 'caption']],
        'c' => ['category',   ['n' => 'name']],
        'a' => ['album',      ['n' => 'name']],
        'l' => ['collection', ['n' => 'name']],
        'g' => ['page',       ['t' => 'title', 'b' => 'content']],
        'm' => ['menu',       ['l' => 'label']],
    ];
}

/** Body fields come back as rendered HTML; every other field as plain text. */
function snapsmack_alternate_is_body(string $field): bool
{
    return $field === 'content';
}

/** "p12.t" => ['post', '12', 'title'], or null for anything malformed. */
function snapsmack_alternate_ref_parse(string $ref): ?array
{
    if (strlen($ref) > 80 || preg_match('/^([spicalgmx])([a-z0-9_-]{1,64})\.([a-z])$/', $ref, $m) !== 1) return null;
    $types = snapsmack_alternate_types();
    [$type, $fields] = $types[$m[1]];
    if (!isset($fields[$m[3]])) return null;
    $key = $m[2];
    if ($type === 'site' && $key !== '0') return null;
    if (!in_array($type, ['site', 'menu'], true) && preg_match('/^[1-9][0-9]{0,9}$/', $key) !== 1) return null;
    return [$type, $key, $fields[$m[3]]];
}

/** The reference for an entity field, for core to hand a strict layout. */
function snapsmack_alternate_ref(string $type, string $key, string $field): string
{
    foreach (snapsmack_alternate_types() as $letter => [$t, $fields]) {
        if ($t !== $type) continue;
        $f = array_search($field, $fields, true);
        if ($f === false) return '';
        $ref = $letter . $key . '.' . $f;
        return snapsmack_alternate_ref_parse($ref) !== null ? $ref : '';
    }
    return '';
}

/**
 * Store an alternate. An owner's text is never overwritten by AI: a write
 * with source 'ai' onto an owner row is ignored. Empty text removes the row,
 * so the original shows again.
 */
function snapsmack_alternate_set(PDO $pdo, string $type, string $key, string $field, string $text, string $source = 'owner'): bool
{
    $source = $source === 'ai' ? 'ai' : 'owner';
    if (snapsmack_alternate_ref($type, $key, $field) === '') return false;
    $existing = $pdo->prepare('SELECT source FROM snap_alternates WHERE entity_type = ? AND entity_key = ? AND field = ?');
    $existing->execute([$type, $key, $field]);
    $was = $existing->fetchColumn();
    if ($source === 'ai' && $was === 'owner') return false;
    if (trim($text) === '') {
        $pdo->prepare('DELETE FROM snap_alternates WHERE entity_type = ? AND entity_key = ? AND field = ?')
            ->execute([$type, $key, $field]);
        return true;
    }
    $now = gmdate('Y-m-d H:i:s');
    if ($was === false) {
        $pdo->prepare('INSERT INTO snap_alternates (entity_type, entity_key, field, alt_text, source, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$type, $key, $field, $text, $source, $now]);
    } else {
        $pdo->prepare('UPDATE snap_alternates SET alt_text = ?, source = ?, updated_at = ? WHERE entity_type = ? AND entity_key = ? AND field = ?')
            ->execute([$text, $source, $now, $type, $key, $field]);
    }
    return true;
}

/**
 * Forget every alternate of an entity. Called wherever the entity itself is
 * deleted (Muse 12216 note 1): MySQL can reuse a freed id after a restart, and
 * an orphaned alternate would then attach itself to a new post. Never throws:
 * a delete must not fail because this table is missing on an older install.
 */
function snapsmack_alternates_forget(PDO $pdo, string $type, $key): void
{
    try {
        $pdo->prepare('DELETE FROM snap_alternates WHERE entity_type = ? AND entity_key = ?')
            ->execute([$type, (string)$key]);
    } catch (Throwable $e) {
    }
}

/** Every menu item id in the saved navigation, at any depth. */
function snapsmack_alternate_menu_ids(array $settings): array
{
    $ids = [];
    $walk = static function ($items) use (&$walk, &$ids): void {
        if (!is_array($items)) return;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            if (isset($item['id']) && is_scalar($item['id'])) $ids[(string)$item['id']] = true;
            $walk($item['children'] ?? []);
        }
    };
    $walk(json_decode((string)($settings['nav_menu_json'] ?? ''), true));
    return $ids;
}

/**
 * Is this entity publicly visible right now? (Muse 12216 note 3: every type
 * needs a rule.) Posts: published and not scheduled. Photographs: published
 * and not scheduled. Pages: active. Categories, albums, collections: exist.
 * Menu labels: the item is in the saved menu. Site fields: always public.
 */
function snapsmack_alternate_visible(PDO $pdo, string $type, string $key, array $settings): bool
{
    $sql = [
        'post'       => "SELECT 1 FROM snap_posts WHERE id = ? AND status = 'published' AND created_at <= NOW()",
        'image'      => "SELECT 1 FROM snap_images WHERE id = ? AND img_status = 'published' AND img_date <= NOW()",
        'page'       => 'SELECT 1 FROM snap_pages WHERE id = ? AND is_active = 1',
        'category'   => 'SELECT 1 FROM snap_categories WHERE id = ?',
        'album'      => 'SELECT 1 FROM snap_albums WHERE id = ?',
        'collection' => 'SELECT 1 FROM snap_collections WHERE id = ?',
    ];
    if ($type === 'asset') {
        $pattern = '\[img:0*' . (int)$key . '([|]|\])';
        $alias = snap_shortcode_names()['img'] ?? null;
        if ($alias !== null) {
            $pattern .= '|[{][{]' . $alias . ':0*' . (int)$key . '([|]|[}][}])';
        }
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM snap_assets WHERE id = ? AND (
                EXISTS (SELECT 1 FROM snap_posts WHERE status = 'published' AND created_at <= NOW() AND content REGEXP ?)
                OR EXISTS (SELECT 1 FROM snap_pages WHERE is_active = 1 AND content REGEXP ?)
                OR EXISTS (SELECT 1 FROM snap_alternates AS a JOIN snap_posts AS p
                    ON a.entity_type = 'post' AND a.entity_key = p.id
                    WHERE a.field = 'content' AND a.alt_text REGEXP ?
                    AND p.status = 'published' AND p.created_at <= NOW())
                OR EXISTS (SELECT 1 FROM snap_alternates AS a JOIN snap_pages AS g
                    ON a.entity_type = 'page' AND a.entity_key = g.id
                    WHERE a.field = 'content' AND a.alt_text REGEXP ? AND g.is_active = 1))");
            $stmt->execute([(int)$key, $pattern, $pattern, $pattern, $pattern]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
    if ($type === 'site') return true;
    if ($type === 'menu') return isset(snapsmack_alternate_menu_ids($settings)[$key]);
    if (!isset($sql[$type])) return false;
    try {
        $stmt = $pdo->prepare($sql[$type]);
        $stmt->execute([(int)$key]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * The alternates for a list of references: [ref => ['text' => …]] or
 * [ref => ['html' => …]] for body fields, rendered by $renderBody (the same
 * content pipeline as the normal body). References with no alternate, or
 * whose entity is not publicly visible, are simply absent -- the page keeps
 * its original there.
 */
function snapsmack_alternates_resolve(PDO $pdo, array $refs, array $settings, callable $renderBody,
                                     int $limit = 200, ?callable $renderExcerpt = null): array
{
    $wanted = [];
    foreach (array_slice(array_values(array_unique($refs)), 0, $limit) as $ref) {
        $parsed = is_string($ref) ? snapsmack_alternate_ref_parse($ref) : null;
        if ($parsed !== null) $wanted[$ref] = $parsed;
    }
    $out = [];
    if (!$wanted) return $out;
    $stmt = $pdo->prepare('SELECT alt_text FROM snap_alternates WHERE entity_type = ? AND entity_key = ? AND field = ?');
    $visible = [];
    foreach ($wanted as $ref => [$type, $key, $field]) {
        try {
            $stmt->execute([$type, $key, $field]);
            $text = $stmt->fetchColumn();
        } catch (Throwable $e) {
            return [];
        }
        if (!is_string($text) || trim($text) === '') continue;
        $vkey = $type . ':' . $key;
        if (!isset($visible[$vkey])) $visible[$vkey] = snapsmack_alternate_visible($pdo, $type, $key, $settings);
        if (!$visible[$vkey]) continue;
        $out[$ref] = snapsmack_alternate_is_body($field)
            ? ['html' => (string)$renderBody($text)]
            : ['text' => trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5))];
        if ($renderExcerpt !== null && $type === 'post' && snapsmack_alternate_is_body($field)) {
            $out[$ref]['excerpt'] = (string)$renderExcerpt($text);
        }
    }
    return $out;
}

// --- ticket D: the owner's admin -------------------------------------------------
// The ONLY other readers and writers of alternate text: the THE OTHER SIDE
// admin screen (smack-other-side.php) and the long-form post editor. Both are
// authenticated admin pages; no public surface ever calls these.

/** Every stored alternate, [ref => ['text' => …, 'source' => 'owner'|'ai']]. */
function snapsmack_alternates_all(PDO $pdo): array
{
    $out = [];
    try {
        $rows = $pdo->query('SELECT entity_type, entity_key, field, alt_text, source FROM snap_alternates')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    foreach ($rows as $row) {
        $ref = snapsmack_alternate_ref((string)$row['entity_type'], (string)$row['entity_key'], (string)$row['field']);
        if ($ref !== '') $out[$ref] = ['text' => (string)$row['alt_text'], 'source' => (string)$row['source']];
    }
    return $out;
}

/**
 * Save an owner's form, [ref => text]. Only a field whose text CHANGED is
 * written, so re-saving a page full of AI alternates leaves them AI (an
 * owner's later "regenerate" can still replace them); an edited one becomes
 * the owner's and AI never overwrites it again. Empty text removes the
 * alternate. Malformed references are ignored. Returns how many changed.
 */
function snapsmack_alternates_save_form(PDO $pdo, array $input): int
{
    $existing = snapsmack_alternates_all($pdo);
    $changed = 0;
    foreach ($input as $ref => $text) {
        if (!is_string($ref) || !is_string($text)) continue;
        $parsed = snapsmack_alternate_ref_parse($ref);
        if ($parsed === null) continue;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (trim($text) === trim((string)($existing[$ref]['text'] ?? ''))) continue;
        [$type, $key, $field] = $parsed;
        if (snapsmack_alternate_set($pdo, $type, $key, $field, $text, 'owner')) $changed++;
    }
    return $changed;
}

/**
 * The long-form post editor's THE OTHER SIDE box: the alternate title and body
 * for one post. Only fields that were actually submitted are considered, so a
 * save from a skin that shows no box (the fields are absent) never touches
 * the post's alternates. The body goes through $toHtml, the same converter
 * the editor applies to the post's own text (smack_autop_long), so it is
 * stored and rendered exactly as a post body is. Returns how many changed.
 */
function snapsmack_post_alternates_save(PDO $pdo, int $postId, array $request, callable $toHtml): int
{
    if ($postId <= 0) return 0;
    $input = [];
    if (array_key_exists('alt_post_title', $request) && is_string($request['alt_post_title'])) {
        $input['p' . $postId . '.t'] = $request['alt_post_title'];
    }
    if (array_key_exists('alt_post_body', $request) && is_string($request['alt_post_body'])) {
        $body = $request['alt_post_body'];
        $input['p' . $postId . '.b'] = trim($body) === '' ? '' : (string)$toHtml($body);
    }
    return $input ? snapsmack_alternates_save_form($pdo, $input) : 0;
}

/** The site prompt, or the default for a new site or a cleared prompt. */
function snapsmack_crossover_rewrite_prompt(array $settings): string
{
    $prompt = trim((string)($settings['crossover_rewrite_prompt'] ?? ''));
    $former_default = "Rewrite this post's title and text as the polished Other Side version: proper capitalization, punctuation, apostrophes and grammar, same meaning and tone otherwise. Keep every link, photo and smackcode exactly as is.";
    return $prompt !== '' && $prompt !== $former_default ? $prompt
        : "Rewrite this post's title and text as the clean Other Side version. Remove all profanity and crude language, replacing it with clean wording that keeps the same meaning, humour and tone. Fix capitalization, punctuation, apostrophes and grammar. Keep every link, photo, smackcode, name and URL exactly as is.";
}

/** The active skin's manifest, for the admin's crossover gate. */
function snapsmack_crossover_active_manifest(array $settings, string $root): array
{
    $slug = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($settings['active_skin'] ?? '')));
    if ($slug === '' || !is_file($root . '/skins/' . $slug . '/manifest.json')) return [];
    require_once __DIR__ . '/skin-manifest.php';
    $m = snapsmack_load_manifest($root . '/skins/' . $slug . '/manifest.json');
    return is_array($m) ? $m : [];
}

/**
 * Decode a Gemini draft, allowing a Markdown fence or surrounding prose.
 * Keep the JSON parser responsible for escapes and field types.
 */
function snapsmack_crossover_decode_draft(string $text): ?array
{
    $is_draft = static fn(mixed $value): bool =>
        is_array($value) && is_string($value['title'] ?? null) && is_string($value['body'] ?? null);

    $draft = json_decode(trim($text), true);
    if (json_last_error() === JSON_ERROR_NONE) {
        return $is_draft($draft) ? $draft : null;
    }

    // Treat balanced containers as a unit, so a draft inside an array cannot
    // be mistaken for the requested top-level object. JSON validation follows.
    $container_pattern = <<<'PATTERN'
~
    (?<container> \{ (?&elements) \} | \[ (?&elements) \] )
    (?(DEFINE)
        (?<elements> (?: [^{}\[\]"]++ | "(?:[^"\\]++|\\.)*+" | (?&container) )*+ )
    )
~sx
PATTERN;
    if (preg_match_all($container_pattern, $text, $objects) === false) {
        return null;
    }

    $draft = null;
    foreach ($objects[0] as $object) {
        $decoded = json_decode($object, true);
        if (!$is_draft($decoded)) {
            continue;
        }
        if ($draft !== null) {
            return null;
        }
        $draft = $decoded;
    }
    return $draft;
}

/** Does this skin's manifest declare THE OTHER SIDE crossover? */
function snapsmack_crossover_enabled(array $manifest): bool
{
    return ($manifest['crossover'] ?? false) === true;
}

/** The public switch is independent of the owner's ability to edit alternates. */
function snapsmack_crossover_public_manifest(array $manifest, array $settings): array
{
    if (($settings['crossover_disabled'] ?? '0') !== '1' || !snapsmack_crossover_enabled($manifest)) return $manifest;
    $manifest['crossover'] = false;
    foreach (['require_scripts', 'require_styles'] as $key) {
        $manifest[$key] = array_values(array_diff($manifest[$key] ?? [],
            ['smack-crossover', 'smack-other-side', 'smack-crossover:css', 'smack-other-side:css']));
    }
    return $manifest;
}

// --- ticket B: the page hooks ----------------------------------------------------
// Core works out every reference; a strict layout only prints them as
// data-ref="…". Nothing is added for a skin that does not declare crossover,
// so no other skin's markup changes.

/** The site's title, tagline and description references, or [] off-crossover. */
function snapsmack_crossover_site_refs(array $manifest): array
{
    if (!snapsmack_crossover_enabled($manifest)) return [];
    return ['title' => 's0.t', 'tagline' => 's0.g', 'description' => 's0.d'];
}

/** Menu items with a 'ref' for their label, at any depth. */
function snapsmack_crossover_tag_navigation(array $items): array
{
    foreach ($items as &$item) {
        if (!is_array($item)) continue;
        $id = is_scalar($item['id'] ?? null) ? strtolower((string)$item['id']) : '';
        $ref = $id !== '' ? snapsmack_alternate_ref('menu', $id, 'label') : '';
        if ($ref !== '') $item['ref'] = $ref;
        if (is_array($item['children'] ?? null)) $item['children'] = snapsmack_crossover_tag_navigation($item['children']);
    }
    unset($item);
    return $items;
}

/**
 * Category and album items with a 'ref' for their name: the reference the
 * sidebar lists already carry (skin-view-model.php, 1015D), given to the
 * post meta too, so a crossover page swaps every category and album label it
 * prints and not only the sidebar's (Sean, 9 Dec: raw names on the Other Side).
 */
function snapsmack_crossover_tag_taxonomy(array $meta): array
{
    foreach (['categories' => 'category', 'albums' => 'album'] as $list => $type) {
        if (!is_array($meta[$list] ?? null)) continue;
        foreach ($meta[$list] as &$item) {
            if (!is_array($item) || empty($item['id'])) continue;
            $ref = snapsmack_alternate_ref($type, (string)(int)$item['id'], 'name');
            if ($ref !== '') $item['ref'] = $ref;
        }
        unset($item);
    }
    return $meta;
}

/**
 * Add the references a SMACKTALK page needs: each listed post's title, the
 * single post's title and body, a static page's title and body, and the menu
 * labels -- as 'xref' / 'ref' keys the layout prints. Off-crossover the
 * response comes back untouched.
 */
function snapsmack_crossover_annotate_response(array $manifest, array $response): array
{
    if (!snapsmack_crossover_enabled($manifest)) return $response;
    $refs = static function (string $type, $id): array {
        $key = (string)(int)$id;
        return ['title' => snapsmack_alternate_ref($type, $key, 'title'), 'body' => snapsmack_alternate_ref($type, $key, 'content')];
    };
    if (is_array($response['posts'] ?? null)) {
        foreach ($response['posts'] as &$post) {
            if (is_array($post) && !empty($post['id'])) $post['xref'] = $refs('post', $post['id']);
            if (is_array($post) && is_array($post['meta'] ?? null)) $post['meta'] = snapsmack_crossover_tag_taxonomy($post['meta']);
        }
        unset($post);
    }
    if (is_array($response['post'] ?? null) && !empty($response['post']['id'])) {
        $response['post']['xref'] = $refs('post', $response['post']['id']);
    }
    if (is_array($response['post_meta'] ?? null)) {
        $response['post_meta'] = snapsmack_crossover_tag_taxonomy($response['post_meta']);
    }
    foreach (['previous', 'next'] as $side) {
        if (is_array($response[$side] ?? null) && !empty($response[$side]['id'])) {
            $response[$side]['xref'] = $refs('post', $response[$side]['id']);
        }
    }
    if (is_array($response['item'] ?? null) && !empty($response['item']['id'])) {
        $id = $response['item']['id'];
        switch ($response['kind'] ?? '') {
            case 'page':
                $response['item']['xref'] = $refs('page', $id);
                break;
            case 'post':
                $response['item']['xref'] = $refs('post', $id);
                break;
            case 'photo':
                $response['item']['xref'] = ['body' => snapsmack_alternate_ref('image', (string)(int)$id, 'caption')];
                break;
        }
    }
    if (is_array($response['navigation'] ?? null)) {
        $response['navigation'] = snapsmack_crossover_tag_navigation($response['navigation']);
    }
    return $response;
}
// ===== SNAPSMACK EOF =====
