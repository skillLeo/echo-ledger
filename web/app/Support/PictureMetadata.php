<?php

declare(strict_types=1);

namespace App\Support;

/**
 * What a picture says beyond its pixels, taken out of the pictures kept as sent (request links, screen pictures, prep
 * photos; avatars and receipts are re-encoded): EXIF (where it was taken, the camera, the time), XMP, IPTC, comments,
 * text chunks, and anything appended after the picture's end. Nothing is decoded: the pixels and the type stay, a JPEG
 * keeps only its orientation (a sideways photo still shows upright), and a picture this cannot read is kept as it is.
 */
final class PictureMetadata
{
    /** The PNG chunks that carry words or EXIF rather than the picture. */
    private const PNG_TEXT = ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'];

    /** The VP8X flags for EXIF (0x08) and XMP (0x04), cleared with their chunks. */
    private const WEBP_META_FLAGS = 0x0C;

    /** Cleans the picture at [$path] in place; its size afterwards. */
    public static function stripFile(string $path): int
    {
        $bytes = (string) file_get_contents($path);
        if (($clean = self::strip($bytes)) !== $bytes) {
            file_put_contents($path, $clean);
        }

        return strlen($clean);
    }

    /** How a JPEG is turned (1–8), as its camera says; 1 when it says nothing, and for every other picture. */
    public static function orientationOf(string $bytes): int
    {
        $at = str_starts_with($bytes, "\xFF\xD8\xFF") ? strpos(substr($bytes, 0, 256 * 1024), "Exif\0\0") : false;

        return $at === false ? 1 : (self::orientation(substr($bytes, $at + 6, 64 * 1024)) ?? 1);
    }

    public static function strip(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => self::jpeg($bytes) ?? $bytes,
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => self::png($bytes) ?? $bytes,
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => self::webp($bytes),
            default => $bytes,
        };
    }

    /**
     * Keeps the segments a decoder needs (tables, frame, JFIF, Adobe, the colour profile) and the picture data up to
     * its end; drops APP1 (EXIF, XMP), the other application segments, comments and anything after the end.
     */
    private static function jpeg(string $b): ?string
    {
        [$n, $i, $head, $rest, $orientation] = [strlen($b), 2, '', '', 1];
        while ($i + 4 <= $n) {
            if ($b[$i] !== "\xFF" || $b[$i + 1] === "\xFF") {
                // Stray bytes between segments, and fill bytes, which decoders step over too.
                $i = strpos($b, "\xFF", $i + 1) ?: $n;

                continue;
            }
            $marker = ord($b[$i + 1]);
            $length = unpack('n', substr($b, $i + 2, 2))[1];
            if ($length < 2 || $i + 2 + $length > $n) {
                return null;
            }
            if ($marker === 0xDA) {
                $start = "\xFF\xD8".$head.($orientation === 1 ? '' : self::orientationSegment($orientation));

                return $start.$rest.substr($b, $i, self::jpegEnd($b, $i + 2 + $length) - $i);
            }
            $tag = substr($b, $i + 4, 12);
            if ($marker === 0xE1 && str_starts_with($tag, "Exif\0\0")) {
                $orientation = self::orientation(substr($b, $i + 10, $length - 8)) ?? $orientation;
            }
            if ((($marker < 0xE0 || $marker > 0xEF) && $marker !== 0xFE) || $marker === 0xEE || ($marker === 0xE2 && $tag === "ICC_PROFILE\0")) {
                $rest .= substr($b, $i, 2 + $length);
            } elseif ($marker === 0xE0 && $head === '' && $rest === '') {
                $head = substr($b, $i, 2 + $length);
            }
            $i += 2 + $length;
        }

        return null;
    }

    /** Where the picture data that starts at [$from] ends: just after its EOI (later scans included), else the file's end. */
    private static function jpegEnd(string $b, int $from): int
    {
        $n = strlen($b);
        $j = $from;
        while (($j = strpos($b, "\xFF", $j)) !== false && $j + 1 < $n) {
            $next = ord($b[$j + 1]);
            if ($next === 0xD9) {
                return $j + 2;
            }
            if ($next === 0x00 || $next === 0xFF || ($next >= 0xD0 && $next <= 0xD7)) {
                $j += $next === 0xFF ? 1 : 2;

                continue;
            }
            // Another segment between scans (a progressive picture's tables and scans): stepped over whole.
            $j += 2 + (int) unpack('n', str_pad(substr($b, $j + 2, 2), 2, "\0"))[1];
        }

        return $n;
    }

    /** The orientation (1–8) in an EXIF block's first directory, from its TIFF header on; null when there is none. */
    private static function orientation(string $tiff): ?int
    {
        $format = ['II' => ['v', 'V'], 'MM' => ['n', 'N']][substr($tiff, 0, 2)] ?? null;
        if ($format === null) {
            return null;
        }
        // Past the end reads as 0, so a cut-off block finds nothing.
        $read = fn (int $at, int $size): int => (int) unpack($format[$size === 2 ? 0 : 1], str_pad(substr($tiff, $at, $size), $size, "\0"))[1];
        $directory = $read(4, 4);
        for ($k = 0, $entries = min($read($directory, 2), 256); $k < $entries; $k++) {
            if ($read($directory + 2 + $k * 12, 2) === 0x0112) {
                $value = $read($directory + 2 + $k * 12 + 8, 2);

                return $value >= 1 && $value <= 8 ? $value : null;
            }
        }

        return null;
    }

    /** An EXIF block that says only the orientation. */
    private static function orientationSegment(int $orientation): string
    {
        $tiff = "MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('n', $orientation)."\0\0".pack('N', 0);
        $payload = "Exif\0\0".$tiff;

        return "\xFF\xE1".pack('n', 2 + strlen($payload)).$payload;
    }

    /** A PNG without its text chunks; what comes after its end, or a chunk cut off, goes too. */
    private static function png(string $b): ?string
    {
        // A decoder reads the header first: a file with another chunk there is kept as it is (and refused when opened).
        if (substr($b, 8, 8) !== "\x00\x00\x00\x0DIHDR") {
            return null;
        }
        [$n, $i, $out] = [strlen($b), 8, substr($b, 0, 8)];
        while ($i + 12 <= $n) {
            $length = unpack('N', substr($b, $i, 4))[1];
            $type = substr($b, $i + 4, 4);
            if ($i + 12 + $length > $n) {
                break;
            }
            if (! in_array($type, self::PNG_TEXT, true)) {
                $out .= substr($b, $i, 12 + $length);
            }
            $i += 12 + $length;
            if ($type === 'IEND') {
                break;
            }
        }

        return $out;
    }

    /** A WebP without its EXIF and XMP chunks, read up to the size its header gives. */
    private static function webp(string $b): string
    {
        [$n, $i, $out] = [min(strlen($b), 8 + unpack('V', substr($b, 4, 4))[1]), 12, ''];
        while ($i + 8 <= $n) {
            $type = substr($b, $i, 4);
            $length = unpack('V', substr($b, $i + 4, 4))[1];
            if ($i + 8 + $length > $n) {
                break;
            }
            $chunk = substr($b, $i, 8 + $length + ($length & 1));
            $i += strlen($chunk);
            if ($type === 'EXIF' || $type === 'XMP ') {
                continue;
            }
            if ($type === 'VP8X' && $length >= 1) {
                $chunk[8] = chr(ord($chunk[8]) & ~self::WEBP_META_FLAGS);
            }
            $out .= $chunk;
        }

        return 'RIFF'.pack('V', 4 + strlen($out)).'WEBP'.$out;
    }
}
