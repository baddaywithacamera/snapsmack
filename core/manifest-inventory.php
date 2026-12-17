<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
// SECAUDIT 050-B — direct-access guard: backend include, never a URL entry point.
// Refuse a direct HTTP request regardless of web server (the Apache deny-list is
// Apache-only and drifts). CLI and normal includes pass through untouched.
if (PHP_SAPI !== 'cli' && !empty($_SERVER['SCRIPT_FILENAME'])
    && @realpath($_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    http_response_code(404);
    exit;
}
/**
 * SNAPSMACK - System Inventory
 *
 * Single source of truth for all available system resources: local fonts,
 * legacy font-family choices, and JavaScript engines. Skins request assets from this list
 * via their individual manifest.json.
 *
 * LOCAL FONTS: Hosted in assets/fonts/ on the server. Output automatically
 *              as @font-face blocks. Skin manifests may declare allowed_fonts[]
 *              to restrict the font picker to a curated subset.
 *
 * LEGACY FONT CHOICES: Family names retained for saved appearance settings.
 *               Public rendering never contacts a font CDN; an unavailable
 *               family falls through to the skin's local/system CSS stack.
 *
 * SCRIPTS: JavaScript engines (lightbox, glitch, keyboard, etc.) that skins
 *          can declare via require_scripts[].
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




$inventory = [

    /* =========================================================
       LOCAL FONT LIBRARY
       Fonts hosted in assets/fonts/ on this server.
       DotMatrix fonts are for the impact-printer skin only —
       use allowed_fonts in that manifest to restrict the picker.
       ========================================================= */
    'local_fonts' => [

        // ---- Merriweather -----------------------------------------------
        // 50 SHADES OF NOAH GREY exposes this as a masthead choice. Keep the
        // selected face available without a third-party request from visitors.
        'Merriweather' => [
            'label'  => 'Merriweather (Screen-Optimised / Long reads)',
            'file'   => 'assets/fonts/Merriweather/Merriweather-Regular.ttf',
            'format' => 'truetype',
            'weight' => '400',
            'style'  => 'normal',
        ],

        // ---- Marcellus --------------------------------------------------
        // RATIONAL GEO's original masthead face. It was still selected after
        // the strict-skin migration, but was only present in the legacy remote
        // catalogue, so privacy-safe public rendering fell through to sans-serif.
        'Marcellus' => [
            'label'  => 'Marcellus (Roman Capitals / NatGeo masthead feel)',
            'file'   => 'assets/fonts/Marcellus/Marcellus-Regular.ttf',
            'format' => 'truetype',
            'weight' => '400',
            'style'  => 'normal',
        ],

        // ---- Special Elite ----------------------------------------------
        // Formerly loaded from Google Fonts by the public skin header. Keep
        // the owner's selected SCROLL masthead stable without a third-party
        // request or a browser-dependent fallback.
        'Special Elite' => [
            'label'  => 'Special Elite (Typewriter Stamp / Period Utility)',
            'file'   => 'assets/fonts/Special Elite/SpecialElite-Regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- BlackCasper ------------------------------------------------
        'BlackCasper' => [
            'label'  => 'BlackCasper (Physical Damage)',
            'file'   => 'assets/fonts/BlackCasper/blackcasper.regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- FlottFlott -------------------------------------------------
        'FlottFlott' => [
            'label'  => 'FlottFlott (Calligraphic Script)',
            'file'   => 'assets/fonts/FlottFlott/flottflott.regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- Tiny5 (Dot Matrix Headers) ---------------------------------
        'Tiny5' => [
            'label'  => 'Tiny5 (Bold / Dot Matrix Headers)',
            'file'   => 'assets/fonts/Tiny5/tiny5.bold.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'normal',
        ],
        'Tiny5-Matrix' => [
            'label'  => 'Tiny5 Matrix (Bold / Dot Matrix Display)',
            'file'   => 'assets/fonts/Tiny5/tiny5.matrix-bold.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'normal',
        ],

        // ---- DotMatrix Core ---------------------------------------------
        'DotMatrix' => [
            'label'  => 'DotMatrix (Regular)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-Regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-Bold' => [
            'label'  => 'DotMatrix (Bold)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-Bold.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'normal',
        ],
        'DotMatrix-Italic' => [
            'label'  => 'DotMatrix (Italic)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-Italic.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'italic',
        ],
        'DotMatrix-BoldItalic' => [
            'label'  => 'DotMatrix (Bold Italic)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-BoldItalic.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'italic',
        ],

        // ---- DotMatrix Condensed ----------------------------------------
        'DotMatrix-Condensed' => [
            'label'  => 'DotMatrix Condensed (Regular)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-CondensedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-Condensed-Bold' => [
            'label'  => 'DotMatrix Condensed (Bold)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-CondensedBold.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'normal',
        ],
        'DotMatrix-Condensed-Italic' => [
            'label'  => 'DotMatrix Condensed (Italic)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-CondensedItalic.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'italic',
        ],
        'DotMatrix-Condensed-BoldItalic' => [
            'label'  => 'DotMatrix Condensed (Bold Italic)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-CondensedBoldItalic.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'italic',
        ],

        // ---- DotMatrix Expanded -----------------------------------------
        'DotMatrix-Expanded' => [
            'label'  => 'DotMatrix Expanded (Regular)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-ExpandedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-Expanded-Bold' => [
            'label'  => 'DotMatrix Expanded (Bold)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-ExpandedBold.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'normal',
        ],
        'DotMatrix-Expanded-Italic' => [
            'label'  => 'DotMatrix Expanded (Italic)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-ExpandedItalic.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'italic',
        ],
        'DotMatrix-Expanded-BoldItalic' => [
            'label'  => 'DotMatrix Expanded (Bold Italic)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrix-ExpandedBoldItalic.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'italic',
        ],

        // ---- DotMatrix Quad ---------------------------------------------
        'DotMatrix-Quad' => [
            'label'  => 'DotMatrix Quad (Regular)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixQuad-Regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-Quad-Bold' => [
            'label'  => 'DotMatrix Quad (Bold)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixQuad-Bold.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'normal',
        ],
        'DotMatrix-Quad-Italic' => [
            'label'  => 'DotMatrix Quad (Italic)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixQuad-Italic.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'italic',
        ],
        'DotMatrix-Quad-BoldItalic' => [
            'label'  => 'DotMatrix Quad (Bold Italic)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixQuad-BoldItalic.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'italic',
        ],

        // ---- DotMatrix Variable -----------------------------------------
        'DotMatrix-Var' => [
            'label'  => 'DotMatrix Var (Regular)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixVar-Regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-Var-Condensed' => [
            'label'  => 'DotMatrix Var (Condensed)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixVar-CondensedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-Var-Expanded' => [
            'label'  => 'DotMatrix Var (Expanded)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixVar-ExpandedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        // DotMatrix Var UltraCondensed intentionally omitted — the font
        // package does not include that width for the non-Duo variant.
        // Use DotMatrix-VarDuo-UltraCondensed instead.

        // ---- DotMatrix VarDuo -------------------------------------------
        'DotMatrix-VarDuo' => [
            'label'  => 'DotMatrix VarDuo (Regular)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixVarDuo-Regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-VarDuo-Condensed' => [
            'label'  => 'DotMatrix VarDuo (Condensed)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixVarDuo-CondensedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-VarDuo-Expanded' => [
            'label'  => 'DotMatrix VarDuo (Expanded)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixVarDuo-ExpandedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-VarDuo-UltraCondensed' => [
            'label'  => 'DotMatrix VarDuo (Ultra Condensed)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixVarDuo-UltraCondensedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- DotMatrix Duo ----------------------------------------------
        'DotMatrix-Duo' => [
            'label'  => 'DotMatrix Duo (Regular)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixDuo-Regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-Duo-Condensed' => [
            'label'  => 'DotMatrix Duo (Condensed)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixDuo-CondensedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-Duo-Expanded' => [
            'label'  => 'DotMatrix Duo (Expanded)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixDuo-ExpandedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],
        'DotMatrix-Duo-UltraCondensed' => [
            'label'  => 'DotMatrix Duo (Ultra Condensed)',
            'file'   => 'assets/fonts/DotMatrix/DotMatrixDuo-UltraCondensedRegular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- Square Sans Serif 7 ----------------------------------------
        'SquareSanSerif7' => [
            'label'  => 'Square Sans Serif 7 (Blocky / Digital Clock)',
            'file'   => 'assets/fonts/SquareSanSerif7/square-sans-serif-7.regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- KeyBinds ----------------------------------------------------
        'KeyBinds' => [
            'label'  => 'KeyBinds (Keyboard Key Caps)',
            'file'   => 'assets/fonts/KeyBinds/keybinds.regular.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- Linux Biolinum Keyboard -------------------------------------
        'LinuxBiolinumKeyboard' => [
            'label'  => 'Linux Biolinum Keyboard (Framed Key Glyphs)',
            'file'   => 'assets/fonts/LinuxBiolinum/linux-biolinum.keyboard.ttf',
            'format' => 'truetype',
            'weight' => 'bold',
            'style'  => 'normal',
        ],

        // ---- American Stencil ----------------------------------------------
        'AmericanStencil' => [
            'label'  => 'American Stencil (Military / Cargo Crate)',
            'file'   => 'assets/fonts/American Stencil/AmericanStencil.otf',
            'format' => 'opentype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- Cold Night for Alligators -------------------------------------
        'ColdNightForAlligators' => [
            'label'  => 'Cold Night for Alligators (Horror / Scratched)',
            'file'   => 'assets/fonts/Cold Night for Alligators/coldnightforalligators.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- Even Badder Mofo ----------------------------------------------
        'EvenBadderMofo' => [
            'label'  => 'Even Badder Mofo (Grunge / Distressed)',
            'file'   => 'assets/fonts/Even Badder Mofo/Even Badder Mofo.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- Spray.ME ------------------------------------------------------
        'SprayME' => [
            'label'  => 'Spray.ME (Stencil / Spray Paint)',
            'file'   => 'assets/fonts/Spray.ME/sprayme.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

        // ---- Victorious ----------------------------------------------------
        'Victorious' => [
            'label'  => 'Victorious (Bold / Rough Brush)',
            'file'   => 'assets/fonts/Victorious/Victorious.ttf',
            'format' => 'truetype',
            'weight' => 'normal',
            'style'  => 'normal',
        ],

    ],


    /* =========================================================
       LEGACY FONT-FAMILY CHOICES
       ~90 saved-setting choices across 7 categories. These names do not
       authorize a network load; public rendering is local-only.
       Inter and Roboto deliberately omitted — ubiquitous and
       actively harmful to a distinctive photoblog aesthetic.
       ========================================================= */
    'fonts' => [

        // ----------------------------------------------------------------
        // SANS-SERIF: UI & BODY — clean, legible, screen-optimised
        // Best for: navigation, descriptions, body copy, metadata labels
        // ----------------------------------------------------------------

        'DM Sans'               => 'DM Sans (Geometric / Clean UI body)',
        'Figtree'               => 'Figtree (Friendly Geometric — contemporary)',
        'Outfit'                => 'Outfit (Geometric / Professional)',
        'Plus Jakarta Sans'     => 'Plus Jakarta Sans (Soft Contemporary)',
        'Nunito'                => 'Nunito (Rounded / Approachable)',
        'Nunito Sans'           => 'Nunito Sans (Rounded / Slightly firmer)',
        'Rubik'                 => 'Rubik (Friendly Rounded)',
        'Lexend'                => 'Lexend (Maximum Readability / Dyslexia-aware)',
        'Work Sans'             => 'Work Sans (Optimised for Screens)',
        'Fira Sans'             => 'Fira Sans (Highly Readable / Mozilla DNA)',
        'Lato'                  => 'Lato (Warm & Professional / Summer)',
        'Manrope'               => 'Manrope (Refined Contemporary)',
        'Albert Sans'           => 'Albert Sans (Scandinavian Geometric)',
        'Onest'                 => 'Onest (Humanist / Very Screen-Readable)',
        'IBM Plex Sans'         => 'IBM Plex Sans (Neutral Grotesk / IBM DNA)',
        'Public Sans'           => 'Public Sans (US Web Design System / Precise)',
        'Quicksand'             => 'Quicksand (Light / Airy / Rounded)',
        'Poppins'               => 'Poppins (Geometric / Friendly Headlines)',
        'Jost'                  => 'Jost (Futura-Inspired / Very Clean)',
        'Open Sans'             => 'Open Sans (Humanist Workhorse / Neutral)',

        // ----------------------------------------------------------------
        // SANS-SERIF: DISPLAY & EDITORIAL — strong personality at scale
        // Best for: photo titles, site name, section headers
        // ----------------------------------------------------------------

        'Raleway'               => 'Raleway (Elegant Display / Thin-to-Heavy)',
        'Montserrat'            => 'Montserrat (Urban Geometric / Buenos Aires DNA)',
        'Oswald'                => 'Oswald (Condensed Gothic / Newspaper energy)',
        'Bebas Neue'            => 'Bebas Neue (Bold Industrial / All Caps only)',
        'Archivo Black'         => 'Archivo Black (Heavy Impact)',
        'Anton'                 => 'Anton (Advertising Bold / Commanding presence)',
        'Barlow'                => 'Barlow (Grotesk / California highway DNA)',
        'Barlow Condensed'      => 'Barlow Condensed (Tight / High impact headlines)',
        'Syne'                  => 'Syne (Artistic / Paris design-school vibe)',
        'Unbounded'             => 'Unbounded (Wide Variable / Future-facing)',
        'Syncopate'             => 'Syncopate (Ultra-Wide / Architectural)',
        'Krona One'             => 'Krona One (Scandinavian Retro / Poster type)',
        'Big Shoulders Display' => 'Big Shoulders Display (Compressed / Industrial Chicago)',
        'Exo 2'                 => 'Exo 2 (Sci-Fi / Technical sans)',
        'Rajdhani'              => 'Rajdhani (South Asian Geometric / Angular)',
        'Kanit'                 => 'Kanit (Thai-Inspired Industrial)',
        'Saira'                 => 'Saira (Condensed / Latin American origins)',
        'Saira Condensed'       => 'Saira Condensed (Very Tight / Extreme headline)',

        // ----------------------------------------------------------------
        // SANS-SERIF: TECH & QUIRKY — distinct character, use deliberately
        // Best for: sci-fi skins, retro-tech, hacker aesthetic
        // ----------------------------------------------------------------

        'Space Grotesk'         => 'Space Grotesk (Quirky Tech / Space Mono cousin)',
        'Michroma'              => 'Michroma (Futuristic / Hard geometric edges)',
        'Orbitron'              => 'Orbitron (Pure Sci-Fi / Use boldly or not at all)',
        'Chakra Petch'          => 'Chakra Petch (Square / Tapered corners / Thai+Latin)',
        'Oxanium'               => 'Oxanium (Geometric / Gaming aesthetic)',
        'Audiowide'             => 'Audiowide (Electronic / Smooth circuit feel)',
        'Share Tech Mono'       => 'Share Tech Mono (Terminal / Hacker aesthetic)',

        // ----------------------------------------------------------------
        // SERIF: EDITORIAL & LITERARY — authority, elegance, tradition
        // Best for: literary skins, editorial layouts, formal photo titles
        // ----------------------------------------------------------------

        'Playfair Display'      => 'Playfair Display (High Contrast / Enlightenment elegance)',
        'Cormorant Garamond'    => 'Cormorant Garamond (Fine Serif / Pairs with Cinzel)',
        'Cormorant'             => 'Cormorant (Display version — even more dramatic)',
        'Cinzel'                => 'Cinzel (Roman Inscriptions / Architectural)',
        'Cinzel Decorative'     => 'Cinzel Decorative (With flourishes / Very formal)',
        'Libre Baskerville'     => 'Libre Baskerville (Classic Print / Book serif)',
        'Lora'                  => 'Lora (Warm / Modern-Traditional blend)',
        'Merriweather'          => 'Merriweather (Screen-Optimised / Long reads)',
        'Fraunces'              => 'Fraunces (Soft / Optical optical serifs / Unique)',
        'DM Serif Display'      => 'DM Serif Display (High Contrast / Luxury editorial)',
        'DM Serif Text'         => 'DM Serif Text (Body-weight companion to DM Serif Display)',
        'Stix Two Text'         => 'STIX Two Text (Scientific / Mathematical typography)',
        'EB Garamond'           => 'EB Garamond (Classic Garamond / Timeless book type)',
        'Newsreader'            => 'Newsreader (Long-Form Reading / Newspaper DNA)',
        'Spectral'              => 'Spectral (Screen Serif / Google-commissioned)',
        'Instrument Serif'      => 'Instrument Serif (Elegant / Figma-era editorial)',
        'Crimson Pro'           => 'Crimson Pro (Book Quality / Refined long text)',
        'Marcellus'             => 'Marcellus (Roman Capitals / NatGeo masthead feel)',
        'Philosopher'           => 'Philosopher (Literary / Old-World Serif)',
        'IM Fell DW Pica'       => 'IM Fell DW Pica (Hand-Press / Old-Style Roughness)',

        // ----------------------------------------------------------------
        // SERIF: DISPLAY ONLY — drama at large sizes, not body text
        // Best for: hero text, bold artistic statements
        // ----------------------------------------------------------------

        'Abril Fatface'         => 'Abril Fatface (Massive / Victorian poster energy)',
        'Ultra'                 => 'Ultra (Slab Serif / Extreme weight / Display only)',
        'Alfa Slab One'         => 'Alfa Slab One (Heavy Slab / Display only)',
        'Yeseva One'            => 'Yeseva One (Russian Constructivist DNA)',
        'Antic Didone'          => 'Antic Didone (High-Contrast / Silent Film Display)',

        // ----------------------------------------------------------------
        // SLAB SERIF — structural, photographic, rugged
        // Best for: outdoors skins, documentary, landscape photography
        // ----------------------------------------------------------------

        'Roboto Slab'           => 'Roboto Slab (Material Design Slab / Pairs with DM Sans)',
        'Zilla Slab'            => 'Zilla Slab (Mozilla Firefox DNA / Editorial)',
        'Arvo'                  => 'Arvo (Geometric Slab / Very readable)',
        'Crete Round'           => 'Crete Round (Rounded Slab / Warm)',
        'Josefin Slab'          => 'Josefin Slab (Art Deco Slab / Vintage poster)',

        // ----------------------------------------------------------------
        // MONOSPACE — technical readouts, EXIF data, code, terminals
        // Best for: EXIF panels, photo metadata, code, industrial skins
        // ----------------------------------------------------------------

        'DM Mono'               => 'DM Mono (EXIF / Data Display / Monospace)',
        'JetBrains Mono'        => 'JetBrains Mono (Developer / Ligatures / Very legible)',
        'Source Code Pro'       => 'Source Code Pro (Adobe / Clean code)',
        'Roboto Mono'           => 'Roboto Mono (Material / Technical data)',
        'Fira Mono'             => 'Fira Mono (Mozilla / Readable code)',
        'Inconsolata'           => 'Inconsolata (Humanist Mono / Print-quality)',
        'Space Mono'            => 'Space Mono (Retro-Tech / Quirky personality)',
        'IBM Plex Mono'         => 'IBM Plex Mono (Corporate Terminal / Precise)',
        'Courier Prime'         => 'Courier Prime (Screenplay / Typewriter Heritage)',
        'Anonymous Pro'         => 'Anonymous Pro (Hacker Mono / Bitmap DNA)',
        'Overpass Mono'         => 'Overpass Mono (Highway signage DNA)',

        // ----------------------------------------------------------------
        // DISPLAY: PERSONALITY & ART DIRECTION — use intentionally
        // Best for: themed skins where the font IS the statement
        // ----------------------------------------------------------------

        'Josefin Sans'          => 'Josefin Sans (Art Deco / 1920s Geometric)',
        'Poiret One'            => 'Poiret One (Decorative / Art Nouveau Geometric)',
        'Federo'                => 'Federo (Art Nouveau / Hand-lettered feel)',
        'Gruppo'                => 'Gruppo (Wide / Minimal Decorative Caps)',
        'Teko'                  => 'Teko (Condensed / South Asian Geometric)',
        'Stalinist One'         => 'Stalinist One (Soviet Propaganda — use knowingly)',
        'Special Elite'         => 'Special Elite (Typewriter Stamp / Period Utility)',

        // ----------------------------------------------------------------
        // HANDWRITING & SCRIPT — accent use only, never body text
        // Best for: quotes, pull-text, themed skins with handmade aesthetic
        // ----------------------------------------------------------------

        'Dancing Script'        => 'Dancing Script (Casual Script / Friendly)',
        'Pacifico'              => 'Pacifico (Surf / California Retro)',
        'Sacramento'            => 'Sacramento (Thin Calligraphic / Elegant)',
        'Great Vibes'           => 'Great Vibes (Formal Calligraphic / Wedding-adjacent)',
        'Caveat'                => 'Caveat (Handwritten / Personal / Informal)',
        'Kalam'                 => 'Kalam (Handwritten / South Asian origins)',

    ],


    /* =========================================================
       FLAG LIBRARY (stock for the Flag Wave engine, smack-flag-wave)
       The central, reusable stock of flags. A skin curates which it
       offers (e.g. PARADE's pa_palette list); the chosen flag's stripe
       definition is emitted to the engine as data-stripes/-orientation.
       'o' = stripe orientation (h|v). stripes = [[hex, weight], …];
       weight is the relative stripe size (bi = 40/20/40 → 2/1/2).
       LGBT set only for now — extend with national/other flags as needed.
       ========================================================= */
    'flags' => [
        'rainbow'   => ['label' => 'Rainbow Pride (6-stripe)',  'o' => 'h',
                        'stripes' => [['#E40303', 1], ['#FF8C00', 1], ['#FFED00', 1], ['#008026', 1], ['#004DFF', 1], ['#750787', 1]]],
        'bi'        => ['label' => 'Bisexual',                  'o' => 'h',
                        'stripes' => [['#D60270', 2], ['#9B4F96', 1], ['#0038A8', 2]]],
        'trans'     => ['label' => 'Transgender',              'o' => 'h',
                        'stripes' => [['#55CDFC', 1], ['#F7A8B8', 1], ['#FFFFFF', 1], ['#F7A8B8', 1], ['#55CDFC', 1]]],
        'nonbinary' => ['label' => 'Non-Binary',               'o' => 'h',
                        'stripes' => [['#FCF434', 1], ['#FFFFFF', 1], ['#9C59D1', 1], ['#2C2C2C', 1]]],
        'pan'       => ['label' => 'Pansexual',                'o' => 'h',
                        'stripes' => [['#FF218C', 1], ['#FFD800', 1], ['#21B1FF', 1]]],
        'lesbian'   => ['label' => 'Lesbian (5-stripe)',       'o' => 'h',
                        'stripes' => [['#D52D00', 1], ['#FF9A56', 1], ['#FFFFFF', 1], ['#D362A4', 1], ['#A30262', 1]]],
        'asexual'   => ['label' => 'Asexual',                  'o' => 'h',
                        'stripes' => [['#000000', 1], ['#A3A3A3', 1], ['#FFFFFF', 1], ['#800080', 1]]],
        'aromantic' => ['label' => 'Aromantic',                'o' => 'h',
                        'stripes' => [['#3DA542', 1], ['#A7D379', 1], ['#FFFFFF', 1], ['#A9A9A9', 1], ['#000000', 1]]],
        'genderfluid' => ['label' => 'Genderfluid',            'o' => 'h',
                        'stripes' => [['#FF76A4', 1], ['#FFFFFF', 1], ['#C011D7', 1], ['#000000', 1], ['#2F3CBE', 1]]],
        'genderqueer' => ['label' => 'Genderqueer',            'o' => 'h',
                        'stripes' => [['#B57EDC', 1], ['#FFFFFF', 1], ['#4A8123', 1]]],
    ],


    /* =========================================================
       JAVASCRIPT ENGINE LIBRARY
       ========================================================= */
    'scripts' => [
        'smack-footer' => [
            'label'        => 'SNAPSMACK Interactive Footer',
            'path'         => 'assets/js/ss-engine-footer.js',
            'has_settings' => false
        ],
        'smack-lightbox' => [
            'label'        => 'Core Lightbox Engine',
            'path'         => 'assets/js/ss-engine-lightbox.js',
            'has_settings' => true,
            'controls'     => [
                'lightbox_opacity' => [
                    'type'    => 'range',
                    'label'   => 'Backdrop Opacity',
                    'default' => '0.8',
                    'min'     => '0.1',
                    'max'     => '1.0',
                    'step'    => '0.1'
                ]
            ]
        ],
        // 1015D: the Other Side engine is ss-engine-crossover.js. The old
        // handle stays as an alias so a skin manifest that still names it
        // (an older STANLEY on a newer core) loads the same engine.
        'smack-other-side' => [
            'label'        => 'The Other Side crossover (alias of smack-crossover)',
            'path'         => 'assets/js/ss-engine-crossover.js',
            'css'          => 'assets/css/ss-engine-crossover.css',
            'has_settings' => false
        ],
        'smack-crossover' => [
            'label'        => 'The Other Side crossover',
            'path'         => 'assets/js/ss-engine-crossover.js',
            'css'          => 'assets/css/ss-engine-crossover.css',
            'has_settings' => false
        ],
        'smack-favicon' => [
            'label'        => 'Favicon swap helper',
            'path'         => 'assets/js/ss-engine-favicon.js',
            'has_settings' => false
        ],
        'smack-keyboard' => [
            'label'        => 'Hotkey/Comms Engine',
            'path'         => 'assets/js/ss-engine-comms.js',
            'css'          => 'assets/css/ss-engine-comms.css',
            'has_settings' => false
        ],
        'smack-thomas' => [
            'label'        => 'Thomas the Bear (Easter Egg)',
            'path'         => 'assets/js/ss-engine-thomas.js',
            'css'          => 'assets/css/ss-engine-thomas.css',
            'has_settings' => false
        ],
        'smack-justified-lib' => [
            'label'        => 'fjGallery Library (Flickr Justified Layout)',
            'path'         => 'assets/js/fjGallery.min.js',
            'css'          => 'assets/css/fjGallery.css',
            'has_settings' => false
        ],
        'smack-justified' => [
            'label'        => 'Justified Grid Engine',
            'path'         => 'assets/js/ss-engine-justified.js',
            'has_settings' => false
        ],
        'smack-countdown' => [
            'label'        => 'Countdown Engine (live counters to a date via .smack-countdown[data-until])',
            'path'         => 'assets/js/ss-engine-countdown.js',
            'has_settings' => false
        ],
        'smack-slider' => [
            'label'        => 'Gallery Slider Engine',
            'path'         => 'assets/js/ss-engine-slider.js',
            'css'          => 'assets/css/ss-engine-slider.css',
            'has_settings' => true,
            'controls'     => [
                'slider_per_view' => [
                    'type'    => 'select',
                    'label'   => 'Images Per View',
                    'default' => '2',
                    'options' => ['1' => '1', '2' => '2', '3' => '3']
                ],
                'slider_speed' => [
                    'type'    => 'range',
                    'label'   => 'Transition Speed (ms)',
                    'default' => '800',
                    'min'     => '400',
                    'max'     => '1500'
                ],
                'slider_auto_advance' => [
                    'type'    => 'select',
                    'label'   => 'Auto Advance',
                    'default' => '0',
                    'options' => ['0' => 'Disabled', '1' => 'Enabled']
                ],
                'slider_loop' => [
                    'type'    => 'select',
                    'label'   => 'Loop Slides',
                    'default' => '1',
                    'options' => ['1' => 'Enabled', '0' => 'Disabled']
                ]
            ]
        ],
        'smack-fingerprint' => [
            'label'        => 'Browser Fingerprint Engine (passive — required for ban system)',
            'path'         => 'assets/js/ss-engine-fingerprint.js',
            'has_settings' => false,
        ],
        // SS-1323. The in-tile heart. Its own handle rather than riding on
        // smack-community, because a skin may want a heart on its conveyor
        // without the floating dock, and the two are different surfaces.
        // SS-1788. Each click shows the next line of a list, looping. Generic:
        // STANLEY's TURDPRESS jokes use it from a skin page ("pages" entry
        // require_scripts), but it names no skin and no page.
        'smack-next-item' => [
            'label'        => 'Next Item (each click shows the next line of a list)',
            'path'         => 'assets/js/ss-engine-next-item.js',
            'has_settings' => false,
        ],
        'smack-tile-like' => [
            'label'        => 'Tile Like (heart on each photograph)',
            'path'         => 'assets/js/ss-engine-tile-like.js',
            'css'          => 'assets/css/ss-tile-like.css',
        ],
        'smack-community' => [
            'label'        => 'Community Engine (Likes, Comments, Reactions)',
            'path'         => 'assets/js/ss-engine-community.js',
            'css'          => 'assets/css/ss-community.css',
            // Blogroll page geometry rides here because all 30 skins declare
            // this handle. It was briefly its own style-only handle, which
            // the Skin Packager on SMACK CENTRAL -- eleven builds behind --
            // refused outright: a handle with no script is not something an
            // older policy knows about, and ten skins were blocked. A
            // companion is invisible to that policy and resolves on any site
            // from 0.7.872D, so nothing has to be upgraded in lockstep.
            'companions'   => ['assets/css/page-blogroll.css'],
            'has_settings' => false,
        ],

        'smack-photogram' => [
            'label'        => 'Photogram Engine (Bottom sheet, double-tap like, nav)',
            'path'         => 'assets/js/ss-engine-photogram.js',
            'has_settings' => false,
        ],
        'smack-photogram-feed' => [
            'label'        => 'Photogram Feed (landing infinite-scroll grid)',
            'path'         => 'assets/js/ss-engine-photogram-feed.js',
            'has_settings' => false,
        ],
        'smack-mosaic' => [
            'label'        => 'Mosaic Engine (Tiled image panels via [mosaic:ID] smackcode)',
            'path'         => 'assets/js/ss-engine-mosaic.js',
            'css'          => 'assets/css/ss-engine-mosaic.css',
            'has_settings' => false,
        ],
        'smack-alfred-archive' => [
            'label'        => 'Alfred-family archive viewer',
            'path'         => 'assets/js/ss-engine-alfred-archive.js',
            'has_settings' => false,
        ],
        'smack-scan-align' => [
            'label'        => 'Scan Align (posting-interface ±5° rotate + crop-to-fill; INSTANT CAMERA)',
            'path'         => 'assets/js/ss-engine-scan-align.js',
            'has_settings' => false,
        ],
        'smack-overlay' => [
            'label'        => 'Center-Expand Overlay (Info/Comments panel)',
            'path'         => 'assets/js/ss-engine-overlay.js',
            'has_settings' => false,
        ],
        'smack-full-monty' => [
            'label'        => 'FULL MONTY adaptive blurred-photo atmosphere',
            'path'         => 'assets/js/ss-engine-full-monty.js',
            'has_settings' => false,
        ],
        'smack-music-lights' => [
            'label'        => 'Music Lights (audio player, and background photographs that light with the beat)',
            'path'         => 'assets/js/ss-engine-music-lights.js',
            'has_settings' => false,
        ],
        'smack-organized-mayhem' => [
            'label'        => 'Organized Mayhem (infinite pannable tabletop of scattered prints)',
            'path'         => 'assets/js/ss-engine-organized-mayhem.js',
            'has_settings' => true,
            'controls'     => [
                'mayhem_initial_count' => [
                    'type'    => 'range',
                    'label'   => 'Initial Photos on the Table',
                    'default' => '120',
                    'min'     => '40',
                    'max'     => '400',
                    'step'    => '10'
                ],
                'mayhem_max_width' => [
                    'type'    => 'range',
                    'label'   => 'Max Print Width (px)',
                    'default' => '300',
                    'min'     => '120',
                    'max'     => '500',
                    'step'    => '10'
                ],
                'mayhem_overlap_max' => [
                    'type'    => 'range',
                    'label'   => 'Max Overlap (%)',
                    'default' => '85',
                    'min'     => '40',
                    'max'     => '95',
                    'step'    => '5'
                ],
                'mayhem_drift' => [
                    'type'    => 'select',
                    'label'   => 'Idle Cinematic Drift',
                    'default' => '1',
                    'options' => ['1' => 'Enabled', '0' => 'Disabled']
                ],
                'mayhem_warp' => [
                    'type'    => 'select',
                    'label'   => 'Paper Warp (3D skew)',
                    'default' => '1',
                    'options' => ['1' => 'Enabled', '0' => 'Disabled']
                ],
            ]
        ],
        'smack-52-pickup' => [
            'label'        => '52 PICKUP interaction layer (hover-lift, click-to-expand, ghost chrome, ESC return)',
            'path'         => 'assets/js/ss-engine-52-pickup.js',
            'css'          => 'assets/css/ss-engine-52-pickup.css',
            'has_settings' => false,
        ],
        'smack-carousel-view' => [
            'label'        => 'Carousel View Engine (EXIF panel sync)',
            'path'         => 'assets/js/ss-engine-carousel-view.js',
            'has_settings' => false,
        ],
        'smack-grid-nav' => [
            'label'        => 'Grid Sticky Nav (profile-aware sticky nav for The Grid)',
            'path'         => 'assets/js/ss-engine-grid-nav.js',
            'css'          => 'assets/css/ss-engine-grid-nav.css',
            'has_settings' => false,
        ],
        'smack-crop-circles' => [
            'label'        => 'Crop Circles welded navigation, search, filter, and social dock',
            'path'         => 'assets/js/ss-engine-archive-filter.js',
            'css'          => 'assets/css/ss-engine-social-dock.css',
            'has_settings' => false,
        ],
        'smack-grid-modal' => [
            'label'        => 'The Grid post modal overlay (IG-style popover)',
            'path'         => 'assets/js/ss-engine-grid-modal.js',
            'has_settings' => false,
        ],
        'smack-grid-lightbox' => [
            'label'        => 'Grid-family avatar lightbox (shared)',
            'path'         => 'assets/js/ss-engine-grid-lightbox.js',
            'has_settings' => false,
        ],
        'smack-columns' => [
            'label'        => 'Fixed-column photo wall (native aspect, portraits largest)',
            'path'         => 'assets/js/ss-engine-columns.js',
            // The wall's geometry lives in this stylesheet. Without it the
            // container has no width rule, measures zero, and the engine
            // lays out nothing -- which is what emptied the 50 Shades
            // archive. Declaring it here means every skin that switches
            // the engine on gets its structure, instead of each skin
            // remembering a stylesheet it cannot see.
            'css'          => 'assets/css/ss-engine-scroll-wall.css',
            'has_settings' => false,
        ],
        'smack-rows' => [
            'label'        => 'Justified-row photo wall (native aspect, landscapes largest — mirror of smack-columns)',
            'path'         => 'assets/js/ss-engine-rows.js',
            // The wall's geometry lives in this stylesheet. Without it the
            // container has no width rule, measures zero, and the engine
            // lays out nothing -- which is what emptied the 50 Shades
            // archive. Declaring it here means every skin that switches
            // the engine on gets its structure, instead of each skin
            // remembering a stylesheet it cannot see.
            'css'          => 'assets/css/ss-engine-scroll-wall.css',
            'has_settings' => false,
        ],
        'smack-masonry' => [
            'label'        => 'Asymmetric dense-pack photo wall',
            'path'         => 'assets/js/ss-engine-masonry.js',
            'has_settings' => false,
        ],
        'smack-aurora-bg' => [
            'label'        => 'AURORA Layer 1 background curtains (canvas)',
            'path'         => 'assets/js/ss-engine-aurora-bg.js',
            'has_settings' => false,
        ],
        'smack-aurora-wave' => [
            'label'        => 'AURORA Layer 2 tile border colour wave',
            'path'         => 'assets/js/ss-engine-aurora-wave.js',
            // What the engine needs in the page for the ring to appear at all.
            // {P} is the skin's own prefix. Every line here is an early return
            // inside the engine: miss any one and it draws nothing, silently,
            // with the stylesheet and all the owner's settings still correct.
            // PARADE lost per_tile and tile_attrs in v0.7.773D and shipped a
            // plain grid for eighteen days (OPAUDIT 023). Checked against
            // RENDERED output by tests/skin-engine-markup-contract.php.
            'requires_markup' => [
                // derivePrefix(): the engine gives up unless one of these
                // tells it which skin it is running in.
                'prefix_source' => ['nav[class*="-sticky-nav"]', '.{P}-aurora-bg', '.{P}-parade-bg'],
                'carrier'       => '[data-{P}-palette]',
                'tiles'         => '.{P}-grid .{P}-tile',
                'per_tile'      => ['.{P}-ring'],
                'tile_attrs'    => ['data-row', 'data-col'],
            ],
            'has_settings' => false,
        ],
        'smack-jive-turkey-bg' => [
            'label'        => 'JIVE TURKEY Layer 1 background (canvas; SCOPE/BLOOM/FLOW/DAISY/REELS + CYCLE + SURPRISE)',
            'path'         => 'assets/js/ss-engine-jive-turkey.js',
            'has_settings' => false,
        ],
        'smack-jive-border' => [
            'label'        => 'JIVE TURKEY Layer 2 tile border shrink/expand colour wave',
            'path'         => 'assets/js/ss-engine-jive-border.js',
            // This engine takes every input off its own carrier and works out
            // tile positions itself, so it needs no data-row/data-col. It does
            // need the ring element on each tile.
            'requires_markup' => [
                'carrier'    => '.{P}-jive-turkey-bg',
                'tiles'      => '.{P}-tile',
                'per_tile'   => ['.{P}-ring'],
                'tile_attrs' => [],
            ],
            'has_settings' => false,
        ],
        'smack-progressive-reveal' => [
            'label'        => 'Progressive reveal — grid tiles + justified rows (grow-as-you-scroll)',
            'path'         => 'assets/js/ss-engine-progressive-reveal.js',
            'has_settings' => false,
        ],
        'smack-tag-infinite' => [
            'label'        => 'Hashtag infinite scroll (prefix-derived, Grid-family)',
            'path'         => 'assets/js/ss-engine-tag-infinite.js',
            'has_settings' => false,
        ],
        'smack-archive-grid-switch' => [
            'label'        => 'Archive grid switch (thumbs/masonry responder)',
            'path'         => 'assets/js/ss-engine-archive-grid-switch.js',
            // The filter row, the T/M toggle and the calendar button are all
            // styled here. Without it the controls render unstyled and the
            // docked group falls back to right:40px off the WINDOW instead of
            // the content column -- the search bar escaping the content width.
            'css'          => 'assets/css/page-archive.css',
            // The FILTER button is inert without its engine. It used to be a
            // hand-written <script> tag at the bottom of archive.php; strict
            // skins never render that file, so the panel would not open.
            'companions'   => ['assets/js/ss-engine-archive-filter.js'],
            'has_settings' => false,
        ],
        'smack-flag-wave' => [
            'label'        => 'Flag Wave (full-viewport waving flag background, canvas; data-driven flags)',
            'path'         => 'assets/js/ss-engine-flag-wave.js',
            // Mounts on one container; no per-tile markup.
            'requires_markup' => [
                'carrier' => '[data-flag-wave]',
            ],
            'has_settings' => false,
        ],
        'smack-heuristic' => [
            'label'        => 'HEURISTIC logic memory centre and tile infomatics',
            'path'         => 'assets/js/ss-engine-heuristic.js',
            'has_settings' => false,
        ],
        'smack-game-on' => [
            'label'        => 'GAME ON living fifteen-puzzle field and playable modal',
            'path'         => 'assets/js/ss-engine-game-on.js',
            'css'          => 'assets/css/ss-engine-game-on.css',
            'has_settings' => false,
        ],
        'smack-calendar' => [
            'label'        => 'Archive Calendar Sidebar (Sliding date panel)',
            'path'         => 'assets/js/ss-engine-calendar.js',
            'css'          => 'assets/css/ss-engine-calendar.css',
            'has_settings' => true,
            'admin_page'   => 'archive',
            'controls'     => [
                'calendar_months' => [
                    'type'    => 'select',
                    'label'   => 'Months to Show',
                    'default' => '1',
                    'options' => ['1' => '1 Month', '2' => '2 Months', '3' => '3 Months']
                ],
                'calendar_post_count' => [
                    'type'    => 'range',
                    'label'   => 'Recent Posts Listed',
                    'default' => '10',
                    'min'     => '5',
                    'max'     => '20',
                    'step'    => '1'
                ],
                'calendar_side' => [
                    'type'    => 'select',
                    'label'   => 'Panel Side',
                    'default' => 'left',
                    'options' => ['left' => 'Slide From Left', 'right' => 'Slide From Right']
                ],
            ]
        ],
        'smack-archive-toggle' => [
            'label'        => 'Archive Layout Toggle (in-place T/M switch + hotkeys)',
            'path'         => 'assets/js/ss-engine-archive-toggle.js',
            // The filter row, the T/M toggle and the calendar button are all
            // styled here. Without it the controls render unstyled and the
            // docked group falls back to right:40px off the WINDOW instead of
            // the content column -- the search bar escaping the content width.
            'css'          => 'assets/css/page-archive.css',
            // The FILTER button is inert without its engine. It used to be a
            // hand-written <script> tag at the bottom of archive.php; strict
            // skins never render that file, so the panel would not open.
            'companions'   => ['assets/js/ss-engine-archive-filter.js'],
            'has_settings' => false,
            'admin_page'   => 'archive',
        ],
        'smack-archive-cascade' => [
            'label'        => 'Archive Cascade Reveal (quick fade-in wave, top-to-bottom left-to-right)',
            'path'         => 'assets/js/ss-engine-archive-cascade.js',
            // No stylesheet: the reveal is applied inline by the engine at
            // runtime and is fail-safe off, so the archive is fully visible if
            // the engine never runs.
            'has_settings' => false,
            'admin_page'   => 'archive',
        ],
        'smack-alfred-nav' => [
            'label'        => 'Alfred skin mobile navigation toggle',
            'path'         => 'assets/js/ss-engine-alfred-nav.js',
            'has_settings' => false,
        ],
        'smack-glide' => [
            'label'        => 'GLIDE flowing photo wall (data-glide-wall / -row)',
            'path'         => 'assets/js/ss-engine-glide.js',
            'has_settings' => false,
        ],
        // General-purpose film engines — live in the CMS library (/assets/js),
        // not a skin. Originated in Chaplin; any skin may require these handles.
        // (Layer 2 will parameterise the DOM hooks so a skin needn't reproduce
        // Chaplin's markup — until then they target #chap-film-bg / .chap-* etc.)
        'smack-film' => [
            'label'        => 'Film Effects Engine (scratches, flicker, grain)',
            'path'         => 'assets/js/ss-engine-film.js',
            'has_settings' => false,
        ],
        'smack-cinema-overlay' => [
            'label'        => 'Cinema Overlay Controller + Film Init',
            'path'         => 'assets/js/ss-engine-cinema-overlay.js',
            'has_settings' => false,
        ],
        'smack-lazyload' => [
            'label'        => 'Lazy Loading Engine (Progressive image loading)',
            'path'         => 'assets/js/ss-engine-lazyload.js',
            'has_settings' => true,
            'controls'     => [
                'lazy_root_margin' => [
                    'type'    => 'select',
                    'label'   => 'Preload Distance',
                    'default' => '200px',
                    'options' => ['100px' => 'Near (100px)', '200px' => 'Normal (200px)', '400px' => 'Far (400px)', '800px' => 'Very Far (800px)']
                ],
                'lazy_fade_duration' => [
                    'type'    => 'range',
                    'label'   => 'Fade-In Speed (ms)',
                    'default' => '300',
                    'min'     => '0',
                    'max'     => '800'
                ]
            ]
        ],
        'smack-image-fade-load' => [
            'label'        => 'Image Fade-Load Engine (Graceful image fade-in on load)',
            'path'         => 'assets/js/ss-engine-image-fade-load.js',
            'has_settings' => false,
        ],
        'smack-photo-editor' => [
            'label'        => 'Photo Editor (Crop, Rotate, Adjust, Sharpen)',
            'path'         => 'assets/js/ss-engine-photo-editor.js',
            'css'          => 'assets/css/ss-engine-photo-editor.css',
            'has_settings' => false,
        ],
        'smack-contact' => [
            'label'        => 'Contact Form Engine',
            'path'         => 'assets/js/ss-engine-contact.js',
            'has_settings' => false
        ],
        'smack-gram-search' => [
            'label'        => 'Floating Search Dock (bottom-left magnifier → expanding search box; gated on search_enabled)',
            'path'         => 'assets/js/ss-engine-gram-search.js',
            'css'          => 'assets/css/ss-engine-gram-search.css',
            'has_settings' => false,
        ],
        'smack-feed-rollback' => [
            'label'        => 'Feed Rollback Engine (slot-reel older photo surfacer; gated on rollback_enabled)',
            'path'         => 'assets/js/ss-engine-feed-rollback.js',
            'css'          => 'assets/css/ss-engine-feed-rollback.css',
            'has_settings' => true,
        ],
    ]
];

// A deleted shared asset must not remain requestable through an old handle.
// This is defence in depth for updates that remove dead assets before every
// historical catalogue entry has been physically compacted.
foreach (($inventory['scripts'] ?? []) as $_snapsmack_inventory_handle => $_snapsmack_inventory_entry) {
    if (!empty($snapsmack_manifest_inventory_catalogue_mode)) break;
    foreach (['path', 'css'] as $_snapsmack_inventory_field) {
        if (isset($_snapsmack_inventory_entry[$_snapsmack_inventory_field]) && !is_file(dirname(__DIR__) . '/' . $_snapsmack_inventory_entry[$_snapsmack_inventory_field])) {
            unset($inventory['scripts'][$_snapsmack_inventory_handle]);
            break;
        }
    }
}
return $inventory;
// ===== SNAPSMACK EOF =====
