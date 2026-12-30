<?php

declare(strict_types=1);

namespace App\Services;

use App\Stt\Data\Word;
use App\Stt\WordAlign;

/**
 * The marks of a line after "find and replace" (TranscriptEditor::replace). The words that a person put there are sure, every other one
 * is as sure as it was before. The words stay what the apps read: the whole line in its order, each word with its time.
 *
 * @phpstan-type Place array{0: int, 1: int}
 * @phpstan-type Heard array{0: int, 1: int, 2: array<string, mixed>}
 * @phpstan-type Written array{0: int, 1: int, 2: list<Place>}
 */
final class ReplacedWords
{
    /** A word that a person wrote, or a rule of theirs: what an engine heard there says nothing about it. No app reads it. */
    public const TYPED = 'typed';

    /**
     * [$line] with the text of [$new], in which [$replace] stands wherever [$pattern] was found.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $new  the line as an edit leaves it, without any mark
     * @param  array<string, mixed>  $meta  of its transcript
     * @return array<string, mixed>
     */
    public static function in(array $line, array $new, string $pattern, string $replace, array $meta): array
    {
        $text = (string) ($line['text'] ?? '');
        $heard = self::heard($line, $text);
        $shown = array_column(self::split((string) $new['text']), 0);
        $places = array_slice(self::places($text, $pattern, $replace), 0, count($shown)); // a very long line is cut (TranscriptEditor::cleanText)
        $stays = self::ofEngine($heard, array_merge(...array_column($places, 2)));
        if (! self::says($text, $stays)) {
            return $new; // a person wrote all of it
        }
        $words = $heard === [] ? [] : self::words($line, $text, $shown, $places, $heard);
        $marks = $words === [] ? [] : ['words' => $words];
        // Whether the line is unsure for its words alone. An engine that scores none (Whisper) is not sure of a line as a whole, and where two
        // engines heard different things altogether no line is sure.
        $isScored = array_any($heard, static fn (array $word): bool => is_numeric($word[2]['confidence'] ?? null) && ! Word::isUncertain($word[2]['confidence']));
        $isForWords = $isScored && (isset($line['raw_text']) || isset($line['check'])) && ($meta['short_check']['unreliable'] ?? null) !== true;
        foreach (['check', DoubleCheck::SECOND_READING] as $key) {
            if (! isset($line[$key])) {
                continue;
            }
            $second = RiyalWords::asMended((string) ($line[$key]['text'] ?? ''), [$line]);
            if (! self::differ($key, $line, (string) $new['text'], $second)) {
                $isForWords = $isForWords || $key === 'check'; // the person wrote what the second engine heard
            } elseif (self::isDisputed($key, $line, (string) $new['text'], $second, $stays)) {
                $marks[$key] = $line[$key];
            }
        }
        $isLeft = self::unsure($words) > 0 || isset($marks['check']) || ! $isForWords;
        // An unsure word that stands nowhere in the text leaves its doubt with the line.
        if ((($line['uncertain'] ?? false) === true && $isLeft) || self::unsure($line['words'] ?? []) > self::unsure(array_column($heard, 2))) {
            $marks['uncertain'] = true;
        }
        $new = [...$new, ...$marks];

        // Also when no word is unsure any more, but the second engine heard another one in what nobody replaced.
        $isInDoubt = isset($marks[DoubleCheck::SECOND_READING]) || ShortNoteCheck::wasToHear($new, $meta);

        return isset($line[DoubleCheck::NOT_HEARD]) && $isInDoubt ? [...$new, DoubleCheck::NOT_HEARD => $line[DoubleCheck::NOT_HEARD]] : $new;
    }

    /**
     * The words of the new text: from where to where each of them stands in the old one, and which letters of it stay there. As many as
     * were found stand for one each, otherwise each of them for all.
     *
     * @return list<Written>
     */
    private static function places(string $text, string $pattern, string $replace): array
    {
        preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE);
        $pieces = [];
        $at = 0;
        foreach ($found[0] as [$match, $from]) {
            if ($match !== $replace) { // otherwise nobody has changed it
                array_push($pieces, [$at, $from, null], [$from, $from + strlen($match), $replace]);
                $at = $from + strlen($match);
            }
        }
        $words = [];
        $isOpen = false; // whether the next letters belong to the last word
        foreach ([...$pieces, [$at, strlen($text), null]] as [$from, $to, $typed]) {
            $said = substr($text, $from, $to - $from);
            $were = self::split($said);
            $are = self::split($typed ?? $said);
            foreach ($are as $i => [, $start]) {
                $place = count($are) === count($were) ? [$from + $were[$i][1], $from + $were[$i][1] + strlen($were[$i][0])] : [$from, $to];
                $word = $isOpen && $start === 0 ? array_pop($words) : [$place[0], $place[1], []];
                $words[] = [$word[0], $place[1], $typed === null ? [...$word[2], $place] : $word[2]];
            }
            $isOpen = ($typed ?? $said) === '' ? $isOpen : preg_match('/\S\z/u', $typed ?? $said) === 1;
        }

        return $words;
    }

    /**
     * The words of [$line], from where to where each of them stands in its text. One that stands nowhere is left out.
     *
     * @param  array<string, mixed>  $line
     * @return list<Heard>
     */
    private static function heard(array $line, string $text): array
    {
        $heard = [];
        $at = 0;
        foreach ((array) ($line['words'] ?? []) as $word) {
            $said = is_array($word) ? trim((string) ($word['text'] ?? '')) : '';
            $from = $said === '' ? false : strpos($text, $said, $at);
            if ($from !== false) {
                $at = $from + strlen($said);
                $heard[] = [$from, $at, $word];
            }
        }

        return $heard;
    }

    /**
     * The words of [$heard] that stand between [$from] and [$to].
     *
     * @param  list<Heard>  $heard
     * @return array<int, Heard>
     */
    private static function over(array $heard, int $from, int $to): array
    {
        return array_filter($heard, static fn (array $word): bool => $word[0] < $to && $word[1] > $from);
    }

    /**
     * Those of [$places] that an engine heard, and no person wrote when something was replaced there before.
     *
     * @param  list<Heard>  $heard
     * @param  list<Place>  $places
     * @return array<int, Place>
     */
    private static function ofEngine(array $heard, array $places): array
    {
        return array_filter($places, static function (array $place) use ($heard): bool {
            $there = self::over($heard, ...$place);

            return $there === [] || array_any($there, static fn (array $word): bool => ! isset($word[2][self::TYPED]));
        });
    }

    /**
     * The words that the new line has ([$shown]). One that stayed as it was keeps all that is known about it; of a mark over several
     * words the parts stay that were not replaced. A replaced one has the time of those it stands for, and is only unsure as long as it
     * has letters of an unsure one.
     *
     * @param  array<string, mixed>  $line
     * @param  list<string>  $shown
     * @param  list<Written>  $places
     * @param  non-empty-list<Heard>  $heard
     * @return list<array<string, mixed>>
     */
    private static function words(array $line, string $text, array $shown, array $places, array $heard): array
    {
        $old = array_column(self::split($text), 0, 1);
        $words = [];
        $last = null; // the heard one that the last word is a part of
        foreach ($places as $i => [$from, $to, $stays]) {
            $mine = self::over($heard, $from, $to);
            if ($mine !== [] && $stays === [[$from, $to]] && ($old[$from] ?? null) === $shown[$i]) { // nobody touched it
                foreach ($mine as $k => [$start, $end, $word]) {
                    $said = substr($text, max($start, $from), min($end, $to) - max($start, $from));
                    if ($k === $last) {
                        $words[array_key_last($words)]['text'] .= ' '.$said;
                    } else {
                        $words[] = $start >= $from && $end <= $to ? $word : [...$word, 'text' => $said];
                    }
                    $last = $k;
                }

                continue;
            }
            $last = null;
            // Without a word there it is the time between the words beside it.
            $end = $mine !== [] ? array_last($mine)[2]['end_ms'] ?? null : array_find($heard, static fn (array $word): bool => $word[0] >= $to)[2]['start_ms'] ?? null;
            $end = (int) ($end ?? $line['end_ms'] ?? 0);
            $start = $mine !== [] ? array_first($mine)[2]['start_ms'] ?? null : min($end, array_last($words)['end_ms'] ?? $line['start_ms'] ?? 0);
            $left = self::ofEngine($heard, $stays);
            $isTyped = ! self::says($text, $left);
            $sure = [];
            foreach ($isTyped ? [] : $left as $place) {
                array_push($sure, ...array_filter(array_map(static fn (array $word): mixed => $word[2]['confidence'] ?? null, self::over($heard, ...$place)), is_numeric(...)));
            }
            $word = new Word($shown[$i], (int) ($start ?? $line['start_ms'] ?? 0), $end, $sure === [] ? null : (float) min($sure));
            $words[] = [...$word->toArray(), ...($isTyped ? [self::TYPED => true] : [])];
        }

        return $words;
    }

    /**
     * Whether what a second engine heard ([$heard]) still says something else than the words of the first one that stay. Where a person
     * has written another one it is settled. A word that only the second engine heard, a "not", is settled when the line says it [$now].
     *
     * @param  array<string, mixed>  $line
     * @param  array<int, Place>  $stays
     */
    private static function isDisputed(string $key, array $line, string $now, string $heard, array $stays): bool
    {
        $text = (string) ($line['text'] ?? '');
        $first = $isSettled = $mine = $theirs = [];
        foreach (self::split($text) as [$word, $from]) {
            if (WordAlign::key($word) !== '') {
                $first[] = $word;
                $isSettled[] = ! self::says($text, array_filter($stays, static fn (array $place): bool => $place[0] >= $from && $place[1] <= $from + strlen($word)));
            }
        }
        $second = WordAlign::tokens($heard);
        $isSaid = array_column(array_filter(WordAlign::align(WordAlign::tokens($now), $second), static fn (array $at): bool => $at['op'] === 'same'), 'b', 'b');
        foreach (WordAlign::align($first, $second) as ['a' => $a, 'b' => $b]) {
            if ($a === null ? isset($isSaid[$b]) : $isSettled[$a]) {
                continue;
            }
            $mine = $a === null ? $mine : [...$mine, $first[$a]];
            $theirs = $b === null ? $theirs : [...$theirs, $second[$b]];
        }

        return self::differ($key, $line, implode(' ', $mine), implode(' ', $theirs));
    }

    /**
     * Whether two texts of [$line] differ in something that [$key] stands for. A second reading is for Madad alone: while it is shut
     * nobody can say, and while it is open any other word counts, a name too, as DoubleCheck::note() keeps it.
     *
     * @param  array<string, mixed>  $line
     */
    private static function differ(string $key, array $line, string $one, string $other): bool
    {
        $part = ['text' => $one, 'language' => $line['language'] ?? null];

        return ($key === 'check' ? ! DoubleCheck::agrees($one, $other, 1.0) : config('madad.open') !== true || (trim($one.$other) !== '' && ! DoubleCheck::isSameLine($part, $other)))
            || DoubleCheck::isInDoubt($part, $other);
    }

    /** How many of [$words] are unsure. */
    private static function unsure(mixed $words): int
    {
        return count(array_filter((array) $words, static fn (mixed $word): bool => is_array($word) && Word::isUncertain($word['confidence'] ?? null)));
    }

    /**
     * Whether [$places] of [$text] have more than the signs of a sentence, which stay beside a word that is replaced.
     *
     * @param  array<int, Place>  $places
     */
    private static function says(string $text, array $places): bool
    {
        return preg_match('/[^\s.,;:!?…"\'“”‘’«»()\[\]{}،؛؟۔]/u', implode('', array_map(static fn (array $place): string => substr($text, $place[0], $place[1] - $place[0]), $places))) === 1;
    }

    /** @return list<array{0: string, 1: int}> the words of [$text], and where each of them begins */
    private static function split(string $text): array
    {
        preg_match_all('/\S+/u', $text, $found, PREG_OFFSET_CAPTURE);

        return $found[0];
    }
}
