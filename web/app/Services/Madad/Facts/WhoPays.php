<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;

/**
 * How people say in everyday words what is in the price and who pays the rest: "the candles are in", "the soil is on you", "ریت
 * آپ خود لائیں گے", "الرمل عليكم". "On you" and "on me" mean the opposite when the client says them, so they count only where
 * it is known who sells (Seller).
 */
final class WhoPays
{
    /** Lists that only say it as the last words of their part: "the ladder is on you", not "on your roof". */
    private const AT_THE_END = ['in_at_end', 'on_you', 'yours', 'ours'];

    /** Meant for the other side, or for the one who speaks. */
    private const OTHER = ['on_you', 'you_do', 'yours'];

    private const OWN = ['on_me', 'ours', 'we_do'];

    /** "The fee is yours" says who pays it, "the car is yours" does not. */
    private const OF_A_FEE = ['yours', 'ours'];

    private const SMALL = ['behind', 'filler', 'links', 'calls', 'called', 'in_front', 'with_yes'];

    /** From here on a bare number is money: "الرمل عليكم خمسمية". */
    private const MONEY = 100;

    /** @return list<array{0: string, 1: int, 2: int}> the words that say it in this sentence, with their list */
    public static function in(Span $sentence): array
    {
        $line = $sentence->line;
        $lists = [...($line->sells === null ? [] : [...self::OTHER, ...self::OWN]), 'in_at_end', ...($line->written ? ['by_client'] : [])];
        $found = [];
        foreach ($lists as $list) {
            foreach (Nearby::free($list, $line) as [$from, $to]) {
                $words = new Span($line, $from, $to);
                if ($sentence->holds($from, $to) && (! in_array($list, self::AT_THE_END, true) || self::isAtTheEnd($words))
                    && (! in_array($list, self::OF_A_FEE, true) || self::isOfAFee($words)) && ($list === 'in_at_end' || ! self::isAboutMoney($words)) && ! self::isGreeting($words)) {
                    $found[] = [$list, $from, $to];
                }
            }
        }

        // "We do the drawings" alone is only what the talk is about. It says that they are in the price beside what is not, "the
        // permit fee is on you", or when it goes on with "on me".
        $isShared = static fn (array $one): bool => array_filter($found, static function (array $other) use ($line, $one): bool {
            $part = (new Span($line, $other[1], $other[2]))->clause();

            return ! $part->holds($one[1], $one[2]) && (in_array($other[0], [...self::OTHER, 'by_client'], true)
                || ($other[0] === 'on_me' && Nearby::isOnly([...self::SMALL, 'on_me'], $part->text(), $line->lang())));
        }) !== [];

        return array_values(array_filter($found, static fn (array $one): bool => $one[0] !== 'we_do' || $isShared($one)));
    }

    /** What the words of this list say in this line. */
    public static function says(string $list, Line $line): ?string
    {
        return match (true) {
            $list === 'in_at_end' => 'included',
            $list === 'by_client' => 'not_included',
            $line->sells === null => null,
            in_array($list, self::OTHER, true) => $line->sells ? 'not_included' : 'included',
            in_array($list, self::OWN, true) => $line->sells ? 'included' : 'not_included',
            default => null,
        };
    }

    /** The same with a "not" beside it. "Not from me" is the client's in the mouth of the seller; the rest can mean anything. */
    public static function turned(string $list, Line $line): ?string
    {
        return $list === 'in_at_end' || (in_array($list, ['on_me', 'ours'], true) && $line->sells === true) ? 'not_included' : null;
    }

    private static function isAtTheEnd(Span $words): bool
    {
        $line = $words->line;
        $clause = $words->clause();

        return Nearby::isOnly(self::SMALL, mb_substr($line->text, $words->to, $clause->to - $words->to, 'UTF-8'), $line->lang());
    }

    private static function isOfAFee(Span $words): bool
    {
        $line = $words->line;
        $clause = $words->clause();

        return array_filter(Words::spans('expense', $line->text, $line->lang()), static fn (array $fee): bool => $fee[0] >= $clause->from && $fee[1] <= $words->from
            && Nearby::isOnly(['links', 'filler', 'behind'], mb_substr($line->text, $fee[1], $words->from - $fee[1], 'UTF-8'), $line->lang())) !== [];
    }

    /** A sum, a share or an instalment in the same part: "the deposit is on you" says how the deal itself is paid. */
    private static function isAboutMoney(Span $words): bool
    {
        $line = $words->line;
        $clause = $words->clause();
        $sums = array_filter($line->facts(), static fn (Fact $fact): bool => $clause->holds($fact->start, $fact->end)
            && (in_array($fact->kind, ['amount', 'percent', 'day', 'weekday', 'date', 'month'], true) || ($fact->kind === 'number' && is_numeric($fact->value) && $fact->value >= self::MONEY)));

        return $sums !== [] || array_filter(Words::spans('own_money', $line->text, $line->lang()), static fn (array $span): bool => $clause->holds(...$span) && ! $words->touches(...$span)) !== [];
    }

    /** "السلام عليكم". */
    private static function isGreeting(Span $words): bool
    {
        $line = $words->line;

        return array_filter(Words::spans('in_front', $line->text, $line->lang()), static fn (array $span): bool => $span[0] < $words->from && $span[1] >= $words->to) !== [];
    }
}
