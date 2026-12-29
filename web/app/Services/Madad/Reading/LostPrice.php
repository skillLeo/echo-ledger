<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\Passed;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Steps;
use App\Services\Madad\Facts\TwoWays;
use App\Services\Madad\Facts\ValueGate;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;

/**
 * "The garden is 28,000." – "And the palms?" – "1,200 each." – "That is a lot." – "I can do it for 26,000." The last number names
 * nothing, and the talk before it was about the palms, so nothing proves that it is for the garden ([Claims::where]). Without its thing
 * it is in no pack and no question, and the 28,000 stands there alone and sure. So it goes back to the thing the model gave it to, but
 * only as another price for it: the person is asked which one is right, and it never takes the place of anything by itself.
 *
 * It goes back only where nothing speaks for another thing: its own sentence names none and neither does the line before, the thing
 * has a price earlier in this talk, and the two are as near to each other as an offer and the next one.
 */
final readonly class LostPrice
{
    /** An offer and the next one lie within so many times each other, as in ShortPrice. */
    private const int NEAR = 3;

    /** "Call it eight" after 900 or after 9,000: the hundreds or the thousands alone. */
    private const array SHORT = [100, 1000];

    /**
     * @param  array<string, true>  $back  "line topic" of every price that went back
     * @param  array<string, true>  $earlier  the topics that have a price in a part of this call that was read before
     * @param  list<array{topic: string, line: Line, price: int|float|null}>  $unread  every price of a thing that was claimed for now, with its one number; null when it only says how much comes off or on
     */
    private function __construct(public Claims $claims, private array $back, private array $earlier, private array $unread = []) {}

    /**
     * @param  Claims  $said  what the model said
     * @param  Claims  $placed  the same claims in the same order, each with a thing only when our lines do not say otherwise; more can follow
     * @param  list<Line>  $lines
     * @param  list<array{topic: NamedTopic, line: int, price: int|float}>  $read  the prices of this call from the parts that were read before
     */
    public static function find(Claims $said, Claims $placed, array $lines, array $read = []): self
    {
        $names = new Names($placed->topics);
        $at = array_flip(array_map(static fn (Line $line): string => $line->ref, $lines));
        [$claims, $back, $earlier] = [$placed->claims, [], []];
        foreach ($said->claims as $n => $claim) {
            $topic = $placed->topics[$claim->topic ?? ''] ?? null;
            $line = $lines[$at[$claim->ref] ?? -1] ?? null;
            if ($topic === null || $line === null || $claim->kind !== 'price' || $claim->use !== 'now' || $placed->claims[$n]->topic !== null) {
                continue;
            }
            $value = self::value($line, $claim);
            if ($value === null || self::isOfAnother($value[0], $names, $topic, $lines[$at[$claim->ref] - 1] ?? null)) {
                continue;
            }
            $before = array_filter($placed->claims, static fn (Claim $one): bool => $one->topic === $claim->topic && $one->kind === 'price' && $one->use === 'now' && ($at[$one->ref] ?? PHP_INT_MAX) < $at[$claim->ref]);
            $prices = array_filter(array_map(static fn (Claim $one): int|float|null => self::value($lines[$at[$one->ref]], $one)[1] ?? null, $before));
            $there = array_column(array_filter($read, static fn (array $one): bool => $one['line'] < $at[$claim->ref] && ($topic->id === null ? $one['topic']->isCalled($topic) : $one['topic']->id === $topic->id)), 'price');
            if (! array_any([...$prices, ...$there], static fn (int|float $price): bool => $price <= $value[1] * self::NEAR && $value[1] <= $price * self::NEAR)) {
                continue;
            }
            $claims[$n] = new Claim($claim->ref, $claim->quote, $claim->kind, $claim->status, $claim->use, $claim->topic, $topic->all(), $claim->yesRef, $claim->yesQuote);
            $back["{$claim->ref} {$claim->topic}"] = true;
            $earlier += $there === [] ? [] : [(string) $claim->topic => true];
        }

        $unread = [];
        foreach ($claims as $claim) {
            $line = $lines[$at[$claim->ref] ?? -1] ?? null;
            if ($claim->kind !== 'price' || $claim->use !== 'now' || $claim->topic === null || $line === null) {
                continue;
            }
            $isChange = self::isChange($line, $claim);
            [$here, $price] = $isChange ? [null, null] : self::value($line, $claim) ?? [null, null];
            // "I have eight lamps here" counts them.
            $isCount = $here !== null && $price < 100 && array_any($names->in($line), static fn (Named $one): bool => $one->from >= $here->to && Nearby::words($line, $here->to, $one->from) === 0);
            // "Eighty if you take ten", "eighty for more than twenty": for one of them the old price holds.
            $isOnlyIf = $here !== null && (Words::has('condition', $here->sentence(PHP_INT_MAX)->text(), $line->lang()) || Steps::isFor($here));
            ($price === null && ! $isChange) || $isCount || $isOnlyIf ? null : $unread[] = ['topic' => $claim->topic, 'line' => $line, 'price' => $price];
        }

        return new self(new Claims($claims, $placed->topics), $back, $earlier, $unread);
    }

    /**
     * What went back is beside another price or it is about no thing: when the older one did not pass the gates, nothing says any more
     * that this one is for the same. And it never says that an older price is gone.
     */
    public function asked(Passed $passed): Passed
    {
        $facts = [];
        foreach ($passed->facts as $found) {
            $facts[] = $found->kind === 'price' && isset($this->back["{$found->quote->line->ref} {$found->topic}"])
                ? new Found($found->source, $found->kind, $found->status, $this->isBeside($found, $passed->facts) ? $found->topic : null, $found->quote, $found->value, $found->yes, $found->reader) : $found;
        }

        // What two engines heard differently proves nothing about another price; it is only put to its thing as a price would be.
        $doubts = array_map(function (TwoWays $doubt) use ($facts): TwoWays {
            $first = $doubt->first;
            $isLost = $first->kind === 'price' && isset($this->back["{$first->quote->line->ref} {$first->topic}"]) && ! $this->isBeside($first, $facts);

            return $isLost || ($first->topic !== null && $this->isOvertaken($first, [...$facts, $first])) ? $doubt->about(null) : $doubt;
        }, $passed->doubts);

        return new Passed(array_map(fn (Found $found): Found => $found->topic !== null && $this->isOvertaken($found, $facts) ? self::without($found) : $found, $facts), $passed->dropped, $doubts);
    }

    /**
     * "The shirt is 85." – "80." – "Well then, 82 it was, for the others as well.": a side that named a price for this thing named another
     * one later, and no rule can tell what that is. Then nobody knows that the 85 still holds, nor the 80 of the other side. None of
     * them may stand at the thing alone and sure, so they stand in the file with their lines only, as the later one would.
     *
     * @param  list<Found>  $facts
     */
    private function isOvertaken(Found $found, array $facts): bool
    {
        $prices = array_filter($facts, static fn (Found $one): bool => $one->kind === 'price' && $one->topic === $found->topic && (is_int($one->value?->value) || is_float($one->value?->value)));
        if (! in_array($found, $prices, true)) {
            return false;
        }
        $last = max(array_map(static fn (Found $one): int => (int) $one->quote->line->index, $prices));

        return array_any($this->unread, static fn (array $one): bool => $one['topic'] === $found->topic && (int) $one['line']->index > $last
            && ! array_any($prices, static fn (Found $price): bool => self::isSame($price->value?->value, $one['price']))
            && array_any($prices, static fn (Found $price): bool => $price->quote->line->side === $one['line']->side && self::isNext($price->value?->value, $one['price'])));
    }

    /** "Nine" after 900 says it again. */
    private static function isSame(int|float $price, int|float|null $later): bool
    {
        return $later !== null && ($later === $price || ($later < 100 && array_any(self::SHORT, static fn (int $times): bool => $later * $times === $price)));
    }

    /** As near to it as an offer and the next one, by itself or as so many hundreds or thousands; or it says how much comes off. */
    private static function isNext(int|float $price, int|float|null $later): bool
    {
        $isNear = static fn (int|float $one): bool => $one <= $price * self::NEAR && $price <= $one * self::NEAR;

        return $later === null || $isNear($later) || ($later < 100 && array_any(self::SHORT, static fn (int $times): bool => $price >= $times && $isNear($later * $times)));
    }

    /** "A hundred less", "ten percent off": the price is another one now, and nobody said which. With an "if" or a "not" it is the old one. */
    private static function isChange(Line $line, Claim $claim): bool
    {
        $quote = QuoteGate::find($line, $claim->quote);
        $places = $quote instanceof Span ? ValueGate::places($quote, 'price')[0] : [];
        if (count($places) !== 1) {
            return false;
        }
        $here = new Span($line, ...$places[0]);
        $lang = $line->lang();

        return Words::has('change', $here->clause()->text(), $lang) && ! Words::has('condition', $here->sentence(PHP_INT_MAX)->text(), $lang) && ! Nearby::isDenied($here) && ! $here->isAsked();
    }

    private static function without(Found $found): Found
    {
        return new Found($found->source, $found->kind, $found->status, null, $found->quote, $found->value, $found->yes, $found->reader);
    }

    /** @param  list<Found>  $facts */
    private function isBeside(Found $found, array $facts): bool
    {
        return isset($this->earlier[$found->topic]) || array_any($facts, fn (Found $one): bool => $one->kind === 'price' && $one->topic === $found->topic && $one->value !== null && (int) $one->quote->line->index < (int) $found->quote->line->index
            && ! isset($this->back["{$one->quote->line->ref} {$one->topic}"]));
    }

    /**
     * After words of the call were corrected: "The garden is 28,000" was the fence. Then nothing says any more that the 26,000 is for the
     * garden, and alone it would be the price of the garden, sure, and nobody was asked. So it stands without a thing, until the
     * words of the old price are back. What the person answered keeps its thing: they said so themselves.
     *
     * @param  list<array{id: string, topic_id: ?string, kind: string, source: array{line: ?int, ...}, closed_by: ?string, outcome: ?string, verdict: ?string, confirmed_at: mixed, replaced_at: mixed, agreement_id: ?string, ...}>  $facts  as they were before
     * @param  array<string, array<string, mixed>|null>  $now  by the fact's id: what it says in the corrected words, or null
     * @param  array<string, NamedTopic>  $topics  by their id
     * @param  list<Line>  $lines
     * @return array<string, array<string, mixed>|null>
     */
    public static function again(array $facts, array $now, array $topics, array $lines): array
    {
        $prices = array_filter($now, static fn (?array $one): bool => $one !== null && $one['kind'] === 'price' && isset($lines[$one['segment_index']]));
        $ofTopic = array_filter($prices, static fn (array $one): bool => isset($topics[$one['topic_id'] ?? '']));
        $answered = array_column(array_filter($facts, static fn (array $fact): bool => array_any(['verdict', 'confirmed_at', 'closed_by', 'outcome', 'agreement_id', 'replaced_at'], static fn (string $by): bool => $fact[$by] !== null)), 'id', 'id');
        $had = static fn (array $one): bool => array_any($facts, static fn (array $fact): bool => $fact['kind'] === 'price' && $fact['topic_id'] === $one['topic_id'] && $fact['source']['line'] < $one['segment_index']);
        if (array_filter($ofTopic, $had) === []) {
            return $now;
        }
        $said = new Claims(array_values(array_map(static fn (array $one): Claim => new Claim($lines[$one['segment_index']]->ref, $one['quote'], 'price', topic: $one['topic_id']), $ofTopic)), $topics);
        $proven = array_filter(array_combine(array_keys($ofTopic), array_column(array_slice($said->where($lines)->claims, 0, count($ofTopic)), 'topic')) ?: []);
        foreach ($ofTopic as $id => $one) {
            $isBeside = array_any(array_intersect_key($ofTopic, $proven), static fn (array $other): bool => $other['topic_id'] === $one['topic_id'] && $other['segment_index'] < $one['segment_index']);
            $now[$id] = isset($answered[$id]) || isset($proven[$id]) || $isBeside || ! $had($one) ? $one : [...$one, 'topic_id' => null, 'changes' => null];
        }
        // What stood without a thing meanwhile goes when the same words have theirs again.
        $place = static fn (array $one): array => [$one['segment_index'], $one['quote_start'], $one['value']];
        foreach (array_filter($prices, static fn (array $one): bool => $one['topic_id'] === null) as $id => $one) {
            $now[$id] = array_any(array_keys($ofTopic), static fn (string $other): bool => $now[$other]['topic_id'] !== null && $place($now[$other]) == $place($one)) ? null : $one;
        }

        return $now;
    }

    /** @return array{0: Span, 1: int|float}|null where the one sum of a claim stands, and how much it is */
    private static function value(Line $line, Claim $claim): ?array
    {
        $quote = QuoteGate::find($line, $claim->quote);
        $places = $quote instanceof Span ? ValueGate::places($quote, 'price')[0] : [];
        $fact = count($places) === 1 ? array_find($line->facts(), static fn (Fact $one): bool => [$one->start, $one->end] === $places[0]) : null;

        return $fact !== null && in_array($fact->kind, ['amount', 'number'], true) && (is_int($fact->value) || is_float($fact->value)) && $fact->value > 0 ? [new Span($line, $fact->start, $fact->end), $fact->value] : null;
    }

    /** Its own sentence is about something, with a topic or without one, or the line before it names something else. */
    private static function isOfAnother(Span $value, Names $names, NamedTopic $topic, ?Line $before): bool
    {
        $sentence = $value->sentence(PHP_INT_MAX);
        $here = $names->in($value->line);

        return array_any($here, static fn (Named $one): bool => $sentence->holds($one->from, $one->to)) || OtherThing::has($value, $here, $topic)
            || ($before !== null && array_any($names->in($before), static fn (Named $one): bool => ! $one->is($topic)));
    }
}
