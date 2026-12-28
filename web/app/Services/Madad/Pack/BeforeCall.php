<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\Client;
use App\Services\Madad\TwoValues;
use App\Services\Madad\Where;
use Illuminate\Support\Arr;

/**
 * What the page before a call shows of one person or project (docs/MADAD_API.md, MM-05): what was agreed last and what is
 * still open, each with its proof, how much of the file is read, and the sentences to begin with. It is the person's own
 * page, and still nothing of their rules is in it: the window can be seen by others.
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
        $page = self::page($file, $known);

        // The newest page both said yes to, as a quote: no sentence is made of it, and nothing above is another because of it.
        $agreed = AgreedQuote::of($known, (string) $known->person?->preferredLocale());

        return [...$page, 'sentences' => app(Sentences::class)->onPage($file, $known, $page), ...($agreed === null ? [] : ['agreed_page' => $agreed])];
    }

    /** @return array<string, mixed> the page without its sentences: they are made from it */
    public static function page(Client $file, Known $known): array
    {
        $deals = array_values($known->deals);
        usort($deals, static fn (array $a, array $b): int => $b['happened_at'] <=> $a['happened_at']);
        $counts = $known->door->counts();
        $which = TwoValues::ask($known);
        $open = $known->points()->all(now($known->zone)->toDateString());
        // "Which one is right?" asks about that yes too, and "Later" puts both off for today: nothing is asked twice. A yes to
        // another price than the thing has is asked about in no other way, and no sentence is made of it.
        $open = array_filter($open, static fn (array $point): bool => $point['what'] !== 'yes_waits'
            || (! $point['fact']['in_doubt'] && $point['fact']['topic_id'] !== ($which['topic_id'] ?? '') && ! TwoValues::isPutOff($known, $point['fact']['topic_id'])));

        return [
            'file' => ['id' => $file->id, 'name' => $file->name, 'kind' => $file->kind],
            ...Where::page($file),
            'read' => ['done' => $known->reading['done'], 'of' => $known->reading['of']],
            'counts' => [...Arr::only($counts, self::COUNTS), 'last_call_at' => $known->at($counts['last_call_at'])],
            'last_agreed' => $deals === [] ? null : [...$known->fact($deals[0]), 'closed_by' => $deals[0]['closed_by']],
            'which' => $which,
            'open' => array_map($known->open(...), array_slice(array_values($open), 0, self::MAX_OPEN)),
        ];
    }
}
