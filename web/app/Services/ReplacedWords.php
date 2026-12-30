<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\KeyFacts;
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

    /** Beside TYPED: a rule of the vocabulary wrote it, and nobody looked at this line. So it settles nothing that a second engine heard. */
    public const RULE = 'rule';

    /**
     * [$line] with the text of [$new], in which [$replace] stands wherever [$pattern] was found.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $new  the line as an edit leaves it, without any mark
     * @param  array<string, mixed>  $meta  of its transcript
     * @param  bool  $isRule  whether a rule of the vocabulary does it, and no person
     * @return array<string, mixed>
     */
    public static function in(array $line, array $new, string $pattern, string $replace, array $meta, bool $isRule = false): array
    {
        $text = (string) ($line['text'] ?? '');
        $heard = self::heard($line, $text);
        $shown = array_column(self::split((string) $new['text']), 0);
        $places = array_slice(self::places($text, $pattern, $replace), 0, count($shown)); // a very long line is cut (TranscriptEditor::cleanText)
        $stays = self::ofEngine($heard, array_merge(...array_column($places, 2)));
        if (! self::says($text, $stays)) {
            return $new; // a person wrote all of it
        }
        $isByPerson = array_map(static fn (array $place): bool => ! self::says($text, self::ofEngine($heard, $place[2], true)) && ! ($isRule && ! self::says($text, $place[2])), $places);
        $words = $heard === [] ? [] : self::words($line, $text, $shown, $places, $heard, $isRule);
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
            } elseif (self::isDisputed($key, $line, $shown, $isByPerson, $second)) {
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
        $isInDoubt = isset($marks['check']) || isset($marks[DoubleCheck::SECOND_READING]) || ShortNoteCheck::wasToHear($new, $meta);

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
     * Those of [$places] that an engine heard, and no person wrote when something was replaced there before. [$orRule]: also those that a
     * rule of the vocabulary wrote.
     *
     * @param  list<Heard>  $heard
     * @param  list<Place>  $places
     * @return array<int, Place>
     */
    private static function ofEngine(array $heard, array $places, bool $orRule = false): array
    {
        return array_filter($places, static function (array $place) use ($heard, $orRule): bool {
            $there = self::over($heard, ...$place);

            return $there === [] || array_any($there, static fn (array $word): bool => ! isset($word[2][self::TYPED]) || ($orRule && isset($word[2][self::RULE])));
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
    private static function words(array $line, string $text, array $shown, array $places, array $heard, bool $isRule): array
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
            // What is left of a rule's word is still the rule's.
            $isOfRule = $isTyped && (self::says($text, $stays) ? self::says($text, self::ofEngine($heard, $stays, true)) : $isRule);
            $words[] = [...$word->toArray(), ...($isTyped ? [self::TYPED => true] : []), ...($isOfRule ? [self::RULE => true] : [])];
        }

        return $words;
    }

    /**
     * Whether what a second engine heard ([$heard]) still says something else than the words of the new line ([$shown]) that no person
     * wrote. Between the words that both have, a person settles only what they wrote all of (isSettled); the rest stays in dispute.
     *
     * @param  array<string, mixed>  $line
     * @param  list<string>  $shown
     * @param  list<bool>  $isByPerson  whether a person wrote it, for each of them
     */
    private static function isDisputed(string $key, array $line, array $shown, array $isByPerson, string $heard): bool
    {
        $at = array_keys(array_filter($shown, static fn (string $word): bool => WordAlign::key($word) !== ''));
        $first = array_map(static fn (int $i): string => $shown[$i], $at);
        $second = WordAlign::tokens($heard);
        $language = is_string($line['language'] ?? null) ? $line['language'] : null;
        $mine = $theirs = [];
        [$i, $j] = [0, 0];
        foreach ([...self::inBoth($first, $second), [count($first), count($second)]] as [$a, $b]) {
            $one = array_slice($first, $i, $a - $i);
            $other = array_slice($second, $j, $b - $j);
            $isAllByPerson = ! in_array(false, array_map(static fn (int $k): bool => $isByPerson[$k] ?? false, array_slice($at, $i, $a - $i)), true);
            if (! $isAllByPerson || ! self::isSettled($one, $other, $language)) {
                array_push($mine, ...$one);
                array_push($theirs, ...$other);
            }
            array_push($mine, ...array_slice($first, $a, 1)); // the word that both have
            array_push($theirs, ...array_slice($second, $b, 1));
            [$i, $j] = [$a + 1, $b + 1];
        }

        return self::differ($key, $line, implode(' ', $mine), implode(' ', $theirs));
    }

    /**
     * Whether the words that a person wrote ([$typed]) settle what a second engine heard in their place ([$heard]). Not when it heard more
     * words there, for one of them can stand beside what was replaced; and never a "not", a number or a day that they have nothing for.
     *
     * @param  list<string>  $typed
     * @param  list<string>  $heard
     */
    private static function isSettled(array $typed, array $heard, ?string $language): bool
    {
        [$one, $other] = [implode(' ', $typed), implode(' ', $heard)];
        if (WordAlign::key($one) === WordAlign::key($other)) {
            return true; // "website" and "web site"
        }
        $isMore = static fn (Doubt $doubt): bool => $doubt->first === null;

        // Urdu in Latin letters ("nahi") often stands in a line of another language.
        return count($heard) <= count($typed) && rescue(static fn (): bool => ! array_any(KeyFacts::compare($one, $other, $language), $isMore)
            && ! array_any(KeyFacts::compare($one, $other, 'ur'), static fn (Doubt $doubt): bool => $doubt->kind === 'not' && $isMore($doubt)), false);
    }

    /**
     * The most words that [$a] and [$b] have in the same order, by where each stands in the one and in the other. WordAlign::align() looks
     * for the fewest changes instead, and so it can put two different words together although one of them stands beside it.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<Place>
     */
    private static function inBoth(array $a, array $b): array
    {
        [$a, $b] = [array_map(WordAlign::key(...), $a), array_map(WordAlign::key(...), $b)];
        $most = array_fill(0, count($a) + 1, array_fill(0, count($b) + 1, 0)); // from there to the end
        for ($i = count($a) - 1; $i >= 0; $i--) {
            for ($j = count($b) - 1; $j >= 0; $j--) {
                $most[$i][$j] = $a[$i] === $b[$j] ? $most[$i + 1][$j + 1] + 1 : max($most[$i + 1][$j], $most[$i][$j + 1]);
            }
        }
        $both = [];
        for ($i = $j = 0; $i < count($a) && $j < count($b);) {
            if ($a[$i] === $b[$j]) {
                $both[] = [$i++, $j++];
            } elseif ($most[$i + 1][$j] >= $most[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $both;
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
