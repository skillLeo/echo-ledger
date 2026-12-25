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
        $claims = [];
        foreach ($known->facts as $fact) { // The newest said first.
            if ($fact['topic_id'] !== null && $fact['value'] !== null && self::claims($fact)) {
                $claims[$fact['topic_id']][] = $fact;
            }
        }
        foreach ($claims as $topicId => $facts) {
            $topic = $known->topics[$topicId] ?? null;
            if ($topic === null || self::isPutOff($known, $topicId)) {
                continue;
            }
            $two = self::two($facts);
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
     * Another number for the same thing. 50% and 5,000 do not disagree, and neither do 5,000 riyals and 5,000 SAR.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private static function differ(array $a, array $b): bool
    {
        $read = static fn (array $value): Fact => new Fact((string) ($value['kind'] ?? ''), $value['value'] ?? null, isset($value['unit']) ? (string) $value['unit'] : null);

        return ($a['kind'] ?? null) === ($b['kind'] ?? null) && (! KeyFacts::same($read($a), $read($b)) || ($a['per'] ?? null) !== ($b['per'] ?? null));
    }

    /** The person said "Later" about this topic: nothing about it is asked again on the same day of theirs. */
    public static function isPutOff(Known $known, ?string $topicId): bool
    {
        $asked = $known->topics[$topicId ?? '']['asked_at'] ?? null;

        return $asked !== null && $asked->copy()->setTimezone($known->zone)->isSameDay(now($known->zone));
    }
}
