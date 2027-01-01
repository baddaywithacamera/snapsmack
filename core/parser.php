<?php
/**
 * SNAPSMACK - Content Parser and Asset Router
 *
 * Parses shortcodes in content and converts them to rich HTML.
 *
 * Supported shortcodes:
 *   [img:ID|size|align]              — inline image from media library or posts
 *   [columns=N] ... [col] ... [/columns] — multi-column grid layout
 *   [dropcap]X[/dropcap]            — decorative first-letter dropcap
 *   [spacer:N]                       — vertical gap (1–100 pixels)
 *   [post_count]                     — total published images
 *   [site_name]                      — site name from settings
 *   [site_url]                       — site URL from settings
 *   [current_year]                   — four-digit current year
 *   [years_since year="" month="" day=""] — years elapsed since a date
 *   [random_image]                   — renders a random published image
 *   [latest_image]                   — renders the most recent published image
 *   [archive_link]                   — anchor to archive (blank if disabled)
 *   [gallery_link]                   — anchor to floating gallery (blank if disabled)
 *   [newest_post]                    — date of most recent post
 *   [oldest_post]                    — date of first post
 *   [embed:key]                      — named HTML embed from Smack Your Scripts Up!
 *   Bare YouTube URLs                — privacy-enhanced inline video player
 *   [fedi_handle]                    — blog's own fediverse @handle as a follow link (blank if federation off)
 *   [pc_prompt which="next|current" field="prompt|tag|drop|open|close|friday" format="" empty=""]
 *                                    — live PHOTO CHALLENGE schedule read from the prompt queue
 *   [game_scores]                    — current and historical game leaderboards
 *
 * SMACKONEOUT + SMACKTALK only (not carousel/GRAMOFSMACK):
 *   [lede]text[/lede]                — large grey introductory paragraph
 *   [callout]text[/callout]          — red left-border info/warning box
 *   [kicker]text[/kicker]            — small uppercase label above a heading
 *   [dict word="" phon="" pos=""]def[/dict] — full-width dictionary interstitial
 *   [list bullet="check|arrow"]a|b|c[/list] — styled list, pipe-separated items
 *   [btn href="" style="primary|secondary"]label[/btn] — call-to-action button
 *   [card-grid cols="N" canvas="light|dark"]...[card label="" title="" tagline=""]...[/card]...[/card-grid]
 *   [accent-grid cols="N"]...[accent-card title=""]...[/accent-card]...[/accent-grid]
 *   [feature-box title=""]item one|item two|item three[/feature-box]
 *   [bio img="" name="" role=""]text[/bio] — portrait + bio copy
 *   [snapsmack_contact] — contact form (rendered by core/contact-form.php,
 *                         submitted by ss-engine-contact.js → process-contact.php)
 *   [pocket_album album="N" src="" limit="N"]
 *                       — one album's photographs as a grid (SS-1575). src
 *                         names another SnapSmack site; omitted means this
 *                         site's own album. limit is an author's subset, not
 *                         a cap: left out, the whole album renders.
 *
 * Auto-paragraph: double newlines (\n\n) become <p> tags automatically.
 * Single newlines within a paragraph become <br>.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

// ALT sanitize/escape helpers. Required here so snap_alt_attr() is available to
// every render entry point that loads the parser (archive, index, page,
// collection, …) without each one re-declaring the include.
require_once __DIR__ . '/alt-text.php';
require_once __DIR__ . '/shortcode-vocabulary.php';


class SnapSmack {
    private $pdo;
    private $config = [];
    private bool $preferPostPhotoDerivative = false;

    public function __construct(
        $pdo,
        private bool $adminPreview = false,
        private ?array $previewMosaic = null,
        bool $preferPostPhotoDerivative = false
    ) {
        $this->pdo = $pdo;
        $this->preferPostPhotoDerivative = $preferPostPhotoDerivative;
        $this->loadConfig();
    }

    // --- CONFIGURATION LOADER ---
    // Load site settings from the database into a config array.
    // Fails silently if the table is unavailable.
    private function loadConfig() {
        try {
            $stmt = $this->pdo->query("SELECT setting_key, setting_val FROM snap_settings");
            $this->config = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            $this->config = [];
        }
    }

    // =========================================================================
    //  PUBLIC API
    // =========================================================================

    /**
     * Main content parser — runs the full pipeline on raw textarea content.
     *
     * Pipeline order:
     *   1. Columns (extract and protect column blocks first)
     *   2. Auto-paragraph (wrap plain text in <p> tags)
     *   3. Dropcap shortcodes
     *   4. Image shortcodes
     */
    public function parseContent($content) {
        if (empty($content)) return "";
        $content = snap_normalize_greycodes($content);

        // --- PHASE 1: PULLQUOTES + COLUMNS ---
        // Pullquotes become real block-level HTML before columns and paragraph
        // wrapping, including when authored inside a column cell.
        $content = $this->parsePullquotes($content);

        // Extract column blocks before auto-paragraph so the [columns] wrapper
        // doesn't get wrapped in <p> tags. Column INNER content gets its own
        // auto-paragraph pass.
        $content = $this->parseColumns($content);

        // --- PHASE 1b: LAYOUT SHORTCODES ---
        // Must run before autoParagraph to avoid <p><div> nesting issues.
        // SMACKONEOUT + SMACKTALK only — parser methods exist on all installs
        // but these shortcodes only appear in non-carousel content.
        $content = $this->parseCardGrids($content);
        $content = $this->parseAccentGrids($content);
        $content = $this->parseFeatureBoxes($content);
        $content = $this->parseBios($content);

        // --- PHASE 2: AUTO-PARAGRAPH ---
        // Convert double newlines to <p> tags for any remaining top-level text.
        $content = $this->autoParagraph($content);

        // WordPress migrations commonly leave a YouTube URL on its own line.
        // Convert only standalone URLs; ordinary links in prose stay links.
        $content = $this->parseYouTubeEmbeds($content);

        // --- PHASE 3: DROPCAP ---
        $content = $this->parseDropcap($content);

        // --- PHASE 4: IMAGE SHORTCODES ---
        $content = $this->parseImages($content);

        // --- PHASE 5: DATA SHORTCODES ---
        // Simple value shortcodes ([post_count], [site_name], etc.)
        $content = $this->parseDataShortcodes($content);

        // --- PHASE 6: SPACER SHORTCODES ---
        $content = $this->parseSpacers($content);

        // --- PHASE 6c: PROSE SHORTCODES ---
        // Run after autoParagraph — inline/block replacements that don't
        // conflict with <p> wrapping.
        $content = $this->parseLede($content);
        $content = $this->parseCallout($content);
        $content = $this->parseKicker($content);
        $content = $this->parseDictPull($content);
        $content = $this->parseSnapList($content);
        $content = $this->parseSnapBtn($content);

        // --- PHASE 7: BLOCK NESTING CLEANUP ---
        // When [img:] shortcodes sit inside the same <p> as text (either from
        // old saves or same-line authoring), Phase 2 wraps everything in <p>
        // and Phase 4 converts the shortcode to a <div>, creating invalid
        // <p><div>...</div>text</p>. Split the div out and re-wrap leftovers.
        $content = $this->cleanBlockNesting($content);

        // --- PHASE 8: MOSAIC SHORTCODES ---
        // [mosaic:ID] shortcodes expand to data-attribute divs rendered by
        // ss-engine-mosaic.js. Runs after block-nesting cleanup so the <div>
        // it emits is already outside any wrapping <p>.
        $content = $this->parseMosaics($content);

        // --- PHASE 9: CONTACT FORM ---
        // [snapsmack_contact] expands to the contact form markup. Runs last,
        // after block-nesting cleanup, so the emitted <form> block is already
        // outside any wrapping <p> — same reason parseMosaics runs here.
        $content = $this->parseContactForm($content);

        // --- PHASE 10: DISCOVERY FEED ---
        // [photoblogs_feed] → the photoblogs.fyi square-thumb grid. Block-level,
        // so it runs after block-nesting cleanup like the contact form / mosaics.
        $content = $this->parseFeed($content);

        // --- PHASE 10B: POCKET ALBUM ---
        // [pocket_album album="N" src="https://other-site"] -> a grid of one
        // album's photographs, this site's own or another SnapSmack site's.
        // Block-level, so it runs here with the feed and the contact form.
        $content = $this->parsePocketAlbum($content);

        // --- PHASE 11: PHOTOBLOG DIRECTORY ---
        // Body-only output: the CMS page and active skin own all page chrome.
        $content = $this->parsePhotoblogsDirectory($content);

        // --- PHASE 12: PHOTO-CHALLENGE BOARD ([board]) ---
        // Same block-level treatment as the feed/directory: the static page owns
        // the chrome, this emits just the entry grid.
        $content = $this->parseBoard($content);

        // --- PHASE 12B: PHOTO-CHALLENGE PROMPTS ([prompts]) ---
        // Prompt cards have their own page; THE BOARD is entries only.
        $content = $this->parsePrompts($content);

        // --- PHASE 13: GAME SCORE HISTORY ---
        $content = $this->parseGameScores($content);

        return $content;
    }

    /** Convert standalone YouTube URLs to privacy-enhanced players. */
    private function parseYouTubeEmbeds(string $content): string {
        $url = '(?:https?:\/\/)?(?:www\.)?(?:youtube\.com\/(?:watch\?(?:[^<>&]*&amp;)*v=|shorts\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{11})(?:[^<\s]*)?';
        $render = static function (array $match): string {
            $id = $match[1];
            return '<div class="snap-video snap-video--youtube"><iframe src="https://www.youtube-nocookie.com/embed/' . $id . '" title="YouTube video player" loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe></div>';
        };

        $content = preg_replace_callback(
            '~<figure(?:\s+[^>]*)?>\s*(?:<p>\s*)?' . $url . '(?:\s*</p>)?\s*(<figcaption(?:\s+[^>]*)?>.*?</figcaption>)?\s*</figure>~is',
            static function (array $match) use ($render): string {
                return '<figure class="snap-video-figure">' . $render($match) . ($match[2] ?? '') . '</figure>';
            },
            $content
        );
        return preg_replace_callback('~<p>\s*' . $url . '\s*</p>~i', $render, $content);
    }

    // =========================================================================
    //  PHOTOBLOGS.FYI DISCOVERY FEED
    // =========================================================================

    /**
     * Expand [photoblogs_feed] into the photoblogs.fyi square-thumb grid. The
     * markup is static (the cache is refreshed by cron, not per-request), so it
     * is safe to page-cache. Only the directory hub has snap_feed_items rows;
     * anywhere else the grid renders its empty state.
     */
    private function parseFeed($content) {
        if (stripos($content, '[photoblogs_feed]') === false) {
            return $content;
        }
        return preg_replace_callback('/\[photoblogs_feed\]/i', function () {
            if (!function_exists('pbfeed_grid_html')) {
                require_once __DIR__ . '/photoblogs-feed.php';
            }
            return pbfeed_grid_html($this->pdo);
        }, $content);
    }

    /**
     * [pocket_album album="N" src="..." limit="N"] -> one album's grid.
     *
     * The attributes are read by core/pocket-album-display.php, in ONE place,
     * so this parser and the cron that refreshes the cache agree about what a
     * shortcode means. A src this site cannot prove is a public http(s)
     * address, or a missing album id, renders nothing rather than guessing.
     */
    private function parsePocketAlbum($content) {
        if (stripos($content, '[pocket_album') === false) {
            return $content;
        }
        if (!function_exists('pocket_album_html')) {
            require_once __DIR__ . '/pocket-album-display.php';
        }
        return preg_replace_callback('/\[pocket_album(?![a-z_])[^\]]*\]/i', function (array $match): string {
            $uses = pocket_album_shortcodes($match[0]);
            if ($uses === []) {
                return '';
            }
            $use = $uses[0];
            return pocket_album_html($this->pdo, $use['src'], $use['album'], $use['limit'], $this->adminPreview);
        }, $content);
    }

    private function parsePhotoblogsDirectory($content) {
        if (stripos($content, '[photoblogs_directory]') === false) return $content;
        return preg_replace_callback('/\[photoblogs_directory\]/i', function () {
            if (!function_exists('pbdir_public_html')) require_once __DIR__ . '/photoblogs-directory-view.php';
            return pbdir_public_html($this->pdo);
        }, $content);
    }

    // [board]: the complete Photo-Challenge board, including the active round
    // and earlier scheduled rounds. Renders under the site's own chrome so a
    // static page can carry the board without losing its history.
    private function parseBoard($content) {
        if (stripos($content, '[board]') === false) return $content;
        return preg_replace_callback('/\[board\]/i', function () {
            if (!function_exists('pc_board_rounds_embed_html')) require_once __DIR__ . '/photochallenge.php';
            $settings = is_array($this->config) ? $this->config : [];
            try { return pc_board_rounds_embed_html($this->pdo, $settings); }
            catch (\Throwable $e) { return ''; }
        }, $content);
    }

    private function parsePrompts($content) {
        if (stripos($content, '[prompts]') === false) return $content;
        return preg_replace_callback('/\[prompts\]/i', function () {
            if (!function_exists('pc_prompt_index_embed_html')) require_once __DIR__ . '/photochallenge.php';
            $settings = is_array($this->config) ? $this->config : [];
            try { return pc_prompt_index_embed_html($this->pdo, $settings); }
            catch (\Throwable $e) { return ''; }
        }, $content);
    }

    private function parseGameScores($content) {
        if (stripos($content, '[game_scores]') === false) return $content;
        return preg_replace_callback('/\[game_scores(?:\s+game=["\']?([a-z0-9_-]+)["\']?)?\]/i', function ($match) {
            if (!function_exists('snapsmack_game_scores_html')) require_once __DIR__ . '/game-scores.php';
            try { return snapsmack_game_scores_html($this->pdo, $match[1] ?? 'game-on'); }
            catch (Throwable $e) { return '<p>High scores are temporarily unavailable.</p>'; }
        }, $content);
    }

    // =========================================================================
    //  CONTACT FORM
    // =========================================================================

    /**
     * Expand [snapsmack_contact] into the contact form. The rendered markup is
     * static (no session, no per-request token), so it is safe to page-cache;
     * submission is handled by ss-engine-contact.js → process-contact.php.
     */
    private function parseContactForm($content) {
        if (stripos($content, '[snapsmack_contact]') === false) {
            return $content;
        }
        return preg_replace_callback('/\[snapsmack_contact\]/i', function () {
            if (!function_exists('snapsmack_contact_form')) {
                require_once __DIR__ . '/contact-form.php';
            }
            return snapsmack_contact_form($this->pdo, $this->config);
        }, $content);
    }

    // =========================================================================
    //  AUTO-PARAGRAPH
    // =========================================================================

    /**
     * Convert double-newline-separated text into <p> blocks.
     *
     * Rules:
     *   - Double newline (\n\n) = new paragraph
     *   - Single newline within a paragraph = <br>
     *   - Content already wrapped in block-level HTML is left alone
     *   - Shortcode blocks ([columns], etc.) are left alone
     */
    private function autoParagraph($content) {
        // Protect existing block-level HTML and processed column blocks
        // by splitting around them and only wrapping the text fragments.
        //
        // Top-level block elements only. Child-only elements (li, td, th,
        // tr, thead, tbody) are always nested inside their parent block and
        // must NOT appear in this list — otherwise the non-greedy .*? will
        // match <ul>...<li>...</li> as a single "block" and leave the rest
        // of the list orphaned as text that gets incorrectly wrapped in <p>.
        // NOTE: <p> IS included because the user's content may already
        // contain <p> tags from the editor — these must be passed through,
        // not wrapped in another <p>.
        $block_tags = 'p|h[1-6]|div|blockquote|ul|ol|table|figure|figcaption|pre|form|section|article|aside|nav|header|footer|details';

        // Split content into segments: block-level HTML vs. text.
        // Backreference \2 ensures the closing tag matches the opening tag,
        // so <ul>...<li>...</li>...<li>...</li>...</ul> is captured as one
        // unbroken block instead of stopping at the first </li>.
        $segments = preg_split(
            '/(<(' . $block_tags . ')[\s>].*?<\/\2>|<hr\s*\/?>)/si',
            $content,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        );

        $output = '';
        foreach ($segments as $segment) {
            $trimmed = trim($segment);
            if ($trimmed === '') continue;

            // The backreference capture group (\2) produces bare tag-name
            // segments like "ul", "h3" etc. — skip those.
            if (preg_match('/^(?:' . $block_tags . ')$/i', $trimmed)) continue;

            // If this segment starts with a block-level tag, pass it through
            if (preg_match('/^<(?:' . $block_tags . ')[\s>]/i', $trimmed)) {
                $output .= $segment;
                continue;
            }

            // If this segment is a processed column block (div.snapsmack-columns), pass through
            if (str_starts_with($trimmed, '<div class="snapsmack-columns')) {
                $output .= $segment;
                continue;
            }

            // Otherwise, wrap text chunks in <p> tags
            $paragraphs = preg_split('/\n\s*\n/', $trimmed);
            foreach ($paragraphs as $para) {
                $para = trim($para);
                if ($para === '') continue;

                // Convert single newlines to <br>
                $para = nl2br($para, false);

                $output .= '<p>' . $para . '</p>' . "\n";
            }
        }

        return $output;
    }

    // =========================================================================
    //  COLUMN SHORTCODE
    // =========================================================================

    /**
     * Parse [mosaic:ID] shortcodes into the <div class="snap-mosaic" data-mosaic="…">
     * container that ss-engine-mosaic.js reads and packs into a justified tiled
     * gallery. A mosaic (snap_mosaics) stores an ordered JSON id list (column name
     * `asset_ids`, kept for back-compat) — these are GALLERY image ids (snap_images),
     * NOT Library assets: mosaic images are POST content and live in the Gallery.
     *
     * Each id resolves to {src, full, width, height, alt, id} — the shape the engine
     * expects. snap_images already stores dimensions (img_width/img_height) and an
     * aspect thumbnail, so tiles load the light thumb while the lightbox opens the
     * full image (engine reads `full` for data-lightbox-src, falling back to `src`).
     * Order is preserved.
     * Portfolio mosaics may specify an outer column width in pixels, for example
     * [mosaic:42 width=260]. Omitted widths inherit the skin or stay fluid.
     */
    private function parseMosaics($content) {
        $pattern = '/\[mosaic:(?<id>\s*\d+)(?:\s+width=(?<width>\d{2,4}))?\s*\]'
                 . '|\[mosaic-images:(?<ids>[1-9]\d{0,9}(?:,[1-9]\d{0,9}){1,499})'
                 . '\s+layout=(?<layout>masonry|one-column)\s*\]/i';
        return preg_replace_callback($pattern, function ($m) {
            $preview = $this->adminPreview && $this->previewMosaic !== null
                && isset($m['id']) && trim($m['id']) === '0';
            if (!empty($m['ids'])) {
                // A page-editor regroup uses already-associated Gallery photos.
                // It needs no separate row, so Preview and Save use the same block.
                $mosaic = [
                    'asset_ids' => '[' . $m['ids'] . ']',
                    'focus_positions' => '{}', 'emphasis' => 'auto',
                    'layout' => strtolower($m['layout']), 'gallery_shuffle' => false, 'gap' => 10,
                ];
            } elseif ($preview) {
                $mosaic = $this->previewMosaic;
            } else {
                try {
                    // Optional presentation columns may be absent before schema sync.
                    $stmt = $this->pdo->prepare('SELECT * FROM snap_mosaics WHERE id = ? LIMIT 1');
                    $stmt->execute([(int)$m['id']]);
                    $mosaic = $stmt->fetch(\PDO::FETCH_ASSOC);
                } catch (\PDOException $e) {
                    return ''; // Table absent or query failed.
                }
            }
            if (!$mosaic) return '';
            if (array_diff(['focus_positions', 'emphasis', 'layout', 'gallery_shuffle'], array_keys($mosaic))) {
                // Keep the historical asset-and-gap fallback on a partially upgraded schema.
                $mosaic = array_intersect_key($mosaic, ['asset_ids' => true, 'gap' => true]);
            }

            $image_ids = json_decode($mosaic['asset_ids'] ?? '[]', true);
            if (!is_array($image_ids) || empty($image_ids)) return '';

            // SS-1185. Six of the galleries migrating from mccormickphotography.com
            // were owner-random in WordPress. This is where that becomes visible.
            //
            // PRESENTATION, NOT STORAGE: asset_ids above is the authored order and
            // is never rewritten. Turning shuffle off gives the arranged sequence
            // back exactly, and a gallery re-randomised on disk at every page view
            // would have no authored order left after the first view and no way
            // back. The ordering helper is pure and proven a permutation, so no
            // photograph is lost or repeated.
            //
            require_once __DIR__ . '/gallery-order.php';
            $image_ids = snap_gallery_present_order($image_ids, !empty($mosaic['gallery_shuffle']));
            $focus_positions = json_decode($mosaic['focus_positions'] ?? '{}', true);
            if (!is_array($focus_positions)) $focus_positions = [];
            $weights = json_decode($mosaic['mosaic_weights'] ?? '{}', true);
            if (!is_array($weights)) $weights = [];
            $gap = max(0, min(20, (int)($mosaic['gap'] ?? 4)));
            // ARRANGEMENT. ss-engine-mosaic.js reads data-emphasis and falls back
            // to 'natural' (the flattest block shape) when it is absent — which is
            // what every essay mosaic silently got before this attribute existed.
            $emphasis = (string)($mosaic['emphasis'] ?? 'natural');
            if (!in_array($emphasis, ['natural', 'balanced', 'landscape', 'portrait'], true)) {
                $emphasis = 'natural';
            }
            // LAYOUT. 'asymmetric' is the original block and stays the default, so a
            // pre-0.7.532 mosaic renders exactly as before. The other three reuse the
            // SCROLL wall's shipped engines rather than new code: columns and square
            // via ss-engine-columns.js, rows via ss-engine-rows.js. Container class is
            // what each engine binds to; the item class is '.ss-masonry-item' for all
            // three. Square needs no JS at all — it is native CSS Grid.
            $layout = (string)($mosaic['layout'] ?? 'asymmetric');
            $templates = ['one-left', 'one-right', 'three-across', 'one-top'];
            if (!in_array($layout, array_merge(['asymmetric', 'columns', 'rows', 'square', 'masonry', 'one-column'], $templates), true)) {
                $layout = 'asymmetric';
            }

            $base = defined('BASE_URL') ? BASE_URL : (rtrim($this->config['site_url'] ?? '/', '/') . '/');

            // Fetch the Gallery images once, then walk the id list to preserve order.
            $ph   = implode(',', array_fill(0, count($image_ids), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT id, img_title, img_alt, img_file, img_thumb_aspect, img_width, img_height
                 FROM snap_images WHERE id IN ($ph)"
            );
            $stmt->execute(array_map('intval', $image_ids));
            $by_id = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) { $by_id[(int)$r['id']] = $r; }

            $images = [];
            $has_weights = false;
            foreach ($image_ids as $iid) {
                $iid = (int)$iid;
                if (!isset($by_id[$iid])) continue;
                $full_rel = ltrim((string)$by_id[$iid]['img_file'], '/');
                if ($full_rel === '') continue;
                $thumb_rel = !empty($by_id[$iid]['img_thumb_aspect'])
                    ? ltrim((string)$by_id[$iid]['img_thumb_aspect'], '/')
                    : $full_rel;

                $item = [
                    'src'  => $base . $thumb_rel,   // light aspect thumb for the tile
                    'full' => $base . $full_rel,    // full image for the lightbox
                    // ALT (accessibility) with img_title fallback when blank. Rides
                    // JSON → JS → element.alt (DOM property, never innerHTML), so
                    // json_encode is the correct escaping context here.
                    'alt'  => (string)(trim((string)($by_id[$iid]['img_alt'] ?? '')) !== ''
                                ? $by_id[$iid]['img_alt']
                                : ($by_id[$iid]['img_title'] ?? '')),
                    'id'   => $iid,
                    'focusX' => max(0, min(100, (float)($focus_positions[$iid]['x'] ?? 50))),
                    'focusY' => max(0, min(100, (float)($focus_positions[$iid]['y'] ?? 50))),
                ];
                $w = (int)($by_id[$iid]['img_width'] ?? 0);
                $h = (int)($by_id[$iid]['img_height'] ?? 0);
                if ($w > 0 && $h > 0) { $item['width'] = $w; $item['height'] = $h; }
                $weight = $weights[$iid] ?? 0;
                if (in_array($weight, [-1, 1, 2], true)) {
                    $item['weight'] = $weight;
                    $has_weights = true;
                }
                $images[] = $item;
            }
            if (empty($images)) return '';

            // The desktop editor uses the editorial solver for explicit tile sizes.
            if ($has_weights || $layout === 'asymmetric' || in_array($layout, $templates, true)) {
                $mirror_sections = [];
                if (empty($mosaic['gallery_shuffle'])) {
                    $mirrored_groups = json_decode($mosaic['mosaic_mirrors'] ?? '[]', true);
                    $rendered_ids = array_column($images, 'id');
                    foreach ((array)$mirrored_groups as $group) {
                        if (!is_array($group) || !array_is_list($group) || count($group) < 2) continue;
                        $start = array_search($group[0], $rendered_ids, true);
                        if ($start !== false && array_slice($rendered_ids, $start, count($group)) === $group) {
                            $mirror_sections[] = $start . ':' . count($group);
                        }
                    }
                }
                return '<div class="snap-mosaic" data-mosaic="'
                    . htmlspecialchars(json_encode($images), ENT_QUOTES)
                    . '" data-gap="' . $gap . '" data-emphasis="' . htmlspecialchars($emphasis, ENT_QUOTES) . '"'
                    . ($layout !== 'asymmetric' ? ' data-template="' . htmlspecialchars($layout, ENT_QUOTES) . '"' : '')
                    . ($mirror_sections ? ' data-mirror-sections="' . implode(',', $mirror_sections) . '"' : '')
                    . '></div>';
            }

            // Wall layouts. The engines read --ss-gap (and --ss-cols for columns)
            // off the container, and read each tile's SHAPE from data-w / data-h —
            // never from the loaded image, because a lazy tile is a 1x1 placeholder
            // until it arrives. Emitting both attributes is what keeps lazy loading
            // and the layout correct at the same time.
            $container = $layout === 'rows'   ? 'ss-scroll-wall'
                       : ($layout === 'square' ? 'ss-square-wall' : 'ss-masonry');
            $style = '--ss-gap:' . $gap . 'px;';
            if ($layout === 'masonry') $style .= '--ss-cols:3;';
            if ($layout === 'one-column') $style .= '--ss-cols:1;';

            $tiles = '';
            foreach ($images as $im) {
                $dims = '';
                if (!empty($im['width']) && !empty($im['height'])) {
                    $dims = ' data-w="' . (int)$im['width'] . '" data-h="' . (int)$im['height'] . '"';
                }
                $tiles .= '<a class="ss-masonry-item" href="' . htmlspecialchars($im['full'], ENT_QUOTES) . '">'
                        . '<img src="' . htmlspecialchars($im['src'], ENT_QUOTES) . '"'
                        . ' alt="' . htmlspecialchars((string)$im['alt'], ENT_QUOTES) . '"'
                        . ($preview ? ' data-asset-id="' . (int)$im['id'] . '"' : '')
                        . $dims . ' loading="lazy"></a>';
            }

            $galleryClass = in_array($layout, ['masonry', 'one-column'], true)
                ? ' snap-portfolio-gallery snap-portfolio-gallery--' . $layout : '';
            $geometry = $galleryClass === '' ? '' : ' data-columns="' . ($layout === 'masonry' ? 3 : 1)
                . '" data-gap="' . $gap . '"';
            if ($galleryClass !== '' && !empty($m['width'])) {
                $geometry .= ' data-column-width="' . max(120, min(1200, (int)$m['width'])) . '"';
            }
            return '<div class="' . $container . ' snap-mosaic-wall' . $galleryClass . '" style="' . $style . '"' . $geometry . '>'
                . $tiles . '</div>';
        }, $content);
    }

    /**
     * Parse [columns=N] ... [col] ... [/columns] blocks.
     *
     * Content between [columns=N] and [/columns] is split on [col] markers.
     * Each segment becomes a grid cell. The outer wrapper gets a CSS class
     * for the requested column count (cols-1 through cols-4). An optional
     * ratio=1-2 token selects a whitelisted width preset without inline CSS.
     *
     * Inner content of each column is run through autoParagraph + parseImages
     * so images and text formatting work inside columns.
     */
    private function parseColumns($content) {
        return preg_replace_callback(
            '/\[columns=(\d+)(?:\s+ratio=([0-9-]+))?\](.*?)\[\/columns\]/si',
            function ($matches) {
                $count = max(1, min(4, (int) $matches[1])); // clamp 1-4
                $ratio = strtolower((string)($matches[2] ?? ''));
                $allowed = [
                    2 => ['1-2', '2-1', '1-3', '3-1'],
                    3 => ['1-1-2', '2-1-1'],
                ];
                $ratio_class = in_array($ratio, $allowed[$count] ?? [], true)
                    ? ' ratio-' . $ratio : '';
                $inner = trim($matches[3]);

                // Split on [col] markers
                $cells = preg_split('/\[col\]/i', $inner);

                $html = '<div class="snapsmack-columns cols-' . $count . $ratio_class . '">' . "\n";
                foreach ($cells as $cell) {
                    $cell_content = trim($cell);
                    // Run inner content through paragraph + image parsing
                    $cell_content = $this->autoParagraph($cell_content);
                    $cell_content = $this->parseImages($cell_content);
                    $html .= '  <div class="snapsmack-col">' . $cell_content . '</div>' . "\n";
                }
                $html .= '</div>';

                return $html;
            },
            $content
        );
    }

    // =========================================================================
    //  PULLQUOTE SHORTCODE
    // =========================================================================

    /** Turn an explicitly authored pullquote into semantic block-level HTML. */
    private function parsePullquotes($content) {
        return preg_replace(
            '/\[pullquote\](.*?)\[\/pullquote\]/si',
            '<blockquote class="ss-pullquote">$1</blockquote>',
            $content
        );
    }

    // =========================================================================
    //  DROPCAP SHORTCODE
    // =========================================================================

    /**
     * Parse [dropcap]X[/dropcap] into a styled span.
     *
     * The .dropcap class is styled by the active skin's manifest (dropcap_style
     * option with custom-framing property). If the manifest option is set to
     * "none", the span renders as a normal inline character.
     */
    private function parseDropcap($content) {
        return preg_replace(
            '/\[dropcap\](.*?)\[\/dropcap\]/si',
            '<span class="dropcap">$1</span>',
            $content
        );
    }

    // =========================================================================
    //  SPACER SHORTCODE
    // =========================================================================

    /**
     * Parse [spacer:N] (vertical) and [hspacer:N] (horizontal) gap shortcodes.
     *
     * Accepts pixel values 1–100. Values outside range are clamped.
     * Renders as an empty div with an explicit height.
     */
    private function parseSpacers($content) {
        return preg_replace_callback(
            '/\[(h?)spacer:\s*(\d+)\]/i',
            function ($matches) {
                $horizontal = strtolower($matches[1]) === 'h';
                $px = max(1, min(100, (int) $matches[2]));
                if ($horizontal) {
                    // Inline horizontal gap — e.g. between two inline images.
                    return '<span class="snap-spacer-h" style="display:inline-block;width:'
                        . $px . 'px" aria-hidden="true"></span>';
                }
                return '<div class="snap-spacer" style="height:' . $px . 'px" aria-hidden="true"></div>';
            },
            $content
        );
    }

    // =========================================================================
    //  BLOCK NESTING CLEANUP
    // =========================================================================

    /**
     * Fix invalid <p><div>...</div></p> nesting created when image shortcodes
     * inside a paragraph get expanded into block-level elements.
     *
     * Splits block-level snap-inline-frame divs out of their parent <p> and
     * re-wraps any leftover text in new <p> tags.
     */
    private function cleanBlockNesting($content) {
        // Match any <p> that contains a snap-inline-frame div
        $content = preg_replace_callback(
            // Never cross an earlier </p> while looking for the frame. The old
            // `.*?` could begin at a perfectly valid prose paragraph, walk
            // through its closing tag to an image in the next paragraph, then
            // unwrap the whole range. That left every post-image paragraph as
            // anonymous text with no paragraph spacing.
            '/<p>((?:(?!<\/p>).)*?<div class="snap-inline-frame[^"]*">.*?<\/div><\/div>(?:(?!<\/p>).)*)<\/p>/si',
            function ($matches) {
                $inner = $matches[1];

                // Split around the frame div(s)
                $parts = preg_split(
                    '/(<div class="snap-inline-frame[^"]*">.*?<\/div><\/div>)/si',
                    $inner,
                    -1,
                    PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
                );

                $output = '';
                foreach ($parts as $part) {
                    $trimmed = trim($part);
                    if ($trimmed === '' || $trimmed === '<br>' || $trimmed === '<br/>') continue;

                    if (str_starts_with($trimmed, '<div class="snap-inline-frame')) {
                        // Block-level frame — output as-is, no <p> wrapper
                        $output .= $trimmed . "\n";
                    } else {
                        // Leftover text — strip leading/trailing <br> and re-wrap
                        $trimmed = preg_replace('/^(<br\s*\/?>)+|(<br\s*\/?>)+$/i', '', $trimmed);
                        $trimmed = trim($trimmed);
                        if ($trimmed !== '') {
                            $output .= '<p>' . $trimmed . '</p>' . "\n";
                        }
                    }
                }

                return $output;
            },
            $content
        );

        // General block-in-paragraph cleanup. autoParagraph cannot protect
        // NESTED block elements (a [columns] wrapper holds inner column divs),
        // so the wrapper leaks into <p> tags — e.g. <p><div class="snapsmack-
        // columns">. Unwrap any block element from a surrounding paragraph and
        // drop the empty / <br>-only paragraphs that get left behind.
        $block = 'div|figure|table|ul|ol|blockquote|section|article|header|footer|nav|aside|h[1-6]|pre|form|hr';
        // Drop a <p> (plus leading whitespace/<br>) sitting right before a block tag.
        $content = preg_replace('#<p>(?:\s|<br\s*/?>)*(?=</?(?:' . $block . ')\b)#i', '', $content);
        // Drop a </p> (plus trailing whitespace/<br>) sitting right after a block tag.
        $content = preg_replace('#(</?(?:' . $block . ')\b[^>]*>)(?:\s|<br\s*/?>)*</p>#i', '$1', $content);
        // Remove now-empty or <br>-only paragraphs.
        $content = preg_replace('#<p>\s*(?:<br\s*/?>\s*)*</p>#i', '', $content);

        return $content;
    }

    // =========================================================================
    //  DATA SHORTCODES
    // =========================================================================

    /**
     * Parse data shortcodes that insert dynamic values into page content.
     *
     * Simple replacements ([post_count], [site_name], etc.) plus a few
     * that need DB queries ([random_image], [latest_image], date lookups).
     */
    private function parseDataShortcodes($content) {
        $base = defined('BASE_URL') ? BASE_URL : (rtrim($this->config['site_url'] ?? '/', '/') . '/');

        // --- [post_count] ---
        $content = preg_replace_callback('/\[post_count\]/i', function () {
            try {
                $stmt = $this->pdo->query("SELECT COUNT(*) FROM snap_images WHERE img_status = 'published'");
                return (string) $stmt->fetchColumn();
            } catch (PDOException $e) { return '0'; }
        }, $content);

        // --- [site_name] ---
        $content = str_ireplace('[site_name]', htmlspecialchars($this->config['site_name'] ?? ''), $content);

        // --- [site_url] ---
        $content = str_ireplace('[site_url]', htmlspecialchars($this->config['site_url'] ?? ''), $content);

        // --- [current_year] ---
        $content = str_ireplace('[current_year]', date('Y'), $content);

        // --- [years_since year="YYYY" month="M" day="D"] ---
        $content = preg_replace_callback(
            '/\[years_since\s+year=["\']?(\d{4})["\']?(?:\s+month=["\']?(\d{1,2})["\']?)?(?:\s+day=["\']?(\d{1,2})["\']?)?\s*\]/i',
            function ($m) {
                $year  = (int) $m[1];
                $month = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 1;
                $day   = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 1;
                $origin = new DateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));
                $now    = new DateTime();
                return (string) $origin->diff($now)->y;
            },
            $content
        );

        // --- [newest_post] ---
        $content = preg_replace_callback('/\[newest_post\]/i', function () {
            try {
                $stmt = $this->pdo->query("SELECT img_date FROM snap_images WHERE img_status = 'published' ORDER BY img_date DESC LIMIT 1");
                $date = $stmt->fetchColumn();
                return $date ? date('F j, Y', strtotime($date)) : '';
            } catch (PDOException $e) { return ''; }
        }, $content);

        // --- [oldest_post] ---
        $content = preg_replace_callback('/\[oldest_post\]/i', function () {
            try {
                $stmt = $this->pdo->query("SELECT img_date FROM snap_images WHERE img_status = 'published' ORDER BY img_date ASC LIMIT 1");
                $date = $stmt->fetchColumn();
                return $date ? date('F j, Y', strtotime($date)) : '';
            } catch (PDOException $e) { return ''; }
        }, $content);

        // --- [archive_link] ---
        $content = preg_replace_callback('/\[archive_link\]/i', function () use ($base) {
            $layout = $this->config['archive_layout'] ?? 'square';
            if ($layout === 'none') return '';
            return '<a href="' . htmlspecialchars($base . 'archive.php') . '">Archive</a>';
        }, $content);

        // --- [gallery_link] ---
        $content = preg_replace_callback('/\[gallery_link\]/i', function () use ($base) {
            $enabled = ($this->config['show_wall_link'] ?? '0') === '1';
            if (!$enabled) return '';
            return '<a href="' . htmlspecialchars($base . 'gallery-wall.php') . '">Floating Gallery</a>';
        }, $content);

        // --- [random_image] ---
        $content = preg_replace_callback('/\[random_image\]/i', function () use ($base) {
            try {
                $stmt = $this->pdo->query("SELECT id, img_file, img_title, img_alt, img_thumb_aspect FROM snap_images WHERE img_status = 'published' ORDER BY RAND() LIMIT 1");
                $img = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$img) return '';
                $src = !empty($img['img_thumb_aspect']) ? $img['img_thumb_aspect'] : $img['img_file'];
                return sprintf(
                    '<div class="snap-inline-frame align-center"><div class="ip-ascii-frame-inner"><img src="%s" alt="%s" loading="lazy" data-lightbox-src="%s" style="cursor:zoom-in"></div></div>',
                    htmlspecialchars($base . ltrim($src, '/')),
                    snap_alt_attr($img['img_alt'] ?? null, $img['img_title'] ?? 'Random image'),
                    htmlspecialchars($base . ltrim($img['img_file'], '/'))
                );
            } catch (PDOException $e) { return ''; }
        }, $content);

        // --- [latest_image] ---
        $content = preg_replace_callback('/\[latest_image\]/i', function () use ($base) {
            try {
                $stmt = $this->pdo->query("SELECT id, img_file, img_title, img_alt, img_thumb_aspect FROM snap_images WHERE img_status = 'published' ORDER BY id DESC LIMIT 1");
                $img = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$img) return '';
                $src = !empty($img['img_thumb_aspect']) ? $img['img_thumb_aspect'] : $img['img_file'];
                return sprintf(
                    '<div class="snap-inline-frame align-center"><div class="ip-ascii-frame-inner"><img src="%s" alt="%s" loading="lazy" data-lightbox-src="%s" style="cursor:zoom-in"></div></div>',
                    htmlspecialchars($base . ltrim($src, '/')),
                    snap_alt_attr($img['img_alt'] ?? null, $img['img_title'] ?? 'Latest image'),
                    htmlspecialchars($base . ltrim($img['img_file'], '/'))
                );
            } catch (PDOException $e) { return ''; }
        }, $content);

        // --- [embed:key] ---
        // Pulls named HTML snippets from the custom_embed_codes setting.
        // Blocks are defined in Smack Your Scripts Up! as [key:name] ... HTML ...
        $content = preg_replace_callback('/\[embed:([a-zA-Z0-9_-]+)\]/i', function ($m) {
            $key = strtolower($m[1]);
            $raw = $this->config['custom_embed_codes'] ?? '';
            if ($raw === '') return '';

            // Parse [key:name] blocks from the stored blob.
            $blocks = preg_split('/^\[key:([a-zA-Z0-9_-]+)\]\s*$/mi', $raw, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            $embeds = [];
            for ($i = 0, $len = count($blocks); $i < $len - 1; $i += 2) {
                $embeds[strtolower(trim($blocks[$i]))] = trim($blocks[$i + 1]);
            }

            return $embeds[$key] ?? '';
        }, $content);

        // --- [fedi_handle] ---
        // The blog's own fediverse handle (@user@domain) rendered as a follow
        // link. Blank when FEDIVERSE federation is off, so it can live in a
        // page or template unconditionally. Reuses the canonical sv_* helpers.
        $content = preg_replace_callback('/\[fedi_handle\]/i', function () {
            if (!function_exists('sv_enabled')) {
                $lib = __DIR__ . '/fediverse.php';
                if (is_file($lib)) require_once $lib;
            }
            if (!function_exists('sv_enabled') || !sv_enabled($this->config)) return '';
            $handle = sv_handle($this->config);
            $domain = sv_domain($this->config);
            if ($handle === '' || $domain === '') return '';
            $at = '@' . $handle . '@' . $domain;
            return '<a class="snap-fedi-handle" href="' . htmlspecialchars(sv_actor_url($this->config))
                 . '" rel="me">' . htmlspecialchars($at) . '</a>';
        }, $content);

        // --- [pc_prompt which="next|current" field="..." format="..." empty="..."] ---
        // PHOTO CHALLENGE schedule pulled LIVE from the prompt queue (pc_prompts),
        // so a FAQ/About page never carries a hand-typed date that goes stale.
        //   which="next"    = the soonest queued prompt that has not dropped yet
        //   which="current" = the prompt whose submission window is open now or
        //                     opens next (the one people are shooting for)
        //   field: prompt (name) · tag (#hashtag) · drop (drop date/time) ·
        //          open / close (submission window, UTC) · friday (post-on date)
        //   format = PHP date() format (optional) · empty = text when nothing is queued
        // Blank (or the empty= text) when the challenge tables don't exist here.
        $content = preg_replace_callback('/\[pc_prompt\b([^\]]*)\]/i', function ($m) {
            $attrs = [];
            if (preg_match_all('/(\w+)=["\']([^"\']*)["\']/', $m[1], $am, PREG_SET_ORDER)) {
                foreach ($am as $a) $attrs[strtolower($a[1])] = $a[2];
            }
            $which = strtolower($attrs['which'] ?? 'next') === 'current' ? 'current' : 'next';
            $field = strtolower($attrs['field'] ?? 'prompt');
            $empty = htmlspecialchars($attrs['empty'] ?? '');
            static $cache = [];
            if (!array_key_exists($which, $cache)) {
                $cache[$which] = null;
                try {
                    $sql = $which === 'next'
                        ? "SELECT * FROM pc_prompts WHERE status='queued' AND drop_at>UTC_TIMESTAMP() ORDER BY drop_at ASC LIMIT 1"
                        : "SELECT * FROM pc_prompts WHERE status IN ('queued','live','done') AND submit_end>UTC_TIMESTAMP() ORDER BY submit_start ASC LIMIT 1";
                    $row = $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
                    if (is_array($row)) $cache[$which] = $row;
                } catch (PDOException $e) { /* not a challenge site */ }
            }
            $row = $cache[$which];
            if ($row === null) return $empty;
            $utc = static function (string $sql, string $fmt): string {
                if ($sql === '') return '';
                try { return (new DateTime($sql, new DateTimeZone('UTC')))->format($fmt); }
                catch (Throwable $e) { return ''; }
            };
            switch ($field) {
                case 'prompt': $out = (string)$row['prompt']; break;
                case 'tag':
                    $tag = trim((string)($row['tag_display'] ?? '')) ?: trim((string)$row['tag']);
                    $out = $tag === '' ? '' : '#' . ltrim($tag, '#'); break;
                case 'drop':   $out = $utc((string)$row['drop_at'],      $attrs['format'] ?? 'l, F j, Y \a\t H:i \U\T\C'); break;
                case 'open':   $out = $utc((string)$row['submit_start'], $attrs['format'] ?? 'l, F j, Y \a\t H:i \U\T\C'); break;
                case 'close':  $out = $utc((string)$row['submit_end'],   $attrs['format'] ?? 'l, F j, Y \a\t H:i \U\T\C'); break;
                case 'friday': $out = $utc((string)$row['friday'],       $attrs['format'] ?? 'l, F j, Y'); break;
                default:       $out = '';
            }
            return $out === '' ? $empty : htmlspecialchars($out);
        }, $content);

        return $content;
    }

    // =========================================================================
    //  IMAGE SHORTCODE
    // =========================================================================

    /**
     * Parse [img:ID|size|align|width] shortcodes into <img> tags.
     *
     * Looks up the asset in snap_assets first, falls back to snap_images.
     * Supports size variants (small/wall/full) and alignment (left/center/right).
     */
    /**
     * The first of $candidates that is really on disk, else $fallback.
     *
     * SS-1316. A derivative path that is merely CONVENTIONAL is a guess, and a
     * guess rendered into an <img src> is a broken photograph on a reader's
     * screen. Paths are relative to the install root, which is this file's
     * parent; anything empty or containing .. is skipped rather than trusted.
     *
     * If the root cannot be determined the ORIGINAL is returned, never a
     * guessed thumbnail: a full-size image is heavier but it is always there.
     */
    private function first_existing_image(array $candidates, string $fallback): string
    {
        $root = dirname(__DIR__);
        if ($root === '' || !is_dir($root)) {
            return $fallback;
        }
        foreach ($candidates as $candidate) {
            $candidate = ltrim((string)$candidate, '/');
            if ($candidate === '' || strpos($candidate, '..') !== false) {
                continue;
            }
            if (is_file($root . '/' . $candidate)) {
                return $candidate;
            }
        }
        return $fallback;
    }

    /**
     * SS-1817. Is this display file as wide as a display-size image is meant
     * to be: the ingest long side (SNAPSMACK_THUMB_ASPECT_LONG, 900), or the
     * whole original when the original is narrower than that?
     *
     * Read from the files themselves, not computed from the constant, because
     * the desktop tools and older builds wrote their own derivatives. An
     * unreadable display file is not trusted; the original is served.
     */
    private function display_file_is_full_width(string $display, string $original, $asset): bool
    {
        $root = dirname(__DIR__);
        $displaySize = @getimagesize($root . '/' . ltrim($display, '/'));
        $displayWidth = is_array($displaySize) ? (int)$displaySize[0] : 0;
        if ($displayWidth <= 0) return false;
        $originalWidth = is_array($asset) ? (int)($asset['width'] ?? 0) : 0;
        if ($originalWidth <= 0) {
            $originalSize = @getimagesize($root . '/' . ltrim($original, '/'));
            $originalWidth = is_array($originalSize) ? (int)$originalSize[0] : 0;
        }
        $long = defined('SNAPSMACK_THUMB_ASPECT_LONG') ? (int)SNAPSMACK_THUMB_ASPECT_LONG : 900;
        return $displayWidth >= ($originalWidth > 0 ? min($originalWidth, $long) : $long);
    }

    private function parseImages($content) {
        require_once __DIR__ . '/longform-image-rotation.php';
        require_once __DIR__ . '/alternates.php';
        $caption_crossover = false;
        if (str_contains($content, '[img:') && ($this->config['crossover_disabled'] ?? '0') !== '1') {
            $caption_crossover = snapsmack_crossover_enabled(snapsmack_crossover_active_manifest($this->config, dirname(__DIR__)));
        }
        return preg_replace_callback(
            // SS-1356 adds an optional trailing |decorative. Each earlier part
            // is independently optional, so [img:5|decorative] matches with the
            // size, align and width groups empty, and
            // [img:5|small|left|30|decorative] matches with all of them.
            SNAPSMACK_LONGFORM_IMAGE_PATTERN,
            function ($matches) use ($caption_crossover) {
                $gallery = !empty($matches[1]);   // optional 'g' prefix ([img:gID]) forces Gallery
                $id      = $matches[2];
                $size    = $matches[3] ?? 'full';
                $align   = $matches[4] ?? 'center';
                // SS-1314: legacy "none" means no side was chosen, which is what
                // an omitted alignment means too.
                if (strcasecmp($align, 'none') === 0) $align = 'center';
                $width   = isset($matches[5]) && $matches[5] !== ''
                    ? max(20, min(100, (int)$matches[5]))
                    : 100;
                // SS-1356. A DECORATIVE image is furniture, not a photograph.
                // Sean's signature was rendered asset-full and wired into the
                // lightbox, so it showed at full width on the-idea and counted
                // as one of the page's two photographs; clicking it opened the
                // photo viewer. There was no way to say "this is an image but
                // it is not one of the pictures" -- width could be reduced and
                // nothing else could.
                $decorative = isset($matches[6]) && $matches[6] !== '';

                $asset = false;
                $library_asset = false;

                if ($gallery) {
                    // --- GALLERY-FORCED LOOKUP (snap_images only) ---
                    // [img:gID] unambiguously targets a POST image (the Gallery),
                    // sidestepping the id-space collision with snap_assets: both
                    // tables number from 1, so a plain [img:ID] would resolve the
                    // Library asset of the same id first. snap_images has no border
                    // columns; defaults leave it borderless.
                    $stmt = $this->pdo->prepare("SELECT img_file as path, img_title as name, img_alt as alt, img_width as width, img_height as height, img_thumb_aspect as thumb_aspect, img_thumb_square as thumb_square FROM snap_images WHERE id = ? LIMIT 1");
                    $stmt->execute([$id]);
                    $asset = $stmt->fetch();
                } else {
                    // --- ASSET LOOKUP (PRIORITY 1) ---
                    // Try media assets first (smack-media.php uploads). The global
                    // per-asset border (width + colour) rides along on this existing
                    // SELECT — zero extra queries, applied everywhere [img:ID] renders.
                    // Fallback SELECT (no border cols) protects blogs where the schema
                    // sync hasn't added the columns yet — avoids an Unknown-column fatal.
                    try {
                        $stmt = $this->pdo->prepare("SELECT asset_path as path, asset_name as name, asset_alt as alt, asset_caption as caption, asset_border_width as bw, asset_border_color as bc FROM snap_assets WHERE id = ? LIMIT 1");
                        $stmt->execute([$id]);
                        $asset = $stmt->fetch();
                    } catch (\PDOException $e) {
                        $stmt = $this->pdo->prepare("SELECT asset_path as path, asset_name as name FROM snap_assets WHERE id = ? LIMIT 1");
                        $stmt->execute([$id]);
                        $asset = $stmt->fetch();
                    }

                    $library_asset = (bool)$asset;

                    // --- FALLBACK TO SNAP_IMAGES (PRIORITY 2) ---
                    // snap_images has no border columns; defaults leave it borderless.
                    if (!$asset) {
                        $stmt = $this->pdo->prepare("SELECT img_file as path, img_title as name, img_alt as alt, img_width as width, img_height as height, img_thumb_aspect as thumb_aspect, img_thumb_square as thumb_square FROM snap_images WHERE id = ? LIMIT 1");
                        $stmt->execute([$id]);
                        $asset = $stmt->fetch();
                    }
                }

                if (!$asset) return "";

                // --- GLOBAL BORDER (per-asset) ---
                $bw = max(0, min(10, (int)($asset['bw'] ?? 0)));
                $bc = $asset['bc'] ?? '#000000';
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string)$bc)) {
                    $bc = '#000000';
                }
                $border_css = $bw > 0 ? sprintf('border:%dpx solid %s;', $bw, $bc) : '';

                // Determine base URL from environment or config
                $base     = defined('BASE_URL') ? BASE_URL : (rtrim($this->config['site_url'] ?? '/', '/') . '/');
                $raw_path = ltrim($asset['path'], '/');
                $hasRotation = false;
                if (!empty($matches[7])) {
                    $rotated_path = snapsmack_longform_rotated_path($raw_path, (int)$matches[7]);
                    $rotated_file = dirname(__DIR__) . '/' . $rotated_path;
                    if ($rotated_path !== '' && is_file($rotated_file)) {
                        $rotated_size = @getimagesize($rotated_file) ?: [];
                        $asset['width'] = $rotated_size[0] ?? 0;
                        $asset['height'] = $rotated_size[1] ?? 0;
                        $asset['thumb_square'] = '';
                        $asset['thumb_aspect'] = dirname($rotated_path) . '/thumbs/a_' . basename($rotated_path);
                        $raw_path = $rotated_path;
                        $hasRotation = true;
                    }
                }

                // --- PATH RESOLUTION ---
                $filename = basename($raw_path);
                $folder   = str_replace($filename, '', $raw_path);

                // SS-1316. A RETIREMENT THAT LEFT ITS CALLER BEHIND. This line
                // built 'thumbs/wall_<file>'. Those thumbnails USED to be
                // generated and the generation was removed -- backfill-thumbs.php
                // still tells owners so, and tells them to delete any wall_*
                // files they still have. Nothing in the current product writes
                // one, and this line was its only remaining builder. So the wall
                // size has pointed at a 404 for everything uploaded since that
                // change, and for anything whose old file was deleted on that
                // advice.
                //
                // CORRECTION, after Muse: I first wrote that the file "never
                // existed" and that this was the only occurrence of wall_ in the
                // product. Both were overstated. It existed and was retired, and
                // wall_ appears elsewhere as an unrelated string. The defect and
                // the fix are unchanged; the history was wrong.
                //
                // It surfaced on a SMACKPRESS migration because 23 photographs
                // went up at once and every one showed broken, while the same
                // ids with |full rendered fine.
                //
                // Generating wall_ at upload would fix nothing already on disk:
                // every photograph on every live site predates it and would
                // still 404 until somebody backfilled 25 sites. The RENDERER
                // falls back instead, which repairs every existing image at once
                // and needs no migration.
                //
                // Each candidate is checked ON DISK before it is chosen, so a
                // missing derivative can never be served as a broken image
                // again. WALL takes the stored aspect thumb, then the
                // conventional a_ path, then the original -- no square
                // candidate, because a square crop is the wrong shape for a
                // wall. SMALL takes its square thumb first and may fall back to
                // the aspect one, which is the wrong shape but is a real image
                // rather than a hole. (Muse caught this comment describing the
                // wall order as aspect-square-original, which it is not.)
                // An opted-in public post may use WALL's display file for a
                // full-size placement. Keep its layout, title and original
                // lightbox source, and fall back if the derivative is missing.
                $preferPostDerivative = $this->preferPostPhotoDerivative && !$decorative && !$hasRotation
                    && ($size === '' || strcasecmp($size, 'full') === 0);
                if ($size === 'small') {
                    $final_path = $this->first_existing_image([
                        $folder . 'thumbs/t_' . $filename,
                        ltrim((string)($asset['thumb_square'] ?? ''), '/'),
                        ltrim((string)($asset['thumb_aspect'] ?? ''), '/'),
                        $raw_path,
                    ], $raw_path);
                } elseif ($size === 'wall' || $preferPostDerivative) {
                    $final_path = $this->first_existing_image([
                        ltrim((string)($asset['thumb_aspect'] ?? ''), '/'),
                        $folder . 'thumbs/a_' . $filename,
                        $raw_path,
                    ], $raw_path);
                    // SS-1817. The display file is 900px on its LONG side, so
                    // a portrait's is about 600px wide, and every SMACKTALK
                    // reading column was measured painting a post photograph
                    // at 680-800 CSS px (1920/1440/1024, DPR 1). Serving it
                    // there enlarged the photograph. A post placement takes
                    // the display file only when it is the full display width
                    // (or the whole original); otherwise the original stays.
                    // WALL is untouched: its tiles are not reading columns.
                    if ($size !== 'wall' && $final_path !== $raw_path
                        && !$this->display_file_is_full_width($final_path, $raw_path, $asset)) {
                        $final_path = $raw_path;
                    }
                } else {
                    $final_path = $raw_path;
                }

                $full_src     = $base . $final_path;
                $full_url     = $base . $raw_path;   // always original file, never a thumb
                $classes      = "snap-framed-img asset-$size align-$align";
                $dimensions   = ((int)($asset['width'] ?? 0) > 0 && (int)($asset['height'] ?? 0) > 0)
                    ? sprintf(' data-w="%d" data-h="%d"', (int)$asset['width'], (int)$asset['height'])
                    : '';

                // SS-1216: the owner's display CAPTION rides to the lightbox as a
                // data attribute, emitted only when set. An empty caption emits no
                // attribute at all, so the lightbox shows nothing -- never the
                // surrounding page or post title.
                $caption      = trim((string)($asset['caption'] ?? ''));
                $caption_attr = $caption !== '' ? sprintf(' data-caption="%s"', htmlspecialchars($caption, ENT_QUOTES)) : '';

                if ($caption_crossover && $library_asset) {
                    $caption_ref = snapsmack_alternate_ref('asset', (string)(int)$id, 'caption');
                    if ($caption_ref !== '') $caption_attr .= ' data-caption-ref="' . $caption_ref . '"';
                }

                if ($decorative) {
                    // NO data-lightbox-src AT ALL. assets/js/ss-engine-lightbox.js
                    // wires every img[data-lightbox-src] and is behaving
                    // correctly; the fix is not to emit the hook. Omitting the
                    // attribute is also what keeps it out of the viewer's
                    // previous/next sequence -- a decorative mark should never
                    // be a step between two photographs.
                    //
                    // No zoom-in cursor either: a cursor that promises a click
                    // which does nothing is worse than no affordance.
                    //
                    // THE MARKER IS A CLASS, NOT A data- ATTRIBUTE, and that is
                    // not a style preference. The first version emitted
                    // data-decorative="1" and core/trusted-html.php:109 STRIPPED
                    // IT -- the img allow-list carries src, alt, title, class,
                    // width, height, loading and data-lightbox-src, and nothing
                    // else survives. My own test passed because it read the
                    // parser's output instead of the sanitised output, which is
                    // the wrong layer. Widening a security allow-list to carry
                    // something `class` already carries would be the wrong trade
                    // for a marker, so the class does the whole job.
                    return sprintf(
                        '<div class="snap-inline-frame snap-decorative align-%s" style="--snap-image-width:%d%%"><div class="ip-ascii-frame-inner"><img src="%s" class="%s snap-decorative-img" alt="%s" loading="lazy"%s style="%s"></div></div>',
                        $align,
                        $width,
                        $full_src,
                        $classes,
                        snap_alt_attr($asset['alt'] ?? null, $asset['name'] ?? ''),
                        $dimensions,
                        $border_css
                    );
                }

                return sprintf(
                    '<div class="snap-inline-frame align-%s" style="--snap-image-width:%d%%"><div class="ip-ascii-frame-inner"><img src="%s" class="%s" alt="%s" loading="lazy" data-lightbox-src="%s"%s%s style="cursor:zoom-in;%s"></div></div>',
                    $align,
                    $width,
                    $full_src,
                    $classes,
                    snap_alt_attr($asset['alt'] ?? null, $asset['name'] ?? ''),
                    htmlspecialchars($full_url),
                    $caption_attr,
                    $dimensions,
                    $border_css
                );
            },
            $content
        );
    }

    // =========================================================================
    //  ATTRIBUTE PARSER HELPER
    // =========================================================================

    /**
     * Parse key="value" or key='value' pairs from a shortcode tag string.
     * Returns an associative array. Keys are lowercased.
     */
    private function parseAttrs(string $tag_str): array {
        $attrs = [];
        preg_match_all('/(\w[\w-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag_str, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $attrs[strtolower($match[1])] = $match[2] !== '' ? $match[2] : ($match[3] ?? '');
        }
        return $attrs;
    }

    // =========================================================================
    //  LAYOUT SHORTCODES (Phase 1b — before autoParagraph)
    // =========================================================================

    /**
     * Parse [card-grid cols="N" canvas="light|dark"]
     *   [card label="" title="" tagline=""]body[/card]
     * [/card-grid]
     */
    private function parseCardGrids(string $content): string {
        return preg_replace_callback(
            '/\[card-grid([^\]]*)\](.*?)\[\/card-grid\]/si',
            function ($matches) {
                $attrs  = $this->parseAttrs($matches[1]);
                $cols   = max(2, min(4, (int) ($attrs['cols'] ?? 3)));
                $canvas = ($attrs['canvas'] ?? '') === 'dark' ? 'dark' : 'light';
                $inner  = $matches[2];

                $cards_html = '';
                preg_match_all('/\[card([^\]]*)\](.*?)\[\/card\]/si', $inner, $cards, PREG_SET_ORDER);
                foreach ($cards as $card) {
                    $ca      = $this->parseAttrs($card[1]);
                    $label   = htmlspecialchars($ca['label']   ?? '');
                    $title   = htmlspecialchars($ca['title']   ?? '');
                    $tagline = htmlspecialchars($ca['tagline'] ?? '');
                    $body    = $this->autoParagraph(trim($card[2]));

                    $cards_html .= '<div class="snap-card">' . "\n";
                    if ($label   !== '') $cards_html .= '  <div class="snap-card-label">'   . $label   . '</div>' . "\n";
                    if ($title   !== '') $cards_html .= '  <h3 class="snap-card-title">'    . $title   . '</h3>'  . "\n";
                    if ($tagline !== '') $cards_html .= '  <div class="snap-card-tagline">' . $tagline . '</div>' . "\n";
                    $cards_html .= '  <div class="snap-card-body">' . $body . '</div>' . "\n";
                    $cards_html .= '</div>' . "\n";
                }

                return '<div class="snap-card-grid snap-card-grid--cols-' . $cols
                    . ' snap-card-grid--' . $canvas . '">' . "\n"
                    . $cards_html . '</div>';
            },
            $content
        );
    }

    /**
     * Parse [accent-grid cols="N"]
     *   [accent-card title=""]body[/accent-card]
     * [/accent-grid]
     */
    private function parseAccentGrids(string $content): string {
        return preg_replace_callback(
            '/\[accent-grid([^\]]*)\](.*?)\[\/accent-grid\]/si',
            function ($matches) {
                $attrs = $this->parseAttrs($matches[1]);
                $cols  = max(2, min(4, (int) ($attrs['cols'] ?? 3)));
                $inner = $matches[2];

                $cards_html = '';
                preg_match_all('/\[accent-card([^\]]*)\](.*?)\[\/accent-card\]/si', $inner, $cards, PREG_SET_ORDER);
                foreach ($cards as $card) {
                    $ca    = $this->parseAttrs($card[1]);
                    $title = htmlspecialchars($ca['title'] ?? '');
                    $body  = trim($card[2]);

                    $cards_html .= '<div class="snap-accent-card">' . "\n";
                    if ($title !== '') $cards_html .= '  <h3 class="snap-accent-card-title">' . $title . '</h3>' . "\n";
                    $cards_html .= '  <div class="snap-accent-card-body">' . $body . '</div>' . "\n";
                    $cards_html .= '</div>' . "\n";
                }

                return '<div class="snap-accent-grid snap-accent-grid--cols-' . $cols . '">' . "\n"
                    . $cards_html . '</div>';
            },
            $content
        );
    }

    /**
     * Parse [feature-box title=""]item one|item two|item three[/feature-box]
     * Dark box with heading and checkmark list. Items are pipe-separated.
     */
    private function parseFeatureBoxes(string $content): string {
        return preg_replace_callback(
            '/\[feature-box([^\]]*)\](.*?)\[\/feature-box\]/si',
            function ($matches) {
                $attrs = $this->parseAttrs($matches[1]);
                $title = htmlspecialchars($attrs['title'] ?? '');
                $items = array_filter(array_map('trim', explode('|', $matches[2])));

                $html  = '<div class="snap-feature-box">' . "\n";
                if ($title !== '') $html .= '  <h3 class="snap-feature-box-title">' . $title . '</h3>' . "\n";
                $html .= '  <ul class="snap-list snap-list--check snap-list--inverted">' . "\n";
                foreach ($items as $item) {
                    $html .= '    <li>' . htmlspecialchars($item) . '</li>' . "\n";
                }
                $html .= '  </ul>' . "\n";
                $html .= '</div>';
                return $html;
            },
            $content
        );
    }

    /**
     * Parse [bio img="" name="" role=""]text[/bio]
     * Portrait + name + role + bio copy. Portrait omitted if img is empty.
     */
    private function parseBios(string $content): string {
        return preg_replace_callback(
            '/\[bio([^\]]*)\](.*?)\[\/bio\]/si',
            function ($matches) {
                $attrs = $this->parseAttrs($matches[1]);
                $img   = htmlspecialchars($attrs['img']  ?? '');
                $name  = htmlspecialchars($attrs['name'] ?? '');
                $role  = htmlspecialchars($attrs['role'] ?? '');
                $text  = trim($matches[2]);

                $html  = '<div class="snap-bio">' . "\n";
                if ($img !== '') {
                    $html .= '  <div class="snap-bio-portrait">'
                           . '<img src="' . $img . '" alt="' . $name . '" loading="lazy">'
                           . '</div>' . "\n";
                }
                $html .= '  <div class="snap-bio-copy">' . "\n";
                if ($name !== '') $html .= '    <div class="snap-bio-name">' . $name . '</div>' . "\n";
                if ($role !== '') $html .= '    <div class="snap-bio-role">' . $role . '</div>' . "\n";
                $html .= '    <div class="snap-bio-text">' . $text . '</div>' . "\n";
                $html .= '  </div>' . "\n";
                $html .= '</div>';
                return $html;
            },
            $content
        );
    }

    // =========================================================================
    //  PROSE SHORTCODES (Phase 6c — after autoParagraph)
    // =========================================================================

    /**
     * Parse [lede]text[/lede] — large grey introductory paragraph.
     */
    private function parseLede(string $content): string {
        return preg_replace(
            '/\[lede\](.*?)\[\/lede\]/si',
            '<p class="snap-lede">$1</p>',
            $content
        );
    }

    /**
     * Parse [callout]text[/callout] — red left-border info box.
     * Inner content is auto-paragraphed.
     */
    private function parseCallout(string $content): string {
        return preg_replace_callback(
            '/\[callout\](.*?)\[\/callout\]/si',
            function ($m) {
                return '<div class="snap-callout">' . $this->autoParagraph(trim($m[1])) . '</div>';
            },
            $content
        );
    }

    /**
     * Parse [kicker]text[/kicker] — small uppercase label above a heading.
     */
    private function parseKicker(string $content): string {
        return preg_replace(
            '/\[kicker\](.*?)\[\/kicker\]/si',
            '<div class="snap-kicker">$1</div>',
            $content
        );
    }

    /**
     * Parse [dict word="" phon="" pos=""]definition[/dict]
     * Full-width dictionary-definition interstitial. phon and pos are optional.
     */
    private function parseDictPull(string $content): string {
        return preg_replace_callback(
            '/\[dict([^\]]*)\](.*?)\[\/dict\]/si',
            function ($m) {
                $attrs = $this->parseAttrs($m[1]);
                $word  = htmlspecialchars($attrs['word'] ?? '');
                $phon  = htmlspecialchars($attrs['phon'] ?? '');
                $pos   = htmlspecialchars($attrs['pos']  ?? '');
                $def   = trim($m[2]);

                $meta  = '';
                if ($word !== '') $meta .= '<span class="snap-dict-word">' . $word . '</span>';
                if ($phon !== '') $meta .= '<span class="snap-dict-phon">/' . $phon . '/</span>';
                if ($pos  !== '') $meta .= '<span class="snap-dict-pos">' . $pos . '</span>';
                if ($meta !== '') $meta .= '<br>';

                return '<div class="snap-dict-pull"><div class="snap-dict-inner">'
                    . $meta . $def
                    . '</div></div>';
            },
            $content
        );
    }

    /**
     * Parse [list bullet="check|arrow"]item one|item two[/list]
     * Styled unordered list. Items are pipe-separated. Defaults to check.
     */
    private function parseSnapList(string $content): string {
        return preg_replace_callback(
            '/\[list([^\]]*)\](.*?)\[\/list\]/si',
            function ($m) {
                $attrs  = $this->parseAttrs($m[1]);
                $bullet = ($attrs['bullet'] ?? '') === 'arrow' ? 'arrow' : 'check';
                $items  = array_filter(array_map('trim', explode('|', $m[2])));

                $html = '<ul class="snap-list snap-list--' . $bullet . '">' . "\n";
                foreach ($items as $item) {
                    $html .= '<li>' . htmlspecialchars($item) . '</li>' . "\n";
                }
                $html .= '</ul>';
                return $html;
            },
            $content
        );
    }

    /**
     * Parse [btn href="" style="primary|secondary"]label[/btn]
     * CTA button. Renders as <span> when href is empty.
     */
    private function parseSnapBtn(string $content): string {
        return preg_replace_callback(
            '/\[btn([^\]]*)\](.*?)\[\/btn\]/si',
            function ($m) {
                $attrs  = $this->parseAttrs($m[1]);
                $href   = htmlspecialchars($attrs['href'] ?? '');
                $style  = ($attrs['style'] ?? '') === 'secondary' ? 'secondary' : 'primary';
                $label  = trim($m[2]);
                $class  = 'snap-btn snap-btn--' . $style;

                return $href !== ''
                    ? '<a href="' . $href . '" class="' . $class . '">' . $label . '</a>'
                    : '<span class="' . $class . '">' . $label . '</span>';
            },
            $content
        );
    }
}

// ===== SNAPSMACK EOF =====
