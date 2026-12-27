<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * What stands in front of a piece and behind it, in its part of the sentence. No list could name everything that leaves
 * open what is said ("I thought", "make", "حسبت", "dekhta hoon"; "in theory", "for students"), so it is the other way
 * round: only small words and the name of one thing may stand there ("so we will", "the website comes with", "ویب سائٹ کے
 * ساتھ").
 */
final class PlainWords
{
    private const SMALL = ['in_front', 'filler', 'links', 'fee', 'any', 'thanks', 'not_words', 'tags', 'calls', 'called', 'thing_words'];

    private const QUESTION = ['asks', 'asks_first', 'asks_agreement', 'wished'];

    /**
     * @param  bool  $asked  it may be a question: "shall we cancel"
     * @param  list<array{0: int, 1: int}>  $free  more places that say nothing against it
     */
    public static function areInFront(Span $here, bool $asked, array $free = []): bool
    {
        $line = $here->line;
        $clause = $here->clause();
        $isThing = static fn (int $start, int $end, string $word): bool => self::hasArticle($word)
            || self::isBeside('before_thing', Nearby::wordBefore($clause, $start), $line)
            || (Nearby::wordAfter($clause, $end)[1] ?? PHP_INT_MAX) <= $here->from && self::isBeside('behind_thing', Nearby::wordAfter($clause, $end), $line);

        return self::isPlain(new Span($line, $clause->from, $here->from), [...self::SMALL, ...($asked ? self::QUESTION : [])], $free, $isThing);
    }

    /** @param  list<array{0: int, 1: int}>  $free */
    public static function areBehind(Span $here, bool $asked, array $free = []): bool
    {
        $line = $here->line;
        $clause = $here->clause();
        $isThing = static fn (int $start, int $end, string $word): bool => preg_match('/^[وف]?ال\p{L}{2}/u', $word) === 1
            || self::isBeside('before_thing', Nearby::wordBefore($clause, $start), $line)
            || Verbs::carries($word, Nearby::wordAfter($clause, $end), $line);

        return self::isPlain(new Span($line, $here->to, max($here->to, $clause->to)), [...self::SMALL, 'behind', 'harmless', ...($asked ? self::QUESTION : [])], $free, $isThing);
    }

    /**
     * This word is one of those that say nothing against it.
     *
     * @param  array{0: int, 1: int}  $word
     * @param  list<array{0: int, 1: int}>  $free
     */
    public static function isOne(Line $line, array $word, array $free): bool
    {
        foreach (self::SMALL as $list) {
            array_push($free, ...Words::spans($list, $line->text, $line->lang()));
        }

        return Nearby::isInside($word[0], $word[1], [...$free, ...Answers::yes($line->text, $line->lang())]);
    }

    /**
     * @param  list<string>  $lists
     * @param  list<array{0: int, 1: int}>  $free
     * @param  callable(int, int, string): bool  $isThing
     */
    private static function isPlain(Span $area, array $lists, array $free, callable $isThing): bool
    {
        $line = $area->line;
        $lang = $line->lang();
        array_push($free, ...Answers::yes($line->text, $lang), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $line->facts()));
        foreach ($lists as $list) {
            array_push($free, ...Words::spans($list, $line->text, $lang));
        }
        foreach (Text::tokens($area->text(), $lang) as $token) {
            [$start, $end] = [$area->from + $token->start, $area->from + $token->end];
            if (! Nearby::isInside($start, $end, $free) && ! $isThing($start, $end, $token->word)) {
                return false;
            }
        }

        return true;
    }

    /** @param  array{0: int, 1: int}|null  $word */
    private static function isBeside(string $list, ?array $word, Line $line): bool
    {
        return $word !== null && Nearby::isInside($word[0], $word[1], Words::spans($list, $line->text, $line->lang()));
    }

    /** Arabic writes "the" onto the word: "والاستضافة", "للموقع". */
    public static function hasArticle(string $word): bool
    {
        return preg_match('/^[وف]?(?:ال|لل|بال)\p{L}{2}/u', $word) === 1;
    }
}
