<?php

declare(strict_types=1);

namespace App\Services\ClientAi;

/**
 * Reads a part of a long recording and says which of its lines a question is about, and whether the question asks for a list.
 * It gives numbers and a yes or no, never words.
 */
interface LineFinder
{
    /** The most numbers one reading gives back: with so many there may be more. */
    public const MOST = 40;

    /**
     * `lines` are the numbers as they came: whoever uses them checks that they are of that part. `is_list` is true when the
     * question asks for a list, a count or for everything about something, or when it may.
     *
     * @param  string  $numbered  the part, a line each: its number, who speaks, what was said (WholeRecording::numbered)
     * @return array{found: bool, lines: list<mixed>, is_list: bool, input_tokens: int, output_tokens: int, model: string}
     */
    public function find(string $question, string $numbered): array;
}
