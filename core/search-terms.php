<?php
/**
 * SNAPSMACK - one search rule for every visitor search (SS-1031)
 *
 * There were three copies of the search rule and they disagreed:
 *   - archive.php split the query into words and ANDed them;
 *   - PublicRepository::archivePhotographs() did the same, capped at eight
 *     words and dropping a leading #;
 *   - PublicRepository::search() (the ?q= search page) took the WHOLE query as
 *     one phrase, so "steel patina" found nothing on foundtextures.ca when
 *     STEEL was in a post's title and PATINA in its description -- though each
 *     word alone found it.
 * They also covered different fields (only search() read alt text), and none
 * treated % or _ literally, so a search for "100%" or "a_b" matched almost
 * anything.
 *
 * THE RULE, for every caller:
 *   - the query is split on whitespace into at most eight words; a leading #
 *     on a word is dropped (a hashtag is its tag), and an empty word is skipped;
 *   - EVERY word must match SOMEWHERE, in any order: for a photograph its
 *     title, description, alt text, a tag slug, a tag's colour family (whole
 *     word, so "blue" finds #1e3a8a-tagged photographs), an album name or a
 *     category name; for a post its title, description or content;
 *   - each word is matched literally: % and _ are ordinary characters.
 *
 * NOT SEARCHED, ON PURPOSE: collection captions. They live in their own table
 * and no search path has ever read them; adding them would widen what search
 * finds, which is an owner's decision, not a side effect of making the paths
 * agree. Recorded here so the gap is a stated rule, not an accident.
 *
 * Tags, albums and categories use per-word EXISTS subqueries, not one shared
 * join, so a word satisfied only by tag A and another only by tag B still AND
 * correctly -- one joined tag row cannot carry two different tags.
 */

/** The words of a visitor's query, as the rule above defines them. */
function snapsmack_search_terms(string $query): array
{
    $terms = [];
    foreach (preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
        $word = ltrim($word, '#');
        if ($word === '') continue;
        $terms[] = $word;
        if (count($terms) === 8) break;
    }
    return $terms;
}

/** A LIKE pattern that matches $text literally anywhere, for ESCAPE '!'. */
function snapsmack_search_like(string $text): string
{
    return '%' . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

/**
 * One word's condition on a photograph aliased $i. Appends its parameters.
 * The subquery aliases are prefixed so the clause can be repeated per word.
 */
function snapsmack_search_photo_clause(string $i, string $term, array &$params): string
{
    $like = snapsmack_search_like($term);
    $lower = strtolower($term);
    $params[] = $like;                              // title
    $params[] = $like;                              // description
    $params[] = $like;                              // alt text
    $params[] = snapsmack_search_like($lower);      // tag slug
    $params[] = $lower;                             // colour family, whole word
    $params[] = $like;                              // album name
    $params[] = $like;                              // category name
    return "({$i}.img_title LIKE ? ESCAPE '!' OR {$i}.img_description LIKE ? ESCAPE '!' OR {$i}.img_alt LIKE ? ESCAPE '!'"
        . " OR EXISTS (SELECT 1 FROM snap_image_tags _sit JOIN snap_tags _st ON _st.id = _sit.tag_id"
        . " WHERE _sit.image_id = {$i}.id AND (_st.slug LIKE ? ESCAPE '!' OR _st.color_family = ?))"
        . " OR EXISTS (SELECT 1 FROM snap_image_album_map _sam JOIN snap_albums _sa ON _sa.id = _sam.album_id"
        . " WHERE _sam.image_id = {$i}.id AND _sa.album_name LIKE ? ESCAPE '!')"
        . " OR EXISTS (SELECT 1 FROM snap_image_cat_map _scm JOIN snap_categories _sca ON _sca.id = _scm.cat_id"
        . " WHERE _scm.image_id = {$i}.id AND _sca.cat_name LIKE ? ESCAPE '!'))";
}

/**
 * The photograph conditions for a whole query, one per word, for a caller that
 * ANDs them into its own WHERE (archive.php, PublicRepository::archivePhotographs).
 *
 *   ''            no search: [] -- the caller filters nothing, as before.
 *   words         one clause per word.
 *   no words left a query that was typed but held nothing searchable (only
 *                 "#", say): ['1 = 0'], so it FINDS NOTHING. Muse, room 20252:
 *                 adding no clause there returned every published photograph,
 *                 past the hidden-category exclusion too.
 */
function snapsmack_search_photo_clauses(string $i, string $query, array &$params): array
{
    if (trim($query) === '') return [];
    $terms = snapsmack_search_terms($query);
    if ($terms === []) return ['1 = 0'];
    $clauses = [];
    foreach ($terms as $term) $clauses[] = snapsmack_search_photo_clause($i, $term, $params);
    return $clauses;
}

/** One word's condition on a post. Appends its parameters. */
function snapsmack_search_post_clause(string $term, array &$params): string
{
    $like = snapsmack_search_like($term);
    array_push($params, $like, $like, $like);
    return "(title LIKE ? ESCAPE '!' OR description LIKE ? ESCAPE '!' OR content LIKE ? ESCAPE '!')";
}
// ===== SNAPSMACK EOF =====
