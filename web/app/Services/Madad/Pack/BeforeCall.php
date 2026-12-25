<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\Client;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Where;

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

    private function __construct(private Known $known) {}

    /** @return array<string, mixed> */
    public static function of(Client $file): array
    {
        $known = Known::of($file);
        $page = new self($known);
        $deals = array_values($known->deals);
        usort($deals, static fn (array $a, array $b): int => $b['happened_at'] <=> $a['happened_at']);

        return [
            'file' => ['id' => $file->id, 'name' => $file->name, 'kind' => $file->kind],
            ...Where::page($file),
            'read' => ['done' => $known->reading['done'], 'of' => $known->reading['of']],
            'last_agreed' => $deals === [] ? null : [...$page->fact($deals[0]), 'closed_by' => $deals[0]['closed_by']],
            'open' => array_slice([...$page->promises(late: true), ...$page->yesWaits(), ...$page->promises(late: false), ...$page->offers()], 0, self::MAX_OPEN),
        ];
    }

    /** @return list<array<string, mixed>> the promises nobody kept, over their day or not, the earliest day first */
    private function promises(bool $late): array
    {
        $today = now($this->known->zone)->toDateString();
        $open = array_filter($this->known->promises(), static fn (array $promise): bool => ($promise['due'] !== null && $promise['due'] < $today) === $late);
        usort($open, static fn (array $a, array $b): int => ($a['due'] ?? '9') <=> ($b['due'] ?? '9'));

        return array_map(static fn (array $promise): array => array_filter([
            'what' => 'promise', 'id' => $promise['id'], 'topic' => self::topic($promise['topic']), 'by' => $promise['by'], 'due' => $promise['due'],
            'late' => $late, 'times' => $promise['times'], 'proof' => $promise['proof'],
        ], static fn (mixed $part): bool => $part !== null), $open);
    }

    /** @return list<array<string, mixed>> a yes in a call that waits for the person: "They said yes. Right?" */
    private function yesWaits(): array
    {
        $waits = array_filter($this->known->facts, static fn (array $fact): bool => $fact['status'] === 'accepted' && $fact['verdict'] === null);

        return array_values(array_map(fn (array $fact): array => ['what' => 'yes_waits', ...$this->fact($fact)], $waits));
    }

    /** @return list<array<string, mixed>> the newest word on a topic, when it is an offer nobody answered */
    private function offers(): array
    {
        $newest = [];
        foreach ($this->known->facts as $fact) {
            if ($fact['topic_id'] !== null && ($fact['value'] ?? []) !== []) {
                $newest[$fact['topic_id']] ??= $fact;
            }
        }

        $offers = array_filter($newest, static fn (array $fact): bool => $fact['status'] === 'offered');

        return array_values(array_map(fn (array $fact): array => ['what' => 'offer', ...$this->fact($fact)], $offers));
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
