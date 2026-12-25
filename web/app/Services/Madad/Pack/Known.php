<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\Client;
use App\Models\User;
use App\Services\Madad\ProjectFacts;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;

/**
 * What one project knows, sorted for the page before a call and for the call pack: only facts that stand, whose proof
 * opens and can be shown.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 * @phpstan-import-type TopicRow from ProjectFacts
 *
 * @phpstan-type Promise array{id: string, topic: TopicRow, by: string, due: ?string, times: int, proof: list<array<string, int|string|bool>>}
 */
final readonly class Known
{
    /** The proof of a promise made more than once: its newest lines. */
    private const PROOFS = 3;

    /**
     * @param  array<string, TopicRow>  $topics  by id
     * @param  list<FactRow>  $facts  newest said first
     * @param  array<string, FactRow>  $deals  by topic id
     * @param  array{done: int, of: int, unread: array{from: Carbon, to: Carbon}|null}  $reading
     * @param  list<array{id: string, topic_id: ?string, said_by: ?string, happened_at: ?Carbon, start_ms: ?int}>  $dismissed  promises that only settle older ones
     */
    private function __construct(
        public ProjectFacts $door,
        public string $zone,
        public array $topics,
        public array $facts,
        public array $deals,
        public array $reading,
        private array $dismissed,
    ) {}

    public static function of(Client $file): self
    {
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
        $stands = static fn (array $fact): bool => $fact['replaced_at'] === null && $fact['proof'] !== [];
        // First of all: what is read from a call after this is not here yet, and then no deal is sure (ProjectFacts::deal).
        $reading = $door->reading();

        return new self(
            door: $door,
            zone: app(SettingsRepository::class)->timezoneFor(User::query()->find($file->user_id)),
            topics: array_column($door->topics(), null, 'id'),
            facts: array_values(array_filter($door->facts(), $stands)),
            deals: array_filter($door->deal($reading), $stands),
            reading: $reading,
            dismissed: $door->dismissedPromises(),
        );
    }

    /**
     * The promises that are still open, newest first: one for each topic and side, however often it was made. The newest one
     * says until when. A promise that was kept, or that is "Not important" to the person, settles every older one of its
     * side. So does calling it off; when the side that does it promised nothing, it lets the other side go.
     *
     * @return list<Promise>
     */
    public function promises(): array
    {
        $steps = array_map(static fn (array $fact): array => [[$fact['happened_at'], $fact['start_ms'], $fact['id']], 'settled', $fact['topic_id'], $fact['said_by'], null], $this->dismissed);
        foreach ($this->facts as $fact) {
            $step = match (true) {
                self::isCalledOff($fact) => 'off',
                $fact['kind'] !== 'promise' || $fact['said_by'] === null => null,
                default => $fact['outcome'] === 'kept' ? 'settled' : 'promise',
            };
            if ($step !== null) {
                $steps[] = [self::moment($fact), $step, $fact['topic_id'], $fact['said_by'], $fact];
            }
        }
        usort($steps, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $open = [];
        foreach ($steps as [, $step, $topic, $by, $fact]) {
            if (! isset($this->topics[$topic ?? ''])) {
                continue;
            }
            if ($step === 'promise') {
                $open[$topic][$by][] = $fact;
            } elseif ($step === 'settled' || isset($open[$topic][$by ?? ''])) {
                unset($open[$topic][$by ?? '']);
            } else {
                unset($open[$topic]);
            }
        }
        $promises = [];
        foreach ($open as $sides) {
            foreach ($sides as $said) {
                $promises[] = array_reverse($said);
            }
        }
        usort($promises, static fn (array $a, array $b): int => self::moment($b[0]) <=> self::moment($a[0]));

        return array_map(fn (array $said): array => [
            'id' => $said[0]['id'], 'topic' => $this->topics[$said[0]['topic_id']], 'by' => $said[0]['said_by'], 'due' => self::day($said[0]['value']['due'] ?? null), 'times' => count($said),
            'proof' => array_slice(array_merge(...array_column($said, 'proof')), 0, self::PROOFS),
        ], $promises);
    }

    /**
     * It was cancelled: by its status, or as the gates write the words "we cancel it", which wait for the person first.
     *
     * @param  FactRow  $fact
     */
    public static function isCalledOff(array $fact): bool
    {
        return $fact['status'] === 'cancelled' || (($fact['value']['kind'] ?? null) === 'scope' && ($fact['value']['value'] ?? null) === 'cancelled');
    }

    /**
     * When it was said, to put what was said in order.
     *
     * @param  FactRow  $fact
     * @return array{Carbon|null, int|null, string}
     */
    private static function moment(array $fact): array
    {
        return [$fact['happened_at'], $fact['source']['start_ms'], $fact['id']];
    }

    /** A time as the call record writes it, in the person's own time zone. */
    public function at(?Carbon $time): ?string
    {
        return $time?->copy()->setTimezone($this->zone)->toIso8601String();
    }

    /** The last day of a promise, stored with the fact as a real date ("2026-12-13"). */
    private static function day(mixed $due): ?string
    {
        return is_string($due) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1 ? $due : null;
    }

    /**
     * A value as the call record writes one (docs/MADAD_CONTRACT.md, 4.3), without what only the server needs. The reader
     * keeps a date as "14-1" with the year beside it, and a time as minutes with its half of the day, 720 at twelve.
     *
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    public static function value(array $value): array
    {
        $kind = $value['kind'] ?? null;
        if ($kind === 'date' && preg_match('/^(\d{1,2})(?:-(\d{1,2}|ramadan))?$/', (string) ($value['value'] ?? ''), $part) === 1) {
            $month = $part[2] ?? null;
            $value['value'] = array_filter(['day' => (int) $part[1], 'month' => $month === 'ramadan' ? $month : (int) $month, 'year' => (int) ($value['unit'] ?? 0)]);
            unset($value['unit']);
        }
        if ($kind === 'time' && is_int($value['value'] ?? null)) {
            $value['value'] = array_filter(['min' => $value['value'] % 720, 'half' => $value['unit'] ?? null], static fn (mixed $part): bool => $part !== null);
            unset($value['unit']);
        }

        return array_intersect_key($value, ['kind' => 0, 'value' => 0, 'unit' => 0, 'per' => 0]);
    }
}
