<?php
/**
 * SNAPSMACK.CA - SNAP HQ (desktop tool page)
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$page_title       = 'Free desktop headquarters: SNAP HQ for SNAPSMACK';
$page_description = 'SNAP HQ is the local headquarters for the SNAPSMACK desktop suite: launch every tool from one place, discover the sites in your fleet, and share protected profiles, credentials, libraries, and prompts between tools.';
$page_og_url      = 'https://snapsmack.ca/tool-snap-hq.php';
$nav_active       = 'tool-snap-hq';

$tool_name     = 'SNAP HQ';
$tool_short    = 'One place to launch the suite, find your sites, and keep the profiles, keys, and prompts every tool needs.';
$tool_platform = 'Windows';
$tool_status   = 'Private alpha';
$tool_group    = 'keep';
$tool_news     = '';
$tool_facts    = [
    ['What it is', 'Suite launcher + shared setup'],
    ['Discovers', 'Every site in your fleet'],
    ['Shares', 'Profiles, protected credentials, libraries, prompts'],
    ['Devices', 'Ed25519 device authorisation, four-device cap']
];
$tool_body = <<<'HTML'
            <h2>What it does for your site</h2>
            <p>Eighteen tools, one window. Add your site in one place, then launch the editor, publisher, backup tools or importers without typing the address and credentials again.</p>
            <h2>How it works</h2>
            <ul>
                <li>Install SNAP HQ. Authorise the device: a signed entitlement, up to four devices per owner.</li>
                <li>Add your sites, or let it discover the fleet from your hub.</li>
                <li>Launch the tools installed on this computer from one window. See the <a href="tools.php">complete desktop roster</a>.</li>
                <li>Set a per-site AI prompt once. Tools that write for that site can use it.</li>
            </ul>
            <h2>The rules it follows</h2>
            <ul>
                <li>Credentials live in the vault, encrypted, and are never written to the tools&rsquo; config files in the clear.</li>
                <li>A wrong-site push is the failure the suite guards hardest against. Profiles are named, shown, and confirmed.</li>
                <li>Uninstall it and the tools still run; you just type more.</li>
            </ul>
HTML;
$tool_shots = [
    ['snap-hq-new.png', 'SNAP HQ launcher and shared setup', 'The launcher: every tool, every site, one window.'],
    ['the-hub.png', 'SNAP HQ fleet view', 'The fleet as SNAP HQ sees it.']
];
require_once __DIR__ . '/includes/tool-page.php';
// ===== SNAPSMACK EOF =====
