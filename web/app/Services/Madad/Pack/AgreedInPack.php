<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Services\Madad\Agreed\AgreedMemory;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Carbon;

/**
 * What the pages that both sides said yes to put into the pack of a call (docs/MADAD_PACK.md, section 6): what they confirmed, what
 * is still open since, and what is due in the next seven days. Without such a page nothing of it is there.
 *
 * The words follow the strength: "said" is never "you agreed".
 *
 * @phpstan-import-type FactRow from ProjectFacts
 * @phpstan-import-type TopicRow from ProjectFacts
 * @phpstan-import-type Line from AgreedMemory
 * @phpstan-import-type Change from AgreedMemory
 */
final class AgreedInPack
{
    private const DUE_DAYS = 7;

    /**
     * All of it, in the order in which it matters when there is not enough room: what is due first, then what is open. Each list has
     * the newest page first.
     *
     * @param  array<string, TopicRow>  $topics  those that are in the pack, by id
     * @return array{due?: list<array<string, mixed>>, open?: list<array<string, mixed>>, confirmed?: list<array<string, mixed>>}
     */
    public static function of(Known $known, array $topics): array
    {
        if ($known->agreed->lines === []) {
            return [];
        }
        $slug = static fn (?string $topic): ?string => $topics[$topic ?? '']['slug'] ?? null;
        $stand = self::standing($known);
        $promised = self::promised($known);
        $today = now($known->zone)->toDateString();
        $until = Carbon::parse($today)->addDays(self::DUE_DAYS)->toDateString();
        $say = static fn (array $line, array $also = []): array => array_filter(['topic' => $slug($line['topic']), 'about' => $line['label'], 'group' => $line['group'], 'by' => $line['by'],
            'text' => $line['quote'], 'lang' => $line['lang'], 'strength' => $line['strength']->value, 'at' => $known->at($line['at']), 'page' => ['id' => $line['page'], 'version' => $line['version']], ...$also], static fn (mixed $part): bool => $part !== null);

        // Nothing here says "confirmed": a person wrote it, code cannot compare it, or it was called off since.
        $open = array_map(static fn (string $topic, array $line): array => $say($line, ['topic' => $slug($topic), 'strength' => null, 'look' => true]), array_keys($known->look), $known->look);
        $confirmed = [];
        foreach ($stand as $line) {
            if (self::isCalledOff($known, $line, $promised)) {
                $open[] = $say($line, ['strength' => null, 'called_off' => true]);
            } elseif (self::isTyped($line)) {
                if (! in_array($line['id'], array_column($known->look, 'id'), true)) {
                    $open[] = $say($line, ['strength' => null, 'look' => true]);
                }
            } elseif ($line['group'] === 'open') {
                $open[] = $say($line);
            } else {
                $confirmed[] = $say($line);
            }
        }

        return array_filter(['due' => array_map(static fn (array $line): array => $say($line, ['due' => $line['due'], ...(self::isTyped($line) ? ['strength' => null, 'look' => true] : [])]), self::due($known, $today, $until)), 'open' => $open, 'confirmed' => $confirmed]);
    }

    /**
     * The lines that still stand and have their day in these days, the first day first. A task that was done, was called off or is "Not
     * important" to the person is due no more, and neither is a day that a person wrote on a page once a later page has prices or days.
     *
     * @return list<Line>
     */
    public static function due(Known $known, string $from, string $until): array
    {
        $promised = self::promised($known);
        $due = array_filter(self::standing($known), static fn (array $line): bool => ! in_array($line['group'], ['open', 'not_included'], true) && $line['due'] !== null && $line['due'] >= $from && $line['due'] <= $until
            && (! self::isTyped($line) || $known->agreed->isLastWord($line))
            // One about a thing that nobody knows is no promise anywhere: only the page has it.
            && ($line['group'] !== 'tasks' || $line['topic'] === null || $line['by'] === null || isset($promised["{$line['page']}|{$line['topic']}|{$line['by']}"])));
        usort($due, static fn (array $a, array $b): int => $a['due'] <=> $b['due']);

        return $due;
    }

    /**
     * A price or a day that a person typed, called something else or changed: only the page says what it is about.
     *
     * @param  Line  $line
     */
    public static function isTyped(array $line): bool
    {
        return $line['group'] === 'price_dates' && $line['topic'] === null;
    }

    /** @return array<string, true> what somebody still has to do because of a page: "page|topic|side" */
    private static function promised(Known $known): array
    {
        $promised = [];
        foreach ($known->points()->promises() as $promise) {
            foreach ($promise['said'] as $fact) {
                $promised[($fact['agreed_page']['id'] ?? '')."|{$fact['topic_id']}|{$fact['said_by']}"] = true;
            }
        }

        return $promised;
    }

    /**
     * What somebody does, called off in a call since the page went out, also while it still waited for its yes.
     *
     * @param  Line  $line
     * @param  array<string, true>  $promised
     */
    private static function isCalledOff(Known $known, array $line, array $promised): bool
    {
        return $line['group'] === 'tasks' && $line['topic'] !== null && $line['by'] !== null && ! isset($promised["{$line['page']}|{$line['topic']}|{$line['by']}"])
            && array_any($known->facts, static fn (array $fact): bool => $fact['topic_id'] === $line['topic'] && $fact['checked'] && OpenPoints::isCalledOff($fact) && ($fact['happened_at'] ?? $fact['confirmed_at']) > $line['sent']);
    }

    /**
     * The lines that still stand: of a thing about which a newer page says something else only that one, and of nothing twice.
     *
     * @return list<Line>
     */
    private static function standing(Known $known): array
    {
        $said = [];

        return array_values(array_filter($known->agreed->lines, static function (array $line) use ($known, &$said): bool {
            $deal = $known->deals[$line['topic'] ?? '']['agreed_page'] ?? null;
            if ($line['group'] === 'price_dates' && (isset($known->look[$line['topic'] ?? ''])
                || ($deal !== null && $deal['id'] !== $line['page'] && AgreedMemory::isComparable($line, $known->deals[$line['topic']]['value'] ?? [])))) {
                return false; // Nothing about it is sure, or another page stands for it.
            }
            if ($known->agreed->isOldTask($line)) {
                return false;
            }
            $key = $line['group'].'|'.($line['topic'] ?? '').'|'.$line['quote'];
            $isNew = ! isset($said[$key]);
            $said[$key] = true;

            return $isNew;
        }));
    }

    /**
     * What a deal has more when it stands on a page.
     *
     * @param  FactRow  $fact
     * @return array{strength?: string, page?: array{id: string, version: int}}
     */
    public static function strength(array $fact): array
    {
        return $fact['agreed_page'] === null ? [] : ['strength' => $fact['strength']->value, 'page' => ['id' => $fact['agreed_page']['id'], 'version' => $fact['agreed_page']['version']]];
    }

    /**
     * What was asked for since the page about this topic, beside its deal: an open change, and never the deal. What nobody has looked at
     * is there without its value, as every such word.
     *
     * @return array<string, mixed>|null
     */
    public static function change(Known $known, string $topicId): ?array
    {
        $change = array_find($known->changes, static fn (array $one): bool => $one['topic_id'] === $topicId);
        if ($change === null) {
            return null;
        }
        if ($change['page'] !== null) {
            $line = $change['page'];

            return array_filter(['value' => Known::value($line['values'][0]), 'status' => 'agreed', 'strength' => $line['strength']->value, 'at' => $known->at($line['at']), 'text' => $line['quote'], 'lang' => $line['lang'],
                'page' => ['id' => $line['page'], 'version' => $line['version']]]);
        }
        /** @var FactRow $fact */
        $fact = $change['fact'];
        $isOff = OpenPoints::isCalledOff($fact);

        return array_filter([
            'value' => $isOff || ! $fact['checked'] || $fact['value'] === null ? null : Known::value($fact['value']), 'status' => $isOff ? 'cancelled' : $fact['status'],
            // Said yes to in a call: more than an offer, and still not what the page says.
            'strength' => $fact['strength']->value, 'by' => $fact['said_by'], 'at' => $known->at($fact['happened_at'] ?? $fact['confirmed_at']),
            'checked' => $fact['checked'] ? null : false, 'proof' => $fact['checked'] ? $fact['proof'] : null,
        ], static fn (mixed $part): bool => $part !== null);
    }
}
