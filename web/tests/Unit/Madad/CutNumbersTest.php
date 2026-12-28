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

/** Nothing but a full stop between the first number, which has no coin, and the second. */
function hasOnlyAStop(string $text, string $lang): bool
{
    $found = piecesOf($text, $lang);

    return count($found) > 1 && $found[0]->kind === 'number' && preg_match('/^[.…۔ ]+$/u', mb_substr($text, $found[0]->end, $found[1]->start - $found[0]->end)) === 1;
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
    $rows = array_filter(Book::table('cut_numbers')['two'], static fn (array $row): bool => ! hasOnlyAStop($row['text'], $row['lang']));
    expect(count($rows))->toBeGreaterThan(30);
    $wrong = [];
    foreach ($rows as $row) {
        $found = piecesOf($row['text'], $row['lang']);
        if (array_map(static fn (Fact $f): int|float|string|null => $f->value, $found) != $row['values'] || array_filter($found, static fn (Fact $f): bool => $f->odd) !== []) {
            $wrong[] = $row['text'];
        }
    }
    expect($wrong)->toBe([]);
});

it('is not sure where the words do not say whether it is one number or two', function () {
    $table = Book::table('cut_numbers');
    $left = array_filter($table['two'], static fn (array $row): bool => hasOnlyAStop($row['text'], $row['lang']));
    foreach ([...$table['asks'], ...$left] as $row) {
        expect(array_filter(piecesOf($row['text'], $row['lang']), static fn (Fact $f): bool => ! $f->odd))->toBe([], $row['text']);
    }
});
