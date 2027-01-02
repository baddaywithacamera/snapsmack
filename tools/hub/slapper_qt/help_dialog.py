"""Bundled, searchable offline help for the Qt SNAP SLAPPER.

Self-contained (no network); F1 opens it. Topics describe the Qt app's actual
features. Framework-agnostic topic text so it can be shared later if useful.
"""

from PySide6.QtCore import Qt
from PySide6.QtWidgets import (
    QDialog, QHBoxLayout, QVBoxLayout, QLineEdit, QListWidget, QListWidgetItem,
    QTextEdit, QLabel,
)

from . import theme

TOPICS = [
    ("Quick start",
     "Choose Folder in the Library, then double-click a photograph to open the "
     "editor. Every adjustment is non-destructive — your original file is never "
     "changed. Editing history is remembered with each photograph and in saved "
     ".slapper projects, so Undo and Redo still work after reopening. At 100 steps, "
     "SNAP SLAPPER requires a project checkpoint before accepting another edit. "
     "Export writes a new image file."),
    ("Your originals are safe",
     "SNAP SLAPPER never overwrites the photograph you opened. Editing, cropping, "
     "rotating, applying LEWKS or textures, and exporting all create new results "
     "in memory or new files. Export preserves EXIF, ICC profile, and existing "
     "copyright; you choose where the new file goes."),
    ("RAW photographs",
     "Opening a recognized RAW file sends the untouched camera original to your "
     "separately installed RawTherapee. SNAP SLAPPER passes its supported Light and "
     "Colour slider settings through a saved processing profile, receives a 16-bit "
     "TIFF master, and performs the rest of the edit in a float32 workspace. The "
     "title and status line identify RAW work. The 900-pixel screen preview is the "
     "only 8-bit copy; 16-bit PNG and TIFF exports come from the float32 composite. "
     "Saved .slapper projects retain the RAW settings and reference the untouched "
     "original rather than embedding or modifying it."),
    ("Adjustments",
     "The right rail holds Light, Colour, Presence, Effects, Levels, Geometry, "
     "Retouch, and Black & White. Drag a slider to change the photo live; "
     "double-click a slider to reset just that control; use Reset to clear them "
     "all. A live Luma/RGB histogram sits at the top, and Before/After shows the "
     "untouched original."),
    ("SMACK IT UP",
     "SMACK IT UP is SNAP SLAPPER's one-click whole-photo improvement in Normal "
     "and Advanced modes. It analyzes the photograph, corrects overall tone and "
     "colour, and leaves the resulting sliders fully editable. Use it as a fast "
     "starting point, then tweak anything you dislike. Ctrl+U runs it. Auto Exposure "
     "inside LIGHT is deliberately separate and changes exposure only."),
    ("White balance",
     "Open COLOUR and click Pick Neutral Colour, then click a grey card or a "
     "neutral grey/white object in the photograph. SNAP SLAPPER samples a small "
     "patch and corrects both Temperature and Tint without changing the original "
     "JPEG. Choose an area with visible detail; blown white and crushed black "
     "cannot provide reliable colour and will be rejected."),
    ("PANOMERGE",
     "In the Library, select two or more overlapping photographs in shooting "
     "order and choose PANOMERGE. Reorder or add photos in the PANOMERGE window, "
     "choose an output file, then merge. The separately installed XPANO engine "
     "performs automatic alignment, stitching, and blending without changing "
     "the originals; the completed panorama opens directly in the editor. "
     "PANOMERGE supports Windows and Linux only."),
    ("Black & white colour mixer",
     "Turn on Convert to black and white, then use the eight colour sliders "
     "(Red…Magenta) to control how each colour becomes grey — brighten a blue "
     "sky or darken foliage independently. With every slider at zero you get a "
     "plain neutral black-and-white conversion."),
    ("Sharpening",
     "The Sharpen slider (PRESENCE) crisps edges with an unsharp mask. Under it, "
     "Sharpen detail adds Smart-Sharpen-style controls: Radius sets the edge "
     "width (small = fine detail), Reduce noise keeps flat areas like sky and "
     "skin from being sharpened, and the edge model chooses Lens Blur (confines "
     "sharpening to real edges — finer detail with far fewer haloes, like "
     "Photoshop's Smart Sharpen) or Gaussian (the plain unsharp mask). Amount 0 "
     "means no sharpening. Sharpen last, after your other edits, and mask the "
     "layer to sharpen just the subject."),
    ("Photo Filter",
     "In Advanced mode the PHOTO FILTER panel lays a coloured 'gel' over the "
     "photo, like the classic camera filters. Pick a preset — the warming and "
     "cooling filters (85, LBA, 81, 80, LBB, 82), the colour filters (Red, "
     "Orange, Yellow, Green, Cyan, Blue, Violet, Magenta), Sepia, the deep filters "
     "(Deep Red/Blue/Emerald/Yellow), Underwater, or a few faux-infrared washes — "
     "or click Filter colour to set your own. Density sets the strength. Keep "
     "'Preserve brightness' on to change only the colour, not the exposure (the "
     "standard photo-filter behaviour). Because the filter lives on a layer, you "
     "can add a mask and paint it onto just the sky or a face. Note: the faux-"
     "infrared entries give the infrared colour cast, not the full white-foliage "
     "conversion."),
    ("Tone curve, split tone, colour mix, and glow",
     "Advanced mode adds deeper colour control. TONE CURVE bends brightness with "
     "a master curve plus independent Red / Green / Blue curves — where colour "
     "casts and cross-process looks come from. SPLIT TONE colours the shadows, "
     "midtones, and highlights separately (the teal-and-orange film look). COLOUR "
     "MIX sets saturation and luminance per hue across eight bands. GLOW places a "
     "soft coloured bloom — a centre spotlight or a corner light leak. Each is "
     "non-destructive and works on the base photo or on any adjustment layer."),
    ("Layers",
     "Select a row to work with its layer. To use the photo sliders, choose "
     "Edit base photo or Edit adjustments for the selected adjustment layer. "
     "The label above the controls names what they change. The eye toggles "
     "visibility. Drag a row to reorder it, or use Duplicate and Delete. "
     "Opacity and blend mode apply to the selected layer."),
    ("Painting a layer mask",
     "Select a mask thumbnail, or choose Edit mask on a layer. Paint on the "
     "main photograph. Black hides the layer, white reveals it, and grey "
     "partly reveals it. The right-hand grayscale view and the photo update "
     "together during the stroke. X swaps black and white. Ctrl+I inverts the "
     "whole selected mask. Use [ and ] to change the brush size. If you want "
     "a red guide on the main photo, turn on Show the red mask while painting.\n\n"
     "With a layer selected, open MASK to limit that layer to part of the photo: "
     "a Radial mask, a linear Gradient, a paint Brush, or Colour Range. Colour "
     "Range has an eyedropper: click it, then click the photograph to seed the "
     "range before refining hue, saturation, luminance and softness. The shared "
     "Gradient tool starts at the edge and drags inward. Hide from edge paints "
     "black-to-transparent into the existing mask; Reveal from edge paints "
     "white-to-transparent. Repeated drags build one mask and each is undoable. "
     "The latest start-to-end guide remains visible while the tool is active. "
     "brush palette includes Soft/Medium/Hard presets, size, hardness, opacity "
     "and flow. Bucket: Hide all fills the mask black; Reveal all fills it white. "
     "The layer row shows a mask thumbnail. Use layer mask lets you compare the layer "
     "with its mask temporarily disabled. White reveals the layer; black hides it.\n\n"
     "REFINE SELECTION appears in the selected layer's controls after a mask exists. "
     "Grow / shrink expands positive values and contracts negative values; Smooth "
     "rounds small irregularities; Feather softens the boundary. Save selection gives "
     "the finished mask a project-local name, and Load selection applies any named "
     "selection to the current layer. Every saved selection is stored in the .slapper "
     "project."),
    ("Clone Stamp and Patch",
     "Choose IMPROVE, then Clone Stamp or Patch. Adjust Spot size first. Click once on "
     "a clean source area, then click the damaged destination; repeat that source-and-"
     "destination pair for each repair. Clone Stamp copies source pixels with a soft "
     "edge. Patch copies the source texture while gently matching it to the destination's "
     "colour and brightness. These repairs run in the float32 compositor, are recorded "
     "in Undo/Redo and projects, and never alter the original. Spot Heal remains the "
     "quick choice when you do not need to choose the source yourself."),
    ("Free Transform and Warp",
     "Select an Image or Text layer, then click Free Transform / Warp in the layer "
     "controls. Position X/Y moves its centre; Scale X/Y resizes each axis; Rotation "
     "turns it; Flip horizontal/vertical mirrors it. Corner warp moves the Top left, "
     "Top right, Bottom right, and Bottom left independently. Each X/Y value is a "
     "percentage of the layer's own size: positive X moves right, positive Y moves "
     "down. Choose OK to keep the complete transform as one undoable edit, Cancel to "
     "restore the previous placement, or Reset transform and warp to return to centred, "
     "unwarped defaults. The operation remains live and float32 through export."),
    ("LEWKS",
     "The LEWKS button (Ctrl+K) opens a gallery of built-in looks, each previewed "
     "on your own photograph at an adjustable Strength. Applying a LEWK adds it as "
     "a non-destructive layer on top of your edits — it never flattens the work "
     "you've already done; lower the layer's opacity later to ease it back.\n\n"
     "Looks are grouped: Clean + Corrective, Landscape + Weather, Night + Neon, "
     "Film, Black + White, Portrait, and Experimental. Every LEWK is a "
     "glass-box recipe built from the same controls you use by hand — tone curves, "
     "colour mix, split tone, photo filter, glow, grain — not a baked colour "
     "table. Select a LEWK and choose TEACH ME to see its real instructions in "
     "order, read the result in ordinary photographer language, use SHOW SETTINGS "
     "only when you want the exact values, switch individual lessons on and "
     "off, hold BEFORE THIS STEP for a direct comparison, and MAKE EDITABLE COPY "
     "to experiment with the actual controls. All names are original to SNAP "
     "SLAPPER."),
    ("Found Textures",
     "The Textures button searches foundtextures.ca and adds a texture as a "
     "layer. Choose how it fits (cover, contain, stretch, tile, original) and a "
     "blend mode (Overlay suits most textures). The browser defaults to CLEAR "
     "RIGHTS textures. UNCLEAR RIGHTS and RIGHTS UNKNOWN remain available but "
     "are visibly marked and require confirmation before import. Imported "
     "layers remember the texture's id, source, rights status, licence, and "
     "date. Texture files live once in the shared asset library; LEWKS and "
     ".slapper projects store recoverable references, not duplicate image bytes. "
     "If a FOUND TEXTURES asset is missing, SNAP SLAPPER asks before downloading "
     "the stored high-resolution link. It never silently restores an asset, and "
     "it cannot automatically restore a missing third-party texture. The site "
     "connection uses the key stored in THE HUB."),
    ("Blur tools",
     "FILTERS includes three editable, non-destructive blur layers. Gaussian "
     "Blur gives an even softening with adjustable Radius. Motion Blur uses "
     "Length and Angle to drag detail in a straight direction. Radial Blur can "
     "Spin around a movable centre or Zoom outward from it; Strength controls "
     "the movement. Amount blends any blur back toward the original. Because "
     "these are filter layers, you can change them later, lower opacity, change "
     "blend mode, mask the effect to part of the photograph, save it in a "
     ".slapper project or recipe, and use it in batch processing."),
    ("Watermarks and transparency",
     "Add Image Layer accepts raster images, including transparent PNG watermarks. PNG alpha "
     "is preserved. SVG input is disabled for security; export vector artwork to PNG "
     "at the photograph's preview or export size, so a small logo does not become "
     "a permanently blurry bitmap. Use the image layer's transform, opacity, blend "
     "mode, and mask controls to place it. PNG, TIFF, and PSD can preserve transparent "
     "output; JPEG is always flattened because JPEG has no transparency."),
    ("Crop, geometry, and retouch",
     "Crop shows the full frame — drag a rectangle to crop; toggle Crop off "
     "without drawing to cancel. GEOMETRY rotates/straightens and flips. Its "
     "Vertical and Horizontal perspective sliders correct converging lines. "
     "Free Corners displays a fine 20×20 architectural grid: drag any green "
     "corner to fan or narrow "
     "the image while straight lines remain straight. Auto Crop removes empty "
     "edges; Transparent Edges preserves the full canvas for PNG, TIFF, or PSD. "
     "Perspective is saved in projects and recipes. IMPROVE "
     "has Heal and Red-Eye for one-click repairs, plus Clone Stamp and Patch for "
     "source-sampled repairs: turn on a tool, adjust Spot size, and click the photo. "
     "Clear all retouch removes those local repairs. AI Heal opens a larger brush "
     "view: paint red over a defect and "
     "Gemini rebuilds matching content using the surrounding photograph. Before "
     "the paid request, SNAP SLAPPER asks permission to send a working-resolution "
     "photo and mask to Google. The repair returns as a masked layer; pixels "
     "outside the selection and the original photograph remain unchanged."),
    ("People — naming faces",
     "The PEOPLE panel is on the right of the library, tabbed beside PHOTO "
     "INFO. Press FIND FACES IN THIS FOLDER; a group of faces that look like "
     "the same person appears, you name it once, and from then on that person "
     "is recognised in new photographs and offered for a yes or no. Click a "
     "name to show only their photographs, and SHOW EVERY PHOTOGRAPH to go "
     "back. A second scan only looks at what has changed since the first.\n\n"
     "All of it runs on your computer. There is no account, no key and no "
     "quota; no photograph and no face is ever uploaded; the names and face "
     "fingerprints are numbers in SNAP SLAPPER's own store, and your "
     "photographs are never written to.\n\n"
     "People needs a separate component of about 120 MB -- OpenCV and two "
     "small face models -- downloaded once. It is separate because including "
     "it would more than double SNAP SLAPPER's download for everybody, "
     "including the photographers who never use it. The panel offers to "
     "install it, and it can be removed without removing SNAP SLAPPER."),
    ("Picking the keepers",
     "ORGANIZE -> Pick the Keepers... groups the frames you shot seconds "
     "apart and nominates the sharpest usable one in each burst. It cannot "
     "tell you which photograph is the best -- that is yours. What it can "
     "measure is which of several frames of the same thing is sharpest, and "
     "which are so blown out or so dark that there is no detail left.\n\n"
     "Set how far apart two frames can be and still count as one burst, and "
     "choose what happens to the keepers: selected in the grid, marked "
     "Favorite, or rated five stars. Nothing is deleted, moved or renamed, "
     "and the frames it does not nominate are left exactly as they were.\n\n"
     "If PEOPLE is installed and has found faces, sharpness is measured ON "
     "THE FACE. That matters: a portrait with a crisp background and a soft "
     "face is the frame to throw away, and a whole-frame measurement cannot "
     "tell the difference -- measured on one photograph here, blurring just "
     "the face changed the whole-frame number by a quarter and the face "
     "number by a factor of 385."),
    ("Printing",
     "Print... (Ctrl+P) is in OUTPUT in the editor and under PRESENT in the "
     "library. In the editor it prints the photograph as edited; in the "
     "library it prints the photographs you have selected, or the whole "
     "folder if you have selected none. Choose a layout first: one per sheet "
     "as large as the paper allows, an exact 4x6, 5x7 or 8x10 inch print, or "
     "two, four, nine or sixteen to a sheet as a contact sheet. The file name "
     "can be printed under each photograph. Paper size, orientation, "
     "borderless printing and which printer to use belong to your printer and "
     "are chosen in the window after that one. A photograph that cannot be "
     "read is skipped; it does not cancel the job. Nothing on disk is "
     "changed, and an exact print size larger than the paper is brought down "
     "to fit rather than printed off the edge."),
    ("Emailing photographs",
     "EMAIL... is beside PRINT in the editor's OUTPUT row and under PRESENT in "
     "the library. SNAP SLAPPER makes sending-sized copies -- your originals "
     "are never touched -- and then opens a draft in your own mail program. It "
     "never sends anything: there is no mail account in SNAP SLAPPER, no "
     "address book and no password to give it. Pressing Send is yours. The "
     "place the photograph was taken is removed from the copies by default, "
     "because an email is out of your hands once it has gone; untick that if "
     "you want the location to travel with them. If you use webmail in a "
     "browser rather than a mail program, no application can put files into "
     "that page for you: the copies are left in one folder, the folder opens, "
     "a draft is started, and you drag the files in. SNAP SLAPPER says which "
     "of the two it did."),
    ("Projects, recipes, and export",
     "Save Project writes a .slapper file with all your editing steps. External "
     "textures are recorded by name, source, rights status, and restore link; "
     "their image bytes remain in the shared asset library. Save Recipe / "
     "Apply Recipe reuse a set of adjustments across photos. JPEG, PNG, and TIFF "
     "write flattened finished copies. Layered PSD writes a guaranteed visible "
     "full-resolution composite plus named raster checkpoints for the base and "
     "every SNAP SLAPPER layer. OpenRaster (.ora) provides the same portable "
     "visible composite and named recovery checkpoints for Krita/GIMP-class tools. "
     "Custom filters and adjustments are checkpoints, "
     "not falsely labelled as native Photoshop adjustments. The original remains "
     "unchanged."),
    ("Using an NVIDIA card",
     "An NVIDIA card makes changes to large photographs faster. The pictures "
     "come out the same. Some copies of SNAP SLAPPER have this built in. In "
     "the others, open Preferences. If the computer has an NVIDIA card, there "
     "is an Add NVIDIA parts button. The download is 170 MB and uses about "
     "340 MB on the disk. SNAP SLAPPER shows NVIDIA's licence first, tests the "
     "parts on your card, and adds them only if they work. Getting the card "
     "ready can take a minute.\n\n"
     "The same place has a button to remove them. If they are in use, they go "
     "the next time SNAP SLAPPER starts."),
    ("Keyboard",
     "Standard: Ctrl+O open · Ctrl+S export · Ctrl+Z undo · Ctrl+Y redo · "
     "F1 this help.\n\n"
     "Tools & view: Ctrl+U SMACK IT UP · Ctrl+0 fit to window · Ctrl+1 100% "
     "(actual pixels) · Ctrl++ zoom in · Ctrl+- zoom out · "
     "Ctrl+\\ before/after · Ctrl+Shift+C crop · "
     "Ctrl+Shift+H heal · Ctrl+Shift+E red-eye · Ctrl+Shift+F filmstrip · "
     "Ctrl+Shift+R reset all · Ctrl+P print.\n\n"
     "Panels & modes: Ctrl+K LEWKS · Ctrl+T textures · Ctrl+Shift+S save "
     "project · Ctrl+Shift+A switch Normal / Advanced.\n\n"
     "Layers: Ctrl+I invert colour · Ctrl+Shift+I invert luminance. "
     "Masks (when a layer is selected): M open mask · Ctrl+I invert mask · G gradient · "
     "B brush · E hide/erase · X swap hide and reveal · K bucket · "
     "[ / ] brush size · Shift+[ / Shift+] "
     "brush hardness. Bare mask keys are ignored while typing in a text field.\n\n"
     "The title bar shows a ● when there are unsaved "
     "edits, and each toolbar button's tooltip shows its shortcut."),
    ("If something goes wrong",
     "SNAP SLAPPER writes a log of each run to C:\\snapsmack\\logs\\ "
     "(snap_slapper_run_<date>.log). If the app misbehaves or an error appears, "
     "that file records what happened — keep it to report the problem."),
]


class HelpDialog(QDialog):
    def __init__(self, parent=None):
        super().__init__(parent)
        self.setWindowTitle("SNAP SLAPPER — Help")
        self.resize(760, 560)
        self.setStyleSheet(theme.stylesheet())

        root = QVBoxLayout(self)
        root.setContentsMargins(12, 12, 12, 12)
        root.setSpacing(8)

        self.search = QLineEdit()
        self.search.setPlaceholderText("Search help…")
        self.search.textChanged.connect(self._filter)
        root.addWidget(self.search)

        body = QHBoxLayout()
        body.setSpacing(10)
        self.list = QListWidget()
        self.list.setFixedWidth(220)
        self.list.currentRowChanged.connect(self._show_current)
        body.addWidget(self.list)

        self.body = QTextEdit()
        self.body.setReadOnly(True)
        body.addWidget(self.body, 1)
        root.addLayout(body, 1)

        for title, _text in TOPICS:
            self.list.addItem(QListWidgetItem(title))
        if TOPICS:
            self.list.setCurrentRow(0)

    def _show_current(self, row):
        if 0 <= row < len(self._visible_topics()):
            title, text = self._visible_topics()[row]
            self.body.setPlainText(f"{title}\n\n{text}")

    def _visible_topics(self):
        query = self.search.text().strip().lower()
        if not query:
            return TOPICS
        return [(t, x) for t, x in TOPICS if query in t.lower() or query in x.lower()]

    def _filter(self):
        visible = self._visible_topics()
        self.list.blockSignals(True)
        self.list.clear()
        for title, _text in visible:
            self.list.addItem(QListWidgetItem(title))
        self.list.blockSignals(False)
        if visible:
            self.list.setCurrentRow(0)
        else:
            self.body.setPlainText("No help topics match that search.")

# ===== SNAPSMACK EOF =====
