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
     */
    private function __construct(
        public ProjectFacts $door,
        public string $zone,
        public array $topics,
        public array $facts,
        public array $deals,
        public array $reading,
    ) {}

    public static function of(Client $file): self
    {
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
        $stands = static fn (array $fact): bool => $fact['replaced_at'] === null && $fact['verdict'] !== 'not_important' && $fact['proof'] !== [];

        return new self(
            door: $door,
            zone: app(SettingsRepository::class)->timezoneFor(User::query()->find($file->user_id)),
            topics: array_column($door->topics(), null, 'id'),
            facts: array_values(array_filter($door->facts(), $stands)),
            deals: array_filter($door->deal(), $stands),
            reading: $door->reading(),
        );
    }

    /**
     * The promises nobody kept yet, newest first: one for each topic and side, however often it was made. The newest one
     * says until when; what was promised before one that was kept is settled.
     *
     * @return list<Promise>
     */
    public function promises(): array
    {
        $open = $settled = [];
        foreach ($this->facts as $fact) {
            $topic = $this->topics[$fact['topic_id'] ?? ''] ?? null;
            $by = $fact['said_by'];
            if ($fact['kind'] !== 'promise' || $topic === null || $by === null) {
                continue;
            }
            $key = $topic['id'].$by;
            if ($fact['outcome'] === 'kept' || $fact['status'] === 'cancelled') {
                $settled[$key] = true;
            }
            if (isset($settled[$key])) {
                continue;
            }
            $open[$key] ??= ['id' => $fact['id'], 'topic' => $topic, 'by' => $by, 'due' => self::day($fact['value']['due'] ?? null), 'times' => 0, 'proof' => []];
            $open[$key]['times']++;
            $open[$key]['proof'] = array_slice([...$open[$key]['proof'], ...$fact['proof']], 0, self::PROOFS);
        }

        return array_values($open);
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
