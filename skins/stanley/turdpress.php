<?php defined('SNAPSMACK_SKIN_RENDER') || exit; /* SNAPSMACK_EOF_HEADER: final line must contain SNAPSMACK EOF. */ ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Log In &lsaquo; TURDPRESS</title>
<link rel="stylesheet" href="<?php echo snap_escape_url($view['response']['skin_page']['asset_base']); ?>turdpress.css">
</head>
<body class="turdpress">
<main class="tp-login">
    <h1 class="tp-logo">
        <a href="https://snapsmack.ca" title="Powered by TURDPRESS"><img src="<?php echo snap_escape_url($view['response']['skin_page']['asset_base']); ?>tp-logo.png" alt="" width="84" height="84"><span>TURDPRESS</span></a>
    </h1>
    <p class="tp-error" id="tp-error" role="alert" data-ss-next-item-out="turdpress-jokes" hidden></p>
    <ol hidden data-ss-next-item-list="turdpress-jokes" data-ss-next-item-random>
        <?php if (!empty($view['response']['skin_page']['lines']['tp_jokes'])): ?>
        <?php foreach ($view['response']['skin_page']['lines']['tp_jokes'] as $joke): ?>
        <li><?php echo snap_escape_html($joke); ?></li>
        <?php endforeach; ?>
        <?php else: ?>
        <!-- Built-in jokes in the original rotation order. -->
        <li>ERROR: The password you entered is incorrect. So is your haircut.</li>
        <li>ERROR: Too many failed login attempts. Please try again in 2009.</li>
        <li>ERROR: Two-ply authentication required.</li>
        <li>ERROR: Your account has been flushed.</li>
        <li>ERROR: Cookies are disabled in your browser. We ate them anyway.</li>
        <li>ERROR: Invalid username. Did you mean "admin"? Everyone means "admin".</li>
        <li>ERROR: This login requires PHP 4. Please downgrade your expectations.</li>
        <li>ERROR: Database connection established. Unfortunately, it wants to see other people.</li>
        <li>ERROR: Hello, Dolly. Goodbye, password.</li>
        <li>ERROR: Your session has expired. So has the milk in your fridge.</li>
        <li>ERROR: Plugin "Hello Dolly" has crashed. Dolly sends her regards.</li>
        <li>ERROR: Something went wrong. We have logged this in a file nobody reads.</li>
        <li>ERROR: Password must contain one uppercase letter, one number, one emoji and a sincere apology.</li>
        <li>ERROR: The server is experiencing a high volume of shit. Please hold.</li>
        <li>ERROR: Your theme is not compatible with this century.</li>
        <li>ERROR: Update available. Updating will break everything. Update now?</li>
        <li>ERROR: Login failed successfully.</li>
        <li>ERROR: You have 47 pending plugin updates and one pending existential crisis.</li>
        <li>ERROR: Access denied. Have you tried turning your blog off and never turning it back on?</li>
        <li>ERROR: You are not authorized to view this page. Neither are we. Nobody is. It's TURDPRESS.</li>
        <?php endif; ?>
    </ol>
    <!-- Parody fields have no form or names. Nothing is submitted. -->
    <div class="tp-box">
        <p class="tp-field">
            <label for="tp-user">Username or Email Address</label>
            <input type="text" id="tp-user" data-ss-next-item-enter="turdpress-jokes" autocomplete="off" autocapitalize="off" spellcheck="false">
        </p>
        <p class="tp-field">
            <label for="tp-pass">Password</label>
            <input type="password" id="tp-pass" data-ss-next-item-enter="turdpress-jokes" autocomplete="off">
        </p>
        <p class="tp-row">
            <label class="tp-remember"><input type="checkbox" id="tp-remember"> Remember Me</label>
            <button type="button" class="tp-submit" id="tp-submit" data-ss-next-item="turdpress-jokes">Log In</button>
        </p>
    </div>
    <p class="tp-nav"><a href="https://snapsmack.ca">Lost your innocence?</a></p>
    <p class="tp-back"><a href="<?php echo snap_route_url('home'); ?>">&larr; Back to site</a></p>
</main>
<?php echo snap_render_html(snap_render_component('registered-assets', ['assets' => $view['site']['registered_assets'] ?? []])); ?>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
