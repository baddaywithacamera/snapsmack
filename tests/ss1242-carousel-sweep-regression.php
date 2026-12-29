<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: last line must be the canonical EOF marker.

// Use the production sweep and real SQL with a local queue recorder.
$source = file_get_contents(__DIR__ . '/../core/fediverse.php');
$start = strpos($source, 'function sv_sweep_new_posts(');
$end = $start === false ? false : strpos($source, "\n}\n", $start);
if ($end === false) throw new RuntimeException('Federation sweep function missing');
eval(substr($source, $start, $end + 2 - $start));

function sv_follower_inboxes(PDO $pdo): array { return ['https://fixture.invalid/inbox']; }
function sv_note_for_image(PDO $pdo, array $row, array $settings): array { return ['id' => 'image:' . $row['id']]; }
function sv_note_for_post(PDO $pdo, array $row, array $settings): array { return ['id' => 'post:' . $row['id']]; }
function sv_create_for_note(array $note, array $settings): array { return ['object' => $note]; }
function sv_reverse_trigram_groups(array $rows): array { return $rows; }
function sv_set_setting(PDO $pdo, array &$settings, string $key, string $value): void { $settings[$key] = $value; }
function sv_queue_delivery(PDO $pdo, string $inbox, string $payload): void {
    $pdo->prepare('INSERT INTO recorded_deliveries VALUES (?)')->execute([$payload]);
}

$sqliteClass = class_exists('Pdo\\Sqlite') ? 'Pdo\\Sqlite' : PDO::class;
$pdo = new $sqliteClass('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$registerFunction = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
$pdo->$registerFunction('NOW', static fn() => date('Y-m-d H:i:s'));
$pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_status TEXT, img_date TEXT, post_id INTEGER)');
$pdo->exec('CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, status TEXT, created_at TEXT, post_type TEXT, fedi_enabled INTEGER, fedi_pushed_at TEXT)');
$pdo->exec('CREATE TABLE recorded_deliveries (payload TEXT)');
$pdo->exec("INSERT INTO snap_images VALUES (1, 'published', '2020-01-02 00:00:00', NULL), (2, 'published', '2020-01-02 00:00:00', 3)");
$pdo->exec("INSERT INTO snap_posts VALUES (3, 'published', '2020-01-02 00:00:00', 'carousel', 1, NULL), (4, 'published', '2020-01-02 00:00:00', 'single', 0, NULL)");

foreach (['carousel' => ['post:3'], 'photoblog' => ['image:1', 'post:3'], 'smacktalk' => ['image:1', 'post:3']] as $mode => $expected) {
    $pdo->exec('DELETE FROM recorded_deliveries');
    $settings = [
        'site_mode' => $mode,
        'fediverse_last_img_federated_at' => '2020-01-01 00:00:00',
        'fediverse_last_post_federated_at' => '2020-01-01 00:00:00',
    ];
    $result = sv_sweep_new_posts($pdo, $settings);
    $ids = array_map(
        static fn(string $payload): string => json_decode($payload, true, 512, JSON_THROW_ON_ERROR)['object']['id'],
        $pdo->query('SELECT payload FROM recorded_deliveries ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN)
    );
    if ($ids !== $expected || $result !== [count($expected), count($expected)]) {
        throw new RuntimeException("$mode queued " . implode(', ', $ids) . '; expected ' . implode(', ', $expected));
    }
    if (sv_sweep_new_posts($pdo, $settings) !== [0, 0] || $settings['fediverse_last_img_federated_id'] !== '1') {
        throw new RuntimeException("$mode must advance both cursors without queuing duplicates");
    }
    echo "PASS $mode queues only eligible Create activities and advances both cursors\n";
}
// ===== SNAPSMACK EOF =====
