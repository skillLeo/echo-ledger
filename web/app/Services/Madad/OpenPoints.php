<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\ClientFact;

/**
 * What is still open in one file, the most urgent first: a promise whose day is over, a yes in a call that waits for the
 * person ("They said yes. Right?"), the other promises by their day, and an offer nobody answered. Worked out from the
 * facts that stand, newest said first, so that the page of one file and the list of all files never say two things.
 *
 * A fact comes as the door gives it, or as its model: both are read by the names of the columns.
 *
 * @template TFact of ClientFact|array<string, mixed>
 */
final readonly class OpenPoints
{
    /** @param  list<TFact>  $facts  what stands and whose proof can be shown, newest said first */
    public function __construct(private array $facts) {}

    /**
     * @param  string  $today  the day it is for the person, "2026-12-25"
     * @return list<array{what: 'promise'|'yes_waits'|'offer', fact: TFact, yes_by?: string|null, due?: string|null, late?: bool, said?: non-empty-list<TFact>}>
     */
    public function all(string $today): array
    {
        $promises = $this->promises();
        usort($promises, static fn (array $a, array $b): int => ($a['due'] ?? '9') <=> ($b['due'] ?? '9'));
        $late = $open = [];
        foreach ($promises as $promise) {
            $isLate = $promise['due'] !== null && $promise['due'] < $today;
            ${$isLate ? 'late' : 'open'}[] = ['what' => 'promise', 'fact' => $promise['said'][0], 'due' => $promise['due'], 'late' => $isLate, 'said' => $promise['said']];
        }
        // "They said yes" or "You said yes": the yes is never from the side whose words it answers.
        $yes = static fn (mixed $fact): array => ['what' => 'yes_waits', 'fact' => $fact, 'yes_by' => ['me' => 'them', 'them' => 'me'][$fact['said_by'] ?? ''] ?? null];
        $offer = static fn (mixed $fact): array => ['what' => 'offer', 'fact' => $fact];

        return [...$late, ...array_map($yes, $this->yesWaits()), ...$open, ...array_map($offer, $this->offers())];
    }

    /**
     * The promises nobody kept yet, newest first: one for each topic and side, however often it was made. The newest one
     * says until when; what was promised before one that was kept or called off is settled.
     *
     * @return list<array{due: string|null, said: non-empty-list<TFact>}>
     */
    public function promises(): array
    {
        $open = $settled = [];
        foreach ($this->facts as $fact) {
            if ($fact['kind'] !== 'promise' || $fact['topic_id'] === null || $fact['said_by'] === null) {
                continue;
            }
            $key = $fact['topic_id'].$fact['said_by'];
            if ($fact['outcome'] === 'kept' || $fact['status'] === 'cancelled') {
                $settled[$key] = true;
            }
            if (! isset($settled[$key])) {
                $open[$key][] = $fact;
            }
        }

        return array_values(array_map(static fn (array $said): array => ['due' => self::day($said[0]['value']['due'] ?? null), 'said' => $said], $open));
    }

    /** @return list<TFact> */
    private function yesWaits(): array
    {
        return array_values(array_filter($this->facts, static fn (mixed $fact): bool => $fact['status'] === 'accepted' && $fact['verdict'] === null));
    }

    /** @return list<TFact> the newest word with a value on a topic, when it is an offer */
    private function offers(): array
    {
        $newest = [];
        foreach ($this->facts as $fact) {
            if ($fact['topic_id'] !== null && ! isset($newest[$fact['topic_id']]) && ($fact['value'] ?? []) !== []) {
                $newest[$fact['topic_id']] = $fact;
            }
        }

        return array_values(array_filter($newest, static fn (mixed $fact): bool => $fact['status'] === 'offered'));
    }

    /** The last day of a promise, stored with the fact as a real date ("2026-12-13"). */
    private static function day(mixed $due): ?string
    {
        return is_string($due) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1 ? $due : null;
    }
}
