<?php
/**
 * Preserve RGB ICC profiles when GD re-encodes a photograph. GD works with
 * the samples without colour management, so the output needs the same profile.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

function snap_icc_read(string $path, string $mime): string
{
    $file = @fopen($path, 'rb');
    if (!$file) return '';

    $profile = '';
    $maxProfile = 4 * 1024 * 1024;
    try {
        if ($mime === 'image/jpeg' && fread($file, 2) === "\xff\xd8") {
            $segments = [];
            $count = 0;
            $bytes = 0;
            while (fread($file, 1) === "\xff") {
                do { $marker = fread($file, 1); } while ($marker === "\xff");
                if ($marker === '' || $marker === "\xda" || $marker === "\xd9") break;
                $length = fread($file, 2);
                if (strlen($length) !== 2) break;
                $length = unpack('n', $length)[1] - 2;
                if ($length < 0) break;
                if ($marker !== "\xe2" || $length < 14) {
                    fseek($file, $length, SEEK_CUR);
                    continue;
                }
                $segment = fread($file, $length);
                if (!str_starts_with($segment, "ICC_PROFILE\0")) continue;
                if (strlen($segment) !== $length) return '';
                $index = ord($segment[12]);
                $total = ord($segment[13]);
                if (!$index || $index > $total || ($count && $count !== $total) || isset($segments[$index])) return '';
                $count = $total;
                $bytes += $length - 14;
                if ($bytes > $maxProfile) return '';
                $segments[$index] = substr($segment, 14);
            }
            if ($count && count($segments) === $count) {
                ksort($segments);
                $profile = implode('', $segments);
            }
        } elseif ($mime === 'image/png' && fread($file, 8) === "\x89PNG\r\n\x1a\n") {
            while (strlen($header = fread($file, 8)) === 8) {
                $length = unpack('N', $header)[1];
                $type = substr($header, 4);
                if ($type === 'IDAT' || $type === 'IEND') break;
                if ($type !== 'iCCP') {
                    fseek($file, $length + 4, SEEK_CUR);
                    continue;
                }
                if ($length < 4 || $length > $maxProfile) break;
                $data = fread($file, $length);
                if (hash('crc32b', 'iCCP' . $data, true) !== fread($file, 4)) break;
                $end = strpos($data, "\0");
                if ($end !== false && $end >= 1 && $end <= 79 && ($data[$end + 1] ?? '') === "\0") {
                    $profile = @zlib_decode(substr($data, $end + 2), $maxProfile) ?: '';
                }
                break;
            }
        } elseif ($mime === 'image/webp') {
            $header = fread($file, 12);
            if (!str_starts_with($header, 'RIFF') || substr($header, 8) !== 'WEBP') return '';
            while (strlen($header = fread($file, 8)) === 8) {
                $length = unpack('V', $header, 4)[1];
                $type = substr($header, 0, 4);
                if ($type === 'ICCP') {
                    if ($length >= 132 && $length <= $maxProfile) $profile = fread($file, $length);
                    break;
                }
                if ($type === 'VP8 ' || $type === 'VP8L' || $type === 'ANMF') break;
                fseek($file, $length + ($length % 2), SEEK_CUR);
            }
        }
    } finally {
        fclose($file);
    }
    // Do not label RGB GD output as CMYK or greyscale. Require a complete
    // ICC header and tag table before copying any data from the upload.
    $length = strlen($profile);
    if ($length < 132 || $length > $maxProfile || substr($profile, 36, 4) !== 'acsp'
        || substr($profile, 16, 4) !== 'RGB ' || unpack('N', $profile)[1] !== $length) return '';
    $tags = unpack('N', $profile, 128)[1];
    if (!$tags || $tags > intdiv($length - 132, 12)) return '';
    for ($i = 0; $i < $tags; $i++) {
        $entry = unpack('Noffset/Nlength', $profile, 136 + 12 * $i);
        if ($entry['offset'] < 132 + 12 * $tags || $entry['offset'] > $length
            || $entry['length'] > $length - $entry['offset']) return '';
    }
    return $profile;
}

/** Write a fresh GD encoding, carrying only the validated profile from its source. */
function snap_icc_encode(GdImage $image, string $path, string $mime, int $quality, string $profile): bool
{
    $encode = static fn(string $dest): bool => match ($mime) {
        'image/jpeg' => imagejpeg($image, $dest, $quality),
        'image/png' => imagepng($image, $dest, $quality),
        'image/webp' => imagewebp($image, $dest, $quality),
    };
    if ($profile === '') return $encode($path);

    $temp = tempnam(dirname($path), '.icc-');
    if ($temp === false) return false;
    try {
        if (!$encode($temp)) return false;
        $encoded = file_get_contents($temp);
        if ($encoded === false || $encoded === '') return false;

        if ($mime === 'image/jpeg') {
            $chunks = str_split($profile, 65519);
            $metadata = '';
            foreach ($chunks as $index => $chunk) {
                $metadata .= "\xff\xe2" . pack('n', strlen($chunk) + 16)
                    . "ICC_PROFILE\0" . chr($index + 1) . chr(count($chunks)) . $chunk;
            }
            // Keep GD's JFIF APP0 immediately after SOI.
            $offset = substr($encoded, 2, 2) === "\xff\xe0" ? 4 + unpack('n', $encoded, 4)[1] : 2;
            $encoded = substr_replace($encoded, $metadata, $offset, 0);
        } elseif ($mime === 'image/png') {
            $data = "ICC\0\0" . gzcompress($profile);
            $chunk = 'iCCP' . $data;
            $encoded = substr_replace($encoded, pack('N', strlen($data)) . $chunk . hash('crc32b', $chunk, true), 33, 0);
        } else {
            $chunks = substr($encoded, 12);
            $icc = 'ICCP' . pack('V', strlen($profile)) . $profile . (strlen($profile) % 2 ? "\0" : '');
            if (str_starts_with($chunks, 'VP8X')) {
                $chunks[8] = chr(ord($chunks[8]) | 0x20);
                $chunks = substr_replace($chunks, $icc, 18, 0);
            } else {
                $alpha = str_starts_with($chunks, 'VP8L') && (ord($chunks[12]) & 0x10);
                $chunks = 'VP8X' . pack('V', 10) . chr($alpha ? 0x30 : 0x20) . "\0\0\0"
                    . substr(pack('V', imagesx($image) - 1), 0, 3)
                    . substr(pack('V', imagesy($image) - 1), 0, 3) . $icc . $chunks;
            }
            $encoded = 'RIFF' . pack('V', 4 + strlen($chunks)) . 'WEBP' . $chunks;
        }

        if (file_put_contents($temp, $encoded) !== strlen($encoded)) return false;
        // tempnam creates a private file. Give the result normal image
        // permissions before renaming it over the destination.
        $mode = is_file($path) ? (fileperms($path) & 0777) : (0666 & ~umask());
        return chmod($temp, $mode) && rename($temp, $path);
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}

// ===== SNAPSMACK EOF =====
