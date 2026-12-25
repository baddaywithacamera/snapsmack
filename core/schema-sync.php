<?php
/**
 * SNAPSMACK - Schema Sync Engine
 *
 * Declares the canonical database schema for the current version and applies
 * any missing tables or columns against a live database. All operations are
 * idempotent — safe to run on any install at any version, as many times as
 * needed.
 *
 * CREATE TABLE IF NOT EXISTS handles tables missing entirely (fresh installs
 * or features added in later versions). INFORMATION_SCHEMA column checks
 * handle columns added to existing tables in point releases.
 *
 * This replaces the fragile migration-chain approach for schema structure.
 * Versioned migration files in /migrations/ should only contain data changes:
 * seed rows, value transforms, or renames that cannot be expressed as
 * idempotent column additions.
 *
 * Usage:
 *   require_once 'core/schema-sync.php';
 *   $report = snap_schema_sync($pdo);
 *   // $report['created']       — tables created
 *   // $report['columns_added'] — columns added
 *   // $report['skipped']       — already-present items (no-op)
 *   // $report['errors']        — failures with message
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




/**
 * Parse CREATE TABLE statements from the canonical schema SQL file.
 * Returns an associative array: table_name => CREATE TABLE DDL string.
 */
function snap_parse_canonical_schema(): array {
    $canonical_path = __DIR__ . '/../database/schema/snapsmack_canonical.sql';

    if (!file_exists($canonical_path)) {
        throw new RuntimeException("Canonical schema file not found: {$canonical_path}");
    }

    $sql_content = file_get_contents($canonical_path);
    if ($sql_content === false) {
        throw new RuntimeException("Failed to read canonical schema file: {$canonical_path}");
    }

    $create_tables = [];
    $current_statement = '';
    $in_create_table = false;
    $table_name = '';
    $paren_depth = 0;

    // Split into lines for easier processing
    $lines = explode("\n", $sql_content);

    foreach ($lines as $line) {
        $line = rtrim($line);

        // Skip empty lines and comment-only lines
        if (empty($line) || preg_match('/^\s*--/', $line)) {
            if ($in_create_table) {
                $current_statement .= "\n" . $line;
            }
            continue;
        }

        if (!$in_create_table) {
            // Check if this line starts a CREATE TABLE statement
            if (preg_match('/^\s*CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`(\w+)`/i', $line, $m)) {
                $table_name = $m[1];
                $in_create_table = true;
                $current_statement = $line;
                $paren_depth = substr_count($line, '(') - substr_count($line, ')');
            }
        } else {
            // We're inside a CREATE TABLE statement
            $current_statement .= "\n" . $line;

            // Update paren depth (accounting for strings to avoid false counts)
            $depth_change = 0;
            $in_string = false;
            for ($i = 0; $i < strlen($line); $i++) {
                $char = $line[$i];
                if ($char === "'" && ($i === 0 || $line[$i-1] !== '\\')) {
                    $in_string = !$in_string;
                }
                if (!$in_string) {
                    if ($char === '(') $depth_change++;
                    elseif ($char === ')') $depth_change--;
                }
            }
            $paren_depth += $depth_change;

            // Check if statement is complete (semicolon at end and parens balanced)
            if ($paren_depth === 0 && preg_match('/;\s*$/', $line)) {
                $ddl = trim($current_statement);
                $create_tables[$table_name] = $ddl;

                $in_create_table = false;
                $current_statement = '';
                $table_name = '';
            }
        }
    }

    if (empty($create_tables)) {
        throw new RuntimeException("No CREATE TABLE statements found in canonical schema file");
    }

    return $create_tables;
}

/**
 * Split table definitions on commas outside quoted values and expressions.
 */
function snap_schema_split_definitions(string $body): array {
    $pattern = <<<'SQL_PATTERN'
~'(?:\\.|''|[^'\\])*'|"(?:\\.|""|[^"\\])*"|`(?:``|[^`])*`|--[^\n]*|/\*.*?\*/|[(),]|[^'"`(),/\-]+|.~s
SQL_PATTERN;
    preg_match_all($pattern, $body, $tokens);

    $definitions = [];
    $definition = '';
    $depth = 0;
    foreach ($tokens[0] as $token) {
        if (str_starts_with($token, '--') || str_starts_with($token, '/*')) {
            $definition .= ' ';
            continue;
        }
        if ($token === ',' && $depth === 0) {
            $definitions[] = trim($definition);
            $definition = '';
            continue;
        }
        if ($token === '(') $depth++;
        if ($token === ')') $depth--;
        $definition .= $token;
    }
    if (trim($definition) !== '') $definitions[] = trim($definition);
    return $definitions;
}

/**
 * Parse per-column metadata from the canonical schema file.
 * Returns [table_name => [col_name => ['def_sql'=>string, 'type'=>string, 'nullable'=>bool]]]
 * Used by snap_schema_sync() to replace the old hardcoded column-additions list.
 */
function snap_canonical_col_meta(): array {
    $path = __DIR__ . '/../database/schema/snapsmack_canonical.sql';
    if (!file_exists($path)) return [];

    $sql = file_get_contents($path);
    if ($sql === false) return [];
    $sql = str_replace("\r\n", "\n", $sql);
    $sql = preg_replace('/^[ \t]*--[^\n]*/m', '', $sql);

    $col_pat = '/^`?(\w+)`?\s+((?:INT|BIGINT|TINYINT|SMALLINT|MEDIUMINT|'
             . 'VARCHAR|CHAR|TEXT|MEDIUMTEXT|LONGTEXT|DECIMAL|FLOAT|DOUBLE|'
             . 'TIMESTAMP|DATETIME|DATE|TIME|YEAR|ENUM|SET|JSON|'
             . 'BLOB|MEDIUMBLOB|LONGBLOB)\b.*)/is';

    $result = [];
    foreach (preg_split('/;\s*\n/', $sql) as $stmt) {
        $stmt = trim($stmt);
        if (!preg_match(
            '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\((.+)\)\s*ENGINE\s*=/si',
            $stmt, $m
        )) continue;

        $table = $m[1];
        $body  = $m[2];
        $cols  = [];

        foreach (snap_schema_split_definitions($body) as $line) {
            if (!preg_match($col_pat, $line, $cm)) continue;
            $col_name = $cm[1];
            $clauses = preg_replace("/\s+COMMENT\s+'(?:\\\\.|''|[^'\\\\])*'\s*$/is", '', $line);
            $cols[$col_name] = [
                'def_sql'  => $line,
                'type'     => snap_sync_col_type($line),
                // An inline PRIMARY KEY implies NOT NULL, even without the clause.
                'nullable' => !preg_match('/\bNOT\s+NULL\b|\bPRIMARY\s+KEY$/i', $clauses),
                'inline_pk' => (bool) preg_match('/\bPRIMARY\s+KEY$/i', $clauses),
            ];
            // Old syncs could omit a literal default written on a continuation.
            $lines = explode("\n", $clauses, 2);
            if (isset($lines[1]) && preg_match("/\bDEFAULT\s+'((?:''|[^'])*)'/i", $lines[1], $default)) {
                $cols[$col_name]['continued_default'] = str_replace("''", "'", $default[1]);
            }
        }

        if ($cols) $result[$table] = $cols;
    }
    return $result;
}

/**
 * Extract the COMPLETE set of column names from a canonical CREATE TABLE DDL.
 * Reads the raw DDL (not the lossy typed-regex of snap_canonical_col_meta), so
 * EVERY column is captured regardless of its data type. Used by the drift
 * detector — a column we fail to recognise as canonical here could be flagged as
 * debris and dropped, so completeness matters more than type detail.
 *
 * @return array<string,true> column name => true
 */
function _snap_canonical_columns_from_ddl(string $ddl): array {
    $start = strpos($ddl, '(');
    $end   = strrpos($ddl, ')');
    if ($start === false || $end === false || $end <= $start) return [];
    $body = substr($ddl, $start + 1, $end - $start - 1);

    $cols = [];
    foreach (explode("\n", $body) as $raw) {
        $line = trim($raw, " \t,");
        if ($line === '') continue;
        // Skip key / constraint definition lines — only column lines count.
        if (preg_match('/^(PRIMARY\s+KEY|UNIQUE\s+KEY|UNIQUE|KEY|INDEX|CONSTRAINT|FOREIGN\s+KEY|FULLTEXT|SPATIAL|CHECK)\b/i', $line)) {
            continue;
        }
        if (preg_match('/^`([^`]+)`/', $line, $m)) {
            $cols[$m[1]] = true;
        }
    }
    return $cols;
}

/**
 * REVERSE diff — what exists in the LIVE DB but NOT in canonical (schema debris).
 *
 * The forward sync (snap_schema_sync) is additive/corrective only: it ADDs and
 * MODIFYs whatever canonical requires and NEVER removes — by design, so a
 * canonical typo can't auto-drop a column across the fleet. The cost is that
 * leftovers (columns/tables from dropped features or old migrations) accumulate
 * silently. This surfaces them. READ-ONLY — alters nothing.
 *
 * @return array{extra_tables:string[], extra_columns:array<string,string[]>}
 */
function snap_schema_drift(PDO $pdo): array {
    $out = ['extra_tables' => [], 'extra_columns' => []];

    try {
        $canon = snap_parse_canonical_schema();   // [table => full DDL]
    } catch (Exception $e) {
        // Can't parse canonical — report nothing rather than risk false debris.
        return $out;
    }

    $canon_cols = [];
    foreach ($canon as $t => $ddl) {
        $canon_cols[$t] = _snap_canonical_columns_from_ddl($ddl);
    }

    $db = $pdo->query('SELECT DATABASE()')->fetchColumn();

    // Tables present live but absent from canonical.
    $lt = $pdo->prepare(
        "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'"
    );
    $lt->execute([$db]);
    foreach ($lt->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (!isset($canon_cols[$t])) {
            $out['extra_tables'][] = $t;
        }
    }

    // Columns present live but absent from canonical — but ONLY on tables that
    // ARE canonical (an extra table is reported whole, above) and whose columns
    // parsed cleanly (empty set = parse failure → skip, never guess).
    $lc = $pdo->prepare(
        "SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = ?
         ORDER BY TABLE_NAME, ORDINAL_POSITION"
    );
    $lc->execute([$db]);
    foreach ($lc->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $t = $row['TABLE_NAME'];
        $c = $row['COLUMN_NAME'];
        if (!isset($canon_cols[$t]) || empty($canon_cols[$t])) continue;
        if (!isset($canon_cols[$t][$c])) {
            $out['extra_columns'][$t][] = $c;
        }
    }

    return $out;
}

/**
 * Prune schema debris. DESTRUCTIVE — callers MUST gate this behind
 * reauth_verify() (password + 2FA) per [[feedback_stepup_auth_pass_plus_2fa]].
 *
 * Safety: re-computes drift right now and only drops items that are STILL drift
 * (guards against stale form data / a canonical update between view and prune),
 * and validates every identifier. A canonical table/column can never be dropped.
 *
 * @param string[]                 $drop_tables
 * @param array<string,string[]>   $drop_columns  table => [col, ...]
 * @return array{dropped_tables:string[],dropped_columns:string[],skipped:string[],errors:string[]}
 */
function snap_schema_prune(PDO $pdo, array $drop_tables, array $drop_columns): array {
    $report = ['dropped_tables' => [], 'dropped_columns' => [], 'skipped' => [], 'errors' => []];

    $current      = snap_schema_drift($pdo);
    $extra_tables = array_flip($current['extra_tables']);
    $extra_cols   = $current['extra_columns'];

    foreach ($drop_tables as $t) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', (string)$t)) { $report['skipped'][] = "table {$t} (invalid name)"; continue; }
        if (!isset($extra_tables[$t]))                    { $report['skipped'][] = "table {$t} (no longer drift)"; continue; }
        try {
            $pdo->exec("DROP TABLE `{$t}`");
            $report['dropped_tables'][] = $t;
        } catch (\PDOException $e) {
            $report['errors'][] = "DROP TABLE {$t}: " . $e->getMessage();
        }
    }

    foreach ($drop_columns as $t => $cols) {
        foreach ((array)$cols as $c) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', (string)$t) || !preg_match('/^[A-Za-z0-9_]+$/', (string)$c)) {
                $report['skipped'][] = "{$t}.{$c} (invalid name)"; continue;
            }
            if (!isset($extra_cols[$t]) || !in_array($c, $extra_cols[$t], true)) {
                $report['skipped'][] = "{$t}.{$c} (no longer drift)"; continue;
            }
            try {
                $pdo->exec("ALTER TABLE `{$t}` DROP COLUMN `{$c}`");
                $report['dropped_columns'][] = "{$t}.{$c}";
            } catch (\PDOException $e) {
                $report['errors'][] = "DROP {$t}.{$c}: " . $e->getMessage();
            }
        }
    }

    return $report;
}

/**
 * Returns true if two normalised type strings are platform-equivalent.
 * MariaDB stores JSON columns as LONGTEXT internally and INFORMATION_SCHEMA
 * reports 'longtext' for them, so ALTER TABLE ... json is a no-op there.
 * Treating json/longtext as equivalent prevents phantom corrections on MariaDB.
 */
function snap_types_equivalent(string $a, string $b): bool {
    if ($a === $b) return true;
    static $json_compat = ['json', 'longtext'];
    return in_array($a, $json_compat, true) && in_array($b, $json_compat, true);
}

/**
 * Normalize a column type string for comparison in schema-sync.
 * Accepts a raw COLUMN_TYPE value ('varchar(500)') or a full canonical
 * column-def line ('`title` text COLLATE ... NOT NULL').
 * Returns lowercase, whitespace-collapsed type token.
 * Strips MySQL 5.x integer display widths (e.g. int(11) → int);
 * preserves tinyint(1).
 */
function snap_sync_col_type(string $input): string {
    $s = preg_replace('/^`\w+`\s+/i', '', trim($input));
    if (preg_match('/^(\w+(?:\s*\([^)]+\))?(?:\s+UNSIGNED|\s+SIGNED)?)/i', $s, $m)) {
        $t = strtolower(preg_replace('/\s+/', ' ', trim($m[1])));
    } else {
        $t = strtolower(strtok(trim($s), ' ') ?: $s);
    }
    if ($t !== 'tinyint(1)') {
        $t = preg_replace(
            '/^(bigint|int|mediumint|smallint|tinyint)\(\d+\)(\s+unsigned)?$/',
            '$1$2', $t
        );
        $t = trim($t);
    }
    return $t;
}

/**
 * Tighten nullability only when no rows contain NULL. Strict mode prevents a
 * concurrent insert from being silently coerced while the ALTER takes its lock.
 * Return the number of NULL rows when no change was made.
 */
function snap_schema_sync_require_not_null(PDO $pdo, string $table, string $column, string $modify): int {
    $count_query = "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` IS NULL";
    $nulls = (int) $pdo->query($count_query)->fetchColumn();
    if ($nulls > 0) return $nulls;

    $mode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    $needs_strict = !in_array('STRICT_ALL_TABLES', explode(',', $mode), true);
    if ($needs_strict) {
        $strict_mode = $mode === '' ? 'STRICT_ALL_TABLES' : $mode . ',STRICT_ALL_TABLES';
        $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($strict_mode));
    }
    try {
        $pdo->exec($modify);
    } catch (PDOException $e) {
        $nulls = (int) $pdo->query($count_query)->fetchColumn();
        if ($nulls === 0) throw $e;
    } finally {
        if ($needs_strict) $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($mode));
    }
    return $nulls;
}

/**
 * Apply the canonical schema to the connected database.
 * Returns a report array (see file header).
 */
function snap_schema_sync(PDO $pdo): array {

    $report = [
        'created'       => [],
        'columns_added' => [],
        'skipped'       => [],
        'errors'        => [],
    ];

    $db = $pdo->query('SELECT DATABASE()')->fetchColumn();

    // ─────────────────────────────────────────────────────────────────────────
    // 1. TABLES — CREATE IF NOT EXISTS
    //    Parsed from the canonical schema file (single source of truth).
    //    Each statement includes the full current column set so that fresh
    //    installs get everything in one pass. Existing tables are untouched.
    // ─────────────────────────────────────────────────────────────────────────

    try {
        $create_tables = snap_parse_canonical_schema();
    } catch (Exception $e) {
        return [
            'created'       => [],
            'columns_added' => [],
            'skipped'       => [],
            'errors'        => ["Failed to parse canonical schema: " . $e->getMessage()],
        ];
    }

    foreach ($create_tables as $table => $ddl) {
        try {
            $ps = $pdo->query($ddl);
            if ($ps !== false) $ps->closeCursor();

            // Check whether it existed already by seeing if we actually created it
            $exists_before = (int) $pdo->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($table)
            )->fetchColumn();

            // We can't easily tell "created vs already existed" post-hoc with IF NOT EXISTS,
            // so just report it as verified.
            $report['skipped'][] = $table . ' (verified)';

        } catch (\PDOException $e) {
            $report['errors'][] = "CREATE {$table}: " . $e->getMessage();
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 2. COLUMN SYNC — canonical diff: ADD missing columns, MODIFY wrong-type
    //    Reads snapsmack_canonical.sql, extracts per-column type + nullable,
    //    diffs against INFORMATION_SCHEMA, and applies ADD COLUMN or MODIFY
    //    COLUMN as needed. Fully replaces the old hardcoded column list.
    //    Idempotent — safe to run on any install at any version.
    // ─────────────────────────────────────────────────────────────────────────

    $canonical_cols = snap_canonical_col_meta();

    if (!empty($canonical_cols)) {
        try {
            $sync_db   = $pdo->query('SELECT DATABASE()')->fetchColumn();
            $lcol_stmt = $pdo->prepare("
                SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = ?
                ORDER BY TABLE_NAME, ORDINAL_POSITION
            ");
            $lcol_stmt->execute([$sync_db]);
            $live_schema = [];
            foreach ($lcol_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $live_schema[$row['TABLE_NAME']][$row['COLUMN_NAME']] = [
                    'type'     => snap_sync_col_type($row['COLUMN_TYPE']),
                    'nullable' => ($row['IS_NULLABLE'] === 'YES'),
                    'default'  => $row['COLUMN_DEFAULT'],
                    'key'      => (string) ($row['COLUMN_KEY'] ?? ''),
                ];
            }

            foreach ($canonical_cols as $tbl => $cols) {
                if (!isset($live_schema[$tbl])) continue; // table just created above — all cols present

                foreach ($cols as $col => $meta) {
                    try {
                        $def_sql = trim(preg_replace('/^`?' . preg_quote($col, '/') . '`?\s+/i', '', $meta['def_sql']));

                        if (!isset($live_schema[$tbl][$col])) {
                            // Column is missing — ADD it
                            $pdo->exec("ALTER TABLE `{$tbl}` ADD COLUMN `{$col}` {$def_sql}");
                            $report['columns_added'][] = "{$tbl}.{$col}";
                        } else {
                            $live_t = $live_schema[$tbl][$col]['type'];
                            $live_n = $live_schema[$tbl][$col]['nullable'];
                            $default_differs = isset($meta['continued_default'])
                                && !in_array($live_schema[$tbl][$col]['default'],
                                    [$meta['continued_default'], $pdo->quote($meta['continued_default'])], true);
                            if (!snap_types_equivalent($live_t, $meta['type'])
                                || $live_n !== $meta['nullable'] || $default_differs) {
                                // SS-1949: MODIFY COLUMN must not declare a primary key
                                // the table already has on this column; MySQL and
                                // MariaDB refuse that with error 1068 (multiple primary
                                // key) and the correction is never made. The key itself
                                // is left exactly as it is.
                                if (!empty($meta['inline_pk']) && $live_schema[$tbl][$col]['key'] === 'PRI') {
                                    $def_sql = (string) preg_replace(
                                        "/\s+PRIMARY\s+KEY(?=\s+COMMENT\s+'|\s*$)/i", '', $def_sql, 1);
                                }
                                $modify = "ALTER TABLE `{$tbl}` MODIFY COLUMN `{$col}` {$def_sql}";
                                if ($live_n && !$meta['nullable']) {
                                    $nulls = snap_schema_sync_require_not_null($pdo, $tbl, $col, $modify);
                                    if ($nulls > 0) {
                                        $report['errors'][] = "SYNC {$tbl}.{$col}: {$nulls} rows contain NULL; "
                                            . 'the column was left unchanged.';
                                        continue;
                                    }
                                } else {
                                    $pdo->exec($modify);
                                }
                                $why = [];
                                if ($live_t !== $meta['type']) {
                                    $why[] = $live_t . ' → ' . $meta['type'];
                                }
                                if ($live_n !== $meta['nullable']) {
                                    $why[] = ($live_n ? 'nullable' : 'NOT NULL') . ' → ' . ($meta['nullable'] ? 'nullable' : 'NOT NULL');
                                }
                                if ($default_differs) $why[] = 'restored canonical default';
                                $report['columns_added'][] = "[schema-sync] {$tbl}.{$col} (corrected: " . implode(', ', $why) . ")";
                            } else {
                                $report['skipped'][] = "{$tbl}.{$col}";
                            }
                        }
                    } catch (\PDOException $e) {
                        $report['errors'][] = "SYNC {$tbl}.{$col}: " . $e->getMessage();
                    }
                }
            }
        } catch (\PDOException $e) {
            $report['errors'][] = "Column sync query failed: " . $e->getMessage();
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 2b. ALBUM SLUG BACKFILL — must run BEFORE the UNIQUE key below
    //
    // snap_albums gained album_slug for /<album>/<category>/<slug>. Existing
    // albums have '' and need a slug derived from their name.
    //
    // ORDER MATTERS AND IS THE WHOLE POINT. The UNIQUE key cannot be added
    // before the backfill, because every unset row holds '' and the second one
    // would collide. And it must not be added after a backfill that left
    // duplicates, because a failing ALTER on a live site is a worse outcome
    // than a missing index -- WEB's ruling, and he is right. So: backfill
    // first, then PRE-FLIGHT for duplicates, then add the key only if the
    // pre-flight is clean. If it is not, the key is skipped and SAID OUT LOUD
    // in the report rather than failing the pass.
    //
    // NEVER OVERWRITES A SLUG THE OWNER HAS SET: the WHERE only ever matches
    // the empty string.
    // ─────────────────────────────────────────────────────────────────────────

    $album_slug_ready = false;
    try {
        $has_album_slug = $pdo->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'snap_albums'
                AND COLUMN_NAME = 'album_slug'"
        );
        $has_album_slug->execute();
        if ((int)$has_album_slug->fetchColumn() === 1) {
            require_once __DIR__ . '/slug.php';

            // The backfill itself lives in core/slug.php as
            // snap_backfill_album_slugs() rather than inline here, so the test
            // can CALL it instead of reading this file's source text. It was
            // inline first, and mutation proof found three mutants the test
            // could not see -- see that function's docblock.
            $bf = snap_backfill_album_slugs($pdo);
            foreach ($bf['assigned'] as $aid => $aslug) {
                $report['columns_added'][] = "album_slug #{$aid} = {$aslug}";
            }

            if ($bf['unique_ok']) {
                $album_slug_ready = true;
            } else {
                $report['errors'][] = 'album_slug UNIQUE key NOT added: '
                    . count($bf['duplicates']) . ' duplicate slug(s) and ' . $bf['unset']
                    . ' unset row(s) remain. The index is skipped on purpose -- a '
                    . 'failing ALTER on a live site is worse than a missing key. '
                    . 'Duplicates: ' . implode(', ', array_map(
                        static fn(array $d): string => $d['album_slug'] . ' x' . $d['n'],
                        array_slice($bf['duplicates'], 0, 5)));
            }
        }
    } catch (\PDOException $e) {
        $report['errors'][] = 'album_slug backfill: ' . $e->getMessage();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 3. INDEX ADDITIONS — idempotent via INFORMATION_SCHEMA.STATISTICS
    // ─────────────────────────────────────────────────────────────────────────

    $index_additions = [
        ['snap_tags', 'idx_tags_color_family',
            "ALTER TABLE `snap_tags` ADD INDEX `idx_tags_color_family` (`color_family`)"],
        // 0.7.469 — snap_images shipped with ONLY a PRIMARY KEY, so the feed query
        // (WHERE img_status='published' AND img_date <= ? ORDER BY sort_order, id)
        // full-scanned and filesorted on every render. Existing installs need these
        // retrofitted; fresh installs get them from the canonical schema.
        ['snap_images', 'idx_images_status_sort',
            "ALTER TABLE `snap_images` ADD INDEX `idx_images_status_sort` (`img_status`, `sort_order`, `id`)"],
        ['snap_images', 'idx_images_status_date',
            "ALTER TABLE `snap_images` ADD INDEX `idx_images_status_date` (`img_status`, `img_date`)"],
        // 0.7.987D (CT110 outage) — the archive COUNT/LIST excludes images that
        // are a published post's signature via NOT EXISTS (... WHERE
        // p.signature_image_id = i.id ...). snap_posts had no index on that
        // column, so the subquery scanned snap_posts for every image row. The
        // imageFilter() pivot rewrite already rides existing keys (snap_post_images
        // uq_image, snap_posts PRIMARY); this one index makes the signature
        // exclusion an index seek too.
        ['snap_posts', 'idx_posts_signature_image',
            "ALTER TABLE `snap_posts` ADD INDEX `idx_posts_signature_image` (`signature_image_id`)"],
        // 0.7.989D (SQL audit, Muse) — two unindexed snap_images columns that
        // drove per-row scans on hot paths. post_id: the cover/stats
        // LEFT JOIN snap_images ON i.post_id = p.id (multisite-api.php:1054,
        // gyss-api.php cover fallbacks, smack-post-long.php, cover-assign.php)
        // probed it with no index, so every published post scanned snap_images.
        // img_checksum: the RSS orphan stream hides an image whose checksum
        // matches another published image via NOT EXISTS, scanning the published
        // set per orphan row, twice per feed hit.
        ['snap_images', 'idx_images_post_id',
            "ALTER TABLE `snap_images` ADD INDEX `idx_images_post_id` (`post_id`)"],
        ['snap_images', 'idx_images_checksum',
            "ALTER TABLE `snap_images` ADD INDEX `idx_images_checksum` (`img_checksum`)"],
        // 0.7.989D (SQL audit B3) — img_slug unindexed, so SELECT ... WHERE
        // img_slug = ? full-scanned: photographBySlug on every public photo view
        // (core/public-repository.php:310) and the import slug-uniqueness probes
        // in flkrfckr/threeacross/smackthemup/fediverse. One index seeks them all.
        ['snap_images', 'idx_images_slug',
            "ALTER TABLE `snap_images` ADD INDEX `idx_images_slug` (`img_slug`)"],
        // SS-1407 A1 — snap_images.user_id is declared in the canonical schema
        // WITH its index (KEY idx_images_user_id), so a fresh install gets
        // both. An UPGRADED install gets only the column: section 2 above
        // diffs columns out of the canonical file and never reads its KEY
        // lines, and section 3 is a hand-kept list. So every existing site on
        // the fleet -- which is all of them -- would run the author filter
        // unindexed.
        //
        // Two queries use it, and both are the kind that scan the largest
        // table a photoblog has: archive.php's author filter
        // (`WHERE i.user_id IN (...)`, archive.php:416) and the photographer
        // filter in core/skin-view-model.php. Both are guarded and degrade
        // quietly when the column is absent, which is why nobody noticed the
        // index was missing either.
        ['snap_images', 'idx_images_user_id',
            "ALTER TABLE `snap_images` ADD INDEX `idx_images_user_id` (`user_id`)"],
    ];

    // The album_slug UNIQUE key is conditional on the pre-flight above, so it
    // is appended rather than listed: an unconditional entry here would try the
    // ALTER on a database the backfill could not clean, which is the exact
    // failure the pre-flight exists to prevent.
    // ─────────────────────────────────────────────────────────────────────────
    // THE UNIQUE KEY IS HELD, AND THIS IS A DEFECT IN MY OWN EARLIER COMMIT.
    //
    // A clean pre-flight is NOT sufficient. album_slug is NOT NULL DEFAULT '',
    // and THREE insert paths create an album without naming the column, so
    // every album they make starts with the same empty slug:
    //
    //   smack-albums.php:97          the admin "new album" form
    //   core/flkrfckr-api.php:399    the Flickr importer, which creates albums
    //                                as it runs
    //   core/smackthemup-api.php:83  the SMACK THEM UP album endpoint
    //
    // With the key present the FIRST such album inserts and the SECOND fails on
    // a duplicate key. Proved rather than reasoned about: two inserts in that
    // exact shape against a table carrying the key, and the second one raises
    // an integrity-constraint violation. So adding the key would break album
    // creation everywhere, and would break a Flickr import PART WAY THROUGH.
    //
    // Nothing is broken in the field: this sync pass is only reached from
    // smack-update.php and core/multisite-api.php, and the commit that added
    // the backfill has never been pushed, built or deployed. The key simply
    // must not ship before the inserts mint a slug.
    //
    // THE TWO CORE INSERTS NOW CALL snap_unique_slug(). The admin form is not
    // mine to edit, so the key stays held until that one does too -- a half
    // repair would still break the page a person actually uses. Turning this on
    // is a deliberate act with a one-line change, not something a clean
    // pre-flight should decide by itself.
    $album_slug_inserts_mint_a_slug = false;   // smack-albums.php:97 outstanding
    if ($album_slug_ready && $album_slug_inserts_mint_a_slug) {
        $index_additions[] = ['snap_albums', 'uq_album_slug',
            "ALTER TABLE `snap_albums` ADD UNIQUE KEY `uq_album_slug` (`album_slug`)"];
    } elseif ($album_slug_ready) {
        $report['skipped'][] = 'INDEX snap_albums.uq_album_slug (held: an album '
            . 'can still be created without a slug, so a second one would '
            . 'collide on the empty string — see the comment at this gate)';
    }

    $idx_check = $pdo->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = ?
           AND INDEX_NAME   = ?"
    );

    foreach ($index_additions as [$table, $index, $ddl]) {
        try {
            $idx_check->execute([$table, $index]);
            $exists = (int) $idx_check->fetchColumn();

            if ($exists) {
                $report['skipped'][] = "INDEX {$table}.{$index}";
                continue;
            }

            $ps = $pdo->query($ddl);
            if ($ps !== false) $ps->closeCursor();
            $report['columns_added'][] = "INDEX {$table}.{$index}";

        } catch (\PDOException $e) {
            $report['errors'][] = "ADD INDEX {$table}.{$index}: " . $e->getMessage();
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 4. ENUM REPAIRS — fix enum columns on existing tables
    //    CREATE TABLE IF NOT EXISTS cannot update an existing column type.
    //    This section detects stale enum values and ALTERs them to match the
    //    canonical schema. Each entry checks COLUMN_TYPE before acting.
    // ─────────────────────────────────────────────────────────────────────────

    $enum_repairs = [

        // Migration 032: satellite → spoke rename. If the table existed before
        // that migration, the enum may still say ('hub','satellite').
        [
            'table'    => 'snap_multisite_nodes',
            'column'   => 'role',
            'bad'      => "'satellite'",                     // substring present in stale enum
            'good'     => "'spoke'",                         // substring expected in repaired enum
            'alter'    => "ALTER TABLE `snap_multisite_nodes`
                           MODIFY COLUMN `role` enum('hub','satellite','spoke') COLLATE utf8mb4_unicode_ci NOT NULL",
            'update'   => "UPDATE `snap_multisite_nodes` SET `role` = 'spoke' WHERE `role` = 'satellite'",
            'fix_blank'=> "UPDATE `snap_multisite_nodes` SET `role` = 'spoke' WHERE `role` = '' AND `site_url` != ''",
            'finalise' => "ALTER TABLE `snap_multisite_nodes`
                           MODIFY COLUMN `role` enum('hub','spoke') COLLATE utf8mb4_unicode_ci NOT NULL",
        ],

    ];

    $col_type_check = $pdo->prepare(
        "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = ?
           AND COLUMN_NAME  = ?"
    );

    foreach ($enum_repairs as $repair) {
        try {
            $col_type_check->execute([$repair['table'], $repair['column']]);
            $col_type = $col_type_check->fetchColumn();

            if ($col_type === false) {
                // Table or column doesn't exist yet — nothing to repair.
                $report['skipped'][] = "ENUM {$repair['table']}.{$repair['column']} (column absent)";
                continue;
            }

            if (str_contains($col_type, $repair['good']) && !str_contains($col_type, $repair['bad'])) {
                // Already correct.
                $report['skipped'][] = "ENUM {$repair['table']}.{$repair['column']}";
                continue;
            }

            // Widen enum to include both old and new values
            $pdo->exec($repair['alter']);

            // Migrate rows from old value to new
            $changed = $pdo->exec($repair['update']);
            $report['columns_added'][] = "ENUM {$repair['table']}.{$repair['column']}: migrated {$changed} row(s)";

            // Fix any blank rows left by MySQL silent-fail inserts
            if (!empty($repair['fix_blank'])) {
                $blank_fixed = $pdo->exec($repair['fix_blank']);
                if ($blank_fixed > 0) {
                    $report['columns_added'][] = "ENUM {$repair['table']}.{$repair['column']}: fixed {$blank_fixed} blank row(s)";
                }
            }

            // Shrink enum to canonical set
            $pdo->exec($repair['finalise']);

        } catch (\PDOException $e) {
            $report['errors'][] = "ENUM REPAIR {$repair['table']}.{$repair['column']}: " . $e->getMessage();
        }
    }

    return $report;
}
// ===== SNAPSMACK EOF =====
