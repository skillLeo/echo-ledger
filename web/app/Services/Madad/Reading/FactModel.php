<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\ProjectFacts;
use Closure;

/**
 * Reads the lines of a source and points at the facts in them. It only points: the gates (App\Services\Madad\Facts\Gates)
 * look for every quote and every value in our own lines, and what they do not find there is thrown away.
 *
 * @phpstan-import-type TopicRow from ProjectFacts
 *
 * @phpstan-type Worst array{input_tokens: int, output_tokens: int, model: string}
 */
interface FactModel
{
    /**
     * @param  string  $source  call | voice_note | document | web
     * @param  list<Line>  $lines  what is read now: all of a source, or a part of a long one
     * @param  list<TopicRow>  $topics  what the project talks about already
     * @param  Closure(Worst, Closure(int): array<string, mixed>): array<string, mixed>  $pay  books the most the question can cost, asks it with the milliseconds it may take, and books what it did cost (Paying)
     *
     * @throws NotRead
     */
    public function read(string $source, array $lines, array $topics, Closure $pay): Claims;

    /** The version of the question (at most 16 letters). A source that was read with another one may be read again. */
    public function version(): string;
}
