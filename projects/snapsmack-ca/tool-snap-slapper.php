<?php
/**
 * SNAPSMACK.CA - SNAP SLAPPER (desktop tool page)
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$page_title       = 'Free photo editor: SNAP SLAPPER for SNAPSMACK';
$page_description = 'SNAP SLAPPER is a free, private, non-destructive desktop photo editor and library built beside SNAPSMACK. Normal and Advanced modes, layers, masks, curves, LEWKS, and LEWK AGAIN.';
$page_og_url      = 'https://snapsmack.ca/tool-snap-slapper.php';
$page_social_image = 'https://snapsmack.ca/img/snapslapper-editor-adv.png';
$nav_active       = 'tool-snap-slapper';

$tool_name     = 'SNAP SLAPPER';
$tool_short    = 'A private photo library and real non-destructive editor built beside SNAPSMACK, not rented from somebody else&rsquo;s cloud.';
$tool_platform = 'Windows / Linux';
$tool_status   = 'Closed beta';
$tool_group    = 'make';
$tool_news     = 'snap-slapper-editor';
$tool_facts    = [
    ['What it is', 'Photo library + non-destructive editor'],
    ['Originals', 'Never touched. Exports are new files.'],
    ['Formats out', 'JPEG, PNG, TIFF, PSD, OpenRaster'],
    ['AI', 'LEWK AGAIN: five providers, your key. Also includes AI Heal and Generative Fill.'],
    ['AI on the record', 'Every generative edit is written into the export. Cannot be switched off.'],
];
$tool_body = <<<'HTML'
            <p>SNAP SLAPPER began as the missing space between a folder full of photographs and the finished work on a SNAPSMACK site. It has grown into the place where the whole local workflow can happen: browse a real archive, rate and tag it, organize files and folders, develop one photograph carefully, move through a shoot quickly, save the work as an open project, and hand the finished result to the web without surrendering the originals.</p>
            <p>It is deliberately two editors in one. <strong>Normal</strong> keeps the everyday photographic controls visible and the machinery out of the way. <strong>Advanced</strong> opens the layers, masks, curves, colour tools, geometry, retouching, filters, textures, recipes, and export controls when the photograph actually needs them. You choose the depth; the software does not punish you for knowing less or hold you back for knowing more.</p>
            <h2>The two editors in one</h2>
            <p>About 90% of the photographs Sean publishes now go through SNAP SLAPPER first. That is the test it is being held to: not a demo file, but a working photographer&rsquo;s daily output, with the awkward controls found by hitting them.</p>
            <h2>Your archive is not an import hostage.</h2>
            <p>Point SNAP SLAPPER at the folders you already use. It reads the photographs where they live instead of demanding that thousands of originals be swallowed by a proprietary catalogue before you can see them. Include subfolders when the hierarchy matters, resize both the thumbnails and folder text, search filenames, sort the shoot, and filter what is on screen.</p>
            <p>Ratings, favourites, tags, and albums sit beside the photograph rather than in another disconnected application. The organizer can create and rename folders, move photographs, batch-rename safely, and show the important metadata without turning file management into a scavenger hunt.</p>
            <p>The original file remains the original file. Editing is non-destructive, exports are new files, and the library is a view onto your photography rather than a deed transferring ownership to the program.</p>
            <h2>Normal means focused, not crippled.</h2>
            <p>Normal mode puts brightness, contrast, highlights, shadows, temperature, saturation, vibrance, black and white, geometry, and vignette where a photographer can find them. Crop, red-eye correction, Auto, LEWKS, export, and blog-copy tools remain one click away. It is enough room to finish most photographs without staring into an aircraft cockpit.</p>
            <p>The filmstrip follows the folder under the open photograph, loads as you scroll, and can be folded away when the image needs every available pixel. Fit and 100% views are explicit: one is for composition, the other is a real focus check at native resolution.</p>
            <p>Normal mode intentionally leaves out layers, masks, paint machinery, and specialist controls. Simplicity here is a designed workspace, not an arbitrary set of disabled features.</p>
            <h2>When the photograph needs the whole bench.</h2>
            <p>Advanced mode exposes the complete non-destructive stack. Add adjustment, image, text, and filter layers; change opacity and blend mode; reorder or isolate the work; and apply radial, linear, luminosity, colour-range, or painted masks. The live histogram can show luminance or RGB while the photograph changes underneath it.</p>
            <p>Light, colour, presence, effects, levels, master and per-channel curves, geometry, retouching, black-and-white colour mixing, colour mixing, split toning, glow, sharpening, filters, and textures are editable instructions rather than damage baked into the source. Perspective can be corrected vertically, horizontally, or by pulling individual corners while straight lines remain straight.</p>
            <p>Recipes capture a sequence for reuse and batch work. Projects preserve the stack for later. PSD, TIFF, PNG, and JPEG exports provide practical exits instead of pretending one application should own the rest of your working life.</p>
            <h2 id="slapper-files">.slapper files</h2>
            <p>A SNAP SLAPPER project is saved as a <strong>.slapper</strong> file. It is a standard ZIP archive: rename it to .zip and any ZIP tool will open it. Inside are:</p>
            <ul>
            <li><strong>original/</strong>: an untouched, byte-for-byte copy of the source photograph. For a RAW photograph the original is not copied in; the project records its file name and checksum and points to it where it already lives.</li>
            <li><strong>previews/</strong>: a flattened preview of the edited photograph and a small thumbnail.</li>
            <li><strong>project.json</strong> and <strong>layers/</strong>: the edit stack in readable form, with its adjustments, layers, masks, and history.</li>
            <li>A short README, a checksum list, and a manifest describing the contents.</li>
            </ul>
            <p><strong>.slapper-recovery</strong> files are SNAP SLAPPER&rsquo;s automatic saves of work in progress. They use the same container.</p>
            <p><strong>.slaprecipe</strong> files hold edit settings only: adjustments, geometry, and layer settings, with no photograph inside.</p>
            <p>Because a .slapper file carries a full copy of the original photograph, it is treated like a .tif or .psd: it is part of your photo library, and backing it up is your responsibility. SMACK UP YOUR BACKUP does not back up .slapper or .slapper-recovery files. It does back up .slaprecipe files and the SNAP SLAPPER catalogue.</p>
            <h2 id="raw-and-panoramas">RAW files and panoramas</h2>
            <p>SNAP SLAPPER develops RAW files using additional software you install on your system: <strong>RawTherapee</strong> for RAW files and <strong>XPANO</strong> for panoramas. You work in one integrated interface, and the result is saved in a non-destructive .slapper file. SNAP SLAPPER does not reinvent RawTherapee. It sends its RAW controls (exposure, white balance, black level, noise reduction, lens and perspective corrections) to RawTherapee, which develops the photograph to a 16-bit image, and then provides the standard editing tools on top. PANOMERGE stitches a set of photographs with XPANO and opens the finished panorama for editing. Your originals are never changed.</p>
            <p><strong>What it doesn't do:</strong> SNAP SLAPPER has no RAW engine or panorama stitcher of its own. Without RawTherapee installed it cannot open RAW files, and without XPANO it cannot stitch panoramas. Neither is included in the download.</p>
            <h2>The interface gets out of the photograph&rsquo;s way.</h2>
            <p>A serious editor needs density without becoming an obstacle course. The right rail collapses complex sections into named groups. The filmstrip opens when you are comparing a run and closes when you are concentrating on one frame. Normal and Advanced are visible modes, not secret preferences buried three dialogs deep.</p>
            <p>Before/After makes the original available without destroying the current state. Undo, redo, reset, crop, spot heal (a local blur patch, no model), red-eye work, and keyboard shortcuts support the repetitive rhythm of actual editing. Window changes re-render a correctly sized preview so maximizing the workspace does not leave a fuzzy proxy stretched across the screen.</p>
            <p>The editor is being dogfooded against real folders and real photographs. That matters. The awkward controls, unloaded thumbnails, duplicate windows, and assumptions that only appear after the twentieth image are being found by using the program as the primary editor, not by admiring a demo file.</p>
            <h2 id="lewks">Looks you can see, change, save, and leave with.</h2>
            <p>LEWKS are reusable appearance recipes, previewed against the photograph that is actually open rather than a vendor&rsquo;s perfectly lit sample. Black-and-white treatments, corrective starting points, film and print character, landscape colour, portrait handling, and deliberately strange experiments can all be auditioned at adjustable strength.</p>
            <p>Applying one does not flatten the photograph into a dead end. The underlying controls remain controls. Change the contrast, pull back a colour channel, alter the curve, stack another idea, or save the result as your own recipe. A useful preset should accelerate a decision, not conceal how the decision was made.</p>
            <p>LEWK AGAIN sends only your written request to the provider. The photograph stays on your computer; the provider returns an adjustment recipe, and SNAP SLAPPER applies those ordinary controls locally. A model suggested the settings, but it did not render pixels into the frame.</p>
            <p>SNAP SLAPPER runs locally, arrives through SNAP HQ, and works beside a SNAPSMACK installation rather than inventing another subscription account or cloud library. The desktop application does the heavy image work on your computer. Your site, your archive, your edits, and your exit remain yours.</p>
            <h2 id="provenance">Generative tools, and what they leave behind.</h2>
            <p>With <strong>Generative Fill</strong>, paint a region and describe what you want the model to put there. AI Heal uses a model to repair a selected area.</p>
            <p>Every Generative Fill or AI Heal operation still in the picture at export is written into the exported file&rsquo;s metadata: what tool did it, where, how much of the frame (measured by the region you handed to the model, not the blend around it), which provider and model, and when. Your exact written instruction stays in the local .slapper project; the exported photograph carries a neutral summary instead. A dust spot repaired by a generative model is labelled as AI-assisted restoration, not &ldquo;AI-generated photograph&rdquo;, and a replaced sky is labelled as what it is, not as dust. Undo something before you export and it isn&rsquo;t in the file, because it isn&rsquo;t in the picture.</p>
            <p><strong>This cannot be disabled.</strong> There is no setting, no advanced-mode override, no export option that strips it. If you want to hide that a generative model touched a photograph, you will have to do that in someone else&rsquo;s software. We&rsquo;re not driving your getaway car if you rob the pixel bank. The original file is never modified either way. The full rules are written down in the provenance spec; the short version is: the picture that ships says what happened to it.</p>
HTML;
$tool_shots = [
    ['snapslapper-library.png', 'SNAP SLAPPER photo library showing folders, thumbnails, ratings, tags, and photograph information', 'The library: folders remain folders, with ratings, tags, albums, search, sorting, and readable thumbnails.'],
    ['snapslapper-editor-norm.png', 'SNAP SLAPPER Normal editor with a photograph, simple controls, and a folder filmstrip', 'Normal mode: the controls used on most photographs, plus a filmstrip for moving through the folder.'],
    ['snapslapper-editor-adv.png', 'SNAP SLAPPER Advanced editor with layers, histogram, detailed adjustment controls, and filmstrip', 'Advanced mode: layers, live histogram, detailed tonal controls, masks, geometry, retouching, and colour work.'],
    ['snapslapper-editor-adv-nofilm.png', 'SNAP SLAPPER Advanced editor with the filmstrip hidden for a larger canvas', 'The same Advanced workspace with the filmstrip closed: more canvas when browsing is finished.'],
    ['snapslapper-editor-lewks.png', 'SNAP SLAPPER LEWKS browser previewing reusable looks on the photographer&rsquo;s own image', 'LEWKS preview on your photograph, with adjustable strength before anything is applied.']
];
require_once __DIR__ . '/includes/tool-page.php';
// ===== SNAPSMACK EOF =====
