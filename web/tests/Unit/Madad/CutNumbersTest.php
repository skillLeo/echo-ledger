<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/*
 * "2 crore. 10 lakh" is one number that a full stop cut in two. No piece of it is ever sure, and two numbers for two things stay two and
 * sure. The same table as services/madad-core/tests/cut_numbers.rs.
 */

/** @return list<Fact> */
function piecesOf(string $text, string $lang): array
{
    return array_values(array_filter(KeyFacts::read($text, $lang), static fn (Fact $f): bool => in_array($f->kind, ['amount', 'number'], true)));
}

it('is never sure of a piece of a number that was cut in two', function () {
    $wrong = [];
    foreach (Book::table('cut_numbers')['cut'] as $row) {
        $found = piecesOf($row['text'], $row['lang']);
        if (count($found) !== ($row['alone'] ?? 2) || array_filter($found, static fn (Fact $f): bool => ! $f->odd) !== []) {
            $wrong[] = $row['text'];
        }
    }
    expect($wrong)->toBe([]);
});

it('leaves two numbers for two things alone', function () {
    $wrong = [];
    foreach (Book::table('cut_numbers')['two'] as $row) {
        $found = piecesOf($row['text'], $row['lang']);
        if (array_map(static fn (Fact $f): int|float|string|null => $f->value, $found) != $row['values'] || array_filter($found, static fn (Fact $f): bool => $f->odd) !== []) {
            $wrong[] = $row['text'];
        }
    }
    expect($wrong)->toBe([]);
});

it('is not sure where the words do not say whether it is one number or two', function () {
    foreach (Book::table('cut_numbers')['asks'] as $row) {
        expect(array_filter(piecesOf($row['text'], $row['lang']), static fn (Fact $f): bool => ! $f->odd))->toBe([], $row['text']);
    }
});
