<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * Edit User: a new password must be typed twice (PM room 16401, Sean:
 * "right now you can enter a typoed password without being able to tell").
 *
 * Executes the real code twice over:
 *   1. snapsmack_password_reset_refusal() on every case that matters.
 *   2. smack-edit-user.php's own save block, lifted from the page as it is
 *      and run against a stand-in PDO that records every write, so a refused
 *      save is proven to write NOTHING rather than merely to show an error.
 * The browser half (SHOW/HIDE and the match message) is in
 * tests/extracted-js-behaviour-browser.cjs.
 */

$root = dirname(__DIR__);
require_once $root . '/core/auth-recovery.php';

$failures = [];
$check = static function (bool $ok, string $what) use (&$failures): void {
    if (!$ok) $failures[] = $what;
};

// --- 1. the rule -------------------------------------------------------------
$check(snapsmack_password_reset_refusal('', '') === null, 'blank and blank was refused (blank means retain current)');
$check(snapsmack_password_reset_refusal('', 'leftover') === 'You typed a confirmation but no new password. Nothing was saved.',
    'a confirmation typed with no new password was allowed, or with the wrong message (PM 16420)');
$check(snapsmack_password_reset_refusal('correct horse', 'correct horse') === null, 'two matching passwords were refused');
$check(snapsmack_password_reset_refusal('correct horse', 'correct hrose') !== null, 'a typo in the confirmation was allowed');
$check(snapsmack_password_reset_refusal('correct horse', '') !== null, 'a new password with an empty confirmation was allowed');
$check(snapsmack_password_reset_refusal('Secret', 'secret') !== null, 'a case difference was treated as a match');

// --- 2. the page's own save block -------------------------------------------
$page = (string)file_get_contents($root . '/smack-edit-user.php');
$check(str_contains($page, "require_once 'core/auth-recovery.php'"), 'smack-edit-user.php no longer loads core/auth-recovery.php');
$start = strpos($page, "if (isset(\$_POST['update_user'])) {");
$end = $start === false ? false : strpos($page, "\$page_title", $start);
$check($start !== false && $end !== false, 'could not find the update_user save block in smack-edit-user.php');

final class EditUserRecordingPdo
{
    public array $writes = [];
    public function prepare(string $sql): object
    {
        $pdo = $this;
        return new class($pdo, $sql) {
            public function __construct(private EditUserRecordingPdo $pdo, private string $sql) {}
            public function execute(array $params = []): bool
            {
                if (stripos($this->sql, 'UPDATE') === 0) $this->pdo->writes[] = [$this->sql, $params];
                return true;
            }
            public function fetch(): array { return ['id' => 7, 'username' => 'cordwainer']; }
        };
    }
}

$runSave = static function (string $block, array $post): array {
    $_POST = $post;
    $pdo = new EditUserRecordingPdo();
    $stmt = $pdo->prepare('SELECT * FROM snap_users WHERE id = ?');
    $uid = 7;
    $err = null;
    $msg = null;
    eval($block);
    return [$pdo->writes, $err, $msg];
};

// The value bound to one column, found from the SQL, so a new column in the
// statement does not move the one being checked.
$bound = static function (array $write, string $column): mixed {
    [$sql, $params] = $write;
    $at = strpos($sql, $column . ' = ');
    return $at === false ? null : ($params[substr_count(substr($sql, 0, $at), '?')] ?? null);
};

if ($start !== false && $end !== false) {
    $block = substr($page, $start, $end - $start);
    $base = ['update_user' => '1', 'display_name' => 'C', 'email' => 'c@example.test', 'user_role' => 'editor'];

    [$writes, $err] = $runSave($block, $base + ['password' => 'correct horse', 'password_confirm' => 'correct hrose']);
    $check($writes === [], 'a mismatched reset still WROTE to snap_users: ' . json_encode($writes));
    $check(is_string($err) && $err !== '', 'a mismatched reset showed no error');

    [$writes, $err, $msg] = $runSave($block, $base + ['password' => 'correct horse', 'password_confirm' => 'correct horse']);
    $check(count($writes) === 1 && str_contains($writes[0][0], 'password_hash = ?'), 'a matching reset did not save the new password hash');
    $check(count($writes) === 1 && password_verify('correct horse', (string)$bound($writes[0], 'password_hash')), 'the saved hash is not of the typed password');
    $check($err === null && $msg !== null, 'a matching reset reported an error');
    $check(count($writes) === 1 && preg_match('/ WHERE id = \?$/', $writes[0][0]) === 1
        && end($writes[0][1]) === 7, 'the save is not limited to the edited user');

    [$writes, $err] = $runSave($block, $base + ['password' => '', 'password_confirm' => '']);
    $check(count($writes) === 1 && !str_contains($writes[0][0], 'password_hash'), 'a blank reset did not save the other fields, or touched the password');
    $check($err === null, 'a blank reset reported an error');

    [$writes, $err] = $runSave($block, $base + ['password' => '', 'password_confirm' => 'meant to change it']);
    $check($writes === [], 'a confirmation with no new password still WROTE to snap_users');
    $check(is_string($err) && str_contains($err, 'no new password'), 'a confirmation with no new password showed no error');

    [$writes] = $runSave($block, $base + ['password' => '']);
    $check(count($writes) === 1, 'a form posted without the confirmation field (an older page in a tab) failed to save the other fields');
}

// --- markup: no inline style, the shared script, both toggles ---------------
$check(substr_count($page, 'data-toggle-pass="edit-user-password') === 2, 'Edit User does not have a SHOW/HIDE toggle on both fields');
$check(str_contains($page, 'assets/js/ss-password-fields.js'), 'Edit User does not load assets/js/ss-password-fields.js');
$check(str_contains($page, 'assets/css/ss-password-fields.css') && is_file($root . '/assets/css/ss-password-fields.css'),
    'Edit User does not load assets/css/ss-password-fields.css, so the toggle and message are unstyled');
$check(str_contains($page, 'name="password_confirm"'), 'Edit User has no confirmation field');

if ($failures) {
    fwrite(STDERR, "FAIL edit-user password confirmation:\n  - " . implode("\n  - ", $failures) . "\n");
    exit(1);
}
echo "Edit User password confirmation holds: rule (6 cases, confirm-only refused), a mismatch writes nothing, a match saves the typed password, blank retains it, both fields toggle.\n";

// ===== SNAPSMACK EOF =====
