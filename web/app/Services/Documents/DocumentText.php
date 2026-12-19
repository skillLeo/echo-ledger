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

    /** A photo as a JPEG whose long edge is at most PHOTO_EDGE_PX (smaller ones keep their size). */
    public static function scaledPhoto(string $bytes, ?int $edge = null): string
    {
        $edge ??= (int) config('assist_prep.photo_edge_px', self::PHOTO_EDGE_PX);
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

    /** How many pages a PDF has, from its page objects; null when they can't be counted (compressed object streams). */
    public static function pdfPages(string $pdf): ?int
    {
        $count = preg_match_all('~/Type\s*/Page(?![a-z])~i', $pdf);

        return $count > 0 ? $count : null;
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
