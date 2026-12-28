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
    /**
     * @param  list<TFact>  $facts  what stands and whose proof can be shown, newest said first
     * @param  list<ClientFact|array<string, mixed>>  $dismissed  promises that are "Not important" to the person: they are shown nowhere, and settle older ones
     * @param  list<TFact>  $doubts  prices of a thing that has another one: a yes to one of them waits as every yes does, and they are nothing else here
     */
    public function __construct(private array $facts, private array $dismissed = [], private array $doubts = []) {}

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
     * The promises that are still open, newest first: one for each topic and side, however often it was made. The newest one
     * says until when. A promise that was kept, or that is "Not important" to the person, settles every older one of its
     * side. So does calling it off; when the side that does it promised nothing, it lets the other side go. Until the person
     * has looked at the words that call it off the promise stays open, and so does the day they looked at beside a new one that
     * they did not. `shaken` is how many of its lines, the oldest ones, were said before such words: the person sees them, and
     * nobody speaks of them. A promise on a page that both sides said yes to stays open until the person has looked at the "done" too. Words of nobody we know, as those of a paper, shake nothing: they have no button to answer them.
     *
     * @return list<array{due: string|null, said: non-empty-list<TFact>, shaken: int}>
     */
    public function promises(): array
    {
        $steps = array_map(static fn (mixed $fact): array => [self::moment($fact), 'settled', $fact], $this->dismissed);
        foreach ($this->facts as $fact) {
            $step = match (true) {
                // Words nobody is known to have said, as those of a paper, settle nothing until the person says that they are
                // right: a promise too many is asked about, a missing one is never seen.
                $fact['said_by'] === null && ! (self::isCalledOff($fact) && $fact['confirmed_at'] !== null) => null,
                self::isCalledOff($fact) => self::isChecked($fact) ? 'off' : 'shaken',
                $fact['kind'] !== 'promise' => null,
                $fact['outcome'] === 'kept' => self::isChecked($fact) ? 'settled' : 'heard as kept',
                default => 'promise',
            };
            if ($step !== null) {
                $steps[] = [self::moment($fact), $step, $fact];
            }
        }
        usort($steps, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $open = $shaken = [];
        foreach ($steps as [, $step, $fact]) {
            [$topic, $by] = [$fact['topic_id'], $fact['said_by'] ?? ''];
            if ($topic === null) {
                continue;
            }
            if ($step === 'heard as kept' && array_any($open[$topic][$by] ?? [], static fn (mixed $said): bool => ($said['agreed_page'] ?? null) !== null)) {
                continue; // Both confirmed it on a page: a "done" that only a program heard does not end it.
            }
            if ($step === 'promise') {
                $open[$topic][$by][] = $fact;
            } elseif ($step === 'shaken') {
                foreach (isset($open[$topic][$by]) ? [$by] : array_keys($open[$topic] ?? []) as $side) {
                    $shaken[$topic][$side] = count($open[$topic][$side]);
                }
            } elseif (in_array($step, ['settled', 'heard as kept'], true) || isset($open[$topic][$by])) {
                unset($open[$topic][$by], $shaken[$topic][$by]);
            } else {
                unset($open[$topic], $shaken[$topic]);
            }
        }
        $promises = [];
        foreach ($open as $topic => $sides) {
            foreach ($sides as $by => $said) {
                $before = $shaken[$topic][$by] ?? 0;
                $seen = array_key_last(array_filter($said, self::isChecked(...)));
                if ($seen !== null && self::due($said[$seen]) !== self::due($said[array_key_last($said)])) {
                    $known = array_splice($said, 0, $seen + 1);
                    $promises[] = ['due' => self::due(end($known)), 'said' => array_reverse($known), 'shaken' => count($known)];
                    $before = max(0, $before - count($known));
                }
                $promises[] = ['due' => self::due($said[array_key_last($said)]), 'said' => array_reverse($said), 'shaken' => $before];
            }
        }
        usort($promises, static fn (array $a, array $b): int => self::moment($b['said'][0]) <=> self::moment($a['said'][0]));

        return $promises;
    }

    /**
     * It was cancelled: by its status, or as the gates write the words "we cancel it", which wait for the person first.
     *
     * @param  ClientFact|array<string, mixed>  $fact
     */
    public static function isCalledOff(ClientFact|array $fact): bool
    {
        return $fact['status'] === 'cancelled' || (($fact['value']['kind'] ?? null) === 'scope' && ($fact['value']['value'] ?? null) === 'cancelled');
    }

    /**
     * Not one from before the topic was closed, because that is settled, also while an unread call keeps the deal from being
     * sure. A promise stands with the promises.
     *
     * @return list<TFact>
     */
    private function yesWaits(): array
    {
        $waits = $closed = [];
        $facts = [...$this->facts, ...array_filter($this->doubts, static fn (mixed $fact): bool => $fact['status'] === 'accepted')];
        usort($facts, static fn (mixed $a, mixed $b): int => self::moment($b) <=> self::moment($a));
        foreach ($facts as $fact) {
            if ($fact['topic_id'] !== null && in_array($fact['status'], ClientFact::DEAL_STATUSES, true)) {
                $closed[$fact['topic_id']] = true;
            } elseif ($fact['status'] === 'accepted' && $fact['verdict'] === null && $fact['kind'] !== 'promise' && ! isset($closed[$fact['topic_id'] ?? ''])) {
                $waits[] = $fact;
            }
        }

        return $waits;
    }

    /**
     * The newest word with a value on a topic, when it is an offer. What is promised stands with the promises. While nobody has
     * looked at that word, the newest one that somebody has looked at counts too, unless both offer the same.
     *
     * @return list<TFact>
     */
    public function offers(): array
    {
        $newest = $words = [];
        foreach ($this->facts as $fact) {
            $topic = $fact['topic_id'];
            if ($topic === null || $fact['kind'] === 'promise' || ($fact['value'] ?? []) === []) {
                continue;
            }
            $unseen = $newest[$topic] ?? null;
            if ($unseen === null || (! self::isChecked($unseen) && self::isChecked($fact))) {
                $newest[$topic] = $fact;
                if ($unseen === null || $unseen['status'] !== 'offered' || $unseen['value'] != $fact['value']) {
                    $words[] = $fact;
                }
            }
        }

        return array_values(array_filter($words, static fn (mixed $fact): bool => $fact['status'] === 'offered'));
    }

    /**
     * The person has looked at it, or it is their own.
     *
     * @param  ClientFact|array<string, mixed>  $fact
     */
    private static function isChecked(ClientFact|array $fact): bool
    {
        return $fact instanceof ClientFact ? $fact->isChecked() : $fact['checked'];
    }

    /**
     * When it was said, to put what was said in order.
     *
     * @param  ClientFact|array<string, mixed>  $fact
     * @return array{mixed, int|null, string}
     */
    public static function moment(ClientFact|array $fact): array
    {
        return [$fact['happened_at'], $fact['source']['start_ms'] ?? $fact['start_ms'] ?? null, $fact['id']];
    }

    /**
     * The last day of a promise, stored with the fact as a real date ("2026-12-13").
     *
     * @param  ClientFact|array<string, mixed>  $fact
     */
    private static function due(ClientFact|array $fact): ?string
    {
        $due = $fact['value']['due'] ?? null;

        return is_string($due) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1 ? $due : null;
    }
}
