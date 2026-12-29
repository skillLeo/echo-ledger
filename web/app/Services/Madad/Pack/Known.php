<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\Client;
use App\Models\User;
use App\Services\Madad\Agreed\AgreedPage;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\TwoValues;
use App\Services\SettingsRepository;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * What one project knows, sorted for the page before a call and for the call pack: only facts that stand, whose proof
 * opens and can be shown.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 * @phpstan-import-type TopicRow from ProjectFacts
 *
 * @phpstan-type Promise array{id: string, topic: TopicRow, by: string, due: ?string, checked: bool, times: int, proof: list<array<string, int|string|bool>>}
 */
final readonly class Known
{
    /** The proof of a promise made more than once: its newest lines. */
    private const PROOFS = 3;

    /**
     * @param  array<string, TopicRow>  $topics  by id
     * @param  list<FactRow>  $facts  newest said first
     * @param  list<FactRow>  $doubts  another price than its thing has, newest said first: for the question which one is right (TwoValues), and a yes to it waits for the person
     * @param  list<FactRow>  $replaced  what stood before and does not stand any more, newest said first
     * @param  array<string, FactRow>  $deals  by topic id
     * @param  array{done: int, of: int, unread: array{from: Carbon, to: Carbon}|null}  $reading
     * @param  list<array{id: string, topic_id: ?string, said_by: ?string, happened_at: ?Carbon, start_ms: ?int}>  $dismissed  promises that only settle older ones
     * @param  list<AgreedPage>  $pages  those both sides said yes to, the newest first: documents, which change nothing above
     * @param  list<AgreedPage>  $asked  those on which somebody asks for changes
     */
    private function __construct(
        public ProjectFacts $door,
        public string $zone,
        public array $topics,
        public array $facts,
        public array $doubts,
        public array $replaced,
        public array $deals,
        public array $reading,
        private array $dismissed,
        public array $pages,
        public array $asked,
        public ?User $person,
    ) {}

    public static function of(Client $file): self
    {
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
        // First of all: what is read from a call after this is not here yet, and then no deal is sure (ProjectFacts::deal).
        $reading = $door->reading();
        $facts = array_filter($door->facts(), static fn (array $fact): bool => $fact['proof'] !== []);
        $stands = static fn (array $fact): bool => $fact['replaced_at'] === null;
        $doubts = array_filter($door->doubts(), static fn (array $fact): bool => $fact['proof'] !== []);

        $pages = $door->pagesWithYes();
        $person = User::query()->find($file->user_id);

        return new self(
            door: $door,
            zone: app(SettingsRepository::class)->timezoneFor($person),
            topics: array_column($door->topics(), null, 'id'),
            facts: array_values(array_filter($facts, $stands)),
            doubts: array_values($doubts),
            replaced: array_values(array_filter($facts, static fn (array $fact): bool => ! $stands($fact))),
            deals: array_filter($door->deal($reading), static fn (array $deal): bool => $deal['proof'] !== []),
            reading: $reading,
            dismissed: $door->dismissedPromises(),
            pages: array_values(array_filter($pages, static fn (AgreedPage $page): bool => $page->page->state()->isAgreed())),
            asked: array_values(array_filter($pages, static fn (AgreedPage $page): bool => ! $page->page->state()->isAgreed())),
            person: $person,
        );
    }

    /** @return OpenPoints<FactRow> what is still open: the same for the pack, the page before a call and the page of the file */
    public function points(): OpenPoints
    {
        return new OpenPoints($this->facts, $this->dismissed, $this->doubts);
    }

    /** @return list<Promise> the promises that are still open, newest first */
    public function promises(): array
    {
        return array_map($this->promise(...), $this->points()->promises());
    }

    /**
     * The open promises that can be spoken of: the person has looked at one of its lines, and no line that nobody has looked
     * at names another day since or calls it off.
     *
     * @return list<Promise>
     */
    public function checkedPromises(): array
    {
        $promises = [];
        foreach ($this->points()->promises() as $promise) {
            $said = array_values(array_filter(array_slice($promise['said'], 0, count($promise['said']) - $promise['shaken']), static fn (array $fact): bool => $fact['checked']));
            if ($said !== []) {
                $promises[] = $this->promise(['due' => $promise['due'], 'said' => $said]);
            }
        }

        return $promises;
    }

    /**
     * What was said about each topic, newest first. Another price that waits beside the one its thing has is there too, as
     * something nobody has looked at: what is older is not the last word. It is gone as soon as nobody is asked about it any
     * more (TwoValues), because the person said which one is right.
     *
     * @return array<string, non-empty-list<FactRow>> by topic id
     */
    public function words(): array
    {
        $prices = $doubts = $waiting = [];
        foreach ($this->facts as $fact) {
            if ($fact['kind'] === 'price' && $fact['value'] !== null) {
                $prices[$fact['topic_id'] ?? ''][] = $fact;
            }
        }
        foreach ($this->doubts as $fact) {
            $doubts[$fact['topic_id'] ?? ''][] = $fact;
        }
        foreach ($doubts as $topic => $of) {
            foreach (TwoValues::waiting($prices[$topic] ?? [], $of, $this->replaced) as $fact) {
                $waiting[] = [...$fact, 'checked' => false];
            }
        }
        $words = [...$this->facts, ...$waiting];
        usort($words, static fn (array $a, array $b): int => OpenPoints::moment($b) <=> OpenPoints::moment($a));
        $of = [];
        foreach ($words as $fact) {
            if ($fact['topic_id'] !== null) {
                $of[$fact['topic_id']][] = $fact;
            }
        }

        return $of;
    }

    /**
     * One promise, however often it was made, with the proof of its newest lines.
     *
     * @param  array{due: string|null, said: non-empty-list<FactRow>}  $promise
     * @return Promise
     */
    public function promise(array $promise): array
    {
        $newest = $promise['said'][0];

        return ['id' => $newest['id'], 'topic' => $this->topics[(string) $newest['topic_id']], 'by' => (string) $newest['said_by'], 'due' => $promise['due'], 'checked' => $newest['checked'],
            'times' => count($promise['said']), 'proof' => array_slice(array_merge(...array_column($promise['said'], 'proof')), 0, self::PROOFS)];
    }

    /**
     * A point of OpenPoints, as the page before a call and the page of the file say it.
     *
     * @param  array{what: string, fact: FactRow, yes_by?: string|null, due?: string|null, late?: bool, said?: non-empty-list<FactRow>}  $point
     * @return array<string, mixed>
     */
    public function open(array $point): array
    {
        if (! isset($point['said'])) {
            return ['what' => $point['what'], ...array_filter(['yes_by' => $point['yes_by'] ?? null]), ...$this->fact($point['fact'])];
        }
        $promise = $this->promise(['due' => $point['due'] ?? null, 'said' => $point['said']]);

        return array_filter([
            'what' => 'promise', 'id' => $promise['id'], 'topic' => self::topic($promise['topic']), 'by' => $promise['by'], 'due' => $promise['due'],
            'late' => $point['late'] ?? false, 'checked' => $promise['checked'] ? null : false, 'times' => $promise['times'], 'proof' => $promise['proof'],
        ], static fn (mixed $part): bool => $part !== null);
    }

    /**
     * A fact with its proof, as both pages say it.
     *
     * @param  FactRow  $fact
     * @return array<string, mixed>
     */
    public function fact(array $fact): array
    {
        return array_filter([
            'id' => $fact['id'],
            'topic' => isset($this->topics[$fact['topic_id'] ?? '']) ? self::topic($this->topics[$fact['topic_id']]) : null,
            'by' => $fact['said_by'],
            'value' => $fact['value'] === null ? null : self::value($fact['value']),
            'soft' => ($fact['value']['soft'] ?? false) ?: null,
            'tax' => $fact['value']['tax'] ?? null,
            'at' => $this->at($fact['happened_at'] ?? $fact['confirmed_at']),
            // Nobody has looked at it yet: a page says so beside it.
            'checked' => $fact['checked'] ? null : false,
            'proof' => $fact['proof'],
        ], static fn (mixed $part): bool => $part !== null);
    }

    /**
     * What two engines heard differently, for the page of the file alone: what it is about, who said it and when, which question it is
     * (prices, dates or answers), and both readings, the one that the transcript shows first. It is no fact, so it is never among the
     * topics.
     *
     * @param  FactRow  $fact  of ProjectFacts::heardTwoWays
     * @return array<string, mixed>
     */
    public function twoWays(array $fact): array
    {
        $reading = static fn (array $one): array => array_filter([
            'quote' => $one['quote'], 'value' => isset($one['value']['kind']) ? self::value($one['value']) : null, 'tax' => $one['value']['tax'] ?? null, 'due' => $one['value']['due'] ?? null,
        ], static fn (mixed $part): bool => $part !== null);

        $are = static fn (string ...$kinds): bool => array_all([$fact, $fact['second'] ?? []], static fn (array $one): bool => in_array($one['value']['kind'] ?? null, $kinds, true));
        $asks = match (true) {
            in_array($fact['kind'], ['price', 'payment'], true) && $are('amount', 'number') => 'prices',
            $are('date', 'day', 'weekday', 'month') => 'dates',
            default => 'answers',
        };

        return [...Arr::only($this->fact($fact), ['id', 'topic', 'by', 'at', 'proof']), 'kind' => $fact['kind'], 'asks' => $asks, 'readings' => [$reading($fact), $reading($fact['second'] ?? ['quote' => ''])]];
    }

    /**
     * @param  TopicRow  $topic
     * @return array{id: string, kind: string, names: array<string, string>}
     */
    public static function topic(array $topic): array
    {
        return ['id' => $topic['slug'], 'kind' => $topic['kind'], 'names' => $topic['names']];
    }

    /** A time as the call record writes it, in the person's own time zone. */
    public function at(?Carbon $time): ?string
    {
        return $time?->copy()->setTimezone($this->zone)->toIso8601String();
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
