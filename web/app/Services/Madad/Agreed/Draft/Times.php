<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * What a sentence says about time beside the thing that a line is about.
 *
 * "3,000 riyals a month" is a price for each month, and "3,000 riyals for one month", "until the end of the year" and "after a
 * month" are none. So the page writes "each month" only when the number reader heard a "per" and it stands right at the price.
 * Every other time in the sentence is a question to the owner: nothing is guessed from it, and nothing of it gets lost.
 */
final class Times
{
    /** All that may stand between a price and its "a month": 3,000/month. */
    private const BESIDE = '#^(?:'.Text::SPACE.'|[,،/])*$#u';

    /** The part of the sentence is over: "in the month" goes on with "that comes", and "each month" with "and a half". */
    private const OVER = '/^'.Text::SPACE.'*(?:$|[.,;:!?)،؛۔؟\n])/u';

    /** The kinds of a line that say when something is done. */
    private const DONE = ['date', 'promise', 'payment'];

    /**
     * Every "each month" that stands right at an amount.
     *
     * @return list<array{price: Fact, per: Fact}>
     */
    public static function each(Span $sentence): array
    {
        $line = $sentence->line;
        $facts = array_filter($line->facts(), static fn (Fact $fact): bool => $sentence->holds($fact->start, $fact->end));
        $prices = array_filter($facts, static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true));
        $out = [];
        foreach (array_filter($facts, static fn (Fact $fact): bool => $fact->kind === 'per') as $per) {
            $said = mb_substr($line->text, $per->start, $per->end - $per->start, 'UTF-8');
            $isEach = Words::has('each', $said, $line->lang()) || Words::has('every_month', $said, $line->lang());
            foreach ($prices as $price) {
                $isBehind = $per->start >= $price->end;
                $between = $isBehind ? mb_substr($line->text, $price->end, $per->start - $price->end, 'UTF-8') : mb_substr($line->text, $per->end, max(0, $price->start - $per->end), 'UTF-8');
                if (preg_match(self::BESIDE, $between) !== 1) {
                    continue;
                }
                $isOneWord = $isEach && count(Text::tokens($said, $line->lang())) === 1; // "monthly", شهريا, ماہانہ: whatever comes behind it
                $isOver = preg_match(self::OVER, mb_substr($line->text, $per->end, null, 'UTF-8')) === 1 && ! str_starts_with($said, 'لل'); // للشهر is "for the month" as well
                if ($isBehind ? $isOneWord || $isOver : $isEach) {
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
     * @param  list<array{price: Fact, per: Fact}>  $each  they are no question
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
