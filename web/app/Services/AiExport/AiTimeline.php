<?php

declare(strict_types=1);

namespace App\Services\AiExport;

use App\Services\TranscriptExporter;

/**
 * Which screen goes with which moment of the speech (AIX-01, docs/API.md "For AI, with screens"), pure so it is tested
 * on its own. Every time is an integer ms from the start of the recording as recorded (pauses left out): the clock of
 * both a transcript segment's start_ms/end_ms and a screen's at_ms, so nothing is converted or guessed.
 *
 * - A screen goes right before the first line that starts after its moment: a screen taken while a line is being said
 *   comes after that line (`during_segment`), one taken before the first word comes first, one after the last word
 *   comes last.
 * - A line is being said from its start_ms up to, not including, its end_ms. When lines overlap (two people at once)
 *   `during_segment` is the one that started last.
 * - Lines that start together, and screens taken at the same moment, keep the order they are given in.
 *
 * One export has one time format: mm:ss for a recording under an hour, hh:mm:ss on every line, screen and file name of a
 * recording an hour or longer (`hours`).
 */
final class AiTimeline
{
    /** `said_around`: what was said this long before and after a screen. */
    public const SAID_AROUND_MS = 10_000;

    /** The text read on a screen is cut to about this many characters. */
    public const OCR_CHARS = 1500;

    /** Unicode's left-to-right mark, and the right-to-left, first-strong and closing isolates. */
    public const LRM = "\u{200E}";

    public const RLI = "\u{2067}";

    public const FSI = "\u{2068}";

    public const PDI = "\u{2069}";

    private const RTL_LETTERS = '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}]/u';

    /**
     * The lines and screens in reading order.
     *
     * @param  list<array{id: int, start_ms: int, end_ms: int}&array<string, mixed>>  $segments
     * @param  list<array{n: int, at_ms: int}&array<string, mixed>>  $screens
     * @return list<array{type: 'segment', segment: array<string, mixed>}|array{type: 'screen', screen: array<string, mixed>, segment_before: int|null, segment_after: int|null, during_segment: int|null}>
     */
    public static function interleave(array $segments, array $screens): array
    {
        // usort is stable (PHP 8): equal times keep the order they came in.
        usort($segments, fn (array $a, array $b): int => (int) $a['start_ms'] <=> (int) $b['start_ms']);
        usort($screens, fn (array $a, array $b): int => (int) $a['at_ms'] <=> (int) $b['at_ms']);
        $out = [];
        $said = 0; // how many lines are already placed
        $count = count($segments);
        foreach ($screens as $screen) {
            $at = (int) $screen['at_ms'];
            while ($said < $count && (int) $segments[$said]['start_ms'] <= $at) {
                $out[] = ['type' => 'segment', 'segment' => $segments[$said]];
                $said++;
            }
            $during = null;
            for ($i = $said - 1; $i >= 0; $i--) {
                if ((int) $segments[$i]['start_ms'] <= $at && $at < (int) $segments[$i]['end_ms']) {
                    $during = (int) $segments[$i]['id'];
                    break;
                }
            }
            $out[] = [
                'type' => 'screen',
                'screen' => $screen,
                'segment_before' => $said > 0 ? (int) $segments[$said - 1]['id'] : null,
                'segment_after' => $said < $count ? (int) $segments[$said]['id'] : null,
                'during_segment' => $during,
            ];
        }
        for (; $said < $count; $said++) {
            $out[] = ['type' => 'segment', 'segment' => $segments[$said]];
        }

        return $out;
    }

    /** True when a recording this long has its times as hh:mm:ss: an hour or longer. */
    public static function hours(int $lengthMs): bool
    {
        return $lengthMs >= 3_600_000;
    }

    /** `04:12`, or `00:04:12` in an export with hours (and from an hour on in any case); rounded down to the second. */
    public static function clock(int $ms, bool $hours = false): string
    {
        [$h, $m, $s] = self::parts($ms);

        return $hours || $h > 0 ? sprintf('%02d:%02d:%02d', $h, $m, $s) : sprintf('%02d:%02d', $m, $s);
    }

    /**
     * `screens/003_04m12s.png`, `screens/003_00h04m12s.png` with hours: the screen's number (three digits, more when the
     * last number needs them) and its moment, in the picture's own format.
     */
    public static function fileName(int $number, int $count, int $atMs, string $extension, bool $hours = false): string
    {
        [$h, $m, $s] = self::parts($atMs);
        $time = $hours || $h > 0 ? sprintf('%02dh%02dm%02ds', $h, $m, $s) : sprintf('%02dm%02ds', $m, $s);

        return sprintf('screens/%0'.max(3, strlen((string) $count)).'d_%s.%s', $number, $time, $extension);
    }

    /** `Screen 3 at 04:12. App: Chrome. Window: "Invoice #42"`, without the parts that are not known. */
    public static function caption(int $number, int $atMs, ?string $app, ?string $window, bool $hours = false): string
    {
        $app = self::oneLine($app);
        $window = self::oneLine($window);

        return 'Screen '.$number.' at '.self::clock($atMs, $hours)
            .($app !== '' ? '. App: '.$app : '')
            .($window !== '' ? '. Window: "'.$window.'"' : '');
    }

    /** The text read on a screen, trimmed, at most two line breaks in a row, cut at a word to about 1500 characters; null when there is none. */
    public static function ocr(?string $text): ?string
    {
        $text = trim((string) preg_replace(["/\r\n?/", "/[ \t]+\n/", "/\n{3,}/"], ["\n", "\n", "\n\n"], (string) $text));
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) <= self::OCR_CHARS) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::OCR_CHARS - 1);
        $atWord = (string) preg_replace('/\s+\S*$/u', '', $cut);

        return rtrim($atWord !== '' ? $atWord : $cut).'…';
    }

    /**
     * What was said from 10 s before [$atMs] to 10 s after it, as "Speaker: words" lines in time order. A line with word
     * times is cut at its words, unless its text was edited since (its words no longer spell it): then it is whole.
     *
     * @param  list<array{start_ms: int, end_ms: int, speaker: string, text: string, words?: mixed}&array<string, mixed>>  $segments
     */
    public static function saidAround(int $atMs, array $segments): string
    {
        $from = $atMs - self::SAID_AROUND_MS;
        $to = $atMs + self::SAID_AROUND_MS;
        usort($segments, fn (array $a, array $b): int => (int) $a['start_ms'] <=> (int) $b['start_ms']);
        $out = [];
        foreach ($segments as $segment) {
            if ((int) $segment['start_ms'] > $to || (int) $segment['end_ms'] < $from) {
                continue;
            }
            $text = trim((string) $segment['text']);
            $words = self::words($segment['words'] ?? null);
            if ($words !== [] && self::spells($words, $text)) {
                $text = implode(' ', array_map(fn (array $w): string => $w['text'],
                    array_filter($words, fn (array $w): bool => $w['start_ms'] <= $to && $w['end_ms'] >= $from)));
            }
            if ($text === '') {
                continue;
            }
            $speaker = trim((string) $segment['speaker']);
            $out[] = ($speaker !== '' ? $speaker.': ' : '').$text;
        }

        return implode("\n", $out);
    }

    /** True when [$text] has any right-to-left letter (Urdu, Arabic, Hebrew). */
    public static function hasRtl(string $text): bool
    {
        return preg_match(self::RTL_LETTERS, $text) === 1;
    }

    /**
     * [$text] in a bidi isolate when it has right-to-left letters, so it cannot move the time, speaker or colon around
     * it: right to left when mostly right to left, else as its first letters go; unchanged otherwise.
     */
    public static function isolate(string $text): string
    {
        if (! self::hasRtl($text)) {
            return $text;
        }

        return (TranscriptExporter::isRtl($text) ? self::RLI : self::FSI).$text.self::PDI;
    }

    /** @return array{0: int, 1: int, 2: int} hours, minutes, seconds */
    private static function parts(int $ms): array
    {
        $s = intdiv(max(0, $ms), 1000);

        return [intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60];
    }

    private static function oneLine(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }

    /** @return list<array{text: string, start_ms: int, end_ms: int}> */
    private static function words(mixed $words): array
    {
        if (! is_array($words)) {
            return [];
        }
        $out = [];
        foreach ($words as $w) {
            if (is_array($w) && isset($w['start_ms'], $w['end_ms']) && trim((string) ($w['text'] ?? '')) !== '') {
                $out[] = ['text' => trim((string) $w['text']), 'start_ms' => (int) $w['start_ms'], 'end_ms' => (int) $w['end_ms']];
            }
        }

        return $out;
    }

    /**
     * True when the words still spell the line (letters and digits only, any case): it was not edited since.
     *
     * @param  list<array{text: string, start_ms: int, end_ms: int}>  $words
     */
    private static function spells(array $words, string $text): bool
    {
        $fold = fn (string $s): string => mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $s));

        return $fold(implode('', array_column($words, 'text'))) === $fold($text);
    }
}
