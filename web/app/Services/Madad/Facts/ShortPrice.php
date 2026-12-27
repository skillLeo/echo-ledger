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
 *
 * Below a thousand nothing is left out, but the money is: "The cushions are 70 riyals." – "Sixty two.", "Six fifty." for 650. There a
 * number is much sooner how many of them, or an hour. So it lies nearer to the last price that had its money, nothing is counted
 * behind it, and it comes from the side that named that price, or with a word that makes a price of it.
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

    /** Below a thousand an offer and the next one lie within so many times each other. */
    private const NEARER = 2;

    /** Up to twelve a number with a ب can be an hour. */
    private const LAST_HOUR = 12;

    /** The smallest number that a person says for a price sooner than for how many. */
    private const HUNDRED = 100;

    /** "Make it sixty two", «أخليها لك بثلاثة وستين»: words that make a price of the number behind them. */
    private const MADE = ['haggles', 'gives_way', 'make_it'];

    /** Words that may stand in front of the number. */
    private const SMALL = ['haggles', 'gives_way', 'filler', 'with_yes', 'yes_weak', 'yes_strong', 'but', 'links', 'friends', 'calls', 'called'];

    /**
     * @param  list<Line>  $lines  the whole talk
     * @param  array<string, list<string>>  $topics  what the prices of a line were claimed for: the price of another thing gives no size
     */
    public static function find(Span $quote, array $lines, ?string $topic = null, array $topics = []): ?Fact
    {
        return self::shortened($quote, $lines, $topic, $topics) ?? self::haggled($quote, $lines, $topic, $topics);
    }

    /**
     * "Forty five." – "Forty five, fine.", or «المخدة بأربعة وعشرين.» – «أربعة وعشرين تمام.»: both sides say it, so other talk may lie
     * between it and the last price. It counts only when the yes really says the number again.
     *
     * @param  list<Line>  $lines
     * @param  array<string, list<string>>  $topics
     * @param  list<string>  $topicWords
     */
    public static function saidByBoth(Span $quote, array $lines, ?string $topic, array $topics, array $topicWords): ?Fact
    {
        return self::haggled($quote, $lines, $topic, $topics, isSaidAgain: true) ?? self::withIts($quote, $topicWords);
    }

    /**
     * «المخدة بأربعة وعشرين»: the thing, and right behind it a number with the ب of a price, and nothing else. Up to twelve it can be an hour.
     *
     * @param  list<string>  $topicWords
     */
    private static function withIts(Span $quote, array $topicWords): ?Fact
    {
        [$line, $clause] = [$quote->line, $quote->clause()];
        $facts = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => $clause->holds($fact->start, $fact->end)));
        if ($line->lang() !== 'ar' || count($facts) !== 1 || $facts[0]->kind !== 'number' || $facts[0]->unit !== null || $facts[0]->maybe || ! is_int($facts[0]->value) || $facts[0]->value <= self::LAST_HOUR || ! $quote->holds($facts[0]->start, $facts[0]->end)) {
            return null;
        }
        $isIts = array_any(Words::places($topicWords, $line->text, 'ar'), static fn (array $name): bool => $clause->holds($name[0], $name[1]) && $name[1] <= $facts[0]->start && Nearby::words($line, $name[1], $facts[0]->start) === 0);
        $isLast = Nearby::wordAfter($clause, $facts[0]->end) === null && ! Words::has('happens', $clause->text(), 'ar');

        return $isIts && $isLast && mb_substr($line->text, $facts[0]->start, 1, 'UTF-8') === 'ب' ? $facts[0] : null;
    }

    /** «بأربعمية وخمسين الليلة»: no riyal was said, but the ب and the "a night" make a price of it. */
    private static function isPricedNumber(Line $line, Fact $fact): bool
    {
        return $line->lang() === 'ar' && $fact->kind === 'number' && $fact->unit === null && is_int($fact->value) && $fact->value >= self::HUNDRED && ! $fact->odd && $fact->also === []
            && mb_substr($line->text, $fact->start, 1, 'UTF-8') === 'ب' && is_string(Belongs::per(new Span($line, $fact->start, $fact->end), $fact));
    }

    /** The number was proven to be a price by what was said before it, not by its size. */
    public static function isHaggled(Fact $price): bool
    {
        return $price->value < min(self::LEFT_OUT);
    }

    /**
     * @param  list<Line>  $lines
     * @param  array<string, list<string>>  $topics
     */
    private static function haggled(Span $quote, array $lines, ?string $topic, array $topics, bool $isSaidAgain = false): ?Fact
    {
        [$line, $lang] = [$quote->line, $quote->line->lang()];
        $facts = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => $quote->touches($fact->start, $fact->end) && ! in_array($fact->kind, ['not', 'per'], true)));
        $isPlain = static fn (Fact $fact): bool => $fact->kind === 'number' && $fact->unit === null && (is_int($fact->value) || is_float($fact->value)) && $fact->value > 0 && ! $fact->maybe && ! $fact->odd && $quote->holds($fact->start, $fact->end);
        if ($facts === [] || count($facts) > 2 || ! array_all($facts, $isPlain)) {
            return null;
        }
        $here = new Span($line, $facts[0]->start, end($facts)->end);
        // "Eight fifty" in a line of another language: eight hundred and fifty.
        $isPair = count($facts) === 2;
        if ($isPair && ($facts[0]->value >= 10 || $facts[1]->value < 10 || $facts[1]->value >= self::HUNDRED || trim(mb_substr($line->text, $facts[0]->end, $facts[1]->start - $facts[0]->end, 'UTF-8')) !== '')) {
            return null;
        }
        $all = $isPair ? [$facts[0]->value * self::HUNDRED + $facts[1]->value]
            : [$facts[0]->value, ...array_column(array_filter($facts[0]->also, static fn (array $other): bool => $other[0] === 'number'), 1)];
        [$last, $between] = self::lastPaid($here, $lines, $topic, $topics);
        if ($last === null) {
            return null;
        }
        [$paid, $said] = $last;
        // A question right before it is what the number answers, whatever is said behind it.
        $just = $lines[(int) array_search($line, $lines, true) - 1] ?? null;
        $between = $isSaidAgain ? array_filter($between, static fn (Line $one): bool => $one === $just) : $between;
        $isNear = static fn (mixed $value): bool => is_numeric($value) && $value >= $paid->value / self::NEARER && $value <= $paid->value * self::NEARER;
        $sizes = array_values(array_filter($all, static fn (int|float $size): bool => $size < min(self::LEFT_OUT) && $isNear($size)));
        // "Fifty riyals?", a mere "fifty" and "can we say fifty then?" are about the price.
        $isBid = static fn (Line $one, Fact $fact): bool => $fact->kind === 'amount' || self::isBid(new Span($one, $fact->start, $fact->end));
        $nearIn = static fn (Line $one): array => array_filter($one->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number', 'time'], true) && $isNear($fact->value));
        $isAboutIt = static fn (Line $one): bool => array_any($nearIn($one), static fn (Fact $fact): bool => $isBid($one, $fact));
        // "I take fifty of them", "we are sixty people", "I come at eight": from there on the next number can be one more of these.
        $since = array_slice($lines, (int) array_search($said, $lines, true) + 1, max(0, (int) array_search($line, $lines, true) - (int) array_search($said, $lines, true) - 1));
        if (array_any($since, static fn (Line $one): bool => array_any($nearIn($one), static fn (Fact $fact): bool => $fact->value !== $paid->value && ! $isBid($one, $fact) && ! self::isForMoney($one, $fact)))) {
            return null;
        }
        // "Tell me the number of guests." – "Eighty.": what somebody was just told to say is no price, also when both sides say it.
        $led = self::ledBy($line, $lines);
        $isLed = $led === null || $led === $said || $isAboutIt($led) || Words::has('asks_less', $led->text, $led->lang());
        if (count($sizes) !== 1 || ! $isLed || ! array_all($between, $isAboutIt) || ! self::isAlone($here, $isSaidAgain)) {
            return null;
        }
        $isTheirs = $line->side === null || $line->side !== $said->side || $line->speaker !== $said->speaker;
        if ($isTheirs && $sizes[0] < self::HUNDRED && (! self::isMade($here) || Belongs::per(new Span($said, $paid->start, $paid->end), $paid) === 'piece' || Nearby::stands('gives_me', $here, 'clause'))) {
            return null;
        }

        return new Fact('number', $sizes[0], null, $here->text(), $here->from, $here->to);
    }

    /**
     * The line of the other side that this one follows, past "Hmm." and "One moment."; null when it was answered with a yes or a no: "And is the hammer in
     * it?" – "No." – "Hmm." – "Forty five."
     *
     * @param  list<Line>  $lines
     */
    private static function ledBy(Line $line, array $lines): ?Line
    {
        $answers = [];
        for ($n = (int) array_search($line, $lines, true) - 1; $n >= 0; $n--) {
            $one = $lines[$n];
            if ($one->side === $line->side && Answers::no($one->text, $one->lang()) === [] && ! Words::has('yes_weak', $one->text, $one->lang()) && ! Words::has('yes_strong', $one->text, $one->lang())) {
                continue;
            }
            if (! Nearby::isOnly(['filler', 'hesitates', 'with_yes', 'yes_weak', 'yes_strong', 'thanks', 'links'], $one->text, $one->lang(), Answers::no($one->text, $one->lang()))) {
                return in_array(true, array_map(static fn (Line $said): bool => $said->side !== $one->side, $answers), true) ? null : $one;
            }
            if (Answers::no($one->text, $one->lang()) !== [] || Words::has('yes_weak', $one->text, $one->lang()) || Words::has('yes_strong', $one->text, $one->lang())) {
                $answers[] = $one;
            }
        }

        return null;
    }

    /**
     * The last price that was said with its money, and the lines that asked something since.
     *
     * @param  list<Line>  $lines
     * @param  array<string, list<string>>  $topics
     * @return array{0: array{0: Fact, 1: Line}|null, 1: list<Line>}
     */
    private static function lastPaid(Span $here, array $lines, ?string $topic, array $topics): array
    {
        $own = (int) array_search($here->line, $lines, true);
        $asked = [];
        for ($n = $own; $n >= max(0, $own - self::BACK); $n--) {
            $line = $lines[$n];
            $end = $n === $own ? $here->from : mb_strlen($line->text, 'UTF-8');
            $isOther = $n !== $own && $topic !== null && isset($topics[$line->ref]) && ! in_array($topic, $topics[$line->ref], true);
            foreach ($isOther ? [] : array_reverse($line->facts()) as $fact) {
                if ($fact->end <= $end && ($fact->kind === 'amount' || ($n !== $own && self::isPricedNumber($line, $fact))) && is_numeric($fact->value) && $fact->value > 0 && ! $fact->maybe && QuoteGate::isSure(new Span($line, $fact->start, $fact->end))) {
                    return [[$fact, $line], $asked];
                }
            }
            if ($n !== $own && self::isOtherQuestion($line->text, $line->lang())) {
                $asked[] = $line;
            }
        }

        return [null, $asked];
    }

    /** Nothing is counted behind the number, and in front of it stands nothing but the words of haggling. */
    private static function isAlone(Span $here, bool $isSaidAgain = false): bool
    {
        [$line, $lang, $clause] = [$here->line, $here->line->lang(), $here->clause()];
        $before = mb_substr($line->text, $clause->from, $here->from - $clause->from, 'UTF-8');
        $behind = mb_substr($line->text, $here->to, $clause->to - $here->to, 'UTF-8');

        return (Nearby::isOnly([...self::SMALL, 'make_it'], $before, $lang) || self::isMade($here))
            && (Nearby::isOnly([...self::SMALL, 'make_it', 'thanks'], $behind, $lang) || Words::startsWithAnd($behind, $lang)
                || ($isSaidAgain && Words::startsWith('with_thing', $behind, $lang)));
    }

    /** «السنة الماضية أخذته بستين», «سات سو میں دے رہا ہے»: the small word for "for" makes it money, of whatever thing. Up to twelve it can be an hour. */
    private static function isForMoney(Line $line, Fact $fact): bool
    {
        return $fact->kind === 'number' && $fact->value > self::LAST_HOUR && match ($line->lang()) {
            'ar' => mb_substr($line->text, $fact->start, 1, 'UTF-8') === 'ب',
            'ur', 'ur-Latn' => preg_match('/^\s*(?:میں|mein)(?!\p{L})/ui', mb_substr($line->text, $fact->end, null, 'UTF-8')) === 1,
            default => false,
        };
    }

    /** The line is nothing but the number, or a word of haggling makes a price of it and nothing is counted behind it: "can we say thirty then?" */
    private static function isBid(Span $here): bool
    {
        [$text, $lang, $clause] = [$here->line->text, $here->line->lang(), $here->clause()];
        $before = mb_substr($text, $clause->from, $here->from - $clause->from, 'UTF-8');
        $behind = mb_substr($text, $here->to, $clause->to - $here->to, 'UTF-8');
        $asks = array_any(Words::spans('asks_agreement', $before, $lang), static fn (array $span): bool => Nearby::isOnly(self::SMALL, mb_substr($before, $span[1], null, 'UTF-8'), $lang));

        return preg_match('/[\p{L}\p{N}]/u', mb_substr($text, 0, $here->from, 'UTF-8').mb_substr($text, $here->to, null, 'UTF-8')) !== 1
            || (($asks || self::isMade($here)) && Nearby::isOnly([...self::SMALL, 'make_it', 'then_next', 'thanks'], $behind, $lang));
    }

    /** Between the word that makes a price of the number and the number stand only small words. */
    private static function isMade(Span $here): bool
    {
        [$line, $lang, $from] = [$here->line, $here->line->lang(), $here->clause()->from];
        $before = mb_substr($line->text, $from, $here->from - $from, 'UTF-8');
        $behind = mb_substr($line->text, $here->to, $here->clause()->to - $here->to, 'UTF-8');

        return array_any(self::MADE, static fn (string $list): bool => array_any(Words::spans($list, $before, $lang), static fn (array $span): bool => Nearby::isOnly(self::SMALL, mb_substr($before, $span[1], null, 'UTF-8'), $lang)))
            || Words::startsWith('make_it', $behind, $lang);
    }

    /**
     * @param  list<Line>  $lines
     * @param  array<string, list<string>>  $topics
     */
    private static function shortened(Span $quote, array $lines, ?string $topic, array $topics): ?Fact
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
            if (! $isSmall || $fact->maybe || $fact->odd || ! $quote->holds($fact->start, $fact->end) || array_any($fact->also, static fn (array $other): bool => $other[0] !== 'number')) {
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
