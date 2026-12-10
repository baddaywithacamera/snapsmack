<?php
/**
 * SNAPSMACK - Choose this site's login address (SS-1677)
 *
 * Every install gets its own private login address (Sean, 30 November).
 * Until one is chosen the login answers at /snap-in; owners have 30 days,
 * then the next login is sent here before anything else (core/auth-smack.php).
 *
 * Saving asks for the password and 2FA code (core/reauth.php, the same
 * step-up the AI cost acceptance uses), and the address is checked against
 * every route, file and slug on the site so it can never shadow a page or
 * be shadowed by one. core/login-address.php holds the rules.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once 'core/auth-smack.php';
require_once 'core/login-address.php';
require_once 'core/reauth.php';

// The login address is the site owner's setting.
smack_require_admin();

$login_settings = snapsmack_login_settings($pdo);
$chosen         = snapsmack_login_slug_chosen($login_settings);
$deadline       = snapsmack_login_deadline($pdo, $login_settings);
$err            = '';
$saved_url      = '';

// A value saved through the old Settings field never worked, but it is what
// the owner wanted, so offer it as the starting suggestion.
$suggestion = $chosen ? snapsmack_login_slug($login_settings) : trim((string)($login_settings['login_slug'] ?? ''), '/');
if ($suggestion === SNAPSMACK_LOGIN_DEFAULT) $suggestion = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!empty($_POST['fleet_opt_out'])) {
        $auth = reauth_verify($pdo, (string)($_POST['reauth_password'] ?? ''), (string)($_POST['reauth_totp'] ?? ''));
        if (empty($auth['ok'])) {
            $err = (string)($auth['error'] ?? 'Verification failed.');
        } else {
            snapsmack_login_fleet_opt_out($pdo);
            $login_settings = snapsmack_login_settings($pdo);
        }
    } else {
        $slug = strtolower(trim((string)($_POST['login_slug'] ?? ''), " /\t\n\r"));
        $suggestion = $slug;
        $problem = snapsmack_login_slug_problem($slug, __DIR__, $pdo);
        if ($problem !== '') {
            $err = $problem;
        } elseif ($chosen && $slug === snapsmack_login_slug($login_settings)) {
            $err = 'That is already this site\'s login address.';
        } else {
            $auth = reauth_verify($pdo, (string)($_POST['reauth_password'] ?? ''), (string)($_POST['reauth_totp'] ?? ''));
            if (empty($auth['ok'])) {
                $err = (string)($auth['error'] ?? 'Verification failed.');
            } else {
                snapsmack_login_save_choice($pdo, $slug);
                snapsmack_login_fleet_opt_out($pdo);
                $login_settings = snapsmack_login_settings($pdo);
                $chosen = true;
                $saved_url = snapsmack_login_url($login_settings, BASE_URL);
            }
        }
    }
}

$page_title = "Login Address";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <div class="header-row">
        <h2>LOGIN ADDRESS</h2>
    </div>

    <div class="box">
        <?php if ($saved_url !== ''): ?>
            <div class="alert alert-success">
                Saved. This site's login page is now
                <strong><?php echo htmlspecialchars($saved_url); ?></strong>.
                Bookmark it now. The old /snap-in address no longer opens the login.
            </div>
            <p class="dim">
                Desktop tools that log in to this site (SMACK UP YOUR BACKUP and others) need the new
                address in their site profile. A Break-Glass card printed before today shows the old
                address; the card still works for recovery, and a new card shows this one.
            </p>
            <a href="smack-dashboard.php" class="master-update-btn">CONTINUE</a>
        <?php else: ?>
            <p class="dim">
                <?php if ($chosen): ?>
                    This site's login page is at
                    <strong><?php echo htmlspecialchars(snapsmack_login_url($login_settings, BASE_URL)); ?></strong>.
                    You can change it here.
                <?php elseif (snapsmack_login_choice_overdue($login_settings, $deadline)): ?>
                    Choose a private address for this site's login page before you continue.
                    It replaces /snap-in, which every SNAPSMACK site shares and every scanner knows.
                <?php else: ?>
                    Choose a private address for this site's login page. It replaces /snap-in,
                    which every SNAPSMACK site shares and every scanner knows.
                    <?php echo (int)snapsmack_login_days_left($deadline); ?> day(s) left before it is required.
                <?php endif; ?>
            </p>

            <?php if ($err !== ''): ?>
                <div class="alert alert-error"><?php echo htmlspecialchars($err); ?></div>
            <?php endif; ?>

            <form method="POST" id="login-address-form" autocomplete="off">
                <?php csrf_field(); ?>
                <label for="login-slug">NEW LOGIN ADDRESS</label>
                <p class="dim"><?php echo htmlspecialchars(rtrim(BASE_URL, '/')); ?>/</p>
                <input type="text" name="login_slug" id="login-slug" value="<?php echo htmlspecialchars($suggestion); ?>"
                       minlength="8" maxlength="64" pattern="[a-z0-9](?:[a-z0-9]|-(?!-)){6,62}[a-z0-9]" required autofocus
                       spellcheck="false" autocapitalize="off">
                <p class="dim">8 to 64 characters: lowercase letters, numbers and hyphens.</p>

                <label for="reauth-password">YOUR PASSWORD</label>
                <input type="password" name="reauth_password" id="reauth-password" autocomplete="current-password" required>

                <label for="reauth-totp">2FA CODE</label>
                <input type="text" name="reauth_totp" id="reauth-totp" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="9">

                <button type="submit" class="master-update-btn">SAVE LOGIN ADDRESS</button>
            </form>

            <?php if (snapsmack_login_fleet_enabled($login_settings)): ?>
                <hr>
                <p class="dim">
                    This site is currently following the hub&rsquo;s fleet login address
                    (due <?php echo htmlspecialchars(gmdate('Y-m-d', snapsmack_login_fleet_due_at($login_settings))); ?>).
                    You can stop following the hub locally below (requires your password and 2FA).
                </p>
                <form method="POST" autocomplete="off">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="fleet_opt_out" value="1">
                    <label for="optout-password">YOUR PASSWORD</label>
                    <input type="password" name="reauth_password" id="optout-password" autocomplete="current-password" required>
                    <label for="optout-totp">2FA CODE</label>
                    <input type="text" name="reauth_totp" id="optout-totp" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="9">
                    <button type="submit" class="btn-clear">STOP FOLLOWING HUB LOGIN ADDRESS</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
