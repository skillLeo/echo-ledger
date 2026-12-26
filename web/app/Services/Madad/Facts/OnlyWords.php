<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;

/**
 * What is claimed as a payment or an hour can hold no value that code finds: "the rest when it stands", "by transfer", "from ten to
 * one". It is a rule of the deal all the same. Then it is kept as its words, nothing is counted from it, and whoever opens it reads
 * what was said. "Included" is no such claim: who says that has to be sure.
 */
final class OnlyWords
{
    /** Why no value came, by the kind that was claimed. Every other reason speaks against the words too. */
    private const WHY = [
        'payment' => [Refusal::NoValue],
        'quantity' => [Refusal::NoValue, Refusal::Range],
        'date' => [Refusal::Many, Refusal::Range, Refusal::Doubt],
    ];

    /** "One video every week": the reader gives no number for a "one", and "one of my friends" is no count. */
    public const ONE = ['for_one', 'one', 'one_behind', 'one_time'];

    private const EACH = ['per_day', 'per_week', 'per_month', 'per_year'];

    /** Kinds that people also agree to without a number or a word that a list knows. */
    private const AGREED = ['scope', 'payment', 'quantity'];

    /** Words that say it is no rule of this deal, or not yet: [list, where it stands]. */
    private const AGAINST = [
        ['elsewhere', 'sentence'],
        ['jokes', 'sentence'],
        ['out_of_hand', 'sentence'],
        ['past', 'clause'],
        ['no_longer', 'clause'],
        ['has_done', 'clause'],
        ['maybe', 'clause'],
        ['hesitates', 'clause'],
    ];

    /** Fewer words say nothing by themselves: "later", "the rest". */
    private const FEWEST = 2;

    /** @param  list<Line>  $before  what was said before this line */
    public static function mayStand(Span $quote, string $kind, Refusal $why, array $before): bool
    {
        [$line, $lang] = [$quote->line, $quote->line->lang()];
        if (! in_array($why, self::WHY[$kind] ?? [], true) || Nearby::asks($quote) || $quote->isAsked() || Nearby::isTurnedDown($quote) || FromAfar::isAside($quote)) {
            return false;
        }
        $isEnough = Nearby::words($line, $quote->from, $quote->to) >= self::FEWEST && ! Nearby::isOnly(['filler', 'links', 'with_yes', 'and'], $quote->text(), $lang);
        $has = static fn (string ...$lists): bool => array_any($lists, static fn (string $list): bool => Words::has($list, $quote->text(), $lang));
        $isOfKind = match ($kind) {
            // "Transfer", said when they talk of paying, is enough. "Half the team is paid monthly" is about no payment of theirs.
            'payment' => Words::has('pay_ways', $quote->text(), $lang) ? Days::isAboutMoney($line, $before) : $isEnough && Words::has('pay_words', $quote->sentence(PHP_INT_MAX)->text(), $lang),
            'date' => $isEnough && self::isHours($quote),
            'quantity' => $isEnough && ($why === Refusal::Range ? self::isCeiling($quote) : $has('for_one') || ($has(...self::ONE) && $has(...self::EACH))),
            default => false,
        };

        return $isOfKind && ! array_any(self::AGAINST, static fn (array $rule): bool => Nearby::stands($rule[0], $quote, $rule[1]));
    }

    /**
     * The words of a deal that name no value, when the other side says yes to them: "put some bread on the table, will you", or
     * an "if": "if you want the training, the first one is free". Then the whole sentence is shown, with its "if".
     */
    public static function mayBeAgreed(Span $quote, string $kind, Refusal $why): bool
    {
        $sentence = $quote->sentence();
        // The "if" must be shown: a sentence with a word nobody is sure of is not.
        $isWhole = $why === Refusal::NoValue || ($why === Refusal::Condition && QuoteGate::isSure($sentence) && array_any(Nearby::free('condition', $quote->line), static fn (array $span): bool => $sentence->holds($span[0], $span[1])));

        return in_array($kind, self::AGREED, true) && $isWhole && Nearby::words($quote->line, $quote->from, $quote->to) >= self::FEWEST
            && ! Nearby::isOnly(['filler', 'links', 'with_yes', 'and'], $quote->text(), $quote->line->lang())
            && ! Nearby::isTurnedDown($quote) && ! FromAfar::isAside($quote)
            && ! array_any(self::AGAINST, static fn (array $rule): bool => Nearby::stands($rule[0], $quote, $rule[1]))
            // "You can cancel the hosting." – "Okay.": they have heard it, and nothing is agreed.
            && ! array_any(['may_do', 'may_do_behind'], static fn (string $list): bool => Words::has($list, $quote->clause()->text(), $quote->line->lang()));
    }

    /** "Up to three hours of waiting": a rule with its number in it. "Up to ninety" does not say of what, "three to four pages" is no rule. */
    private static function isCeiling(Span $quote): bool
    {
        [$line, $lang] = [$quote->line, $quote->line->lang()];
        $numbers = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => $quote->holds($fact->start, $fact->end) && in_array($fact->kind, ['number', 'duration', 'amount', 'percent'], true)
            // "A month" says how often.
            && ! ($fact->kind === 'duration' && $fact->soft && $fact->value === 1)));

        return count($numbers) === 1 && ($numbers[0]->kind === 'duration' || Nearby::words($line, $numbers[0]->end, $quote->to) > 0)
            && array_any(Words::spans('ceiling', $line->text, $lang), static fn (array $span): bool => $quote->holds($span[0], $span[1]) && $span[1] <= $numbers[0]->start && Nearby::words($line, $span[1], $numbers[0]->start) === 0);
    }

    /** "From ten to one", "from 15:00". A day that nobody can read is no rule, and "those twelve" can be people. */
    private static function isHours(Span $quote): bool
    {
        $inside = array_filter($quote->line->facts(), static fn (Fact $fact): bool => $quote->touches($fact->start, $fact->end));
        $hours = array_filter($inside, static fn (Fact $fact): bool => $fact->kind === 'time');

        return array_all($inside, static fn (Fact $fact): bool => in_array($fact->kind, ['time', 'number'], true)) && ($hours !== [] || count($inside) > 1);
    }
}
