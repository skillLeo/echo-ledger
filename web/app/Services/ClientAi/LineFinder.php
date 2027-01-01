<?php

declare(strict_types=1);

namespace App\Services\ClientAi;

/** Reads a part of a long recording and says which of its lines a question is about. It gives numbers, never words. */
interface LineFinder
{
    /** The most numbers one reading gives back: with so many there may be more. */
    public const MOST = 40;

    /**
     * @param  string  $numbered  the part, a line each: its number, who speaks, what was said (WholeRecording::numbered)
     * @return array{found: bool, lines: list<mixed>, input_tokens: int, output_tokens: int, model: string} the numbers as
     *                                                                                                      they came: whoever uses them checks that they are of that part
     */
    public function find(string $question, string $numbered): array;
}
