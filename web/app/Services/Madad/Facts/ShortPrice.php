<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * People leave the "thousand" out once it is clear: "It is thirty thousand." – "Make it twenty-five.", "دو ساٹھ" for 260,000.
 * Such a number takes the size of the last price said in the talk, when exactly one size comes near that price.
 *
 * It counts only while the talk is still about that price: nobody asked something else in between, and in front of the number
 * stand only the small words of haggling. "Twenty." is no price behind "how many drawers?", nor is "I take ten".
 */
final class ShortPrice
{
    /** The last price stands at most so many lines back. */
    private const BACK = 8;

    /** An offer and the next one lie within so many times each other. */
    private const NEAR = 3;

    /** What is left out: "twenty-five" thousand, "ڈھائی" lakh. */
    private const LEFT_OUT = [1_000, 100_000];

    /** The word that is left out, where the reader needs it to see the number. */
    private const THOUSAND = ['ur' => 'ہزار', 'ur-Latn' => 'hazaar'];

    /** Words that may stand in front of the number. */
    private const SMALL = ['haggles', 'gives_way', 'filler', 'with_yes', 'yes_weak', 'yes_strong', 'but', 'links', 'friends', 'calls', 'called'];

    /**
     * @param  list<Line>  $lines  the whole talk
     * @param  array<string, list<string>>  $topics  what the prices of a line were claimed for: the price of another thing gives no size
     */
    public static function find(Span $quote, array $lines, ?string $topic = null, array $topics = []): ?Fact
    {
        $short = self::short($quote);
        if ($short === null) {
            return null;
        }
        [$numbers, $from, $to, $also] = $short;
        $here = new Span($quote->line, $from, $to);
        $before = mb_substr($quote->line->text, $here->clause()->from, $from - $here->clause()->from, 'UTF-8');
        if (! Nearby::isOnly(self::SMALL, $before, $quote->line->lang())) {
            return null;
        }
        $last = self::last($here, $lines, $topic, $topics);
        if ($last === null || self::isCount($here, $numbers, $last)) {
            return null;
        }
        $price = (float) $last->line->facts()[self::at($last)]->value;
        $all = array_merge(self::sizes($numbers), ...array_map(static fn (int|float $other): array => self::sizes([$other]), $also));
        $sizes = array_values(array_unique(array_filter($all, static fn (float $size): bool => $size >= $price / self::NEAR && $size <= $price * self::NEAR)));
        if (count($sizes) !== 1) {
            return null;
        }

        return new Fact('number', floor($sizes[0]) === $sizes[0] ? (int) $sizes[0] : $sizes[0], null, $here->text(), $from, $to);
    }

    /**
     * The one or two small numbers of the quote, where they stand, and what else the same words can be: "two sixty" is 260 or
     * 2.6.
     *
     * @return array{0: list<int|float>, 1: int, 2: int, 3: list<int|float>}|null
     */
    private static function short(Span $quote): ?array
    {
        $line = $quote->line;
        $lang = $line->lang();
        $found = $also = [];
        foreach ($line->facts() as $fact) {
            if (! $quote->touches($fact->start, $fact->end) || in_array($fact->kind, ['not', 'per'], true)) {
                continue;
            }
            $isSmall = $fact->kind === 'number' && $fact->unit === null && (is_int($fact->value) || is_float($fact->value)) && $fact->value > 0 && $fact->value < min(self::LEFT_OUT);
            if (! $isSmall || $fact->maybe || $fact->odd || $fact->late || ! $quote->holds($fact->start, $fact->end) || array_any($fact->also, static fn (array $other): bool => $other[0] !== 'number')) {
                return null;
            }
            array_push($also, ...array_column($fact->also, 1));
            $found[$fact->start] = [$fact->value, $fact->start, $fact->end];
        }
        $found += self::unread($quote, $found);
        ksort($found);
        $found = array_values($found);
        $isOther = static fn (array $one): bool => Nearby::isOnly(['not_alone'], mb_substr($line->text, $one[1], $one[2] - $one[1], 'UTF-8'), $lang);
        $isBeside = static fn (?array $one, ?array $next): bool => $one !== null && $next !== null && trim(mb_substr($line->text, $one[2], $next[1] - $one[2], 'UTF-8')) === '';
        // "دو" is "give" too and "saath" is "with": a number only beside another one, as in "do saath".
        $found = array_values(array_filter($found, static fn (array $one, int $n): bool => ! $isOther($one)
            || ($isBeside($one, $found[$n + 1] ?? null) && $found[$n + 1][0] >= 10) || ($isBeside($found[$n - 1] ?? null, $one) && $one[0] >= 10), ARRAY_FILTER_USE_BOTH));
        if ($found === [] || count($found) > 2 || (count($found) === 2 && (! $isBeside($found[0], $found[1]) || $found[0][0] >= 100 || ($found[0][0] >= 10 && $found[1][0] >= 10 && $found[1][0] < 100)))) {
            return null;
        }

        return [array_column($found, 0), $found[0][1], end($found)[2], count($found) === 1 ? $also : []];
    }

    /**
     * The reader takes "das", "ڈھائی" or "نو" for no number while they stand alone, for they have other meanings. With the word
     * put back that was left out ("das hazaar") it reads them.
     *
     * @param  array<int, array{0: int|float, 1: int, 2: int}>  $found
     * @return array<int, array{0: int|float, 1: int, 2: int}>
     */
    private static function unread(Span $quote, array $found): array
    {
        $lang = $quote->line->lang();
        $thousand = self::THOUSAND[$lang] ?? null;
        $tokens = $thousand === null ? [] : Text::tokens($quote->text(), $lang);
        $more = [];
        for ($n = 0; $n < count($tokens); $n++) {
            foreach ([1, 0] as $next) {
                if (! isset($tokens[$n + $next])) {
                    continue;
                }
                [$from, $to] = [$quote->from + $tokens[$n]->start, $quote->from + $tokens[$n + $next]->end];
                $text = mb_substr($quote->line->text, $from, $to - $from, 'UTF-8');
                $facts = KeyFacts::read("{$text} {$thousand}", $lang);
                $isNumber = count($facts) === 1 && $facts[0]->kind === 'number' && $facts[0]->start === 0 && $facts[0]->end === mb_strlen("{$text} {$thousand}", 'UTF-8') && is_numeric($facts[0]->value);
                if ($isNumber && ! array_filter($found, static fn (array $one): bool => $one[1] < $to && $one[2] > $from)) {
                    $value = $facts[0]->value / 1_000;
                    $more[$from] = [floor($value) === (float) $value ? (int) $value : $value, $from, $to];
                    $n += $next;

                    continue 2;
                }
            }
        }

        return $more;
    }

    /**
     * What the numbers can mean: "eight five" is 8,500, "two sixty" 260,000, "ثمانية وخمسمية" 8,500.
     *
     * @param  list<int|float>  $numbers
     * @return list<float>
     */
    private static function sizes(array $numbers): array
    {
        [$first, $second] = [$numbers[0], $numbers[1] ?? 0];

        return array_map(static fn (int $times): float => (float) ($first * $times + match (true) {
            $second < 10 => $second * $times / 10,
            $second < 100 => $second * $times / 100,
            default => $second,
        }), self::LEFT_OUT);
    }

    /**
     * The last whole price in front of the number, as long as nobody asked for something else since.
     *
     * @param  list<Line>  $lines
     * @param  array<string, list<string>>  $topics
     */
    private static function last(Span $here, array $lines, ?string $topic, array $topics): ?Span
    {
        $own = (int) array_search($here->line, $lines, true);
        for ($n = $own; $n >= max(0, $own - self::BACK); $n--) {
            $line = $lines[$n];
            $end = $n === $own ? $here->from : mb_strlen($line->text, 'UTF-8');
            $isOther = $n !== $own && $topic !== null && isset($topics[$line->ref]) && ! in_array($topic, $topics[$line->ref], true);
            foreach ($isOther ? [] : array_reverse($line->facts()) as $fact) {
                $price = new Span($line, $fact->start, $fact->end);
                if ($fact->end <= $end && self::isWhole($price, $fact)) {
                    return $price;
                }
            }
            if (self::isOtherQuestion(mb_substr($line->text, 0, $end, 'UTF-8'), $line->lang())) {
                return null;
            }
        }

        return null;
    }

    private static function isWhole(Span $price, Fact $fact): bool
    {
        return in_array($fact->kind, ['amount', 'number'], true) && is_numeric($fact->value) && $fact->value >= min(self::LEFT_OUT) && ! $fact->maybe
            && QuoteGate::isSure($price) && ! ($fact->kind === 'number' && ValueGate::isBare($price, $fact));
    }

    /** "How many drawers?", "when?", "and the handles?": the next number answers that. "So much?" and "your last price?" do not. */
    private static function isOtherQuestion(string $text, string $lang): bool
    {
        return Nearby::asksAnything($text, $lang) && ! Words::has('asks_less', $text, $lang);
    }

    /**
     * "Each chair is twelve thousand." – "Ten, please.", "دس دے دیں" said by the one who buys: so many of them.
     *
     * @param  list<int|float>  $numbers
     */
    private static function isCount(Span $here, array $numbers, Span $last): bool
    {
        if (count($numbers) > 1 || is_float($numbers[0])) {
            return false;
        }
        $fact = $last->line->facts()[self::at($last)];

        return Belongs::per($last, $fact) === 'piece' || Nearby::stands('one', $last, 'before')
            || ($here->line->side !== $last->line->side && Nearby::stands('gives_me', $here, 'clause'));
    }

    private static function at(Span $price): int
    {
        return (int) array_find_key($price->line->facts(), static fn (Fact $fact): bool => $fact->start === $price->from && $fact->end === $price->to);
    }
}
