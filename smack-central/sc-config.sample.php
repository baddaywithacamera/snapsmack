<?php
/**
 * SMACK CENTRAL - Configuration Sample
 *
 * This file is committed to the repo as the canonical template.
 * sc-config.php (gitignored) is the live working copy — kept in sync
 * with this file by the development process. FTP sc-config.php to the
 * server and fill in the real values for each placeholder.
 */

// ── Database ──────────────────────────────────────────────────────────────────
// Same database as forum-server (squir871_smackforum on snapsmack.ca).
define('SC_DB_HOST', 'localhost');
define('SC_DB_NAME', 'your_database_name');
define('SC_DB_USER', 'your_database_user');
define('SC_DB_PASS', 'your_database_password');

// ── SMACK THE ENEMY Database ──────────────────────────────────────────────────
// Dedicated isolated DB for the Tier 2 network reputation system.
// squir871_enemy on snapsmack.ca. Apply sc-enemy-schema.sql once to create tables.
define('STE_DB_HOST', 'localhost');
define('STE_DB_NAME', 'squir871_enemy');
define('STE_DB_USER', 'squir871_enemyadmin');
define('STE_DB_PASS', 'your_ste_database_password');

// ── SMACK THE ENEMY Stylometric Admin API ────────────────────────────────────
// Dedicated bearer token for the desktop stylometric engine (SS-1457).
// Generate with: php -r "echo bin2hex(random_bytes(32));"
// Keep separate from blog API keys and FORUM_MOD_KEY.
define('SC_STYLE_ADMIN_TOKEN', 'your_style_admin_token_here');

// ── Session ───────────────────────────────────────────────────────────────────
define('SC_SESSION_NAME', 'smack_central_session');
define('SC_BASE_URL',     'https://snapsmack.ca/smack-central/');

// ── Forum API ─────────────────────────────────────────────────────────────────
// Mod key from forum-server/api/forum/config.php.
define('FORUM_API_URL',  'https://snapsmack.ca/api/forum');
define('FORUM_MOD_KEY',  'mod_your_mod_key_here');

// ── Release Signing ───────────────────────────────────────────────────────────
// Ed25519 SECRET key hex for signing release packages.
// The corresponding PUBLIC key is in core/release-pubkey.php in every install.
//
// To generate a keypair (run once, offline, store secret key securely):
//   $kp  = sodium_crypto_sign_keypair();
//   $sec = sodium_bin2hex(sodium_crypto_sign_secretkey($kp));
//   $pub = sodium_bin2hex(sodium_crypto_sign_publickey($kp));
//   echo "Secret: $sec\nPublic: $pub\n";
//   // Paste $pub into core/release-pubkey.php on every install.
//   // Paste $sec below. Never commit it.
define('SMACK_RELEASE_PRIVKEY', 'your_ed25519_secret_key_hex_here_128_hex_chars');

// ── GitHub ────────────────────────────────────────────────────────────────────
// Used by the Release Packager and Skin Packager to pull from GitHub.
// Token is optional but raises the API rate limit from 60 → 5000 req/hour.
// Without a token the changelog auto-fill will fail frequently on busy days.
// Generate one at: github.com → Settings → Developer settings →
//   Personal access tokens → Tokens (classic) → no scopes needed for public repos.
define('SNAPSMACK_GITHUB_REPO',  'baddaywithacamera/snapsmack');
define('SNAPSMACK_GITHUB_TOKEN', 'your_github_pat_here');

// ── Git & Release Paths ───────────────────────────────────────────────────────
// Absolute path to the SnapSmack repo root on the server (used by sc-release).
define('SNAPSMACK_REPO_PATH', '/home/youruser/snapsmack.ca');
define('RELEASES_DIR',        '/home/youruser/snapsmack.ca/releases/');
define('RELEASES_URL',        'https://snapsmack.ca/releases/');
define('GIT_BIN',             'git');

// ── Asset Repository ─────────────────────────────────────────────────────────
// SC_ASSETS_DIR: absolute path to the directory that hosts font and JS files.
//   Structure: {SC_ASSETS_DIR}/fonts/{FamilyName}/{file.ttf}
//              {SC_ASSETS_DIR}/js/{ss-engine-name.js}
//              {SC_ASSETS_DIR}/css/{ss-engine-name.css}
// Must be web-accessible. Create it alongside your releases/ directory.
define('SC_ASSETS_DIR', '/home/youruser/public_html/sc-assets/');

// Public URL of the sc-assets directory (trailing slash).
define('SC_ASSETS_URL', 'https://snapsmack.ca/sc-assets/');
// ===== SNAPSMACK EOF =====
