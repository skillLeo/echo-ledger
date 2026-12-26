<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Reading\NotRead;
use Closure;

/**
 * Writes the words of the lines of a page. It gets the points that passed the gates and nothing else: no private rule, no other
 * call, not the whole call. What it writes is a proposal (PageLines looks at it), and a value in it counts for nothing.
 *
 * @phpstan-type Sent array{id: string, group: string, who: string|null, about: array<string, string>, quotes: list<array{who: string|null, words: string}>, program_writes: list<string>}
 */
interface PageWriter
{
    /**
     * @param  non-empty-list<Sent>  $points
     * @param  non-empty-list<string>  $languages  one, or two: en, ar, ur
     * @param  Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(int): array<string, mixed>): array<string, mixed>  $pay  Reading\Paying::of
     * @return array<string, array<string, array{label: string, text: string}>> by the id of a point, then by language, as it was written
     *
     * @throws NotRead
     */
    public function write(array $points, array $languages, Closure $pay): array;
}
