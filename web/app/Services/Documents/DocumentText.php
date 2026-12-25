<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Services\Entitlements\PaymentProofs;
use App\Support\PictureMetadata;
use Closure;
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

    public const PHOTO_TOO_LARGE = 'This picture is too large to read.';

    private const PHOTO_BROKEN = 'This picture could not be opened.';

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
     * The text of [$bytes] of [$type]; `model` and `tokens` when a model read it. A PDF is read whole here (callers
     * read one longer than `assist_prep.pdf_part_pages` a part at a time, one queued job per part, with readPdfPart());
     * its pages are qpdf's count, never the model's. [$spent] runs after the model call with what it used.
     *
     * @param  (Closure(array{model: string, tokens: array{input: int, cached: int, written: int, output: int}}): void)|null  $spent
     * @return array{text: string, pages: int|null, model: string|null, tokens: array{input: int, cached: int, written: int, output: int}|null}
     */
    public function read(string $bytes, string $type, string $name, ?Closure $spent = null): array
    {
        if ($type === self::PDF) {
            $pages = app(PdfTool::class)->pages($bytes) ?? throw new RuntimeException(self::PDF_PAGES_UNKNOWN);
            $result = $this->reader->pdfText($bytes, $name);
            $spent?->__invoke(['model' => $result['model'], 'tokens' => $result['tokens']]);

            return ['text' => trim($result['text']), 'pages' => $pages, 'model' => $result['model'], 'tokens' => $result['tokens']];
        }
        if (self::isImage($type)) {
            $result = $this->reader->imageText(self::scaledPhoto($bytes), 'image/jpeg', $name);
            $spent?->__invoke(['model' => $result['model'], 'tokens' => $result['tokens']]);

            return ['text' => trim($result['text']), 'pages' => null, 'model' => $result['model'], 'tokens' => $result['tokens']];
        }
        $text = $type === self::DOCX ? self::docxText($bytes) : trim(mb_convert_encoding($bytes, 'UTF-8', 'UTF-8'));

        return ['text' => $text, 'pages' => null, 'model' => null, 'tokens' => null];
    }

    /** How many pages one model read of a PDF takes at most (`assist_prep.pdf_part_pages`). */
    public static function partPages(): int
    {
        return max(1, (int) config('assist_prep.pdf_part_pages', 10));
    }

    /**
     * The parts a PDF of [$pages] pages is read in: 1-based first and last page of each.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function pdfParts(int $pages): array
    {
        $per = self::partPages();
        $parts = [];
        for ($from = 1; $from <= $pages; $from += $per) {
            $parts[] = [$from, min($pages, $from + $per - 1)];
        }

        return $parts;
    }

    /**
     * Pages [$from] to [$to] of a PDF, cut out by qpdf and read by the model as a PDF of their own.
     *
     * @return array{text: string, model: string, tokens: array{input: int, cached: int, written: int, output: int}}
     */
    public function readPdfPart(string $pdf, int $from, int $to, string $name): array
    {
        $part = app(PdfTool::class)->part($pdf, $from, $to, max(strlen($pdf), 1 << 20)) ?? throw new RuntimeException(self::PDF_PAGES_UNKNOWN);
        $result = $this->reader->pdfText($part, $name.' (pages '.$from.'-'.$to.')');

        return ['text' => trim($result['text']), 'model' => $result['model'], 'tokens' => $result['tokens']];
    }

    /** A PDF whose page count qpdf can't tell (encrypted, broken, or qpdf missing): it is refused, never guessed. */
    public const PDF_PAGES_UNKNOWN = 'The pages of this PDF could not be counted.';

    /**
     * What [$bytes] really are, from their first bytes, when that fits the [$declared] type: a PDF's `%PDF-`, a Word
     * file's zip with `word/document.xml`, a JPEG, PNG or WebP picture (a photo sent with the wrong picture type reads as
     * the type it is), text as UTF-8 without NUL bytes. Null when they don't fit.
     */
    public static function sniff(string $bytes, string $declared): ?string
    {
        if ($declared === self::PDF) {
            return str_contains(substr($bytes, 0, 1024), '%PDF-') ? self::PDF : null;
        }
        if ($declared === self::DOCX) {
            return str_starts_with($bytes, "PK\x03\x04") && str_contains($bytes, 'word/document.xml') ? self::DOCX : null;
        }
        if (self::isImage($declared)) {
            $size = @getimagesizefromstring($bytes);
            $mime = is_array($size) ? $size['mime'] : '';

            return in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) ? $mime : null;
        }

        return ! str_contains($bytes, "\0") && mb_check_encoding($bytes, 'UTF-8') ? $declared : null;
    }

    /**
     * The most pixels a photo may have to be opened, as for every picture here (Avatars): a small file can otherwise decode
     * into gigabytes. The usual photo of a newer iPhone has 24.5 million. Get ready asks for less (assist_prep.photo_max_pixels).
     */
    public const MAX_PHOTO_PIXELS = 25_000_000;

    /** A photo's pixels as its header says, read without decoding it; null when it is no picture. */
    public static function photoPixels(string $bytes): ?int
    {
        $size = @getimagesizefromstring($bytes);

        return is_array($size) && $size[0] > 0 && $size[1] > 0 ? $size[0] * $size[1] : null;
    }

    /**
     * A photo as a JPEG whose long edge is at most PHOTO_EDGE_PX (smaller ones keep their size), standing upright: a phone
     * saves a page that was held upright lying on its side, with a note how to turn it, and the JPEG made here has no such note.
     */
    public static function scaledPhoto(string $bytes, ?int $edge = null): string
    {
        $edge ??= (int) config('assist_prep.photo_edge_px', self::PHOTO_EDGE_PX);
        // The size is read from the header first: a picture too large to open is refused before it is decoded.
        $pixels = self::photoPixels($bytes);
        if ($pixels === null) {
            throw new RuntimeException(self::PHOTO_BROKEN);
        }
        if ($pixels > self::MAX_PHOTO_PIXELS) {
            throw new RuntimeException(self::PHOTO_TOO_LARGE);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new RuntimeException(self::PHOTO_BROKEN);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, $edge / max($width, $height, 1));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        // Onto white, scaled at once: a transparent PNG would otherwise turn black as a JPEG.
        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $width, $height);
        imagedestroy($image);
        // Turned only now: the small one takes a small part of the memory.
        $canvas = PaymentProofs::upright($canvas, PictureMetadata::orientationOf($bytes));
        ob_start();
        imagejpeg($canvas, null, 85);
        imagedestroy($canvas);

        return (string) ob_get_clean();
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
        // A damaged file can hold bytes that are no letter. Each becomes a "?", so that the rest can still be searched and sent.
        $xml = (string) preg_replace(['~</w:p>~', '~<w:tab/>~', '~<w:br/>~'], ["\n", "\t", "\n"], mb_scrub($xml, 'UTF-8'));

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
