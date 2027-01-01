<?php
declare(strict_types=1);

/**
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be: // ===== SNAPSMACK EOF =====
 *
 * SNAPSMACK - Forum post bodies, with images where the author put them.
 *
 * A forum post could carry up to eight images and had no way to say where any
 * of them belonged. The body was rendered as nl2br(htmlspecialchars($body))
 * and every picture was stacked underneath it, in upload order. (The nl2br is
 * gone now -- see snapsmack_forum_post_body below for why it doubled every
 * newline -- but the escaping is unchanged.) Fine for "here
 * is what I see". Useless for three steps with a picture after each one, which
 * is most of what a support board is for.
 *
 * WHAT THIS DELIBERATELY DOES NOT DO. It does not accept HTML, and it does not
 * accept a URL. Both would let a post reach off this server: a remote <img>
 * hands the IP of everyone who reads the thread to whoever hosts it, and can
 * be swapped for something else after a moderator has read the post. The forum
 * API already refuses that at the other end -- it re-encodes every upload,
 * discards EXIF, and serves the result from its own uploads directory.
 *
 * So an author places an image they have ALREADY attached, by its number:
 *
 *     Here is the setting.
 *     [img:1]
 *     And here is what it does.
 *     [img:2]
 *
 * Attachments are numbered from 1 in the order the API returns them, which is
 * upload order and stable. A number with no attachment behind it is left as
 * the author typed it rather than silently vanishing -- a post that says
 * [img:4] when three images are attached is a mistake worth seeing. Images the
 * body never names still appear below the text exactly as they always have, so
 * nobody who ignores this loses anything.
 */

if (!function_exists('snapsmack_forum_inline_image_numbers')) {
    /**
     * The 1-based attachment numbers this body places inline, in order of
     * first appearance. Used by a caller to work out which attachments are
     * left over and still belong under the post.
     *
     * @return int[]
     */
    function snapsmack_forum_inline_image_numbers(string $body): array
    {
        if (preg_match_all('/\[img:(\d{1,2})\]/', $body, $m) < 1) return [];
        $seen = [];
        foreach ($m[1] as $digits) {
            $n = (int)$digits;
            if ($n >= 1 && !in_array($n, $seen, true)) $seen[] = $n;
        }
        return $seen;
    }
}

if (!function_exists('snapsmack_forum_post_body')) {
    /**
     * Render one post body as safe HTML, with its placed images in place.
     *
     * The body is escaped FIRST and the placeholders are substituted into the
     * escaped text, so nothing an author types can become markup. The only
     * HTML this function emits is the figure it builds itself from an
     * attachment the API already validated.
     *
     * NEWLINES ARE NOT TOUCHED, and that is a change. This used to wrap the
     * escaped text in nl2br(). Both screens that show a post body set
     * white-space: pre-wrap on the element around it -- .forum-post__body in
     * assets/css/admin-theme-geometry-master.css and .scf-post__body in
     * smack-central/sc-forum.php -- and pre-wrap already honours the newline.
     * So every newline was rendered TWICE: once by the CSS, once by the <br>.
     *
     * Measured in a browser at a 760px column, with the production rule read
     * out of the stylesheet: a body of 6 source lines rendered as 12 line
     * boxes. With nl2br gone it renders as 6. That doubling is what a reader
     * sees as a blank line after every wrapped line, which made a hard-wrapped
     * post look like one-line paragraphs with gaps between them.
     *
     * It also means the fix reaches the posts that are already on the board.
     * Nothing has to be edited; they render correctly the moment this ships.
     *
     * @param array $attachments The post's attachments as the API returns
     *                           them: a list of ['url' => ..., 'alt' => ...].
     */
    function snapsmack_forum_post_body(string $body, array $attachments): string
    {
        $attachments = array_values($attachments);
        $escaped = htmlspecialchars($body, ENT_QUOTES, 'UTF-8');

        return (string)preg_replace_callback(
            '/\[img:(\d{1,2})\]/',
            static function (array $m) use ($attachments): string {
                $n = (int)$m[1];
                $att = $attachments[$n - 1] ?? null;
                // No such attachment: leave the author's text alone. A silent
                // disappearance is how someone ends up swearing the image was
                // there when they posted it.
                if ($n < 1 || !is_array($att) || ($att['url'] ?? '') === '') return $m[0];

                $url = htmlspecialchars((string)$att['url'], ENT_QUOTES, 'UTF-8');
                $alt = htmlspecialchars((string)($att['alt'] ?? ''), ENT_QUOTES, 'UTF-8');
                return '<a href="' . $url . '" target="_blank" rel="noopener"'
                     . ' class="forum-post__inline-image">'
                     . '<img src="' . $url . '" alt="' . $alt . '" loading="lazy">'
                     . '</a>';
            },
            $escaped
        );
    }
}

if (!function_exists('snapsmack_forum_trailing_attachments')) {
    /**
     * The attachments that belong under the post: everything the body did not
     * place itself. A post that places none keeps the old behaviour exactly.
     */
    function snapsmack_forum_trailing_attachments(string $body, array $attachments): array
    {
        $placed = snapsmack_forum_inline_image_numbers($body);
        if ($placed === []) return array_values($attachments);
        $out = [];
        foreach (array_values($attachments) as $i => $att) {
            if (!in_array($i + 1, $placed, true)) $out[] = $att;
        }
        return $out;
    }
}

if (!function_exists('snapsmack_forum_normalize_search_response')) {
    /**
     * Normalise the forum-server search payload into unified rows + pagination flag.
     *
     * The forum API returns separate `threads` and `replies` arrays plus
     * `per_page` (default 20) without a `has_more` boolean. Reply rows carry
     * `title = null` alongside `thread_id` and `thread_title`.
     *
     * @return array{results: array<int, array<string, mixed>>, has_more: bool}
     */
    function snapsmack_forum_normalize_search_response(array $api_data): array
    {
        $threads = is_array($api_data['threads'] ?? null) ? $api_data['threads'] : [];
        $replies = is_array($api_data['replies'] ?? null) ? $api_data['replies'] : [];
        $raw     = is_array($api_data['results'] ?? null) ? $api_data['results'] : array_merge($threads, $replies);

        $per_page = max(1, (int)($api_data['per_page'] ?? 20));
        $has_more = !empty($api_data['has_more'])
            || count($threads) >= $per_page
            || count($replies) >= $per_page;

        $results = [];
        foreach ($raw as $r) {
            if (!is_array($r)) continue;
            $is_reply = (($r['result_type'] ?? '') === 'reply')
                || (!empty($r['thread_id']) && empty($r['title']));
            $results[] = [
                'thread_id'    => (int)($r['thread_id'] ?? $r['id'] ?? 0),
                'title'        => (string)($r['title'] ?? $r['thread_title'] ?? 'Untitled'),
                'is_reply'     => $is_reply,
                'board'        => (string)($r['category_name'] ?? $r['board_name'] ?? $r['category'] ?? ''),
                'date_raw'     => (string)($r['last_reply_at'] ?? $r['updated_at'] ?? $r['created_at'] ?? ''),
                'display_name' => (string)($r['display_name'] ?? ''),
                'excerpt'      => (string)($r['excerpt'] ?? ''),
            ];
        }

        return ['results' => $results, 'has_more' => $has_more];
    }
}

// ===== SNAPSMACK EOF =====
