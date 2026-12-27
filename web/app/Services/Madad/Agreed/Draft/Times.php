<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * What a sentence says about time beside the thing that a line is about.
 *
 * "3,000 riyals a month" is a price for each month, and "3,000 riyals for one month", "until the end of the year" and "after a
 * month" are none. So the page writes "each month" only when the number reader heard a "per", it stands directly behind the price, and the
 * part of the sentence ends there. Every other time in the sentence is a question to the owner: nothing is guessed from it, and
 * nothing of it gets lost.
 */
final class Times
{
    /** All that may stand between a price and its "a month": 3,000/month. Behind a comma it can belong to another thing. */
    private const BESIDE = '#^(?:'.Text::SPACE.'|/)*$#u';

    /** The part of the sentence is over: "in the month" goes on with "that comes", "each month" with "and a half", "monthly" with "reports". */
    private const OVER = '/^'.Text::SPACE.'*(?:$|[.,;:!?)،؛۔؟\n])/u';

    /** The kinds of a line that say when something is done. */
    private const DONE = ['date', 'promise', 'payment'];

    /**
     * Every "each month" that stands directly behind an amount. In front of it, it can belong to what was said before: "I come every
     * day, 700 riyals".
     *
     * @return list<array{price: Fact, per: Fact}>
     */
    public static function each(Span $sentence): array
    {
        $line = $sentence->line;
        $facts = array_filter($line->facts(), static fn (Fact $fact): bool => $sentence->holds($fact->start, $fact->end));
        $out = [];
        foreach (array_filter($facts, static fn (Fact $fact): bool => $fact->kind === 'per' && ! $fact->late) as $per) {
            $isForThe = str_starts_with(mb_substr($line->text, $per->start, $per->end - $per->start, 'UTF-8'), 'لل'); // للشهر is "for the month" as well
            if ($isForThe || preg_match(self::OVER, mb_substr($line->text, $per->end, null, 'UTF-8')) !== 1) {
                continue;
            }
            foreach ($facts as $price) {
                if (in_array($price->kind, ['amount', 'number'], true) && $per->start >= $price->end && preg_match(self::BESIDE, mb_substr($line->text, $price->end, $per->start - $price->end, 'UTF-8')) === 1) {
                    $out[] = ['price' => $price, 'per' => $per];
                }
            }
        }

        return $out;
    }

    /**
     * What the owner is asked about the time in this sentence: which day, or from when and for how long.
     *
     * @param  string  $kind  of the fact
     * @param  list<array{price: Fact, per: Fact}>  $each  those that the line prints: they are no question
     * @return Problem|null null: it says no other time
     */
    public static function ask(Span $sentence, string $kind, bool $isPriced, array $each): ?Problem
    {
        $text = $sentence->text();
        $lang = Said::language($text, $sentence->line->lang());
        foreach ($each as ['per' => $per]) {
            $text = mb_substr($text, 0, $per->start - $sentence->from, 'UTF-8').str_repeat(' ', $per->end - $per->start).mb_substr($text, $per->end - $sentence->from, null, 'UTF-8');
        }
        $ask = null;
        foreach (in_array($lang, ['en', 'ur-Latn'], true) ? ['en', 'ur-Latn'] : [$lang] as $as) { // "Main is haftay frame le aunga" looks like English too
            $facts = KeyFacts::read($text, $as);
            if (array_any($facts, static fn (Fact $fact): bool => in_array($fact->kind, ['weekday', 'date', 'day', 'month'], true))) {
                return Problem::TwoDays;
            }
            $isTime = static fn (Fact $fact): bool => $fact->kind === 'duration' || ($fact->kind === 'per' && $fact->value !== 'piece') || ($fact->kind === 'event' && $isPriced) || ($fact->kind === 'prayer' && in_array($kind, self::DONE, true));
            if (array_any($facts, $isTime) || DraftWords::has('day_moves', $text, $as) || DraftWords::has('loose_time', $text, $as) || (in_array($kind, self::DONE, true) && self::isPartOfADay($text, $as))) {
                $ask = Problem::Time;
            }
        }

        return $ask;
    }

    /** "This evening", المساء, شام: the words by which our number reader knows the hours of a prayer. */
    private static function isPartOfADay(string $text, string $lang): bool
    {
        $said = array_merge(...array_values(array_filter(Book::data()['when']['prayer_said'], is_array(...))));

        return Said::hasOf('a part of a day', [$lang => $said], $text, $lang);
    }
}
