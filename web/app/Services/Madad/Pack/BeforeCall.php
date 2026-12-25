<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\Client;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Where;
use Illuminate\Support\Arr;

/**
 * What the page before a call shows of one person or project (docs/MADAD_API.md, MM-05): what was agreed last and what is
 * still open, each with its proof, and how much of the file is read. It is the person's own page, and still nothing of
 * their rules is in it: the window can be seen by others.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 * @phpstan-import-type TopicRow from ProjectFacts
 */
final readonly class BeforeCall
{
    /** What a person can still read in the last minute before a call. */
    private const MAX_OPEN = 6;

    /** How much is known, as the list of all files says it. The number of rules is not on this page. */
    private const COUNTS = ['calls', 'voice_notes', 'documents', 'knows', 'agreed', 'open'];

    private function __construct(private Known $known) {}

    /** @return array<string, mixed> */
    public static function of(Client $file): array
    {
        $known = Known::of($file);
        $page = new self($known);
        $deals = array_values($known->deals);
        usort($deals, static fn (array $a, array $b): int => $b['happened_at'] <=> $a['happened_at']);
        $counts = $known->door->counts();

        return [
            'file' => ['id' => $file->id, 'name' => $file->name, 'kind' => $file->kind],
            ...Where::page($file),
            'read' => ['done' => $known->reading['done'], 'of' => $known->reading['of']],
            'counts' => [...Arr::only($counts, self::COUNTS), 'last_call_at' => $known->at($counts['last_call_at'])],
            'last_agreed' => $deals === [] ? null : [...$page->fact($deals[0]), 'closed_by' => $deals[0]['closed_by']],
            'open' => array_map($page->open(...), array_slice((new OpenPoints($known->facts))->all(now($known->zone)->toDateString()), 0, self::MAX_OPEN)),
        ];
    }

    /**
     * @param  array{what: string, fact: FactRow, yes_by?: string|null, due?: string|null, late?: bool, said?: non-empty-list<FactRow>}  $point
     * @return array<string, mixed>
     */
    private function open(array $point): array
    {
        if (! isset($point['said'])) {
            return ['what' => $point['what'], ...array_filter(['yes_by' => $point['yes_by'] ?? null]), ...$this->fact($point['fact'])];
        }
        $promise = $this->known->promise(['due' => $point['due'] ?? null, 'said' => $point['said']]);

        return array_filter([
            'what' => 'promise', 'id' => $promise['id'], 'topic' => self::topic($promise['topic']), 'by' => $promise['by'], 'due' => $promise['due'],
            'late' => $point['late'] ?? false, 'times' => $promise['times'], 'proof' => $promise['proof'],
        ], static fn (mixed $part): bool => $part !== null);
    }

    /**
     * @param  FactRow  $fact
     * @return array<string, mixed>
     */
    private function fact(array $fact): array
    {
        return array_filter([
            'id' => $fact['id'],
            'topic' => isset($this->known->topics[$fact['topic_id'] ?? '']) ? self::topic($this->known->topics[$fact['topic_id']]) : null,
            'by' => $fact['said_by'],
            'value' => $fact['value'] === null ? null : Known::value($fact['value']),
            'tax' => $fact['value']['tax'] ?? null,
            'at' => $this->known->at($fact['happened_at'] ?? $fact['confirmed_at']),
            'proof' => $fact['proof'],
        ], static fn (mixed $part): bool => $part !== null);
    }

    /**
     * @param  TopicRow  $topic
     * @return array{id: string, kind: string, names: array<string, string>}
     */
    private static function topic(array $topic): array
    {
        return ['id' => $topic['slug'], 'kind' => $topic['kind'], 'names' => $topic['names']];
    }
}
