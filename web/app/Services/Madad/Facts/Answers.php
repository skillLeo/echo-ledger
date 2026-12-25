<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Text;

/** Where the shared answer book finds a yes in a line. "No problem" and "ما في مشكلة" are one, whatever words they hold. */
final class Answers
{
    /** @return list<array{0: int, 1: int}> in characters */
    public static function yes(string $text, string $lang): array
    {
        $tokens = Text::tokens($text, $lang);
        $book = Book::for($lang);
        $spans = [];
        for ($i = 0; $i < count($tokens); $i += $length) {
            [$answer, $length] = $book->at('answer', $tokens, $i) ?? [null, 1];
            if ($answer === 'yes') {
                $spans[] = [$tokens[$i]->start, $tokens[$i + $length - 1]->end];
            }
        }

        return $spans;
    }
}
