<?php
/**
 * SNAPSMACK - Blogroll groups and their order (SS-1800)
 *
 * PEERS FIRST, THE OWNER'S OWN FLEET LAST. Sean, 5 December 2026:
 * "alphabetical is fine for blogroll but the fleet blogs should go at the
 * bottom. featuring your own fleet is incidental to promoting peers. don't
 * be greedy."
 *
 * Why this is one function: the request never held because the order lived in
 * three places and two of them lost it.
 *   - July (ed8e0a09, blogroll.php): own sections pinned last BY NAME --
 *     'my blogs', 'my sites', 'the network' -- everything else A to Z. Worked,
 *     on legacy skins.
 *   - September: strict skins stopped using blogroll.php. core/public-
 *     controller.php had no section order, and core/smacktalk-public-
 *     controller.php (1 Oct, STANLEY and ALFRED) copied the grouping with no
 *     order at all.
 *   - 6 November (230bd643): the photoblog controller moved a group last only
 *     when its name equalled blogroll_my_blogs_cat, which is blank on any site
 *     a hub has not taught; the SMACKTALK builder was not touched.
 * Both controllers now call this, so the rule cannot be dropped from one.
 *
 * The grouping below is MOVED unchanged from the two builders, which were
 * identical: http(s) URLs only, one entry per URL, a "Hub:" prefix stripped,
 * a blank or domain-shaped category shown as THE NETWORK. The order is July's
 * (strcasecmp, own groups after the rest) with November's configured name
 * added as a second way to recognise the owner's group.
 *
 * @param array<int,array<string,mixed>> $rows     SnapPublicRepository::blogrollPeers()
 * @param array<string,mixed>            $settings site settings
 * @return array<int,array{label:string,items:array,is_own:bool}>
 */
function snapsmack_blogroll_groups(array $rows, array $settings): array
{
    require_once __DIR__ . '/site-list.php';
    // July's names, blogroll.php:208 at ed8e0a09.
    $ownNames = ['my blogs', 'my sites', 'the network'];
    // November's configured name, matched on the STORED name before the
    // THE NETWORK rewrite (see 230bd643).
    $ownCat = strtolower(trim((string)($settings['blogroll_my_blogs_cat'] ?? '')));

    $groups = [];
    $own = [];
    $seen = [];
    foreach ($rows as $row) {
        $url = trim((string)($row['peer_url'] ?? ''));
        if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) continue;
        $key = snap_site_list_address(rtrim($url, '/'));
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $rawCategory = trim((string)($row['cat_name'] ?? ''));
        $category = preg_replace('/^Hub:\s*/i', '', $rawCategory);
        if ($category === '' || preg_match('/^[a-z0-9.-]+\.[a-z]{2,}(?::\d+)?$/i', $category)) $category = 'THE NETWORK';
        if (($ownCat !== '' && strtolower($rawCategory) === $ownCat)
            || in_array(strtolower(trim($category)), $ownNames, true)) {
            $own[$category] = true;
        }
        $groups[$category][] = [
            'name' => trim((string)($row['peer_name'] ?? '')) ?: $url,
            'url' => $url,
            'description' => trim((string)($row['peer_desc'] ?? '')),
        ];
    }

    uksort($groups, static function ($a, $b) use ($own): int {
        $aOwn = isset($own[$a]) ? 1 : 0;
        $bOwn = isset($own[$b]) ? 1 : 0;
        if ($aOwn !== $bOwn) return $aOwn - $bOwn;
        return strcasecmp((string)$a, (string)$b);
    });

    $out = [];
    foreach ($groups as $label => $items) {
        $out[] = ['label' => (string)$label, 'items' => $items, 'is_own' => isset($own[$label])];
    }
    return $out;
}
// ===== SNAPSMACK EOF =====
