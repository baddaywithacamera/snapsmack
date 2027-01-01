<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

require_once dirname(__DIR__) . '/tools/_build/release-demo-parity.php';

$failures = 0;
function rdpg_check(bool $ok, string $what): void
{
    global $failures;
    if ($ok) return;
    $failures++;
    fwrite(STDERR, "FAIL: {$what}\n");
}

$head = str_repeat('a', 40);
$record = [
    'commit' => $head,
    'status' => 'pass',
    'checked_by' => 'Sean',
    'checked_at' => '2026-11-23T12:00:00-05:00',
    'features' => [[
        'ticket' => 'SS-1543',
        'acceptance' => 'SITE LIKES and FEDIVERSE LIKES show the right totals.',
        'site' => 'https://example.test/smack-multisite-stats.php',
        'result' => 'pass',
        'room_message_id' => 'room-proof-1543',
        'captures' => [
            // A capture must now be a FILE THAT EXISTS, hashed. Two committed
            // files stand in for screenshots here, so the test needs no
            // binaries of its own and writes nothing into the tree.
            ['path' => 'tests/release-demo-parity-gate-regression.php',
             'sha256' => hash_file('sha256', __FILE__)],
            ['path' => 'tools/_build/release-demo-parity.php',
             'sha256' => hash_file('sha256', dirname(__DIR__) . '/tools/_build/release-demo-parity.php')],
        ],
    ]],
];

rdpg_check(rf_demo_parity_record_problem($record, $head) === '',
    'a complete exact-commit real-site record did not pass');

$cases = [
    'wrong commit' => ['commit', str_repeat('b', 40)],
    'failed result' => ['features.0.result', 'fail'],
    'missing acceptance text' => ['features.0.acceptance', ''],
    'missing site' => ['features.0.site', ''],
    'missing room proof' => ['features.0.room_message_id', ''],
    'missing captures' => ['features.0.captures', []],
    // THE HOLE THIS GATE HAD: every one of these used to PASS.
    'a placeholder site' => ['features.0.site', 'FILL IN: the local site'],
    'a placeholder site spelled with a hyphen' => ['features.0.site', 'FILL-IN'],
    'a placeholder room message' => ['features.0.room_message_id', 'TODO'],
    'a placeholder acceptance' => ['features.0.acceptance', 'TBD'],
    'a site that says pending' => ['features.0.site', 'pending'],
    'a bare-string capture' => ['features.0.captures', ['capture-1920.png']],
    'a capture with no hash' => ['features.0.captures', [['path' => 'README.md']]],
    'a capture naming a file that is not there' => ['features.0.captures',
        [['path' => 'tests/no-such-capture.png', 'sha256' => str_repeat('c', 64)]]],
    'a capture whose hash does not match its file' => ['features.0.captures',
        [['path' => 'tests/release-demo-parity-gate-regression.php',
          'sha256' => str_repeat('d', 64)]]],
    'a capture reaching outside the repository' => ['features.0.captures',
        [['path' => '../outside.png', 'sha256' => str_repeat('e', 64)]]],
    'a capture with an absolute path' => ['features.0.captures',
        [['path' => 'C:/outside.png', 'sha256' => str_repeat('f', 64)]]],
];
foreach ($cases as $label => [$path, $value]) {
    $bad = $record;
    $parts = explode('.', $path);
    if (count($parts) === 1) {
        $bad[$parts[0]] = $value;
    } else {
        $bad[$parts[0]][(int)$parts[1]][$parts[2]] = $value;
    }
    rdpg_check(rf_demo_parity_record_problem($bad, $head) !== '',
        "the gate accepted {$label}");
}

$empty = $record;
$empty['features'] = [];
rdpg_check(rf_demo_parity_record_problem($empty, $head) !== '',
    'the gate accepted a record with no changed features');

$raw = json_encode($record, JSON_UNESCAPED_SLASHES);
$fields = rf_demo_parity_note_fields($record, $raw);
rdpg_check(rf_demo_parity_note_problem($fields) === '',
    'the exact-commit record did not produce a valid durable gate summary');
rdpg_check(($fields['demo_parity_record_sha256'] ?? '') === hash('sha256', $raw),
    'the gate note does not bind the supplied parity record by digest');
rdpg_check(($fields['demo_parity_features'][0]['capture_count'] ?? 0) === 2,
    'the gate note did not retain the capture count');

// The note outlives the record file, so a placeholder in it outlives
// everything. Same rule there.
$placeholderNote = $fields;
$placeholderNote['demo_parity_features'][0]['site'] = 'FILL IN';
rdpg_check(rf_demo_parity_note_problem($placeholderNote) !== '',
    'the durable note accepts a placeholder site');
$placeholderRoom = $fields;
$placeholderRoom['demo_parity_features'][0]['room_message_id'] = 'TODO';
rdpg_check(rf_demo_parity_note_problem($placeholderRoom) !== '',
    'the durable note accepts a placeholder room message id');

// Real evidence must still pass: SnapSmack has a feature called Generative
// Fill, so "fill" in capture or site text is legitimate.
rdpg_check(!rf_demo_parity_is_placeholder('the Generative Fill panel on frame 3'),
    'the gate mistakes real evidence for a placeholder');
rdpg_check(rf_demo_parity_is_placeholder('FILL'),
    'the gate accepts a field that is nothing but FILL');

// SS-2157: an unfilled room-message placeholder passed as room proof, because
// PENDING was refused only as the whole field. Each form below was measured
// as ACCEPTED before the fix, in the record and in the durable note.
foreach (['PENDING-ROOM-ID', 'PENDING-ROUND-ID', 'PENDING ROOM ID', 'pending room id',
          'PENDING_ROOM_ID', 'room id pending', 'the Muse review message'] as $unfilled) {
    $bad = $record;
    $bad['features'][0]['room_message_id'] = $unfilled;
    rdpg_check(rf_demo_parity_record_problem($bad, $head) !== '',
        "the gate accepted the room message id {$unfilled}");
    $badNote = $fields;
    $badNote['demo_parity_features'][0]['room_message_id'] = $unfilled;
    rdpg_check(rf_demo_parity_note_problem($badNote) !== '',
        "the durable note accepted the room message id {$unfilled}");
}
// A real id, copied from the 1053D record, still passes both.
$realId = $record;
$realId['features'][0]['room_message_id'] = 'M7FdJTE3XAhwk-Eofa2srkvv';
rdpg_check(rf_demo_parity_record_problem($realId, $head) === '',
    'the gate refused a real Brain Trust message id');
$realNote = rf_demo_parity_note_fields($realId, (string)json_encode($realId));
rdpg_check(rf_demo_parity_note_problem($realNote) === '',
    'the durable note refused a real Brain Trust message id');
// PENDING stays legitimate in prose: SS-2116's feature is the word PENDING.
$pendingProse = $record;
$pendingProse['features'][0]['acceptance'] = 'Skin Admin and the dashboard show PENDING for an unapplied update.';
rdpg_check(rf_demo_parity_record_problem($pendingProse, $head) === '',
    'the gate refused acceptance text that legitimately says PENDING');

// SS-2199: placeholder markers match whole words, not substrings like TODO inside MASTODON.
foreach (['mastodon-1024-2-frames.png', 'PHOTODOC', 'Mastodon client renders two frames'] as $legitimate) {
    rdpg_check(!rf_demo_parity_is_placeholder($legitimate),
        "the gate mistook {$legitimate} for a placeholder");
}
foreach (['TODO', 'TODO: fill me', 'FILL IN', 'FILL-IN', 'TBD', 'PLACEHOLDER'] as $realMarker) {
    rdpg_check(rf_demo_parity_is_placeholder($realMarker),
        "the gate failed to catch real placeholder {$realMarker}");
}
$mastodonRecord = $record;
$mastodonRecord['features'][0]['acceptance'] = 'Mastodon feed card renders two frames cleanly.';
rdpg_check(rf_demo_parity_record_problem($mastodonRecord, $head) === '',
    'the gate refused a Mastodon acceptance line');
$capProblem = rf_demo_parity_capture_problem(
    ['path' => 'evidence/mastodon-1024-2-frames.png', 'sha256' => str_repeat('b', 64)],
    'capture 1'
);
rdpg_check(!str_contains($capProblem, 'placeholder'),
    'the gate refused mastodon-1024-2-frames.png as a placeholder: ' . $capProblem);

$missingDigest = $fields;
unset($missingDigest['demo_parity_record_sha256']);
rdpg_check(rf_demo_parity_note_problem($missingDigest) !== '',
    'the durable note accepts a missing record digest');

$flow = (string)file_get_contents(dirname(__DIR__) . '/tools/release-flow.php');
rdpg_check(str_contains($flow, '--demo-parity-record=<json file>'),
    'gate-note no longer requires the real-site parity record explicitly');
rdpg_check((bool)preg_match('/rf_demo_parity_record_problem\(.*?rf_browser_tests\(\)/s', $flow),
    'gate-note runs the browsers before refusing an invalid parity record');

if ($failures > 0) {
    fwrite(STDERR, "\nRelease demo-parity gate FAILED with {$failures} problem(s).\n");
    exit(1);
}
print("Release demo-parity gate: exact commit, acceptance, real site, room proof and captures required.\n");
exit(0);
// ===== SNAPSMACK EOF =====
