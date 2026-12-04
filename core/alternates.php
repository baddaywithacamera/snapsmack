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

/** type letter => [entity type, [field letter => field name]] */
function snapsmack_alternate_types(): array
{
    return [
        's' => ['site',       ['t' => 'title', 'g' => 'tagline', 'd' => 'description']],
        'p' => ['post',       ['t' => 'title', 'b' => 'content']],
        'i' => ['image',      ['c' => 'caption']],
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
    if (strlen($ref) > 80 || preg_match('/^([spicalgm])([a-z0-9_-]{1,64})\.([a-z])$/', $ref, $m) !== 1) return null;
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
function snapsmack_alternates_resolve(PDO $pdo, array $refs, array $settings, callable $renderBody, int $limit = 200): array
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
        $vkey = $type . ':' . $key;
        if (!isset($visible[$vkey])) $visible[$vkey] = snapsmack_alternate_visible($pdo, $type, $key, $settings);
        if (!$visible[$vkey]) continue;
        try {
            $stmt->execute([$type, $key, $field]);
            $text = $stmt->fetchColumn();
        } catch (Throwable $e) {
            return [];
        }
        if (!is_string($text) || trim($text) === '') continue;
        $out[$ref] = snapsmack_alternate_is_body($field)
            ? ['html' => (string)$renderBody($text)]
            : ['text' => trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5))];
    }
    return $out;
}

/** Does this skin's manifest declare THE OTHER SIDE crossover? */
function snapsmack_crossover_enabled(array $manifest): bool
{
    return ($manifest['crossover'] ?? false) === true;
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
        }
        unset($post);
    }
    if (is_array($response['post'] ?? null) && !empty($response['post']['id'])) {
        $response['post']['xref'] = $refs('post', $response['post']['id']);
    }
    if (($response['kind'] ?? '') === 'page' && is_array($response['item'] ?? null) && !empty($response['item']['id'])) {
        $response['item']['xref'] = $refs('page', $response['item']['id']);
    }
    if (is_array($response['navigation'] ?? null)) {
        $response['navigation'] = snapsmack_crossover_tag_navigation($response['navigation']);
    }
    return $response;
}
// ===== SNAPSMACK EOF =====
