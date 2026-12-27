<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;

/**
 * Somebody who is not in this call: "the other agency", "المكتب القديم", "دوسری کمپنی", "my friend got his site for". What they
 * paid or asked is no fact of this deal.
 */
final class Others
{
    /** @return list<array{0: int, 1: int}> where a line names one */
    public static function spans(Line $line): array
    {
        return [...self::pairs('other_one', 'makers', $line), ...self::pairs('theirs', 'fee', $line), ...self::friends($line)];
    }

    /**
     * "پرنٹر 1200 ریال کا ہے، اس کی قیمت 340 ریال ہے۔": "their price" in a later part of the sentence, with a sum of its own, is about that
     * sum. The price [$here] before it stays.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function behind(Span $here): array
    {
        $line = $here->line;
        $sums = array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true) && $fact->start >= $here->to);

        return array_values(array_filter(self::pairs('theirs', 'fee', $line), static function (array $span) use ($line, $here, $sums): bool {
            $clause = (new Span($line, $span[0], $span[1]))->clause();

            return $clause->from >= $here->to && array_any($sums, static fn (Fact $sum): bool => $sum->start >= $clause->from);
        }));
    }

    /**
     * "Another", "old" or "last" right beside a word for who makes such things, and "their" beside a word for a price, in the
     * order of each language.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function pairs(string $whose, string $what, Line $line): array
    {
        $which = Words::spans($whose, $line->text, $line->lang());
        $spans = [];
        foreach ($which === [] ? [] : Words::spans($what, $line->text, $line->lang()) as [$from, $to]) {
            foreach ($which as [$start, $end]) {
                $between = $start >= $to ? [$to, $start] : [$end, $from];
                if ($between[0] <= $between[1] && trim(mb_substr($line->text, $between[0], $between[1] - $between[0], 'UTF-8')) === '') {
                    $spans[] = [min($from, $start), max($to, $end)];
                }
            }
        }

        return $spans;
    }

    /**
     * "My friend" can be who they talk to: "my friend, it is 5,000", "يا صاحبي". It is somebody else when the sentence goes
     * on with what he did.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function friends(Line $line): array
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $spans = [];
        foreach (Words::spans('friends', $text, $lang) as [$from, $to]) {
            $clause = (new Span($line, $from, $to))->clause();
            [$before, $next] = [Nearby::wordBefore($clause, $from), Nearby::wordAfter($clause, $to)];
            if ($next === null || ($before !== null && Nearby::isInside($before[0], $before[1], Words::spans('calls', $text, $lang)))) {
                continue;
            }
            $known = array_map(static fn ($fact): array => [$fact->start, $fact->end], $line->facts());
            foreach (['filler', 'fee', 'calls', 'called', 'tags', 'after_name'] as $list) {
                array_push($known, ...Words::spans($list, $text, $lang));
            }
            $word = mb_substr($text, $next[0], $next[1] - $next[0], 'UTF-8');
            if (! Nearby::isInside($next[0], $next[1], $known) && ! ($lang === 'ar' && PlainWords::hasArticle($word))) {
                $spans[] = [$from, $to];
            }
        }

        return $spans;
    }
}
