<?php

declare(strict_types=1);

namespace App\Stt;

use App\Stt\Data\Segment;
use App\Stt\Data\Word;

/**
 * Provider-neutral helpers that turn word streams into the shared segment shape (docs/API.md "Segment").
 */
final class TranscriptNormalizer
{
    /** Percent of a line the other must cover for it to go as an echo: at most a fifth of its words besides. */
    public const ECHO_MIN_COVER = 80.0;

    /** Echoed lines start at most this far apart. */
    public const ECHO_START_MS = 1500;

    /** Slack on two lines' spans overlapping. */
    public const ECHO_SPAN_SLACK_MS = 500;

    /** Lines with fewer words ("yes", "thank you") are said by both people too often to be judged: always kept. */
    private const ECHO_MIN_WORDS = 3;

    /** Nor are lines shorter than this many characters. */
    private const ECHO_MIN_CHARS = 8;

    /** The microphone is where a line was said only when it was this many times louder than system audio over it. */
    private const MIC_LOUDER_BY = 2.0;

    /** Words compared at most per line (the comparison grows with the product of the lengths). */
    private const ECHO_MAX_WORDS = 80;

    public static function speakerFor(int $channel, int $channelCount): string
    {
        if ($channelCount < 2) {
            return 'Speaker';
        }

        return $channel === 1 ? 'Me' : 'Client';
    }

    /**
     * "Speaker 1", "Speaker 2", … for the speakers an engine told apart on one channel (since 2.1, REC-02), numbered in
     * the order they first speak, whatever the engine calls them (A and B, speaker_0, 1).
     *
     * @param  array<string, int>  $order  the numbers given so far, by the engine's name
     */
    public static function numberedSpeaker(string $engineSpeaker, array &$order): string
    {
        $order[$engineSpeaker] ??= count($order) + 1;

        return 'Speaker '.$order[$engineSpeaker];
    }

    /**
     * One channel's words told apart by speaker (since 2.1, REC-02): each turn (the words in a row of one speaker) is
     * cut into segments as a channel's words are, labelled "Speaker 1", "Speaker 2", … in the order they first speak.
     *
     * @param  list<array{0: string, 1: Word}>  $words  each word with the engine's name for its speaker
     * @return list<Segment>
     */
    public static function segmentTurns(array $words, int $channel = 1): array
    {
        $order = [];
        $segments = [];
        $turn = [];
        $current = null;
        foreach ($words as [$speaker, $word]) {
            if ($current !== null && $speaker !== $current) {
                array_push($segments, ...self::segmentWords($turn, $channel, self::numberedSpeaker($current, $order)));
                $turn = [];
            }
            $current = $speaker;
            $turn[] = $word;
        }
        if ($current !== null) {
            array_push($segments, ...self::segmentWords($turn, $channel, self::numberedSpeaker($current, $order)));
        }

        return $segments;
    }

    /**
     * Groups one channel's words into segments: split on gaps ≥ $gapMs, or after sentence-ending punctuation
     * once a segment is long enough.
     *
     * @param  list<Word>  $words
     * @return list<Segment>
     */
    public static function segmentWords(array $words, int $channel, string $speaker, int $gapMs = 1000, int $softMaxMs = 12000): array
    {
        $segments = [];
        $current = [];
        foreach ($words as $word) {
            if ($current !== []) {
                $last = $current[count($current) - 1];
                $tooLong = ($last->endMs - $current[0]->startMs) >= $softMaxMs && preg_match('/[.!?…]$/u', $last->text) === 1;
                if ($word->startMs - $last->endMs >= $gapMs || $tooLong) {
                    $segments[] = self::makeSegment($current, $channel, $speaker);
                    $current = [];
                }
            }
            $current[] = $word;
        }
        if ($current !== []) {
            $segments[] = self::makeSegment($current, $channel, $speaker);
        }

        return $segments;
    }

    /** @param non-empty-list<Word> $words */
    private static function makeSegment(array $words, int $channel, string $speaker): Segment
    {
        $text = trim((string) preg_replace('/\s+([,.!?;:…])/u', '$1', implode(' ', array_map(fn (Word $w) => $w->text, $words))));

        return new Segment($channel, $speaker, $words[0]->startMs, $words[count($words) - 1]->endMs, $text, $words);
    }

    /**
     * @param  list<Segment>  $segments
     * @return list<Segment>
     */
    public static function sortByStart(array $segments): array
    {
        usort($segments, fn (Segment $a, Segment $b): int => [$a->startMs, $a->channel] <=> [$b->startMs, $b->channel]);

        return $segments;
    }

    /**
     * Cross-channel echoes (PLAN.md D13), the same rule as the desktop app's (stt/echo.rs). On a call through the
     * computer's speakers the microphone hears the other person too, so one sentence can come back as "Me" as well as
     * "Client"; the other way round, the other person's speaker can play your voice back into their call.
     *
     * A line goes only when all of these hold, else both are kept:
     * - it is on the other channel from a line heard at the same moment: their spans overlap (half a second of slack)
     *   and they start at most a second and a half apart;
     * - the side kept is the one both lines were louder on, from `$levels` (each channel's level over a line: the
     *   microphone's, then system audio's, RMS 0-1, null when not known). Each louder on its own side: two people
     *   spoke. Without levels system audio's line is kept, as before;
     * - the line kept covers it ([coverage]): one unbroken run of its words, with at most a fifth of its words besides
     *   (`$threshold` percent). A line that also holds your own reply, or that matches only scattered words, stays.
     *
     * @param  list<Segment>  $segments
     * @param  (callable(Segment): array{0: float|null, 1: float|null})|null  $levels
     * @return list<Segment>
     */
    public static function dedupeBleed(array $segments, float $threshold = self::ECHO_MIN_COVER, ?callable $levels = null): array
    {
        $dropped = [];
        foreach ($segments as $i => $mine) {
            if ($mine->channel !== 1) {
                continue;
            }
            foreach ($segments as $j => $theirs) {
                if ($theirs->channel !== 2 || isset($dropped[$i]) || isset($dropped[$j]) || ! self::sameMoment($mine, $theirs)) {
                    continue;
                }
                $side = $levels === null ? 2 : self::keptSide($levels($mine), $levels($theirs));
                if ($side === null) {
                    continue;
                }
                [$keep, $drop] = $side === 1 ? [$mine, $j] : [$theirs, $i];
                if (self::coverage($segments[$drop]->text, $keep->text) * 100 >= $threshold) {
                    $dropped[$drop] = true;
                }
            }
        }

        return array_values(array_filter($segments, fn (int $k): bool => ! isset($dropped[$k]), ARRAY_FILTER_USE_KEY));
    }

    /** Whether two lines were heard at the same moment: their spans overlap and they start close together. */
    public static function sameMoment(Segment $a, Segment $b): bool
    {
        $overlap = $a->startMs <= $b->endMs + self::ECHO_SPAN_SLACK_MS && $b->startMs <= $a->endMs + self::ECHO_SPAN_SLACK_MS;

        return $overlap && abs($a->startMs - $b->startMs) <= self::ECHO_START_MS;
    }

    /**
     * The channel a sound was made on from each channel's level over it: the microphone (1) when it was
     * [MIC_LOUDER_BY] times louder than system audio, else system audio (2).
     *
     * @param  array{0: float|null, 1: float|null}  $levels  microphone, system audio
     */
    public static function saidOn(array $levels): int
    {
        [$mic, $system] = $levels;
        if ($mic !== null && $mic > 0.0 && ($system === null || $mic >= $system * self::MIC_LOUDER_BY)) {
            return 1;
        }

        return 2;
    }

    /**
     * The side to keep of two lines heard on both channels: the side both point to; null when they point to their own
     * sides (two people spoke) or to each other's.
     *
     * @param  array{0: float|null, 1: float|null}  $first
     * @param  array{0: float|null, 1: float|null}  $second
     */
    public static function keptSide(array $first, array $second): ?int
    {
        $side = self::saidOn($first);

        return $side === self::saidOn($second) ? $side : null;
    }

    /**
     * How much of `$dropped` the line `$kept` covers (0-1): the best unbroken run of shared words over what all of
     * `$dropped`'s words would give. 1 when `$dropped` is `$kept` or a part of it; less for each word not in that run,
     * heard differently or missed. 0 for a line too short to judge.
     */
    public static function coverage(string $dropped, string $kept): float
    {
        $d = array_slice(self::echoWords($dropped), 0, self::ECHO_MAX_WORDS);
        $k = array_slice(self::echoWords($kept), 0, self::ECHO_MAX_WORDS);
        if (count($d) < self::ECHO_MIN_WORDS || mb_strlen(implode(' ', $d)) < self::ECHO_MIN_CHARS) {
            return 0.0;
        }

        return self::bestRun($d, $k) / (2 * count($d));
    }

    /**
     * Lowercase words of letters and digits: what two transcriptions of one sentence share.
     *
     * @return list<string>
     */
    private static function echoWords(string $text): array
    {
        return array_values(array_filter(preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($text)) ?: [], fn (string $w): bool => $w !== ''));
    }

    /**
     * The best score of an unbroken run of words shared by `$a` and `$b` (local alignment): a word heard on both adds
     * 2, one heard differently adds nothing, one missed on either side takes 2, and a run that falls to nothing starts
     * again. Scattered words never add up: each gap between them costs as much as a word gives.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function bestRun(array $a, array $b): int
    {
        $best = 0;
        $row = array_fill(0, count($b) + 1, 0);
        foreach ($a as $wa) {
            $diagonal = 0;
            foreach ($b as $j => $wb) {
                $above = $row[$j + 1];
                $step = self::sameWord($wa, $wb) ? 2 : 0;
                $row[$j + 1] = max(0, $diagonal + $step, $above - 2, $row[$j] - 2);
                $best = max($best, $row[$j + 1]);
                $diagonal = $above;
            }
        }

        return $best;
    }

    /** One word written the same, or (four letters or more) one letter apart: an engine's spelling on the quieter side. */
    private static function sameWord(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $ca = mb_str_split($a);
        $cb = mb_str_split($b);

        return min(count($ca), count($cb)) >= 4 && abs(count($ca) - count($cb)) <= 1 && self::editDistance($ca, $cb) <= 1;
    }

    /**
     * Levenshtein distance over characters.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function editDistance(array $a, array $b): int
    {
        $row = range(0, count($b));
        foreach ($a as $i => $ca) {
            $diagonal = $row[0];
            $row[0] = $i + 1;
            foreach ($b as $j => $cb) {
                $above = $row[$j + 1];
                $row[$j + 1] = min($above + 1, $row[$j] + 1, $diagonal + ($ca === $cb ? 0 : 1));
                $diagonal = $above;
            }
        }

        return $row[count($b)];
    }

    /** @param list<Segment> $segments */
    public static function plainText(array $segments): string
    {
        $lines = [];
        foreach ($segments as $s) {
            $lines[] = $s->speaker.': '.$s->text;
        }

        return implode("\n", $lines);
    }

    public static function secondsToMs(float|int|string|null $seconds): int
    {
        return (int) round(((float) $seconds) * 1000);
    }
}
