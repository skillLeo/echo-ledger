<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Reading\NotRead;
use Closure;

/**
 * Looks at the lines of a page beside the call, with other eyes than those that read the call and wrote the lines. It takes a
 * line away or points at words of the call that no line holds. It never writes one.
 *
 * `open` are the questions that the owner still gets about the line, and `choices` the values to tap. `wrong` are lines that say
 * something else than the call; a line that is neither the same nor wrong is asked about.
 *
 * @phpstan-type Shown array{id: string, group: string, who: string|null, words: array<string, string>, value: string|null, quotes: list<string>, open: list<string>, choices: list<string>}
 * @phpstan-type Verdict array{same: array<string, bool>, wrong?: list<string>, missing: list<array{line: string, quote: string}>, work: string|null, talked: list<string>}
 */
interface SecondReader
{
    /**
     * @param  list<Shown>  $shown
     * @param  non-empty-list<Line>  $call
     * @param  array<string, array<string, string>>  $forgotten  what people often forget to say, by the kind of work: id => the question
     * @param  Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(int): array<string, mixed>): array<string, mixed>  $pay  Reading\Paying::of
     * @return Verdict a line that is not named in `same` was not looked at
     *
     * @throws NotRead
     */
    public function check(array $shown, array $call, array $forgotten, Closure $pay): array;
}
