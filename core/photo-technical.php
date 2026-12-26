<?php
/**
 * SNAPSMACK - A photograph's technical details, prepared once for every skin
 *
 * SS-2177. Sean, 25 Dec 2026: "yes i want them fixed" -- the wrong technical
 * information in every skin. Three things were wrong, all here in the CMS:
 *
 *   1. item.technical came from get_smack_exif(), which reads only the old
 *      camera tag names (Model, FNumber, ...). A photograph saved by today's
 *      editor stores plain fields (camera, aperture, ...), so it read as
 *      "Unknown Camera" and "Flash No": values nobody entered.
 *   2. item.exif was the raw stored array. Six skins print it key => value,
 *      so visitors saw raw key names, raw numbers (an exposure of 0.01) and
 *      stored keys that are not technical details at all.
 *   3. Photographs carrying only the old tags showed nothing in the skins
 *      that look fields up by name (GAME ON, INSTANT CAMERA, the phone
 *      template, the carousel and grid engines).
 *
 * One function now decides what a photograph's technical details ARE. It
 * takes the editor's value first, formats an old camera tag only when the
 * editor's field is empty, and never invents a value: no "Unknown Camera",
 * no "f/0", no "0mm", no Flash row without a flash value. A photograph with
 * nothing real to show gets an empty list, and an empty list means no
 * section.
 *
 * Before the move to strict templates (v0.7.772D) every skin printed a fixed
 * labelled list -- Camera, Lens, Aperture, Shutter, ISO, Focal, Film, Flash --
 * skipping empty and N/A rows. That is the list this returns.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

/** The fields, in the order every skin shows them, with their labels. */
const SNAPSMACK_PHOTO_TECHNICAL_FIELDS = [
    'camera'   => 'Camera',
    'lens'     => 'Lens',
    'aperture' => 'Aperture',
    'shutter'  => 'Shutter',
    'iso'      => 'ISO',
    'focal'    => 'Focal Length',
    'film'     => 'Film',
    'flash'    => 'Flash',
];

/** A stored value that means "nothing here", whoever wrote it. */
function snapsmack_photo_technical_blank($value): bool
{
    if (is_array($value)) $value = reset($value);
    if (!is_scalar($value)) return true;
    $text = strtolower(trim((string)$value));
    return in_array($text, ['', 'n/a', 'na', 'none', 'unknown', 'unknown camera', 'f/0', '0mm', '0 mm', '-', '--'], true);
}

/** "1/125", "0.5", "28/10" -> float; anything else -> 0. */
function snapsmack_photo_technical_number($value): float
{
    if (is_array($value)) $value = reset($value);
    if (is_int($value) || is_float($value)) return (float)$value;
    $text = trim((string)$value);
    if ($text === '') return 0.0;
    if (strpos($text, '/') !== false) {
        [$num, $den] = array_pad(explode('/', $text, 2), 2, '');
        return (is_numeric(trim($num)) && is_numeric(trim($den)) && (float)$den != 0.0) ? (float)$num / (float)$den : 0.0;
    }
    return is_numeric($text) ? (float)$text : 0.0;
}

/**
 * True when a number field holds zero: "0", "0/1", "f/0", "0mm", "0s".
 * Text that is not a number is left to the owner and never counts as zero.
 */
function snapsmack_photo_technical_zero(string $field, $value): bool
{
    if (!in_array($field, ['aperture', 'shutter', 'iso', 'focal'], true)) return false;
    if (is_array($value)) $value = reset($value);
    if (!is_scalar($value)) return false;
    $text = strtolower(trim((string)$value));
    $text = preg_replace('/^f\//', '', $text);
    $text = preg_replace('/\s*(mm|s|sec)$/', '', (string)$text);
    if (!is_numeric($text) && !preg_match('#^[0-9.]+\s*/\s*[0-9.]+$#', (string)$text)) return false;
    return snapsmack_photo_technical_number($text) == 0.0;
}

/** Trim a decimal: 2.80 -> "2.8", 50.0 -> "50". */
function snapsmack_photo_technical_decimal(float $value): string
{
    return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
}

/**
 * A photograph's real technical details, keyed by plain field name, in the
 * fixed order above. Only fields with a real value are present.
 *
 * @param array $stored decoded img_exif, as saved
 * @return array<string,string>
 */
function snapsmack_photo_technical_fields(array $stored): array
{
    $text = static function ($value): string {
        if (is_array($value)) $value = reset($value);
        return is_scalar($value) ? trim((string)$value) : '';
    };
    $out = [];
    foreach (array_keys(SNAPSMACK_PHOTO_TECHNICAL_FIELDS) as $field) {
        // The editor's own field wins. It is what the owner typed or kept.
        // A zero in a number field is empty too (Muse, room 21380): the
        // editor's fields are free text, so "0" can be saved, and it must
        // neither print as a value nor hide the camera's own tag.
        if (!snapsmack_photo_technical_blank($stored[$field] ?? '')
                && !snapsmack_photo_technical_zero($field, $stored[$field])) {
            $value = $text($stored[$field]);
            if ($field === 'aperture' && is_numeric($value)) $value = 'f/' . snapsmack_photo_technical_decimal((float)$value);
            if ($field === 'focal' && (is_numeric($value) || strpos($value, '/') !== false)) {
                // The upload stores the file's own fraction, e.g. "50/1".
                $mm = snapsmack_photo_technical_number($value);
                if ($mm <= 0) continue;
                $value = snapsmack_photo_technical_decimal($mm) . 'mm';
            }
            $out[$field] = $value;
            continue;
        }
        // Otherwise an old camera tag, formatted the way the editor would
        // store it. Only a tag that is actually there produces a row.
        $value = '';
        switch ($field) {
            case 'camera':
                $model = $text($stored['Model'] ?? '');
                if (!snapsmack_photo_technical_blank($model)) $value = strtoupper($model);
                break;
            case 'lens':
                $lens = $text($stored['LensModel'] ?? '');
                if (!snapsmack_photo_technical_blank($lens)) $value = $lens;
                break;
            case 'aperture':
                $f = snapsmack_photo_technical_number($stored['FNumber'] ?? '');
                if ($f > 0) $value = 'f/' . snapsmack_photo_technical_decimal($f);
                break;
            case 'shutter':
                // Only a fraction or a long exposure. One importer (FLKR FCKR)
                // rounded ExposureTime to two decimals, so 1/125 was stored
                // as 0.01; turning that back into a shutter speed would be
                // inventing one (see snap_exif_fill_missing in image-ingest).
                $raw = $text($stored['ExposureTime'] ?? '');
                $seconds = snapsmack_photo_technical_number($raw);
                if ($seconds > 0 && strpos($raw, '/') !== false) {
                    $value = $seconds < 1 ? '1/' . (int)round(1 / $seconds) : snapsmack_photo_technical_decimal($seconds) . 's';
                } elseif ($seconds >= 1) {
                    $value = snapsmack_photo_technical_decimal($seconds) . 's';
                }
                break;
            case 'iso':
                $iso = $text($stored['ISOSpeedRatings'] ?? '');
                if (!snapsmack_photo_technical_blank($iso) && is_numeric($iso) && (float)$iso > 0) $value = (string)(int)$iso;
                break;
            case 'focal':
                $mm = snapsmack_photo_technical_number($stored['FocalLength'] ?? '');
                if ($mm > 0) $value = snapsmack_photo_technical_decimal($mm) . 'mm';
                break;
            case 'flash':
                $flash = $stored['Flash'] ?? null;
                if (is_numeric($flash)) $value = ((int)$flash & 1) ? 'Yes' : 'No';
                break;
        }
        if ($value !== '') $out[$field] = $value;
    }
    // Flash on its own is not information. The upload stores "No" for any
    // photograph whose file has no flash tag (a scan, a PNG, a stripped
    // file) and the editor's select starts on "No", so a lone Flash row is
    // the placeholder Sean saw, not something the camera recorded.
    if (array_keys($out) === ['flash']) return [];
    return $out;
}

/**
 * The same details with their display labels, for skins that print a table.
 *
 * @return array<string,string> e.g. ['Camera' => 'NIKON D850', 'ISO' => '200']
 */
function snapsmack_photo_technical_labelled(array $fields): array
{
    $out = [];
    foreach (SNAPSMACK_PHOTO_TECHNICAL_FIELDS as $field => $label) {
        if (isset($fields[$field])) $out[$label] = $fields[$field];
    }
    return $out;
}

// ===== SNAPSMACK EOF =====
