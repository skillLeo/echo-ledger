<?php

declare(strict_types=1);

namespace App\Services\AiExport;

use App\Exceptions\ApiError;
use App\Models\Screen;
use App\Services\ChunkedUploadService;
use App\Services\Screens\ScreenStore;
use App\Services\TranscriptExporter;
use App\Support\Brand;
use GdImage;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use RuntimeException;

/**
 * The For AI PDF (AIX-01, docs/API.md "For AI, with screens"): AiExportBuilder's package laid out as transcript.md is,
 * for chat apps that read PDFs with pictures. Every line has its time, every screen is embedded at a readable size
 * with its caption and the text read on it under it, and every page has the title. Urdu and other right-to-left lines
 * are set right to left with their letters joined (mPDF's own Arabic-script shaping and its XB Riyaz font).
 *
 * mPDF is GPL-2.0: it runs only here, on the server, and is never part of the apps.
 *
 * Memory: each picture is decoded alone (ScreenStore::decoding), made at most MAX_SIDE px and written as a JPEG temp
 * file, which mPDF reads; the HTML goes to mPDF in small parts. A two-hour meeting's PDF stays well inside the queue
 * worker's memory (tests/Feature/Api/AiExportTest.php).
 */
final class AiExportPdf
{
    /** A screen is embedded at most this many pixels on its longer side: sharp at page width, small in memory. */
    public const MAX_SIDE = 1600;

    public const JPEG_QUALITY = 80;

    /** The memory the PDF may use while it is made, where PHP's limit is lower. */
    private const MEMORY = 1024 * 1024 * 1024;

    /** The page's text width and the most a picture may take of its height, in mm (A4, 15 mm margins). */
    private const WIDTH_MM = 180;

    private const HEIGHT_MM = 200;

    /** Items written to mPDF at a time. */
    private const CHUNK = 40;

    public function __construct(private readonly ScreenStore $screens, private readonly ChunkedUploadService $uploads) {}

    /** @param  array<string, mixed>  $package  AiExportBuilder::package() */
    public function write(string $path, array $package, ?int $userId = null): void
    {
        $previous = $this->roomToWrite();
        $temp = [];
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        try {
            $mpdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'margin_left' => 15,
                'margin_right' => 15,
                'margin_top' => 20,
                'margin_bottom' => 16,
                'margin_header' => 8,
                'margin_footer' => 8,
                'default_font' => 'dejavusans',
                'tempDir' => storage_path('framework/cache/mpdf'),
                // Arabic-script runs (Urdu) get their language and a font that joins their letters.
                'autoScriptToLang' => true,
                'autoLangToFont' => true,
            ]);
            $title = (string) $package['title'];
            $mpdf->SetTitle($title);
            $mpdf->SetCreator(Brand::name());
            $mpdf->SetHTMLHeader('<table class="hdr"><tr><td'.self::dir($title).'>'.$e($title).'</td><td class="pg">For AI · {PAGENO} / {nbpg}</td></tr></table>');
            $mpdf->WriteHTML(self::CSS, HTMLParserMode::HEADER_CSS);

            $head = '<h1'.self::dir($title).'>'.$e($title).'</h1><table class="facts">';
            foreach ($package['facts'] as $name => $value) {
                $head .= '<tr><td class="k">'.$e($name).'</td><td'.self::dir($value).'>'.$e($value).'</td></tr>';
            }
            $head .= '</table><div class="how">Times are '.($package['hours'] ? 'hh:mm:ss' : 'mm:ss').' from the start of the recording. Each screen sits at the moment it was taken, '
                .'right after the line being said then, with the text read on it under it.'
                .(count($package['screens']) === 0 ? ' This recording has no screens.' : '')
                .($package['note'] !== null ? ' '.$e($package['note']) : '').'</div>';
            $mpdf->WriteHTML($head, HTMLParserMode::HTML_BODY);

            $html = '';
            $n = 0;
            foreach ($package['items'] as $item) {
                if ($item['type'] === 'segment') {
                    $html .= self::segmentHtml($item['segment'], (bool) $package['hours']);
                } else {
                    $html .= $this->screen($item['screen'], $temp, $userId, $e, (bool) $package['hours']);
                }
                if (++$n % self::CHUNK === 0) {
                    $mpdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
                    $html = '';
                }
            }
            if ($html !== '') {
                $mpdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
            }
            $mpdf->Output($path, Destination::FILE);
        } finally {
            foreach ($temp as $file) {
                @unlink($file);
            }
            if ($previous !== null) {
                @ini_set('memory_limit', $previous);
            }
        }
    }

    /**
     * A line: its time and speaker left to right as on every other line, and only the spoken words right to left when
     * they are Urdu (an isolate, so the time, name and colon keep their places).
     *
     * @param  array<string, mixed>  $segment
     */
    public static function segmentHtml(array $segment, bool $hours): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $speaker = trim((string) $segment['speaker']);
        $who = $speaker !== '' ? '<b>'.self::isolated($e($speaker), $speaker).':</b> ' : '';

        return '<p class="seg"><span class="at">['.AiTimeline::clock((int) $segment['start_ms'], $hours).']</span> '.$who
            .self::isolated($e((string) $segment['text']), (string) $segment['text']).'</p>';
    }

    /** [$html] in a `bdi` when [$text] has right-to-left letters: right to left when it is mostly so. */
    private static function isolated(string $html, string $text): string
    {
        if (! AiTimeline::hasRtl($text)) {
            return $html;
        }

        return '<bdi'.self::dir($text).'>'.$html.'</bdi>';
    }

    /**
     * A screen's block: its caption, the picture at most the text width wide and 200 mm high, and its text.
     *
     * @param  array<string, mixed>  $screen
     * @param  list<string>  $temp
     * @param  callable(string): string  $e
     */
    private function screen(array $screen, array &$temp, ?int $userId, callable $e, bool $hours): string
    {
        $caption = AiTimeline::caption($screen['n'], $screen['at_ms'], $screen['app'], $screen['window_title'], $hours);
        $out = '<div class="screen"><div class="cap">'.$e($caption).'</div>';
        $picture = $this->picture($screen['model'], $temp, $userId);
        if ($picture === null) {
            $out .= '<div class="gone">The picture is no longer stored.</div>';
        } else {
            [$file, $w, $h] = $picture;
            $width = (float) self::WIDTH_MM;
            $height = $width * $h / max(1, $w);
            if ($height > self::HEIGHT_MM) {
                $height = (float) self::HEIGHT_MM;
                $width = $height * $w / max(1, $h);
            }
            $out .= '<img src="'.$e($file).'" width="'.round($width, 1).'mm" height="'.round($height, 1).'mm" alt="'.$e($caption).'" />';
        }
        if ($screen['ocr_text'] !== null) {
            $text = (string) $screen['ocr_text'];
            $out .= '<div class="ocr"><b>Text on screen:</b> '.self::isolated(nl2br($e($text)), $text).'</div>';
        }

        return $out.'</div>';
    }

    /**
     * The screen's picture as a JPEG temp file at most MAX_SIDE px on its longer side, on white where it was see-through,
     * with its size; null when it is gone or unreadable.
     *
     * @param  list<string>  $temp
     * @return array{0: string, 1: int, 2: int}|null
     */
    public function picture(Screen $screen, array &$temp, ?int $userId = null): ?array
    {
        $plain = $this->uploads->tempPath('ai-pdf-plain');
        try {
            if ($this->screens->pictureToFile($screen, $plain) === null) {
                return null;
            }
            $file = $this->uploads->tempPath('ai-pdf-jpeg');
            $temp[] = $file;
            $size = self::busyRetry(fn (): ?array => ScreenStore::decoding(fn (): ?array => self::toJpeg($plain, $file), $userId));

            return $size === null ? null : [$file, $size[0], $size[1]];
        } finally {
            @unlink($plain);
        }
    }

    /**
     * Writes [$source] as a JPEG at most MAX_SIDE px on its longer side; its width and height, or null when unreadable.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function toJpeg(string $source, string $target, int $maxSide = self::MAX_SIDE): ?array
    {
        $image = @imagecreatefromstring((string) file_get_contents($source));
        if (! $image instanceof GdImage) {
            return null;
        }
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1.0, $maxSide / max($w, $h));
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($tw, $th);
        imagefilledrectangle($out, 0, 0, $tw - 1, $th - 1, (int) imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $tw, $th, $w, $h);
        unset($image);
        if (! imagejpeg($out, $target, self::JPEG_QUALITY)) {
            throw new RuntimeException('A screen could not be written into the PDF.');
        }

        return [$tw, $th];
    }

    /**
     * Pictures are decoded a few at a time on the whole server; a queued export waits its turn instead of failing.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private static function busyRetry(callable $work): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $work();
            } catch (ApiError $e) {
                if ($try >= 10 || app()->runningInConsole() === false) {
                    throw $e;
                }
            }
        }
    }

    private function roomToWrite(): ?string
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return null;
        }
        $bytes = (int) $limit * match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        if ($bytes >= self::MEMORY) {
            return null;
        }
        ini_set('memory_limit', (string) self::MEMORY);

        return $limit;
    }

    /** ` dir="rtl"` for a mostly right-to-left text (Urdu), else nothing. */
    private static function dir(string $text): string
    {
        return TranscriptExporter::isRtl($text) ? ' dir="rtl"' : '';
    }

    private const CSS = 'body{font-family:dejavusans;font-size:10.5pt;color:#111}'
        .'h1{font-size:18pt;margin:0 0 3mm 0}'
        .'table.facts{font-size:9.5pt;color:#333;margin:0 0 3mm 0}table.facts td{padding:0.4mm 4mm 0.4mm 0}td.k{color:#666}'
        .'.how{font-size:9pt;color:#444;border:0.3mm solid #ccc;padding:2mm 3mm;margin:0 0 5mm 0}'
        .'p.seg{margin:0 0 2.2mm 0;line-height:1.45}.at{color:#666}'
        .'.screen{margin:3mm 0 5mm 0;page-break-inside:avoid}'
        .'.cap{font-weight:bold;font-size:10pt;margin:0 0 1.5mm 0;color:#1f3a8a}'
        .'.gone{color:#666;font-style:italic}'
        .'.ocr{font-size:9pt;color:#333;border-left:0.8mm solid #bbb;padding:0.5mm 0 0.5mm 2.5mm;margin:1.5mm 0 0 0}'
        .'table.hdr{width:100%;font-size:8.5pt;color:#666;border-bottom:0.2mm solid #ccc}td.pg{text-align:right;white-space:nowrap}';
}
