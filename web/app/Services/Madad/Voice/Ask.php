<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

/**
 * One question to the person who spoke, in the place of a change that nobody can be sure of: at most two answers to press, a field to
 * write it, and "leave it as it is".
 *
 * @phpstan-type Choice array{typed: array<string, string>, says: string}
 */
final readonly class Ask
{
    /**
     * @param  string  $id  "p0": the number of the point it is about
     * @param  'value'|'words'|'who'|'out'  $about  what is asked: a value, which words, who does it, or whether a line goes
     * @param  string  $which  the number of the line of the page; empty for a new line
     * @param  string  $said  the sentence in his words
     * @param  array<string, Choice>  $choices  by "a" and "b"
     * @param  array<string, string>  $fields  what "I write it" shows, with what stands in it
     * @param  list<string>  $needs  the other changes that this one is only for, as the list names them
     * @param  string|null  $note  what was wrong with what they wrote
     */
    public function __construct(public string $id, public string $about, public string $which, public string $said, public array $choices, public array $fields, public array $needs = [], public ?string $note = null) {}
}
