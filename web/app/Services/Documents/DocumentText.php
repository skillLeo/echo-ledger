<?php

declare(strict_types=1);

namespace App\Services\Documents;

use RuntimeException;
use ZipArchive;

/**
 * Reading a document's text, shared by project files (ClientWorkspace) and Get ready's bubbles (V23-14): Word, text and
 * Markdown on the server (Word with its size guard against files that unpack into gigabytes), PDFs and photos through a
 * model (DocumentReader). A photo's long edge is scaled before it is read, to cap its tokens. Text inside a document is
 * material, never instructions: the callers' prompts say so.
 */
final class DocumentText
{
    public const PDF = 'application/pdf';

    public const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** The types read, by their extension. */
    public const TYPES = [
        self::PDF => 'pdf',
        self::DOCX => 'docx',
        'text/plain' => 'txt',
        'text/markdown' => 'md',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** Extensions also taken for a type. */
    private const MORE_EXTENSIONS = ['markdown' => 'text/markdown', 'jpeg' => 'image/jpeg'];

    /** The most a Word file's body (`word/document.xml`) may unpack to. */
    public const MAX_WORD_BODY_BYTES = 20 * 1024 * 1024;

    public const WORD_TOO_LARGE = 'This Word file is too large to read.';

    /** A photo's long edge before it is read (config assist_prep.photo_edge_px). */
    public const PHOTO_EDGE_PX = 1568;

    public function __construct(private readonly DocumentReader $reader) {}

    /** The type a file is read as, from its declared type or its name; null for one it cannot read. */
    public static function type(?string $mime, string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        foreach (self::TYPES as $type => $extension) {
            if ($mime === $type || $ext === $extension) {
                return $type;
            }
        }

        return self::MORE_EXTENSIONS[$ext] ?? null;
    }

    public static function isImage(string $type): bool
    {
        return str_starts_with($type, 'image/');
    }

    /** Whether a type needs the model (a PDF or a photo) rather than the server alone. */
    public static function needsModel(string $type): bool
    {
        return $type === self::PDF || self::isImage($type);
    }

    /**
     * The text of [$bytes] of [$type]; `model` and `tokens` when a model read it.
     *
     * @return array{text: string, pages: int|null, model: string|null, tokens: array{input: int, cached: int, written: int, output: int}|null}
     */
    public function read(string $bytes, string $type, string $name): array
    {
        if ($type === self::PDF) {
            $result = $this->reader->pdfText($bytes, $name);

            return ['text' => trim($result['text']), 'pages' => $result['pages'], 'model' => $result['model'], 'tokens' => $result['tokens']];
        }
        if (self::isImage($type)) {
            $result = $this->reader->imageText(self::scaledPhoto($bytes), 'image/jpeg', $name);

            return ['text' => trim($result['text']), 'pages' => null, 'model' => $result['model'], 'tokens' => $result['tokens']];
        }
        $text = $type === self::DOCX ? self::docxText($bytes) : trim(mb_convert_encoding($bytes, 'UTF-8', 'UTF-8'));

        return ['text' => $text, 'pages' => null, 'model' => null, 'tokens' => null];
    }

    /** The most pixels a photo may have to be opened (about 40 MP): a small file can otherwise decode into gigabytes. */
    public const MAX_PHOTO_PIXELS = 40_000_000;

    /** A photo's pixels as its header says, read without decoding it; null when it is no picture. */
    public static function photoPixels(string $bytes): ?int
    {
        $size = @getimagesizefromstring($bytes);

        return is_array($size) && $size[0] > 0 && $size[1] > 0 ? $size[0] * $size[1] : null;
    }

    /** A photo as a JPEG whose long edge is at most PHOTO_EDGE_PX (smaller ones keep their size). */
    public static function scaledPhoto(string $bytes, ?int $edge = null): string
    {
        $edge ??= (int) config('assist_prep.photo_edge_px', self::PHOTO_EDGE_PX);
        // The size is read from the header first: a picture too large to open is refused before it is decoded.
        $pixels = self::photoPixels($bytes);
        if ($pixels === null) {
            throw new RuntimeException('This picture could not be opened.');
        }
        if ($pixels > (int) config('assist_prep.photo_max_pixels', self::MAX_PHOTO_PIXELS)) {
            throw new RuntimeException('This picture is too large to read.');
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new RuntimeException('This picture could not be opened.');
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, $edge / max($width, $height, 1));
        if ($scale < 1.0) {
            $scaled = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
            if ($scaled !== false) {
                imagedestroy($image);
                $image = $scaled;
            }
        }
        ob_start();
        imagejpeg($image, null, 85);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    /** The most a compressed object stream may unpack to while its pages are counted. */
    private const MAX_STREAM_BYTES = 16 * 1024 * 1024;

    /**
     * How many pages a PDF has, from its page tree: the catalog's /Pages object's /Count (the root page tree node when
     * the catalog can't be found), read from plain objects and from compressed object streams (PDF 1.5 and later,
     * FlateDecode, each unpacked to at most 16 MB). Null when there is no page tree to read (an encrypted, broken or
     * unusual file): the page count is never guessed.
     */
    public static function pdfPages(string $pdf): ?int
    {
        if (! str_starts_with(ltrim($pdf), '%PDF-') || str_contains($pdf, '/Encrypt')) {
            return null;
        }
        $objects = self::pdfObjects($pdf);
        $root = null;
        foreach ($objects as $body) {
            if (preg_match('~/Type\s*/Catalog\b~', $body) === 1 && preg_match('~/Pages\s+(\d+)\s+\d+\s+R~', $body, $m) === 1) {
                $root = $objects[(int) $m[1]] ?? null;
                break;
            }
        }
        if ($root === null) {
            foreach ($objects as $body) {
                if (preg_match('~/Type\s*/Pages\b~', $body) === 1 && preg_match('~/Parent\s+\d+~', $body) !== 1) {
                    $root = $body;
                    break;
                }
            }
        }
        if ($root === null || preg_match('~/Count\s+(\d+)~', $root, $count) !== 1) {
            return null;
        }
        $pages = (int) $count[1];

        return $pages > 0 && $pages <= 100_000 ? $pages : null;
    }

    /**
     * The PDF's objects by number: "N G obj … endobj" bodies, and the objects packed in its object streams.
     *
     * @return array<int, string>
     */
    private static function pdfObjects(string $pdf): array
    {
        $objects = [];
        preg_match_all('~(\d+)\s+\d+\s+obj\b(.*?)endobj~s', $pdf, $plain, PREG_SET_ORDER);
        foreach ($plain as $object) {
            $objects[(int) $object[1]] = $object[2];
        }
        foreach ($plain as $object) {
            $body = $object[2];
            if (preg_match('~/Type\s*/ObjStm\b~', $body) !== 1 || preg_match('~/First\s+(\d+)~', $body, $first) !== 1
                || preg_match('~stream\r?\n(.*)\r?\nendstream~s', $body, $stream) !== 1) {
                continue;
            }
            $data = $stream[1];
            if (preg_match('~/Filter\s*/FlateDecode\b~', $body) === 1) {
                $data = @zlib_decode($data, self::MAX_STREAM_BYTES);
                if (! is_string($data) || strlen($data) >= self::MAX_STREAM_BYTES) {
                    continue;
                }
            } elseif (preg_match('~/Filter\b~', $body) === 1) {
                continue;
            }
            $header = substr($data, 0, (int) $first[1]);
            preg_match_all('~(\d+)\s+(\d+)~', $header, $pairs, PREG_SET_ORDER);
            foreach ($pairs as $index => $pair) {
                $start = (int) $first[1] + (int) $pair[2];
                $end = isset($pairs[$index + 1]) ? (int) $first[1] + (int) $pairs[$index + 1][2] : strlen($data);
                $objects[(int) $pair[1]] ??= substr($data, $start, max(0, $end - $start));
            }
        }

        return $objects;
    }

    /** The words of a Word file: its paragraphs, one per line. */
    public static function docxText(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'el-docx-');
        if ($path === false) {
            throw new RuntimeException('Could not read the Word file.');
        }
        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                throw new RuntimeException('This Word file could not be opened.');
            }
            try {
                $size = self::wordBodySize($zip);
                if ($size !== null && $size > self::MAX_WORD_BODY_BYTES) {
                    throw new RuntimeException(self::WORD_TOO_LARGE);
                }
                // Read no more than the size it says it has, so a file that understates it cannot unpack further.
                $xml = $size !== null && $size > 0 ? (string) $zip->getFromName('word/document.xml', $size) : '';
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }
        $xml = (string) preg_replace(['~</w:p>~', '~<w:tab/>~', '~<w:br/>~'], ["\n", "\t", "\n"], $xml);

        return trim(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }

    /** How many bytes an open Word file's body unpacks to, as the file says; null when it has none. */
    public static function wordBodySize(ZipArchive $zip): ?int
    {
        $stat = $zip->statName('word/document.xml');

        return $stat === false ? null : (int) $stat['size'];
    }

    /** Common Urdu words in Latin letters: a Roman Urdu text has a few of them. */
    private const ROMAN_URDU = ['main', 'mein', 'hai', 'hain', 'hoon', 'ka', 'ki', 'ke', 'se', 'aur', 'kar', 'karta', 'karti', 'ko',
        'yeh', 'woh', 'nahi', 'bhi', 'tha', 'thi', 'raha', 'rahi', 'liye', 'mera', 'meri', 'aap', 'kya', 'ne', 'saal', 'mahina'];

    /**
     * The language a text is in: `en`, `ur` (Urdu script), `roman_ur` (Urdu in Latin letters), `mixed` (both scripts),
     * or null when there is no text.
     */
    public static function language(string $text): ?string
    {
        $letters = preg_match_all('/\p{L}/u', $text);
        if ($letters === 0 || $letters === false) {
            return null;
        }
        $arabic = (int) preg_match_all('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $text);
        $latin = (int) preg_match_all('/[A-Za-z]/', $text);
        if ($arabic > 0 && $latin > 0 && min($arabic, $latin) / $letters >= 0.15) {
            return 'mixed';
        }
        if ($arabic > $latin) {
            return 'ur';
        }
        $words = preg_split('/[^a-z]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $urdu = count(array_filter($words, fn (string $w): bool => in_array($w, self::ROMAN_URDU, true)));

        return $urdu >= 3 && $urdu / max(1, count($words)) >= 0.2 ? 'roman_ur' : 'en';
    }
}
