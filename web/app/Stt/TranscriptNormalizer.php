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

    /** An echo starts at most this far from when its words were said in the line kept. */
    public const ECHO_START_MS = 1500;

    /** Slack on two lines' spans overlapping. */
    public const ECHO_SPAN_SLACK_MS = 500;

    /**
     * With each word's own time, an echo further into the line kept starts and ends at most this far from the words it
     * shares: a real echo is a few hundred ms behind all the way through, a read-back starts after the phrase.
     */
    public const ECHO_WORD_MS = 600;

    /** Lines with fewer words ("yes", "thank you") are said by both people too often to be judged: always kept. */
    private const ECHO_MIN_WORDS = 3;

    /** Nor are lines shorter than this many characters. */
    private const ECHO_MIN_CHARS = 8;

    /** The microphone is where a line was said only when it was this many times louder than system audio over it. */
    private const MIC_LOUDER_BY = 2.0;

    /**
     * Words compared at most per line (the comparison grows with the product of the lengths): a longer line is never
     * dropped as an echo, and only this many of the other line's first words are compared with it.
     */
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
                $tooLong = ($last->endMs - $current[0]->startMs) >= $softMaxMs && preg_match('/[.!?…۔؟]$/u', $last->text) === 1;
                $isSilent = $word->startMs - $last->endMs >= $gapMs;
                if ($isSilent || $tooLong) {
                    $segments[] = self::makeSegment($current, $channel, $speaker, ! $isSilent && preg_match('/[۔؟]$/u', $last->text) === 1);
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
    private static function makeSegment(array $words, int $channel, string $speaker, bool $goesOn = false): Segment
    {
        $text = trim((string) preg_replace('/\s+([,.!?;:…])/u', '$1', implode(' ', array_map(fn (Word $w) => $w->text, $words))));

        return new Segment($channel, $speaker, $words[0]->startMs, $words[count($words) - 1]->endMs, $text, $words, goesOn: $goesOn);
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
     * Cross-channel echoes, the same rule as the desktop app's (services/madad-ear, echo.rs). On a call through the
     * computer's speakers the microphone hears the other person too, so one sentence can come back as "Me" as well as
     * "Client"; the other way round, the other person's speaker can play your voice back into their call.
     *
     * A line goes only when all of these hold, else both are kept:
     * - it is on the other channel from a line heard at the same moment: their spans overlap (half a second of slack),
     *   and it starts at most a second and a half from the line kept and before the line kept ends. Only when `$levels` knows every level over both
     *   lines may it be the end of the line kept ([heardTogether]), or with each word's time, start and end within
     *   [ECHO_WORD_MS] of the words it shares: the microphone can catch only the end of a long sentence. Without levels
     *   your own read-back of a phrase looks the same, and is kept;
     * - the side kept is the one both lines were louder on, from `$levels` (each channel's level over a line: the
     *   microphone's, then system audio's, RMS 0-1, null when not known). Each louder on its own side: two people
     *   spoke. Without levels system audio's line is kept, as before;
     * - the line kept covers it ([coverage]): one unbroken run of its words, with at most a fifth of its words besides
     *   (`$threshold` percent). A line that also holds your own reply, or that matches only scattered words, stays.
     *
     * A long line is cut at an Urdu or Arabic full stop ([segmentWords]), and an echo often lacks one of them: then the two
     * sides are cut at different places, and no line covers another. So they are judged as they were said first ([uncut]), but
     * then a line goes only when the other side said its words at that very moment ([saidMeanwhile]): your own reply behind an
     * echo stays, and so does your read-back.
     *
     * @param  list<Segment>  $segments
     * @param  (callable(Segment): array{0: float|null, 1: float|null})|null  $levels
     * @return list<Segment>
     */
    public static function dedupeBleed(array $segments, float $threshold = self::ECHO_MIN_COVER, ?callable $levels = null): array
    {
        [$passages, $linesOf] = self::uncut($segments);
        $gone = [];
        foreach (self::echoes($passages, $threshold, $levels) as $passage => $keep) {
            $isUncut = count($linesOf[$passage]) + count($linesOf[$keep]) > 2;
            foreach ($linesOf[$passage] as $line) {
                if (! $isUncut || self::saidMeanwhile($segments[$line], $passages[$keep], $threshold)) {
                    $gone[$line] = true;
                }
            }
        }
        $gone += self::echoes(array_diff_key($segments, $gone), $threshold, $levels);

        return array_values(array_diff_key($segments, $gone));
    }

    /**
     * The lines that are echoes of another one: the key of each, with the key of the line that is kept.
     *
     * @param  array<int, Segment>  $segments
     * @param  (callable(Segment): array{0: float|null, 1: float|null})|null  $levels
     * @return array<int, int>
     */
    private static function echoes(array $segments, float $threshold, ?callable $levels): array
    {
        $dropped = [];
        foreach (self::nearbyPairs($segments) as [$i, $j]) {
            if (isset($dropped[$i]) || isset($dropped[$j])) {
                continue;
            }
            [$mine, $theirs] = [$segments[$i], $segments[$j]];
            if (! self::sameMoment($mine, $theirs)) {
                continue;
            }
            $over = $levels === null ? null : [$levels($mine), $levels($theirs)];
            $side = $over === null ? 2 : self::keptSide(...$over);
            if ($side === null) {
                continue;
            }
            [$keep, $drop] = $side === 1 ? [$i, $j] : [$j, $i];
            [$cover, $runs, $total] = self::matched($segments[$drop]->text, $segments[$keep]->text);
            $known = $over !== null && ! in_array(null, [...$over[0], ...$over[1]], true);
            if ($cover * 100 >= $threshold && self::heardTogether($segments[$drop], $segments[$keep], $runs, $total, $known)) {
                $dropped[$drop] = $keep;
            }
        }

        return $dropped;
    }

    /**
     * Each side's lines as they were said, before a long one was cut at an Urdu or Arabic full stop, and the keys of the lines
     * in each. What is too long to be compared in one piece ([ECHO_MAX_WORDS]) stays as it is cut.
     *
     * @param  array<int, Segment>  $segments
     * @return array{0: list<Segment>, 1: list<non-empty-list<int>>}
     */
    private static function uncut(array $segments): array
    {
        uasort($segments, fn (Segment $a, Segment $b): int => $a->startMs <=> $b->startMs);
        [$said, $open] = [[], []];
        foreach ($segments as $k => $line) {
            $side = $line->channel.' '.$line->speaker;
            $n = $open[$side] ?? count($said);
            $said[$n][] = $k;
            $open[$side] = $line->goesOn ? $n : null;
        }
        [$passages, $linesOf] = [[], []];
        foreach ($said as $keys) {
            $lines = array_map(fn (int $k): Segment => $segments[$k], $keys);
            $text = implode(' ', array_column($lines, 'text'));
            if (count($keys) > 1 && count(self::echoWords($text)) <= self::ECHO_MAX_WORDS) {
                $passages[] = new Segment($lines[0]->channel, $lines[0]->speaker, $lines[0]->startMs, end($lines)->endMs, $text, array_merge(...array_column($lines, 'words')));
                $linesOf[] = $keys;

                continue;
            }
            foreach ($keys as $n => $k) {
                [$passages[], $linesOf[]] = [$lines[$n], [$k]];
            }
        }

        return [$passages, $linesOf];
    }

    /** Whether `$line` is among the words of `$said`, and began when they did there: a read-back begins later. */
    private static function saidMeanwhile(Segment $line, Segment $said, float $threshold): bool
    {
        [$cover, $runs, $total] = self::matched($line->text, $said->text);
        $slack = self::wordTimes($said, $total) === null ? self::ECHO_START_MS : self::ECHO_WORD_MS;

        return $cover * 100 >= $threshold
            && array_filter($runs, fn (array $run): bool => abs($line->startMs - self::saidAt($said, $run[0], $total)) <= $slack) !== [];
    }

    /**
     * The pairs of lines that could be one sentence heard twice: each microphone line (by its key in `$segments`) with
     * each system audio line heard at the same moment ([sameMoment]), in the order given, then by start. System audio's
     * lines are sorted once and searched from the longest one's length back, so a long call costs about one pair per
     * nearby line, not n squared.
     *
     * @param  array<int, Segment>  $segments  in any order
     * @return list<array{0: int, 1: int}> microphone line, system audio line
     */
    public static function nearbyPairs(array $segments): array
    {
        $theirLines = array_keys(array_filter($segments, fn (Segment $s): bool => $s->channel === 2));
        usort($theirLines, fn (int $a, int $b): int => [$segments[$a]->startMs, $a] <=> [$segments[$b]->startMs, $b]);
        $starts = array_map(fn (int $k): int => $segments[$k]->startMs, $theirLines);
        $longest = max([0, ...array_map(fn (int $k): int => $segments[$k]->endMs - $segments[$k]->startMs, $theirLines)]);

        $pairs = [];
        foreach ($segments as $i => $mine) {
            if ($mine->channel !== 1) {
                continue;
            }
            for ($n = self::firstAtOrAfter($starts, $mine->startMs - $longest - self::ECHO_SPAN_SLACK_MS); $n < count($theirLines); $n++) {
                if ($starts[$n] > $mine->endMs + self::ECHO_SPAN_SLACK_MS) {
                    break;
                }
                if (self::sameMoment($mine, $segments[$theirLines[$n]])) {
                    $pairs[] = [$i, $theirLines[$n]];
                }
            }
        }

        return $pairs;
    }

    /**
     * The first position in `$starts` (sorted) holding a value of at least `$from`; the count when there is none.
     *
     * @param  list<int>  $starts
     */
    private static function firstAtOrAfter(array $starts, int $from): int
    {
        [$low, $high] = [0, count($starts)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($starts[$middle] < $from) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /** Whether two lines were heard at the same moment: their spans overlap. Where their words meet is [saidAt]'s. */
    public static function sameMoment(Segment $a, Segment $b): bool
    {
        return $a->startMs <= $b->endMs + self::ECHO_SPAN_SLACK_MS && $b->startMs <= $a->endMs + self::ECHO_SPAN_SLACK_MS;
    }

    /**
     * When (ms) the word `$at` of `$total` ([matched]) was said in `$line`: its own time when the line's words carry
     * one each, else its words spread evenly over its span (as the desktop app has it, whose engines give a line's
     * times only).
     */
    public static function saidAt(Segment $line, int $at, int $total): int
    {
        $times = self::wordTimes($line, $total);
        if ($times !== null && isset($times[$at])) {
            return $times[$at][0];
        }

        return $total === 0 ? $line->startMs : $line->startMs + intdiv(($line->endMs - $line->startMs) * $at, $total);
    }

    /**
     * Each of `$line`'s `$total` words ([echoWords]) with its start and end (ms), when its words carry times that line
     * up with them; null when not.
     *
     * @return list<array{0: int, 1: int}>|null
     */
    private static function wordTimes(Segment $line, int $total): ?array
    {
        $times = [];
        foreach ($line->words as $word) {
            foreach (self::echoWords($word->text) as $_) {
                $times[] = [$word->startMs, $word->endMs];
            }
        }

        return $times !== [] && count($times) === $total ? $times : null;
    }

    /**
     * Whether `$drop` was heard as the words it shares with `$keep` (`$runs` of [matched], first and last word of
     * `$total`): it starts before `$keep` ends, and within [ECHO_START_MS] of its start. When every level is `$known`, with each word's time it
     * starts and ends within [ECHO_WORD_MS] of the words of a run; without, it may be the end of `$keep` instead (the
     * run takes its last word or the one before, it starts within [ECHO_START_MS] of when the run was said and ends
     * within that of `$keep`'s end). A phrase from the middle of a line is never dropped by an even spread of its words:
     * your own read-back of it looks the same.
     *
     * @param  list<array{0: int, 1: int}>  $runs
     */
    private static function heardTogether(Segment $drop, Segment $keep, array $runs, int $total, bool $known): bool
    {
        // An echo starts before the line it echoes ends; a confirmation ("five thousand dollars") starts after. Only
        // with a length on both (as the desktop's timed()): an engine can give a line no end (Gemini without end_s).
        $timed = $drop->endMs > $drop->startMs && $keep->endMs > $keep->startMs;
        if ($timed && $drop->startMs >= $keep->endMs) {
            return false;
        }
        if (! $known) {
            return abs($drop->startMs - $keep->startMs) <= self::ECHO_START_MS;
        }
        $times = self::wordTimes($keep, $total);
        foreach ($runs as [$first, $last]) {
            $together = $times !== null
                ? abs($drop->startMs - $times[$first][0]) <= self::ECHO_WORD_MS && abs($drop->endMs - $times[$last][1]) <= self::ECHO_WORD_MS
                : ($first === 0 && abs($drop->startMs - $keep->startMs) <= self::ECHO_START_MS)
                    || ($last + 2 >= $total && abs($drop->startMs - self::saidAt($keep, $first, $total)) <= self::ECHO_START_MS
                        && abs($drop->endMs - $keep->endMs) <= self::ECHO_START_MS);
            if ($together) {
                return true;
            }
        }

        return false;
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
     * heard differently or missed. 0 for a line too short to judge, or too long ([ECHO_MAX_WORDS]): what it holds
     * past the words compared could be your own reply.
     */
    public static function coverage(string $dropped, string $kept): float
    {
        return self::matched($dropped, $kept)[0];
    }

    /**
     * [coverage], the words of `$kept` (counted from 0: first, last) where each best run it shares with `$dropped`
     * lies, and how many words `$kept` has.
     *
     * @return array{0: float, 1: list<array{0: int, 1: int}>, 2: int}
     */
    public static function matched(string $dropped, string $kept): array
    {
        $d = self::echoWords($dropped);
        $all = self::echoWords($kept);
        if (count($d) < self::ECHO_MIN_WORDS || count($d) > self::ECHO_MAX_WORDS || mb_strlen(implode(' ', $d)) < self::ECHO_MIN_CHARS) {
            return [0.0, [], count($all)];
        }
        $k = array_slice($all, 0, self::ECHO_MAX_WORDS);
        // Each word split into its letters once, not once per comparison.
        $letters = fn (string $w): array => [$w, mb_str_split($w)];
        [$score, $runs] = self::bestRun(array_map($letters, $d), array_map($letters, $k));

        return [(float) $score / (2 * count($d)), $runs, count($all)];
    }

    /**
     * Lowercase words of letters and digits: what two transcriptions of one sentence share. Combining marks stay in
     * their word (\p{M}); the desktop's Rust splits at marks that are not Alphabetic, such as the virama of Indic
     * scripts, so a word holding one can be counted as two there and one here.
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
     * again. Scattered words never add up: each gap between them costs as much as a word gives. With the score, where in
     * `$b` each run with that score lies (first and last word).
     *
     * @param  list<array{0: string, 1: list<string>}>  $a  each word and its letters
     * @param  list<array{0: string, 1: list<string>}>  $b
     * @return array{0: int, 1: list<array{0: int, 1: int}>}
     */
    private static function bestRun(array $a, array $b): array
    {
        $best = [0, []];
        $row = array_fill(0, count($b) + 1, 0);
        // Where in `$b` the run ending at each cell started.
        $from = array_fill(0, count($b) + 1, 0);
        foreach ($a as $wa) {
            [$diagonal, $diagonalFrom] = [0, 0];
            foreach ($b as $j => $wb) {
                [$above, $aboveFrom] = [$row[$j + 1], $from[$j + 1]];
                $step = self::sameWord($wa, $wb) ? 2 : 0;
                $cell = [0, $j];
                foreach ([[$diagonal + $step, $diagonal === 0 ? $j : $diagonalFrom], [$above - 2, $aboveFrom], [$row[$j] - 2, $from[$j]]] as $candidate) {
                    if ($candidate[0] > $cell[0]) {
                        $cell = $candidate;
                    }
                }
                [$row[$j + 1], $from[$j + 1]] = $cell;
                if ($cell[0] > $best[0]) {
                    $best = [$cell[0], [[$cell[1], $j]]];
                } elseif ($cell[0] === $best[0] && $cell[0] > 0 && ! in_array($cell[1], array_column($best[1], 0), true)) {
                    $best[1][] = [$cell[1], $j];
                }
                [$diagonal, $diagonalFrom] = [$above, $aboveFrom];
            }
        }

        return $best;
    }

    /**
     * One word written the same, or (four letters or more) one letter apart: an engine's spelling on the quieter side.
     *
     * @param  array{0: string, 1: list<string>}  $a  the word and its letters
     * @param  array{0: string, 1: list<string>}  $b
     */
    private static function sameWord(array $a, array $b): bool
    {
        if ($a[0] === $b[0]) {
            return true;
        }
        [, $ca] = $a;
        [, $cb] = $b;

        return min(count($ca), count($cb)) >= 4 && abs(count($ca) - count($cb)) <= 1 && self::oneEditApart($ca, $cb);
    }

    /**
     * Whether two different words are one letter apart (one changed, added or left out): Levenshtein distance 1, in
     * one pass over the letters.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function oneEditApart(array $a, array $b): bool
    {
        if (count($a) < count($b)) {
            [$a, $b] = [$b, $a];
        }
        $skip = count($a) > count($b); // a letter left out of the shorter one, else one changed
        [$i, $j, $edits] = [0, 0, 0];
        while ($i < count($a) && $j < count($b)) {
            if ($a[$i] === $b[$j]) {
                $i++;
                $j++;

                continue;
            }
            if (++$edits > 1) {
                return false;
            }
            $i++;
            $j += $skip ? 0 : 1;
        }

        return $edits + (count($a) - $i) + (count($b) - $j) <= 1;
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
