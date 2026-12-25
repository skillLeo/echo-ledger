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
        'quantity' => [Refusal::NoValue],
        'date' => [Refusal::Many, Refusal::Range, Refusal::Doubt],
    ];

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
        $isOfKind = match ($kind) {
            // "Transfer", said when they talk of paying, is enough. "Half the team is paid monthly" is about no payment of theirs.
            'payment' => Words::has('pay_ways', $quote->text(), $lang) ? Days::isAboutMoney($line, $before) : $isEnough && Words::has('pay_words', $quote->sentence(PHP_INT_MAX)->text(), $lang),
            'date' => $isEnough && self::isHours($quote),
            default => $isEnough && Words::has('for_one', $quote->text(), $lang),
        };

        return $isOfKind && ! array_any(self::AGAINST, static fn (array $rule): bool => Nearby::stands($rule[0], $quote, $rule[1]));
    }

    /** "From ten to one", "from 15:00". A day that nobody can read is no rule, and "those twelve" can be people. */
    private static function isHours(Span $quote): bool
    {
        $inside = array_filter($quote->line->facts(), static fn (Fact $fact): bool => $quote->touches($fact->start, $fact->end));
        $hours = array_filter($inside, static fn (Fact $fact): bool => $fact->kind === 'time');

        return array_all($inside, static fn (Fact $fact): bool => in_array($fact->kind, ['time', 'number'], true)) && ($hours !== [] || count($inside) > 1);
    }
}
