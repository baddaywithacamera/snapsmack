<?php
/**
 * TURDPRESS: a parody login page. NOT a login page.
 *
 * WHY THIS IS A .php FILE AND NOT index.html: the core release packager ships
 * only php/css/js/txt/image files (smack-central/sc-release.php allowlist
 * gate), so an index.html and a folder .htaccess would never reach an install
 * and the "Log in" link would 404 on every site (Codex, room 12211). Every
 * working install already serves index.php as a folder's default page.
 *
 * IT STILL CANNOT RECEIVE OR KEEP ANYTHING: this file reads no request data,
 * starts no session and writes nothing. The page itself has no form, no
 * action and no named inputs (see the markup below and turdpress.js).
 *
 * SS-1781: it now READS ONE THING. The site owner may replace the jokes from
 * the active skin's settings (one per line, stored as <skin>__tp_jokes). This
 * file opens the site database read-only for exactly that one setting and the
 * active skin's name, prints the lines as a JSON list in a data attribute
 * (HTML-escaped), and turdpress.js shows them with textContent. Any failure
 * to read leaves the built-in jokes in place. Because the page now varies
 * with that setting it is no longer cached for a day: an owner's edit shows
 * on the next load.
 */
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-cache');

// SS-1781: the owner's jokes, if any. Read-only; blank lines ignored.
$tp_owner_jokes = [];
$tp_db = dirname(__DIR__) . '/core/db.php';
if (is_file($tp_db)) {
    try {
        require_once $tp_db;
        if (isset($pdo) && $pdo instanceof PDO) {
            $tp_skin = (string)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'active_skin' LIMIT 1")->fetchColumn() ?: '');
            if (preg_match('/^[a-z0-9-]{1,64}$/', $tp_skin)) {
                $tp_stmt = $pdo->prepare('SELECT setting_val FROM snap_settings WHERE setting_key = ? LIMIT 1');
                $tp_stmt->execute([$tp_skin . '__tp_jokes']);
                foreach (preg_split('/\R/u', (string)($tp_stmt->fetchColumn() ?: '')) ?: [] as $tp_line) {
                    $tp_line = trim($tp_line);
                    if ($tp_line !== '') $tp_owner_jokes[] = $tp_line;
                }
            }
        }
    } catch (Throwable $e) {
        $tp_owner_jokes = [];
    }
}
$tp_jokes_attr = $tp_owner_jokes
    ? ' data-jokes="' . htmlspecialchars((string)json_encode($tp_owner_jokes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8') . '"'
    : '';
?>
<!DOCTYPE html>
<!--
  TURDPRESS: a parody login page. NOT a login page.

  STANLEY's Kubrick "Meta" section links "Log in" here instead of to the real
  admin, which also keeps the site's real login address out of public HTML
  (PM rooms 12183, 12184, 12200). It is satire: TURDPRESS branding, our own
  code and CSS, no WordPress logo, code or stylesheet.

  IT CANNOT RECEIVE A PASSWORD, BY CONSTRUCTION:
    - there is no <form> and nothing has an action, so nothing is ever sent;
    - the inputs carry no name attribute, so even a form could not post them;
    - "Log In" is type="button" and only swaps in a joke, in turdpress.js;
    - with JavaScript off, pressing it does nothing at all;
    - the PHP at the top only sends headers: no input, no database, no log.

  It is deliberately NOT at wp-login.php or wp-admin: those are in the probe
  guard (core/htaccess-template) and ban the visitor's IP for 30 days.

  The jokes in turdpress.js are Sean's pick (room, 2026-12-04).
  "Lost your innocence?" -> snapsmack.ca is Sean's (room 12187/12188).
-->
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Log In &lsaquo; TURDPRESS</title>
<link rel="stylesheet" href="turdpress.css">
</head>
<body class="turdpress">
<main class="tp-login">
  <h1 class="tp-logo"><a href="https://snapsmack.ca" title="Powered by TURDPRESS"><img src="tp-logo.png" alt="" width="84" height="84"><span>TURDPRESS</span></a></h1>
  <p class="tp-error" id="tp-error" role="alert"<?php echo $tp_jokes_attr; ?> hidden></p>
  <div class="tp-box">
    <p class="tp-field">
      <label for="tp-user">Username or Email Address</label>
      <input type="text" id="tp-user" autocomplete="off" autocapitalize="off" spellcheck="false">
    </p>
    <p class="tp-field">
      <label for="tp-pass">Password</label>
      <input type="password" id="tp-pass" autocomplete="off">
    </p>
    <p class="tp-row">
      <label class="tp-remember"><input type="checkbox" id="tp-remember"> Remember Me</label>
      <button type="button" class="tp-submit" id="tp-submit">Log In</button>
    </p>
  </div>
  <p class="tp-nav"><a href="https://snapsmack.ca">Lost your innocence?</a></p>
  <p class="tp-back"><a href="../">&larr; Back to site</a></p>
</main>
<script src="turdpress.js"></script>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
