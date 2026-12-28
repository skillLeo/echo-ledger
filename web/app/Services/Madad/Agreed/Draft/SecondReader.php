<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Reading\NotRead;
use Closure;

/**
 * Looks at the lines of a page beside the call, with other eyes than those that read the call and wrote the lines. It takes a
 * line away or points at words of the call that no line holds. What it writes about those is only ever a question to the owner,
 * after the gates of every other line: nobody has looked at its words a second time.
 *
 * `open` are the questions that the owner still gets about the line, and `choices` the values to tap. `wrong` are lines that say
 * something else than the call; a line that is neither the same nor wrong is asked about. `both` says of a line in two languages that
 * they say the same: without a yes the owner is asked, and a yes releases nothing that our own rules hold back. `nobody` are lines of which
 * it says that the other one never said yes to them: nobody is asked about such an offer, and its owner still finds it in their list. `yes` is
 * the line of the call in which the other one says yes to a line, and code looks whether it can be one (NamedYes). `who` does a task: the
 * owner sees it as a suggestion and is still asked. Of what is `missing`, only what it calls
 * `agreed` and what has `words` in the language of the owner can become such a question.
 *
 * @phpstan-type Shown array{id: string, group: string, who: string|null, words: array<string, string>, value: string|null, quotes: list<string>, open: list<string>, choices: list<string>}
 * @phpstan-type Missed array{line: string, quote: string, kind?: string, agreed?: bool, words?: array{label: string, text: string}}
 * @phpstan-type Verdict array{same: array<string, bool>, both?: array<string, bool>|null, nobody?: list<string>, yes?: array<string, string>, who?: array<string, string>, wrong?: list<string>, missing: list<Missed>, work: string|null, talked: list<string>}
 */
interface SecondReader
{
    /** What something that is missing can be. */
    public const KINDS = ['price', 'payment', 'date', 'promise', 'quantity', 'included', 'not included', 'condition'];

    /**
     * @param  list<Shown>  $shown
     * @param  non-empty-list<Line>  $call
     * @param  array<string, array<string, string>>  $forgotten  what people often forget to say, by the kind of work: id => the question
     * @param  string  $language  the one of the owner
     * @param  Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(int): array<string, mixed>): array<string, mixed>  $pay  Reading\Paying::of
     * @return Verdict a line that is not named in `same` was not looked at
     *
     * @throws NotRead
     */
    public function check(array $shown, array $call, array $forgotten, string $language, Closure $pay): array;
}
