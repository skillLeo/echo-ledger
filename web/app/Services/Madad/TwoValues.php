<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\Pack\Known;

/**
 * "Two prices. Which one is right?" (docs/MADAD_API.md, MM-04a): one question before the next call, never two at once.
 *
 * Only what claims to be settled can disagree: the deal, a yes in a call that waits for the person, and a paper beside one
 * of those. What was only said or offered in a call is how people talk about a price, and what is older than a deal or a
 * yes, or was there when the person confirmed it, is behind it.
 *
 * And what code does not decide: a reading gave a thing that has a price another one, and no word there says that the price
 * changed (ProjectFacts::addRead). The one it has and the other one are asked about, also when both were only offered.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 */
final class TwoValues
{
    /**
     * @return array{topic_id: string, topic: array{id: string, kind: string, names: array<string, string>}, facts: list<array<string, mixed>>}|null
     *                                                                                                                                               `topic_id` is what the answer goes to; `facts` are two entries, the newer one first
     */
    public static function ask(Known $known): ?array
    {
        $claims = $prices = $doubts = [];
        foreach ($known->facts as $fact) { // The newest said first.
            if ($fact['topic_id'] !== null && $fact['value'] !== null) {
                $claims[$fact['topic_id']] = [...$claims[$fact['topic_id']] ?? [], ...(self::claims($fact) ? [$fact] : [])];
                $prices[$fact['topic_id']] = [...$prices[$fact['topic_id']] ?? [], ...($fact['kind'] === 'price' ? [$fact] : [])];
            }
        }
        foreach ($known->doubts as $fact) {
            $doubts[(string) $fact['topic_id']][] = $fact;
        }
        foreach ($claims as $topicId => $facts) {
            $topic = $known->topics[$topicId] ?? null;
            // Of what both sides said yes to on a page nobody has to ask which one is right.
            if ($topic === null || self::isPutOff($known, $topicId) || ($known->deals[$topicId]['agreed_page'] ?? null) !== null) {
                continue;
            }
            $two = self::inDoubt($prices[$topicId], $doubts[$topicId] ?? [], $known->replaced) ?? ($facts === [] ? null : self::two($facts));
            if ($two !== null) {
                return ['topic_id' => (string) $topicId, 'topic' => AfterCall::topic($topic), 'facts' => array_map(fn (array $fact): array => AfterCall::entry($fact, $known->topics, $known->zone), $two)];
            }
        }

        return null;
    }

    /** @param  FactRow  $fact */
    private static function claims(array $fact): bool
    {
        return $fact['status'] === 'agreed' || ($fact['verdict'] === null && ($fact['status'] === 'accepted' || $fact['source']['type'] === 'document'));
    }

    /**
     * Those of [$doubts] that still wait beside the price that stands, which is the deal or else the last one. What was said before
     * the deal, or before the person said that this price is right, is behind it. What they typed in place of a price that was no deal
     * ("Fix") says nothing about the other one.
     *
     * @param  list<FactRow>  $prices  what stands as the price of one thing, newest said first
     * @param  list<FactRow>  $doubts  other prices of that thing, newest said first
     * @param  list<FactRow>  $replaced
     * @return list<FactRow>
     */
    public static function waiting(array $prices, array $doubts, array $replaced): array
    {
        $stands = self::stands($prices);
        if ($stands === null) {
            return $doubts;
        }
        $fixed = $stands['verdict'] === null ? array_find($replaced, static fn (array $fact): bool => $fact['verdict'] === 'fixed' && $fact['replaced_by'] === $stands['id']) : null;
        $since = match (true) {
            $fixed !== null => $fixed['status'] === 'agreed' ? $stands['happened_at'] : null,
            $stands['status'] === 'agreed' => max($stands['happened_at'], $stands['confirmed_at']),
            default => $stands['confirmed_at'],
        };

        return array_values(array_filter($doubts, static fn (array $fact): bool => ($since === null || max($fact['happened_at'], $fact['confirmed_at']) > $since) && ! self::isSame($fact['value'] ?? [], $stands['value'] ?? [])));
    }

    /**
     * @param  list<FactRow>  $prices  newest said first
     * @return FactRow|null
     */
    private static function stands(array $prices): ?array
    {
        return array_find($prices, static fn (array $fact): bool => $fact['status'] === 'agreed') ?? $prices[0] ?? null;
    }

    /**
     * The price that stands and the newest other one that waits beside it.
     *
     * @param  list<FactRow>  $prices  newest said first
     * @param  list<FactRow>  $doubts  newest said first
     * @param  list<FactRow>  $replaced
     * @return array{0: FactRow, 1: FactRow}|null the newer one first
     */
    private static function inDoubt(array $prices, array $doubts, array $replaced): ?array
    {
        $stands = self::stands($prices);
        $other = self::waiting($prices, $doubts, $replaced)[0] ?? null;

        return match (true) {
            $stands === null || $other === null => null,
            [$other['happened_at'], $other['source']['start_ms']] >= [$stands['happened_at'], $stands['source']['start_ms']] => [$other, $stands],
            default => [$stands, $other],
        };
    }

    /**
     * The newest value and the newest settled one before it that says something else. A paper from before a yes was on the
     * table when they said it, and two papers are two offers.
     *
     * @param  non-empty-list<FactRow>  $facts  newest said first
     * @return array{0: FactRow, 1: FactRow}|null
     */
    private static function two(array $facts): ?array
    {
        $deal = array_find($facts, static fn (array $fact): bool => $fact['status'] === 'agreed');
        if ($deal !== null) {
            $since = max($deal['happened_at'], $deal['confirmed_at']);
            $facts = [...array_filter($facts, static fn (array $fact): bool => $fact['id'] !== $deal['id'] && $fact['happened_at'] > $since), $deal];
        }
        // Said yes to in a call, or agreed.
        $settled = static fn (array $fact): bool => $fact['source']['type'] !== 'document' || $fact['status'] === 'agreed';
        $first = $facts[0];
        $other = array_find($facts, static fn (array $fact): bool => $settled($fact) && self::differ($first['value'] ?? [], $fact['value'] ?? []));

        return $other === null ? null : [$first, $other];
    }

    /**
     * Another number for the same thing. 50% and 5,000 do not disagree, and neither do 5,000 riyals and 5,000 SAR. The same day at 19:00
     * and at seven in the morning do, when both say an hour; one whose half of the day nobody knows fits to both.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private static function differ(array $a, array $b): bool
    {
        $read = static fn (array $value): Fact => new Fact((string) ($value['kind'] ?? ''), $value['value'] ?? null, isset($value['unit']) ? (string) $value['unit'] : null);

        return ($a['kind'] ?? null) === ($b['kind'] ?? null) && (! KeyFacts::same($read($a), $read($b)) || ($a['per'] ?? null) !== ($b['per'] ?? null)
            || (isset($a['time'], $b['time']) && ! KeyFacts::same(new Fact('time', $a['time'], $a['half'] ?? null), new Fact('time', $b['time'], $b['half'] ?? null))));
    }

    /**
     * Two sums say the same price, also when one of them was said without its money.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function isSame(array $a, array $b): bool
    {
        return ($a['kind'] ?? null) === ($b['kind'] ?? null) ? ! self::differ($a, $b) : ($a['value'] ?? null) == ($b['value'] ?? null) && ($a['per'] ?? null) === ($b['per'] ?? null);
    }

    /** The person said "Later" about this topic: nothing about it is asked again on the same day of theirs. */
    public static function isPutOff(Known $known, ?string $topicId): bool
    {
        $asked = $known->topics[$topicId ?? '']['asked_at'] ?? null;

        return $asked !== null && $asked->copy()->setTimezone($known->zone)->isSameDay(now($known->zone));
    }
}
