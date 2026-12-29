<?php
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.
declare(strict_types=1);

/**
 * Ratchet for dynamic SQL passed to prepare(), query() or exec() in shipped PHP.
 * This is a lexical inventory. It does not decide whether a dynamic query is
 * safe, or follow values through helpers, object properties or across files.
 */

/** Return an expression up to an outer argument or statement delimiter. */
function sqlExpression(array $tokens, int $start): array
{
    $depth = 0;
    for ($end = $start, $count = count($tokens); $end < $count; $end++) {
        $token = $tokens[$end];
        if ($depth === 0 && $token->is([',', ';', ')', ']', '}', T_CLOSE_TAG])) {
            break;
        }
        if ($token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;
        } elseif ($token->is([')', ']', '}'])) {
            $depth--;
        }
    }
    return array_slice($tokens, $start, $end - $start);
}

/** Literal concatenation, parentheses and interpolation-free heredocs are static. */
function sqlIsLiteral(array $expression): bool
{
    foreach ($expression as $token) {
        if (!$token->is([
            T_CONSTANT_ENCAPSED_STRING, T_START_HEREDOC, T_ENCAPSED_AND_WHITESPACE,
            T_END_HEREDOC, '(', ')', '.',
        ])) {
            return false;
        }
    }
    return true;
}

function sqlLooksLikeQuery(array $expression): bool
{
    foreach ($expression as $token) {
        if ($token->is(['(', '"', T_START_HEREDOC])) {
            continue;
        }
        return $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])
            && preg_match(
                '/^\s*(?:SELECT\s|WITH\s|INSERT\s+INTO\s|REPLACE\s+INTO\s|UPDATE\s|DELETE\s+FROM\s|'
                . '(?:CREATE|ALTER|DROP|TRUNCATE)\s+(?:TABLE|INDEX|DATABASE)\s)/i',
                ltrim($token->text, "'\"")
            ) === 1;
    }
    return false;
}

/** Keys are independent of file line numbers and whitespace between PHP tokens. */
function sqlRecord(array &$findings, string $kind, array $expression, int $line): void
{
    $parts = array_map(static fn(PhpToken $token): string => $token->text, $expression);
    $hash = substr(hash('sha256', implode("\0", $parts)), 0, 24);
    $findings[$kind . ':' . $hash][] = $line;
}

function sqlInventory(string $source): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($source),
        static fn(PhpToken $token): bool => !$token->isIgnorable()
    ));
    $findings = [];
    $queryVariables = [];
    $assignments = [];
    foreach ($tokens as $index => $token) {
        $next = $tokens[$index + 1] ?? null;
        if ($token->is(T_VARIABLE) && $next?->is(['=', T_CONCAT_EQUAL])) {
            $assignments[] = [$token, $next, $index + 2];
            continue;
        }
        $method = strtolower($token->text);
        if (!$token->is(T_STRING) || !in_array($method, ['prepare', 'query', 'exec'], true)
            || !$next?->is('(')
            || !($tokens[$index - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            continue;
        }
        $start = $index + 2;
        if (($tokens[$start] ?? null)?->is(T_STRING) && ($tokens[$start + 1] ?? null)?->is(':')) {
            $start += 2; // SQL supplied as the named first argument.
        }
        $expression = sqlExpression($tokens, $start);
        if ($expression === [] || (count($expression) === 1 && $expression[0]->is(T_ELLIPSIS))) {
            continue;
        }
        if (sqlIsLiteral($expression)) {
            continue;
        }
        sqlRecord($findings, $method, $expression, $token->line);
        if (count($expression) === 1 && $expression[0]->is(T_VARIABLE)) {
            $queryVariables[$expression[0]->text] = true;
        }
    }

    // Also record SQL construction before the call so moving an interpolation
    // into an assignment does not make a fixed prepare($sql) site hide it.
    foreach ($assignments as [$variable, $operator, $start]) {
        $expression = sqlExpression($tokens, $start);
        if ($expression !== [] && !sqlIsLiteral($expression)
            && (isset($queryVariables[$variable->text]) || sqlLooksLikeQuery($expression))) {
            sqlRecord($findings, 'build', [$variable, $operator, ...$expression], $variable->line);
        }
    }
    ksort($findings);
    return $findings;
}

/** Report only sites above the recorded count, including new copies of old shapes. */
function sqlNewSites(array $observed, array $baseline): array
{
    $new = [];
    foreach ($observed as $key => $lines) {
        $extra = array_slice($lines, $baseline[$key] ?? 0);
        if ($extra !== []) {
            $new[$key] = $extra;
        }
    }
    return $new;
}

function sqlApplicationFiles(string $root): array
{
    $files = glob($root . '/*.php') ?: [];
    foreach (['core', 'projects', 'skins', 'smack-central'] as $directory) {
        $children = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $root . '/' . $directory,
            FilesystemIterator::SKIP_DOTS
        ));
        foreach ($children as $file) {
            if ($file->isFile() && !$file->isLink() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }
    sort($files);
    return $files;
}

function sqlCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$static = <<<'PHP'
<?php
// $pdo->exec("A comment with $value");
$pdo->prepare('SELECT title FROM fixture WHERE id = ?')->execute([$id]);
$pdo->prepare(query: ('SELECT title ' . 'FROM fixture'));
$pdo->query(<<<'SQL'
SELECT title FROM fixture
SQL
);
$callable = $pdo->prepare(...);
PHP;
$dynamic = <<<'PHP'
<?php
$pdo->query("SELECT title FROM {$fixtureTable}");
$pdo->exec('DELETE FROM fixture WHERE id = ' . $fixtureId);
$sql = "SELECT title FROM $fixtureTable";
$pdo->prepare($sql);
$sql .= $fixtureSuffix;
PHP;

sqlCheck(sqlInventory($static) === [], 'Bound parameters and static expressions must pass.');
$fixtureSites = sqlInventory($dynamic);
$fixtureKinds = array_count_values(array_map(static fn(string $key): string => explode(':', $key, 2)[0], array_keys($fixtureSites)));
sqlCheck($fixtureKinds === ['build' => 2, 'exec' => 1, 'prepare' => 1, 'query' => 1],
    'The gate must see interpolation, concatenation, assignments and appends.');
$fixtureBaseline = array_map('count', $fixtureSites);
$shifted = sqlInventory(str_replace('<?php', "<?php\n\n", $dynamic));
sqlCheck(sqlNewSites($shifted, $fixtureBaseline) === [], 'Moving lines must not change the baseline.');
sqlCheck(count(sqlNewSites($fixtureSites, [])) === 5, 'The empty baseline must reject the dynamic fixture.');
$duplicated = sqlInventory($dynamic . "\n" . substr($dynamic, strlen('<?php')));
sqlCheck(count(sqlNewSites($duplicated, $fixtureBaseline)) === 5, 'Copies of recorded shapes must raise a failure.');

$root = str_replace('\\', '/', dirname(__DIR__));
$inventoryOnly = in_array('--inventory', $argv, true);
$baseline = $inventoryOnly ? [] : json_decode(
    file_get_contents(__DIR__ . '/fixtures/dynamic-sql-baseline.json'),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$inventory = [];
$failures = [];
$files = sqlApplicationFiles($root);
foreach ($files as $path) {
    $relative = substr(str_replace('\\', '/', $path), strlen($root) + 1);
    $found = sqlInventory(file_get_contents($path));
    if ($found === []) {
        continue;
    }
    $inventory[$relative] = array_map('count', $found);
    if (!$inventoryOnly) {
        foreach (sqlNewSites($found, $baseline[$relative] ?? []) as $key => $lines) {
            $failures[] = sprintf('%s:%s new dynamic SQL (%s)', $relative, implode(',', $lines), $key);
        }
    }
}
ksort($inventory);
if ($inventoryOnly) {
    echo json_encode($inventory, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}
if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\nUse a literal SQL statement with bound values where possible.\n");
    exit(1);
}
printf("No new dynamic SQL in %d application files (%d files in current inventory).\n", count($files), count($inventory));

// ===== SNAPSMACK EOF =====
