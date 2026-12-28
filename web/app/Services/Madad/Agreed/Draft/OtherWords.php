<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Exceptions\ApiError;
use App\Services\Madad\Reading\NotRead;
use Closure;

/**
 * Writes what the owner typed for a line of a page in the other language of the page. It gets those words and nothing else. What
 * it writes is a proposal: OwnerWords compares both by code before it stands anywhere.
 */
interface OtherWords
{
    /**
     * @param  non-empty-array<string, string>  $words  what the owner typed, by the field of the line: label, text, words
     * @param  string  $from  their language: en, ar, ur
     * @param  array<string, list<string>>  $again  what was different the last time, by field; empty: the first time
     * @param  string|null  $form  HeOrShe, when the owner said how the page speaks to the other person
     * @param  Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(int): array<string, mixed>): array<string, mixed>  $pay  Reading\Paying::of
     * @return array<string, string> by the same fields
     *
     * @throws NotRead|ApiError ApiError: the plan has no room for it
     */
    public function write(array $words, string $from, string $to, array $again, ?string $form, Closure $pay): array;
}
