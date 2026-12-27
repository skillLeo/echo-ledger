<?php

declare(strict_types=1);

namespace App\Services\Madad\Answering;

use RuntimeException;

/** Why an answer of the page's owner was not sent. [$word] is the sentence for it in views/madad/answer/words.php, [$change] the change it is about. */
final class CannotAnswer extends RuntimeException
{
    /**
     * @param  array<string, string>  $with  what stands in the sentence
     * @param  list<array{key: string, text: string}>  $rules  every rule of the owner that it breaks; `key` is what they say "I know" to
     */
    public function __construct(public readonly string $word, public readonly string $change = '', public readonly array $with = [], public readonly array $rules = [])
    {
        parent::__construct($word);
    }
}
