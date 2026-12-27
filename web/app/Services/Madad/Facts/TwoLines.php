<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/**
 * An engine begins a new line where a person breathes: "The delivery is not" – "free, sorry", "everything but the" – "delivery is free",
 * "ڈلیوری مفت" – "تو نہیں ہے". What the same speaker says right before a line and right behind it can turn what the line says.
 */
final class TwoLines
{
    /** What stands beside a "not" without saying anything of its own. */
    private const SMALL = ['links', 'filler', 'is_words', 'behind', 'with_yes', 'take_back', 'for_the_moment'];

    /** What may stand between a "not" and the thing it is for: "not, well, the delivery". */
    private const BESIDE = ['links', 'filler', 'is_words', 'before_thing', 'but', 'with_yes'];

    /** What leaves a thing out, besides a "not". */
    private const LEAVES = ['un_words', 'un_sure', 'except', 'but'];

    /** The next line is nothing but a "not": "نہیں ہے", "it is not", "تھوڑی ہے" ("it is hardly"). */
    public static function isRest(Line $next): bool
    {
        $lang = $next->lang();
        $ends = [...self::nots($next, 0, mb_strlen($next->text, 'UTF-8')), ...Words::spans('un_behind', $next->text, $lang)];
        // "میں نہیں ہے": "it is not in", in the price.
        $in = $lang === 'ur' ? Words::places(['میں', 'mein'], $next->text, $lang) : [];

        return $ends !== [] && Nearby::isOnly(self::SMALL, $next->text, $lang, [...$ends, ...$in]);
    }

    /**
     * A part of a line that only leaves the topic out: "Everything is free. Not the delivery.", "سب مفت ہے۔ مگر ڈلیوری نہیں". "No delivery
     * fee" says more than that, and is about the fee.
     *
     * @param  list<string>  $topicWords
     */
    public static function leavesOut(Line $line, int $from, int $to, array $topicWords): bool
    {
        $lang = $line->lang();
        $isIn = static fn (array $place): bool => $place[0] >= $from && $place[1] <= $to;
        $named = array_values(array_filter(Thing::places($topicWords, $line), $isIn));
        if ($named === []) {
            return false;
        }
        $marks = self::nots($line, $from, $to);
        foreach (self::LEAVES as $list) {
            array_push($marks, ...array_filter(Words::spans($list, $line->text, $lang), $isIn));
        }
        $places = array_map(static fn (array $place): array => [$place[0] - $from, $place[1] - $from], [...$named, ...$marks]);

        return $marks !== [] && Nearby::isOnly(self::BESIDE, mb_substr($line->text, $from, $to - $from, 'UTF-8'), $lang, $places);
    }

    /**
     * The line before breaks off behind a "not", an "other than" or a "but", and read as one the two no longer say it. "No" – "the delivery
     * is free" is an answer, and Urdu ends a sentence with its "not".
     *
     * @param  list<string>  $topicWords
     */
    public static function isBegunOtherwise(Line $before, Span $quote, array $topicWords): bool
    {
        [$lang, $parts] = [$before->lang(), Sentences::parts($before->text)];
        $last = end($parts);
        if ($last === false) {
            return false;
        }
        [$from, $to] = $last;
        $part = mb_substr($before->text, $from, $to - $from, 'UTF-8');
        // "No no." – "the delivery is free".
        if (Nearby::isOnly(['filler', 'with_yes', 'thanks'], $part, $lang, Answers::no($part, $lang))) {
            return false;
        }
        $behind = static fn (array $one): string => mb_substr($before->text, $one[1], max(0, $to - $one[1]), 'UTF-8');
        $isLast = static fn (array $one): bool => $one[0] >= $from && $one[1] <= $to && Nearby::isOnly(['links', 'filler', 'before_thing'], $behind($one), $lang);
        $others = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $before->text, $lang), ['un_words', 'un_sure', 'except']));
        $not = $lang === 'ur' ? null : array_find(self::nots($before, $from, $to), $isLast);
        $isOther = array_any($others, $isLast);
        if (! $isOther && ($not === null || (trim($behind($not)) === '' && UnWords::isAnswer($not, new Span($before, $from, $to))))) {
            return false;
        }
        // "It is not" – "the delivery is free" stay two sentences, "not the" – "delivery is free" are one.
        $isOne = $isOther || $lang === 'ar' || trim($behind($not)) !== '';
        $front = $part.($isOne ? ' ' : '. ');
        $line = $quote->line;
        $both = new Line(ref: '', text: $front.$line->text, side: $line->side, speaker: $line->speaker, language: $line->language);
        [$both->sells, $both->answers] = [$line->sells, $before->answers];
        $at = mb_strlen($front, 'UTF-8');
        $said = ScopeGate::find(new Span($both, $quote->from + $at, $quote->to + $at), $topicWords, answered: true);

        return ! $said instanceof Value || $said->value !== 'included';
    }

    /** @return list<array{0: int, 1: int}> */
    private static function nots(Line $line, int $from, int $to): array
    {
        $nots = [];
        foreach (Sentences::parts($line->text) as [$start, $end]) {
            if ($start < $to && $end > $from) {
                array_push($nots, ...Nearby::nots(new Span($line, $start, $end)));
            }
        }

        return $nots;
    }
}
