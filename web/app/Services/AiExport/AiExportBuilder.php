<?php

declare(strict_types=1);

namespace App\Services\AiExport;

use App\Models\CaptureSession;
use App\Models\Screen;
use App\Models\Transcript;
use App\Services\ChunkedUploadService;
use App\Services\Screens\ScreenStore;
use App\Services\SettingsRepository;
use App\Services\TranscriptExporter;
use App\Stt\HindiLines;
use App\Support\UnsureMarkers;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * For AI, with screens (AIX-01, since 2.1, docs/API.md "For AI, with screens"): a recording's transcript and the
 * screens taken during it as one package an AI tool reads without guessing which picture goes with which words. One
 * builder for every app: `ai_zip` (README.md, transcript.md, transcript.txt, manifest.json and screens/) for agent
 * tools, `ai_pdf` (AiExportPdf) for chat apps that read PDFs with pictures. The order is AiTimeline's. Both are
 * written to a private temp file the caller sends (or stores) and deletes; pictures go through temp files, never all
 * in memory.
 */
final class AiExportBuilder
{
    public const FORMATS = ['ai_zip', 'ai_pdf'];

    /** Pictures written to temp files at a time while the zip is made: the zip is closed (and they are deleted) after each batch. */
    public const ZIP_BATCH = 25;

    /**
     * Up to these sizes the export is made while the app waits; past any of them it is made on the queue
     * (MakeAiExportJob) so a long meeting never runs a request out of time or memory.
     */
    public const SYNC_LIMITS = [
        'ai_zip' => ['screens' => 150, 'bytes' => 100 * 1024 * 1024, 'segments' => 20_000],
        'ai_pdf' => ['screens' => 25, 'bytes' => 25 * 1024 * 1024, 'segments' => 1_500],
    ];

    public function __construct(
        private readonly TranscriptExporter $exporter,
        private readonly ScreenStore $screens,
        private readonly ChunkedUploadService $uploads,
        private readonly SettingsRepository $settings,
        private readonly AiExportPdf $pdf,
    ) {}

    /** `Acme kickoff 2026-10-24 (for AI).zip`. */
    public static function filename(CaptureSession $session, string $format): string
    {
        $extension = $format === 'ai_pdf' ? 'pdf' : 'zip';

        return (string) preg_replace('/\.'.$extension.'$/', ' (for AI).'.$extension, TranscriptExporter::filename($session, $extension));
    }

    public static function mime(string $format): string
    {
        return $format === 'ai_pdf' ? 'application/pdf' : 'application/zip';
    }

    /** True when the recording is past the size made while the app waits (SYNC_LIMITS). */
    public static function large(Transcript $transcript, string $format): bool
    {
        $limits = self::SYNC_LIMITS[$format] ?? self::SYNC_LIMITS['ai_pdf'];
        $screens = ScreenStore::ordered($transcript->capture_session_id);

        return count($transcript->segments ?? []) > $limits['segments']
            || (clone $screens)->count() > $limits['screens']
            || (int) (clone $screens)->sum('bytes') > $limits['bytes'];
    }

    /**
     * Writes the package of [$transcript] (its recording's final transcript, finished), its time in [$zone], else the
     * asking person's (requestTimezone): an export made on the queue passes its person's.
     *
     * @return array{path: string, name: string, mime: string}
     */
    public function build(Transcript $transcript, string $format, ?string $zone = null): array
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new RuntimeException("Unknown export format {$format}.");
        }
        $session = $transcript->captureSession;
        $package = $this->package($session, $transcript, $zone);
        $path = $this->uploads->tempPath('ai-export');
        try {
            match ($format) {
                'ai_pdf' => $this->pdf->write($path, $package, $session->user_id),
                default => $this->writeZip($path, $package),
            };
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return ['path' => $path, 'name' => self::filename($session, $format), 'mime' => self::mime($format)];
    }

    /**
     * Everything both formats show: the facts, the lines (ids from 1 in time order, with their word times), the screens
     * (numbered as the apps number them) and the reading order.
     *
     * @return array{session: CaptureSession, title: string, hours: bool, facts: array<string, string>, note: string|null, recording: array<string, mixed>, segments: list<array<string, mixed>>, screens: list<array<string, mixed>>, items: list<array<string, mixed>>}
     */
    public function package(CaptureSession $session, Transcript $transcript, ?string $zone = null): array
    {
        $transcript->setRelation('captureSession', $session);
        $lines = $this->exporter->lines($transcript, $session);
        usort($lines, fn (array $a, array $b): int => $a['start_ms'] <=> $b['start_ms']);
        $raw = $transcript->segments ?? [];
        $segments = [];
        foreach ($lines as $i => $line) {
            $segments[] = [
                'id' => $i + 1,
                'start_ms' => $line['start_ms'],
                'end_ms' => max($line['start_ms'], $line['end_ms']),
                'speaker' => $line['speaker'],
                'text' => $line['text'],
                // A line that came in Hindi letters goes without them: what is said around a screen is then all of it, with its marks.
                'words' => HindiLines::isUnsure((array) ($raw[$line['index']] ?? [])) ? null : ($raw[$line['index']]['words'] ?? null),
            ];
        }
        $models = ScreenStore::ordered($session->id)->get()->values();
        $count = $models->count();
        // One time format for the whole export: hh:mm:ss everywhere when the recording is an hour or longer.
        $hours = AiTimeline::hours(max((int) $session->duration_ms, (int) $models->max('at_ms'),
            ...array_map(fn (array $s): int => (int) $s['end_ms'], $segments ?: [['end_ms' => 0]])));
        $screens = $models->map(fn (Screen $s, int $i): array => [
            'n' => $i + 1,
            'at_ms' => $s->at_ms,
            'file' => AiTimeline::fileName($i + 1, $count, $s->at_ms, $s->extension(), $hours),
            'app' => self::optional($s->getAttribute('app')),
            'window_title' => self::optional($s->getAttribute('window_title')),
            'ocr_text' => AiTimeline::ocr($s->ocr_text),
            'description' => self::optional($s->description),
            'model' => $s,
        ])->all();
        $speakers = array_values(array_unique(array_filter(array_map(fn (array $l): string => trim($l['speaker']), $lines))));
        $markers = UnsureMarkers::settings($this->settings);
        $note = $markers['note'] && $markers['style'] !== 'off' && array_filter($lines, fn (array $l): bool => UnsureMarkers::hasMarkers($l['text'])) !== []
            ? UnsureMarkers::note($markers['style']) : null;

        return [
            'session' => $session,
            'title' => $session->outsideTitle(),
            'hours' => $hours,
            'facts' => array_filter([
                'Date' => $session->started_at->copy()->setTimezone($zone ?? $this->settings->requestTimezone())->format('j M Y, H:i T'),
                'Length' => $session->duration_ms ? AiTimeline::clock($session->duration_ms, $hours) : '',
                'Speakers' => implode(', ', $speakers),
                'Language' => (string) $transcript->language,
                'Screens' => (string) $count,
            ], fn (string $v): bool => $v !== ''),
            'note' => $note,
            'recording' => [
                'id' => $session->id,
                'title' => $session->outsideTitle(),
                'started_at' => $session->started_at->toAtomString(),
                'duration_ms' => $session->duration_ms,
                'language' => $transcript->language,
            ],
            'segments' => $segments,
            'screens' => $screens,
            'items' => AiTimeline::interleave($segments, $screens),
        ];
    }

    /** @param  array<string, mixed>  $package */
    public static function readme(array $package): string
    {
        $count = count($package['screens']);
        $hours = (bool) $package['hours'];
        $clock = $hours ? 'hh:mm:ss' : 'mm:ss';
        $lines = [
            '# For AI: '.self::plain($package['title']),
            '',
            'This package is a recording\'s transcript with the screenshots ("screens") taken while it was recorded.',
            '',
            '- Read transcript.md first: every line is **['.$clock.'] Speaker:** text, in time order.',
            '- Times are '.$clock.' from the start of the recording, rounded down to the second.',
            '- Each screen sits in the transcript at the moment it was taken, as ![Screen N at '.$clock.'](screens/…), with the text read on it under it ("Text on screen").',
            '- A screen taken while someone was speaking comes right after that line.',
            '- manifest.json has the same in exact milliseconds: each line\'s start and end, each screen\'s moment, the lines before and after it, the line it was taken during, and what was said 10 seconds either side of it.',
            '- screens/ holds the original pictures, named by number and time ('.($hours
                ? '003_00h04m12s.png is screen 3, taken at 00:04:12).'
                : '003_04m12s.png is screen 3, taken at 04:12).'),
            '- transcript.txt is the same as plain text.',
            $count > 0
                ? '- This recording has '.$count.($count === 1 ? ' screen.' : ' screens.')
                : '- This recording has no screens: the package is the transcript only.',
        ];
        if ($package['note'] !== null) {
            $lines[] = '- '.$package['note'];
        }

        return implode("\n", $lines)."\n";
    }

    /** @param  array<string, mixed>  $package */
    public static function markdown(array $package): string
    {
        $md = '# '.TranscriptExporter::mdEscape($package['title'])."\n\n";
        foreach ($package['facts'] as $name => $value) {
            $md .= '- **'.$name.':** '.TranscriptExporter::mdEscape($value)."\n";
        }
        if ($package['note'] !== null) {
            $md .= "\n> ".TranscriptExporter::mdEscape($package['note'])."\n";
        }
        $md .= "\n---\n\n";
        foreach ($package['items'] as $item) {
            if ($item['type'] === 'segment') {
                $s = $item['segment'];
                $speaker = trim($s['speaker']);
                $who = $speaker !== '' ? ' '.AiTimeline::isolate(TranscriptExporter::mdEscape($speaker)).':' : '';
                $md .= self::ltr($speaker.$s['text']).'**['.AiTimeline::clock($s['start_ms'], $package['hours']).']'.$who.'** '
                    .AiTimeline::isolate(TranscriptExporter::mdEscape($s['text']))."\n\n";

                continue;
            }
            $screen = $item['screen'];
            $caption = AiTimeline::caption($screen['n'], $screen['at_ms'], $screen['app'], $screen['window_title'], $package['hours']);
            $md .= ($screen['missing'] ?? false)
                ? '**'.TranscriptExporter::mdEscape($caption).'** (the picture is no longer stored)'."\n"
                : '!['.str_replace(['\\', '[', ']'], ['\\\\', '\\[', '\\]'], $caption).']('.$screen['file'].')'."\n";
            if ($screen['ocr_text'] !== null) {
                $quoted = explode("\n", TranscriptExporter::mdEscape($screen['ocr_text']));
                $md .= "\n> Text on screen: ".implode("\n> ", $quoted)."\n";
            }
            $md .= "\n";
        }

        return rtrim($md)."\n";
    }

    /** @param  array<string, mixed>  $package */
    public static function text(array $package): string
    {
        $out = [$package['title']];
        foreach ($package['facts'] as $name => $value) {
            $out[] = $name.': '.$value;
        }
        if ($package['note'] !== null) {
            $out[] = $package['note'];
        }
        $out[] = '';
        foreach ($package['items'] as $item) {
            if ($item['type'] === 'segment') {
                $s = $item['segment'];
                $speaker = trim($s['speaker']);
                $out[] = self::ltr($speaker.$s['text']).'['.AiTimeline::clock($s['start_ms'], $package['hours']).'] '
                    .($speaker !== '' ? AiTimeline::isolate($speaker).': ' : '').AiTimeline::isolate($s['text']);

                continue;
            }
            $screen = $item['screen'];
            $out[] = '['.AiTimeline::caption($screen['n'], $screen['at_ms'], $screen['app'], $screen['window_title'], $package['hours']).'] '
                .(($screen['missing'] ?? false) ? '(the picture is no longer stored)' : $screen['file']);
            if ($screen['ocr_text'] !== null) {
                $out[] = '    Text on screen: '.str_replace("\n", "\n    ", $screen['ocr_text']);
            }
        }

        return implode("\n", $out)."\n";
    }

    /** @param  array<string, mixed>  $package */
    public static function manifest(array $package): string
    {
        $screens = [];
        foreach ($package['items'] as $item) {
            if ($item['type'] !== 'screen') {
                continue;
            }
            $s = $item['screen'];
            $screens[] = [
                'n' => $s['n'],
                'file' => ($s['missing'] ?? false) ? null : $s['file'],
                'at_ms' => $s['at_ms'],
                'app' => $s['app'],
                'window_title' => $s['window_title'],
                'ocr_text' => $s['ocr_text'],
                'description' => $s['description'],
                'segment_before' => $item['segment_before'],
                'segment_after' => $item['segment_after'],
                'during_segment' => $item['during_segment'],
                'said_around' => AiTimeline::saidAround($s['at_ms'], $package['segments']),
            ];
        }

        return json_encode([
            'recording' => $package['recording'],
            'segments' => array_map(fn (array $s): array => [
                'id' => $s['id'], 'start_ms' => $s['start_ms'], 'end_ms' => $s['end_ms'], 'speaker' => $s['speaker'], 'text' => $s['text'],
            ], $package['segments']),
            'screens' => $screens,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /** @param  array<string, mixed>  $package */
    private function writeZip(string $path, array $package): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the zip file.');
        }
        // Pictures are added from temp files, which the zip reads only when it closes: it is closed and opened again after
        // every ZIP_BATCH of them, and they are deleted then, so a recording's 400 screens are never all on disk at once.
        $temp = [];
        try {
            foreach ($package['items'] as $i => $item) {
                if ($item['type'] !== 'screen') {
                    continue;
                }
                if (count($temp) >= self::ZIP_BATCH) {
                    $zip = $this->reopen($zip, $path, $temp);
                    $temp = [];
                }
                $file = $this->uploads->tempPath('ai-export-screen');
                $temp[] = $file;
                if ($this->screens->pictureToFile($item['screen']['model'], $file) === null) {
                    $package['items'][$i]['screen']['missing'] = true;

                    continue;
                }
                $zip->addFile($file, $item['screen']['file']);
                // Pictures are already compressed.
                $zip->setCompressionName($item['screen']['file'], ZipArchive::CM_STORE);
            }
            $zip->addFromString('README.md', self::readme($package));
            $zip->addFromString('transcript.md', self::markdown($package));
            $zip->addFromString('transcript.txt', self::text($package));
            $zip->addFromString('manifest.json', self::manifest($package));
            if (! $zip->close()) {
                throw new RuntimeException('Could not write the zip file.');
            }
        } finally {
            foreach ($temp as $file) {
                @unlink($file);
            }
        }
    }

    /**
     * Closes [$zip] (it reads its batch of pictures then), deletes those temp files and opens it again to add more.
     *
     * @param  list<string>  $temp
     */
    private function reopen(ZipArchive $zip, string $path, array $temp): ZipArchive
    {
        if (! $zip->close()) {
            throw new RuntimeException('Could not write the zip file.');
        }
        foreach ($temp as $file) {
            @unlink($file);
        }
        $again = new ZipArchive;
        if ($again->open($path, ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Could not open the zip file again.');
        }

        return $again;
    }

    private static function optional(mixed $value): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? null : $value;
    }

    /**
     * A left-to-right mark to start a line that has right-to-left words, so the line itself stays left to right (its
     * time and speaker first) wherever it is shown; nothing for other lines.
     */
    private static function ltr(string $text): string
    {
        return AiTimeline::hasRtl($text) ? AiTimeline::LRM : '';
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
