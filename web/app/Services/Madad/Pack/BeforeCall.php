<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\Client;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\Where;
use Illuminate\Support\Arr;

/**
 * What the page before a call shows of one person or project (docs/MADAD_API.md, MM-05): what was agreed last and what is
 * still open, each with its proof, and how much of the file is read. It is the person's own page, and still nothing of
 * their rules is in it: the window can be seen by others.
 */
final class BeforeCall
{
    /** What a person can still read in the last minute before a call. */
    private const MAX_OPEN = 6;

    /** How much is known, as the list of all files says it. The number of rules is not on this page. */
    private const COUNTS = ['calls', 'voice_notes', 'documents', 'knows', 'agreed', 'open'];

    /** @return array<string, mixed> */
    public static function of(Client $file): array
    {
        $known = Known::of($file);
        $deals = array_values($known->deals);
        usort($deals, static fn (array $a, array $b): int => $b['happened_at'] <=> $a['happened_at']);
        $counts = $known->door->counts();

        return [
            'file' => ['id' => $file->id, 'name' => $file->name, 'kind' => $file->kind],
            ...Where::page($file),
            'read' => ['done' => $known->reading['done'], 'of' => $known->reading['of']],
            'counts' => [...Arr::only($counts, self::COUNTS), 'last_call_at' => $known->at($counts['last_call_at'])],
            'last_agreed' => $deals === [] ? null : [...$known->fact($deals[0]), 'closed_by' => $deals[0]['closed_by']],
            'open' => array_map($known->open(...), array_slice((new OpenPoints($known->facts))->all(now($known->zone)->toDateString()), 0, self::MAX_OPEN)),
        ];
    }
}
