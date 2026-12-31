<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

require_once __DIR__ . '/search-engine.php';

/**
 * The only unauthenticated content repository. Every method is public-only,
 * uses explicit columns, and applies state and publication-time constraints at
 * the database boundary. Administrative reads belong elsewhere.
 */
final class SnapPublicRepository
{
    public function __construct(private PDO $pdo) {}

    private function all(string $sql, array $params = []): array {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function one(string $sql, array $params = []): ?array {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    // ─── PORTFOLIO VISIBILITY ────────────────────────────────────────────────
    //
    // ONE definition of each exclusion, shared by every surface, because a
    // listing and the count beside it MUST carry the identical predicate. When
    // they drift the count says 100, the list yields 80, and endless scroll
    // never completes -- an archive stuck part-way is the same defect as one
    // stuck on page one.
    //
    // WHY THESE TOLERATE A MISSING COLUMN. snap_schema_sync() is called from
    // exactly one place: core/updater.php:1588, inside
    // updater_run_migrations(), which is reached only from smack-update.php
    // and core/multisite-api.php. So the columns arrive when an UPDATE is RUN
    // -- not on login, and not on a SMACKBACK pass. (I told Codex otherwise
    // and he asked me to trace it; login and SMACKBACK call
    // core/installer-cleanup.php, which is a different chain entirely.) So a
    // site can be running
    // updated core files against a database that has not gained these columns
    // yet, and an unconditional `AND p.exclude_from_archive = 0` would be an
    // "Unknown column" fatal on a public page. That is not hypothetical: it is
    // recorded at core/threeacross-api.php:907 as the cause of fleet-wide
    // "Unknown column 'fedi_enabled'" 500s on sites that never ran FEDIVERSE.
    // So each helper returns an EMPTY STRING when the column is absent.
    //
    // Absent means NOT FILTERED, deliberately. Hiding nothing is a visible,
    // reversible cosmetic regression; a 500 takes the site down. But absence is
    // never silent -- visibilityFlagsPresent() reports it so an admin or health
    // page can say so out loud, and a test asserts the fallback rather than
    // leaving it to be discovered.
    //
    // NO DDL HERE. These run on unauthenticated page views. ALTER needs DDL
    // rights, implicit-commits, and has no business on a reader's request.
    // The sync path (login, SMACKBACK, update) owns adding the columns.

    /** The visibility flags, so the admin side validates against this list
     *  rather than keeping its own copy to drift. portfolio_post is NOT here:
     *  it is a designation and filters nothing. */
    public const VISIBILITY_FLAGS = [
        'exclude_from_archive',
        'exclude_from_search',
        'exclude_from_feed',
    ];

    /** Per-request cache of which flags the live database actually has. */
    private ?array $flagsPresent = null;

    /** complete | partial | absent | undetermined. See schemaState(). */
    private ?string $schemaState = null;

    /**
     * Measured, not assumed: which VISIBILITY_FLAGS exist on snap_posts.
     *
     * Asked by SELECTING the columns with a false WHERE, not by reading
     * INFORMATION_SCHEMA. The first version of this used INFORMATION_SCHEMA and
     * its own regression test caught it: that view is MySQL/MariaDB only, so on
     * any other engine the probe threw and silently reported every column
     * absent -- a feature that would have appeared to work and filtered
     * nothing. A SELECT ... WHERE 0 is answered by every engine, returns no
     * rows, and asks the question that actually matters, which is whether a
     * query naming these columns can be prepared at all.
     *
     * One statement in the normal case. Only a failure costs a second pass, and
     * then only to find which subset exists, so a half-applied schema still
     * filters on the flags it does have.
     */
    public function visibilityFlagsPresent(): array {
        if ($this->flagsPresent !== null) return $this->flagsPresent;

        $cols = implode(', ', array_map(
            static fn(string $f): string => "`{$f}`",
            self::VISIBILITY_FLAGS
        ));
        if ($this->columnsSelectable($cols) === true) {
            $this->schemaState = 'complete';
            return $this->flagsPresent = self::VISIBILITY_FLAGS;
        }

        $present = [];
        $undetermined = 0;
        foreach (self::VISIBILITY_FLAGS as $flag) {
            $answer = $this->columnsSelectable("`{$flag}`");
            if ($answer === true)      $present[] = $flag;
            elseif ($answer === null)  $undetermined++;
        }
        $this->schemaState = $undetermined > 0
            ? ($present ? 'partial' : 'undetermined')
            : ($present ? 'partial' : 'absent');
        return $this->flagsPresent = $present;
    }

    /**
     * Three answers, not two: TRUE selectable, FALSE genuinely unknown-column,
     * NULL the database could not tell us.
     *
     * Only an unknown-column error is evidence that a column is missing. A
     * connection failure or a revoked privilege is a different fact and gets
     * NULL, so nothing downstream can report "schema not applied" when what
     * actually happened was "the database would not answer".
     *
     * MySQL/MariaDB unknown column is SQLSTATE 42S22 (errno 1054). SQLite
     * reports HY000 with "no such column". Anything else is not a schema
     * answer.
     */
    /** null until asked. See mediumThumbSelect(). */
    private ?bool $mediumThumbColumn = null;
    /** SS-1643: cached answer to "does snap_images have img_date_posted?" */
    private ?bool $postedDateColumn = null;

    /**
     * ',img_thumb_medium' if that column can be selected, '' if it cannot.
     *
     * SS-1386 adds the ~600px m_ derivative and records its path in a new
     * snap_images column. THE GRID SELECT LISTS IN THIS FILE ARE EXPLICIT,
     * NOT SELECT *, so naming a column a site does not have turns every
     * archive page into Unknown column -- on 25 live sites at once. The
     * canonical schema, install.php and the shared ingest all add it, but a
     * site deployed by direct code copy bypasses the updater's diff, which is
     * how hekeepsdroningon.ca lost the 0.7.393 fedi columns.
     *
     * So it is ASKED, by the same SELECT ... WHERE 0 probe
     * visibilityFlagsPresent() uses and for the same reason: that probe is
     * answered by every engine, where INFORMATION_SCHEMA is MySQL and MariaDB
     * only. One statement per request, memoised. A site without the column
     * simply gets no m_ candidate and the grid serves a_, which is the
     * documented fallback rather than a failure.
     *
     * @param string $prefix Table alias used by the calling query ('i.' or '').
     */
    /**
     * SS-1643. ",<prefix>img_date_posted" where the column exists, '' where it
     * does not.
     *
     * THIS IS NOT CAUTION, IT IS A MEASURED NEAR-MISS. Selecting the column
     * unconditionally made tests/images-page-renders-fixture.php die with
     * "no such column: i.img_date_posted" -- and that fixture is standing in
     * for every install whose schema has not been synced yet. The code of a
     * release reaches a site before anyone has run an import there, so the
     * defensive ALTER on the import path cannot be relied on to have fired.
     * An unguarded column reference here would have taken out the public
     * archive page on any site in that state.
     *
     * Same shape as mediumThumbSelect() below, deliberately: this file already
     * had the answer to "an optional column on a shared public read".
     */
    private function postedDateSelect(string $prefix = ''): string {
        if ($this->postedDateColumn === null) {
            $this->postedDateColumn =
                ($this->imagesColumnSelectable('`img_date_posted`') === true);
        }
        return $this->postedDateColumn ? ",{$prefix}img_date_posted" : '';
    }

    private function mediumThumbSelect(string $prefix = ''): string {
        if ($this->mediumThumbColumn === null) {
            $this->mediumThumbColumn =
                ($this->imagesColumnSelectable('`img_thumb_medium`') === true);
        }
        return $this->mediumThumbColumn ? ",{$prefix}img_thumb_medium" : '';
    }

    /** As columnsSelectable(), against snap_images. */
    private function imagesColumnSelectable(string $columnList): ?bool {
        try {
            $stmt = $this->pdo->prepare("SELECT {$columnList} FROM snap_images WHERE 0");
            $stmt->execute();
            $stmt->fetchAll();
            return true;
        } catch (Throwable $e) {
            return $this->looksLikeUnknownColumn($e) ? false : null;
        }
    }

    private function columnsSelectable(string $columnList): ?bool {
        try {
            $stmt = $this->pdo->prepare("SELECT {$columnList} FROM snap_posts WHERE 0");
            $stmt->execute();
            $stmt->fetchAll();
            return true;
        } catch (Throwable $e) {
            return $this->looksLikeUnknownColumn($e) ? false : null;
        }
    }

    private function looksLikeUnknownColumn(Throwable $e): bool {
        $state = $e instanceof PDOException ? (string)$e->getCode() : '';
        if ($state === '42S22') return true;
        $msg = strtolower($e->getMessage());
        if (str_contains($msg, 'no such column')) return true;      // SQLite
        if (str_contains($msg, 'unknown column')) return true;      // MySQL text
        return false;
    }

    /**
     * True when every EXCLUSION flag is present.
     *
     * This does NOT certify that the admin save path is ready: portfolio_post
     * is a fifth column and is not in VISIBILITY_FLAGS, because it filters
     * nothing. Codex raised that in review -- a save form writing five columns
     * cannot take a four-column answer as its go-ahead. Use
     * designationAvailable() for the fifth, or portfolioSchemaReady() for both.
     */
    public function visibilityFlagsComplete(): bool {
        return $this->schemaState() === 'complete'
            && count($this->visibilityFlagsPresent()) === count(self::VISIBILITY_FLAGS);
    }

    /** Is the portfolio_post DESIGNATION column available? Asked separately
     *  because it is not an exclusion and never appears in a WHERE clause. */
    public function designationAvailable(): bool {
        return $this->columnsSelectable('`portfolio_post`') === true;
    }

    /**
     * Are the primary album and category columns available?
     *
     * Separate again, and for the same reason the designation is separate: they
     * are not exclusions and never appear in an exclusion WHERE clause. They
     * exist so a post can build ONE canonical album/category/slug URL when a
     * photograph belongs to several albums.
     *
     * The owner picks them. SS-1185 requires the choice to be deterministic,
     * and an automatic choice -- lowest id, alphabetical -- is only
     * deterministic until somebody adds an album, at which point a live URL
     * changes by itself and a shared link breaks.
     */
    public function primaryTaxonomyAvailable(): bool {
        return $this->columnsSelectable('`primary_album_id`, `primary_category_id`') === true;
    }

    /**
     * Everything an admin save of the portfolio controls needs: the three
     * exclusion flags, the designation, and the two primary-taxonomy columns.
     *
     * It grew from four columns to six as the feature did, which is exactly why
     * Codex asked for a single gate rather than checking columns himself -- a
     * form that writes six columns must not be certified by an answer about
     * four. Gate the save on THIS, and nothing finer.
     */
    public function portfolioSchemaReady(): bool {
        return $this->visibilityFlagsComplete()
            && $this->designationAvailable()
            && $this->primaryTaxonomyAvailable();
    }

    /**
     * WHY THERE IS A THIRD STATE. The first version of columnsSelectable()
     * caught every Throwable and reported "absent". Codex's review caught it:
     * a connection drop, a revoked SELECT privilege or any other query failure
     * is NOT evidence that a column is missing, and silently treating it as
     * such would turn filtering off across a whole site while reporting a
     * tidy, wrong answer about why.
     *
     *   'complete'     every exclusion column answered a query
     *   'partial'      some did, some are genuinely unknown-column
     *   'absent'       all genuinely unknown-column: schema not applied yet
     *   'undetermined' the database could not answer at all
     *
     * All four behave the same way at the query boundary -- no filtering,
     * never a fatal on a reader's page -- but they must not be CONFUSED, and
     * 'undetermined' must never be read as "the feature is not installed" or
     * allow anything to claim a save succeeded.
     */
    public function schemaState(): string {
        $this->visibilityFlagsPresent();
        return $this->schemaState ?? 'undetermined';
    }

    /**
     * POST-KEYED surfaces: the listing already selects FROM snap_posts, so the
     * flag is a column on the row being listed. Returns '' when unsupported.
     *
     * $alias is the snap_posts alias in the caller's query ('' for an
     * unaliased `FROM snap_posts`).
     */
    public function postFilter(string $flag, string $alias = 'p'): string {
        if (!in_array($flag, $this->visibilityFlagsPresent(), true)) return '';
        $col = $this->qualify($alias, $flag);
        return " AND {$col} = 0";
    }

    /**
     * IMAGE-KEYED surfaces: the archive, the taxonomy counts and the images
     * half of search all select FROM snap_images. A post-level flag cannot
     * reach them except through the snap_post_images pivot.
     *
     * THE QUALIFYING-OWNER RULE, which is not the obvious one. An image can
     * belong to several posts. Hiding it because ANY owner is excluded would
     * make a photograph vanish from the archive merely because it also appears
     * on a portfolio page. And counting a DRAFT owner as a reason to keep it
     * visible would let unpublished content decide what the public sees.
     *
     * So: only a PUBLISHED, CURRENTLY VISIBLE post counts as an owner at all.
     * The image is hidden when it has at least one such owner and EVERY one of
     * them is excluded. An image with no qualifying owner is never touched by
     * this feature, which leaves orphan and legacy photographs exactly as they
     * are today.
     *
     * Both ownership routes are considered: the snap_post_images pivot and the
     * legacy nullable snap_images.post_id. Considering only the pivot would let
     * a legacy-linked image slip through.
     *
     * This is ANDed on top of the existing img_status / img_date filters. It
     * never replaces them.
     */
    public function imageFilter(string $flag, string $imageAlias = 'i'): string {
        if (!in_array($flag, $this->visibilityFlagsPresent(), true)) return '';
        $img = $imageAlias === '' ? 'snap_images' : $imageAlias;
        // INDEX-SEEKABLE REWRITE (987D, CT110 outage). The original nested an
        // EXISTS over snap_posts AROUND an EXISTS over snap_post_images, so for
        // every image row the planner scanned every published post and then the
        // pivot per pair -- images x posts, cubic with the pivot inside. Measured
        // at 280-363s per archive COUNT on the fleet DB. This is logically the
        // SAME qualifying-owner rule, flattened so each test is an index seek:
        // the pivot route becomes snap_post_images(image_id) -> snap_posts(PK),
        // and the legacy snap_images.post_id route becomes its own PK lookup.
        //   EXISTS vp (published AND (pivot(img,vp) OR img.post_id=vp))
        //     == EXISTS(pivot->published post) OR EXISTS(published post = img.post_id)
        // (distributing the existential over the OR -- identical result set).
        $published = "vp.status = 'published' AND vp.created_at <= NOW()";
        // Has at least one published owner (by either ownership route).
        $ownerPublished = "(
                EXISTS (SELECT 1 FROM snap_post_images vfpi
                          JOIN snap_posts vp ON vp.id = vfpi.post_id
                         WHERE vfpi.image_id = {$img}.id AND {$published})
             OR EXISTS (SELECT 1 FROM snap_posts vp
                         WHERE vp.id = {$img}.post_id AND {$published})
            )";
        // Has at least one published owner that does NOT exclude it.
        $ownerVisible = "(
                EXISTS (SELECT 1 FROM snap_post_images vgpi
                          JOIN snap_posts vp ON vp.id = vgpi.post_id
                         WHERE vgpi.image_id = {$img}.id AND {$published} AND vp.{$flag} = 0)
             OR EXISTS (SELECT 1 FROM snap_posts vp
                         WHERE vp.id = {$img}.post_id AND {$published} AND vp.{$flag} = 0)
            )";
        // Hidden only if a qualifying owner exists AND none of them is visible.
        return " AND NOT ({$ownerPublished} AND NOT {$ownerVisible})";
    }

    private function qualify(string $alias, string $column): string {
        return $alias === '' ? "`{$column}`" : "{$alias}.`{$column}`";
    }

    public function photographBySlug(string $slug): ?array {
        return $this->one(
            "SELECT id,img_title,img_slug,img_description,img_alt,img_film,img_license,img_date,
                    img_file,img_download_url,img_width,img_height,img_orientation,allow_comments,
                    allow_download,download_url,img_thumb_square,img_thumb_aspect,img_display_options,
                    img_color_mode,img_exif,img_source_file,img_source_url,post_id,sort_order,is_sensitive,content_warning,
                    (SELECT pi.img_focus_x FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_focus_x,
                    (SELECT pi.img_focus_y FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_focus_y,
                    (SELECT pi.img_zoom FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_zoom
             FROM snap_images
             WHERE img_slug=? AND img_status='published' AND img_date <= NOW() LIMIT 1",
            [$slug]
        );
    }

    public function photographById(int $id): ?array {
        return $this->one(
            "SELECT id,img_title,img_slug,img_description,img_alt,img_film,img_license,img_date,
                    img_file,img_download_url,img_width,img_height,img_orientation,allow_comments,
                    allow_download,download_url,img_thumb_square,img_thumb_aspect,img_display_options,
                    img_color_mode,img_exif,img_source_file,img_source_url,post_id,sort_order,is_sensitive,content_warning,
                    (SELECT pi.img_focus_x FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_focus_x,
                    (SELECT pi.img_focus_y FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_focus_y,
                    (SELECT pi.img_zoom FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_zoom
             FROM snap_images
             WHERE id=? AND img_status='published' AND img_date <= NOW() LIMIT 1",
            [$id]
        );
    }

    /** Minimal cover lookup used by story routing on every supported schema. */
    public function photographPathById(int $id): string {
        $row = $this->one(
            "SELECT img_file FROM snap_images
             WHERE id=? AND img_status='published' AND img_date <= NOW() LIMIT 1",
            [$id]
        );
        return trim((string)($row['img_file'] ?? ''));
    }

    /** Narrow read for an optional responsive long-form cover. */
    public function photographDisplaySourceById(int $id): ?array {
        return $this->one(
            "SELECT img_file,img_thumb_aspect,img_width,img_height FROM snap_images
             WHERE id=? AND img_status='published' AND img_date <= NOW() LIMIT 1",
            [$id]
        );
    }

    public function postBySlug(string $slug, ?string $type = null): ?array {
        $typeSql = $type === null ? '' : ' AND post_type=?';
        $params = $type === null ? [$slug] : [$slug, $type];
        return $this->one(
            "SELECT id,title,slug,post_type,created_at,allow_comments,content,colophon,user_id,
                    signature_image_id,featured_image_id
             FROM snap_posts
             WHERE slug=?{$typeSql} AND status='published' AND created_at <= NOW() LIMIT 1",
            $params
        );
    }

    public function postById(int $id, ?string $type = null): ?array {
        $typeSql = $type === null ? '' : ' AND post_type=?';
        $params = $type === null ? [$id] : [$id, $type];
        return $this->one(
            "SELECT id,title,slug,post_type,created_at,allow_comments,content,colophon,user_id,
                    signature_image_id,featured_image_id
             FROM snap_posts
             WHERE id=?{$typeSql} AND status='published' AND created_at <= NOW() LIMIT 1",
            $params
        );
    }

    /** Read the assigned writer's display name for a published entry. */
    public function postAuthorDisplayName(int $postId): string {
        if ($postId <= 0) return '';
        try {
            $row = $this->one(
                "SELECT u.display_name FROM snap_posts p
                 JOIN snap_users u ON u.id=p.user_id
                 WHERE p.id=? AND p.status='published' AND p.created_at <= NOW() LIMIT 1",
                [$postId]
            );
            return trim((string)($row['display_name'] ?? ''));
        } catch (PDOException $e) {
            // Older schemas may not have a public display name yet.
            return '';
        }
    }

    /** Read the assigned photographer's display name for a published image. */
    public function photographAuthorDisplayName(int $imageId): string {
        if ($imageId <= 0) return '';
        try {
            $row = $this->one(
                "SELECT u.display_name FROM snap_images i
                 JOIN snap_users u ON u.id=i.user_id
                 WHERE i.id=? AND i.img_status='published' AND i.img_date <= NOW() LIMIT 1",
                [$imageId]
            );
            return trim((string)($row['display_name'] ?? ''));
        } catch (PDOException $e) {
            // Older installs can lack the photographer or display-name column.
            return '';
        }
    }

    /** Display-ready names for the public Photographer filter. */
    public function publicPhotographers(): array {
        try {
            $rows = $this->all(
                "SELECT u.id, TRIM(u.display_name) AS label FROM snap_users u
                 WHERE u.display_name IS NOT NULL AND EXISTS (
                     SELECT 1 FROM snap_images i WHERE i.user_id=u.id
                     AND i.img_status='published' AND i.img_date <= NOW()
                 )
                 ORDER BY label, u.id"
            );
        } catch (PDOException $e) {
            // An older schema may not yet store the public name or photographer.
            return [];
        }

        $photographers = [];
        foreach ($rows as $row) {
            $label = trim((string)$row['label']);
            if ($label !== '') $photographers[] = ['id' => (int)$row['id'], 'label' => $label];
        }
        return $photographers;
    }

    public function photographsForPost(int $postId): array {
        return $this->all(
            "SELECT i.id,i.img_title,i.img_slug,i.img_description,i.img_alt,i.img_date,i.img_file,
                    i.img_width,i.img_height,i.img_orientation,i.img_thumb_square,i.img_thumb_aspect,i.img_display_options,
                    pi.sort_position,pi.is_cover,pi.img_size_pct,pi.img_border_px,pi.img_border_color,
                    pi.img_bg_color,pi.img_shadow,pi.img_focus_x,pi.img_focus_y,pi.img_zoom
             FROM snap_post_images pi JOIN snap_images i ON i.id=pi.image_id
             WHERE pi.post_id=? AND pi.sort_position >= 0
               AND i.img_status='published' AND i.img_date <= NOW()
             ORDER BY pi.sort_position ASC",
            [$postId]
        );
    }

    public function photographLanding(int $limit, int $offset = 0): array {
        $med = $this->mediumThumbSelect('');
        return $this->all(
            "SELECT id,img_title,img_slug,img_description,img_alt,img_date,img_file,img_width,img_height,
                    img_thumb_square,img_thumb_aspect{$med},img_color_mode,post_id,sort_order,
                    (SELECT pi.img_size_pct FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_size_pct,
                    (SELECT pi.img_border_px FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_border_px,
                    (SELECT pi.img_border_color FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_border_color,
                    (SELECT pi.img_bg_color FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_bg_color,
                    (SELECT pi.img_shadow FROM snap_post_images pi WHERE pi.image_id=snap_images.id ORDER BY pi.is_cover DESC,pi.sort_position ASC LIMIT 1) AS img_shadow,
                    (SELECT p.post_img_size_pct FROM snap_posts p WHERE p.id=snap_images.post_id AND p.status='published' AND p.created_at <= NOW() LIMIT 1) AS post_img_size_pct,
                    (SELECT p.post_border_px FROM snap_posts p WHERE p.id=snap_images.post_id AND p.status='published' AND p.created_at <= NOW() LIMIT 1) AS post_border_px,
                    (SELECT p.post_border_color FROM snap_posts p WHERE p.id=snap_images.post_id AND p.status='published' AND p.created_at <= NOW() LIMIT 1) AS post_border_color,
                    (SELECT p.post_bg_color FROM snap_posts p WHERE p.id=snap_images.post_id AND p.status='published' AND p.created_at <= NOW() LIMIT 1) AS post_bg_color,
                    (SELECT p.post_shadow FROM snap_posts p WHERE p.id=snap_images.post_id AND p.status='published' AND p.created_at <= NOW() LIMIT 1) AS post_shadow,
                    (SELECT COUNT(*) FROM snap_post_images pi WHERE pi.post_id=snap_images.post_id AND pi.sort_position >= 0) AS image_count
             FROM snap_images
             WHERE img_status='published' AND img_date <= NOW()
             ORDER BY CASE WHEN sort_order>0 THEN 1 ELSE 0 END ASC,sort_order ASC,id DESC
             LIMIT ? OFFSET ?",
            [max(1, min(100, $limit)), max(0, $offset)]
        );
    }

    /**
     * GRAMOFSMACK landing contract: one ordered tile per published post, using
     * the post's declared cover and retaining carousel/trigram presentation
     * metadata. This is the bounded CMS equivalent of THE GRID's known-good
     * landing query; returning photographs here would split carousels apart.
     */
    public function carouselPostLanding(int $limit = 5000, int $offset = 0): array {
        $px = $this->postFilter('exclude_from_archive', 'p');
        return $this->all(
            "SELECT p.id AS post_id,p.title,p.slug AS post_slug,p.post_type,p.trigram_id,
                    p.created_at,p.sort_order,p.post_img_size_pct,p.post_border_px,
                    p.post_border_color,p.post_bg_color,p.post_shadow,
                    i.id AS img_id,i.img_file,i.img_thumb_square,i.img_thumb_aspect,
                    i.img_width,i.img_height,i.img_orientation,i.img_slug,i.img_title,i.img_alt,
                    pi.img_size_pct,pi.img_border_px,pi.img_border_color,pi.img_bg_color,
                    pi.img_shadow,pi.img_focus_x,pi.img_focus_y,pi.img_zoom,
                    (SELECT COUNT(*) FROM snap_post_images spi
                     WHERE spi.post_id=p.id AND spi.sort_position>=0) AS image_count,
                    CASE WHEN tg.post_id_1=p.id THEN 1 WHEN tg.post_id_2=p.id THEN 2
                         WHEN tg.post_id_3=p.id THEN 3 ELSE NULL END AS trigram_slot,
                    tg.orientation AS trigram_orientation
             FROM snap_posts p
             JOIN snap_post_images pi ON pi.post_id=p.id AND pi.is_cover=1
             JOIN snap_images i ON i.id=pi.image_id
             LEFT JOIN snap_trigrams tg ON tg.id=p.trigram_id
             WHERE p.status='published' AND p.created_at<=NOW(){$px}
               AND i.img_status='published' AND i.img_date<=NOW()
             ORDER BY CASE WHEN p.sort_order>0 THEN 1 ELSE 0 END ASC,
                      p.sort_order ASC,p.id DESC
             LIMIT ? OFFSET ?",
            [max(1, min(5000, $limit)), max(0, $offset)]
        );
    }

    /**
     * Lightweight complete inventory for CMS-owned justified layouts.
     *
     * A justified row cannot be paged correctly until the CMS has measured the
     * photographs which precede it: cutting the SQL result at an arbitrary item
     * count changes row boundaries and can make the rest of a large archive
     * unreachable.  Keep this read deliberately narrow and let the controller
     * expose only one bounded page of prepared rows to the skin.
     */
    public function justifiedPhotographFeed(): array {
        $med = $this->mediumThumbSelect('');
        return $this->all(
            "SELECT id,img_title,img_slug,img_alt,img_file,img_thumb_aspect{$med},img_width,img_height
             FROM snap_images
             WHERE img_status='published' AND img_date <= NOW()
             ORDER BY sort_order ASC,img_date DESC,id DESC"
        );
    }

    public function randomPhotographs(int $limit): array {
        return $this->all(
            "SELECT id,img_title,img_slug,img_alt,img_file,img_width,img_height,img_thumb_square,img_thumb_aspect,allow_comments
             FROM snap_images
             WHERE img_status='published' AND img_date <= NOW()
             ORDER BY RAND() LIMIT ?",
            [max(1, min(400, $limit))]
        );
    }

    /**
     * Bounded random sample of published non-trigram posts older than $cutoffMonths
     * for the GRAMOFSMACK Feed Rollback engine (SS-1846).
     */
    public function rollbackCandidates(int $cutoffMonths, array $excludeSlugs = [], int $limit = 12): array {
        $months = max(1, min(120, $cutoffMonths));
        $limit = max(1, min(24, $limit));
        $cutoffDt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify("-{$months} months")
            ->format('Y-m-d H:i:s');

        $cleanExcludes = [];
        foreach ($excludeSlugs as $s) {
            $s = trim((string)$s);
            if ($s !== '' && preg_match('/^[a-zA-Z0-9_-]{1,190}$/', $s) === 1) {
                $cleanExcludes[] = $s;
            }
            if (count($cleanExcludes) >= 120) break;
        }
        $cleanExcludes = array_values(array_unique($cleanExcludes));

        $driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowExpr = $driver === 'sqlite' ? "datetime('now')" : 'NOW()';
        $randExpr = $driver === 'sqlite' ? 'RANDOM()' : 'RAND()';
        $px = $this->postFilter('exclude_from_archive', 'p');

        $params = [$cutoffDt];
        $exclSql = '';
        if ($cleanExcludes) {
            $placeholders = implode(',', array_fill(0, count($cleanExcludes), '?'));
            $exclSql = " AND p.slug NOT IN ({$placeholders}) AND i.img_slug NOT IN ({$placeholders})";
            $params = array_merge($params, $cleanExcludes, $cleanExcludes);
        }
        $params[] = $limit;

        return $this->all(
            "SELECT p.id AS post_id, p.title, p.slug AS post_slug,
                    i.id AS img_id, i.img_slug, i.img_title, i.img_alt,
                    i.img_file, i.img_thumb_square, i.img_thumb_aspect,
                    (SELECT COUNT(*) FROM snap_post_images spi
                     WHERE spi.post_id=p.id AND spi.sort_position>=0) AS image_count
             FROM snap_posts p
             JOIN snap_post_images pi ON pi.post_id=p.id AND pi.is_cover=1
             JOIN snap_images i ON i.id=pi.image_id
             WHERE p.status='published' AND p.created_at <= ?{$px}
               AND p.trigram_id IS NULL
               AND i.img_status='published' AND i.img_date <= {$nowExpr}{$exclSql}
             ORDER BY {$randExpr}
             LIMIT ?",
            $params
        );
    }

    public function publicAssetsByIds(array $ids): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if (!$ids) return [];
        $ids = array_slice($ids, 0, 50);
        $rows = $this->all(
            'SELECT id,asset_name,asset_path FROM snap_assets WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        );
        $byId = [];
        foreach ($rows as $row) $byId[(int)$row['id']] = $row;
        $ordered = [];
        foreach ($ids as $assetId) if (isset($byId[$assetId])) $ordered[] = $byId[$assetId];
        return $ordered;
    }

    /** CMS-owned GAME ON pool: no trigram members and no carousel cover images. */
    public function gameOnPuzzlePhotographs(int $limit = 160): array {
        $px = $this->postFilter('exclude_from_archive', 'p');
        return $this->all(
            "SELECT i.id,i.img_title,i.img_slug,i.img_file,i.img_thumb_square,i.img_thumb_aspect,
                    pi.img_focus_x,pi.img_focus_y,pi.img_zoom,p.id AS post_id,p.title AS post_title,
                    COALESCE(ci.img_slug,i.img_slug) AS post_img_slug
             FROM snap_posts p
             JOIN snap_post_images pi ON pi.post_id=p.id AND pi.sort_position >= 0
             JOIN snap_images i ON i.id=pi.image_id
             LEFT JOIN snap_post_images cpi ON cpi.post_id=p.id AND cpi.is_cover=1
             LEFT JOIN snap_images ci ON ci.id=cpi.image_id
             WHERE p.status='published' AND p.created_at <= NOW() AND p.trigram_id IS NULL{$px}
               AND i.img_status='published' AND i.img_date <= NOW()
               AND i.img_thumb_square IS NOT NULL AND i.img_thumb_square <> ''
               AND NOT (pi.is_cover=1 AND (SELECT COUNT(*) FROM snap_post_images spi WHERE spi.post_id=p.id AND spi.sort_position >= 0)>1)
             ORDER BY i.id DESC LIMIT ?",
            [max(1, min(1000, $limit))]
        );
    }

    public function publishedPhotographCount(): int {
        $stmt = $this->pdo->query(
            "SELECT COUNT(id) FROM snap_images WHERE img_status='published' AND img_date <= NOW()"
        );
        return (int)$stmt->fetchColumn();
    }

    /**
     * Site-wide approved comment and like totals, for the profile stats row.
     *
     * PHOTOGRAM's mobile profile has rendered "Likes" and "Comments" with no
     * number beside them on every photoblog since the strict conversion: the
     * skin asked for like_count and comment_count, neither was in the bounded
     * response, and an absent field is an empty string. Sean's own reference
     * screenshot reads 9,975 Posts / 1 Likes / 1,909 Comments.
     *
     * Both tables are optional -- snap_likes in particular only exists where
     * the community engine has run -- so a missing table yields zero rather
     * than a fatal, exactly as the pre-conversion skin did.
     */
    public function approvedCommentCount(): int {
        try {
            return (int)$this->pdo->query(
                "SELECT COUNT(id) FROM snap_comments WHERE is_approved = 1 AND is_spam = 0"
            )->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function likeCount(): int {
        try {
            return (int)$this->pdo->query("SELECT COUNT(id) FROM snap_likes")->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function longformLanding(int $limit, int $offset = 0): array {
        $px = $this->postFilter('exclude_from_archive', 'p');
        $posts = $this->all(
            "SELECT p.id,p.title,p.slug,p.description,p.content,p.created_at,p.updated_at,p.featured_image_id,
                    i.img_file AS featured_image_path,i.img_thumb_aspect AS featured_thumb,
                    i.img_thumb_square AS featured_thumb_square,
                    i.img_width AS featured_width,i.img_height AS featured_height
             FROM snap_posts p LEFT JOIN snap_images i ON i.id=p.featured_image_id
               AND i.img_status='published' AND i.img_date <= NOW()
             WHERE p.post_type='longform' AND p.status='published' AND p.created_at <= NOW(){$px}
             ORDER BY p.created_at DESC, p.id DESC LIMIT ? OFFSET ?",
            [max(1, min(100, $limit)), max(0, $offset)]
        );
        foreach ($posts as &$post) {
            $rendition = $this->longformCoverRendition($post, 'featured_image_path');
            if ($rendition === null) continue;
            $post['featured_image_path'] = $rendition['img_file'];
            $post['featured_thumb'] = $rendition['img_file'];
            // The stored square derivative is of the unrotated source, so it
            // would show the cover the wrong way round. Take the rendition's own
            // square thumbnail ('' when it has none, and the feed falls back).
            $post['featured_thumb_square'] = (string)($rendition['img_thumb_square'] ?? '');
            $post['featured_width'] = $rendition['img_width'];
            $post['featured_height'] = $rendition['img_height'];
        }
        unset($post);
        return $posts;
    }

    private function longformCoverRendition(array $post, string $sourceKey): ?array {
        require_once __DIR__ . '/longform-image-rotation.php';
        return snapsmack_longform_cover_rendition((string)($post['content'] ?? ''),
            (int)($post['featured_image_id'] ?? 0), (string)($post[$sourceKey] ?? ''), dirname(__DIR__));
    }

    /**
     * SS-1211. The archive STANLEY and WRITING WITH IMPACT drew before the
     * strict-skin conversion (300fbff7, 28 Sep): one tile per published
     * long-form post that has a published featured photograph, newest first,
     * each tile linking to its post. The query is the one both skins'
     * preload.php ran, moved here unchanged except for the archive-exclusion
     * flag every other archive query here now honours.
     */
    public function archiveFeaturedPosts(int $categoryId = 0, int $albumId = 0, string $month = ''): array {
        $px = $this->postFilter('exclude_from_archive', 'p');
        [$tx, $params] = $this->featuredPostTaxonomyScope($categoryId, $albumId);
        // Kubrick's "Archives" month links: ?month=YYYY-MM, the post's own date.
        // A half-open range on the stored value works on MySQL and SQLite alike.
        $range = self::monthRange($month);
        if ($range !== null) {
            $tx .= ' AND p.created_at >= ? AND p.created_at < ?';
            array_push($params, $range[0], $range[1]);
        }
        $posts = $this->all(
            "SELECT p.id,p.title,p.slug,p.created_at,p.featured_image_id,p.content,
                    i.img_file,i.img_thumb_square,i.img_thumb_aspect,i.img_width,i.img_height
             FROM snap_posts p
             INNER JOIN snap_images i ON i.id=p.featured_image_id
             WHERE p.post_type='longform' AND p.status='published' AND i.img_status='published'
               AND p.created_at <= NOW() AND i.img_date <= NOW(){$px}{$tx}
             ORDER BY p.id DESC", $params
        );
        foreach ($posts as &$post) {
            $rendition = $this->longformCoverRendition($post, 'img_file');
            if ($rendition !== null) {
                $post = array_replace($post, $rendition);
                $post['cover_is_rotated'] = true;
            }
            unset($post['content']);
        }
        unset($post);
        return $posts;
    }

    /**
     * SS-1774/1775. A featured-posts archive (STANLEY, WRITING WITH IMPACT)
     * filtered to one category or album. A long-form post is IN a category
     * when the post itself carries it -- smack-post-long.php saves the
     * writer's picks to snap_post_cat_map / snap_post_album_map, and the
     * single-post page lists exactly those -- or when its featured photograph
     * does (snap_image_cat_map / snap_image_album_map, the PM's reading in
     * room 12180). Either counts; neither alone would match what a reader sees.
     */
    private function featuredPostTaxonomyScope(int $categoryId, int $albumId): array {
        $sql = '';
        $params = [];
        if ($categoryId > 0) {
            $sql .= " AND (EXISTS (SELECT 1 FROM snap_post_cat_map pc WHERE pc.post_id=p.id AND pc.cat_id=?)
                       OR EXISTS (SELECT 1 FROM snap_image_cat_map ic WHERE ic.image_id=i.id AND ic.cat_id=?))";
            array_push($params, $categoryId, $categoryId);
        }
        if ($albumId > 0) {
            $sql .= " AND (EXISTS (SELECT 1 FROM snap_post_album_map pa WHERE pa.post_id=p.id AND pa.album_id=?)
                       OR EXISTS (SELECT 1 FROM snap_image_album_map ia WHERE ia.image_id=i.id AND ia.album_id=?))";
            array_push($params, $albumId, $albumId);
        }
        return [$sql, $params];
    }

    /** [first instant, first instant of the next month] for a YYYY-MM, else null. */
    public static function monthRange(string $month): ?array {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m) !== 1) return null;
        $y = (int)$m[1]; $mo = (int)$m[2];
        $next = $mo === 12 ? sprintf('%04d-01', $y + 1) : sprintf('%04d-%02d', $y, $mo + 1);
        return [sprintf('%04d-%02d-01 00:00:00', $y, $mo), $next . '-01 00:00:00'];
    }

    /**
     * The months a featured-posts archive can be filtered to, newest first,
     * each with its post count -- the same posts archiveFeaturedPosts() shows.
     * SUBSTR on the stored date is the one month extraction both engines share.
     */
    public function featuredPostMonths(): array {
        $px = $this->postFilter('exclude_from_archive', 'p');
        return $this->all(
            "SELECT SUBSTR(p.created_at, 1, 7) AS month, COUNT(DISTINCT p.id) AS post_count
             FROM snap_posts p
             INNER JOIN snap_images i ON i.id=p.featured_image_id
             WHERE p.post_type='longform' AND p.status='published' AND i.img_status='published'
               AND p.created_at <= NOW() AND i.img_date <= NOW(){$px}
             GROUP BY SUBSTR(p.created_at, 1, 7)
             ORDER BY month DESC"
        );
    }

    /**
     * The categories or albums a featured-posts archive can be filtered to:
     * only those with at least one post archiveFeaturedPosts() would return
     * for them, so a sidebar link never lands on an empty archive. Ordered by
     * name, as publicCategories()/publicAlbums() are. Returns id, label and
     * post_count (posts, which is what a blog reader counts).
     */
    public function featuredPostTaxonomy(string $kind): array {
        if ($kind === 'categories') {
            $table = 'snap_categories'; $label = 't.cat_name'; $where = ' WHERE t.show_in_archive=1';
            $postMap = 'snap_post_cat_map'; $imageMap = 'snap_image_cat_map'; $key = 'cat_id';
        } elseif ($kind === 'albums') {
            $table = 'snap_albums'; $label = 't.album_name'; $where = '';
            $postMap = 'snap_post_album_map'; $imageMap = 'snap_image_album_map'; $key = 'album_id';
        } else {
            return [];
        }
        $px = $this->postFilter('exclude_from_archive', 'p');
        return $this->all(
            "SELECT t.id, {$label} AS label, COUNT(DISTINCT p.id) AS post_count
             FROM {$table} t
             INNER JOIN snap_posts p ON p.post_type='longform' AND p.status='published' AND p.created_at <= NOW(){$px}
             INNER JOIN snap_images i ON i.id=p.featured_image_id AND i.img_status='published' AND i.img_date <= NOW()
             {$where}" . ($where === '' ? ' WHERE' : ' AND') . "
               (EXISTS (SELECT 1 FROM {$postMap} pm WHERE pm.post_id=p.id AND pm.{$key}=t.id)
                OR EXISTS (SELECT 1 FROM {$imageMap} im WHERE im.image_id=i.id AND im.{$key}=t.id))
             GROUP BY t.id, {$label}
             ORDER BY {$label} ASC, t.id ASC"
        );
    }

    /** Published writing matches accompanying the photograph search wall. */
    public function archiveSearchPosts(string $search): array {
        $px = $this->postFilter('exclude_from_search', '');
        $terms = preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$terms) return [];
        $scope = '';
        $params = [];
        foreach (array_slice($terms, 0, 8) as $term) {
            $scope .= " AND (title LIKE ? ESCAPE '!' OR description LIKE ? ESCAPE '!' OR content LIKE ? ESCAPE '!')";
            $like = snapsmack_search_contains_pattern($term);
            array_push($params, $like, $like, $like);
        }
        return $this->all(
            "SELECT id,title,slug,description FROM snap_posts
             WHERE status='published' AND created_at <= NOW(){$px}{$scope}
             ORDER BY created_at DESC,id DESC", $params
        );
    }

    public function publishedPostCount(?string $type = null): int {
        $px = $this->postFilter('exclude_from_archive', '');
        $typeSql = $type === null ? '' : ' AND post_type=?';
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(id) FROM snap_posts WHERE status='published' AND created_at <= NOW(){$px}{$typeSql}"
        );
        $stmt->execute($type === null ? [] : [$type]);
        return (int)$stmt->fetchColumn();
    }

    /** Public blogroll presentation data; provenance and administrative fields stay private. */
    public function blogrollPeers(): array {
        return $this->all(
            // snap_blogroll HAS CARRIED A sort_order COLUMN ALL ALONG AND
            // NOTHING HAS EVER READ IT. It is in the canonical schema, int
            // NOT NULL DEFAULT 0, and a grep of the whole repository finds no
            // reader and no writer -- so an owner could not put their own
            // blogroll in their own order, and the column sat there looking
            // like the feature it was not.
            //
            // THE TIEBREAK MAKES THIS A NO-OP UNTIL SOMEBODY USES IT. Every
            // existing row is 0, so ordering by sort_order and THEN by
            // peer_name produces exactly the alphabetical order these pages
            // already show. No live blogroll moves on the day this ships; it
            // moves when an owner decides it should.
            //
            // sort_order comes second, after the category, because the page
            // groups by category -- ordering by it first would scatter a
            // group across the page.
            // sort_order is NOT selected on purpose. It decides the order and
            // nothing more: the controller rebuilds each item from name, url
            // and description, so a selected sort_order would travel nowhere
            // and sit in the result looking like something a skin could read.
            // That is the exact shape of the fault this change repairs.
            "SELECT b.peer_name,b.peer_url,b.peer_desc,c.cat_name
             FROM snap_blogroll b
             LEFT JOIN snap_blogroll_cats c ON c.id=b.cat_id
             WHERE b.peer_url IS NOT NULL AND b.peer_url<>''
             ORDER BY c.cat_name,b.sort_order,b.peer_name"
        );
    }

    public function activePages(): array {
        return $this->all(
            "SELECT id,slug,title,content,image_asset,image_size,image_align,image_shadow,menu_order,created_at
             FROM snap_pages WHERE is_active=1 ORDER BY menu_order ASC,id ASC"
        );
    }

    public function activePageBySlug(string $slug): ?array {
        return $this->one(
            "SELECT id,slug,title,content,image_asset,image_size,image_align,image_shadow,menu_order,created_at
             FROM snap_pages WHERE slug=? AND is_active=1 LIMIT 1",
            [$slug]
        );
    }

    /** Resolve the configured static homepage without exposing SQL to a skin. */
    public function activePageById(int $id): ?array {
        if ($id < 1) return null;
        $stmt = $this->pdo->prepare(
            'SELECT id,slug,title,content,image_asset,image_size,image_align,image_shadow,menu_order,created_at
               FROM snap_pages WHERE id = ? AND is_active = 1 LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * SS-1290: archive.php's multi-select filter clauses, MOVED (archive.php
     * around line 385). AND logic: every selected category, album and
     * collection must be satisfied; photographers are OR within themselves.
     * $filters is snapsmack_archive_filter_tokens()' shape.
     */
    private ?bool $hasImageUserId = null;
    private function archiveFilterScope(array $filters, array &$params): string {
        $scope = '';
        foreach ((array)($filters['cat'] ?? []) as $cid) {
            $scope .= ' AND EXISTS (SELECT 1 FROM snap_image_cat_map _cm WHERE _cm.image_id = i.id AND _cm.cat_id = ?)';
            $params[] = (int)$cid;
        }
        foreach ((array)($filters['alb'] ?? []) as $aid) {
            $scope .= ' AND EXISTS (SELECT 1 FROM snap_image_album_map _am WHERE _am.image_id = i.id AND _am.album_id = ?)';
            $params[] = (int)$aid;
        }
        // Collection: a direct post member, OR in an album or category that is
        // a member of the collection.
        foreach ((array)($filters['col'] ?? []) as $colid) {
            $scope .= " AND EXISTS (
                SELECT 1 FROM snap_collection_items _ci
                WHERE _ci.collection_id = ?
                AND (
                    (_ci.item_type = 'post'     AND i.post_id IS NOT NULL AND _ci.item_id = i.post_id)
                    OR (_ci.item_type = 'album'    AND EXISTS (SELECT 1 FROM snap_image_album_map _am2 WHERE _am2.image_id = i.id AND _am2.album_id = _ci.item_id))
                    OR (_ci.item_type = 'category' AND EXISTS (SELECT 1 FROM snap_image_cat_map _cm2   WHERE _cm2.image_id = i.id AND _cm2.cat_id   = _ci.item_id))
                )
            )";
            $params[] = (int)$colid;
        }
        // Photographer: skipped silently where snap_images has no user_id, as
        // archive.php does.
        $authors = array_values(array_filter(array_map('intval', (array)($filters['usr'] ?? [])), static fn($v) => $v > 0));
        if ($authors) {
            if ($this->hasImageUserId === null) {
                try { $this->pdo->query("SELECT user_id FROM snap_images WHERE img_status='published' AND img_date <= NOW() AND 1=0"); $this->hasImageUserId = true; }
                catch (Throwable $e) { $this->hasImageUserId = false; }
            }
            if ($this->hasImageUserId) {
                $scope .= ' AND i.user_id IN (' . implode(',', array_fill(0, count($authors), '?')) . ')';
                foreach ($authors as $uid) $params[] = $uid;
            }
        }
        return $scope;
    }

    public function archivePhotographs(int $limit, int $offset = 0, int $categoryId = 0, int $albumId = 0, string $search = '', array $filters = []): array {
        $ix = $this->imageFilter('exclude_from_archive', 'i');
        $scope = '';
        $params = [];
        if ($categoryId > 0) {
            $scope .= ' AND EXISTS (SELECT 1 FROM snap_image_cat_map cm WHERE cm.image_id=i.id AND cm.cat_id=?)';
            $params[] = $categoryId;
        }
        if ($albumId > 0) {
            $scope .= ' AND EXISTS (SELECT 1 FROM snap_image_album_map am WHERE am.image_id=i.id AND am.album_id=?)';
            $params[] = $albumId;
        }
        // The search the SMACKTALK archive never had. archive.php has filtered
        // on ?q= for a long time; this road was built without it, so every
        // SMACKTALK site answered every search with its whole library --
        // measured on baddaywithacamera.ca, where the same 6,998 photographs
        // came back for a real query and for deliberate gibberish alike.
        //
        // Same rule as archive.php: split the query into words and AND them, so
        // each word must match SOMEWHERE -- title, description, tag slug,
        // colour family, album name or category name -- in any order. A leading
        // # is a hashtag, and the tag clause already covers it once stripped.
        $search = trim($search);
        if ($search !== '') {
            $terms = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [$search];
            foreach (array_slice($terms, 0, 8) as $term) {
                $term = ltrim($term, '#');
                if ($term === '') continue;
                $like = snapsmack_search_contains_pattern($term);
                $scope .= " AND (i.img_title LIKE ? ESCAPE '!' OR i.img_description LIKE ? ESCAPE '!'"
                    . " OR EXISTS (SELECT 1 FROM snap_image_tags _sit JOIN snap_tags _st ON _st.id = _sit.tag_id"
                    . " WHERE _sit.image_id = i.id AND (_st.slug LIKE ? ESCAPE '!' OR _st.color_family = ?))"
                    . " OR EXISTS (SELECT 1 FROM snap_image_album_map _sam JOIN snap_albums _sa ON _sa.id = _sam.album_id"
                    . " WHERE _sam.image_id = i.id AND _sa.album_name LIKE ? ESCAPE '!')"
                    . " OR EXISTS (SELECT 1 FROM snap_image_cat_map _scm JOIN snap_categories _sca ON _sca.id = _scm.cat_id"
                    . " WHERE _scm.image_id = i.id AND _sca.cat_name LIKE ? ESCAPE '!'))";
                $params[] = $like;                  // img_title
                $params[] = $like;                  // img_description
                $params[] = snapsmack_search_contains_pattern(strtolower($term));  // tag slug
                $params[] = strtolower($term);      // colour family
                $params[] = $like;                  // album name
                $params[] = $like;                  // category name
            }
        }
        $scope .= $this->archiveFilterScope($filters, $params);   // SS-1290
        $params[] = max(1, min(5000, $limit));
        $params[] = max(0, $offset);
        $posted = $this->postedDateSelect('i.');
        $med = $this->mediumThumbSelect('i.');
        return $this->all(
            // img_orientation decides which shape a thumbnail tile takes, and
            // this query never selected it. Every archive tile reached the skin
            // with no orientation, defaulted to landscape, and a portrait
            // photograph was squeezed into a 3:2 box -- all 24 tiles on
            // pixhellated.ca came back orient-landscape. COALESCE on the
            // dimensions as well, because a row whose orientation was never
            // computed still knows its own width and height.
            // allow_comments rides along because GLIDE's archive overlay opens
            // a comments pane over a tile, and whether comments are OPEN on a
            // photograph is a property of that photograph. Without it an
            // archive item reached the skin with no way to answer the question,
            // so an overlay could only either always offer the pane or never.
            // One column on a query that already runs; no extra round trip.
            // SS-1643: i.img_date and i.img_date_posted are SELECTED here.
            // img_date was missing from this list while core/pocket-album-feed.php
            // mapped 'date' => $row['img_date'], so every photograph the POCKET
            // ALBUM feed served carried date:"" -- measured, 0 of 100 populated on
            // album 191. A consumer cannot order by a date this query never
            // returns. img_date_posted is the source's publication date and is
            // NULL where unknown; the two are never interchangeable.
            "SELECT i.id,i.img_title,i.img_slug,i.img_alt,i.img_file,i.img_width,i.img_height,
                    i.img_date{$posted},
                    i.img_thumb_square,i.img_thumb_aspect{$med},i.allow_comments,
                    CASE
                      WHEN COALESCE(NULLIF(i.img_orientation,0),0) <> 0 THEN i.img_orientation
                      WHEN i.img_height > i.img_width THEN 1
                      WHEN i.img_height = i.img_width AND i.img_width > 0 THEN 2
                      ELSE 0
                    END AS img_orientation
             FROM snap_images i
             WHERE i.img_status='published' AND i.img_date <= NOW(){$ix}
               AND NOT EXISTS (
                    SELECT 1 FROM snap_posts p
                    WHERE p.signature_image_id=i.id
                      AND p.status='published' AND p.created_at <= NOW()
               ){$scope}
             ORDER BY CASE WHEN i.sort_order>0 THEN 1 ELSE 0 END ASC,i.sort_order ASC,i.id DESC
             LIMIT ? OFFSET ?",
            $params
        );
    }

    public function archivePhotographCount(int $categoryId = 0, int $albumId = 0, array $filters = []): int {
        $ix = $this->imageFilter('exclude_from_archive', 'i');
        $scope = '';
        $params = [];
        if ($categoryId > 0) {
            $scope .= ' AND EXISTS (SELECT 1 FROM snap_image_cat_map cm WHERE cm.image_id=i.id AND cm.cat_id=?)';
            $params[] = $categoryId;
        }
        if ($albumId > 0) {
            $scope .= ' AND EXISTS (SELECT 1 FROM snap_image_album_map am WHERE am.image_id=i.id AND am.album_id=?)';
            $params[] = $albumId;
        }
        $scope .= $this->archiveFilterScope($filters, $params);   // SS-1290
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(i.id) FROM snap_images i
             WHERE i.img_status='published' AND i.img_date <= NOW(){$ix}
               AND NOT EXISTS (
                    SELECT 1 FROM snap_posts p
                    WHERE p.signature_image_id=i.id
                      AND p.status='published' AND p.created_at <= NOW()
               ){$scope}"
        );
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    public function publicCategories(): array {
        $ix = $this->imageFilter('exclude_from_archive', 'i');
        // The cover used to be picked with
        //   SUBSTRING_INDEX(GROUP_CONCAT(i.img_file ORDER BY i.id DESC SEPARATOR ..),..,1)
        // which is MySQL-only: SQLite cannot parse GROUP_CONCAT's SEPARATOR
        // clause at all, so this query could not be exercised in any harness on
        // this machine and its behaviour went untested. A query testable on one
        // engine is a query that mostly does not get tested.
        //
        // The correlated subquery below asks the SAME question -- the img_file
        // of the highest-id qualifying image in this category -- and runs on
        // both engines. ORDER BY i2.id is a UNIQUE key, so there are no ties to
        // break and no tie-breaking behaviour can differ between the two forms.
        //
        // It carries the SAME exclusion predicate as the COUNT beside it. A
        // cover drawn from an excluded photograph while the count excludes it is
        // exactly the drift this feature keeps tripping over.
        $ix2 = $this->imageFilter('exclude_from_archive', 'i2');
        return $this->all(
            "SELECT c.id,c.cat_name,COUNT(DISTINCT i.id) AS photograph_count,
                    (SELECT i2.img_file
                       FROM snap_images i2
                       JOIN snap_image_cat_map m2 ON m2.image_id=i2.id AND m2.cat_id=c.id
                      WHERE i2.img_status='published' AND i2.img_date <= NOW(){$ix2}
                      ORDER BY i2.id DESC LIMIT 1) AS cover_path
             FROM snap_categories c
             JOIN snap_image_cat_map m ON m.cat_id=c.id
             JOIN snap_images i ON i.id=m.image_id AND i.img_status='published' AND i.img_date <= NOW()
             WHERE c.show_in_archive=1{$ix}
             GROUP BY c.id,c.cat_name ORDER BY c.cat_name ASC"
        );
    }

    public function search(string $term, int $limit = 50, int $offset = 0, bool $structured = false): array {
        $ix = $this->imageFilter('exclude_from_search', 'i');
        $px = $this->postFilter('exclude_from_search', '');
        $like = snapsmack_search_contains_pattern($term);
        // SS-1409. A LEADING # IS NOT PART OF THE SLUG. snap_tags stores
        // 'drumheller', so '%#drumheller%' matched no tag and "#drumheller"
        // only appeared to work, by hitting the # still sitting in the raw
        // caption text. Searching with and without the hash must reach the
        // same tag.
        $tagLike = snapsmack_search_contains_pattern(ltrim(strtolower($term), '#'));
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $med = $this->mediumThumbSelect('i.');
        $metadata = $structured ? $this->searchPhotoMetadataSelect() : '';
        return [
            'photographs' => $this->all(
                // img_width and img_height are NOT optional here. A wall tile
                // that arrives without them is given 3:2 by the renderer, so
                // every search result was cropped to landscape and portraits
                // came back on their side. Every other tile query in this file
                // already selects them; this one did not. (SS-1029, SS-1030.)
                "SELECT DISTINCT i.id,i.img_title,i.img_slug,i.img_description,i.img_alt,i.img_date,
                        i.img_file,i.img_thumb_square,i.img_thumb_aspect{$med},i.img_width,i.img_height{$metadata}
                 FROM snap_images i
                 LEFT JOIN snap_image_tags it ON it.image_id=i.id
                 LEFT JOIN snap_tags t ON t.id=it.tag_id
                 WHERE i.img_status='published' AND i.img_date <= NOW(){$ix}
                   AND (i.img_title LIKE ? ESCAPE '!' OR i.img_description LIKE ? ESCAPE '!' OR i.img_alt LIKE ? ESCAPE '!' OR t.slug LIKE ? ESCAPE '!'
                        OR EXISTS (SELECT 1 FROM snap_image_album_map sam JOIN snap_albums a ON a.id=sam.album_id
                                   WHERE sam.image_id=i.id AND a.album_name LIKE ? ESCAPE '!')
                        OR EXISTS (SELECT 1 FROM snap_image_cat_map scm JOIN snap_categories c ON c.id=scm.cat_id
                                   WHERE scm.image_id=i.id AND c.cat_name LIKE ? ESCAPE '!'))
                 ORDER BY i.img_date DESC,i.id DESC LIMIT ? OFFSET ?",
                [$like, $like, $like, $tagLike, $like, $like, $limit, $offset]
            ),
            'posts' => $this->all(
                "SELECT id,title,slug,description,post_type,created_at,featured_image_id
                 FROM snap_posts
                 WHERE status='published' AND created_at <= NOW(){$px}
                   AND (title LIKE ? ESCAPE '!' OR description LIKE ? ESCAPE '!' OR content LIKE ? ESCAPE '!')
                 ORDER BY created_at DESC,id DESC LIMIT ? OFFSET ?",
                [$like, $like, $like, $limit, $offset]
            ),
        ];
    }

    /** Include rights and optional download metadata in the structured search. */
    private function searchPhotoMetadataSelect(): string {
        $download = $this->imagesColumnSelectable('download_url') ? ', i.download_url' : '';
        $licence = $this->imagesColumnSelectable('img_license') ? ', i.img_license' : '';
        return ", CASE
            WHEN EXISTS (SELECT 1 FROM snap_image_tags rit JOIN snap_tags rt ON rt.id=rit.tag_id
                         WHERE rit.image_id=i.id AND rt.slug='unclearrights') THEN 'unclear'
            WHEN EXISTS (SELECT 1 FROM snap_image_tags rit JOIN snap_tags rt ON rt.id=rit.tag_id
                         WHERE rit.image_id=i.id AND rt.slug='certifiedrights') THEN 'clear'
            ELSE 'unknown' END AS rights_status{$download}{$licence}";
    }

    public function hashtagPhotographs(string $slug, int $limit, int $offset = 0): array {
        $med = $this->mediumThumbSelect('i.');
        return $this->all(
            "SELECT i.id,i.img_title,i.img_slug,i.img_description,i.img_alt,i.img_date,i.img_file,
                    i.img_thumb_square,i.img_thumb_aspect{$med},i.img_width,i.img_height,
                    i.post_id,t.id AS tag_id,t.tag,t.slug AS tag_slug
             FROM snap_tags t JOIN snap_image_tags it ON it.tag_id=t.id
             JOIN snap_images i ON i.id=it.image_id
             WHERE t.slug=? AND i.img_status='published' AND i.img_date <= NOW()
             ORDER BY i.sort_order ASC,i.id DESC LIMIT ? OFFSET ?",
            [$slug, max(1, min(100, $limit)), max(0, $offset)]
        );
    }

    public function hashtagPhotographCount(string $slug): int {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(i.id)
             FROM snap_tags t JOIN snap_image_tags it ON it.tag_id=t.id
             JOIN snap_images i ON i.id=it.image_id
             WHERE t.slug=? AND i.img_status='published' AND i.img_date <= NOW()"
        );
        $stmt->execute([$slug]);
        return (int)$stmt->fetchColumn();
    }

    public function adjacentPosts(int $id, string $type, bool $next): ?array {
        $px = $this->postFilter('exclude_from_archive', '');
        $op = $next ? '>' : '<';
        $direction = $next ? 'ASC' : 'DESC';
        return $this->one(
            "SELECT id,title,slug,created_at FROM snap_posts
             WHERE post_type=? AND status='published' AND created_at <= NOW(){$px} AND id {$op} ?
             ORDER BY id {$direction} LIMIT 1",
            [$type, $id]
        );
    }

    public function adjacentPhotograph(int $id, bool $next): ?array {
        // Match the public archive: smaller sort order first, larger ID first on ties.
        $orderOperator = $next ? '<' : '>';
        $idOperator = $next ? '>' : '<';
        $orderDirection = $next ? 'DESC' : 'ASC';
        $idDirection = $next ? 'ASC' : 'DESC';
        return $this->one(
            "SELECT i.id,i.img_slug,i.img_title,i.img_date
             FROM snap_images i JOIN snap_images current_photo ON current_photo.id = ?
             WHERE i.img_status='published' AND i.img_date <= NOW()
               AND (i.sort_order {$orderOperator} current_photo.sort_order
                    OR (i.sort_order = current_photo.sort_order AND i.id {$idOperator} current_photo.id))
             ORDER BY i.sort_order {$orderDirection}, i.id {$idDirection} LIMIT 1",
            [$id]
        );
    }

    public function photographBoundary(bool $newest): ?array {
        $orderDirection = $newest ? 'ASC' : 'DESC';
        $idDirection = $newest ? 'DESC' : 'ASC';
        return $this->one(
            "SELECT id,img_slug,img_title,img_date FROM snap_images
             WHERE img_status='published' AND img_date <= NOW()
             ORDER BY sort_order {$orderDirection}, id {$idDirection} LIMIT 1"
        );
    }

    /**
     * How many approved comments each of these photographs has. ONE QUERY.
     *
     * GLIDE's archive overlay shows a comment count on a tile before anybody
     * opens the pane. Asking approvedComments() per tile would be fifty
     * queries for a page of fifty, to render fifty numbers, and the obvious
     * next step after that is somebody deciding the count is not worth having.
     *
     * Returns [image_id => count] and only for ids that HAVE approved
     * comments -- the caller reads it as `?? 0`, so a photograph with none
     * costs nothing to represent. An empty id list returns an empty array
     * without touching the database.
     *
     * Same three conditions as approvedComments(): approved, not spam, keyed
     * on img_id. If that filter ever changes there, it has to change here, and
     * a count that disagreed with the list it previews would be worse than no
     * count.
     */
    public function approvedCommentCountsFor(array $imageIds): array {
        $ids = [];
        foreach ($imageIds as $id) {
            $id = (int)$id;
            if ($id > 0) $ids[$id] = true;
        }
        if ($ids === []) return [];
        $ids = array_keys($ids);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->all(
            "SELECT img_id, COUNT(*) AS n
             FROM snap_comments
             WHERE img_id IN ({$marks}) AND is_approved=1 AND is_spam=0
             GROUP BY img_id",
            $ids
        );
        $out = [];
        foreach ($rows as $row) $out[(int)($row['img_id'] ?? 0)] = (int)($row['n'] ?? 0);
        return $out;
    }

    public function approvedComments(?int $imageId, ?int $postId): array {
        if ($imageId === null && $postId === null) return [];
        $column = $imageId !== null ? 'img_id' : 'post_id';
        $id = $imageId ?? $postId;
        return $this->all(
            "SELECT id,comment_author,comment_url,comment_text,comment_date,ap_source,ap_actor_url
             FROM snap_comments WHERE {$column}=? AND is_approved=1 AND is_spam=0
             ORDER BY comment_date ASC,id ASC",
            [(int)$id]
        );
    }

    public function photographAlbums(int $imageId): array {
        return $this->all(
            "SELECT a.id,a.album_name,a.album_description
             FROM snap_albums a
             JOIN snap_image_album_map m ON m.album_id=a.id
             WHERE m.image_id=? ORDER BY a.album_name ASC,a.id ASC",
            [$imageId]
        );
    }

    public function photographTags(int $imageId): array {
        return $this->all(
            "SELECT t.id,t.tag,t.slug
             FROM snap_tags t
             JOIN snap_image_tags m ON m.tag_id=t.id
             WHERE m.image_id=? ORDER BY t.tag ASC,t.id ASC",
            [$imageId]
        );
    }

    /** The album an ?album=N archive view is showing: its name, how many
     *  published photographs it holds, and its view tally. The count is
     *  recomputed from the join rather than trusted to a stored column,
     *  because the header must agree with the grid underneath it. */
    public function publicAlbum(int $albumId): ?array {
        if ($albumId <= 0) return null;
        return $this->one(
            "SELECT a.id,a.album_name,a.view_count,
                    COUNT(DISTINCT i.id) AS photograph_count
             FROM snap_albums a
             LEFT JOIN snap_image_album_map m ON m.album_id=a.id
             LEFT JOIN snap_images i ON i.id=m.image_id AND i.img_status='published' AND i.img_date <= NOW()
             WHERE a.id=?
             GROUP BY a.id,a.album_name,a.view_count",
            [$albumId]
        );
    }

    /** The filmstrip along the bottom of a solo page: the most recent
     *  published photographs, newest first. GALLERIA drew this until the
     *  strict conversion; its stylesheet has carried 14 rules for
     *  .htbs-filmstrip ever since, waiting for markup nothing emitted.
     *  Query copied from the layout that used to run it, limit and order
     *  unchanged. */
    public function filmstripPhotographs(int $limit = 50): array {
        return $this->all(
            "SELECT i.id,i.img_slug,i.img_file,i.img_thumb_square,i.img_title
             FROM snap_images i
             WHERE i.img_status='published' AND i.img_date <= NOW()
             ORDER BY i.sort_order ASC,i.id DESC
             LIMIT " . max(1, min(200, $limit))
        );
    }

    public function publicAlbums(): array {
        $ix = $this->imageFilter('exclude_from_archive', 'i');
        // Same rewrite as publicCategories and for the same reason. The MANUAL
        // cover still wins through COALESCE exactly as before; only the
        // FALLBACK changed, from the MySQL-only GROUP_CONCAT trick to the
        // correlated subquery that asks the same question.
        $ix2 = $this->imageFilter('exclude_from_archive', 'i2');
        return $this->all(
            "SELECT a.id,a.album_name,a.album_description,a.cover_image_id,a.featured_post_id,
                    COUNT(DISTINCT i.id) AS photograph_count,
                    COALESCE(ci.img_file,
                             (SELECT i2.img_file
                                FROM snap_images i2
                                JOIN snap_image_album_map m2 ON m2.image_id=i2.id AND m2.album_id=a.id
                               WHERE i2.img_status='published' AND i2.img_date <= NOW(){$ix2}
                               ORDER BY i2.id DESC LIMIT 1)) AS cover_path
             FROM snap_albums a
             JOIN snap_image_album_map m ON m.album_id=a.id
             JOIN snap_images i ON i.id=m.image_id AND i.img_status='published' AND i.img_date <= NOW(){$ix}
             LEFT JOIN snap_images ci ON ci.id=COALESCE(a.cover_image_id,a.featured_post_id)
             GROUP BY a.id,a.album_name,a.album_description,a.cover_image_id,a.featured_post_id,ci.img_file
             ORDER BY a.album_name ASC,a.id ASC"
        );
    }

    /**
     * The photograph columns behind album and collection covers, keyed by the
     * cover_path those queries return. One query for the whole page: a thumbnail
     * subquery per album is the shape that timed out on a large library.
     */
    public function coverImages(array $paths): array {
        $paths = array_values(array_unique(array_filter(array_map('strval', $paths), static fn(string $p): bool => $p !== '')));
        if (!$paths) return [];
        $in = implode(',', array_fill(0, count($paths), '?'));
        $covers = [];
        foreach ($this->all(
            "SELECT img_file,img_thumb_square,img_thumb_aspect FROM snap_images
             WHERE img_file IN ({$in}) OR img_thumb_aspect IN ({$in})",
            array_merge($paths, $paths)
        ) as $row) {
            foreach (['img_file', 'img_thumb_aspect'] as $key) {
                if ((string)$row[$key] !== '') $covers[(string)$row[$key]] ??= $row;
            }
        }
        return $covers;
    }

    /** The four sorts collections.php has offered since 0.7.79. Carried over
     *  verbatim rather than reinvented: a visitor who bookmarked ?sort=oldest
     *  must get the same order from the skin-rendered page. */
    public function publicCollections(string $sort = 'manual'): array {
        $order = match ($sort) {
            'alphabetical' => 'c.title ASC',
            'newest'       => 'c.created_at DESC',
            'oldest'       => 'c.created_at ASC',
            default        => 'c.sort_order ASC, c.id ASC',
        };
        // snap_collection_items is POLYMORPHIC -- item_type/item_id/sort_order --
        // since the collection-items migration. This query still joined
        // ci.image_id and ordered by ci.position, so every count came back 0
        // and foreverphotograph.ing showed "0 IMAGES" under collections
        // holding twenty photographs each. collections.php has carried the
        // correct shape in its own SQL since that migration; this is that
        // shape, not a second attempt at it.
        return $this->all(
            "SELECT c.id,c.title,c.slug,c.description,c.default_display,c.cover_image_id,c.sort_order,
                    (SELECT COUNT(*) FROM snap_collection_items WHERE collection_id=c.id) AS photograph_count,
                    (SELECT MAX(i.img_date)
                       FROM snap_collection_items cid
                       JOIN snap_images i ON i.id=cid.item_id AND i.img_status='published' AND i.img_date <= NOW()
                      WHERE cid.collection_id=c.id AND cid.item_type='image') AS latest_date,
                    COALESCE(
                      (SELECT i.img_thumb_aspect FROM snap_images i
                        WHERE i.id=c.cover_image_id AND i.img_status='published' AND i.img_date <= NOW() LIMIT 1),
                      (SELECT i.img_file FROM snap_images i
                        WHERE i.id=c.cover_image_id AND i.img_status='published' AND i.img_date <= NOW() LIMIT 1),
                      (SELECT COALESCE(i.img_thumb_aspect,i.img_file)
                         FROM snap_collection_items ci3
                         JOIN snap_images i ON i.id=ci3.item_id AND i.img_status='published' AND i.img_date <= NOW()
                        WHERE ci3.collection_id=c.id AND ci3.item_type='image'
                        ORDER BY ci3.sort_order ASC LIMIT 1),
                      (SELECT COALESCE(i.img_thumb_aspect,i.img_file)
                         FROM snap_collection_items ci2
                         JOIN snap_post_images pim ON pim.post_id=ci2.item_id
                         JOIN snap_images i ON i.id=pim.image_id AND i.img_status='published' AND i.img_date <= NOW()
                        WHERE ci2.collection_id=c.id AND ci2.item_type='post'
                        ORDER BY ci2.sort_order ASC,pim.sort_position ASC LIMIT 1)
                    ) AS cover_path
             FROM snap_collections c
             WHERE c.published=1
             ORDER BY " . $order
        );
    }

    /**
     * A collection's published photographs in the curator's order, shaped like
     * archivePhotographs(). Members are 'post' or 'image' items, the same two
     * collection.php has read since the collection-items migration.
     */
    public function collectionPhotographs(int $collectionId): array {
        $med = $this->mediumThumbSelect('i.');
        $columns = "i.id,i.img_title,i.img_slug,i.img_alt,i.img_file,i.img_width,i.img_height,i.img_date,
                    i.img_thumb_square,i.img_thumb_aspect{$med},i.img_orientation";
        return $this->all(
            "SELECT {$columns},ci.sort_order AS member_order,pim.sort_position AS photo_order
             FROM snap_collection_items ci
             JOIN snap_post_images pim ON pim.post_id=ci.item_id
             JOIN snap_images i ON i.id=pim.image_id
             WHERE ci.collection_id=? AND ci.item_type='post' AND i.img_status='published' AND i.img_date <= NOW()
             UNION ALL
             SELECT {$columns},ci.sort_order AS member_order,0 AS photo_order
             FROM snap_collection_items ci
             JOIN snap_images i ON i.id=ci.item_id
             WHERE ci.collection_id=? AND ci.item_type='image' AND i.img_status='published' AND i.img_date <= NOW()
             ORDER BY member_order ASC,photo_order ASC",
            [$collectionId, $collectionId]
        );
    }
}
// ===== SNAPSMACK EOF =====
