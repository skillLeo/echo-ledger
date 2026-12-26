<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * An "if" leaves a price or a promise open: it is thrown away. Two of them do not: the "if" of a guarantee ("if it breaks I
 * repair it") is the promise itself, and "if you want the battery too" only names the thing the price is for. The person
 * always reads the whole sentence.
 */
final class Conditions
{
    /** The "then" behind an "if". */
    private const THEN = '/^.*?(?<!\p{L})(?:تو|to|toh)(?!\p{L})/u';

    /** So many words at least say what comes of an "if". */
    private const SAYS = 2;

    /** Small words that may stand in the "if" part of an option. */
    private const SMALL = ['condition', 'if_want', 'filler', 'links', 'with_yes', 'too'];

    /**
     * "If one of the girls is ill, I bring another one", "خراش ہوئی تو وہیں ٹھیک کروں گا": something may go wrong, and nothing else is
     * asked for: no "and", no "not", no money, no day.
     */
    public static function isTrouble(Span $quote): bool
    {
        $line = $quote->line;
        $lang = $line->lang();
        $sentence = $quote->sentence(PHP_INT_MAX);
        $part = self::part($quote);
        $sameDay = Words::spans('same_day', $line->text, $lang);
        if ($part === null || array_any($line->facts(), static fn (Fact $fact): bool => $sentence->holds($fact->start, $fact->end) && ! in_array($fact->kind, ['not', 'per'], true) && ! Nearby::isInside($fact->start, $fact->end, $sameDay))) {
            return false;
        }

        return Words::has('goes_wrong', $part->text(), $lang) && Nearby::nots($part) === []
            && ! array_any(['and', 'pays', 'maybe'], static fn (string $list): bool => Words::has($list, mb_substr($part->text(), 1, null, 'UTF-8'), $lang));
    }

    /** What was paid comes back. */
    private const BACK = '/(?<!\p{L})(?:(?:gets?|have|gives?) (?:\p{L}+ ){1,3}back(?! \p{L})|refund(?:ed)?|(?:پیسے|رقم) واپس|(?:paise|paisay|raqam) wapas|[ينأا]رجع(?:ه|ها)? ?لك)(?!\p{L})/ui';

    /**
     * "The sample is 1,200, and if you order, you get it back": the "if" begins a statement of its own, which says itself what comes of
     * it. "… and if you sign today" says nothing more, so it can only be about the price. Urdu says "then" there: «آرڈر دیا تو پیسے واپس».
     *
     * @return list<array{int, int}> the conditions of the line that say nothing about this value
     */
    public static function ofNextThing(Span $here): array
    {
        [$line, $lang, $sentence] = [$here->line, $here->line->lang(), $here->sentence(PHP_INT_MAX)];
        if (Words::has('only_if', $sentence->text(), $lang)) {
            return [];
        }
        $parts = array_values(array_filter(Sentences::parts($line->text), static fn (array $part): bool => $part[0] >= $here->to && $sentence->holds($part[0], $part[1])));
        $count = static fn (int $from, int $to): int => count(Text::tokens(mb_substr($line->text, $from, $to - $from, 'UTF-8'), $lang));
        $free = [];
        foreach (Nearby::free('condition', $line) as $span) {
            $at = array_find_key($parts, static fn (array $part): bool => $part[0] <= $span[0] && $span[1] <= $part[1]);
            if ($at === null) {
                continue;
            }
            [[$from, $to], $next] = [$parts[$at], $parts[$at + 1] ?? null];
            $then = preg_match(self::THEN, mb_substr($line->text, $span[0], $to - $span[0], 'UTF-8'), $found) === 1 ? $span[0] + mb_strlen($found[0], 'UTF-8') : null;
            $isOwn = in_array($lang, ['ur', 'ur-Latn'], true)
                ? $then !== null && $count($then, $to) >= self::SAYS
                : $next !== null && Words::startsWithAnd(mb_substr($line->text, $from, $to - $from, 'UTF-8'), $lang) && $count($next[0], $next[1]) >= self::SAYS && ! Words::has('condition', mb_substr($line->text, $next[0], $next[1] - $next[0], 'UTF-8'), $lang);
            // "And if you take ten, I give you that price" is about this one. A value of its own, or that the money comes back, is something else.
            $result = in_array($lang, ['ur', 'ur-Latn'], true) ? [$then ?? $to, $to] : ($next ?? [$to, $to]);
            $own = array_find($line->facts(), static fn (Fact $fact): bool => $here->holds($fact->start, $fact->end))?->value;
            $isElse = array_any($line->facts(), static fn (Fact $fact): bool => $fact->value !== $own && $fact->start >= $result[0] && $fact->end <= $result[1] && in_array($fact->kind, ['amount', 'number', 'percent', 'duration'], true))
                && ! array_any(Words::spans('fee', $line->text, $lang), static fn (array $fee): bool => $fee[0] >= $result[0] && $fee[1] <= $result[1]);
            if ($isOwn && ($isElse || preg_match(self::BACK, mb_substr($line->text, $result[0], $result[1] - $result[0], 'UTF-8')) === 1)) {
                $free[] = $span;
            }
        }

        return $free;
    }

    /**
     * "If you want the battery too, it's 3,500": the "if" holds the thing itself and small words. With a day, a number or
     * anything else in it ("by Friday", "without the box") the price is for that only.
     *
     * @param  list<string>  $topicWords
     */
    public static function isOption(Span $here, array $topicWords): bool
    {
        $part = self::part($here);
        if ($part === null || $topicWords === []) {
            return false;
        }
        [$text, $lang] = [$part->text(), $here->line->lang()];
        $names = Words::places($topicWords, $text, $lang);
        // "The paint is 150, if you want it.": it was named right before. "If you take it all", "if you want it now" ask for more.
        if ($names === []) {
            return $part->from >= $here->to && Words::has('wants_it', $text, $lang) && Nearby::isOnly(['condition', 'wants_it'], $text, $lang)
                && Words::places($topicWords, mb_substr($here->line->text, 0, $here->from, 'UTF-8'), $lang) !== [];
        }

        return Words::has('if_want', $text, $lang) && Nearby::isOnly(self::SMALL, $text, $lang, $names);
    }

    /** The part of the sentence with the "if", up to what it is about; null when there is none or more than one. */
    private static function part(Span $here): ?Span
    {
        $line = $here->line;
        $sentence = $here->sentence(PHP_INT_MAX);
        $found = array_values(array_filter(Nearby::free('condition', $line), static fn (array $span): bool => $sentence->holds($span[0], $span[1])));
        if ($found === []) {
            return null;
        }
        [$first, $last] = [$found[0], end($found)];
        $clause = (new Span($line, $first[0], $first[1]))->clause();
        if (! $clause->holds($last[0], $last[1])) {
            return null;
        }
        if ($first[0] >= $here->to) {
            return new Span($line, $first[0], $clause->to);
        }
        // "خراش ہوئی تو وہیں ٹھیک کروں گا": the quote begins with the "if" part, which ends with its "then". "If it breaks, I repair
        // it", quoted whole, ends it with the comma.
        $to = $here->from > $last[0] && $here->from < $clause->to ? $here->from : ($here->from <= $first[0] && $here->to <= $clause->to ? $last[1] : $clause->to);
        // "اگر بیٹری لگوانی ہے تو لیتھیم کی ایک بیٹری …": what stands behind the "then" is no part of the "if".
        $then = array_find(Words::spans('then_word', $line->text, $line->lang()), static fn (array $span): bool => $span[0] >= $first[1] && $span[1] <= $to);
        $to = $then === null ? $to : max($then[1], $last[1]);

        return new Span($line, max($clause->from, $sentence->from), $to);
    }
}
