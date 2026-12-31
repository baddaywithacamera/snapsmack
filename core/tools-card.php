<?php
/**
 * SNAPSMACK - Desktop Tools Card Renderer
 *
 * Pure rendering helper for one companion tool card on smack-tools.php.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

if (!function_exists('snapsmack_render_tool_card')) {
    /** Render one Desktop Tools card, omitting the version badge when version is empty. */
    function snapsmack_render_tool_card(array $tool): string
    {
        $name        = htmlspecialchars((string)($tool['name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $version     = (string)($tool['version'] ?? '');
        $platform    = htmlspecialchars((string)($tool['platform'] ?? ''), ENT_QUOTES, 'UTF-8');
        $description = htmlspecialchars((string)($tool['description'] ?? ''), ENT_QUOTES, 'UTF-8');
        $requires    = htmlspecialchars((string)($tool['requires'] ?? ''), ENT_QUOTES, 'UTF-8');
        $downloadUrl = (string)($tool['download_url'] ?? '');
        $available   = ($tool['available'] ?? true) && $downloadUrl !== '';

        ob_start();
        ?>
        <div class="box mt-15">
            <div class="box-header">
                <span class="box-title"><?php echo $name; ?></span>
                <?php if ($version !== ''): ?>
                <code class="slug-display tool-version-badge">v<?php echo htmlspecialchars($version, ENT_QUOTES, 'UTF-8'); ?></code>
                <?php endif; ?>
                <code class="slug-display tool-platform-badge"><?php echo $platform; ?></code>
            </div>

            <div class="tool-details">
                <p class="tool-desc">
                    <?php echo $description; ?>
                </p>
                <p class="dim tool-requires">
                    <strong>Requires:</strong> <?php echo $requires; ?>
                </p>

                <div class="tool-download-row">
                    <?php if ($available): ?>
                        <a href="<?php echo htmlspecialchars($downloadUrl, ENT_QUOTES, 'UTF-8'); ?>"
                           class="btn-smack">
                            ↓ DOWNLOAD
                        </a>
                    <?php else: ?>
                        <button type="button" class="btn-smack" disabled>NOT AVAILABLE YET</button>
                        <p class="dim tool-requires">
                            Not available yet. Desktop downloads will appear here once the release download path is published.
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}

// ===== SNAPSMACK EOF =====
